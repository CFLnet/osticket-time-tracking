<?php
// Prints the plugin's CREATE TABLE statements (as a fresh install runs them) for the DB compatibility check.
define('TABLE_PREFIX', 'ost_');
require __DIR__ . '/../../plugin/time-tracking/lib/TTSchema.php';
foreach (TTSchema::createStatements() as $sql)
    echo rtrim($sql), ";\n\n";
