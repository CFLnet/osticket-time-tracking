<?php
/**
 * Dependency-free test runner. Usage: php tests/run.php
 * Every function named test_* in tests/*Test.php is run.
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

$GLOBALS['tt_failures'] = array();
$GLOBALS['tt_assertions'] = 0;

function assert_same($expected, $actual, $label = '') {
    $GLOBALS['tt_assertions']++;
    if ($expected !== $actual) {
        throw new Exception(($label ? "$label: " : '') . 'expected ' . var_export($expected, true)
            . ', got ' . var_export($actual, true));
    }
}

foreach (glob(__DIR__ . '/*Test.php') as $file)
    require_once $file;

$tests = array_filter(get_defined_functions()['user'], function ($f) {
    return strpos($f, 'test_') === 0;
});

$passed = 0;
foreach ($tests as $test) {
    try {
        $test();
        $passed++;
        echo "  ok    $test\n";
    } catch (Throwable $e) {
        $GLOBALS['tt_failures'][] = $test;
        echo "  FAIL  $test\n        " . $e->getMessage() . "\n";
    }
}

$failed = count($GLOBALS['tt_failures']);
echo "\n$passed passed, $failed failed, {$GLOBALS['tt_assertions']} assertions\n";
exit($failed ? 1 : 0);
