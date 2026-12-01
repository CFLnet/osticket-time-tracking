# Changelog

## 0.9.0-beta (2026-12-01)

First public release. In production use at CFLnet since November 2026 on osTicket 1.18.3.

- Time tab on tickets: totals, prepaid balance, add, edit and delete entries.
- Timer per agent per ticket, kept on the server (survives reloads and other browsers).
- "Log time" box on the Reply and Internal Note forms.
- Role permissions: Log time, Edit others' time, View rates and amounts, Run billing exports.
- Billing setup: rates with QuickBooks names, a default rate, per-organization rate, increment,
  minimum, QuickBooks customer and "new time billable" default, prepaid hour blocks.
- Reports: unbilled time (dates, organization, agent) and prepaid balances with a low-balance warning.
- Exports: QuickBooks Online invoices CSV and plain CSV; billed batches with re-download and undo.
- Audit table for every change to a time entry.
