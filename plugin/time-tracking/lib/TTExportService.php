<?php
/**
 * Billing exports and billed batches.
 *
 * Exporting builds a file from the unbilled entries matching the report filters. With
 * "mark as billed", the entries get a batch_id in the same transaction that stores the file,
 * so they never export twice and a batch can be downloaded again exactly as it was.
 * Undoing a batch clears batch_id on its entries (they show as unbilled again) and keeps the
 * batch, marked undone. Every billed/unbilled change writes a time_audit row.
 *
 * Needs "Run billing exports" and "View rates and amounts" (the files contain amounts).
 */
class TTExportService {

    static function requireAccess($staff) {
        TTReportService::requireAccess($staff);
        if (!TTReportService::canViewMoney($staff))
            throw new TTError('Exports contain rates and amounts, so they also need the "View rates and amounts" permission.', 403);
    }

    /**
     * $in: report filters (from, to, org, staff), format, export options, mark_billed, and
     * expect: the comma-separated entry ids the agent was looking at. If the matching entries
     * changed since then, nothing is exported (409), so the file always matches the screen.
     *
     * Returns {filename, content, batch (or null), summary}.
     */
    static function export($staff, array $in) {
        self::requireAccess($staff);
        $f = TTReportService::filters($in);
        list($opts, $errors) = TTExport::cleanOptions((string) ($in['format'] ?? ''), $in, date('Y-m-d'));
        if ($errors)
            throw new TTError('Please fix the highlighted export options.', 400, $errors);
        $mark = !empty($in['mark_billed']) && $in['mark_billed'] !== '0';

        $locked = false;
        if ($mark) {
            db_query('START TRANSACTION');
            $locked = true;
        }
        try {
            $entries = TTReportService::entries($f);
            $ids = array_map(function ($e) { return (int) $e['id']; }, $entries);
            if (isset($in['expect']) && !self::sameIds($ids, (string) $in['expect']))
                throw new TTError('The unbilled time changed since the report was loaded (someone logged, edited or exported time). '
                    . 'Nothing was exported. Check the refreshed report and export again.', 409);

            $built = TTExport::build($entries, $opts);
            if ($built['errors'])
                throw new TTError(implode(' ', $built['errors']), 400);
            $filename = TTExport::filename($opts['format'], $f['from'], $f['to'], date('Y-m-d'));

            $batch = null;
            if ($mark) {
                $batch = self::createBatch($staff, $opts, $f, $entries, $built, $filename);
                db_query('COMMIT');
                $locked = false;
            }
        } catch (Throwable $e) {
            if ($locked)
                db_query('ROLLBACK');
            throw $e;
        }

        return array('filename' => $filename, 'content' => $built['csv'], 'batch' => $batch, 'summary' => $built['summary']);
    }

    private static function createBatch($staff, array $opts, array $f, array $entries, array $built, $filename) {
        $B = TTSchema::table('time_billing_batch');
        $E = TTSchema::table('time_entry');
        $ids = array_map(function ($e) { return (int) $e['id']; }, $entries);
        $before = self::rows($ids);

        $ok = db_query("INSERT INTO $B SET staff_id=" . (int) $staff->getId()
            . ', format=' . db_input($opts['format'])
            . ', date_from=' . ($f['from'] !== '' ? db_input($f['from']) : 'NULL')
            . ', date_to=' . ($f['to'] !== '' ? db_input($f['to']) : 'NULL')
            . ', entry_count=' . count($ids)
            . ', filters=' . db_input(json_encode(array('filters' => $f, 'options' => $opts)))
            . ', minutes=' . (int) $built['summary']['minutes']
            . ', amount_cents=' . (int) $built['summary']['amount_cents']
            . ', filename=' . db_input($filename)
            . ', content=' . db_input($built['csv'])
            . ', created=NOW()');
        if (!$ok)
            throw new TTError('Could not save the billed batch.', 500);
        $batchId = (int) db_insert_id();

        // Only still-unbilled entries are claimed; a concurrent export makes the counts differ.
        db_query("UPDATE $E SET batch_id=$batchId, updated=NOW() WHERE batch_id IS NULL AND id IN (" . implode(',', $ids) . ')');
        if (db_affected_rows() !== count($ids))
            throw new TTError('Some of this time was billed by someone else just now. Nothing was exported; refresh the report.', 409);

        foreach (self::rows($ids) as $id => $row)
            self::audit($id, $staff, 'bill', $before[$id], $row);
        return self::batch($batchId);
    }

    // ---- Batches --------------------------------------------------------------------

    static function batches($staff) {
        self::requireAccess($staff);
        $B = TTSchema::table('time_billing_batch');
        $res = db_query("SELECT b.id, b.staff_id, b.format, b.date_from, b.date_to, b.entry_count, b.minutes, b.amount_cents,"
            . " b.filename, b.undone, b.undone_at, b.created, s.firstname, s.lastname, u.firstname AS ufirst, u.lastname AS ulast"
            . " FROM $B b LEFT JOIN " . STAFF_TABLE . ' s ON s.staff_id=b.staff_id LEFT JOIN ' . STAFF_TABLE
            . ' u ON u.staff_id=b.undone_by ORDER BY b.id DESC LIMIT 200');
        $out = array();
        while ($res && ($r = db_fetch_array($res)))
            $out[] = self::shape($r);
        return array('batches' => $out, 'formats' => TTExport::formats());
    }

    static function batch($id) {
        $B = TTSchema::table('time_billing_batch');
        $r = db_fetch_array(db_query("SELECT b.*, s.firstname, s.lastname, u.firstname AS ufirst, u.lastname AS ulast FROM $B b"
            . ' LEFT JOIN ' . STAFF_TABLE . ' s ON s.staff_id=b.staff_id LEFT JOIN ' . STAFF_TABLE . ' u ON u.staff_id=b.undone_by'
            . ' WHERE b.id=' . (int) $id));
        return $r ? self::shape($r) : null;
    }

    /** {filename, content} of a batch's stored file. */
    static function download($staff, $id) {
        self::requireAccess($staff);
        $r = db_fetch_array(db_query('SELECT filename, content FROM ' . TTSchema::table('time_billing_batch') . ' WHERE id=' . (int) $id));
        if (!$r)
            throw new TTError('Billed batch not found.', 404);
        return array('filename' => $r['filename'] ?: ('batch-' . (int) $id . '.csv'), 'content' => (string) $r['content']);
    }

    /** Clears the batch from its entries so they are unbilled again. The batch stays, marked undone. */
    static function undo($staff, $id) {
        self::requireAccess($staff);
        $B = TTSchema::table('time_billing_batch');
        $E = TTSchema::table('time_entry');
        $id = (int) $id;

        db_query('START TRANSACTION');
        try {
            $b = db_fetch_array(db_query("SELECT id, undone FROM $B WHERE id=$id FOR UPDATE"));
            if (!$b)
                throw new TTError('Billed batch not found.', 404);
            if ($b['undone'])
                throw new TTError('This batch was already undone.', 409);

            $ids = array();
            $res = db_query("SELECT id FROM $E WHERE batch_id=$id");
            while ($res && ($r = db_fetch_array($res)))
                $ids[] = (int) $r['id'];
            $before = self::rows($ids);
            if ($ids)
                db_query("UPDATE $E SET batch_id=NULL, updated=NOW() WHERE batch_id=$id");
            db_query("UPDATE $B SET undone=1, undone_by=" . (int) $staff->getId() . ", undone_at=NOW() WHERE id=$id");
            foreach (self::rows($ids) as $eid => $row)
                self::audit($eid, $staff, 'unbill', $before[$eid], $row);
            db_query('COMMIT');
        } catch (Throwable $e) {
            db_query('ROLLBACK');
            throw $e;
        }
        return self::batch($id);
    }

    // ---- Helpers ----------------------------------------------------------------------

    private static function shape(array $r) {
        $name = function ($first, $last, $id) {
            $n = trim($first . ' ' . $last);
            return $n !== '' ? $n : ($id ? '#' . $id : null);
        };
        return array(
            'id'           => (int) $r['id'],
            'created'      => $r['created'],
            'staff_name'   => $name($r['firstname'], $r['lastname'], $r['staff_id']),
            'format'       => $r['format'],
            'format_name'  => TTExport::formatName($r['format']),
            'date_from'    => $r['date_from'],
            'date_to'      => $r['date_to'],
            'entry_count'  => (int) $r['entry_count'],
            'minutes'      => (int) $r['minutes'],
            'amount_cents' => (int) $r['amount_cents'],
            'filename'     => $r['filename'],
            'undone'       => (bool) $r['undone'],
            'undone_at'    => $r['undone_at'],
            'undone_by'    => $r['undone'] ? $name($r['ufirst'], $r['ulast'], null) : null,
        );
    }

    private static function sameIds(array $ids, $expect) {
        $want = array_values(array_filter(array_map('intval', explode(',', $expect))));
        sort($ids);
        sort($want);
        return $ids === $want;
    }

    private static function rows(array $ids) {
        $out = array();
        if (!$ids)
            return $out;
        $res = db_query('SELECT * FROM ' . TTSchema::table('time_entry') . ' WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
        while ($res && ($r = db_fetch_array($res)))
            $out[(int) $r['id']] = $r;
        return $out;
    }

    private static function audit($entryId, $staff, $action, $old, $new) {
        $enc = function ($r) { return $r === null ? 'NULL' : db_input(json_encode($r, JSON_UNESCAPED_UNICODE)); };
        db_query('INSERT INTO ' . TTSchema::table('time_audit') . ' SET entry_id=' . (int) $entryId
            . ', staff_id=' . (int) $staff->getId() . ', action=' . db_input($action)
            . ', old_value=' . $enc($old) . ', new_value=' . $enc($new) . ', created=NOW()');
    }
}
