<?php
require_once __DIR__ . '/../plugin/time-tracking/lib/TTBillingCalculator.php';

// ---- Rounding and minimums ------------------------------------------------

function test_zero_minutes_bill_nothing_even_with_minimum() {
    assert_same(0, TTBillingCalculator::billableMinutes(0, true, 15, 30));
}

function test_negative_minutes_bill_nothing() {
    assert_same(0, TTBillingCalculator::billableMinutes(-5, true, 15, 0));
}

function test_non_billable_bills_nothing() {
    assert_same(0, TTBillingCalculator::billableMinutes(45, false, 15, 15));
}

function test_rounds_up_to_increment() {
    assert_same(15, TTBillingCalculator::billableMinutes(1, true, 15, 0), '1 min');
    assert_same(15, TTBillingCalculator::billableMinutes(7, true, 15, 0), '7 min');
    assert_same(15, TTBillingCalculator::billableMinutes(15, true, 15, 0), '15 min (exact)');
    assert_same(30, TTBillingCalculator::billableMinutes(16, true, 15, 0), '16 min');
    assert_same(60, TTBillingCalculator::billableMinutes(46, true, 15, 0), '46 min');
}

function test_no_rounding_when_increment_is_zero_or_one() {
    assert_same(7, TTBillingCalculator::billableMinutes(7, true, 0, 0));
    assert_same(7, TTBillingCalculator::billableMinutes(7, true, 1, 0));
}

function test_minimum_applies_before_rounding() {
    assert_same(30, TTBillingCalculator::billableMinutes(20, true, 15, 30), 'below minimum');
    assert_same(15, TTBillingCalculator::billableMinutes(7, true, 15, 10), 'minimum 10 rounds to 15');
    assert_same(45, TTBillingCalculator::billableMinutes(40, true, 15, 30), 'above minimum');
}

// ---- Amounts --------------------------------------------------------------

function test_amount_for_whole_hours() {
    // 90 minutes at $120.00/hr = $180.00
    assert_same(18000, TTBillingCalculator::amountCents(90, 12000));
}

function test_amount_rounds_half_up_to_the_cent() {
    // 1 minute at $125.50/hr = 209.1666 cents -> 209
    assert_same(209, TTBillingCalculator::amountCents(1, 12550));
    // 1 minute at $0.30/hr = 0.5 cents -> 1
    assert_same(1, TTBillingCalculator::amountCents(1, 30));
}

function test_amount_is_zero_without_rate_or_minutes() {
    assert_same(0, TTBillingCalculator::amountCents(60, 0));
    assert_same(0, TTBillingCalculator::amountCents(0, 12000));
}

// ---- Rate selection -------------------------------------------------------

function test_rate_prefers_entry_then_org_then_global() {
    assert_same(15000, TTBillingCalculator::resolveRate(15000, 12000, 10000), 'entry');
    assert_same(12000, TTBillingCalculator::resolveRate(null, 12000, 10000), 'org');
    assert_same(10000, TTBillingCalculator::resolveRate(null, null, 10000), 'global');
    assert_same(null, TTBillingCalculator::resolveRate(null, null, null), 'none');
}

function test_zero_entry_rate_is_respected() {
    // A deliberate $0 rate (e.g. warranty work) must not fall through to the org default.
    assert_same(0, TTBillingCalculator::resolveRate(0, 12000));
}

// ---- Prepaid draw-down ----------------------------------------------------

function entry($id, $date, $minutes, $rate = 12000, $billable = true) {
    return array('id' => $id, 'date' => $date, 'minutes' => $minutes,
        'billable' => $billable, 'rate_cents' => $rate);
}

function test_no_blocks_charges_everything() {
    $r = TTBillingCalculator::allocate(array(entry(1, '2026-11-01', 60)), array(),
        array('increment' => 15, 'minimum' => 0));
    assert_same(0, $r['entries'][1]['prepaid_minutes']);
    assert_same(60, $r['entries'][1]['charged_minutes']);
    assert_same(12000, $r['entries'][1]['amount_cents']);
}

function test_block_runs_out_mid_entry() {
    // 1-hour block; 45 min then 30 min. Second entry: 15 prepaid, 15 charged.
    $r = TTBillingCalculator::allocate(
        array(entry(1, '2026-11-01', 45), entry(2, '2026-11-02', 30)),
        array(array('id' => 10, 'date' => '2026-10-31', 'minutes' => 60)),
        array('increment' => 15, 'minimum' => 0));

    assert_same(45, $r['entries'][1]['prepaid_minutes'], 'e1 prepaid');
    assert_same(0, $r['entries'][1]['amount_cents'], 'e1 amount');
    assert_same(15, $r['entries'][2]['prepaid_minutes'], 'e2 prepaid');
    assert_same(15, $r['entries'][2]['charged_minutes'], 'e2 charged');
    assert_same(3000, $r['entries'][2]['amount_cents'], 'e2 amount: 15 min at $120');
    assert_same(0, $r['blocks'][10]['remaining'], 'block empty');
    assert_same(3000, $r['totals']['amount_cents'], 'total');
}

function test_rounded_minutes_draw_down_the_block() {
    // 7 min rounds to 15, and 15 is what comes off the block.
    $r = TTBillingCalculator::allocate(array(entry(1, '2026-11-01', 7)),
        array(array('id' => 10, 'date' => '2026-11-01', 'minutes' => 600)),
        array('increment' => 15, 'minimum' => 0));
    assert_same(15, $r['entries'][1]['prepaid_minutes']);
    assert_same(585, $r['blocks'][10]['remaining']);
}

function test_entry_spans_two_blocks_fifo() {
    $r = TTBillingCalculator::allocate(array(entry(1, '2026-11-05', 90)),
        array(
            array('id' => 11, 'date' => '2026-11-02', 'minutes' => 120),
            array('id' => 10, 'date' => '2026-11-01', 'minutes' => 30),
        ),
        array('increment' => 15, 'minimum' => 0));
    assert_same(array(10 => 30, 11 => 60), $r['entries'][1]['blocks'], 'oldest block first');
    assert_same(0, $r['entries'][1]['charged_minutes']);
    assert_same(60, $r['blocks'][11]['remaining']);
}

function test_block_bought_after_entry_is_not_used() {
    $r = TTBillingCalculator::allocate(array(entry(1, '2026-11-01', 60)),
        array(array('id' => 10, 'date' => '2026-11-02', 'minutes' => 600)),
        array('increment' => 15, 'minimum' => 0));
    assert_same(0, $r['entries'][1]['prepaid_minutes']);
    assert_same(60, $r['entries'][1]['charged_minutes']);
    assert_same(600, $r['blocks'][10]['remaining']);
}

function test_non_billable_and_zero_entries_do_not_touch_block() {
    $r = TTBillingCalculator::allocate(
        array(entry(1, '2026-11-01', 60, 12000, false), entry(2, '2026-11-01', 0)),
        array(array('id' => 10, 'date' => '2026-11-01', 'minutes' => 60)),
        array('increment' => 15, 'minimum' => 30));
    assert_same(60, $r['blocks'][10]['remaining']);
    assert_same(60, $r['totals']['minutes'], 'raw minutes still counted');
    assert_same(0, $r['totals']['billable_minutes']);
}

function test_entries_keep_their_own_rate_snapshot() {
    // Rate went from $100 to $150 between entries; each keeps the rate it was logged at.
    $r = TTBillingCalculator::allocate(
        array(entry(1, '2026-11-01', 60, 10000), entry(2, '2026-11-20', 60, 15000)),
        array(), array('increment' => 15, 'minimum' => 0));
    assert_same(10000, $r['entries'][1]['amount_cents']);
    assert_same(15000, $r['entries'][2]['amount_cents']);
    assert_same(25000, $r['totals']['amount_cents']);
}

function test_input_order_does_not_matter() {
    $blocks = array(array('id' => 10, 'date' => '2026-11-01', 'minutes' => 60));
    $s = array('increment' => 15, 'minimum' => 0);
    $a = TTBillingCalculator::allocate(array(entry(1, '2026-11-01', 45), entry(2, '2026-11-02', 30)), $blocks, $s);
    $b = TTBillingCalculator::allocate(array(entry(2, '2026-11-02', 30), entry(1, '2026-11-01', 45)), $blocks, $s);
    assert_same($a['entries'][1], $b['entries'][1]);
    assert_same($a['entries'][2], $b['entries'][2]);
}

function test_same_day_entries_ordered_by_id() {
    $r = TTBillingCalculator::allocate(
        array(entry(2, '2026-11-01', 30), entry(1, '2026-11-01', 30)),
        array(array('id' => 10, 'date' => '2026-11-01', 'minutes' => 30)),
        array('increment' => 15, 'minimum' => 0));
    assert_same(30, $r['entries'][1]['prepaid_minutes'], 'lower id drawn first');
    assert_same(30, $r['entries'][2]['charged_minutes']);
}
