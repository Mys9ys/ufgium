<?php
$lines = file(dirname(__DIR__) . '/data/bots-cast-draft-c50.md');
$names = [];
foreach ($lines as $l) {
    if (preg_match('/^\| (\d+) \| (.+) \|$/u', trim($l), $m)) {
        $names[(int)$m[1]] = trim($m[2]);
    }
}
$w1 = [];
$w2 = [];
$bad = [];
foreach ($names as $n => $full) {
    $p = preg_split('/\s+/u', $full);
    if (count($p) !== 2) {
        $bad[] = "#$n bad parts: $full";
        continue;
    }
    [$a, $b] = $p;
    if (isset($w1[$a])) {
        $bad[] = "1st '$a' #{$w1[$a]} and #$n";
    } else {
        $w1[$a] = $n;
    }
    if (isset($w2[$b])) {
        $bad[] = "2nd '$b' #{$w2[$b]} and #$n";
    } else {
        $w2[$b] = $n;
    }
}
echo 'count=' . count($names) . PHP_EOL;
echo $bad ? implode(PHP_EOL, $bad) . PHP_EOL : "OK: all first and second words unique\n";
