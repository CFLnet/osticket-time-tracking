<?php
/**
 * Billing math: rounding, minimums, rate selection and prepaid draw-down.
 *
 * Pure PHP with no osTicket dependencies, so it can be unit tested and reused by the
 * JSON endpoint. Time is integer minutes, money is integer cents.
 */
class TTBillingCalculator {

    /**
     * Billable minutes for one entry: max(minutes, minimum), rounded up to the increment.
     * Non-billable, zero and negative entries bill nothing and never take the minimum.
     */
    static function billableMinutes($minutes, $billable, $incrementMinutes, $minimumMinutes) {
        $minutes = (int) $minutes;
        if (!$billable || $minutes <= 0)
            return 0;

        $m = max($minutes, max(0, (int) $minimumMinutes));
        $inc = (int) $incrementMinutes;
        if ($inc > 1)
            $m = intdiv($m + $inc - 1, $inc) * $inc;
        return $m;
    }

    /** Amount in cents for a number of minutes at an hourly rate in cents, rounded half up. */
    static function amountCents($minutes, $hourlyRateCents) {
        $minutes = (int) $minutes;
        $rate = (int) $hourlyRateCents;
        if ($minutes <= 0 || $rate <= 0)
            return 0;
        // Integer half-up rounding of minutes * rate / 60.
        return intdiv($minutes * $rate * 2 + 60, 120);
    }

    /**
     * The hourly rate that applies to an entry: the entry's own rate snapshot,
     * else the organization's default, else the global default. Null if none is set.
     */
    static function resolveRate($entryRateCents, $orgDefaultCents = null, $globalDefaultCents = null) {
        foreach (array($entryRateCents, $orgDefaultCents, $globalDefaultCents) as $r) {
            if ($r !== null && $r !== '')
                return (int) $r;
        }
        return null;
    }

    /**
     * Applies rounding and prepaid draw-down to one organization's entries.
     *
     * @param array $entries  each: id, date (Y-m-d), minutes, billable, rate_cents
     * @param array $blocks   each: id, date (Y-m-d purchase date), minutes
     * @param array $settings increment, minimum (minutes)
     *
     * Entries are processed in date order (then id). Each draws from the oldest block,
     * bought on or before the entry's date, that has minutes left. An entry that outlasts
     * a block moves on to the next block, and anything not covered is charged.
     *
     * @return array {
     *   entries: id => {billable_minutes, prepaid_minutes, charged_minutes, rate_cents, amount_cents, blocks: blockId => minutes}
     *   blocks:  id => {minutes, used, remaining}
     *   totals:  {minutes, billable_minutes, prepaid_minutes, charged_minutes, amount_cents}
     * }
     */
    static function allocate(array $entries, array $blocks, array $settings) {
        $increment = isset($settings['increment']) ? (int) $settings['increment'] : 0;
        $minimum = isset($settings['minimum']) ? (int) $settings['minimum'] : 0;

        usort($entries, array(__CLASS__, 'byDateThenId'));
        usort($blocks, array(__CLASS__, 'byDateThenId'));

        $blockState = array();
        foreach ($blocks as $b) {
            $mins = max(0, (int) $b['minutes']);
            $blockState[$b['id']] = array('date' => $b['date'], 'minutes' => $mins, 'used' => 0, 'remaining' => $mins);
        }

        $out = array();
        $totals = array('minutes' => 0, 'billable_minutes' => 0, 'prepaid_minutes' => 0,
            'charged_minutes' => 0, 'amount_cents' => 0);

        foreach ($entries as $e) {
            $billableMins = self::billableMinutes($e['minutes'], !empty($e['billable']), $increment, $minimum);
            $rate = isset($e['rate_cents']) ? (int) $e['rate_cents'] : 0;

            $need = $billableMins;
            $drawn = array();
            foreach ($blockState as $id => &$b) {
                if ($need <= 0)
                    break;
                if ($b['remaining'] <= 0 || strcmp($b['date'], $e['date']) > 0)
                    continue;
                $take = min($need, $b['remaining']);
                $b['remaining'] -= $take;
                $b['used'] += $take;
                $drawn[$id] = $take;
                $need -= $take;
            }
            unset($b);

            $prepaid = $billableMins - $need;
            $amount = self::amountCents($need, $rate);
            $out[$e['id']] = array(
                'billable_minutes' => $billableMins,
                'prepaid_minutes'  => $prepaid,
                'charged_minutes'  => $need,
                'rate_cents'       => $rate,
                'amount_cents'     => $amount,
                'blocks'           => $drawn,
            );

            $totals['minutes'] += max(0, (int) $e['minutes']);
            $totals['billable_minutes'] += $billableMins;
            $totals['prepaid_minutes'] += $prepaid;
            $totals['charged_minutes'] += $need;
            $totals['amount_cents'] += $amount;
        }

        $blocksOut = array();
        foreach ($blockState as $id => $b)
            $blocksOut[$id] = array('minutes' => $b['minutes'], 'used' => $b['used'], 'remaining' => $b['remaining']);

        return array('entries' => $out, 'blocks' => $blocksOut, 'totals' => $totals);
    }

    private static function byDateThenId($a, $b) {
        $c = strcmp($a['date'], $b['date']);
        return $c !== 0 ? $c : ($a['id'] <=> $b['id']);
    }
}
