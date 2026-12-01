<?php
/**
 * Time entries: load, validate, create, update, delete, audit, and per-ticket totals.
 *
 * Every public method takes the acting Staff and enforces permissions itself, so the
 * AJAX controller (and later the mobile JSON endpoint) can't bypass them.
 * Output arrays hold no money fields unless the agent may view rates.
 */

class TTError extends Exception {
    public $status;
    public $fields;

    function __construct($message, $status = 400, array $fields = array()) {
        parent::__construct($message);
        $this->status = $status;
        $this->fields = $fields;
    }
}

class TTEntryService {

    const MAX_MINUTES = 1440;          // one entry can't exceed 24 hours
    const MAX_DESCRIPTION = 2000;

    /** Plugin config (PluginConfig), set by the plugin at bootstrap. */
    static $config;

    // ---- Settings ---------------------------------------------------------

    static function configValue($key, $default) {
        $v = self::$config ? self::$config->get($key) : null;
        return ($v === null || $v === '') ? $default : $v;
    }

    /** Billing settings for an organization, falling back to the plugin defaults. */
    static function orgSettings($orgId) {
        $row = $orgId ? db_fetch_array(db_query('SELECT * FROM ' . TTSchema::table('time_org_setting')
            . ' WHERE org_id=' . (int) $orgId)) : null;
        $pick = function ($col, $cfgKey, $default) use ($row) {
            if ($row && $row[$col] !== null)
                return (int) $row[$col];
            return (int) self::configValue($cfgKey, $default);
        };
        return array(
            'increment'        => $pick('increment_minutes', 'default_increment', 15),
            'minimum'          => $pick('minimum_minutes', 'default_minimum', 0),
            'default_rate_id'  => $row && $row['default_rate_id'] ? (int) $row['default_rate_id'] : self::globalDefaultRateId(),
            'qb_customer_name' => $row ? $row['qb_customer_name'] : '',
            // Managed-service clients: new entries start unticked; techs tick Billable for out-of-scope work.
            'default_billable' => $row && isset($row['default_billable']) ? (bool) $row['default_billable'] : true,
        );
    }

    /** Rate used when an organization has no default of its own (set on the Billing setup page). */
    static function globalDefaultRateId() {
        $c = new Config(TTSchema::CONFIG_NAMESPACE);
        $id = (int) $c->get('default_rate_id');
        return $id ?: null;
    }

    static function rates($includeInactive = false) {
        $sql = 'SELECT id, name, rate_cents, qb_item_name, active FROM ' . TTSchema::table('time_rate')
            . ($includeInactive ? '' : ' WHERE active=1') . ' ORDER BY name';
        $out = array();
        $res = db_query($sql);
        while ($res && ($r = db_fetch_array($res)))
            $out[(int) $r['id']] = $r;
        return $out;
    }

    // ---- Permissions --------------------------------------------------------

    static function caps($staff) {
        return array(
            'log'         => TTPermissions::can($staff, TTPermissions::LOG),
            'edit_others' => TTPermissions::can($staff, TTPermissions::EDIT_OTHERS),
            'view_rates'  => TTPermissions::can($staff, TTPermissions::VIEW_RATES),
            'reports'     => TTPermissions::can($staff, TTPermissions::EXPORT),
        );
    }

    /** Whether $staff may edit or delete $row. Billed entries are locked for everyone. */
    static function canModify(array $row, $staff, array $caps) {
        if (!empty($row['batch_id']))
            return false;
        if ((int) $row['staff_id'] === (int) $staff->getId())
            return $caps['log'] || $caps['edit_others'];
        return $caps['edit_others'];
    }

    // ---- Reading ------------------------------------------------------------

    static function ticketOrgId($ticket) {
        $owner = $ticket->getOwner();
        $orgId = $owner ? (int) $owner->getOrgId() : 0;
        return $orgId ?: null;
    }

    static function fetch($id) {
        return db_fetch_array(db_query('SELECT * FROM ' . TTSchema::table('time_entry') . ' WHERE id=' . (int) $id)) ?: null;
    }

    /** Everything the Time panel needs for one ticket, shaped by the agent's permissions. */
    static function ticketSummary($ticket, $staff) {
        $caps = self::caps($staff);
        $tid = (int) $ticket->getId();
        $orgId = self::ticketOrgId($ticket);
        $settings = self::orgSettings($orgId);
        $rates = self::rates(true);

        $E = TTSchema::table('time_entry');
        $res = db_query("SELECT e.*, s.firstname, s.lastname FROM $E e LEFT JOIN " . STAFF_TABLE
            . " s ON s.staff_id=e.staff_id WHERE e.ticket_id=$tid ORDER BY e.work_date DESC, e.id DESC");
        $rows = array();
        while ($res && ($r = db_fetch_array($res)))
            $rows[] = $r;

        $alloc = self::allocateForOrg($orgId, $settings, $tid, $rows);
        $blocks = self::prepaidBalance($orgId, $alloc);

        $entries = array();
        $totals = array('minutes' => 0, 'billable_minutes' => 0, 'amount_cents' => 0, 'prepaid_minutes' => 0);
        foreach ($rows as $r) {
            $a = isset($alloc['entries'][$r['id']]) ? $alloc['entries'][$r['id']] : null;
            $rate = $r['rate_id'] && isset($rates[$r['rate_id']]) ? $rates[$r['rate_id']] : null;
            $e = array(
                'id'               => (int) $r['id'],
                'work_date'        => $r['work_date'],
                'minutes'          => (int) $r['minutes'],
                'billable'         => (bool) $r['billable'],
                'billable_minutes' => $a ? $a['billable_minutes'] : 0,
                'prepaid_minutes'  => $a ? $a['prepaid_minutes'] : 0,
                'description'      => (string) $r['description'],
                'staff_id'         => (int) $r['staff_id'],
                'staff_name'       => trim($r['firstname'] . ' ' . $r['lastname']) ?: ('#' . $r['staff_id']),
                'rate_id'          => $r['rate_id'] ? (int) $r['rate_id'] : null,
                'rate_name'        => $rate ? $rate['name'] : null,
                'billed'           => !empty($r['batch_id']),
                'can_modify'       => self::canModify($r, $staff, $caps),
                'thread_entry_id'  => $r['thread_entry_id'] ? (int) $r['thread_entry_id'] : null,
            );
            if ($caps['view_rates']) {
                $e['rate_cents'] = $r['rate_cents'] !== null ? (int) $r['rate_cents'] : null;
                $e['amount_cents'] = $a ? $a['amount_cents'] : 0;
            }
            $entries[] = $e;

            $totals['minutes'] += $e['minutes'];
            $totals['billable_minutes'] += $e['billable_minutes'];
            $totals['prepaid_minutes'] += $e['prepaid_minutes'];
            if ($a)
                $totals['amount_cents'] += $a['amount_cents'];
        }
        if (!$caps['view_rates'])
            unset($totals['amount_cents']);

        $rateList = array();
        foreach ($rates as $rate) {
            if (!$rate['active'])
                continue;
            $item = array('id' => (int) $rate['id'], 'name' => $rate['name']);
            if ($caps['view_rates'])
                $item['rate_cents'] = (int) $rate['rate_cents'];
            $rateList[] = $item;
        }

        return array(
            'ticket_id' => $tid,
            'me'        => (int) $staff->getId(),
            'can'       => $caps,
            'rates'     => $rateList,
            'defaults'  => array(
                'rate_id'   => $settings['default_rate_id'],
                'increment' => $settings['increment'],
                'minimum'   => $settings['minimum'],
                'billable'  => $settings['default_billable'],
            ),
            'entries'   => $entries,
            'totals'    => $totals,
            'prepaid'   => $blocks,
            'timer'     => $caps['log'] ? self::timerState($ticket, $staff) : null,
        );
    }

    // ---- Timer --------------------------------------------------------------

    private static function timerRow($ticket, $staff) {
        return db_fetch_array(db_query('SELECT * FROM ' . TTSchema::table('time_timer')
            . ' WHERE staff_id=' . (int) $staff->getId() . ' AND ticket_id=' . (int) $ticket->getId())) ?: null;
    }

    /** {running, elapsed_seconds, minutes} for this agent on this ticket, or null if no timer. */
    static function timerState($ticket, $staff) {
        $t = self::timerRow($ticket, $staff);
        if (!$t)
            return null;
        $elapsed = (int) $t['elapsed_seconds'];
        if ($t['started_at'] !== null)
            $elapsed += max(0, time() - (int) $t['started_at']);
        return array('running' => $t['started_at'] !== null, 'elapsed_seconds' => $elapsed,
            'minutes' => TTTime::secondsToMinutes($elapsed));
    }

    /** $action: start | pause | resume | discard. */
    static function timer($ticket, $staff, $action) {
        if (!self::caps($staff)['log'])
            throw new TTError('You do not have permission to log time.', 403);

        $T = TTSchema::table('time_timer');
        $where = ' WHERE staff_id=' . (int) $staff->getId() . ' AND ticket_id=' . (int) $ticket->getId();
        $now = time();
        $row = self::timerRow($ticket, $staff);

        switch ($action) {
        case 'start':
        case 'resume':
            if (!$row) {
                db_query("INSERT INTO $T SET staff_id=" . (int) $staff->getId() . ', ticket_id=' . (int) $ticket->getId()
                    . ", started_at=$now, elapsed_seconds=0, updated=NOW()");
            } elseif ($row['started_at'] === null) {
                db_query("UPDATE $T SET started_at=$now, updated=NOW()$where");
            }
            break;
        case 'pause':
            if ($row && $row['started_at'] !== null)
                // Signed arithmetic: started_at is unsigned, and if the clock stepped back,
                // "$now - started_at" would be an out-of-range error in MySQL/MariaDB.
                db_query("UPDATE $T SET elapsed_seconds=elapsed_seconds + GREATEST(0, CAST($now AS SIGNED) - CAST(started_at AS SIGNED)),"
                    . " started_at=NULL, updated=NOW()$where");
            break;
        case 'discard':
            self::clearTimer($ticket, $staff);
            break;
        default:
            throw new TTError('Unknown timer action.', 404);
        }
    }

    static function clearTimer($ticket, $staff) {
        db_query('DELETE FROM ' . TTSchema::table('time_timer') . ' WHERE staff_id=' . (int) $staff->getId()
            . ' AND ticket_id=' . (int) $ticket->getId());
    }

    // ---- Time logged with a reply or internal note ----------------------------

    /**
     * Called on threadentry.created. Logs time if the agent filled in the "Log time" box on
     * the reply or note form that created $entry. Never blocks the reply: problems are logged.
     */
    static function logFromThreadEntry($entry) {
        global $thisstaff, $ost;
        static $done = false;

        if ($done || !$thisstaff || empty($_POST['tt_time']) || !in_array($_POST['a'] ?? '', array('reply', 'postnote')))
            return;
        if (!in_array($entry->getType(), array('R', 'N')) || (int) $entry->getStaffId() !== (int) $thisstaff->getId())
            return;
        $thread = $entry->getThread();
        $ticket = $thread ? $thread->getObject() : null;
        if (!$ticket instanceof Ticket || (int) $ticket->getId() !== (int) ($_POST['id'] ?? 0))
            return;
        $done = true;

        $minutes = TTTime::parse($_POST['tt_time']);
        $desc = trim((string) ($_POST['tt_description'] ?? ''));
        if ($desc === '') {
            $text = trim(preg_replace('/\s+/u', ' ', Format::html2text((string) $entry->getBody())));
            $desc = ($entry->getType() == 'R' ? 'Reply: ' : 'Note: ') . mb_substr($text, 0, 200);
        }
        try {
            self::create($ticket, $thisstaff, array(
                'work_date'       => date('Y-m-d'),
                'minutes'         => $minutes === null ? '' : (string) $minutes,
                'billable'        => !empty($_POST['tt_billable']),
                'rate_id'         => $_POST['tt_rate_id'] ?? '',
                'description'     => $desc,
                'from_timer'      => !empty($_POST['tt_from_timer']),
            ), $entry->getId());
        } catch (Throwable $e) {
            // The reply is already saved; record why the time wasn't, and carry on.
            $fields = $e instanceof TTError ? ' ' . json_encode($e->fields) : '';
            if ($ost)
                $ost->logWarning('Time Tracking', sprintf('Time not logged on ticket #%s by %s: %s%s',
                    $ticket->getNumber(), $thisstaff->getUserName(), $e->getMessage(), $fields), false);
        }
    }

    /**
     * Runs the billing calculator over the organization's entries so prepaid draw-down
     * is correct across all of its tickets. Tickets with no organization get no blocks.
     */
    static function allocateForOrg($orgId, array $settings, $ticketId, array $ticketRows) {
        $E = TTSchema::table('time_entry');
        $rows = $ticketRows;
        if ($orgId) {
            $rows = array();
            $res = db_query("SELECT id, work_date, minutes, billable, rate_cents FROM $E WHERE org_id=" . (int) $orgId);
            while ($res && ($r = db_fetch_array($res)))
                $rows[] = $r;
        }
        $entries = array();
        foreach ($rows as $r) {
            $entries[] = array('id' => (int) $r['id'], 'date' => $r['work_date'], 'minutes' => (int) $r['minutes'],
                'billable' => (bool) $r['billable'], 'rate_cents' => (int) $r['rate_cents']);
        }
        $blocks = array();
        if ($orgId) {
            $res = db_query('SELECT id, purchased_date, minutes FROM ' . TTSchema::table('time_prepaid_block')
                . ' WHERE org_id=' . (int) $orgId);
            while ($res && ($b = db_fetch_array($res)))
                $blocks[] = array('id' => (int) $b['id'], 'date' => $b['purchased_date'], 'minutes' => (int) $b['minutes']);
        }
        return TTBillingCalculator::allocate($entries, $blocks, $settings);
    }

    static function prepaidBalance($orgId, array $alloc) {
        if (!$orgId || !$alloc['blocks'])
            return null;
        $bought = $used = 0;
        foreach ($alloc['blocks'] as $b) {
            $bought += $b['minutes'];
            $used += $b['used'];
        }
        $lowMinutes = (int) round((float) self::configValue('low_balance_hours', 2) * 60);
        return TTReport::prepaidRow($bought, $used, $lowMinutes);
    }

    // ---- Writing ------------------------------------------------------------

    /** Validates input and returns clean column values. Throws TTError with per-field messages. */
    private static function clean(array $in, $existing = null) {
        $errors = array();
        $out = array();

        $minutes = isset($in['minutes']) ? trim((string) $in['minutes']) : '';
        if ($minutes === '' || !ctype_digit($minutes) || (int) $minutes < 1)
            $errors['minutes'] = 'Enter the time in minutes (1 or more).';
        elseif ((int) $minutes > self::MAX_MINUTES)
            $errors['minutes'] = 'One entry can be at most 24 hours.';
        else
            $out['minutes'] = (int) $minutes;

        $date = isset($in['work_date']) ? trim((string) $in['work_date']) : '';
        $d = DateTime::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date)
            $errors['work_date'] = 'Enter a valid date.';
        elseif ($date > date('Y-m-d', time() + 86400) || $date < '2000-01-01')
            $errors['work_date'] = 'The date is out of range.';
        else
            $out['work_date'] = $date;

        $desc = isset($in['description']) ? trim((string) $in['description']) : '';
        if (mb_strlen($desc) > self::MAX_DESCRIPTION)
            $errors['description'] = 'The description is too long (2,000 characters at most).';
        $out['description'] = $desc;

        $out['billable'] = !empty($in['billable']) && $in['billable'] !== 'false' && $in['billable'] !== '0' ? 1 : 0;

        $rateId = isset($in['rate_id']) && $in['rate_id'] !== '' ? $in['rate_id'] : null;
        if ($rateId !== null) {
            $rates = self::rates(true);
            $keepsOld = $existing && (int) $existing['rate_id'] === (int) $rateId;
            if (!ctype_digit((string) $rateId) || !isset($rates[(int) $rateId])
                    || (!$rates[(int) $rateId]['active'] && !$keepsOld))
                $errors['rate_id'] = 'Choose a valid rate.';
            else
                $out['rate_id'] = (int) $rateId;
        } else {
            $out['rate_id'] = null;
        }

        if ($errors)
            throw new TTError('Please fix the highlighted fields.', 400, $errors);
        return $out;
    }

    /** $threadEntryId is only passed internally (reply/note hook), never taken from request input. */
    static function create($ticket, $staff, array $in, $threadEntryId = null) {
        $caps = self::caps($staff);
        if (!$caps['log'])
            throw new TTError('You do not have permission to log time.', 403);

        $v = self::clean($in);
        $orgId = self::ticketOrgId($ticket);
        if ($v['rate_id'] === null) {
            $s = self::orgSettings($orgId);
            $v['rate_id'] = $s['default_rate_id'];
        }
        $v['rate_cents'] = self::rateCents($v['rate_id']);

        $threadEntryId = $threadEntryId ? (int) $threadEntryId : null;

        $sql = 'INSERT INTO ' . TTSchema::table('time_entry') . ' SET '
            . 'ticket_id=' . (int) $ticket->getId()
            . ', staff_id=' . (int) $staff->getId()
            . ', org_id=' . ($orgId ? (int) $orgId : 'NULL')
            . ', thread_entry_id=' . ($threadEntryId ?: 'NULL')
            . self::setClause($v) . ', created=NOW(), updated=NOW()';
        if (!db_query($sql))
            throw new TTError('Could not save the time entry.', 500);

        $id = db_insert_id();
        $row = self::fetch($id);
        self::audit($id, $staff, 'create', null, $row);

        // Time that came from the timer has now been logged; the timer is done.
        if (!empty($in['from_timer']) && $in['from_timer'] !== '0')
            self::clearTimer($ticket, $staff);
        return $row;
    }

    static function update($ticket, $staff, $id, array $in) {
        $row = self::loadForChange($ticket, $staff, $id);
        $v = self::clean($in, $row);
        // Keep the original rate snapshot unless the rate itself was changed.
        $v['rate_cents'] = ((int) $v['rate_id'] === (int) $row['rate_id'] && $row['rate_cents'] !== null)
            ? (int) $row['rate_cents'] : self::rateCents($v['rate_id']);

        $sql = 'UPDATE ' . TTSchema::table('time_entry') . ' SET updated=NOW()' . self::setClause($v)
            . ' WHERE id=' . (int) $id . ' AND batch_id IS NULL';
        if (!db_query($sql))
            throw new TTError('Could not save the time entry.', 500);

        $new = self::fetch($id);
        self::audit($id, $staff, 'update', $row, $new);
        return $new;
    }

    static function delete($ticket, $staff, $id) {
        $row = self::loadForChange($ticket, $staff, $id);
        if (!db_query('DELETE FROM ' . TTSchema::table('time_entry') . ' WHERE id=' . (int) $id . ' AND batch_id IS NULL'))
            throw new TTError('Could not delete the time entry.', 500);
        self::audit($id, $staff, 'delete', $row, null);
        return true;
    }

    private static function loadForChange($ticket, $staff, $id) {
        $row = self::fetch($id);
        if (!$row || (int) $row['ticket_id'] !== (int) $ticket->getId())
            throw new TTError('Time entry not found.', 404);
        if (!empty($row['batch_id']))
            throw new TTError('This entry has been billed. Undo the billing batch before changing it.', 409);
        if (!self::canModify($row, $staff, self::caps($staff)))
            throw new TTError('You do not have permission to change this entry.', 403);
        return $row;
    }

    private static function rateCents($rateId) {
        if (!$rateId)
            return null;
        $r = db_result(db_query('SELECT rate_cents FROM ' . TTSchema::table('time_rate') . ' WHERE id=' . (int) $rateId));
        return $r === false || $r === null ? null : (int) $r;
    }

    private static function setClause(array $v) {
        return ', work_date=' . db_input($v['work_date'])
            . ', minutes=' . (int) $v['minutes']
            . ', description=' . db_input($v['description'])
            . ', billable=' . (int) $v['billable']
            . ', rate_id=' . ($v['rate_id'] ? (int) $v['rate_id'] : 'NULL')
            . ', rate_cents=' . ($v['rate_cents'] !== null ? (int) $v['rate_cents'] : 'NULL');
    }

    private static function audit($entryId, $staff, $action, $old, $new) {
        $enc = function ($r) {
            return $r === null ? 'NULL' : db_input(json_encode($r, JSON_UNESCAPED_UNICODE));
        };
        db_query('INSERT INTO ' . TTSchema::table('time_audit') . ' SET entry_id=' . (int) $entryId
            . ', staff_id=' . (int) $staff->getId() . ', action=' . db_input($action)
            . ', old_value=' . $enc($old) . ', new_value=' . $enc($new) . ', created=NOW()');
    }
}
