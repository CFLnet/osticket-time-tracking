# Time Tracking & Billing Export for osTicket

Log time on osTicket tickets, bill it with your own rates and prepaid hour blocks, and export
invoices that QuickBooks Online imports. Made for small IT support businesses (MSPs) with 1 to 10
technicians who run osTicket themselves.

> **Beta (0.9.0).** It's in daily use at CFLnet, the MSP that built it, on osTicket 1.18.3.
> Back up your osTicket database before installing, and please report anything that goes wrong.

It's a normal osTicket plugin: it **never changes osTicket's own files**, so osTicket upgrades
don't remove it. Free and open source under the GNU GPL v2, the same license as osTicket.

## What it does

**For technicians**
- A **Time** tab on every ticket: time logged, billable time, prepaid hours left, and the list of
  entries. Add, edit and delete entries; type times as `90`, `1:30`, `1.5h` or `1h 30m`.
- A **timer** per ticket that keeps running across page reloads and other browsers.
- A **Log time** box under the Reply and Internal Note forms, so time goes in with the reply.
- Technicians without the "View rates and amounts" permission see hours only, never dollars.

**For whoever does the billing**
- **Rates** (e.g. Remote Support $125/hr), each with its QuickBooks product/service name.
- **Per organization:** default rate, billing increment (e.g. round up to 15 minutes), minimum
  charge per entry, QuickBooks customer name, and whether new time starts as billable (handy for
  managed-service clients whose work is included).
- **Prepaid hour blocks:** time draws down the oldest block first; anything beyond it is charged.
- **Reports:** unbilled time by date range, organization and technician, with totals per
  organization; prepaid balances with a low-balance warning.
- **Exports:** QuickBooks Online **invoices** CSV (one invoice per customer, a line per entry or per
  rate) and a plain CSV with every field. Exported time is **marked as billed** so it never exports
  twice; each batch can be downloaded again or **undone**.

Every entry keeps the rate it was logged at, so changing a price later doesn't change past time, and
every create, edit, delete, bill and undo is recorded in an audit table.

## Requirements

| | Tested on |
|---|---|
| osTicket | 1.18.2 and 1.18.3 |
| PHP | 8.0, 8.1 and 8.2 |
| Database | MariaDB 10.1 (in production) and 10.11; MySQL 5.7 (table and query checks) |
| QuickBooks | QuickBooks Online (US), invoice import |

## Install

Short version: copy the `time-tracking` folder from the release zip into osTicket's
`include/plugins/` folder, then **Admin Panel → Manage → Plugins → Add New Plugin → Install**, enable
it and add an instance. Full steps, including backup, permissions and billing setup:
**[docs/INSTALL.md](docs/INSTALL.md)**.

Download the zip from the [Releases](../../releases) page (not the green "Code" button, which
includes the test tools).

## QuickBooks Online

The invoice export is built for **Settings → Import data → Invoices** in QuickBooks Online. See
**[docs/QUICKBOOKS.md](docs/QUICKBOOKS.md)** for setting up customers and products, the import
mapping, and what to know about invoice numbers. QuickBooks Online can't import time activities
from a file, so the plugin exports invoices rather than timesheets.

## Known limitations

- Admin Panel → Applications: clicking the tab itself shows "page not found" (osTicket links it to a
  page it doesn't include). Use the **Billing setup** and **Time reports** menu items.
- QuickBooks: the **Customer** column has to be mapped by hand on the import screen.
- Only US-style QuickBooks Online companies have been tested (dates as month/day/year).
- Clients that aren't in an osTicket organization can't go on QuickBooks invoices (the plain CSV
  still includes them).

## Help, bugs and ideas

Open an [issue](../../issues) with your osTicket, PHP and database versions, what you did and what
happened. Security problems: please report them privately, see [SECURITY.md](SECURITY.md).
Contributions are welcome, see [CONTRIBUTING.md](CONTRIBUTING.md).

## For developers

A Docker test copy of osTicket with sample data, unit tests and end-to-end test scripts are
included. See **[docs/DEVELOPMENT.md](docs/DEVELOPMENT.md)**.

## License

Copyright (C) 2026 CFLnet.

This program is free software; you can redistribute it and/or modify it under the terms of the GNU
General Public License version 2 as published by the Free Software Foundation. It is distributed in
the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See [LICENSE](LICENSE) for details.

This is an independent project, not affiliated with or endorsed by the makers of osTicket or by
Intuit (QuickBooks).
