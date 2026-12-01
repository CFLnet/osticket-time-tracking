<?php
/**
 * Reports: unbilled time (filtered by dates, organization and agent) and prepaid balances.
 *
 * Needs the "Run billing exports" permission (admins always have it). Amounts and rates are
 * only included for agents who may view rates. The billing math runs over each organization's
 * full history, so prepaid draw-down matches the ticket panel and the billing setup page.
 */
class TTReportService {

    static function requireAccess($staff) {
        if (!TTPermissions::can($staff, TTPermissions::EXPORT))
            throw new TTError('You do not have permission to run time reports.', 403);
    }

    static function canViewMoney($staff) {
        return TTPermissions::can($staff, TTPermissions::VIEW_RATES);
    }

    /** Organizations and agents for the filter menus. */
    static function options($staff) {
        self::requireAccess($staff);
        $orgs = array();
        $res = db_query('SELECT id, name FROM ' . ORGANIZATION_TABLE . ' ORDER BY name');
        while ($res && ($o = db_fetch_array($res)))
            $orgs[] = array('id' => (int) $o['id'], 'name' => $o['name']);

        $agents = array();
        $res = db_query('SELECT staff_id, firstname, lastname, isactive FROM ' . STAFF_TABLE . ' ORDER BY firstname, lastname');
        while ($res && ($s = db_fetch_array($res)))
            $agents[] = array('id' => (int) $s['staff_id'], 'name' => self::staffName($s), 'active' => (bool) $s['isactive']);

        return array('orgs' => $orgs, 'agents' => $agents);
    }

    // ---- Unbilled time ----------------------------------------------------------

    static function unbilled($staff, array $in) {
        self::requireAccess($staff);
        $f = self::filters($in);
        $report = TTReport::group(self::entries($f));
        $money = self::canViewMoney($staff);
        if (!$money)
            $report = TTReport::withoutMoney($report);

        return array(
            'can'     => array('view_rates' => $money, 'export' => $money),
            'filters' => $f,
            'report'  => $report,
        );
    }

    /** Clean report filters, or a TTError with field messages. */
    static function filters(array $in) {
        list($f, $errors) = TTReport::cleanFilters($in);
        if ($errors)
            throw new TTError('Please fix the highlighted filters.', 400, $errors);
        return $f;
    }

    /**
     * Unbilled entries matching clean filters, with billing math applied and QuickBooks names.
     * Includes money: callers must check permissions (unbilled() strips it, exports require it).
     */
    static function entries(array $f) {
        $where = array('e.batch_id IS NULL');
        if ($f['from'] !== '')
            $where[] = 'e.work_date >= ' . db_input($f['from']);
        if ($f['to'] !== '')
            $where[] = 'e.work_date <= ' . db_input($f['to']);
        if ($f['staff'] !== '')
            $where[] = 'e.staff_id = ' . (int) $f['staff'];
        if ($f['org'] === 'none')
            $where[] = 'e.org_id IS NULL';
        elseif ($f['org'] !== '')
            $where[] = 'e.org_id = ' . (int) $f['org'];

        $E = TTSchema::table('time_entry');
        $res = db_query('SELECT e.*, t.number AS ticket_number, c.subject AS ticket_subject,'
            . ' s.firstname, s.lastname, o.name AS org_name, os.qb_customer_name'
            . " FROM $E e"
            . ' LEFT JOIN ' . TICKET_TABLE . ' t ON t.ticket_id = e.ticket_id'
            . ' LEFT JOIN ' . TABLE_PREFIX . 'ticket__cdata c ON c.ticket_id = e.ticket_id'
            . ' LEFT JOIN ' . STAFF_TABLE . ' s ON s.staff_id = e.staff_id'
            . ' LEFT JOIN ' . ORGANIZATION_TABLE . ' o ON o.id = e.org_id'
            . ' LEFT JOIN ' . TTSchema::table('time_org_setting') . ' os ON os.org_id = e.org_id'
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY e.work_date, e.id');

        $byOrg = array();
        while ($res && ($r = db_fetch_array($res)))
            $byOrg[$r['org_id'] ? (int) $r['org_id'] : 0][] = $r;

        $rates = TTEntryService::rates(true);
        $entries = array();
        foreach ($byOrg as $orgId => $rows) {
            // Prepaid draw-down depends on the organization's whole history, billed or not.
            $alloc = TTEntryService::allocateForOrg($orgId ?: null, TTEntryService::orgSettings($orgId ?: null), null, $rows);
            foreach ($rows as $r) {
                $a = isset($alloc['entries'][$r['id']]) ? $alloc['entries'][$r['id']] : null;
                $rate = $r['rate_id'] && isset($rates[$r['rate_id']]) ? $rates[$r['rate_id']] : null;
                $entries[] = array(
                    'id'               => (int) $r['id'],
                    'work_date'        => $r['work_date'],
                    'ticket_id'        => (int) $r['ticket_id'],
                    'ticket_number'    => (string) $r['ticket_number'],
                    'ticket_subject'   => (string) $r['ticket_subject'],
                    'staff_id'         => (int) $r['staff_id'],
                    'staff_name'       => self::staffName($r),
                    'org_id'           => $orgId ?: null,
                    'org_name'         => (string) $r['org_name'],
                    'qb_customer'      => (string) $r['qb_customer_name'],
                    'description'      => (string) $r['description'],
                    'billable'         => (bool) $r['billable'],
                    'minutes'          => (int) $r['minutes'],
                    'billable_minutes' => $a ? $a['billable_minutes'] : 0,
                    'prepaid_minutes'  => $a ? $a['prepaid_minutes'] : 0,
                    'charged_minutes'  => $a ? $a['charged_minutes'] : 0,
                    'rate_name'        => $rate ? $rate['name'] : null,
                    'qb_item'          => $rate ? (string) $rate['qb_item_name'] : '',
                    'rate_cents'       => $r['rate_cents'] !== null ? (int) $r['rate_cents'] : null,
                    'amount_cents'     => $a ? $a['amount_cents'] : 0,
                );
            }
        }
        return $entries;
    }

    // ---- Prepaid balances -------------------------------------------------------

    static function prepaid($staff) {
        self::requireAccess($staff);
        $lowHours = (float) TTEntryService::configValue('low_balance_hours', 2);
        $lowMinutes = (int) round($lowHours * 60);

        $blocksByOrg = array();
        $res = db_query('SELECT * FROM ' . TTSchema::table('time_prepaid_block') . ' ORDER BY purchased_date, id');
        while ($res && ($b = db_fetch_array($res)))
            $blocksByOrg[(int) $b['org_id']][] = $b;

        $orgs = array();
        if ($blocksByOrg) {
            $res = db_query('SELECT id, name FROM ' . ORGANIZATION_TABLE . ' WHERE id IN ('
                . implode(',', array_map('intval', array_keys($blocksByOrg))) . ') ORDER BY name');
            while ($res && ($o = db_fetch_array($res))) {
                $id = (int) $o['id'];
                $alloc = TTEntryService::allocateForOrg($id, TTEntryService::orgSettings($id), null, array());
                $bought = $used = 0;
                $last = null;
                foreach ($blocksByOrg[$id] as $b) {
                    $bought += (int) $b['minutes'];
                    $used += isset($alloc['blocks'][$b['id']]) ? $alloc['blocks'][$b['id']]['used'] : 0;
                    $last = $b['purchased_date'];
                }
                $orgs[] = array('org_id' => $id, 'org_name' => $o['name'], 'blocks' => count($blocksByOrg[$id]),
                    'last_purchased' => $last) + TTReport::prepaidRow($bought, $used, $lowMinutes);
            }
        }

        return array('low_hours' => $lowHours, 'orgs' => $orgs);
    }

    private static function staffName(array $r) {
        $name = trim($r['firstname'] . ' ' . $r['lastname']);
        return $name !== '' ? $name : ('#' . (isset($r['staff_id']) ? $r['staff_id'] : '?'));
    }
}
