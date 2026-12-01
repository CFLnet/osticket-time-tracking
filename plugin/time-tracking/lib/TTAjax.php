<?php
/**
 * JSON endpoint under /scp/ajax.php/timetracking/ (staff session + CSRF header required;
 * osTicket's scp.js adds the X-CSRFToken header to every jQuery request).
 *
 *   GET  tickets/{tid}/entries               panel data (entries, totals, rates, caps)
 *   POST tickets/{tid}/entries               create
 *   POST tickets/{tid}/entries/{eid}         update
 *   POST tickets/{tid}/entries/{eid}/delete  delete
 *   POST tickets/{tid}/timer/{action}        start | pause | resume | discard
 *   GET  admin/billing, admin/…              Billing setup page and its data (admins)
 *   GET  reports                             Time reports page
 *   GET  reports/options                     organizations and agents for the filters
 *   GET  reports/unbilled?from=&to=&org=&staff=   unbilled time grouped by organization
 *   GET  reports/prepaid                     prepaid balances per organization
 *   POST reports/export                      build a file from the filtered unbilled time; optionally mark it billed
 *   GET  reports/batches                     billed batches
 *   GET  reports/batches/{id}/download       a batch's file, exactly as exported
 *   POST reports/batches/{id}/undo           unbill a batch's entries
 *
 * Every write returns the refreshed panel data, so the client never computes totals.
 */
require_once INCLUDE_DIR . 'class.ajax.php';

class TTAjaxApi extends AjaxController {

    static function routes($dispatcher) {
        $api = new static();
        $dispatcher->append(url('^/timetracking/', patterns('',
            url_get('^tickets/(?P<tid>\d+)/entries$', array($api, 'entries')),
            url_post('^tickets/(?P<tid>\d+)/entries$', array($api, 'create')),
            url_post('^tickets/(?P<tid>\d+)/entries/(?P<eid>\d+)$', array($api, 'update')),
            url_post('^tickets/(?P<tid>\d+)/entries/(?P<eid>\d+)/delete$', array($api, 'delete')),
            url_post('^tickets/(?P<tid>\d+)/timer/(?P<action>start|pause|resume|discard)$', array($api, 'timer')),
            // Billing setup (admins only)
            url_get('^admin/billing$', array($api, 'adminPage')),
            url_get('^admin/billing/data$', array($api, 'adminData')),
            url_post('^admin/rates$', array($api, 'adminSaveRate')),
            url_post('^admin/rates/(?P<id>\d+)$', array($api, 'adminSaveRate')),
            url_post('^admin/default-rate$', array($api, 'adminDefaultRate')),
            url_post('^admin/orgs/(?P<id>\d+)$', array($api, 'adminSaveOrg')),
            url_post('^admin/orgs/(?P<id>\d+)/blocks$', array($api, 'adminAddBlock')),
            url_post('^admin/blocks/(?P<id>\d+)/delete$', array($api, 'adminDeleteBlock')),
            // Reports ("Run billing exports" permission)
            url_get('^reports$', array($api, 'reportsPage')),
            url_get('^reports/options$', array($api, 'reportOptions')),
            url_get('^reports/unbilled$', array($api, 'reportUnbilled')),
            url_get('^reports/prepaid$', array($api, 'reportPrepaid')),
            // Exports and billed batches (also need "View rates and amounts")
            url_post('^reports/export$', array($api, 'export')),
            url_get('^reports/batches$', array($api, 'batches')),
            url_get('^reports/batches/(?P<id>\d+)/download$', array($api, 'batchDownload')),
            url_post('^reports/batches/(?P<id>\d+)/undo$', array($api, 'batchUndo'))
        )));
    }

    static function adminUrl() {
        return ROOT_PATH . 'scp/ajax.php/timetracking/admin/billing';
    }

    static function reportsUrl() {
        return ROOT_PATH . 'scp/ajax.php/timetracking/reports';
    }

    // ---- Pages ------------------------------------------------------------------

    /**
     * Renders a full page inside osTicket's own header and footer. $admin pages use the
     * Admin Panel menus. The page lives under ajax.php/…, so a <base> tag makes
     * osTicket's relative links resolve from /scp/.
     */
    private function page($title, $admin, $tab, $rootId, $asset, $configVar, array $config) {
        global $ost, $cfg, $thisstaff, $nav;
        if ($admin && !defined('ADMINPAGE'))
            define('ADMINPAGE', true);       // header shows the admin menus
        $nav = $admin ? new AdminNav($thisstaff) : new StaffNav($thisstaff);
        if ($tab)
            $nav->setTabActive($tab);
        $ost->addExtraHeader('<base href="' . ROOT_PATH . 'scp/">');
        $ost->setPageTitle($title . ' :: Time Tracking');
        $errors = array();

        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        // header.inc.php sets its own $title, so build the heading first.
        $heading = '<h2>' . Format::htmlchars($title) . '</h2>';
        ob_start();
        require STAFFINC_DIR . 'header.inc.php';
        echo $heading . '<div id="' . $rootId . '" class="tt-admin"><p>Loading…</p></div>';
        echo '<style>' . file_get_contents(__DIR__ . '/../assets/admin-billing.css') . "\n"
            . ($asset !== 'admin-billing' ? file_get_contents(__DIR__ . "/../assets/$asset.css") : '') . '</style>';
        echo '<script type="text/javascript">window.' . $configVar . ' = ' . json_encode($config, $flags) . ";\n"
            . file_get_contents(__DIR__ . "/../assets/$asset.js") . '</script>';
        require STAFFINC_DIR . 'footer.inc.php';
        return ob_get_clean();
    }

    // ---- Billing setup --------------------------------------------------------

    /** Full admin page, rendered inside osTicket's own admin header and footer. */
    function adminPage() {
        global $thisstaff;
        $this->staffOnly();
        if (!$thisstaff->isAdmin())
            Http::response(403, 'Only administrators can open Billing setup.');
        return $this->page('Billing setup', true, 'apps', 'tt-admin', 'admin-billing', 'TTAdminConfig',
            array('url' => ROOT_PATH . 'scp/ajax.php/timetracking/admin'));
    }

    // ---- Reports ------------------------------------------------------------------

    /** Admins get the Admin Panel layout (they open it from Applications); agents the agent panel. */
    function reportsPage() {
        global $thisstaff;
        $this->staffOnly();
        if (!TTPermissions::can($thisstaff, TTPermissions::EXPORT))
            Http::response(403, 'You do not have permission to run time reports.');
        $admin = $thisstaff->isAdmin();
        return $this->page('Time reports', $admin, $admin ? 'apps' : null, 'tt-reports', 'reports', 'TTReportsConfig',
            array('url' => self::reportsUrl(), 'today' => date('Y-m-d')));
    }

    function reportOptions() {
        return $this->runReport(function ($staff) { return TTReportService::options($staff); });
    }

    function reportUnbilled() {
        return $this->runReport(function ($staff) { return TTReportService::unbilled($staff, $_GET); });
    }

    function reportPrepaid() {
        return $this->runReport(function ($staff) { return TTReportService::prepaid($staff); });
    }

    function export() {
        return $this->runReport(function ($staff) { return TTExportService::export($staff, $_POST); });
    }

    function batches() {
        return $this->runReport(function ($staff) { return TTExportService::batches($staff); });
    }

    function batchUndo($id) {
        return $this->runReport(function ($staff) use ($id) {
            TTExportService::undo($staff, (int) $id);
            return TTExportService::batches($staff);
        });
    }

    /** Sends a batch's stored CSV as a file download. */
    function batchDownload($id) {
        global $thisstaff;
        $this->staffOnly();
        try {
            $file = TTExportService::download($thisstaff, (int) $id);
        } catch (TTError $e) {
            $this->fail($e);
        }
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $file['filename']);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . strlen($file['content']));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        echo $file['content'];
        exit;
    }

    private function runReport($fn) {
        global $thisstaff;
        $this->staffOnly();
        try {
            return $this->encode($fn($thisstaff));
        } catch (TTError $e) {
            $this->fail($e);
        }
    }

    function adminData() {
        return $this->runAdmin(function ($staff) { });
    }

    function adminSaveRate($id = null) {
        return $this->runAdmin(function ($staff) use ($id) {
            TTAdminService::saveRate($staff, $id ? (int) $id : null, $_POST);
        });
    }

    function adminDefaultRate() {
        return $this->runAdmin(function ($staff) {
            TTAdminService::setDefaultRate($staff, $_POST['default_rate_id'] ?? '');
        });
    }

    function adminSaveOrg($id) {
        return $this->runAdmin(function ($staff) use ($id) {
            TTAdminService::saveOrg($staff, (int) $id, $_POST);
        });
    }

    function adminAddBlock($id) {
        return $this->runAdmin(function ($staff) use ($id) {
            TTAdminService::addBlock($staff, (int) $id, $_POST);
        });
    }

    function adminDeleteBlock($id) {
        return $this->runAdmin(function ($staff) use ($id) {
            TTAdminService::deleteBlock($staff, (int) $id);
        });
    }

    /** Runs an admin change, then returns the refreshed billing setup data. */
    private function runAdmin($fn) {
        global $thisstaff;
        $this->staffOnly();
        try {
            $fn($thisstaff);
            return $this->encode(TTAdminService::data($thisstaff));
        } catch (TTError $e) {
            $this->fail($e);
        }
    }

    function timer($tid, $action) {
        return $this->run($tid, function ($ticket, $staff) use ($action) {
            TTEntryService::timer($ticket, $staff, $action);
            return TTEntryService::ticketSummary($ticket, $staff);
        });
    }

    function entries($tid) {
        return $this->run($tid, function ($ticket, $staff) {
            return TTEntryService::ticketSummary($ticket, $staff);
        });
    }

    function create($tid) {
        return $this->run($tid, function ($ticket, $staff) {
            TTEntryService::create($ticket, $staff, $_POST);
            return TTEntryService::ticketSummary($ticket, $staff);
        });
    }

    function update($tid, $eid) {
        return $this->run($tid, function ($ticket, $staff) use ($eid) {
            TTEntryService::update($ticket, $staff, (int) $eid, $_POST);
            return TTEntryService::ticketSummary($ticket, $staff);
        });
    }

    function delete($tid, $eid) {
        return $this->run($tid, function ($ticket, $staff) use ($eid) {
            TTEntryService::delete($ticket, $staff, (int) $eid);
            return TTEntryService::ticketSummary($ticket, $staff);
        });
    }

    /** Checks the session and ticket access, runs $fn, and turns errors into JSON. */
    private function run($tid, $fn) {
        global $thisstaff;
        $this->staffOnly();

        $ticket = Ticket::lookup((int) $tid);
        if (!$ticket || !$ticket->checkStaffPerm($thisstaff))
            $this->fail(new TTError('Ticket not found.', 404));

        try {
            return $this->encode($fn($ticket, $thisstaff));
        } catch (TTError $e) {
            $this->fail($e);
        }
    }

    /** Sends the error as JSON. Not Http::response(): it turns codes it doesn't list, such as 409, into 500. */
    private function fail(TTError $e) {
        $body = $this->encode(array(
            'error'  => $e->getMessage(),
            'fields' => (object) $e->fields,
        ));
        http_response_code((int) $e->status);
        header('Content-Type: application/json; charset=UTF-8');
        header('Content-Length: ' . strlen($body));
        echo $body;
        exit;
    }
}
