#!/usr/bin/env python3
"""Checks the Time panel and plugin pages as an osTicket admin (tadmin, whose role is View only,
so only the admin flag grants Time Tracking permissions). TEST copy only.

    python3 dev/check_admin_view.py <acme_ticket_id>
"""
import importlib.util, os, sys

HERE = os.path.dirname(os.path.abspath(__file__))
spec = importlib.util.spec_from_file_location("smoke", os.path.join(HERE, "smoke_time_panel.py"))
smoke = importlib.util.module_from_spec(spec)
spec.loader.exec_module(smoke)
check = smoke.check


def main(acme):
    admin = smoke.Agent("tadmin")
    page = admin.get("/scp/tickets.php?id=%s" % acme)
    check("admin's ticket page has the Time panel", "window.TTConfig" in page)
    s, d = admin.api("GET", "tickets/%s/entries" % acme)
    check("admin gets every capability through the admin flag",
          s == 200 and d["can"] == {"log": True, "edit_others": True, "view_rates": True, "reports": True}, (s, d.get("can")))
    check("admin sees amounts", "amount_cents" in d["totals"] and all("rate_cents" in r for r in d["rates"]), d["totals"])
    check("admin can modify others' entries", all(e["can_modify"] for e in d["entries"] if not e["billed"]), d["entries"])

    s, d = admin.api("POST", "tickets/%s/entries" % acme, {"work_date": "2026-11-26", "minutes": 10, "billable": 1, "description": "admin check"})
    e = smoke.newest(d, d["me"]) if s == 200 else None
    check("admin logs time", s == 200 and e and e["minutes"] == 10, (s, d))
    if e:
        s, d = admin.api("POST", "tickets/%s/entries/%s/delete" % (acme, e["id"]))
        check("admin deletes it again", s == 200, (s, d))

    for path, marker in (("/scp/ajax.php/timetracking/admin/billing", "TTAdminConfig"),
                         ("/scp/ajax.php/timetracking/reports", "TTReportsConfig")):
        p = admin.get(path)
        check("admin opens %s" % path.rsplit("/", 1)[-1], marker in p and 'href="/scp/logs.php"' in p)
    for path in ("reports/unbilled", "reports/prepaid", "reports/batches", "admin/billing/data"):
        s, d = admin.api("GET", path)
        check("admin reads %s" % path, s == 200, (s, d))
    print("\n%d failed" % len(smoke.failures))
    return 1 if smoke.failures else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1]))
