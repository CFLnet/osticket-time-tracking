<?php
/**
 * Creates and drops the plugin's tables. All names use osTicket's TABLE_PREFIX.
 * Money is integer cents, time is integer minutes.
 */
class TTSchema {

    /** Bump when the schema changes: update createStatements() and add the step to upgrades(). */
    const VERSION = 5;
    const CONFIG_NAMESPACE = 'timetracking';

    static function tables() {
        return array('time_entry', 'time_rate', 'time_org_setting',
            'time_prepaid_block', 'time_billing_batch', 'time_audit', 'time_timer');
    }

    /** One running or paused timer per agent per ticket. Times are Unix seconds. */
    static function timerTableSql() {
        $p = TABLE_PREFIX;
        return "CREATE TABLE IF NOT EXISTS `{$p}time_timer` (
  `staff_id` int(11) unsigned NOT NULL,
  `ticket_id` int(11) unsigned NOT NULL,
  `started_at` int(11) unsigned DEFAULT NULL,
  `elapsed_seconds` int(11) unsigned NOT NULL DEFAULT 0,
  `updated` datetime NOT NULL,
  PRIMARY KEY (`staff_id`, `ticket_id`)
) ENGINE=InnoDB";
    }

    static function table($name) {
        return TABLE_PREFIX . $name;
    }

    static function createStatements() {
        $p = TABLE_PREFIX;
        return array(
"CREATE TABLE IF NOT EXISTS `{$p}time_entry` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `ticket_id` int(11) unsigned NOT NULL,
  `staff_id` int(11) unsigned NOT NULL,
  `org_id` int(11) unsigned DEFAULT NULL,
  `thread_entry_id` int(11) unsigned DEFAULT NULL,
  `work_date` date NOT NULL,
  `minutes` int(11) unsigned NOT NULL DEFAULT 0,
  `description` text,
  `billable` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `rate_id` int(11) unsigned DEFAULT NULL,
  `rate_cents` int(11) unsigned DEFAULT NULL,
  `batch_id` int(11) unsigned DEFAULT NULL,
  `created` datetime NOT NULL,
  `updated` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `ticket_id` (`ticket_id`),
  KEY `staff_id` (`staff_id`),
  KEY `org_id` (`org_id`),
  KEY `work_date` (`work_date`),
  KEY `batch_id` (`batch_id`)
) ENGINE=InnoDB",

"CREATE TABLE IF NOT EXISTS `{$p}time_rate` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(128) NOT NULL,
  `rate_cents` int(11) unsigned NOT NULL DEFAULT 0,
  `qb_item_name` varchar(255) NOT NULL DEFAULT '',
  `active` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `created` datetime NOT NULL,
  `updated` datetime NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB",

"CREATE TABLE IF NOT EXISTS `{$p}time_org_setting` (
  `org_id` int(11) unsigned NOT NULL,
  `default_rate_id` int(11) unsigned DEFAULT NULL,
  `increment_minutes` int(11) unsigned DEFAULT NULL,
  `minimum_minutes` int(11) unsigned DEFAULT NULL,
  `qb_customer_name` varchar(255) NOT NULL DEFAULT '',
  `default_billable` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `updated` datetime NOT NULL,
  PRIMARY KEY (`org_id`)
) ENGINE=InnoDB",

"CREATE TABLE IF NOT EXISTS `{$p}time_prepaid_block` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `org_id` int(11) unsigned NOT NULL,
  `minutes` int(11) unsigned NOT NULL,
  `purchased_date` date NOT NULL,
  `notes` text,
  `staff_id` int(11) unsigned DEFAULT NULL,
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `org_id` (`org_id`)
) ENGINE=InnoDB",

"CREATE TABLE IF NOT EXISTS `{$p}time_billing_batch` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `staff_id` int(11) unsigned NOT NULL,
  `format` varchar(32) NOT NULL,
  `date_from` date DEFAULT NULL,
  `date_to` date DEFAULT NULL,
  `entry_count` int(11) unsigned NOT NULL DEFAULT 0,
  `undone` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `undone_by` int(11) unsigned DEFAULT NULL,
  `undone_at` datetime DEFAULT NULL,
  `created` datetime NOT NULL,
  `filters` text,
  `minutes` int(11) unsigned NOT NULL DEFAULT 0,
  `amount_cents` int(11) unsigned NOT NULL DEFAULT 0,
  `filename` varchar(255) NOT NULL DEFAULT '',
  `content` mediumtext,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB",

"CREATE TABLE IF NOT EXISTS `{$p}time_audit` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `entry_id` int(11) unsigned NOT NULL,
  `staff_id` int(11) unsigned NOT NULL,
  `action` varchar(16) NOT NULL,
  `old_value` text,
  `new_value` text,
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `entry_id` (`entry_id`)
) ENGINE=InnoDB",

            self::timerTableSql(),
        );
    }

    /**
     * Upgrade steps, keyed by the version they bring the schema up to.
     * Fresh installs never run these: createStatements() is already current.
     */
    static function upgrades() {
        $p = TABLE_PREFIX;
        return array(
            2 => array(
                // Entries keep the organization they were logged against.
                "ALTER TABLE `{$p}time_entry` ADD `org_id` int(11) unsigned DEFAULT NULL AFTER `staff_id`, ADD KEY `org_id` (`org_id`)",
            ),
            3 => array(
                // Start/stop timer that survives page reloads.
                self::timerTableSql(),
            ),
            4 => array(
                // Billed batches keep the exact file they produced, so a re-download matches.
                "ALTER TABLE `{$p}time_billing_batch` ADD `filters` text, ADD `minutes` int(11) unsigned NOT NULL DEFAULT 0,"
                    . " ADD `amount_cents` int(11) unsigned NOT NULL DEFAULT 0, ADD `filename` varchar(255) NOT NULL DEFAULT '',"
                    . " ADD `content` mediumtext",
            ),
            5 => array(
                // Managed-service clients: new time starts as not billable.
                "ALTER TABLE `{$p}time_org_setting` ADD `default_billable` tinyint(1) unsigned NOT NULL DEFAULT 1 AFTER `qb_customer_name`",
            ),
        );
    }

    /**
     * Creates or upgrades the tables once per schema version. Safe to call on every
     * request: it reads one config value and returns unless work is due.
     */
    static function ensureInstalled() {
        $config = new Config(self::CONFIG_NAMESPACE);
        $current = (int) $config->get('schema_version');
        if ($current >= self::VERSION)
            return true;

        if ($current == 0) {
            $steps = self::createStatements();
        } else {
            $steps = array();
            foreach (self::upgrades() as $version => $sqls) {
                if ($version > $current)
                    $steps = array_merge($steps, $sqls);
            }
        }

        foreach ($steps as $sql) {
            if (!db_query($sql)) {
                self::logError("Schema update to version " . self::VERSION . " failed: " . db_error());
                return false;
            }
        }
        $config->set('schema_version', self::VERSION);
        return true;
    }

    /** Drops every plugin table and the stored schema version. Destroys all time data. */
    static function dropAll() {
        foreach (self::tables() as $t)
            db_query('DROP TABLE IF EXISTS `' . self::table($t) . '`');
        db_query('DELETE FROM `' . CONFIG_TABLE . '` WHERE `namespace` = '
            . db_input(self::CONFIG_NAMESPACE));
    }

    private static function logError($msg) {
        global $ost;
        if ($ost)
            $ost->logError('Time Tracking plugin', $msg, false);
        else
            error_log('Time Tracking plugin: ' . $msg);
    }
}
