#!/usr/bin/env python3
"""Builds QuickBooks Online import test files from the TEST copy (step 10).

    python3 dev/make_qbo_test_files.py <acme_ticket_id> <brightside_ticket_id> <coastal_ticket_id> [out_dir]

Signs in as mlead, logs a set of entries that cover every billing case (prepaid split,
minimum, rounding, non-billable, two rates), exports each format WITHOUT marking anything
billed, then deletes the entries again. Files land in out_dir (default /tmp/qbo-test).
"""
import datetime, importlib.util, os, sys

HERE = os.path.dirname(os.path.abspath(__file__))
spec = importlib.util.spec_from_file_location("smoke", os.path.join(HERE, "smoke_time_panel.py"))
smoke = importlib.util.module_from_spec(spec)
spec.loader.exec_module(smoke)


def main(acme, bright, coastal, out):
    lead = smoke.Agent("mlead")
    today = datetime.date.today().isoformat()
    cases = (
        (acme, 540, 1, "Server migration to new hardware"),     # runs past the prepaid block: split
        (bright, 95, 1, "Firewall rule cleanup"),              # 6-min rounding: 96 min
        (bright, 7, 1, "VPN log review"),                      # 30-min minimum
        (coastal, 40, 1, "Access point site survey, conference room"),  # 60-min minimum, Onsite rate
        (coastal, 20, 0, "Warranty follow-up (no charge)"),    # not billable
    )
    made = []
    try:
        for tid, minutes, billable, desc in cases:
            s, d = lead.api("POST", "tickets/%s/entries" % tid,
                            {"work_date": today, "minutes": minutes, "billable": billable, "description": desc})
            if s != 200:
                raise SystemExit("could not log test entry: %s %s" % (s, d))
            made.append((tid, smoke.newest(d, d["me"])["id"]))

        f = {"from": today, "to": today}
        s, d = lead.api("GET", "reports/unbilled?from=%s&to=%s" % (today, today))
        ids = ",".join(str(e["id"]) for g in d["report"]["orgs"] for e in g["entries"])
        print("%d unbilled entries today, %s to invoice" % (d["report"]["count"], d["report"]["totals"]["amount_cents"]))

        os.makedirs(out, exist_ok=True)
        exports = (
            ("2-invoices-per-entry.csv", {"format": "qbo_invoice", "start_number": "9001", "invoice_date": today, "due_days": "30", "group": "entry"}),
            ("3-invoices-per-rate.csv", {"format": "qbo_invoice", "start_number": "9101", "invoice_date": today, "due_days": "30", "group": "rate"}),
            ("4-plain.csv", {"format": "plain"}),
        )
        for name, opts in exports:
            s, d = lead.api("POST", "reports/export", dict(f, expect=ids, **opts))
            if s != 200 or d.get("batch") is not None:
                raise SystemExit("export %s failed: %s %s" % (name, s, d))
            with open(os.path.join(out, name), "w", newline="") as fh:
                fh.write(d["content"])
            print("wrote", name)
    finally:
        for tid, eid in made:
            lead.api("POST", "tickets/%s/entries/%s/delete" % (tid, eid))


if __name__ == "__main__":
    main(sys.argv[1], sys.argv[2], sys.argv[3], sys.argv[4] if len(sys.argv) > 4 else "/tmp/qbo-test")
