<?php
require_once __DIR__ . '/../plugin/time-tracking/lib/TTExport.php';

function tt_export_entry(array $over = array()) {
    return $over + array(
        'id' => 1, 'work_date' => '2026-11-05', 'ticket_number' => '340888', 'ticket_subject' => 'VPN drops every hour',
        'staff_name' => 'Morgan Lead', 'org_id' => 5, 'org_name' => 'Brightside Law Group', 'qb_customer' => 'Brightside Law Group',
        'description' => 'VPN log review', 'billable' => true, 'minutes' => 95, 'billable_minutes' => 96, 'prepaid_minutes' => 0,
        'charged_minutes' => 96, 'rate_name' => 'Remote Support', 'qb_item' => 'Remote Support', 'rate_cents' => 12500,
        'amount_cents' => 20000,
    );
}

function tt_invoice_opts(array $over = array()) {
    list($o, $err) = TTExport::cleanOptions('qbo_invoice', $over + array('start_number' => '1001', 'invoice_date' => '2026-11-30'), '2026-11-26');
    assert_same(array(), $err, 'invoice options');
    return $o;
}

function test_export_formatting_helpers() {
    assert_same('11/5/2026', TTExport::qbDate('2026-11-05'));
    assert_same('3/5/2026', TTExport::qbDate('2026-03-05'));
    assert_same('12/26/2026', TTExport::qbDate('2026-12-26'));
    assert_same('125.00', TTExport::money(12500));
    assert_same('0.05', TTExport::money(5));
    assert_same('1.6', TTExport::quantity(96));
    assert_same('0.1167', TTExport::quantity(7));
    assert_same('2', TTExport::quantity(120));
}

function test_csv_quoting_and_formula_guard() {
    $csv = TTExport::csv(array(array('a,b', 'say "hi"', "two\nlines", '=SUM(A1)', '-5', '@x', '12.50', ' pad')));
    assert_same("\"a,b\",\"say \"\"hi\"\"\",\"two\nlines\",'=SUM(A1),-5,'@x,12.50,\" pad\"\r\n", $csv);
}

function test_time_activities_format_is_retired() {
    // QuickBooks Online's Import data has no time activities option (sandbox check, 2026-11-26).
    assert_same(array('qbo_invoice', 'plain'), array_keys(TTExport::formats()));
    list(, $err) = TTExport::cleanOptions('qbo_time', array(), '2026-11-26');
    assert_same(array('format'), array_keys($err), 'no longer accepted');
    assert_same('QuickBooks time activities (retired format)', TTExport::formatName('qbo_time'), 'old batches still get a name');
    assert_same('QuickBooks Online invoices', TTExport::formatName('qbo_invoice'));
}

function test_invoices_leave_out_prepaid_and_not_billable() {
    list($rows, $count) = TTExport::invoices(array(
        tt_export_entry(array('id' => 2, 'billable_minutes' => 60, 'prepaid_minutes' => 45, 'charged_minutes' => 15, 'amount_cents' => 3125)),
        tt_export_entry(array('id' => 3, 'billable' => false, 'minutes' => 20, 'billable_minutes' => 0, 'charged_minutes' => 0, 'amount_cents' => 0)),
    ), tt_invoice_opts());
    assert_same(1, $count);
    assert_same(2, count($rows), 'header + the charged part only');
    assert_same(array('0.25', '125.00', '31.25'), array($rows[1][6], $rows[1][7], $rows[1][8]), '15 charged minutes');
}

function test_invoices_one_per_customer_numbered_in_name_order() {
    $acme = array('org_id' => 3, 'org_name' => 'Acme Dental', 'qb_customer' => 'Acme Dental, LLC');
    list($rows, $count) = TTExport::invoices(array(
        tt_export_entry(array('id' => 1)),
        tt_export_entry(array('id' => 2, 'work_date' => '2026-11-02', 'charged_minutes' => 30, 'amount_cents' => 6250) + $acme),
        tt_export_entry(array('id' => 3, 'charged_minutes' => 0, 'amount_cents' => 0, 'prepaid_minutes' => 96) + $acme),
    ), tt_invoice_opts());
    assert_same(2, $count);
    assert_same(3, count($rows), 'header + one line each; the prepaid entry is left out');
    assert_same(array('1001', 'Acme Dental, LLC', '11/30/2026', '12/30/2026', 'Remote Support', 'Ticket #340888: VPN log review',
        '0.5', '125.00', '62.50', 'N', '11/2/2026'), $rows[1]);
    assert_same('Taxable', $rows[0][9], 'QuickBooks rejects invoice lines without Y/N here when sales tax is on');
    assert_same(array('1002', 'Brightside Law Group'), array($rows[2][0], $rows[2][1]));
}

function test_invoices_rolled_up_per_rate() {
    list($rows) = TTExport::invoices(array(
        tt_export_entry(array('id' => 1, 'work_date' => '2026-11-03')),
        tt_export_entry(array('id' => 2, 'work_date' => '2026-11-20', 'charged_minutes' => 30, 'amount_cents' => 6250)),
        tt_export_entry(array('id' => 3, 'rate_name' => 'Onsite', 'qb_item' => 'Onsite Support', 'rate_cents' => 15000,
            'charged_minutes' => 60, 'amount_cents' => 15000)),
    ), tt_invoice_opts(array('group' => 'rate')));
    assert_same(3, count($rows), 'two rates, two lines');
    $remote = $rows[1][4] === 'Remote Support' ? $rows[1] : $rows[2];
    assert_same('2.1', $remote[6], 'quantity 126 min');
    assert_same('262.50', $remote[8], 'sum of entry amounts');
    assert_same('11/20/2026', $remote[10], 'service date is the last work date');
    assert_same('Remote Support: 2 entries, 11/3/2026 to 11/20/2026', $remote[5]);
}

function test_invoice_options_validation() {
    list(, $err) = TTExport::cleanOptions('qbo_invoice', array('start_number' => 'A1', 'invoice_date' => '2026-13-01', 'due_days' => '30'), '2026-11-26');
    assert_same(array('start_number', 'invoice_date'), array_keys($err));
    list(, $err) = TTExport::cleanOptions('qbo_invoice', array('start_number' => '5', 'due_days' => '400'), '2026-11-26');
    assert_same(array('due_days'), array_keys($err));
    list($o) = TTExport::cleanOptions('qbo_invoice', array('start_number' => '5', 'due_days' => '0'), '2026-11-26');
    assert_same(array('2026-11-26', '2026-11-26', 'entry'), array($o['invoice_date'], $o['due_date'], $o['group']), 'defaults to today');
    list(, $err) = TTExport::cleanOptions('xlsx', array(), '2026-11-26');
    assert_same(array('format'), array_keys($err));
    list($o, $err) = TTExport::cleanOptions('plain', array(), '2026-11-26');
    assert_same(array(array('format' => 'plain'), array()), array($o, $err));
}

function test_build_requires_quickbooks_customer_names() {
    $noName = tt_export_entry(array('qb_customer' => ''));
    $noOrg = tt_export_entry(array('id' => 2, 'org_id' => null, 'org_name' => '', 'qb_customer' => ''));
    $r = TTExport::build(array($noName, $noOrg), tt_invoice_opts());
    assert_same(2, count($r['errors']));
    assert_same('', $r['csv'], 'nothing built');
    assert_same(true, strpos($r['errors'][0], 'Brightside Law Group') !== false, 'names the organization');

    $r = TTExport::build(array($noName, $noOrg), array('format' => 'plain'));
    assert_same(array(), $r['errors'], 'plain CSV needs no QuickBooks names');
    assert_same(3, count($r['rows']));

    // Invoices only need names for organizations that have something to charge.
    $prepaid = tt_export_entry(array('qb_customer' => '', 'charged_minutes' => 0, 'amount_cents' => 0, 'prepaid_minutes' => 96));
    $r = TTExport::build(array($prepaid, tt_export_entry(array('id' => 2))), tt_invoice_opts());
    assert_same(array(), $r['errors']);
    assert_same(1, $r['summary']['invoices']);
}

function test_build_empty_and_nothing_to_invoice() {
    $r = TTExport::build(array(), array('format' => 'plain'));
    assert_same(1, count($r['errors']), 'no entries');
    $prepaid = tt_export_entry(array('charged_minutes' => 0, 'amount_cents' => 0, 'prepaid_minutes' => 96));
    $r = TTExport::build(array($prepaid), tt_invoice_opts());
    assert_same(1, count($r['errors']), 'nothing to charge');
}

function test_build_summary_and_invoice_row_limit() {
    $entries = array();
    for ($i = 1; $i <= 1001; $i++)
        $entries[] = tt_export_entry(array('id' => $i));
    $r = TTExport::build($entries, tt_invoice_opts());
    assert_same(1, count($r['errors']), 'over 1,000 invoice lines');
    $r = TTExport::build($entries, tt_invoice_opts(array('group' => 'rate')));
    assert_same(array(), $r['errors'], 'rolled up fits');
    assert_same(1001 * 95, $r['summary']['minutes']);
    assert_same(1001 * 20000, $r['summary']['amount_cents']);
}

function test_export_filename() {
    assert_same('qbo-invoices-2026-11-01-to-2026-11-30.csv', TTExport::filename('qbo_invoice', '2026-11-01', '2026-11-30', '2026-12-02'));
    assert_same('time-entries-to-2026-12-02.csv', TTExport::filename('plain', '', '', '2026-12-02'));
    assert_same('qbo-invoices-start-to-2026-11-30.csv', TTExport::filename('qbo_invoice', '', '2026-11-30', '2026-12-02'));
}
