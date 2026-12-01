# Development

## Layout

```
plugin/time-tracking/          The plugin, as installed into osTicket's include/plugins/
  plugin.php                   Manifest (id, version)
  config.php                   Instance settings (defaults, uninstall behaviour)
  class.TimeTrackingPlugin.php bootstrap(): schema, permissions, signals, admin pages
  lib/TTSchema.php             Tables (created and upgraded on first load; versioned)
  lib/TTPermissions.php        Role permissions
  lib/TTBillingCalculator.php  Rounding, minimums, rates, prepaid draw-down (pure PHP)
  lib/TTTime.php               Parses typed times ("90", "1:30", "1.5h", "1h 30m")
  lib/TTEntryService.php       Time entries: validation, permissions, audit, ticket totals, timer
  lib/TTAdminService.php       Billing setup (admins only)
  lib/TTReport.php             Report grouping and filters (pure PHP)
  lib/TTReportService.php      Unbilled time and prepaid balance reports
  lib/TTExport.php             Export files (pure PHP)
  lib/TTExportService.php      Exports and billed batches
  lib/TTAjax.php               JSON endpoints under /scp/ajax.php/timetracking/ and the plugin's pages
  assets/                      Time tab, Billing setup and reports UI (inlined into osTicket pages)
tests/                         Unit tests: php tests/run.php
dev/                           Sample data and end-to-end test scripts for the Docker test copy
docker/                        osTicket + MariaDB test copy
```

## Rules the code follows

- **Never edit osTicket's files.** Everything lives in the plugin folder. Where osTicket has no hook,
  the plugin adds UI with its own JavaScript.
- **osTicket 1.18 on PHP 8.0 to 8.2.** No PHP 8.1+ only syntax. Classes are prefixed `TT` (osTicket
  has no autoloader or namespaces).
- **Money in integer cents, time in integer minutes.** No floats for stored values.
- **Billing logic in plain PHP** with no osTicket dependencies (`TTBillingCalculator`, `TTReport`,
  `TTExport`), so it's unit tested.
- **Permissions are enforced on the server** (`TTEntryService` and friends). Responses contain no
  money fields for agents without "View rates and amounts".
- **Every create, edit, delete, bill and undo of a time entry writes a `time_audit` row** with the old
  and new values as JSON.

## Test copy (Docker)

Needs Docker with Compose. osTicket listens on `http://localhost:8080` (bound to localhost only).

```bash
cd docker
cp .env.example .env            # test-only passwords; set OSTICKET_VERSION to match your site
docker compose up -d --build
```

Open http://localhost:8080/setup/ and run the osTicket installer (database host `db`, database and
user `osticket`, password from `docker/.env`). Then remove the installer:

```bash
docker compose exec web rm -rf /var/www/html/setup
```

In osTicket, install and enable the plugin (Admin Panel → Manage → Plugins; it's already in
`include/plugins/time-tracking`, bind-mounted from `plugin/`, so code changes show on page reload).
Then:

```bash
docker compose exec web php /opt/dev/seed.php
```

The seed is safe to rerun. It creates three organizations (Acme Dental with a 10-hour prepaid block,
Brightside Law Group, Coastal Realty), two client users each, nine tickets, three rates, organization
billing settings, and three test agents with **test-only** passwords (in `dev/seed.php`):

| Agent | Role | Time Tracking |
|---|---|---|
| `ttech` | Expanded Access | Log time only (sees no dollars) |
| `mlead` | All Access | All four permissions, not an osTicket admin |
| `tadmin` | View only | osTicket admin (gets everything through the admin flag) |

## Tests

**Unit tests** (billing math, time parsing, reports, exports):

```bash
php tests/run.php
# or without local PHP:
cd docker && docker compose run --rm tests
```

**End-to-end smoke test** against the running test copy, as the three test agents. It needs the
ticket ids of an Acme, a Brightside and a Coastal ticket (on a fresh install with the seed, `2 5 8`):

```bash
python3 dev/smoke_time_panel.py 2 5 8
```

It posts real test notes and replies on the Coastal ticket, leaves an undone billed batch behind, and
adds a rate named "Smoke Rate" (rates can't be deleted in the UI), so afterwards run:

```bash
cd docker && docker compose exec -T db mariadb -uosticket -posticket-dev osticket \
  -e "DELETE FROM ost_time_rate WHERE name='Smoke Rate'"
```

**Other checks:**

- `python3 dev/check_admin_view.py 2`: the Time tab and pages as an osTicket admin.
- `sh dev/db_compat/run.sh`: creates the tables and runs the plugin's kinds of queries in strict mode
  on MySQL 5.7 and MariaDB 10.1 (throwaway containers).
- `python3 dev/make_qbo_test_files.py 2 5 8 /tmp/qbo-test`: logs a set of entries covering every
  billing case, exports each format without marking anything billed, then deletes the entries.

## Things worth knowing about osTicket

- The plugin folder sits under `include/`, which the web server doesn't serve, so the plugin's JS and
  CSS are inlined into the pages.
- Plugin pages are served through `/scp/ajax.php/timetracking/...` and rendered inside osTicket's own
  header and footer (with a `<base href>`). osTicket's `apps/` dispatcher refuses rewritten requests,
  so it isn't used; no web server rewrite setup is needed.
- osTicket's agent panel loads links through pjax. Links to plugin pages and file downloads need the
  class `no-pjax`.
- osTicket's own submit handler on the reply and note forms shows "Loading..." and disables Post
  before other handlers run. The plugin's check of the Log time box is a capture-phase listener on
  `document` so it runs first. Those forms contain an input named `id`, so read the form's id with
  `getAttribute('id')`, not `form.id`.
- `Http::response()` turns status codes it doesn't know (such as 409) into 500; the plugin sends its
  own JSON errors.
- The Plugins page uninstalls through osTicket's generic Plugin class and never calls the plugin's
  `pre_uninstall()`. "Delete all time data when uninstalled" works by keeping a copy of the setting
  and dropping the tables on the `model.deleted` signal for the plugin's row.
- "Log time" on replies and notes is saved on `threadentry.created`, after osTicket saves the entry,
  so a failed reply logs nothing and bad time input never blocks a reply.

## Billing rules

- Billable minutes per entry = max(minutes, minimum), rounded up to the increment. Zero-minute and
  non-billable entries bill nothing and never take the minimum.
- Each entry stores its rate at the time it was logged (`rate_cents`) and the organization it was
  logged against (`org_id`).
- Prepaid blocks are drawn down first in, first out, in work-date order, only from blocks bought on or
  before the work date. An entry that outlasts a block is split: the covered part is prepaid, the rest
  charged.
- Billed entries (with a `batch_id`) are locked for everyone until their batch is undone.

## Manual browser checks

Some things only a real browser shows (osTicket's page scripts). Before a release, as `ttech`,
`mlead` and an admin:

- Time tab: add, edit and delete an entry; timer start, reload, pause, Stop & log.
- An internal note with `abc` in Log time is refused and the page stays usable; `0:20` posts and logs.
- Time reports: filters, plain CSV export, QuickBooks export with "Mark as billed", the billed entry is
  locked on the ticket, Billed batches → Download saves a file, Undo.
- `ttech` sees no dollars and no reports; `mlead` can't open Billing setup.
- Admin Panel → Applications → Billing setup and Time reports open in the admin layout.
