<?php
/**
 * Billing setup for admins: service rates, organization billing settings, prepaid blocks,
 * and the default rate for organizations without one. Every method requires an osTicket admin.
 */
class TTAdminService {

    const MAX_RATE_CENTS = 10000000;     // $100,000/hr
    const MAX_INCREMENT = 240;
    const MAX_MINIMUM = 480;
    const MAX_BLOCK_HOURS = 10000;

    static function requireAdmin($staff) {
        if (!$staff || !$staff->isAdmin())
            throw new TTError('Only administrators can change billing setup.', 403);
    }

    /** "125", "125.5", "$1,250.00" -> cents. Null if unreadable or negative. */
    static function parseMoney($text) {
        $s = str_replace(array('$', ',', ' '), '', trim((string) $text));
        if (!preg_match('/^\d+(\.\d{1,2})?$/', $s))
            return null;
        list($whole, $frac) = array_pad(explode('.', $s), 2, '');
        return (int) $whole * 100 + (int) str_pad($frac, 2, '0');
    }

    /** "10", "2.5" hours -> minutes. Null if unreadable or not positive. */
    static function parseHours($text) {
        $s = trim((string) $text);
        if (!preg_match('/^\d*\.?\d+$/', $s) || (float) $s <= 0)
            return null;
        return (int) round((float) $s * 60);
    }

    // ---- Reading ------------------------------------------------------------

    static function data($staff) {
        self::requireAdmin($staff);
        $rates = array();
        foreach (TTEntryService::rates(true) as $r) {
            $rates[] = array('id' => (int) $r['id'], 'name' => $r['name'], 'rate_cents' => (int) $r['rate_cents'],
                'qb_item_name' => $r['qb_item_name'], 'active' => (bool) $r['active']);
        }

        $blocksByOrg = array();
        $res = db_query('SELECT * FROM ' . TTSchema::table('time_prepaid_block') . ' ORDER BY purchased_date, id');
        while ($res && ($b = db_fetch_array($res)))
            $blocksByOrg[(int) $b['org_id']][] = $b;

        $orgs = array();
        $res = db_query('SELECT o.id, o.name, s.default_rate_id, s.increment_minutes, s.minimum_minutes, s.qb_customer_name, s.default_billable FROM '
            . ORGANIZATION_TABLE . ' o LEFT JOIN ' . TTSchema::table('time_org_setting') . ' s ON s.org_id=o.id ORDER BY o.name');
        while ($res && ($o = db_fetch_array($res))) {
            $id = (int) $o['id'];
            $org = array(
                'id'                => $id,
                'name'              => $o['name'],
                'default_rate_id'   => $o['default_rate_id'] ? (int) $o['default_rate_id'] : null,
                'increment_minutes' => $o['increment_minutes'] !== null ? (int) $o['increment_minutes'] : null,
                'minimum_minutes'   => $o['minimum_minutes'] !== null ? (int) $o['minimum_minutes'] : null,
                'qb_customer_name'  => (string) $o['qb_customer_name'],
                'default_billable'  => $o['default_billable'] === null ? true : (bool) $o['default_billable'],
                'blocks'            => array(),
                'prepaid'           => null,
            );
            if (!empty($blocksByOrg[$id])) {
                $alloc = TTEntryService::allocateForOrg($id, TTEntryService::orgSettings($id), null, array());
                $org['prepaid'] = TTEntryService::prepaidBalance($id, $alloc);
                foreach ($blocksByOrg[$id] as $b) {
                    $used = isset($alloc['blocks'][$b['id']]) ? $alloc['blocks'][$b['id']]['used'] : 0;
                    $org['blocks'][] = array('id' => (int) $b['id'], 'minutes' => (int) $b['minutes'],
                        'used_minutes' => $used, 'purchased_date' => $b['purchased_date'], 'notes' => (string) $b['notes']);
                }
            }
            $orgs[] = $org;
        }

        return array(
            'rates'           => $rates,
            'orgs'            => $orgs,
            'default_rate_id' => TTEntryService::globalDefaultRateId(),
            'plugin_defaults' => array(
                'increment' => (int) TTEntryService::configValue('default_increment', 15),
                'minimum'   => (int) TTEntryService::configValue('default_minimum', 0),
                'low_hours' => (float) TTEntryService::configValue('low_balance_hours', 2),
            ),
        );
    }

    // ---- Rates --------------------------------------------------------------

    static function saveRate($staff, $id, array $in) {
        self::requireAdmin($staff);
        $errors = array();
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 128)
            $errors['name'] = 'Enter a name (up to 128 characters).';
        $cents = self::parseMoney($in['rate'] ?? '');
        if ($cents === null || $cents > self::MAX_RATE_CENTS)
            $errors['rate'] = 'Enter an hourly price such as 125 or 125.50.';
        $qb = trim((string) ($in['qb_item_name'] ?? ''));
        if (mb_strlen($qb) > 255)
            $errors['qb_item_name'] = 'The QuickBooks name is too long.';
        $active = !empty($in['active']) && $in['active'] !== '0' ? 1 : 0;

        $T = TTSchema::table('time_rate');
        $dupe = db_result(db_query("SELECT id FROM $T WHERE name=" . db_input($name) . ($id ? ' AND id<>' . (int) $id : '')));
        if ($dupe)
            $errors['name'] = 'Another rate already has this name.';
        if ($id && !db_result(db_query("SELECT id FROM $T WHERE id=" . (int) $id)))
            throw new TTError('Rate not found.', 404);
        if ($errors)
            throw new TTError('Please fix the highlighted fields.', 400, $errors);

        $set = 'name=' . db_input($name) . ', rate_cents=' . (int) $cents . ', qb_item_name=' . db_input($qb)
            . ', active=' . $active . ', updated=NOW()';
        if ($id)
            db_query("UPDATE $T SET $set WHERE id=" . (int) $id);
        else
            db_query("INSERT INTO $T SET $set, created=NOW()");
        // Existing time entries keep the rate they were logged at (rate_cents snapshot).
    }

    static function setDefaultRate($staff, $rateId) {
        self::requireAdmin($staff);
        $rateId = (int) $rateId;
        if ($rateId && !db_result(db_query('SELECT id FROM ' . TTSchema::table('time_rate') . " WHERE id=$rateId AND active=1")))
            throw new TTError('Choose an active rate.', 400, array('default_rate_id' => 'Choose an active rate.'));
        $c = new Config(TTSchema::CONFIG_NAMESPACE);
        $c->set('default_rate_id', $rateId ?: '');
    }

    // ---- Organization settings ------------------------------------------------

    static function saveOrg($staff, $orgId, array $in) {
        self::requireAdmin($staff);
        $orgId = (int) $orgId;
        if (!db_result(db_query('SELECT id FROM ' . ORGANIZATION_TABLE . " WHERE id=$orgId")))
            throw new TTError('Organization not found.', 404);

        $errors = array();
        $num = function ($key, $max, $label) use ($in, &$errors) {
            $v = trim((string) ($in[$key] ?? ''));
            if ($v === '')
                return null;   // use the plugin default
            if (!ctype_digit($v) || (int) $v > $max) {
                $errors[$key] = "$label must be a whole number of minutes from 0 to $max, or empty for the default.";
                return null;
            }
            return (int) $v;
        };
        $increment = $num('increment_minutes', self::MAX_INCREMENT, 'Increment');
        $minimum = $num('minimum_minutes', self::MAX_MINIMUM, 'Minimum');

        $rateId = trim((string) ($in['default_rate_id'] ?? ''));
        if ($rateId !== '' && !db_result(db_query('SELECT id FROM ' . TTSchema::table('time_rate') . ' WHERE id=' . (int) $rateId)))
            $errors['default_rate_id'] = 'Choose a valid rate.';
        $qb = trim((string) ($in['qb_customer_name'] ?? ''));
        if (mb_strlen($qb) > 255)
            $errors['qb_customer_name'] = 'The QuickBooks name is too long.';
        if ($errors)
            throw new TTError('Please fix the highlighted fields.', 400, $errors);
        // New time billable by default unless explicitly turned off (managed-service clients).
        $billable = !isset($in['default_billable']) || !in_array((string) $in['default_billable'], array('0', '', 'false'), true) ? 1 : 0;

        $nul = function ($v) { return $v === null || $v === '' ? 'NULL' : (int) $v; };
        db_query('REPLACE INTO ' . TTSchema::table('time_org_setting') . " SET org_id=$orgId"
            . ', default_rate_id=' . $nul($rateId) . ', increment_minutes=' . $nul($increment)
            . ', minimum_minutes=' . $nul($minimum) . ', qb_customer_name=' . db_input($qb)
            . ', default_billable=' . $billable . ', updated=NOW()');
    }

    // ---- Prepaid blocks -----------------------------------------------------

    static function addBlock($staff, $orgId, array $in) {
        self::requireAdmin($staff);
        $orgId = (int) $orgId;
        if (!db_result(db_query('SELECT id FROM ' . ORGANIZATION_TABLE . " WHERE id=$orgId")))
            throw new TTError('Organization not found.', 404, array('org_id' => 'Choose an organization.'));

        $errors = array();
        $minutes = self::parseHours($in['hours'] ?? '');
        if ($minutes === null || $minutes > self::MAX_BLOCK_HOURS * 60)
            $errors['hours'] = 'Enter the hours bought, such as 10 or 2.5.';
        $date = trim((string) ($in['purchased_date'] ?? ''));
        $d = DateTime::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date)
            $errors['purchased_date'] = 'Enter the date the hours were bought.';
        $notes = trim((string) ($in['notes'] ?? ''));
        if (mb_strlen($notes) > 2000)
            $errors['notes'] = 'The notes are too long.';
        if ($errors)
            throw new TTError('Please fix the highlighted fields.', 400, $errors);

        db_query('INSERT INTO ' . TTSchema::table('time_prepaid_block') . " SET org_id=$orgId, minutes=" . (int) $minutes
            . ', purchased_date=' . db_input($date) . ', notes=' . db_input($notes)
            . ', staff_id=' . (int) $staff->getId() . ', created=NOW()');
    }

    static function deleteBlock($staff, $blockId) {
        self::requireAdmin($staff);
        db_query('DELETE FROM ' . TTSchema::table('time_prepaid_block') . ' WHERE id=' . (int) $blockId);
        if (!db_affected_rows())
            throw new TTError('Prepaid block not found.', 404);
    }
}
