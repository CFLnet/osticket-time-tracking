<?php
require_once INCLUDE_DIR . 'class.plugin.php';
require_once INCLUDE_DIR . 'class.signal.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/TTSchema.php';
require_once __DIR__ . '/lib/TTPermissions.php';
require_once __DIR__ . '/lib/TTBillingCalculator.php';
require_once __DIR__ . '/lib/TTTime.php';
require_once __DIR__ . '/lib/TTEntryService.php';
require_once __DIR__ . '/lib/TTAdminService.php';
require_once __DIR__ . '/lib/TTReport.php';
require_once __DIR__ . '/lib/TTReportService.php';
require_once __DIR__ . '/lib/TTExport.php';
require_once __DIR__ . '/lib/TTExportService.php';
require_once INCLUDE_DIR . 'class.app.php';

class TimeTrackingPlugin extends Plugin {

    var $config_class = 'TimeTrackingConfig';

    /** bootstrap() runs once per enabled instance; the setup below must run once per request. */
    private static $booted = false;

    function bootstrap() {
        if (self::$booted)
            return;
        self::$booted = true;

        if (!TTSchema::ensureInstalled())
            return;
        TTPermissions::register();
        TTEntryService::$config = $this->getConfig();

        // JSON endpoint for the Time panel (and later the mobile app).
        Signal::connect('ajax.scp', function ($dispatcher) {
            require_once __DIR__ . '/lib/TTAjax.php';
            TTAjaxApi::routes($dispatcher);
        });

        // Time panel on the agent ticket page. object.view is also sent on the client
        // portal, so only act inside the staff panel.
        Signal::connect('object.view', array('TimeTrackingPlugin', 'renderTicketPanel'), 'Ticket');

        // "Log time" box on the reply and internal note forms.
        Signal::connect('threadentry.created', array('TTEntryService', 'logFromThreadEntry'));

        // Billing setup page, listed under Admin Panel > Applications. It is served through
        // ajax.php because osTicket's apps/ dispatcher refuses rewritten requests.
        // (registerAdminApp isn't declared static, and PHP 8 won't call it statically.)
        $apps = new Application();
        $apps->registerAdminApp('Billing setup', ROOT_PATH . 'scp/ajax.php/timetracking/admin/billing',
            array('iconclass' => 'icon-time'));
        // Reports are listed there for admins too. Agents with "Run billing exports" open them
        // from the Time tab on a ticket: osTicket's agent Applications tab would show for every
        // agent and its own landing page doesn't exist.
        $apps->registerAdminApp('Time reports', ROOT_PATH . 'scp/ajax.php/timetracking/reports',
            array('iconclass' => 'icon-bar-chart'));

        // "Delete all time data when uninstalled". osTicket's Plugins page uninstalls through its
        // generic Plugin class, so pre_uninstall() below is never called, and it purges the
        // instance settings before deleting the plugin row. So: keep a copy of the setting in the
        // plugin's own namespace, and drop the tables when osTicket deletes this plugin's row.
        self::rememberDropSetting($this->shouldDropData());
        Signal::connect('model.deleted', array('TimeTrackingPlugin', 'onPluginDeleted'), 'Plugin');
    }

    private static function rememberDropSetting($drop) {
        $c = new Config(TTSchema::CONFIG_NAMESPACE);
        if ((bool) $c->get('drop_on_uninstall') !== (bool) $drop)
            $c->set('drop_on_uninstall', $drop ? 1 : 0);
    }

    /** model.deleted for a Plugin row: if it's this plugin and the admin asked for it, drop the data. */
    static function onPluginDeleted($plugin) {
        if (!$plugin instanceof Plugin || basename((string) $plugin->get('install_path')) !== basename(__DIR__))
            return;
        $c = new Config(TTSchema::CONFIG_NAMESPACE);
        if ($c->get('drop_on_uninstall'))
            TTSchema::dropAll();
    }

    static function renderTicketPanel($ticket, $data = null) {
        global $thisstaff;
        if (!defined('OSTSCPINC') || !$thisstaff || !$ticket instanceof Ticket)
            return;

        $config = array(
            'ticketId' => (int) $ticket->getId(),
            'url'      => ROOT_PATH . 'scp/ajax.php/timetracking/tickets/' . (int) $ticket->getId() . '/entries',
            'reportsUrl' => ROOT_PATH . 'scp/ajax.php/timetracking/reports',
        );
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        echo "\n<style>" . file_get_contents(__DIR__ . '/assets/time-panel.css') . "</style>\n";
        echo '<script type="text/javascript">window.TTConfig = ' . json_encode($config, $flags) . ";\n"
            . file_get_contents(__DIR__ . '/assets/time-panel.js') . "</script>\n";
    }

    /**
     * Data is kept unless an admin ticked "Delete all time data when uninstalled" in an
     * instance's settings. osTicket 1.18.2's Plugins page doesn't call this (see bootstrap);
     * kept for versions that do. dropAll() is safe to run twice.
     */
    function pre_uninstall(&$errors) {
        if ($this->shouldDropData())
            TTSchema::dropAll();
        return true;
    }

    function shouldDropData() {
        if (method_exists($this, 'getInstances')) {
            foreach ($this->getInstances() as $instance) {
                $config = $instance->getConfig();
                if ($config && $config->get('drop_on_uninstall'))
                    return true;
            }
            return false;
        }
        $config = $this->getConfig();
        return $config && $config->get('drop_on_uninstall');
    }
}
