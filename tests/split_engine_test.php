<?php
define('SECURITY_INCLUDED', true);
require __DIR__ . '/../config/split_engine.php';

$pass = 0;
$fail = 0;
function check($label, $cond, $extra = '') {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $label\n"; }
    else { $fail++; echo "  FAIL  $label $extra\n"; }
}

echo "== SplitEngine unit tests ==\n";

// equal: 100.00 / 3 → 33.34, 33.33, 33.33 (sum exact)
$s = SplitEngine::computeShares('equal', 10000, [1, 2, 3]);
check('equal 100/3 sums to 10000', array_sum($s) === 10000, json_encode($s));
check('equal 100/3 first gets remainder cent', $s[1] === 3334 && $s[2] === 3333 && $s[3] === 3333, json_encode($s));

// equal: 10 / 3 → 3.34, 3.33, 3.33
$s = SplitEngine::computeShares('equal', 10, [7, 8]);
check('equal 0.10/2 sums', array_sum($s) === 10 && $s[7] === 5 && $s[8] === 5, json_encode($s));

// exact
$s = SplitEngine::computeShares('exact', 60000, [1, 2, 3], [1 => 300, 2 => 200, 3 => 100]);
check('exact sums', array_sum($s) === 60000 && $s[2] === 20000, json_encode($s));
try {
    SplitEngine::computeShares('exact', 60000, [1, 2], [1 => 300, 2 => 299.99]);
    check('exact mismatch throws', false);
} catch (SplitException $e) {
    check('exact mismatch throws', true);
    check('exact mismatch message', strpos($e->getMessage(), '0.01 short') !== false, $e->getMessage());
}

// percent: 50/50
$s = SplitEngine::computeShares('percent', 99999, [1, 2], [1 => 50, 2 => 50]);
check('percent 50/50 sums exact', array_sum($s) === 99999, json_encode($s));
check('percent 50/50 split', $s[1] === 50000 && $s[2] === 49999, json_encode($s));

// percent: 33.33/33.33/33.34 with leftover distribution
$s = SplitEngine::computeShares('percent', 10000, [1, 2, 3], [1 => 33.33, 2 => 33.33, 3 => 33.34]);
check('percent thirds sum', array_sum($s) === 10000, json_encode($s));

// percent must total 100
try {
    SplitEngine::computeShares('percent', 100, [1, 2], [1 => 60, 2 => 30]);
    check('percent != 100 throws', false);
} catch (SplitException $e) { check('percent != 100 throws', true); }

// shares (weights): 1:2:3 of 100.00 → 16.67 / 33.33 / 50.00
$s = SplitEngine::computeShares('shares', 10000, [1, 2, 3], [1 => 1, 2 => 2, 3 => 3]);
check('shares 1:2:3 sums', array_sum($s) === 10000, json_encode($s));
check('shares 1:2:3 values', $s[1] === 1667 && $s[2] === 3333 && $s[3] === 5000, json_encode($s));

// shares: awkward weights 1:1:1:1:1 of 100 → 20 each; 3 people of 10 → 3.34/3.33/3.33
$s = SplitEngine::computeShares('shares', 10, [1, 2, 3], [1 => 1, 2 => 1, 3 => 1]);
check('shares equal weights sum', array_sum($s) === 10, json_encode($s));

// duplicate ids deduped
$s = SplitEngine::computeShares('equal', 100, [1, 1, 2]);
check('dedupes participants', array_sum($s) === 100 && count($s) === 2, json_encode($s));

// empty participants
try { SplitEngine::computeShares('equal', 100, []); check('empty participants throws', false); }
catch (SplitException $e) { check('empty participants throws', true); }

echo "== balances ==\n";
// Dave pays 600, split equally Dave/Carol → Dave +300, Carol -300, sum 0
$bal = SplitEngine::balances(
    [['user_id' => 10, 'amount' => 600, 'splits' => [['user_id' => 10, 'amount' => 300], ['user_id' => 11, 'amount' => 300]]]],
    []
);
check('balances: payer +300', ($bal[10] ?? 0) === 30000, json_encode($bal));
check('balances: other -300', ($bal[11] ?? 0) === -30000, json_encode($bal));
check('balances sum zero', array_sum($bal) === 0, json_encode($bal));

// After Carol settles 300 to Dave → all zero
$bal2 = SplitEngine::balances(
    [['user_id' => 10, 'amount' => 600, 'splits' => [['user_id' => 10, 'amount' => 300], ['user_id' => 11, 'amount' => 300]]]],
    [['payer_id' => 11, 'payee_id' => 10, 'amount' => 300]]
);
check('after settlement all zero', array_sum($bal2) === 0 && $bal2[10] === 0 && $bal2[11] === 0, json_encode($bal2));

// Three-person mixed: A pays 100 (split A/B/C), B pays 90 (split B/C)
$bal3 = SplitEngine::balances(
    [
        ['user_id' => 1, 'amount' => 100, 'splits' => [['user_id' => 1, 'amount' => 33.34], ['user_id' => 2, 'amount' => 33.33], ['user_id' => 3, 'amount' => 33.33]]],
        ['user_id' => 2, 'amount' => 90,  'splits' => [['user_id' => 2, 'amount' => 45], ['user_id' => 3, 'amount' => 45]]],
    ],
    []
);
check('3-person sum zero', array_sum($bal3) === 0, json_encode($bal3));
// A: +100 - 33.34 = +66.66 ; B: +90 - 33.33 - 45 = +11.67 ; C: -33.33 - 45 = -78.33
check('A net +66.66', $bal3[1] === 6666, json_encode($bal3));
check('B net +11.67', $bal3[2] === 1167, json_encode($bal3));
check('C net -78.33', $bal3[3] === -7833, json_encode($bal3));

echo "== transfers ==\n";
$t = SplitEngine::transfers($bal3);
check('transfer count', count($t) >= 1 && count($t) <= 2, json_encode($t));
check('transfers zero out nets', (function ($t) {
    // settlement adjustment: each transfer settles debt -> balances[from] += p, balances[to] -= p
    $net = [1 => 6666, 2 => 1167, 3 => -7833];
    foreach ($t as $x) { $net[$x['from']] += $x['paisa']; $net[$x['to']] -= $x['paisa']; }
    return $net[1] === 0 && $net[2] === 0 && $net[3] === 0;
})($t), json_encode($t));

// C owes 78.33: C→A 66.66, C→B 11.67 (greedy: largest debtor C with largest creditor A first)
check('C pays A 66.66', in_array(['from' => 3, 'to' => 1, 'paisa' => 6666], $t, true), json_encode($t));
check('C pays B 11.67', in_array(['from' => 3, 'to' => 2, 'paisa' => 1167], $t, true), json_encode($t));

// simple A owes B 300
$t = SplitEngine::transfers([10 => 30000, 11 => -30000]);
check('single transfer', count($t) === 1 && $t[0]['from'] === 11 && $t[0]['to'] === 10 && $t[0]['paisa'] === 30000, json_encode($t));

// all settled → no transfers
check('settled → no transfers', SplitEngine::transfers([1 => 0, 2 => 0]) === []);

// complex: 3 debtors 3 creditors → at most n-1 = 5 transfers, ours ≤ 3
$t = SplitEngine::transfers([1 => 50000, 2 => 20000, 3 => -60000, 4 => -10000, 5 => 0]);
check('multi-party count ≤ n-1', count($t) <= 3, json_encode($t));
$zero = [1 => 50000, 2 => 20000, 3 => -60000, 4 => -10000, 5 => 0];
foreach ($t as $x) { $zero[$x['from']] += $x['paisa']; $zero[$x['to']] -= $x['paisa']; }
check('multi-party nets cleared', $zero[1] === 0 && $zero[2] === 0 && $zero[3] === 0 && $zero[4] === 0, json_encode($t));

echo "\nRESULT: $pass passed, $fail failed, " . ($pass + $fail) . " total\n";
exit($fail > 0 ? 1 : 0);
