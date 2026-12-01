# Install

Time Tracking & Billing Export for osTicket, version 0.9.0 (beta).

The plugin adds one folder, `include/plugins/time-tracking/`, and seven database tables whose names
start with your table prefix plus `time_` (usually `ost_time_...`). It doesn't change any osTicket
file. Allow about an hour, at a quiet time.

**Before you start:** osTicket 1.18, PHP 8.0 to 8.2, MySQL 5.7+ or MariaDB 10.1+. Check yours under
**Admin Panel → Dashboard → Information**.

## 1. Back up

Find osTicket's folder (the one with `main.inc.php` and `scp/`) and its database settings:

```bash
OST=/var/www/osticket          # change to your osTicket folder
grep -E "DBHOST|DBNAME|DBUSER|TABLE_PREFIX" $OST/include/ost-config.php
```

Back up the database and the files (use the names from `ost-config.php`; it asks for the password):

```bash
mysqldump --single-transaction -u DBUSER -p DBNAME > ~/osticket-before-timetracking-$(date +%F).sql
sudo tar -czf ~/osticket-files-before-timetracking-$(date +%F).tgz -C "$OST" .
ls -lh ~/osticket-*before-timetracking*
```

## 2. Copy the plugin folder

Download `time-tracking-0.9.0.zip` from the [Releases](../../../releases) page. It holds one folder,
`time-tracking/`, which must end up as `include/plugins/time-tracking/`:

```bash
cd $OST/include/plugins
sudo unzip ~/time-tracking-0.9.0.zip          # install unzip first if it's missing
sudo chown -R --reference=. time-tracking     # same owner as the other plugin files
ls time-tracking                              # assets  class.TimeTrackingPlugin.php  config.php  lib  plugin.php
```

Or unzip it on your computer and copy the `time-tracking` folder with an SFTP program (for example
WinSCP), then run the `chown` line.

## 3. Install and enable

As an osTicket admin:

1. **Admin Panel → Manage → Plugins → Add New Plugin.** Find "Time Tracking & Billing Export" and
   click **Install**.
2. Enable it in the plugin list.
3. Click the plugin's name and add an instance (**Instances → Add New Instance**):
   - **Name:** anything, e.g. your company name
   - **Status:** Active
   - **Billing increment (minutes):** billable time is rounded up to this, e.g. `15`. `0` or `1` = no rounding.
   - **Minimum charge per entry (minutes):** e.g. `30`, or `0` for none
   - **Low prepaid balance warning (hours):** e.g. `2`
   - **Delete all time data when uninstalled:** leave **unticked**
4. Reload the page. The plugin creates its tables on this first load.

Check: **Admin Panel → Applications** now lists **Billing setup** and **Time reports**. (Clicking the
Applications tab itself shows "page not found": a known osTicket quirk. Use the menu items.)

## 4. Permissions

**Admin Panel → Agents → Roles**, edit a role, **Permissions** tab, **Time Tracking** section:

| Permission | Allows |
|---|---|
| Log time | Log, edit and delete your own time |
| Edit others' time | Edit and delete other agents' time |
| View rates and amounts | See rates and dollar amounts (otherwise hours only) |
| Run billing exports | Open the reports, export, and undo billed batches |

A typical setup: technicians get **Log time** only; whoever bills gets all four. osTicket admins get
everything automatically. Exporting needs both **Run billing exports** and **View rates and amounts**,
because the files contain amounts.

## 5. Billing setup

**Admin Panel → Applications → Billing setup.**

**Rates.** Add your hourly rates, for example:

| Name | Price / hour | QuickBooks product/service |
|---|---|---|
| Remote Support | 125.00 | Remote Support |
| Onsite Support | 150.00 | Onsite Support |

The QuickBooks name must match the product's name in QuickBooks Online exactly (Sales → Products
and services). Rates can be made inactive but not deleted, because past time refers to them. A new
price only applies to time logged afterwards.

Then set **Default rate for organizations without one**. Without it, time for an organization that
has no rate of its own bills $0.

**Organizations.** For each client organization you bill:

- **QuickBooks customer:** the name exactly as in QuickBooks (Sales → Customers), including
  punctuation, e.g. "Acme Dental, LLC". Needed for QuickBooks invoices.
- **Default rate**, **Increment** and **Minimum:** leave empty to use the defaults.
- **New time:** untick **Billable** for clients whose work is included (managed services), so new
  time starts as not billable and technicians tick Billable only for extra work.

Clients whose users aren't in any organization can't be invoiced through QuickBooks. Put billable
clients' users in an organization (**Users → Organizations**).

**Prepaid hour blocks.** If a client buys a block of hours, add it with the date it was bought. Time is
drawn from the oldest block first, and only from blocks bought on or before the work date. Time
beyond the blocks is charged at the entry's rate.

## 6. Quick check

On a ticket you can safely add a note to:

- The ticket has a **Time** tab. Add a 1-minute entry and check the billable time follows your
  minimum and increment.
- Post an **internal note** with `abc` in the **Log time** box: it's refused with a message. With
  `0:01` it posts and the time appears on the Time tab.
- **Time reports** (link on the Time tab, or Applications → Time reports) shows the entries.
- Delete the test entries from the Time tab.
- As an agent with **Log time** only: no dollar amounts and no Time reports link.

## If something goes wrong

- **Turn it off:** Admin Panel → Manage → Plugins → select it → **Disable**. The Time tab and pages
  disappear; all time data stays. Enable it again later with nothing lost.
- **Remove it:** with "Delete all time data when uninstalled" unticked, deleting the plugin keeps the
  data. Then remove the `include/plugins/time-tracking` folder.
- **Delete the data too:** tick "Delete all time data when uninstalled" in the instance settings, then
  delete the plugin **while it's enabled**. This drops the seven tables and can't be undone.
- **Full rollback:** restore the database and files from step 1.

Look in **Admin Panel → Dashboard → System Logs** for entries titled "Time Tracking". Time typed
into a reply's Log time box that couldn't be saved is logged there (the reply itself is never lost).

## Upgrading the plugin

Back up, replace the `include/plugins/time-tracking` folder with the new one, and reload any admin
page. Database changes are applied automatically on the first page load.

## Billing each month

1. **Time reports → Unbilled time → Last month.** Check the totals per organization.
2. Optional: **Export → Plain CSV** with "Mark as billed" unticked, to review in a spreadsheet.
3. **Export → QuickBooks Online invoices**, with "Mark as billed" ticked. See
   [QUICKBOOKS.md](QUICKBOOKS.md) for the import.
4. If an import goes wrong: delete the imported invoices in QuickBooks first, then **Billed batches →
   Undo** that batch, fix the time, and export again. Never undo a batch whose invoices are still in
   QuickBooks, or the time would be invoiced twice.
