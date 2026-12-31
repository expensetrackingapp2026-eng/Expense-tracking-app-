<?php
/**
 * SplitEngine — bill splitting & "who owes whom" math.
 * All arithmetic is done in integer PAISA (₹1 = 100 paisa) so the
 * shares of every expense always sum to exactly the charged amount.
 */
if (!defined('SECURITY_INCLUDED') && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'split_engine.php') {
    http_response_code(403);
    exit('Direct access forbidden.');
}

class SplitException extends InvalidArgumentException {}

class SplitEngine {

    public static function toPaisa($amount): int {
        return (int) round(((float) $amount) * 100);
    }

    public static function fromPaisa(int $paisa): string {
        return number_format($paisa / 100, 2, '.', '');
    }

    /**
     * Compute per-person shares for one expense.
     *
     * @param string $type        'equal' | 'exact' | 'percent' | 'shares'
     * @param int    $totalPaisa  expense total in paisa (> 0)
     * @param array  $ids         participant user ids (deduped, order = round-robin order)
     * @param array  $values      user_id => raw value (₹ amount / percent / share weight)
     * @return array              user_id => paisa owed  (sum === $totalPaisa exactly)
     * @throws SplitException     on any validation failure (message is user-facing)
     */
    public static function computeShares(string $type, int $totalPaisa, array $ids, array $values = []): array {
        if ($totalPaisa <= 0) {
            throw new SplitException('Expense amount must be greater than zero.');
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (count($ids) === 0) {
            throw new SplitException('Select at least one participant.');
        }
        $n = count($ids);

        switch ($type) {
            case 'equal':
                // Largest-remainder-free method: give the leftover paisa to the
                // first participants so the sum is exact (100/3 → 33.34+33.33+33.33).
                $base = intdiv($totalPaisa, $n);
                $rem  = $totalPaisa - $base * $n;
                $out  = [];
                foreach ($ids as $i => $uid) {
                    $out[$uid] = $base + ($i < $rem ? 1 : 0);
                }
                return $out;

            case 'exact':
                $out = [];
                $sum = 0;
                foreach ($ids as $uid) {
                    if (!isset($values[$uid]) || $values[$uid] === '' || $values[$uid] === null) {
                        throw new SplitException('Enter an amount for every participant.');
                    }
                    $p = self::toPaisa($values[$uid]);
                    if ($p <= 0) {
                        throw new SplitException('Each split amount must be greater than zero.');
                    }
                    $out[$uid] = $p;
                    $sum += $p;
                }
                if ($sum !== $totalPaisa) {
                    $diff = $sum - $totalPaisa;
                    throw new SplitException(
                        'Split amounts total ₹' . self::fromPaisa($sum) .
                        ' but the expense is ₹' . self::fromPaisa($totalPaisa) .
                        ' (difference ₹' . self::fromPaisa(abs($diff)) .
                        ($diff > 0 ? ' over' : ' short') . ').'
                    );
                }
                return $out;

            case 'percent':
                $weights = [];
                $sumP = 0.0;
                foreach ($ids as $uid) {
                    if (!isset($values[$uid]) || $values[$uid] === '' || $values[$uid] === null) {
                        throw new SplitException('Enter a percentage for every participant.');
                    }
                    $p = (float) $values[$uid];
                    if ($p <= 0) {
                        throw new SplitException('Percentages must be greater than zero.');
                    }
                    $weights[$uid] = $p;
                    $sumP += $p;
                }
                if (abs($sumP - 100.0) > 0.005) {
                    throw new SplitException('Percentages must add up to 100% (currently ' . rtrim(rtrim(number_format($sumP, 2, '.', ''), '0'), '.') . '%).');
                }
                return self::largestRemainder($totalPaisa, $ids, $weights);

            case 'shares':
                $weights = [];
                foreach ($ids as $uid) {
                    if (!isset($values[$uid]) || $values[$uid] === '' || $values[$uid] === null) {
                        throw new SplitException('Enter a share count for every participant.');
                    }
                    $w = (int) $values[$uid];
                    if ($w <= 0) {
                        throw new SplitException('Shares must be positive whole numbers.');
                    }
                    $weights[$uid] = $w;
                }
                return self::largestRemainder($totalPaisa, $ids, $weights);

            default:
                throw new SplitException('Unknown split type "' . $type . '".');
        }
    }

    /**
     * Largest-remainder apportionment: exact_i = total * w_i / sum(w).
     * floor everyone, then hand the leftover paisa (always < n) one-by-one
     * to the largest fractional parts; ties go to the earlier participant.
     * Guarantees sum(result) === $totalPaisa exactly.
     */
    private static function largestRemainder(int $totalPaisa, array $ids, array $weights): array {
        $sumW = 0.0;
        foreach ($weights as $w) $sumW += (float) $w;
        if ($sumW <= 0) {
            throw new SplitException('Split weights must add up to more than zero.');
        }
        $out = [];
        $fracs = [];
        foreach ($ids as $idx => $uid) {
            $exact = $totalPaisa * ((float) $weights[$uid]) / $sumW;
            $floor = (int) floor($exact);
            $out[$uid] = $floor;
            $fracs[] = ['uid' => $uid, 'frac' => $exact - $floor, 'idx' => $idx];
        }
        $assigned = array_sum($out);
        $rem = $totalPaisa - $assigned;
        usort($fracs, function ($a, $b) {
            if ($a['frac'] !== $b['frac']) return ($b['frac'] <=> $a['frac']);
            return $a['idx'] <=> $b['idx'];
        });
        for ($i = 0; $i < count($fracs) && $rem > 0; $i++) {
            $out[$fracs[$i]['uid']]++;
            $rem--;
        }
        return $out;
    }

    /**
     * Net balance per user over a shared workspace.
     *
     * Sign convention: POSITIVE = others owe this user (they are net creditor),
     *                  NEGATIVE = this user owes others.
     *
     * expense : net[payer] += total        (they fronted the cash)
     *           net[every split line] -= share
     * settlement: net[payer] += amount     (cash out the door reduces their debt)
     *             net[payee] -= amount
     *
     * Invariant: sum(balances) === 0 (paisa-exact).
     *
     * @param array $expenses    rows with user_id, amount, splits[] {user_id, amount}
     * @param array $settlements rows with payer_id, payee_id, amount
     * @return array user_id => signed paisa
     */
    public static function balances(array $expenses, array $settlements): array {
        $net = [];
        foreach ($expenses as $e) {
            $payer = (int) $e['user_id'];
            $net[$payer] = ($net[$payer] ?? 0) + self::toPaisa($e['amount']);
            foreach (($e['splits'] ?? []) as $s) {
                $u = (int) $s['user_id'];
                $net[$u] = ($net[$u] ?? 0) - self::toPaisa($s['amount']);
            }
        }
        foreach ($settlements as $s) {
            $a = self::toPaisa($s['amount']);
            $p = (int) $s['payer_id'];
            $q = (int) $s['payee_id'];
            $net[$p] = ($net[$p] ?? 0) + $a;
            $net[$q] = ($net[$q] ?? 0) - $a;
        }
        return $net;
    }

    /**
     * Minimum-transfer settlement plan: "who owes whom".
     *
     * Greedy algorithm: pair the biggest debtor with the biggest creditor,
     * transfer min(|debt|, credit), repeat. This is optimal for the number
     * of transactions (never more than n-1) and exact in paisa.
     *
     * @param array $balances user_id => signed paisa (from balances())
     * @return array [{from, to, paisa}]  from owes to `paisa`
     */
    public static function transfers(array $balances): array {
        $creditors = [];
        $debtors = [];
        foreach ($balances as $uid => $p) {
            $p = (int) $p;
            if ($p > 0)      $creditors[] = ['uid' => (int) $uid, 'p' => $p];
            elseif ($p < 0)  $debtors[]   = ['uid' => (int) $uid, 'p' => -$p];
        }
        usort($creditors, fn($a, $b) => $b['p'] <=> $a['p']);
        usort($debtors,   fn($a, $b) => $b['p'] <=> $a['p']);

        $out = [];
        $i = 0;
        $j = 0;
        while ($i < count($debtors) && $j < count($creditors)) {
            $pay = min($debtors[$i]['p'], $creditors[$j]['p']);
            if ($pay > 0) {
                $out[] = ['from' => $debtors[$i]['uid'], 'to' => $creditors[$j]['uid'], 'paisa' => $pay];
            }
            $debtors[$i]['p']   -= $pay;
            $creditors[$j]['p'] -= $pay;
            if ($debtors[$i]['p'] === 0)   $i++;
            if ($creditors[$j]['p'] === 0) $j++;
        }
        return $out;
    }
}
