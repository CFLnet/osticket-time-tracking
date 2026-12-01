<?php
/**
 * Report shaping: grouping entries by organization with totals, filter checks and the
 * prepaid balance row. Pure PHP with no osTicket dependencies, so it can be unit tested.
 * Time is integer minutes, money is integer cents.
 */
class TTReport {

    const NO_ORG_NAME = 'No organization';

    /** Totals keys summed for every group and for the whole report. */
    static $sumKeys = array('minutes', 'billable_minutes', 'prepaid_minutes', 'charged_minutes', 'amount_cents');

    /**
     * Groups report entries by organization.
     *
     * @param array $entries each: org_id (int|null), org_name, work_date, id, and the
     *                       $sumKeys values. Other keys are passed through untouched.
     * @return array {orgs: [{org_id, org_name, entries, totals}], totals, count}
     *         Organizations sorted by name ("No organization" last), entries by date then id.
     */
    static function group(array $entries) {
        $groups = array();
        foreach ($entries as $e) {
            $key = $e['org_id'] ? (int) $e['org_id'] : 0;
            if (!isset($groups[$key])) {
                $groups[$key] = array(
                    'org_id'   => $key ?: null,
                    'org_name' => $key ? (string) $e['org_name'] : self::NO_ORG_NAME,
                    'entries'  => array(),
                    'totals'   => self::zeroTotals(),
                );
            }
            $groups[$key]['entries'][] = $e;
            $groups[$key]['totals'] = self::add($groups[$key]['totals'], $e);
        }

        uasort($groups, function ($a, $b) {
            if (!$a['org_id'] !== !$b['org_id'])
                return $a['org_id'] ? -1 : 1;       // "No organization" last
            $c = strcasecmp($a['org_name'], $b['org_name']);
            return $c !== 0 ? $c : ($a['org_id'] <=> $b['org_id']);
        });

        $totals = self::zeroTotals();
        foreach ($groups as &$g) {
            usort($g['entries'], function ($a, $b) {
                $c = strcmp($a['work_date'], $b['work_date']);
                return $c !== 0 ? $c : ((int) $a['id'] <=> (int) $b['id']);
            });
            $totals = self::add($totals, $g['totals']);
        }
        unset($g);

        return array('orgs' => array_values($groups), 'totals' => $totals, 'count' => count($entries));
    }

    static function zeroTotals() {
        return array_fill_keys(self::$sumKeys, 0);
    }

    private static function add(array $totals, array $row) {
        foreach (self::$sumKeys as $k)
            $totals[$k] += isset($row[$k]) ? (int) $row[$k] : 0;
        return $totals;
    }

    /** Removes money from a grouped report, for agents who can't view rates and amounts. */
    static function withoutMoney(array $report) {
        unset($report['totals']['amount_cents']);
        foreach ($report['orgs'] as &$g) {
            unset($g['totals']['amount_cents']);
            foreach ($g['entries'] as &$e)
                unset($e['amount_cents'], $e['rate_cents']);
            unset($e);
        }
        unset($g);
        return $report;
    }

    /**
     * Checks report filters. Dates are Y-m-d or empty; org is empty (all), "none"
     * (no organization) or an id; staff is empty (all) or an id.
     * Returns [clean filters, field errors].
     */
    static function cleanFilters(array $in) {
        $errors = array();
        $out = array('from' => '', 'to' => '', 'org' => '', 'staff' => '');

        foreach (array('from', 'to') as $k) {
            $v = trim((string) ($in[$k] ?? ''));
            if ($v === '')
                continue;
            $d = DateTime::createFromFormat('!Y-m-d', $v);
            if (!$d || $d->format('Y-m-d') !== $v)
                $errors[$k] = 'Enter a valid date.';
            else
                $out[$k] = $v;
        }
        if ($out['from'] !== '' && $out['to'] !== '' && $out['from'] > $out['to'])
            $errors['to'] = 'The end date is before the start date.';

        $org = trim((string) ($in['org'] ?? ''));
        if ($org === 'none' || $org === '')
            $out['org'] = $org;
        elseif (ctype_digit($org) && (int) $org > 0)
            $out['org'] = (string) (int) $org;
        else
            $errors['org'] = 'Choose an organization.';

        $staff = trim((string) ($in['staff'] ?? ''));
        if ($staff === '')
            $out['staff'] = '';
        elseif (ctype_digit($staff) && (int) $staff > 0)
            $out['staff'] = (string) (int) $staff;
        else
            $errors['staff'] = 'Choose an agent.';

        return array($out, $errors);
    }

    /** Whether an entry (work_date, staff_id, org_id) matches clean filters. */
    static function matches(array $e, array $f) {
        if ($f['from'] !== '' && strcmp($e['work_date'], $f['from']) < 0)
            return false;
        if ($f['to'] !== '' && strcmp($e['work_date'], $f['to']) > 0)
            return false;
        if ($f['staff'] !== '' && (int) $e['staff_id'] !== (int) $f['staff'])
            return false;
        if ($f['org'] === 'none' && !empty($e['org_id']))
            return false;
        if ($f['org'] !== '' && $f['org'] !== 'none' && (int) $e['org_id'] !== (int) $f['org'])
            return false;
        return true;
    }

    /** One prepaid balance row: bought, used and left, and whether it's under the low mark. */
    static function prepaidRow($boughtMinutes, $usedMinutes, $lowMinutes) {
        $bought = (int) $boughtMinutes;
        $used = (int) $usedMinutes;
        $left = $bought - $used;
        return array('bought_minutes' => $bought, 'used_minutes' => $used,
            'remaining_minutes' => $left, 'low' => $left < (int) $lowMinutes);
    }
}
