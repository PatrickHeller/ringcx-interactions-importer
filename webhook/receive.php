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
if (!is_array($data)) respond(400, ['error' => 'invalid_json']);

// Einzelnes Event oder Liste von Events akzeptieren.
$events = isset($data['segmentId']) ? [$data] : (array_is_list($data) ? $data : []);
$events = array_values(array_filter($events, fn($e) => is_array($e) && !empty($e['segmentId'])));
if ($events === []) {
    // Unbekanntes Format: Rohdaten sichern, damit das Format geprüft werden kann.
    $dir = dirname($cfg['token_file']);
    @mkdir($dir, 0700, true);
    file_put_contents($dir . '/webhook-unknown.log', date('c') . ' ' . $raw . PHP_EOL, FILE_APPEND);
    respond(422, ['error' => 'no_segments']);
}

try {
    $n = store_segments(db($cfg), $events, 'interactions_realtime');
} catch (Throwable $e) {
    logmsg('Webhook-Fehler: ' . $e->getMessage());
    respond(500, ['error' => 'storage_failed']);
}
respond(200, ['status' => 'accepted', 'segments' => $n]);
