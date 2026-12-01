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
    $chunkStart = $cur;
    // Ende des Fensters muss mindestens 5 min in der Vergangenheit liegen (API-Vorgabe).
    $latestEnd = (new DateTimeImmutable('now', $tz))->modify('-5 minutes');
    $minutes = min($chunk, (int)floor(($latestEnd->getTimestamp() - $cur->getTimestamp()) / 60));
    if ($minutes <= 0) { logmsg('Keine abrufbaren Daten mehr (Fenster endet in weniger als 5 min).'); break; }
    while (!budget_available($cfg)) { sleep(30); }
    // Netzwerkfehler (cURL) werden mehrfach wiederholt, bevor der Lauf abbricht.
    $segments = null;
    for ($try = 1; $try <= 5 && $segments === null; $try++) {
        try {
            $segments = fetch_window($cfg, $rc, $cur, $minutes);
        } catch (RuntimeException $e) {
            if (str_starts_with($e->getMessage(), 'cURL') && $try < 5) {
                logmsg("Fenster {$cur->format('Y-m-d H:i')}: " . $e->getMessage() . " – Versuch $try, neuer Versuch in 60 s.");
                sleep(60);
                continue;
            }
            logmsg("Fenster {$cur->format('Y-m-d H:i')}: " . $e->getMessage() . ' – Abbruch, erneut starten ab diesem Fenster.');
            exit(2);
        }
    }
    $n = store_segments($pdo, $segments);
    $total += $n;
    logmsg("Fenster {$cur->format('Y-m-d H:i')} (+{$minutes} min): $n Segmente (gesamt $total)");
}
logmsg("Fertig: $total Segmente von {$from->format('Y-m-d H:i')} bis {$to->format('Y-m-d H:i')}.");
