<?php
declare(strict_types=1);

// RingCX-Webhook: nimmt Interaktions-Events entgegen und schreibt sie in interactions_realtime.
// Secret wird als Query-Parameter ?secret=… oder Header X-Webhook-Secret übergeben.
require __DIR__ . '/../lib/common.php';

header('Content-Type: application/json');
function respond(int $code, array $body): never {
    http_response_code($code);
    echo json_encode($body);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(405, ['error' => 'method_not_allowed']);

$cfg = require __DIR__ . '/../config.php';
$expected = (string)($cfg['webhook_secret'] ?? '');
$given = (string)($_GET['secret'] ?? $_SERVER['HTTP_X_WEBHOOK_SECRET'] ?? '');
if ($expected === '' || !hash_equals($expected, $given)) respond(401, ['error' => 'unauthorized']);

$raw = file_get_contents('php://input');
$data = json_decode((string)$raw, true);
if (!is_array($data)) {
    // Kein gültiges JSON (z. B. Form-Daten oder anderes Format): Rohdaten sichern.
    file_put_contents('/var/log/ringcx-webhook/webhook-invalid.log', date('c') . ' ' . ($_SERVER['CONTENT_TYPE'] ?? '') . ' ' . $raw . PHP_EOL, FILE_APPEND);
    respond(400, ['error' => 'invalid_json']);
}

// Einzelnes Event oder Liste von Events akzeptieren.
$events = isset($data['segmentId']) ? [$data] : (array_is_list($data) ? $data : []);
// Webhook-Format mit "segments"-Liste (Segmente einer Interaktion, mit uui).
if (isset($data['segments']) && is_array($data['segments'])) {
    foreach ($data['segments'] as $seg) {
        if (is_array($seg) && !empty($seg['segmentId'])) $events[] = ringcx_segment_from_webhook($seg, $data['uui'] ?? null);
    }
}
$events = array_values(array_filter($events, fn($e) => is_array($e) && !empty($e['segmentId'])));
if ($events === []) {
    // Kein Segment (z. B. Call-Event mit uui/dialogId): Rohdaten in webhook_events sichern.
    try {
        $stmt = db($cfg)->prepare('INSERT INTO webhook_events (dialog_id, uui, ani, dnis, payload) VALUES (:dialog, :uui, :ani, :dnis, :payload)');
        $stmt->execute([':dialog' => $data['dialogId'] ?? null, ':uui' => $data['uui'] ?? null,
            ':ani' => $data['ani'] ?? null, ':dnis' => $data['dnis'] ?? null, ':payload' => json_encode($data, JSON_UNESCAPED_UNICODE)]);
    } catch (Throwable $e) {
        logmsg('Webhook-Event-Fehler: ' . $e->getMessage());
        respond(500, ['error' => 'storage_failed']);
    }
    respond(200, ['status' => 'accepted', 'segments' => 0, 'stored' => 'webhook_events']);
}

try {
    $n = store_segments(db($cfg), $events, 'interactions_realtime');
} catch (Throwable $e) {
    logmsg('Webhook-Fehler: ' . $e->getMessage());
    respond(500, ['error' => 'storage_failed']);
}
respond(200, ['status' => 'accepted', 'segments' => $n]);
