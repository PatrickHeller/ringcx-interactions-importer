<?php
declare(strict_types=1);

// Gemeinsame Funktionen für bin/import.php (laufend) und bin/backfill.php (historisch).

date_default_timezone_set('UTC');

function logmsg(string $msg): void { fwrite(STDOUT, date('c') . ' ' . $msg . PHP_EOL); }

function http(string $url, array $headers, ?string $body = null): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => array_map(fn($k, $v) => "$k: $v", array_keys($headers), $headers),
    ]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
    $resp = curl_exec($ch);
    if ($resp === false) { $err = curl_error($ch); curl_close($ch); throw new RuntimeException("cURL: $err"); }
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => $resp, 'json' => json_decode($resp, true)];
}

// Token: nur bei Ablauf neu anmelden (JWT-Login kann Refresh-Tokens anderer Clients verdrängen).
function ringcx_token(array $rc, string $cacheFile, bool $force = false): string {
    if (!$force && is_file($cacheFile)) {
        $c = json_decode((string)file_get_contents($cacheFile), true);
        if (!empty($c['token']) && time() < (int)($c['expires_at'] ?? 0)) return $c['token'];
    }
    $auth = http($rc['AUTH_URL'] ?? 'https://platform.ringcentral.com/restapi/oauth/token',
        ['Authorization' => 'Basic ' . base64_encode($rc['CLIENT_ID'] . ':' . $rc['CLIENT_SECRET']), 'Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'],
        http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $rc['JWT_ASSERTION']]));
    if ($auth['status'] !== 200 || empty($auth['json']['access_token'])) throw new RuntimeException('RingEX-Login fehlgeschlagen: ' . $auth['body']);
    $cx = http(rtrim($rc['BASE_URL'], '/') . '/api/auth/login/rc/accesstoken',
        ['Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'],
        http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $rc['JWT_ASSERTION'],
            'rcAccessToken' => $auth['json']['access_token'], 'rcTokenType' => $auth['json']['token_type'] ?? 'Bearer']));
    if ($cx['status'] !== 200 || empty($cx['json']['accessToken'])) throw new RuntimeException('RingCX-Login fehlgeschlagen: ' . $cx['body']);
    $token = $cx['json']['accessToken'];
    $dir = dirname($cacheFile);
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    file_put_contents($cacheFile, json_encode(['token' => $token, 'expires_at' => time() + (int)($auth['json']['expires_in'] ?? 3600) - 120]));
    chmod($cacheFile, 0600);
    return $token;
}

// Rate-Limit-Budget: max. 9 Requests/15 min und 3/60 s je Sub-Account. Zeitstempel lokal in requests.json.
function budget_file(array $cfg): string { return dirname($cfg['token_file']) . '/requests.json'; }

function budget_available(array $cfg): bool {
    $file = budget_file($cfg);
    $sent = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    $now = time();
    $sent = array_values(array_filter($sent, fn($t) => $t > $now - 900));
    $in60 = count(array_filter($sent, fn($t) => $t > $now - 60));
    return count($sent) < 9 && $in60 < 3;
}

function budget_record(array $cfg): void {
    $file = budget_file($cfg);
    $sent = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    $now = time();
    $sent = array_values(array_filter($sent, fn($t) => $t > $now - 900));
    $sent[] = $now;
    file_put_contents($file, json_encode($sent));
    chmod($file, 0600);
}

// Ein Request für ein Fenster. Gibt Liste der Segmente zurück. Wirft bei Fehlern.
function fetch_window(array $cfg, array $rc, DateTimeImmutable $start, int $minutes): array {
    $url = rtrim($rc['BASE_URL'], '/') . '/voice/api/cx/integration/v2/accounts/' . $cfg['rc_account_id']
        . '/sub-accounts/' . $cfg['sub_account_id'] . '/interaction-metadata?includeNonAgentSessions=true';
    $body = json_encode(['segmentEndTime' => $start->format('Y-m-d H:i:s'), 'timeInterval' => $minutes * 60, 'timeZone' => $cfg['time_zone']]);
    budget_record($cfg);
    $token = ringcx_token($rc, $cfg['token_file']);
    $headers = fn($t) => ['Authorization' => "Bearer $t", 'Content-Type' => 'application/json', 'Accept' => 'application/json'];
    $resp = http($url, $headers($token), $body);
    if ($resp['status'] === 401) {
        $token = ringcx_token($rc, $cfg['token_file'], true);
        $resp = http($url, $headers($token), $body);
    }
    if ($resp['status'] !== 200 || !is_array($resp['json'])) {
        throw new RuntimeException("API HTTP {$resp['status']}: " . substr($resp['body'], 0, 300));
    }
    return $resp['json'];
}

function store_segments(PDO $pdo, array $segments, string $table = 'interactions'): int {
    // Die API liefert Zeiten als ISO-String ("2026-11-30T09:24:14.000Z"), ältere Antworten als Millisekunden.
    $ms = function ($v): ?string {
        if ($v === null || $v === '') return null;
        if (is_numeric($v)) return gmdate('Y-m-d H:i:s', intdiv((int)$v, 1000)) . '.' . sprintf('%03d', (int)$v % 1000);
        return (new DateTimeImmutable((string)$v))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    };
    $stmt = $pdo->prepare(
        'INSERT INTO ' . $table . ' (segment_id, dialog_id, uii, interaction_start, interaction_end, dialog_duration_ms, call_type, channel_type,
            channel_class, ani, dnis, agent_id, agent_full_name, product_type, product_id, term_party, term_reason, call_result,
            has_recording, has_transcript, raw)
         VALUES (:segment_id, :dialog_id, :uii, :start, :end, :dur, :call_type, :channel_type, :channel_class, :ani, :dnis, :agent_id,
            :agent_name, :product_type, :product_id, :term_party, :term_reason, :call_result, :has_rec, :has_tr, :raw)
         ON DUPLICATE KEY UPDATE dialog_id = VALUES(dialog_id), uii = VALUES(uii), interaction_start = VALUES(interaction_start),
            interaction_end = VALUES(interaction_end), dialog_duration_ms = VALUES(dialog_duration_ms), call_type = VALUES(call_type),
            channel_type = VALUES(channel_type), channel_class = VALUES(channel_class), ani = VALUES(ani), dnis = VALUES(dnis),
            agent_id = VALUES(agent_id), agent_full_name = VALUES(agent_full_name), product_type = VALUES(product_type),
            product_id = VALUES(product_id), term_party = VALUES(term_party), term_reason = VALUES(term_reason),
            call_result = VALUES(call_result), has_recording = VALUES(has_recording), has_transcript = VALUES(has_transcript), raw = VALUES(raw)'
    );
    $count = 0;
    $pdo->beginTransaction();
    foreach ($segments as $i) {
        if (empty($i['segmentId'])) continue;
        $stmt->execute([
            ':segment_id' => (string)$i['segmentId'], ':dialog_id' => $i['dialogId'] ?? null, ':uii' => $i['uii'] ?? null,
            ':start' => $ms($i['interactionStartTimeMs'] ?? null), ':end' => $ms($i['interactionEndTimeMs'] ?? null),
            ':dur' => isset($i['dialogDurationMs']) ? (int)$i['dialogDurationMs'] : null,
            ':call_type' => $i['callType'] ?? null, ':channel_type' => $i['channelType'] ?? null, ':channel_class' => $i['channelClass'] ?? null,
            ':ani' => $i['ani'] ?? null, ':dnis' => $i['dnis'] ?? null, ':agent_id' => $i['agentId'] ?? null,
            ':agent_name' => $i['agentFullName'] ?? null, ':product_type' => $i['productType'] ?? null, ':product_id' => $i['productId'] ?? null,
            ':term_party' => $i['termParty'] ?? null, ':term_reason' => $i['termReason'] ?? null, ':call_result' => $i['callResult'] ?? null,
            ':has_rec' => isset($i['hasRecording']) ? (int)(bool)$i['hasRecording'] : null,
            ':has_tr' => isset($i['hasTranscript']) ? (int)(bool)$i['hasTranscript'] : null,
            ':raw' => json_encode($i, JSON_UNESCAPED_UNICODE),
        ]);
        $count++;
    }
    $pdo->commit();
    return $count;
}

function db(array $cfg): PDO {
    return new PDO($cfg['db']['dsn'], $cfg['db']['user'], $cfg['db']['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

// Segment aus dem Webhook-Format ("segments"-Liste mit segStartDate, segAgentName, ...) auf das Importer-Format abbilden.
function ringcx_segment_from_webhook(array $s, ?string $uui): array {
    return [
        'segmentId' => $s['segmentId'] ?? null,
        'dialogId' => $uui,
        'uui' => $uui,
        'interactionStartTimeMs' => $s['segStartDate'] ?? null,
        'interactionEndTimeMs' => $s['segStopDate'] ?? null,
        'agentId' => $s['segAgentId'] ?? null,
        'agentFullName' => $s['segAgentName'] ?? null,
        'channelType' => 'VOICE',
        'callType' => $s['segmentType'] ?? null,
        'hasRecording' => !empty($s['segRecording']),
        'raw' => $s,
    ];
}
