# QuickBooks Online

The plugin exports a CSV file for **QuickBooks Online → Settings → Import data → Invoices**.
Tested with a US QuickBooks Online company (Intuit developer sandbox) and in production use.

> Try it in a test company first. A free [Intuit Developer](https://developer.intuit.com/) account
> includes sandbox companies, separate from your real books.

## What goes on the invoices

- **One invoice per QuickBooks customer**, numbered from the "First invoice number" you enter.
- **Lines:** one per time entry (the line shows the ticket number and description), or one per rate
  (e.g. "Remote Support: 5 entries, 11/1/2026 to 11/28/2026").
- **Only charged time.** Prepaid hours and non-billable time are left off the invoices, but they are
  still marked as billed along with everything else in the export.
- **Quantity** is hours (up to 4 decimals, e.g. 1.6), **rate** the hourly rate the time was logged at,
  **amount** the plugin's own calculation after minimums and rounding.
- **Dates** are month/day/year without leading zeros (e.g. 3/5/2026).
- **Taxable** is `N` on every line. QuickBooks refuses invoice lines without a Y/N here, even with sales
  tax switched off. If you charge sales tax on services, this needs a change (open an issue).

## Setting up QuickBooks

1. **Customers:** each client organization's **QuickBooks customer** name (Billing setup) must match a
   customer in QuickBooks exactly.
2. **Products and services:** each rate's **QuickBooks product/service** name must match a product or
   service in QuickBooks exactly.
3. **Invoice numbers:** QuickBooks keeps the file's invoice numbers only if **Custom transaction
   numbers** is on (**Account and settings → Sales → Sales form content**). Otherwise it numbers the
   imported invoices itself. If it's on, enter your next real invoice number when exporting.

## Importing

1. **Settings → Import data → Invoices**, choose the file.
2. On the mapping screen, map **Customer** to the Customer field: it doesn't match by itself. Check the
   other columns matched, including **Taxable**.
3. Import, then open the new invoices and compare the totals with the Unbilled time report.

Limits: QuickBooks imports at most **100 invoices** and **1,000 lines** at a time. The plugin refuses
an export over those limits; export a shorter date range or roll lines up per rate.

Every import creates **new** invoices; it never adds lines to an invoice that's already open.

## If an import goes wrong

Delete the imported invoices in QuickBooks, then in the plugin **Time reports → Billed batches →
Undo** that batch. The time becomes unbilled again; fix it and export again. Don't undo a batch whose
invoices are still in QuickBooks, or the time would be invoiced twice.

## What isn't supported

- **Time activities (timesheets):** QuickBooks Online's Import data has no option for time
  activities, so they can't be imported from a file. Sending time records to QuickBooks would need
  Intuit's API (a possible future version).
- **QuickBooks Desktop** (IIF files) and non-US date formats haven't been tested.
