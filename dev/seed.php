<?php
/**
 * Sample data for the osTicket TEST COPY. Never run against a live system.
 *
 *   cd docker
 *   docker compose exec web php /opt/dev/seed.php
 *
 * Safe to run more than once: anything that already exists is skipped.
 * Creates organizations, client users, two test agents, tickets, Time Tracking
 * role permissions, and sample rates / org settings / a prepaid block.
 */
if (PHP_SAPI !== 'cli')
    die("CLI only\n");

// Load osTicket the same way api/cron.php does.
chdir('/var/www/html/api');
require 'api.inc.php';

// osTicket hides errors; make failures visible on the console.
set_exception_handler(function ($e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
});
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR)))
        fwrite(STDERR, "FATAL: {$e['message']} at {$e['file']}:{$e['line']}\n");
});

// Test-only agent logins for this throwaway test copy (localhost-bound).
// Agent emails need a domain with DNS records (osTicket checks), hence example.com.
const SEED_AGENTS = array(
    // username => [first, last, email, role, password, notes]
    'ttech'  => array('Taylor', 'Tech', 'ttech@example.com', 'Expanded Access', 'Tech-Test-2026!',
                      'Tech: can log time, no rates'),
    'mlead'  => array('Morgan', 'Lead', 'mlead@example.com', 'All Access', 'Lead-Test-2026!',
                      'Lead tech: all time tracking permissions, not an osTicket admin'),
    'tadmin' => array('Avery', 'Admin', 'tadmin@example.com', 'View only', 'Admin-Test-2026!',
                      'osTicket admin for testing Billing setup; role grants no Time Tracking permissions', true),
);

const SEED_ORGS = array(
    'Acme Dental' => array(
        'qb' => 'Acme Dental, LLC', 'rate' => 'Remote Support', 'increment' => 15, 'minimum' => 15,
        'block_hours' => 10, 'block_date' => '2026-11-01',
        'users' => array('Dana Molar' => 'dana@acmedental.example', 'Rob Enamel' => 'rob@acmedental.example'),
    ),
    'Brightside Law Group' => array(
        'qb' => 'Brightside Law Group', 'rate' => 'Remote Support', 'increment' => 6, 'minimum' => 30,
        'users' => array('Priya Counsel' => 'priya@brightsidelaw.example', 'Sam Brief' => 'sam@brightsidelaw.example'),
    ),
    'Coastal Realty' => array(
        'qb' => 'Coastal Realty Inc.', 'rate' => 'Onsite', 'increment' => 15, 'minimum' => 60,
        'users' => array('Jordan Shore' => 'jordan@coastalrealty.example', 'Lee Harbor' => 'lee@coastalrealty.example'),
    ),
);

// subject => [user email, assigned agent username or null, message]
const SEED_TICKETS = array(
    'Front desk PC will not boot'          => array('dana@acmedental.example', 'ttech', 'The reception computer shows a black screen after the logo.'),
    'Add new hygienist to Office 365'      => array('rob@acmedental.example', 'ttech', 'We hired a new hygienist starting Monday and need an email account.'),
    'X-ray software license renewal'       => array('dana@acmedental.example', 'mlead', 'The imaging software says the license expires in 7 days.'),
    'VPN drops every hour'                 => array('priya@brightsidelaw.example', 'mlead', 'Remote staff lose the VPN connection roughly every hour.'),
    'Printer on 2nd floor jams'            => array('sam@brightsidelaw.example', 'ttech', 'The Ricoh on the second floor jams on every double-sided job.'),
    'Set up new partner laptop'            => array('priya@brightsidelaw.example', null, 'New partner joining next week, please prepare a laptop.'),
    'Wi-Fi slow in conference room'        => array('jordan@coastalrealty.example', 'ttech', 'Video calls in the conference room keep freezing.'),
    'Install security cameras at new office' => array('lee@coastalrealty.example', 'mlead', 'We need four cameras installed at the Bayside office.'),
    'Password reset for MLS portal'        => array('jordan@coastalrealty.example', null, 'Locked out of the MLS portal after a password change.'),
);

const SEED_RATES = array(
    // name => [cents per hour, QuickBooks product/service]
    'Remote Support' => array(12500, 'Remote Support'),
    'Onsite'         => array(15000, 'Onsite Support'),
    'After Hours'    => array(18750, 'After Hours Support'),
);

// Time Tracking permissions per role, set exactly (others in the group are removed),
// so Taylor Tech is a "log time, no dollars" tech and Morgan Lead has everything.
const SEED_TT_PERMS = array('timetracking.log', 'timetracking.edit_others',
    'timetracking.view_rates', 'timetracking.export');
const SEED_ROLE_PERMS = array(
    'All Access'      => array('timetracking.log', 'timetracking.edit_others', 'timetracking.view_rates', 'timetracking.export'),
    'Expanded Access' => array('timetracking.log'),
);

function say($msg) { echo $msg, "\n"; }

function roleId($name) {
    $role = Role::lookup(array('name' => $name));
    if (!$role)
        throw new Exception("Role not found: $name");
    return $role->getId();
}

// ---- Organizations and users ---------------------------------------------

$orgIds = array();
foreach (SEED_ORGS as $name => $o) {
    $existing = Organization::lookup(array('name' => $name));
    $org = $existing ?: Organization::fromVars(array('name' => $name));
    $orgIds[$name] = $org->getId();
    say(($existing ? 'exists ' : 'created') . "  org    $name (#{$org->getId()})");

    foreach ($o['users'] as $uname => $email) {
        $existing = User::lookupByEmail($email);
        $user = $existing ?: User::fromVars(array('name' => $uname, 'email' => $email, 'org_id' => $org->getId()));
        if (!$user)
            throw new Exception("Could not create user $email");
        say(($existing ? 'exists ' : 'created') . "  user   $uname <$email>");
    }
}

// ---- Agents ---------------------------------------------------------------

$supportDept = Dept::lookup(array('name' => 'Support'));
$agents = array();
foreach (SEED_AGENTS as $username => $a) {
    list($first, $last, $email, $roleName, $password, $notes) = $a;
    $isAdmin = !empty($a[6]);
    $staff = Staff::lookup($username);
    if ($staff) {
        say("exists   agent  $username");
    } else {
        $staff = Staff::create();
        $errors = array();
        $vars = array(
            'username' => $username, 'firstname' => $first, 'lastname' => $last,
            'email' => $email, 'dept_id' => $supportDept->getId(), 'role_id' => roleId($roleName),
            'isvisible' => 1, 'backend' => '', 'notes' => $notes,
            'passwd1' => $password, 'passwd2' => $password, 'welcome_email' => false,
            'assign_use_pri_role' => 1, 'perms' => array(),
        );
        if ($isAdmin)
            $vars['isadmin'] = '1';
        if (!$staff->update($vars, $errors))
            throw new Exception("Could not create agent $username: " . json_encode($errors));
        say("created  agent  $username ($first $last, role $roleName" . ($isAdmin ? ', osTicket admin' : '') . ')');
    }
    $agents[$username] = $staff;
}

// ---- Role permissions -----------------------------------------------------

foreach (SEED_ROLE_PERMS as $roleName => $perms) {
    $role = Role::lookup(array('name' => $roleName));
    $permission = $role->getPermission();
    $changed = false;
    foreach (SEED_TT_PERMS as $p) {
        $want = in_array($p, $perms);
        if ($want != (bool) $permission->has($p)) { $permission->set($p, $want ? 1 : 0); $changed = true; }
    }
    if ($changed) {
        $role->permissions = $permission->toJson();
        $role->save();
    }
    say(($changed ? 'updated' : 'exists ') . "  role   $roleName: " . implode(', ', $perms));
}

// ---- Tickets --------------------------------------------------------------

foreach (SEED_TICKETS as $subject => $t) {
    list($email, $assignee, $message) = $t;
    $exists = Ticket::objects()->filter(array('cdata__subject' => $subject))->count();
    if ($exists) {
        say("exists   ticket $subject");
        continue;
    }
    $user = User::lookupByEmail($email);
    $errors = array();
    $vars = array(
        'name' => (string) $user->getName(), 'email' => $email, 'uid' => $user->getId(),
        'subject' => $subject, 'message' => $message, 'source' => 'Phone',
        'deptId' => $supportDept->getId(), 'topicId' => 10, // Report a Problem
    );
    $ticket = Ticket::create($vars, $errors, 'api', false, false);
    if (!$ticket)
        throw new Exception("Could not create ticket '$subject': " . json_encode($errors));
    if ($assignee)
        $ticket->assignToStaff($agents[$assignee], '', false);
    say("created  ticket #{$ticket->getNumber()} $subject" . ($assignee ? " -> $assignee" : ''));
}

// ---- Plugin billing data (rates, org settings, prepaid block) ---------------

if (!db_num_rows(db_query("SHOW TABLES LIKE '" . TABLE_PREFIX . "time_rate'"))) {
    say('skipped  billing data: Time Tracking plugin tables not found (enable the plugin first)');
    exit(0);
}

$rateIds = array();
foreach (SEED_RATES as $name => $r) {
    $id = db_result(db_query('SELECT id FROM ' . TABLE_PREFIX . 'time_rate WHERE name=' . db_input($name)));
    if (!$id) {
        db_query('INSERT INTO ' . TABLE_PREFIX . 'time_rate (name, rate_cents, qb_item_name, active, created, updated) VALUES ('
            . db_input($name) . ',' . (int) $r[0] . ',' . db_input($r[1]) . ',1,NOW(),NOW())');
        $id = db_insert_id();
        say("created  rate   $name $" . number_format($r[0] / 100, 2) . '/hr');
    } else {
        say("exists   rate   $name");
    }
    $rateIds[$name] = (int) $id;
}

foreach (SEED_ORGS as $name => $o) {
    $orgId = (int) $orgIds[$name];
    db_query('INSERT IGNORE INTO ' . TABLE_PREFIX . 'time_org_setting (org_id, default_rate_id, increment_minutes, minimum_minutes, qb_customer_name, updated) VALUES ('
        . $orgId . ',' . $rateIds[$o['rate']] . ',' . (int) $o['increment'] . ',' . (int) $o['minimum'] . ',' . db_input($o['qb']) . ',NOW())');
    say((db_affected_rows() ? 'created' : 'exists ') . "  billing $name: {$o['rate']}, {$o['increment']}-min increment, {$o['minimum']}-min minimum");

    if (!empty($o['block_hours'])) {
        $has = db_result(db_query('SELECT COUNT(*) FROM ' . TABLE_PREFIX . 'time_prepaid_block WHERE org_id=' . $orgId));
        if (!$has) {
            db_query('INSERT INTO ' . TABLE_PREFIX . 'time_prepaid_block (org_id, minutes, purchased_date, notes, created) VALUES ('
                . $orgId . ',' . ((int) $o['block_hours'] * 60) . ',' . db_input($o['block_date']) . ",'Sample prepaid block',NOW())");
            say("created  block  $name: {$o['block_hours']} hours bought {$o['block_date']}");
        } else {
            say("exists   block  $name");
        }
    }
}

say('done');
