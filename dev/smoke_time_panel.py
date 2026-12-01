#!/usr/bin/env python3
"""Smoke test for the Time panel endpoint, run on the TEST server only.

    python3 dev/smoke_time_panel.py <acme_ticket_id> <brightside_ticket_id> <coastal_ticket_id>

Signs in as the seeded test agents (passwords read from dev/seed.php), exercises
create / update / delete and the permission rules, then deletes what it created.
Expects the seed data: Acme Dental 15-min increment, 15-min minimum, 10h prepaid;
Brightside 6-min increment, 30-min minimum, Remote Support $125/hr, no prepaid.
The Coastal ticket gets real test replies and internal notes (reply-to: none, so no email).
"""
import http.cookiejar, json, os, re, sys, time, urllib.error, urllib.parse, urllib.request

BASE = os.environ.get("OST_URL", "http://localhost:8080")
HERE = os.path.dirname(os.path.abspath(__file__))
SEED = open(os.path.join(HERE, "seed.php"), encoding="utf-8").read()
failures = []


def password(user):
    m = re.search(r"'%s'\s*=>\s*array\((.*?)\),\s*$" % user, SEED, re.S | re.M)
    return re.findall(r"'([^']*)'", m.group(1))[4]


class Agent:
    def __init__(self, user):
        self.user = user
        self.http = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        page = self.get("/scp/login.php")
        tok = re.search(r'name="__CSRFToken__" value="([^"]+)"', page).group(1)
        self.post_form("/scp/login.php", {"__CSRFToken__": tok, "do": "scplogin",
                                          "userid": user, "passwd": password(user)})
        index = self.get("/scp/index.php")
        self.csrf = re.search(r'<meta name="csrf_token" content="([^"]+)"', index).group(1)

    def get(self, path):
        return self.http.open(BASE + path).read().decode()

    def post_form(self, path, data):
        return self.http.open(BASE + path, urllib.parse.urlencode(data).encode()).read().decode()

    def post_ticket_form(self, tid, fields):
        """Posts the reply or note form the way the browser does (with a ticket lock)."""
        req = urllib.request.Request(BASE + "/scp/ajax.php/lock/ticket/%s" % tid, data=b"", method="POST")
        req.add_header("X-CSRFToken", self.csrf)
        req.add_header("X-Requested-With", "XMLHttpRequest")
        lock = json.loads(self.http.open(req).read().decode())
        page = self.get("/scp/tickets.php?id=%s" % tid)
        tok = re.search(r'name="__CSRFToken__" value="([^"]+)"', page).group(1)
        data = {"__CSRFToken__": tok, "id": tid, "lockCode": lock.get("code", "")}
        data.update(fields)
        return self.post_form("/scp/tickets.php?id=%s" % tid, data)

    def api(self, method, path, data=None, csrf=True):
        url = BASE + "/scp/ajax.php/timetracking/" + path
        body = urllib.parse.urlencode(data or {}).encode() if method == "POST" else None
        req = urllib.request.Request(url, data=body, method=method)
        req.add_header("X-Requested-With", "XMLHttpRequest")
        if csrf:
            req.add_header("X-CSRFToken", self.csrf)
        try:
            r = self.http.open(req)
            return r.status, json.loads(r.read().decode())
        except urllib.error.HTTPError as e:
            raw = e.read().decode()
            try:
                return e.code, json.loads(raw)
            except ValueError:
                return e.code, raw


def check(label, cond, detail=""):
    print(("  ok    " if cond else "  FAIL  ") + label + ("" if cond else "  -> %s" % (detail,)))
    if not cond:
        failures.append(label)


def newest(summary, staff_id):
    mine = [e for e in summary["entries"] if e["staff_id"] == staff_id]
    return max(mine, key=lambda e: e["id"])


def timer_and_reply_checks(tech, coastal):
    entries = "tickets/%s/entries" % coastal
    timer = lambda action: "tickets/%s/timer/%s" % (coastal, action)
    made = []

    s, d = tech.api("POST", timer("discard"))  # clean slate
    s, d = tech.api("POST", timer("start"))
    check("timer starts", s == 200 and d["timer"] and d["timer"]["running"], (s, d.get("timer")))
    time.sleep(2)
    s, d = tech.api("GET", entries)
    check("timer survives a reload (still running, >= 2s)", d["timer"]["running"] and d["timer"]["elapsed_seconds"] >= 2, d["timer"])
    s, d = tech.api("POST", timer("pause"))
    paused = d["timer"]["elapsed_seconds"]
    check("timer pauses", d["timer"]["running"] is False and paused >= 2, d["timer"])
    time.sleep(2)
    s, d = tech.api("GET", entries)
    check("paused timer does not advance", d["timer"]["elapsed_seconds"] == paused, d["timer"])
    s, d = tech.api("POST", timer("resume"))
    check("timer resumes", d["timer"]["running"] is True, d["timer"])
    s, d = tech.api("POST", entries, {"work_date": time.strftime("%Y-%m-%d"), "minutes": d["timer"]["minutes"],
                                      "billable": 1, "description": "From timer", "from_timer": 1})
    check("logging with from_timer clears the timer", s == 200 and d["timer"] is None, (s, d.get("timer")))
    made.append(newest(d, d["me"])["id"])

    s, d = tech.api("POST", timer("start"))
    s, d = tech.api("POST", timer("discard"))
    check("discard removes the timer", d["timer"] is None, d.get("timer"))
    s, d = tech.api("POST", timer("explode"))
    check("unknown timer action refused", s in (400, 404), s)

    # Reply with "Log time": 0:45 billable, no description -> description from the reply text.
    tech.api("POST", timer("start"))
    tech.post_ticket_form(coastal, {"a": "reply", "reply-to": "none", "response": "Moved the access point to the ceiling.",
                                    "tt_time": "0:45", "tt_billable": "1", "tt_rate_id": "", "tt_from_timer": "1"})
    s, d = tech.api("GET", entries)
    e = newest(d, d["me"]); made.append(e["id"])
    check("reply logs 45 min with a thread link", e["minutes"] == 45 and e["thread_entry_id"], e)
    check("reply description defaults to the reply text", e["description"].startswith("Reply: Moved the access point"), e["description"])
    check("Coastal default rate (Onsite) used", e["rate_name"] == "Onsite", e["rate_name"])
    check("reply with tt_from_timer clears the timer", d["timer"] is None, d.get("timer"))

    # Internal note: 20 min, not billable, own description.
    tech.post_ticket_form(coastal, {"a": "postnote", "title": "Site visit", "note": "Checked the switch.",
                                    "tt_time": "20", "tt_description": "Switch check"})
    s, d = tech.api("GET", entries)
    e = newest(d, d["me"]); made.append(e["id"])
    check("note logs 20 min, not billable, own description",
          e["minutes"] == 20 and not e["billable"] and e["description"] == "Switch check" and e["thread_entry_id"], e)

    # Bad time on a reply: the reply still posts, no entry, a warning is logged.
    before = len(d["entries"])
    tech.post_ticket_form(coastal, {"a": "postnote", "title": "x", "note": "Note with bad time.", "tt_time": "abc"})
    s, d = tech.api("GET", entries)
    check("unreadable time on a note logs nothing", len(d["entries"]) == before, len(d["entries"]))

    # No time given: nothing logged.
    tech.post_ticket_form(coastal, {"a": "postnote", "title": "y", "note": "Plain note."})
    s, d = tech.api("GET", entries)
    check("note without time logs nothing", len(d["entries"]) == before, len(d["entries"]))
    return made


def admin_checks(admin, tech, bright, sample_ticket):
    """Billing setup page and endpoints. Restores Brightside's settings and removes what it adds."""
    s, d = tech.api("GET", "admin/billing/data")
    check("non-admin cannot read billing setup (403)", s == 403, s)
    s, d = tech.api("POST", "admin/rates", {"name": "x", "rate": "1"})
    check("non-admin cannot add a rate (403)", s == 403, s)

    page = admin.get("/scp/ajax.php/timetracking/admin/billing")
    check("billing setup page renders in the admin layout",
          "TTAdminConfig" in page and "<h2>Billing setup</h2>" in page and 'href="/scp/logs.php"' in page, page[:300])
    index = admin.get("/scp/settings.php")
    check("Billing setup is listed under Applications", "timetracking/admin/billing" in index)
    check("Time reports is listed under Applications", "timetracking/reports" in index)
    page = admin.get("/scp/ajax.php/timetracking/reports")
    check("reports page renders in the admin layout for admins",
          "TTReportsConfig" in page and 'href="/scp/logs.php"' in page, page[:300])

    s, d = admin.api("GET", "admin/billing/data")
    check("admin loads billing data", s == 200 and len(d["rates"]) >= 3 and d["orgs"], (s, d))
    org = next(o for o in d["orgs"] if o["id"] == int(bright_org_id(d)))
    original = {k: ("" if org[k] is None else org[k]) for k in ("default_rate_id", "increment_minutes", "minimum_minutes", "qb_customer_name")}
    original["default_billable"] = 1 if org["default_billable"] else 0
    acme = next(o for o in d["orgs"] if o["name"] == "Acme Dental")
    check("Acme shows its prepaid block and balance", acme["blocks"] and acme["prepaid"]["bought_minutes"] == 600, acme)

    s, d = admin.api("POST", "admin/rates", {"name": "Smoke Rate", "rate": "$1,099.99", "qb_item_name": "Smoke Item", "active": 1})
    rate = next((r for r in d.get("rates", []) if r["name"] == "Smoke Rate"), None)
    check("admin adds a rate ($1,099.99 -> 109999 cents)", s == 200 and rate and rate["rate_cents"] == 109999, (s, d))
    s, d = admin.api("POST", "admin/rates", {"name": "Smoke Rate", "rate": "10", "active": 1})
    check("duplicate rate name rejected", s == 400 and "name" in d.get("fields", {}), (s, d))
    s, d = admin.api("POST", "admin/rates", {"name": "Bad price", "rate": "12.345", "active": 1})
    check("bad price rejected", s == 400 and "rate" in d.get("fields", {}), (s, d))
    s, d = admin.api("POST", "admin/rates/%d" % rate["id"], {"name": "Smoke Rate", "rate": "50", "qb_item_name": "Smoke Item", "active": 0})
    rate = next(r for r in d["rates"] if r["id"] == rate["id"])
    check("admin edits a rate (price, inactive)", rate["rate_cents"] == 5000 and rate["active"] is False, rate)
    s, d = admin.api("POST", "admin/default-rate", {"default_rate_id": rate["id"]})
    check("inactive rate refused as the default", s == 400, (s, d))

    s, d = admin.api("GET", "admin/billing/data")
    remote =next(r for r in d["rates"] if r["name"] == "Remote Support")
    s, d = admin.api("POST", "admin/default-rate", {"default_rate_id": remote["id"]})
    check("admin sets the default rate", s == 200 and d["default_rate_id"] == remote["id"], (s, d.get("default_rate_id")))
    s, p = admin.api("GET", "tickets/%s/entries" % sample_ticket)
    check("ticket in an org without settings uses the default rate", p["defaults"]["rate_id"] == remote["id"], p.get("defaults"))
    s, d = admin.api("POST", "admin/default-rate", {"default_rate_id": ""})
    check("admin clears the default rate", s == 200 and d["default_rate_id"] is None, d.get("default_rate_id"))

    s, d = admin.api("POST", "admin/orgs/%d" % org["id"], {"default_rate_id": remote["id"], "increment_minutes": "10",
                                                        "minimum_minutes": "", "qb_customer_name": "Brightside LG"})
    o = next(x for x in d.get("orgs", []) if x["id"] == org["id"])
    check("admin saves org settings (empty minimum = default)",
          s == 200 and o["increment_minutes"] == 10 and o["minimum_minutes"] is None and o["qb_customer_name"] == "Brightside LG", o)
    check("organizations start as billable", o["default_billable"] is True, o)
    s, d = admin.api("POST", "admin/orgs/%d" % org["id"], dict(original, default_billable=0))
    o = next(x for x in d.get("orgs", []) if x["id"] == org["id"])
    check("admin makes new time not billable by default (managed client)", s == 200 and o["default_billable"] is False, o)
    s, p = tech.api("GET", "tickets/%s/entries" % bright)
    check("the ticket panel starts new time as not billable", p["defaults"].get("billable") is False, p.get("defaults"))
    s, d = admin.api("POST", "admin/orgs/%d" % org["id"], {"increment_minutes": "x"})
    check("bad increment rejected", s == 400 and "increment_minutes" in d.get("fields", {}), (s, d))

    s, d = admin.api("POST", "admin/orgs/%d/blocks" % org["id"], {"hours": "2.5", "purchased_date": "2026-11-01", "notes": "Smoke block"})
    o = next(x for x in d.get("orgs", []) if x["id"] == org["id"])
    check("admin adds a 2.5h prepaid block", s == 200 and o["prepaid"] and o["prepaid"]["bought_minutes"] == 150, o)
    s, e = admin.api("POST", "admin/orgs/%d/blocks" % org["id"], {"hours": "0", "purchased_date": "2026-11-01"})
    check("zero-hour block rejected", s == 400 and "hours" in e.get("fields", {}), (s, e))
    s, d = admin.api("POST", "admin/blocks/%d/delete" % o["blocks"][-1]["id"])
    o = next(x for x in d["orgs"] if x["id"] == org["id"])
    check("admin deletes the block", s == 200 and not o["blocks"], o)

    s, d = admin.api("POST", "admin/orgs/%d" % org["id"], original)
    o = next(x for x in d["orgs"] if x["id"] == org["id"])
    check("Brightside settings restored", o["increment_minutes"] == 6 and o["minimum_minutes"] == 30 and o["default_billable"] is True, o)
    s, p = tech.api("GET", "tickets/%s/entries" % bright)
    check("the ticket panel starts new time as billable again", p["defaults"].get("billable") is True, p.get("defaults"))
    return rate["id"]


def report_checks(tech, lead, acme, bright_entry, today):
    """Step 8: unbilled time and prepaid balance reports. Runs while this run's entries exist."""
    s, d = tech.api("GET", "reports/unbilled")
    check("tech cannot run reports (403)", s == 403, (s, d))
    s, d = tech.api("GET", "reports/prepaid")
    check("tech cannot see prepaid report (403)", s == 403, (s, d))

    s, d = lead.api("GET", "tickets/%s/entries" % acme)
    check("lead's panel offers reports", d["can"].get("reports") is True, d.get("can"))
    panel_remaining = d["prepaid"]["remaining_minutes"]

    page = lead.get("/scp/ajax.php/timetracking/reports")
    check("reports page renders for the lead (agent layout)",
          "window.TTReportsConfig" in page and "<h2>Time reports</h2>" in page
          and 'href="/scp/logs.php"' not in page, page[:300])

    s, opts = lead.api("GET", "reports/options")
    check("report options list orgs and agents", s == 200 and opts["orgs"] and opts["agents"], (s, opts))
    org = {o["name"]: o["id"] for o in opts["orgs"]}

    s, d = lead.api("GET", "reports/unbilled?" + urllib.parse.urlencode(
        {"from": today, "to": today, "org": org["Brightside Law Group"]}))
    check("unbilled report for Brightside today", s == 200 and len(d["report"]["orgs"]) == 1, (s, d))
    g = d["report"]["orgs"][0]
    e = [x for x in g["entries"] if x["id"] == bright_entry]
    check("report shows the 7-min entry as 30 min, $62.50",
          e and e[0]["billable_minutes"] == 30 and e[0]["charged_minutes"] == 30 and e[0]["amount_cents"] == 6250, e)
    check("report entry has ticket and agent", e and e[0]["ticket_number"] and e[0]["staff_name"] == "Morgan Lead", e)
    check("org total equals the sum of its entries",
          g["totals"]["amount_cents"] == sum(x["amount_cents"] for x in g["entries"]), g["totals"])
    check("grand total equals the org total", d["report"]["totals"] == g["totals"], d["report"]["totals"])

    s, d = lead.api("GET", "reports/unbilled?" + urllib.parse.urlencode({"org": org["Acme Dental"]}))
    acme_g = d["report"]["orgs"][0] if d["report"]["orgs"] else {"entries": []}
    staff_ids = {x["staff_id"] for x in acme_g["entries"]}
    tech_id = next(a["id"] for a in opts["agents"] if a["name"] == "Taylor Tech")
    s, d = lead.api("GET", "reports/unbilled?" + urllib.parse.urlencode({"org": org["Acme Dental"], "staff": tech_id}))
    only = [x for g2 in d["report"]["orgs"] for x in g2["entries"]]
    check("agent filter keeps only that agent's time",
          s == 200 and only and all(x["staff_id"] == tech_id for x in only) and len(staff_ids) >= 2, (staff_ids, only))
    check("Acme prepaid time is $0 in the report",
          all(x["amount_cents"] == 0 for x in acme_g["entries"] if x["prepaid_minutes"] == x["billable_minutes"]))

    s, d = lead.api("GET", "reports/unbilled?from=2026-02-30&org=abc")
    check("bad report filters rejected with field errors",
          s == 400 and set(d.get("fields", {})) == {"from", "org"}, (s, d))
    s, d = lead.api("GET", "reports/unbilled?from=2026-12-01&to=2026-11-01")
    check("end before start rejected", s == 400 and "to" in d.get("fields", {}), (s, d))

    s, d = lead.api("GET", "reports/prepaid")
    row = [o for o in d.get("orgs", []) if o["org_name"] == "Acme Dental"]
    check("prepaid report shows Acme with 10h bought", s == 200 and row and row[0]["bought_minutes"] == 600, (s, d))
    check("prepaid report matches the ticket panel balance",
          row and row[0]["remaining_minutes"] == panel_remaining, (row, panel_remaining))
    check("Brightside (no blocks) not in the prepaid report",
          all(o["org_name"] != "Brightside Law Group" for o in d.get("orgs", [])))


def export_checks(tech, lead, bright, bright_entry, today):
    """Step 9: exports, billed batches, the billed lock, re-download and undo. Leaves an undone batch behind."""
    s, opts = lead.api("GET", "reports/options")
    f = {"from": today, "to": today, "org": next(o["id"] for o in opts["orgs"] if o["name"] == "Brightside Law Group")}
    s, d = lead.api("GET", "reports/unbilled?" + urllib.parse.urlencode(f))
    ids = ",".join(str(e["id"]) for g in d["report"]["orgs"] for e in g["entries"])
    check("lead may export", d["can"].get("export") is True, d.get("can"))

    s, d = tech.api("POST", "reports/export", dict(f, format="plain"))
    check("tech cannot export (403)", s == 403, (s, d))
    s, d = tech.api("GET", "reports/batches")
    check("tech cannot list batches (403)", s == 403, (s, d))

    s, d = lead.api("POST", "reports/export", dict(f, format="plain", expect=ids))
    check("plain CSV download without marking billed",
          s == 200 and d["batch"] is None and d["content"].startswith("Entry ID,") and "VPN log review" in d["content"], (s, d))
    s, d = lead.api("POST", "reports/export", dict(f, format="plain", expect="1"))
    check("export refused when the report changed (409)", s == 409, (s, d))
    s, d = lead.api("POST", "reports/export", dict(f, format="qbo_invoice", expect=ids))
    check("invoice export needs a first invoice number", s == 400 and "start_number" in d.get("fields", {}), (s, d))
    s, d = lead.api("POST", "reports/export", dict(f, format="qbo_invoice", start_number="5001", expect=ids))
    check("invoice CSV for Brightside", s == 200 and "\r\n5001,Brightside Law Group," in d["content"]
          and ",62.50," in d["content"], (s, d.get("content") if isinstance(d, dict) else d))
    s, d = lead.api("POST", "reports/export", dict(f, format="csv"))
    check("unknown format rejected", s == 400 and "format" in d.get("fields", {}), (s, d))
    s, d = lead.api("POST", "reports/export", dict(f, format="qbo_time", expect=ids))
    check("retired time activities format rejected", s == 400 and "format" in d.get("fields", {}), (s, d))

    s, d = lead.api("POST", "reports/export", dict(f, format="qbo_invoice", start_number="5101", mark_billed=1, expect=ids))
    batch = d.get("batch") if isinstance(d, dict) else None
    check("invoice export marked as billed", s == 200 and batch and batch["entry_count"] == len(ids.split(","))
          and d["content"].startswith("InvoiceNo,Customer,") and "\r\n5101,Brightside Law Group," in d["content"],
          (s, d))
    if not batch:
        return
    content = d["content"]

    s, d = lead.api("GET", "reports/unbilled?" + urllib.parse.urlencode(f))
    check("billed time leaves the unbilled report", d["report"]["count"] == 0, d["report"])
    s, d = lead.api("POST", "reports/export", dict(f, format="plain", mark_billed=1, expect=""))
    check("nothing exports twice", s == 400 and "no unbilled time" in d.get("error", ""), (s, d))
    s, d = lead.api("GET", "tickets/%s/entries" % bright)
    e = [x for x in d["entries"] if x["id"] == bright_entry]
    check("billed entry is locked in the panel", e and e[0]["billed"] and not e[0]["can_modify"], e)
    s, d = lead.api("POST", "tickets/%s/entries/%s" % (bright, bright_entry), {"work_date": today, "minutes": 9, "billable": 1})
    check("billed entry can't be edited (409)", s == 409, (s, d))
    s, d = lead.api("POST", "tickets/%s/entries/%s/delete" % (bright, bright_entry))
    check("billed entry can't be deleted (409)", s == 409, (s, d))

    s, d = lead.api("GET", "reports/batches")
    check("batch listed with its totals", s == 200 and d["batches"] and d["batches"][0]["id"] == batch["id"]
          and d["batches"][0]["amount_cents"] == batch["amount_cents"] and not d["batches"][0]["undone"], d)
    raw = lead.http.open(BASE + "/scp/ajax.php/timetracking/reports/batches/%s/download" % batch["id"])
    body = raw.read().decode()
    check("re-download gives the same file", body == content and "attachment" in raw.headers.get("Content-Disposition", "")
          and raw.headers.get("Content-Type", "").startswith("text/csv"), raw.headers)
    s, d = tech.api("POST", "reports/batches/%s/undo" % batch["id"])
    check("tech cannot undo a batch (403)", s == 403, (s, d))

    s, d = lead.api("POST", "reports/batches/%s/undo" % batch["id"])
    b = [x for x in d.get("batches", []) if x["id"] == batch["id"]]
    check("lead undoes the batch", s == 200 and b and b[0]["undone"] and b[0]["undone_by"] == "Morgan Lead", (s, b))
    s, d = lead.api("POST", "reports/batches/%s/undo" % batch["id"])
    check("undo twice refused (409)", s == 409, (s, d))
    s, d = lead.api("GET", "reports/unbilled?" + urllib.parse.urlencode(f))
    check("undone entries are unbilled again", d["report"]["count"] == len(ids.split(",")), d["report"]["count"])
    s, d = lead.api("GET", "tickets/%s/entries" % bright)
    e = [x for x in d["entries"] if x["id"] == bright_entry]
    check("undone entry can be edited again", e and not e[0]["billed"] and e[0]["can_modify"], e)


def bright_org_id(data):
    return next(o["id"] for o in data["orgs"] if o["name"] == "Brightside Law Group")


def main(acme, bright, coastal):
    tech, lead = Agent("ttech"), Agent("mlead")
    entries = lambda t: "tickets/%s/entries" % t
    created = []  # (ticket, entry id)

    page = tech.get("/scp/tickets.php?id=%s" % acme)
    check("ticket page includes the Time panel script", "window.TTConfig" in page)

    s, d = tech.api("GET", entries(acme))
    check("tech can load panel data", s == 200, (s, d))
    check("tech: can log, no rates, no reports",
          d["can"] == {"log": True, "edit_others": False, "view_rates": False, "reports": False}, d.get("can"))
    check("tech sees no money fields", "amount_cents" not in d["totals"] and all("rate_cents" not in r for r in d["rates"]), d)
    base_remaining = d["prepaid"]["remaining_minutes"] if d.get("prepaid") else None
    check("Acme shows a prepaid balance", base_remaining is not None, d.get("prepaid"))

    today = __import__("datetime").date.today().isoformat()
    s, d = tech.api("POST", entries(acme), {"work_date": today, "minutes": 7, "billable": 1, "description": "Checked cabling"})
    check("tech creates 7-minute entry", s == 200, (s, d))
    e = newest(d, d["me"]); created.append((acme, e["id"]))
    check("7 min rounds to 15 billable (Acme 15/15)", e["billable_minutes"] == 15, e)
    check("Acme default rate applied", e["rate_name"] == "Remote Support", e)
    check("15 min drawn from prepaid", e["prepaid_minutes"] == 15 and d["prepaid"]["remaining_minutes"] == base_remaining - 15, (e, d["prepaid"]))
    check("tech response still has no money", "amount_cents" not in e and "rate_cents" not in e, e)
    tech_entry = e["id"]

    s, d = lead.api("POST", entries(acme), {"work_date": today, "minutes": 50, "billable": 1, "description": "Replaced PSU"})
    check("lead creates 50-minute entry", s == 200, (s, d))
    e = newest(d, d["me"]); created.append((acme, e["id"]))
    check("50 min rounds to 60, all prepaid, $0 to bill", e["billable_minutes"] == 60 and e["prepaid_minutes"] == 60 and e["amount_cents"] == 0, e)
    check("lead sees rate snapshot $125", e["rate_cents"] == 12500, e)
    lead_entry = e["id"]

    s, d = tech.api("POST", "%s/%s" % (entries(acme), lead_entry), {"work_date": today, "minutes": 5, "billable": 1})
    check("tech cannot edit lead's entry (403)", s == 403, (s, d))
    s, d = tech.api("POST", "%s/%s/delete" % (entries(acme), lead_entry))
    check("tech cannot delete lead's entry (403)", s == 403, (s, d))

    s, d = tech.api("POST", "%s/%s" % (entries(acme), tech_entry), {"work_date": today, "minutes": 20, "billable": 1, "description": "Checked cabling and switch"})
    e = [x for x in d.get("entries", []) if x["id"] == tech_entry]
    check("tech edits own entry: 20 min -> 30 billable", s == 200 and e and e[0]["billable_minutes"] == 30, (s, e))

    s, d = tech.api("POST", entries(acme), {"work_date": today, "minutes": 0, "billable": 1})
    check("0 minutes rejected with a field error", s == 400 and "minutes" in d.get("fields", {}), (s, d))
    s, d = tech.api("POST", entries(acme), {"work_date": "2026-02-30", "minutes": 10, "billable": 1})
    check("invalid date rejected", s == 400 and "work_date" in d.get("fields", {}), (s, d))
    s, d = tech.api("POST", entries(acme), {"work_date": today, "minutes": 10, "billable": 1}, csrf=False)
    check("POST without CSRF token refused (400)", s == 400, (s, d))
    s, d = tech.api("POST", entries(acme), {"work_date": today, "minutes": 10, "rate_id": 99999, "billable": 1})
    check("unknown rate rejected", s == 400 and "rate_id" in d.get("fields", {}), (s, d))

    s, d = lead.api("POST", "%s/%s" % (entries(acme), tech_entry), {"work_date": today, "minutes": 20, "billable": 0, "description": "Warranty"})
    e = [x for x in d.get("entries", []) if x["id"] == tech_entry]
    check("lead edits tech's entry (edit others)", s == 200 and e and e[0]["billable"] is False and e[0]["billable_minutes"] == 0, (s, e))

    s, d = lead.api("GET", entries(9999999))
    check("unknown ticket -> 404", s == 404, (s, d))

    s, d = lead.api("POST", entries(bright), {"work_date": today, "minutes": 7, "billable": 1, "description": "VPN log review"})
    e = newest(d, d["me"]); created.append((bright, e["id"]))
    check("Brightside 7 min -> 30 min minimum -> $62.50", e["billable_minutes"] == 30 and e["amount_cents"] == 6250, e)
    check("Brightside has no prepaid block", d.get("prepaid") is None, d.get("prepaid"))
    check("Brightside total to bill $62.50", d["totals"]["amount_cents"] == 6250, d["totals"])
    bright_entry = e["id"]

    report_checks(tech, lead, acme, bright_entry, today)
    export_checks(tech, lead, bright, bright_entry, today)

    created +=[(coastal, eid) for eid in timer_and_reply_checks(tech, coastal)]

    # Clean up: lead deletes everything this run created (also checks delete-others).
    for t, eid in created:
        s, d = lead.api("POST", "%s/%s/delete" % (entries(t), eid))
        check("delete entry %s" % eid, s == 200 and all(x["id"] != eid for x in d["entries"]), (s, d))

    s, d = tech.api("GET", entries(acme))
    check("prepaid balance restored after deletes", d["prepaid"]["remaining_minutes"] == base_remaining, d["prepaid"])

    # Adds a rate named "Smoke Rate"; rates can't be deleted in the UI, so the caller removes it
    # afterwards (see docs/DEVELOPMENT.md for the command).
    admin_checks(Agent("tadmin"), tech, bright, 1)

    print("\n%d failed" % len(failures))
    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1], sys.argv[2], sys.argv[3]))
