<?php
declare(strict_types=1);

// Holt Interaktionsdaten (interaction-metadata, v2) und schreibt sie idempotent in MariaDB.
// Aufruf: php bin/import.php [pfad/zur/config.php]

date_default_timezone_set('UTC');

function logmsg(string $msg): void { fwrite(STDOUT, date('c') . ' ' . $msg . PHP_EOL); }

$configFile = $argv[1] ?? __DIR__ . '/../config.php';
if (!is_readable($configFile)) { logmsg("Config fehlt: $configFile"); exit(1); }
$cfg = require $configFile;

if (($cfg['sub_account_id'] ?? 'TODO') === 'TODO' || $cfg['sub_account_id'] === '') {
    logmsg('sub_account_id ist nicht gesetzt.'); exit(1);
}

$wb = require $cfg['wallboard_config'];
$rc = $wb['RingCX'];
$baseUrl = rtrim($rc['BASE_URL'], '/');
$rcAccountId = (string)$cfg["rc_account_id"];
$subAccountId = (string)$cfg['sub_account_id'];

function http(string $url, array $headers, ?string $body = null): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => array_map(fn($k, $v) => "$k: $v", array_keys($headers), $headers),
    ]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
    $resp = curl_exec($ch);
    if ($resp === false) { $err = curl_error($ch); curl_close($ch); throw new RuntimeException("cURL: $err"); }
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => $resp, 'json' => json_decode($resp, true)];
}

// Token: nur bei Ablauf neu anmelden (siehe README: JWT-Login kann Refresh-Tokens anderer Clients verdrängen).
function ringcx_token(array $rc, string $cacheFile): string {
    if (is_file($cacheFile)) {
        $c = json_decode((string)file_get_contents($cacheFile), true);
        if (!empty($c['token']) && time() < (int)($c['expires_at'] ?? 0)) return $c['token'];
    }
    $basic = 'Basic ' . base64_encode($rc['CLIENT_ID'] . ':' . $rc['CLIENT_SECRET']);
    $form = 'Content-Type: application/x-www-form-urlencoded';
    $auth = http($rc['AUTH_URL'] ?? 'https://platform.ringcentral.com/restapi/oauth/token',
        ['Authorization' => $basic, 'Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'],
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

// Fenster: [now - lag - window, now - lag]
$tz = new DateTimeZone($cfg['time_zone']);
$windowEnd = (new DateTimeImmutable('now', $tz))->modify('-' . (int)$cfg['lag_minutes'] . ' minutes');
$windowStart = $windowEnd->modify('-' . (int)$cfg['window_minutes'] . ' minutes');
$timeInterval = (int)$cfg['window_minutes'] * 60;

$url = "$baseUrl/voice/api/cx/integration/v2/accounts/$rcAccountId/sub-accounts/$subAccountId/interaction-metadata";
$body = json_encode(['segmentEndTime' => $windowStart->format('Y-m-d H:i:s'), 'timeInterval' => $timeInterval, 'timeZone' => $cfg['time_zone']]);

$token = ringcx_token($rc, $cfg['token_file']);

// Rate-Limit der API: max. 3 Requests/60 s und 9 Requests/15 min je Sub-Account.
// Zeitstempel aller Interaktions-Requests werden lokal gespeichert, Anfragen ohne Budget werden nicht gesendet.
$limitFile = dirname($cfg['token_file']) . '/requests.json';
$sent = is_file($limitFile) ? (json_decode((string)file_get_contents($limitFile), true) ?: []) : [];
$now = time();
$sent = array_values(array_filter($sent, fn($t) => $t > $now - 900));
$in60 = count(array_filter($sent, fn($t) => $t > $now - 60));
if (count($sent) >= 9 || $in60 >= 3) {
    logmsg('Rate-Limit-Budget erschöpft (' . count($sent) . ' Requests in 15 min), Lauf übersprungen.'); exit(0);
}

$sent[] = $now;
file_put_contents($limitFile, json_encode($sent));
chmod($limitFile, 0600);

$resp = http($url, ['Authorization' => "Bearer $token", 'Content-Type' => 'application/json', 'Accept' => 'application/json'], $body);
if ($resp['status'] === 401) {
    // Gecachtes Token abgelaufen: einmal frisch anmelden, der Request zählt nicht erneut.
    @unlink($cfg['token_file']); $token = ringcx_token($rc, $cfg['token_file']);
    $resp = http($url, ['Authorization' => "Bearer $token", 'Content-Type' => 'application/json', 'Accept' => 'application/json'], $body);
}
if ($resp['status'] === 429) { logmsg('429 Rate-Limit von der API, Lauf abgebrochen.'); exit(2); }
if ($resp['status'] !== 200 || !is_array($resp['json'])) {
    logmsg("API-Fehler HTTP {$resp['status']}: " . substr($resp['body'], 0, 500)); exit(2);
}

$ms = fn($v) => $v === null ? null : gmdate('Y-m-d H:i:s', intdiv((int)$v, 1000)) . '.' . sprintf('%03d', (int)$v % 1000);
$pdo = new PDO($cfg['db']['dsn'], $cfg['db']['user'], $cfg['db']['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$stmt = $pdo->prepare(
    'INSERT INTO interactions (segment_id, dialog_id, uii, interaction_start, interaction_end, dialog_duration_ms, call_type, channel_type,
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
foreach ($resp['json'] as $i) {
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
logmsg("Fenster {$windowStart->format('Y-m-d H:i')} – " . $windowEnd->format('H:i') . ": $count Segmente gespeichert.");
