<?php
declare(strict_types=1);

// Laufender Import (Timer, alle 15 min). Aufruf: php bin/import.php [config.php]
require __DIR__ . '/../lib/common.php';

$cfg = require ($argv[1] ?? __DIR__ . '/../config.php');
$rc = (require $cfg['wallboard_config'])['RingCX'];

if (!budget_available($cfg)) { logmsg('Rate-Limit-Budget erschöpft, Lauf übersprungen.'); exit(0); }

$end = (new DateTimeImmutable('now', new DateTimeZone($cfg['time_zone'])))->modify('-' . (int)$cfg['lag_minutes'] . ' minutes');
$start = $end->modify('-' . (int)$cfg['window_minutes'] . ' minutes');
try {
    $segments = fetch_window($cfg, $rc, $start, (int)$cfg['window_minutes']);
} catch (RuntimeException $e) { logmsg($e->getMessage()); exit(2); }
$n = store_segments(db($cfg), $segments);
logmsg("Fenster {$start->format('Y-m-d H:i')} – {$end->format('H:i')}: $n Segmente gespeichert.");
