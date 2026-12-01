<?php
require_once __DIR__ . '/../plugin/time-tracking/lib/TTReport.php';

function tt_report_entry($id, $orgId, $orgName, $date, $minutes, $billable, $prepaid, $amount) {
    return array('id' => $id, 'org_id' => $orgId, 'org_name' => $orgName, 'work_date' => $date,
        'minutes' => $minutes, 'billable_minutes' => $billable, 'prepaid_minutes' => $prepaid,
        'charged_minutes' => $billable - $prepaid, 'amount_cents' => $amount, 'rate_cents' => 12500);
}

function test_report_groups_by_org_sorted_with_no_org_last() {
    $r = TTReport::group(array(
        tt_report_entry(1, null, '', '2026-11-02', 10, 15, 0, 3125),
        tt_report_entry(2, 7, 'coastal Realty', '2026-11-03', 60, 60, 0, 15000),
        tt_report_entry(3, 3, 'Acme Dental', '2026-11-05', 30, 30, 30, 0),
        tt_report_entry(4, 3, 'Acme Dental', '2026-11-01', 5, 15, 15, 0),
    ));
    assert_same(array('Acme Dental', 'coastal Realty', 'No organization'),
        array_map(function ($g) { return $g['org_name']; }, $r['orgs']), 'order (case-insensitive, no org last)');
    assert_same(null, $r['orgs'][2]['org_id']);
    assert_same(array(4, 3), array_map(function ($e) { return $e['id']; }, $r['orgs'][0]['entries']), 'entries by date');
    assert_same(4, $r['count']);
}

function test_report_totals_per_org_and_overall() {
    $r = TTReport::group(array(
        tt_report_entry(1, 3, 'Acme', '2026-11-01', 7, 15, 15, 0),
        tt_report_entry(2, 3, 'Acme', '2026-11-02', 50, 60, 45, 3125),
        tt_report_entry(3, 5, 'Brightside', '2026-11-02', 7, 30, 0, 6250),
    ));
    $acme = $r['orgs'][0]['totals'];
    assert_same(57, $acme['minutes']);
    assert_same(75, $acme['billable_minutes']);
    assert_same(60, $acme['prepaid_minutes']);
    assert_same(15, $acme['charged_minutes']);
    assert_same(3125, $acme['amount_cents']);
    assert_same(array('minutes' => 64, 'billable_minutes' => 105, 'prepaid_minutes' => 60,
        'charged_minutes' => 45, 'amount_cents' => 9375), $r['totals']);
}

function test_report_empty() {
    $r = TTReport::group(array());
    assert_same(array(), $r['orgs']);
    assert_same(0, $r['count']);
    assert_same(0, $r['totals']['amount_cents']);
}

function test_report_without_money_strips_amounts_and_rates() {
    $r = TTReport::withoutMoney(TTReport::group(array(tt_report_entry(1, 3, 'Acme', '2026-11-01', 7, 15, 0, 3125))));
    assert_same(false, array_key_exists('amount_cents', $r['totals']), 'grand total');
    assert_same(false, array_key_exists('amount_cents', $r['orgs'][0]['totals']), 'org total');
    assert_same(false, array_key_exists('amount_cents', $r['orgs'][0]['entries'][0]), 'entry amount');
    assert_same(false, array_key_exists('rate_cents', $r['orgs'][0]['entries'][0]), 'entry rate');
    assert_same(15, $r['orgs'][0]['entries'][0]['billable_minutes'], 'minutes kept');
}

function test_report_filters_clean() {
    list($f, $err) = TTReport::cleanFilters(array('from' => '2026-11-01', 'to' => '2026-11-30', 'org' => '3', 'staff' => '2'));
    assert_same(array(), $err);
    assert_same(array('from' => '2026-11-01', 'to' => '2026-11-30', 'org' => '3', 'staff' => '2'), $f);

    list($f, $err) = TTReport::cleanFilters(array());
    assert_same(array(), $err, 'no filters is fine');
    assert_same(array('from' => '', 'to' => '', 'org' => '', 'staff' => ''), $f);

    list($f, $err) = TTReport::cleanFilters(array('org' => 'none'));
    assert_same('none', $f['org']);
}

function test_report_filters_reject_bad_values() {
    list(, $err) = TTReport::cleanFilters(array('from' => '2026-02-30', 'to' => 'soon', 'org' => 'x', 'staff' => '-1'));
    assert_same(array('from', 'to', 'org', 'staff'), array_keys($err));
    list(, $err) = TTReport::cleanFilters(array('from' => '2026-12-01', 'to' => '2026-11-01'));
    assert_same(array('to'), array_keys($err), 'end before start');
    list(, $err) = TTReport::cleanFilters(array('org' => "3 OR 1=1"));
    assert_same(array('org'), array_keys($err), 'injection-shaped org');
}

function test_report_filter_matching() {
    $e = array('work_date' => '2026-11-15', 'staff_id' => 2, 'org_id' => 3);
    $f = array('from' => '', 'to' => '', 'org' => '', 'staff' => '');
    assert_same(true, TTReport::matches($e, $f), 'no filters');
    assert_same(true, TTReport::matches($e, array('from' => '2026-11-15', 'to' => '2026-11-15') + $f), 'inclusive dates');
    assert_same(false, TTReport::matches($e, array('from' => '2026-11-16') + $f), 'before from');
    assert_same(false, TTReport::matches($e, array('to' => '2026-11-14') + $f), 'after to');
    assert_same(false, TTReport::matches($e, array('staff' => '5') + $f), 'other agent');
    assert_same(true, TTReport::matches($e, array('org' => '3') + $f), 'same org');
    assert_same(false, TTReport::matches($e, array('org' => 'none') + $f), 'has an org');
    assert_same(true, TTReport::matches(array('org_id' => null) + $e, array('org' => 'none') + $f), 'no org');
}

function test_prepaid_row_low_balance() {
    assert_same(array('bought_minutes' => 600, 'used_minutes' => 120, 'remaining_minutes' => 480, 'low' => false),
        TTReport::prepaidRow(600, 120, 120));
    assert_same(true, TTReport::prepaidRow(600, 490, 120)['low'], 'under 2 hours');
    assert_same(false, TTReport::prepaidRow(600, 480, 120)['low'], 'exactly 2 hours is not low');
    assert_same(true, TTReport::prepaidRow(600, 600, 120)['low'], 'used up');
}
