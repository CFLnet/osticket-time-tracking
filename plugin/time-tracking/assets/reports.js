/* Time reports page: unbilled time and prepaid balances.
 * Inlined by TTAjaxApi::reportsPage. All data comes from /scp/ajax.php/timetracking/reports/…,
 * which checks the "Run billing exports" permission and leaves out money for agents who
 * can't view rates. Filters live in the address (#unbilled?from=…) so a report can be reloaded. */
(function ($) {
    'use strict';
    var cfg = window.TTReportsConfig;
    if (!cfg || !$) return;

    var options = null, $root = $('#tt-reports'), current = null, busy = false;

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
        });
    }
    function money(c) { return '$' + ((c || 0) / 100).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
    function hours(m) { return ((m || 0) / 60).toFixed(2); }
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function ymd(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }

    /** Date ranges for the quick buttons, based on the server's date. */
    function ranges() {
        var p = cfg.today.split('-'), y = +p[0], m = +p[1] - 1;
        return {
            'this-month': [ymd(new Date(y, m, 1)), ymd(new Date(y, m + 1, 0))],
            'last-month': [ymd(new Date(y, m - 1, 1)), ymd(new Date(y, m, 0))],
            'all': ['', '']
        };
    }

    // ---- address -------------------------------------------------------------
    function readHash() {
        var h = window.location.hash.replace(/^#/, ''), q = h.split('?'), f = {};
        (q[1] || '').split('&').forEach(function (pair) {
            if (!pair) return;
            var kv = pair.split('=');
            f[decodeURIComponent(kv[0])] = decodeURIComponent((kv[1] || '').replace(/\+/g, ' '));
        });
        return {view: q[0] === 'prepaid' || q[0] === 'batches' ? q[0] : 'unbilled', filters: f};
    }
    function writeHash(view, filters) {
        var h = '#' + view + (filters ? '?' + $.param(filters) : '');
        if (window.location.hash !== h) history.replaceState(null, '', h);
    }

    // ---- server --------------------------------------------------------------
    function get(path, data) { return send('GET', path, data); }
    function send(method, path, data) {
        return $.ajax({url: cfg.url + path, type: method, data: data, dataType: 'json'})
            .fail(function (xhr) {
                var body = xhr.responseJSON || {};
                showError(body.error || ('Something went wrong (' + xhr.status + ').'), body.fields || {});
            });
    }
    function showError(msg, fields) {
        var parts = [esc(msg)];
        $root.find('.tt-invalid').removeClass('tt-invalid');
        $.each(fields, function (name, text) {
            parts.push(esc(text));
            $root.find('[name="' + name + '"]').addClass('tt-invalid');
        });
        $root.find('.tt-msg').removeClass('tt-ok').addClass('tt-bad').html(parts.join('<br>')).show();
    }
    function showOk(msg) {
        $root.find('.tt-msg').removeClass('tt-bad').addClass('tt-ok').html(esc(msg)).show();
    }
    /** Hands the browser a file built from text (the export's CSV). */
    function saveFile(name, text) {
        var blob = new Blob([text], {type: 'text/csv;charset=utf-8'}), url = URL.createObjectURL(blob);
        var a = $('<a class="no-pjax">').attr({href: url, download: name}).appendTo('body');
        a[0].click();
        setTimeout(function () { URL.revokeObjectURL(url); a.remove(); }, 1000);
    }

    // ---- layout --------------------------------------------------------------
    function shell(view) {
        $root.html(
            '<ul class="tt-views">'
            + '<li><a href="#unbilled" data-view="unbilled"' + (view === 'unbilled' ? ' class="active"' : '') + '>Unbilled time</a></li>'
            + '<li><a href="#prepaid" data-view="prepaid"' + (view === 'prepaid' ? ' class="active"' : '') + '>Prepaid balances</a></li>'
            + '<li><a href="#batches" data-view="batches"' + (view === 'batches' ? ' class="active"' : '') + '>Billed batches</a></li>'
            + '</ul><div class="tt-msg" style="display:none"></div><div class="tt-view"></div>');
    }

    function show() {
        var h = readHash();
        shell(h.view);
        if (h.view === 'prepaid') loadPrepaid();
        else if (h.view === 'batches') loadBatches();
        else showUnbilled(h.filters);
    }

    // ---- unbilled time ---------------------------------------------------------
    function filterForm(f) {
        var orgOpts = '<option value="">All organizations</option>'
            + '<option value="none"' + (f.org === 'none' ? ' selected' : '') + '>No organization</option>';
        $.each(options.orgs, function (_, o) {
            orgOpts += '<option value="' + o.id + '"' + (String(o.id) === String(f.org) ? ' selected' : '') + '>' + esc(o.name) + '</option>';
        });
        var agentOpts = '<option value="">All agents</option>';
        $.each(options.agents, function (_, a) {
            agentOpts += '<option value="' + a.id + '"' + (String(a.id) === String(f.staff) ? ' selected' : '') + '>'
                + esc(a.name + (a.active ? '' : ' (inactive)')) + '</option>';
        });
        return '<form class="tt-inline tt-filters" autocomplete="off">'
            + '<label>From<input type="date" name="from" value="' + esc(f.from) + '"></label>'
            + '<label>To<input type="date" name="to" value="' + esc(f.to) + '"></label>'
            + '<label>Organization<select name="org">' + orgOpts + '</select></label>'
            + '<label>Agent<select name="staff">' + agentOpts + '</select></label>'
            + '<span><button type="submit" class="button action-button">Show</button></span>'
            + '<span class="tt-quick">'
            + '<a href="#" data-range="this-month">This month</a>'
            + '<a href="#" data-range="last-month">Last month</a>'
            + '<a href="#" data-range="all">All dates</a></span>'
            + '</form>';
    }

    function showUnbilled(f) {
        f = {from: f.from || '', to: f.to || '', org: f.org || '', staff: f.staff || ''};
        var go = function () {
            $root.find('.tt-view').html('<p class="tt-hint">Time logged on tickets that hasn\'t been exported and marked as billed yet.</p>'
                + filterForm(f) + '<div class="tt-result"><p>Loading…</p></div>');
            loadUnbilled(f);
        };
        if (options) go();
        else get('/options').done(function (resp) { options = resp; go(); });
    }

    function loadUnbilled(f, keepMsg) {
        writeHash('unbilled', f);
        if (!keepMsg) $root.find('.tt-msg').hide();
        $root.find('.tt-invalid').removeClass('tt-invalid');
        current = null;
        return get('/unbilled', f).done(function (resp) { current = resp; renderUnbilled(resp); })
            .fail(function () { $root.find('.tt-result').empty(); });
    }

    // ---- export ----------------------------------------------------------------
    function exportForm(r) {
        return '<form class="tt-export" autocomplete="off"><h3>Export</h3>'
            + '<div class="tt-inline">'
            + '<label>Format<select name="format">'
            + '<option value="qbo_invoice">QuickBooks Online invoices</option>'
            + '<option value="plain">Plain CSV (every field)</option></select></label>'
            + '<span class="tt-inv tt-inline" style="display:none;margin:0">'
            + '<label>First invoice number<input type="text" name="start_number" size="8" inputmode="numeric"></label>'
            + '<label>Invoice date<input type="date" name="invoice_date" value="' + esc(cfg.today) + '"></label>'
            + '<label>Due in (days)<input type="text" name="due_days" value="30" size="4" inputmode="numeric"></label>'
            + '<label>Lines<select name="group"><option value="entry">One per entry</option>'
            + '<option value="rate">One per rate</option></select></label></span>'
            + '</div>'
            + '<p class="tt-hint tt-fmt-hint"></p>'
            + '<label class="tt-check"><input type="checkbox" name="mark_billed" value="1" checked> '
            + 'Mark these ' + r.count + ' entries as billed, so they never export twice (you can undo it under Billed batches)</label>'
            + '<p><button type="submit" class="button action-button">Export ' + r.count + ' ' + (r.count === 1 ? 'entry' : 'entries') + '</button></p>'
            + '</form>';
    }
    var formatHints = {
        qbo_invoice: 'One invoice per organization, for QuickBooks Online\'s Settings > Import data > Invoices, numbered from the first invoice number. '
            + 'Only charged time is invoiced; prepaid and non-billable time is left off the invoices but still marked as billed. '
            + 'QuickBooks keeps these invoice numbers only if Custom transaction numbers is on (Account and settings > Sales); '
            + 'otherwise it numbers the invoices itself. Each import creates new invoices; it never adds to open ones.',
        plain: 'Every field, for a spreadsheet or another accounting tool.'
    };
    function syncExportForm($form) {
        var fmt = $form.find('[name=format]').val();
        $form.find('.tt-inv').toggle(fmt === 'qbo_invoice');
        $form.find('.tt-fmt-hint').text(formatHints[fmt]);
    }

    function doExport($form) {
        if (busy || !current) return;
        var data = {}, mark;
        $.each($form.serializeArray(), function (_, p) { data[p.name] = p.value; });
        mark = !!data.mark_billed;
        if (!mark) delete data.mark_billed;
        if (mark && !window.confirm('Export ' + current.report.count + ' entries and mark them as billed?')) return;
        $.extend(data, current.filters);
        var ids = [];
        $.each(current.report.orgs, function (_, g) { $.each(g.entries, function (_, e) { ids.push(e.id); }); });
        data.expect = ids.join(',');

        busy = true;
        $root.find('.tt-invalid').removeClass('tt-invalid');
        send('POST', '/export', data).always(function () { busy = false; })
            .done(function (resp) {
                saveFile(resp.filename, resp.content);
                if (resp.batch) {
                    showOk('Exported ' + resp.summary.entries + ' entries to ' + resp.filename + ' and marked them as billed (batch #'
                        + resp.batch.id + '). You can download it again under Billed batches.');
                    loadUnbilled(current.filters, true);
                } else {
                    showOk('Downloaded ' + resp.filename + '. Nothing was marked as billed.');
                }
            })
            .fail(function (xhr) {
                if (xhr.status === 409) loadUnbilled(current.filters, true);
            });
    }

    function totalsLine(t, money_) {
        return '<b>' + hours(t.minutes) + '</b> h logged · <b>' + hours(t.billable_minutes) + '</b> h billable'
            + (t.prepaid_minutes ? ' · <b>' + hours(t.prepaid_minutes) + '</b> h from prepaid' : '')
            + ' · <b>' + hours(t.charged_minutes) + '</b> h to invoice'
            + (money_ ? ' · <b>' + money(t.amount_cents) + '</b>' : '');
    }

    function renderUnbilled(resp) {
        var r = resp.report, showMoney = resp.can.view_rates, $out = $root.find('.tt-result');
        if (!r.count) {
            $out.html('<p class="tt-muted">No unbilled time matches these filters.</p>');
            return;
        }
        var html = '<p class="tt-grand">' + r.count + ' ' + (r.count === 1 ? 'entry' : 'entries') + ' · '
            + totalsLine(r.totals, showMoney) + '</p>';

        $.each(r.orgs, function (_, g) {
            html += '<div class="tt-org"><h3>' + esc(g.org_name) + '</h3>'
                + '<table class="list tt-table" width="100%"><thead><tr>'
                + '<th>Date</th><th>Ticket</th><th>Agent</th><th>Description</th>'
                + '<th class="tt-num">Logged</th><th class="tt-num">Billable</th><th class="tt-num">Prepaid</th><th class="tt-num">To invoice</th>'
                + (showMoney ? '<th>Rate</th><th class="tt-num">Amount</th>' : '')
                + '</tr></thead><tbody>';
            $.each(g.entries, function (_, e) {
                html += '<tr' + (e.billable ? '' : ' class="tt-inactive" title="Not billable"') + '>'
                    + '<td class="tt-nowrap">' + esc(e.work_date) + '</td>'
                    + '<td><a href="tickets.php?id=' + e.ticket_id + '#ticket_time">#' + esc(e.ticket_number) + '</a> '
                    + '<span class="tt-muted">' + esc(e.ticket_subject) + '</span></td>'
                    + '<td class="tt-nowrap">' + esc(e.staff_name) + '</td>'
                    + '<td>' + esc(e.description) + '</td>'
                    + '<td class="tt-num">' + hours(e.minutes) + '</td>'
                    + '<td class="tt-num">' + (e.billable ? hours(e.billable_minutes) : 'No') + '</td>'
                    + '<td class="tt-num">' + (e.prepaid_minutes ? hours(e.prepaid_minutes) : '') + '</td>'
                    + '<td class="tt-num">' + hours(e.charged_minutes) + '</td>'
                    + (showMoney ? '<td class="tt-nowrap">' + (e.rate_name ? esc(e.rate_name) : '<span class="tt-warn">No rate</span>')
                        + (e.rate_cents != null ? ' <span class="tt-muted">' + money(e.rate_cents) + '/h</span>' : '') + '</td>'
                        + '<td class="tt-num">' + money(e.amount_cents) + '</td>' : '')
                    + '</tr>';
            });
            var t = g.totals;
            html += '</tbody><tfoot><tr class="tt-total"><td colspan="4">Total for ' + esc(g.org_name) + '</td>'
                + '<td class="tt-num">' + hours(t.minutes) + '</td><td class="tt-num">' + hours(t.billable_minutes) + '</td>'
                + '<td class="tt-num">' + (t.prepaid_minutes ? hours(t.prepaid_minutes) : '') + '</td>'
                + '<td class="tt-num">' + hours(t.charged_minutes) + '</td>'
                + (showMoney ? '<td></td><td class="tt-num">' + money(t.amount_cents) + '</td>' : '')
                + '</tr></tfoot></table></div>';
        });
        html += '<p class="tt-hint">Hours are decimal (1.50 = 1 hour 30 minutes). Billable time has the organization\'s '
            + 'minimum and rounding applied; prepaid hours are used first, oldest block first.</p>';
        if (resp.can.export) html += exportForm(r);
        $out.html(html);
        syncExportForm($out.find('.tt-export'));
    }

    // ---- prepaid balances ------------------------------------------------------
    function loadPrepaid() {
        writeHash('prepaid', null);
        var $v = $root.find('.tt-view').html('<p>Loading…</p>');
        get('/prepaid').done(function (resp) {
            if (!resp.orgs.length) {
                $v.html('<p class="tt-muted">No organization has prepaid hours. Add blocks on the Billing setup page.</p>');
                return;
            }
            var html = '<p class="tt-hint">Hours bought, used and left per organization. Balances under '
                + esc(resp.low_hours) + ' hours are marked low (set in the plugin\'s settings).</p>'
                + '<table class="list tt-table" width="100%"><thead><tr><th>Organization</th><th class="tt-num">Blocks</th>'
                + '<th>Last bought</th><th class="tt-num">Bought</th><th class="tt-num">Used</th><th class="tt-num">Left</th><th></th>'
                + '</tr></thead><tbody>';
            $.each(resp.orgs, function (_, o) {
                html += '<tr' + (o.low ? ' class="tt-low-row"' : '') + '><td>' + esc(o.org_name) + '</td>'
                    + '<td class="tt-num">' + o.blocks + '</td><td>' + esc(o.last_purchased) + '</td>'
                    + '<td class="tt-num">' + hours(o.bought_minutes) + '</td><td class="tt-num">' + hours(o.used_minutes) + '</td>'
                    + '<td class="tt-num"><b>' + hours(o.remaining_minutes) + '</b></td>'
                    + '<td>' + (o.low ? '<span class="tt-warn">' + (o.remaining_minutes <= 0 ? 'Used up' : 'Low balance') + '</span>' : '') + '</td></tr>';
            });
            $v.html(html + '</tbody></table>');
        }).fail(function () { $v.empty(); });
    }

    // ---- billed batches ----------------------------------------------------------
    function loadBatches(keepMsg) {
        writeHash('batches', null);
        if (!keepMsg) $root.find('.tt-msg').hide();
        var $v = $root.find('.tt-view');
        if (!$v.children().length) $v.html('<p>Loading…</p>');
        get('/batches').done(renderBatches).fail(function () { $v.empty(); });
    }
    function renderBatches(resp) {
        var $v = $root.find('.tt-view');
        if (!resp.batches.length) {
            $v.html('<p class="tt-muted">Nothing has been exported and marked as billed yet.</p>');
            return;
        }
        var html = '<p class="tt-hint">Each export marked as billed. Download gives the same file again. '
            + 'Undo makes the entries unbilled again (they show in Unbilled time and can be edited); '
            + 'remove anything already imported into QuickBooks there yourself.</p>'
            + '<table class="list tt-table" width="100%"><thead><tr><th>#</th><th>Exported</th><th>By</th><th>Format</th>'
            + '<th>Dates</th><th class="tt-num">Entries</th><th class="tt-num">Hours</th><th class="tt-num">Amount</th>'
            + '<th></th></tr></thead><tbody>';
        $.each(resp.batches, function (_, b) {
            var dates = b.date_from || b.date_to ? (b.date_from || '…') + ' to ' + (b.date_to || '…') : 'All dates';
            html += '<tr' + (b.undone ? ' class="tt-inactive"' : '') + '><td>' + b.id + '</td>'
                + '<td class="tt-nowrap">' + esc(b.created) + '</td><td>' + esc(b.staff_name) + '</td>'
                + '<td>' + esc(b.format_name) + '</td><td class="tt-nowrap">' + esc(dates) + '</td>'
                + '<td class="tt-num">' + b.entry_count + '</td><td class="tt-num">' + hours(b.minutes) + '</td>'
                + '<td class="tt-num">' + money(b.amount_cents) + '</td>'
                // no-pjax: osTicket's page loader would otherwise fetch the file into the page.
                + '<td class="tt-actions"><a class="no-pjax" download="' + esc(b.filename || ('batch-' + b.id + '.csv')) + '" href="'
                + esc(cfg.url + '/batches/' + b.id + '/download') + '">Download</a>'
                + (b.undone
                    ? ' <span class="tt-muted" title="' + esc(b.undone_at) + '">Undone by ' + esc(b.undone_by) + '</span>'
                    : ' <button type="button" class="button tt-undo" data-id="' + b.id + '">Undo</button>')
                + '</td></tr>';
        });
        $v.html(html + '</tbody></table>');
    }

    // ---- events --------------------------------------------------------------
    $root.on('change', '.tt-export [name=format]', function () { syncExportForm($(this).closest('form')); });
    $root.on('submit', '.tt-export', function (ev) { ev.preventDefault(); doExport($(this)); });
    $root.on('click', '.tt-undo', function () {
        var id = $(this).data('id');
        if (busy || !window.confirm('Undo billed batch #' + id + '? Its entries become unbilled again.')) return;
        busy = true;
        send('POST', '/batches/' + id + '/undo').always(function () { busy = false; })
            .done(function (resp) { renderBatches(resp); showOk('Batch #' + id + ' undone. Its entries are unbilled again.'); });
    });
    $root.on('click', '.tt-views a', function (ev) {
        ev.preventDefault();
        var view = $(this).data('view');
        writeHash(view, view === 'unbilled' ? readHash().filters : null);
        show();
    });
    $root.on('submit', '.tt-filters', function (ev) {
        ev.preventDefault();
        var f = {};
        $.each($(this).serializeArray(), function (_, p) { f[p.name] = p.value; });
        loadUnbilled({from: f.from, to: f.to, org: f.org, staff: f.staff});
    });
    $root.on('click', '.tt-quick a', function (ev) {
        ev.preventDefault();
        var range = ranges()[$(this).data('range')], $form = $root.find('.tt-filters');
        $form.find('[name=from]').val(range[0]);
        $form.find('[name=to]').val(range[1]);
        $form.trigger('submit');
    });

    $(show);
})(window.jQuery);
