<?php
require_once __DIR__ . '/../plugin/time-tracking/lib/TTAdminService.php';

function test_money_parses_common_formats() {
    assert_same(12500, TTAdminService::parseMoney('125'));
    assert_same(12550, TTAdminService::parseMoney('125.5'));
    assert_same(12550, TTAdminService::parseMoney('125.50'));
    assert_same(125000, TTAdminService::parseMoney('$1,250.00'));
    assert_same(0, TTAdminService::parseMoney('0'));
}

function test_money_rejects_bad_values() {
    assert_same(null, TTAdminService::parseMoney(''));
    assert_same(null, TTAdminService::parseMoney('-5'));
    assert_same(null, TTAdminService::parseMoney('12.345'), 'three decimals');
    assert_same(null, TTAdminService::parseMoney('abc'));
}

function test_hours_to_minutes() {
    assert_same(600, TTAdminService::parseHours('10'));
    assert_same(150, TTAdminService::parseHours('2.5'));
    assert_same(15, TTAdminService::parseHours('.25'));
    assert_same(null, TTAdminService::parseHours('0'));
    assert_same(null, TTAdminService::parseHours('-1'));
    assert_same(null, TTAdminService::parseHours('ten'));
}
