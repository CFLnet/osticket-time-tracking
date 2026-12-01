<?php
/**
 * Billing export files: QuickBooks Online invoices and plain CSV.
 * Pure PHP with no osTicket dependencies, so it can be unit tested.
 *
 * There is no time activities format: QuickBooks Online's Import data can't import time
 * (checked in a sandbox on 2026-11-26). Time records in QuickBooks need the API (version 2).
 *
 * Input entries are report entries (see TTReportService::entries): id, work_date, ticket_number,
 * ticket_subject, staff_name, org_id, org_name, qb_customer, description, billable, minutes,
 * billable_minutes, prepaid_minutes, charged_minutes, rate_name, qb_item, rate_cents, amount_cents.
 *
 * Column names and date/time formats follow QuickBooks Online's import templates; step 10
 * of the plan checks them against a real import.
 */
class TTExport {

    const INVOICES = 'qbo_invoice';
    const PLAIN = 'plain';

    const MAX_INVOICES = 100;        // QuickBooks Online import limits
    const MAX_INVOICE_ROWS = 1000;

    static function formats() {
        return array(
            self::INVOICES => 'QuickBooks Online invoices',
            self::PLAIN    => 'Plain CSV (every field)',
        );
    }

    /** Names for every format a batch may have been exported in, including retired ones. */
    static function formatName($format) {
        $all = self::formats() + array('qbo_time' => 'QuickBooks time activities (retired format)');
        return isset($all[$format]) ? $all[$format] : (string) $format;
    }

    // ---- Options --------------------------------------------------------------

    /**
     * Checks export options. Invoices need a starting invoice number, an invoice date and
     * payment terms in days; lines are one per entry or rolled up per rate.
     * Returns [clean options, field errors].
     */
    static function cleanOptions($format, array $in, $today) {
        $errors = array();
        if (!isset(self::formats()[$format]))
            return array(array(), array('format' => 'Choose an export format.'));
        $out = array('format' => $format);
        if ($format !== self::INVOICES)
            return array($out, $errors);

        $num = trim((string) ($in['start_number'] ?? ''));
        if (!preg_match('/^\d{1,9}$/', $num) || (int) $num < 1)
            $errors['start_number'] = 'Enter the first invoice number (digits only).';
        else
            $out['start_number'] = (int) $num;

        $date = trim((string) ($in['invoice_date'] ?? ''));
        if ($date === '')
            $date = $today;
        $d = DateTime::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            $errors['invoice_date'] = 'Enter a valid invoice date.';
        } else {
            $out['invoice_date'] = $date;
            $days = trim((string) ($in['due_days'] ?? '30'));
            if (!ctype_digit($days) || (int) $days > 365) {
                $errors['due_days'] = 'Payment terms must be 0 to 365 days.';
            } else {
                $out['due_days'] = (int) $days;
                $out['due_date'] = $d->modify('+' . (int) $days . ' days')->format('Y-m-d');
            }
        }

        $group = (string) ($in['group'] ?? 'entry');
        $out['group'] = $group === 'rate' ? 'rate' : 'entry';
        return array($out, $errors);
    }

    // ---- Building -----------------------------------------------------------------

    /**
     * Builds an export. Returns {rows (header first), csv, errors, summary{entries, minutes, amount_cents, invoices}}.
     * Nothing is built when errors is not empty.
     */
    static function build(array $entries, array $opts) {
        $format = $opts['format'];
        $errors = self::problems($format, $entries);
        $summary = array('entries' => count($entries), 'minutes' => 0, 'amount_cents' => 0, 'invoices' => 0);
        foreach ($entries as $e) {
            $summary['minutes'] += (int) $e['minutes'];
            $summary['amount_cents'] += (int) $e['amount_cents'];
        }
        if (!$entries)
            $errors[] = 'There is no unbilled time to export for these filters.';
        if ($errors)
            return array('rows' => array(), 'csv' => '', 'errors' => $errors, 'summary' => $summary);

        if ($format === self::INVOICES) {
            list($rows, $summary['invoices']) = self::invoices($entries, $opts);
            if ($summary['invoices'] > self::MAX_INVOICES)
                $errors[] = 'QuickBooks imports at most ' . self::MAX_INVOICES . ' invoices at a time. Export fewer organizations.';
            if (count($rows) - 1 > self::MAX_INVOICE_ROWS)
                $errors[] = 'QuickBooks imports at most ' . self::MAX_INVOICE_ROWS . ' invoice lines at a time. '
                    . 'Export a shorter date range or roll lines up per rate.';
            if (count($rows) <= 1)
                $errors[] = 'None of this time has anything to charge (it is prepaid, not billable, or has no rate), so there are no invoices. '
                    . 'Use the plain CSV format to mark it as billed.';
        } else {
            $rows = self::plain($entries);
        }
        if ($errors)
            return array('rows' => array(), 'csv' => '', 'errors' => $errors, 'summary' => $summary);
        return array('rows' => $rows, 'csv' => self::csv($rows), 'errors' => array(), 'summary' => $summary);
    }

    /** What stops an export: QuickBooks formats need a QuickBooks customer for every organization. */
    static function problems($format, array $entries) {
        if ($format === self::PLAIN)
            return array();
        $missing = array();
        $noOrg = false;
        foreach ($entries as $e) {
            if ($format === self::INVOICES && (int) $e['amount_cents'] <= 0)
                continue;       // not on any invoice
            if (empty($e['org_id']))
                $noOrg = true;
            elseif (trim((string) $e['qb_customer']) === '')
                $missing[$e['org_name']] = true;
        }
        $errors = array();
        if ($missing) {
            $names = array_keys($missing);
            sort($names, SORT_NATURAL | SORT_FLAG_CASE);
            $errors[] = 'Set the QuickBooks customer name on the Billing setup page for: ' . implode(', ', $names) . '.';
        }
        if ($noOrg)
            $errors[] = 'Some time is on tickets whose client has no organization, so it has no QuickBooks customer. '
                . 'Filter it out (Organization) or move the client into an organization first.';
        return $errors;
    }

    /** Returns [rows, invoice count]. One invoice per organization, in name order. */
    static function invoices(array $entries, array $opts) {
        $rows = array(array('InvoiceNo', 'Customer', 'InvoiceDate', 'DueDate', 'Item(Product/Service)',
            'ItemDescription', 'ItemQuantity', 'ItemRate', 'ItemAmount', 'Taxable', 'ServiceDate'));
        $byOrg = array();
        foreach (self::sorted($entries) as $e) {
            if ((int) $e['charged_minutes'] <= 0 || (int) $e['amount_cents'] <= 0)
                continue;
            $byOrg[$e['qb_customer']][] = $e;
        }
        uksort($byOrg, 'strcasecmp');

        $number = (int) $opts['start_number'];
        foreach ($byOrg as $customer => $list) {
            $head = array((string) $number, $customer, self::qbDate($opts['invoice_date']), self::qbDate($opts['due_date']));
            foreach (self::invoiceLines($list, $opts['group']) as $l)
                $rows[] = array_merge($head, array($l['item'], $l['description'], self::quantity($l['minutes']),
                    self::money($l['rate_cents']), self::money($l['amount_cents']), 'N', self::qbDate($l['date'])));
            $number++;
        }
        return array($rows, count($byOrg));
    }

    private static function invoiceLines(array $list, $group) {
        $lines = array();
        if ($group !== 'rate') {
            foreach ($list as $e)
                $lines[] = array('item' => self::item($e), 'description' => self::lineDescription($e), 'minutes' => (int) $e['charged_minutes'],
                    'rate_cents' => (int) $e['rate_cents'], 'amount_cents' => (int) $e['amount_cents'], 'date' => $e['work_date']);
            return $lines;
        }
        foreach ($list as $e) {
            $key = self::item($e) . '|' . (int) $e['rate_cents'];
            if (!isset($lines[$key]))
                $lines[$key] = array('item' => self::item($e), 'minutes' => 0, 'rate_cents' => (int) $e['rate_cents'],
                    'amount_cents' => 0, 'first' => $e['work_date'], 'date' => $e['work_date'], 'count' => 0);
            $lines[$key]['minutes'] += (int) $e['charged_minutes'];
            $lines[$key]['amount_cents'] += (int) $e['amount_cents'];
            $lines[$key]['date'] = $e['work_date'];      // entries are in date order: last date wins
            $lines[$key]['count']++;
        }
        foreach ($lines as &$l) {
            $range = $l['first'] === $l['date'] ? self::qbDate($l['date']) : self::qbDate($l['first']) . ' to ' . self::qbDate($l['date']);
            $l['description'] = $l['item'] . ': ' . $l['count'] . ' ' . ($l['count'] === 1 ? 'entry' : 'entries') . ', ' . $range;
        }
        unset($l);
        return array_values($lines);
    }

    static function plain(array $entries) {
        $rows = array(array('Entry ID', 'Date', 'Organization', 'QuickBooks customer', 'Ticket', 'Ticket subject', 'Agent',
            'Description', 'Billable', 'Minutes logged', 'Billable minutes', 'Prepaid minutes', 'Charged minutes',
            'Charged hours', 'Rate', 'QuickBooks item', 'Hourly rate', 'Amount'));
        foreach (self::sorted($entries) as $e) {
            $rows[] = array((string) $e['id'], $e['work_date'], $e['org_id'] ? $e['org_name'] : '', (string) $e['qb_customer'],
                (string) $e['ticket_number'], $e['ticket_subject'], $e['staff_name'], $e['description'],
                $e['billable'] ? 'Yes' : 'No', (string) (int) $e['minutes'], (string) (int) $e['billable_minutes'],
                (string) (int) $e['prepaid_minutes'], (string) (int) $e['charged_minutes'], self::quantity($e['charged_minutes']),
                (string) $e['rate_name'], (string) $e['qb_item'], $e['rate_cents'] !== null ? self::money($e['rate_cents']) : '',
                self::money($e['amount_cents']));
        }
        return $rows;
    }

    static function filename($format, $from, $to, $today) {
        $names = array(self::INVOICES => 'qbo-invoices', self::PLAIN => 'time-entries');
        $range = ($from !== '' || $to !== '') ? ($from !== '' ? $from : 'start') . '-to-' . ($to !== '' ? $to : $today) : 'to-' . $today;
        return $names[$format] . '-' . $range . '.csv';
    }

    // ---- Formatting ---------------------------------------------------------------

    /** RFC 4180 CSV with CRLF line ends. Text that a spreadsheet would run as a formula is prefixed with '. */
    static function csv(array $rows) {
        $out = '';
        foreach ($rows as $row) {
            $cells = array();
            foreach ($row as $v) {
                $v = (string) $v;
                if ($v !== '' && !is_numeric($v) && strpos("=+-@\t\r", $v[0]) !== false)
                    $v = "'" . $v;
                if (preg_match('/[",\r\n]|^\s|\s$/', $v))
                    $v = '"' . str_replace('"', '""', $v) . '"';
                $cells[] = $v;
            }
            $out .= implode(',', $cells) . "\r\n";
        }
        return $out;
    }

    /** 2026-03-05 -> 3/5/2026: QuickBooks Online's import shows its US date format as M/D/YYYY (sandbox, 2026-11-26). */
    static function qbDate($ymd) {
        $p = explode('-', (string) $ymd);
        return count($p) === 3 ? (int) $p[1] . '/' . (int) $p[2] . '/' . $p[0] : (string) $ymd;
    }

    /** Cents -> "125.00". */
    static function money($cents) {
        $c = (int) $cents;
        return intdiv($c, 100) . '.' . str_pad((string) ($c % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Minutes -> hours with up to 4 decimals, trailing zeros dropped: 90 -> "1.5", 7 -> "0.1167". */
    static function quantity($minutes) {
        $s = number_format(max(0, (int) $minutes) / 60, 4, '.', '');
        return rtrim(rtrim($s, '0'), '.') ?: '0';
    }

    private static function item(array $e) {
        $qb = trim((string) $e['qb_item']);
        return $qb !== '' ? $qb : (string) $e['rate_name'];
    }

    private static function lineDescription(array $e) {
        $d = trim(preg_replace('/\s+/u', ' ', (string) $e['description']));
        $t = 'Ticket #' . $e['ticket_number'];
        if ($d === '')
            $d = (string) $e['ticket_subject'];
        return $t . ': ' . $d;
    }

    private static function sorted(array $entries) {
        usort($entries, function ($a, $b) {
            $c = strcmp($a['work_date'], $b['work_date']);
            return $c !== 0 ? $c : ((int) $a['id'] <=> (int) $b['id']);
        });
        return $entries;
    }
}
