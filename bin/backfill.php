<?php
declare(strict_types=1);

// Historischer Import in 3-h-Fenstern (API-Maximum), hält das Rate-Limit ein und wartet bei Bedarf.
// Aufruf: php bin/backfill.php <von: YYYY-MM-DD HH:MM> <bis: YYYY-MM-DD HH:MM> [config.php]
require __DIR__ . '/../lib/common.php';

if ($argc < 3) { fwrite(STDERR, "Aufruf: php bin/backfill.php 'YYYY-MM-DD HH:MM' 'YYYY-MM-DD HH:MM' [config.php]\n"); exit(1); }
$cfg = require ($argv[3] ?? __DIR__ . '/../config.php');
$rc = (require $cfg['wallboard_config'])['RingCX'];
$tz = new DateTimeZone($cfg['time_zone']);
$from = new DateTimeImmutable($argv[1], $tz);
$to = new DateTimeImmutable($argv[2], $tz);
$chunk = 180; // Minuten, entspricht timeInterval 10800 s (API-Maximum)
$pdo = db($cfg);
$total = 0;

for ($cur = $from; $cur < $to; $cur = $cur->modify("+$chunk minutes")) {
    while (!budget_available($cfg)) { sleep(30); }
    try {
        $segments = fetch_window($cfg, $rc, $cur, $chunk);
    } catch (RuntimeException $e) {
        logmsg("Fenster {$cur->format('Y-m-d H:i')}: " . $e->getMessage() . ' – Abbruch, erneut starten ab diesem Fenster.');
        exit(2);
    }
    $n = store_segments($pdo, $segments);
    $total += $n;
    logmsg("Fenster {$cur->format('Y-m-d H:i')} : $n Segmente (gesamt $total)");
}
logmsg("Fertig: $total Segmente von {$from->format('Y-m-d H:i')} bis {$to->format('Y-m-d H:i')}.");
