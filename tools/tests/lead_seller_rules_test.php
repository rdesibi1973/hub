<?php
/**
 * Incoming auto-assign: share %, maximum in 7 days and pause per seller (14 Dec 2026). No DB.
 * Run: php tools/tests/lead_seller_rules_test.php
 */
require __DIR__ . '/../../modules/leads/includes/lead_autoassign_service.php';

$fail = 0;
function check(string $what, $got, $want): void {
    global $fail;
    $ok = $got === $want;
    if (!$ok) $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok ? '' : ' — got ' . json_encode($got) . ', want ' . json_encode($want)) . "\n";
}

$today = '2026-12-14';
$ids = ['Nuru' => 1, 'Anderson' => 2, 'Asia' => 3, 'Agustin' => 4, 'Daniela' => 5, 'Paola' => 6];
$sellers = function (array $rules = []) use ($ids, $today) {
    $out = [];
    foreach ($ids as $n => $id) {
        $r = la_rule_on($rules[$n] ?? null, $today);
        $out[$n] = ['name' => $n, 'agent_id' => $id, 'agent_name' => $n, 'active' => true, 'leave_today' => false,
                    'paused_today' => $r['pause_from'] !== null && $r['pause_from'] <= $today && $r['pause_to'] >= $today] + $r;
    }
    return $out;
};
$loads = function (array $d7) use ($ids) {
    $out = [];
    foreach ($ids as $n => $id) $out[$id] = ['d7' => $d7[$n] ?? 0, 'open' => 10 * $id];
    return $out;
};
$who = function (string $g, array $s, array $l, array $x = [], string $o = '') { return la_choose($g, $s, $l, $x, $o)['seller']['name'] ?? null; };
$spread = function (array $s, int $n) use ($loads) {   // $n Italian leads from zero
    $x = []; $by = ['Nuru' => 0, 'Anderson' => 0, 'Asia' => 0, 'Paola' => 0];
    for ($i = 0; $i < $n; $i++) { $c = la_choose('it', $s, $loads([]), $x)['seller']; $x[$c['agent_id']] = ($x[$c['agent_id']] ?? 0) + 1; $by[$c['name']]++; }
    return $by;
};

// Everybody at 100 %: same choice as the old key (load, open, name), on random loads.
mt_srand(7);
$same = true;
for ($i = 0; $i < 3000; $i++) {
    $l = $loads(['Nuru' => mt_rand(0, 15), 'Anderson' => mt_rand(0, 15), 'Asia' => mt_rand(0, 15), 'Agustin' => mt_rand(0, 15), 'Paola' => mt_rand(0, 15)]);
    $old = function (array $names) use ($l, $ids) {
        usort($names, function ($a, $b) use ($l, $ids) { return [$l[$ids[$a]]['d7'], $l[$ids[$a]]['open'], $a] <=> [$l[$ids[$b]]['d7'], $l[$ids[$b]]['open'], $b]; });
        return $names[0];
    };
    $help = $old(['Nuru', 'Anderson']);
    $en = $l[4]['d7'] > LA_OVERFLOW_RATIO * ($l[1]['d7'] + $l[2]['d7']) / 2 + LA_OVERFLOW_MARGIN ? $help : 'Agustin';
    $same = $same && $who('it', $sellers(), $l) === $old(['Nuru', 'Anderson', 'Asia', 'Paola'])
                  && $who('other', $sellers(), $l) === $old(['Agustin', 'Nuru', 'Anderson'])
                  && $who('en', $sellers(), $l) === $en
                  && $who('en', $sellers(), $l, [], 'x') === $old(['Agustin', 'Nuru', 'Anderson']);
}
check('all at 100 %: as before', $same, true);
check('40 leads, all at 100 %', $spread($sellers(), 40), ['Nuru' => 10, 'Anderson' => 10, 'Asia' => 10, 'Paola' => 10]);
check('Paola: Italian only', array_map(function ($g) { return in_array('Paola', la_pools()[$g], true); }, ['it', 'en', 'en_help', 'other', 'kili', 'kenya_it']),
      [true, false, false, false, false, false]);

$b = $spread($sellers(['Asia' => ['share_pct' => 50]]), 30);
check('30 leads, Asia at 50 % → 4 or 5', $b['Asia'] >= 4 && $b['Asia'] <= 5 && abs($b['Nuru'] - $b['Anderson']) <= 1, true);
$b = $spread($sellers(['Asia' => ['share_pct' => 30]]), 30);
check('30 leads, Asia at 30 % → 2 or 3', $b['Asia'] >= 2 && $b['Asia'] <= 3, true);
check('maximum 5 counts the leads of the same run', $spread($sellers(['Asia' => ['max_7d' => 5]]), 30)['Asia'], 5);
check('paused today', $spread($sellers(['Asia' => ['pause_from' => '2026-12-14', 'pause_to' => '2026-12-15']]), 9)['Asia'], 0);
check('pause not started', $spread($sellers(['Asia' => ['pause_from' => '2026-12-15', 'pause_to' => '2026-12-16']]), 12)['Asia'], 3);
check('the reason shows the share', strpos(la_choose('it', $sellers(['Asia' => ['share_pct' => 50]]), $loads(['Nuru' => 9, 'Anderson' => 9, 'Paola' => 9]), [])['reason'], 'Asia (share 50%)') !== false, true);
$pause = ['pause_from' => $today, 'pause_to' => $today];
check('Agustin paused → English to the helpers', $who('en', $sellers(['Agustin' => $pause]), $loads([])), 'Nuru');
check('Agustin at the maximum → helpers', $who('en', $sellers(['Agustin' => ['max_7d' => 3]]), $loads(['Agustin' => 3])), 'Nuru');
check('Agustin at 50 % overflows earlier', [$who('en', $sellers(), $loads(['Agustin' => 8, 'Nuru' => 5, 'Anderson' => 5])),
      $who('en', $sellers(['Agustin' => ['share_pct' => 50]]), $loads(['Agustin' => 8, 'Nuru' => 5, 'Anderson' => 5]))], ['Agustin', 'Nuru']);
check('Nuru paused → no seller for Kilimanjaro (language rules follow)', $who('kili', $sellers(['Nuru' => $pause]), $loads([])), null);
check('nobody left', $who('it', $sellers(['Nuru' => $pause, 'Anderson' => $pause, 'Asia' => $pause, 'Paola' => $pause]), $loads([])), null);

// Rules over time.
$next = ['share_pct' => '100', 'next_share_pct' => '50', 'next_share_from' => '2027-01-01'];
check('future share: not yet', la_rule_on($next, '2026-12-31')['share_pct'], 100);
check('future share: started', array_slice(la_rule_on($next, '2027-01-01'), 0, 3), ['share_pct' => 50, 'next_share_pct' => null, 'next_share_from' => null]);
check('pause over is dropped', la_rule_on(['pause_from' => '2026-12-10', 'pause_to' => '2026-12-13'], $today)['pause_to'], null);

// Saving.
$m = function (array $in, array $cur = LA_RULE_DEFAULT) use ($today) { return la_rule_merge($cur, $in, $today); };
check('only the given keys change', $m(['max_7d' => '5'], ['share_pct' => 50] + LA_RULE_DEFAULT)['rule'], ['share_pct' => 50, 'next_share_pct' => null,
      'next_share_from' => null, 'max_7d' => 5, 'pause_from' => null, 'pause_to' => null]);
check('empty clears', $m(['share_pct' => '', 'max_7d' => null], ['share_pct' => 50, 'max_7d' => 5] + LA_RULE_DEFAULT)['rule'], LA_RULE_DEFAULT);
check('pause without start = today', $m(['pause_to' => '2026-12-15'])['rule']['pause_from'], $today);
foreach (['share 0' => ['share_pct' => '0'], 'share 120' => ['share_pct' => 120], 'share 33.5' => ['share_pct' => 33.5], 'future share without date' => ['next_share_pct' => 50],
          'maximum 0' => ['max_7d' => 0], 'pause without end' => ['pause_from' => $today], 'pause reversed' => ['pause_from' => '2026-12-20', 'pause_to' => '2026-12-18'],
          'pause over' => ['pause_from' => '2026-12-01', 'pause_to' => '2026-12-02'], 'bad date' => ['pause_to' => '2026-02-31'], 'array' => ['share_pct' => [1]]] as $k => $in) {
    check("refused: $k", $m($in)['error'] !== null, true);
}

echo $fail ? "\n$fail FAILED\n" : "\nall ok\n";
exit($fail ? 1 : 0);
