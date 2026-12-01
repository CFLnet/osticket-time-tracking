<?php
require_once __DIR__ . '/../plugin/time-tracking/lib/TTTime.php';

function test_parse_plain_minutes() {
    assert_same(90, TTTime::parse('90'));
    assert_same(5, TTTime::parse(' 5 '));
}

function test_parse_hours_colon_minutes() {
    assert_same(90, TTTime::parse('1:30'));
    assert_same(5, TTTime::parse('0:05'));
    assert_same(null, TTTime::parse('1:75'), 'minutes over 59');
}

function test_parse_decimal_hours() {
    assert_same(90, TTTime::parse('1.5'));
    assert_same(90, TTTime::parse('1.5h'));
    assert_same(15, TTTime::parse('.25h'));
    assert_same(120, TTTime::parse('2h'));
}

function test_parse_hours_and_minutes_words() {
    assert_same(90, TTTime::parse('1h 30m'));
    assert_same(90, TTTime::parse('1h30m'));
    assert_same(45, TTTime::parse('45m'));
    assert_same(90, TTTime::parse('1H 30M'), 'upper case');
}

function test_parse_rejects_junk() {
    assert_same(null, TTTime::parse(''));
    assert_same(null, TTTime::parse('abc'));
    assert_same(null, TTTime::parse('-5'));
    assert_same(null, TTTime::parse('h'));
    assert_same(null, TTTime::parse('m'));
}

function test_timer_seconds_round_up_to_minutes() {
    assert_same(0, TTTime::secondsToMinutes(0));
    assert_same(1, TTTime::secondsToMinutes(1));
    assert_same(1, TTTime::secondsToMinutes(60));
    assert_same(2, TTTime::secondsToMinutes(61));
}
