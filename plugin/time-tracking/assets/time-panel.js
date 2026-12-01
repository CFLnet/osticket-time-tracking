/* Time panel for the osTicket agent ticket page. Inlined by TimeTrackingPlugin::renderTicketPanel.
 * Adds a "Time" tab next to Ticket Thread / Tasks. All data comes from the JSON endpoint,
 * which enforces permissions; this script only hides controls the agent can't use. */
(function ($) {
    'use strict';
    var cfg = window.TTConfig;
    if (!cfg || !$) return;

    var state = null, editingId = null, busy = false, fetchedAt = 0, ticker = null;

    // ---- formatting -----------------------------------------------------------
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
        });
    }
    function fmtMinutes(m) {
        m = m || 0;
        var h = Math.floor(m / 60), r = m % 60;
        if (!h) return r + 'm';
        return r ? h + 'h ' + r + 'm' : h + 'h';
    }
    function fmtMoney(c) {
        return '$' + ((c || 0) / 100).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    }
    function today() {
        var d = new Date(), p = function (n) { return (n < 10 ? '0' : '') + n; };
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate());
    }
    /** "90" -> 90, "1:30" -> 90, "1.5h" or "1.5" -> 90, "1h 30m" -> 90. Null if unreadable. */
    function parseTime(s) {
        s = String(s || '').trim().toLowerCase();
        var m;
        if (/^\d+$/.test(s)) return parseInt(s, 10);
        if ((m = s.match(/^(\d+):([0-5]\d)$/))) return parseInt(m[1], 10) * 60 + parseInt(m[2], 10);
        if ((m = s.match(/^(\d*\.?\d+)\s*h?$/))) return Math.round(parseFloat(m[1]) * 60);
        if ((m = s.match(/^(?:(\d+)\s*h)?\s*(?:(\d+)\s*m)?$/)) && (m[1] || m[2]))
            return parseInt(m[1] || 0, 10) * 60 + parseInt(m[2] || 0, 10);
        return null;
    }

    // ---- server ---------------------------------------------------------------
    function request(method, url, data, keepEditing) {
        busy = true;
        return $.ajax({url: url, type: method, data: data, dataType: 'json'})
            .always(function () { busy = false; })
            .done(function (resp) {
                state = resp; fetchedAt = Date.now();
                if (!keepEditing) editingId = null;
                render(); renderLogBoxes();
            })
            .fail(function (xhr) {
                var body = xhr.responseJSON || {};
                showError(body.error || 'Something went wrong (' + xhr.status + ').', body.fields || {});
            });
    }
    function load() { return request('GET', cfg.url); }
    function timerUrl(action) { return cfg.url.replace(/\/entries$/, '/timer/' + action); }

    // ---- timer ----------------------------------------------------------------
    /** Seconds on the timer right now (server value plus time since it was fetched). */
    function timerSeconds() {
        var t = state && state.timer;
        if (!t) return 0;
        return t.elapsed_seconds + (t.running ? Math.floor((Date.now() - fetchedAt) / 1000) : 0);
    }
    function timerMinutes() { var s = timerSeconds(); return s > 0 ? Math.ceil(s / 60) : 0; }
    function fmtClock(sec) {
        var h = Math.floor(sec / 3600), m = Math.floor(sec % 3600 / 60), s = sec % 60;
        return h + ':' + (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
    }
    function tick() {
        $('#ticket_time .tt-clock').text(fmtClock(timerSeconds()));
        $('.tt-log-usetimer').text('Use timer (' + fmtMinutes(timerMinutes()) + ')');
        setTabLabel();
    }
    function timerBar() {
        var t = state.timer;
        if (!t) return '<div class="tt-timer"><button type="button" class="button tt-timer-do" data-action="start">&#9654; Start timer</button></div>';
        return '<div class="tt-timer ' + (t.running ? 'tt-running' : 'tt-paused') + '">'
            + '<span class="tt-clock">' + fmtClock(timerSeconds()) + '</span>'
            + '<span class="tt-muted">' + (t.running ? 'running' : 'paused') + '</span>'
            + (t.running
                ? '<button type="button" class="button tt-timer-do" data-action="pause">Pause</button>'
                : '<button type="button" class="button tt-timer-do" data-action="resume">Resume</button>')
            + '<button type="button" class="button action-button tt-timer-use">Stop &amp; log</button>'
            + '<a href="#" class="tt-timer-do tt-discard" data-action="discard">Discard</a>'
            + '</div>';
    }

    // ---- "Log time" on the reply and internal note forms -------------------------
    function renderLogBoxes() {
        if (!state || !state.can.log) { $('.tt-logbox').remove(); return; }
        $.each(['reply', 'note'], function (_, formId) {
            var $form = $('#' + formId);
            if (!$form.length) return;
            var $box = $form.find('.tt-logbox');
            if (!$box.length) {
                $box = $('<div class="tt-logbox">'
                    + '<span class="tt-logbox-title">Log time</span>'
                    + '<label class="tt-f tt-time"><span>Time</span><input type="text" name="tt_time" placeholder="90, 1:30 or 1.5h" autocomplete="off"></label>'
                    + '<label class="tt-f"><span>Rate</span><select name="tt_rate_id"></select></label>'
                    + '<label class="tt-f tt-billable"><input type="checkbox" name="tt_billable" value="1"'
                    + (state.defaults.billable !== false ? ' checked' : '') + '> Billable</label>'
                    + '<label class="tt-f tt-desc"><span>Description (optional)</span><input type="text" name="tt_description" maxlength="2000" placeholder="Defaults to the start of the ' + (formId === 'reply' ? 'reply' : 'note') + '"></label>'
                    + '<input type="hidden" name="tt_from_timer" value="">'
                    + '<a href="#" class="tt-log-usetimer" style="display:none"></a>'
                    + '</div>');
                $form.find('input[type=submit]').last().closest('p').before($box);
                $box.find('select').html(rateOptions(state.defaults.rate_id));
            }
            $box.find('.tt-log-usetimer').toggle(!!state.timer);
        });
        tick();
    }

    // ---- tab ------------------------------------------------------------------
    function ensureTab() {
        var $tabs = $('#ticket_tabs'), $container = $('#ticket_tabs_container');
        if (!$tabs.length || !$container.length || $('#ticket-time-tab').length) return false;
        $tabs.append('<li><a id="ticket-time-tab" href="#ticket_time">Time</a></li>');
        $container.append('<div id="ticket_time" class="tab_content tt-panel" style="display:none"></div>');
        if (window.location.hash === '#ticket_time') $('#ticket-time-tab').trigger('click');
        return true;
    }
    function setTabLabel() {
        var t = state && state.totals, timer = state && state.timer;
        var label = t && t.minutes ? 'Time (' + fmtMinutes(t.minutes) + ')' : 'Time';
        if (timer) label += timer.running ? ' ⏱ ' + fmtClock(timerSeconds()) : ' ⏸';
        $('#ticket-time-tab').text(label);
    }

    // ---- rendering ------------------------------------------------------------
    function rateOptions(selected) {
        var html = '<option value="">— No rate —</option>';
        $.each(state.rates, function (_, r) {
            var label = r.name + (r.rate_cents != null ? ' (' + fmtMoney(r.rate_cents) + '/hr)' : '');
            html += '<option value="' + r.id + '"' + (String(r.id) === String(selected) ? ' selected' : '') + '>'
                + esc(label) + '</option>';
        });
        return html;
    }

    function formFields(e) {
        var isNew = !e;
        // New entries start billable or not per the organization (managed-service clients start unticked).
        e = e || {work_date: today(), minutes: '', billable: state.defaults.billable !== false, rate_id: state.defaults.rate_id, description: ''};
        return ''
            + '<label class="tt-f tt-date"><span>Date</span><input type="date" name="work_date" value="' + esc(e.work_date) + '" required></label>'
            + '<label class="tt-f tt-time"><span>Time</span><input type="text" name="time" value="'
            + (isNew ? '' : esc(fmtMinutes(e.minutes))) + '" placeholder="90, 1:30 or 1.5h" autocomplete="off"></label>'
            + '<label class="tt-f tt-rate"><span>Rate</span><select name="rate_id">' + rateOptions(e.rate_id) + '</select></label>'
            + '<label class="tt-f tt-billable"><input type="checkbox" name="billable" value="1"' + (e.billable ? ' checked' : '') + '> Billable</label>'
            + '<label class="tt-f tt-desc"><span>Description</span><input type="text" name="description" maxlength="2000" value="' + esc(e.description) + '" placeholder="What was done"></label>';
    }

    function render() {
        var $p = $('#ticket_time');
        if (!$p.length || !state) return;
        var can = state.can, money = can.view_rates, t = state.totals, html = '';

        // Summary
        html += '<div class="tt-summary">'
            + '<span><b>' + fmtMinutes(t.minutes) + '</b> logged</span>'
            + '<span><b>' + fmtMinutes(t.billable_minutes) + '</b> billable'
            + (t.prepaid_minutes ? ' (' + fmtMinutes(t.prepaid_minutes) + ' from prepaid)' : '') + '</span>'
            + (money ? '<span><b>' + fmtMoney(t.amount_cents) + '</b> to bill</span>' : '');
        if (state.prepaid) {
            var pp = state.prepaid;
            html += '<span class="tt-prepaid' + (pp.low ? ' tt-low' : '') + '" title="Organization prepaid hours: '
                + fmtMinutes(pp.bought_minutes) + ' bought, ' + fmtMinutes(pp.used_minutes) + ' used">'
                + 'Prepaid left: <b>' + fmtMinutes(Math.max(0, pp.remaining_minutes)) + '</b>'
                + (pp.low ? ' — low balance' : '') + '</span>';
        }
        if (state.defaults.billable === false)
            html += '<span class="tt-muted" title="Set on the Billing setup page">Included work: new time is not billable unless you tick Billable</span>';
        if (can.reports && cfg.reportsUrl)
            // no-pjax: a full page load, since the reports page sets its own <base> and scripts.
            html += '<a class="tt-reports-link no-pjax" href="' + esc(cfg.reportsUrl) + '">Time reports</a>';
        html += '</div>';

        html += '<div class="tt-error" style="display:none"></div>';

        // Timer and add form
        if (can.log) {
            html += timerBar();
            html += '<form class="tt-form tt-add" autocomplete="off">' + formFields(null)
                + '<input type="hidden" name="from_timer" value="">'
                + '<button type="submit" class="button action-button">Add time</button></form>';
        }

        // Entries
        if (!state.entries.length) {
            html += '<p class="tt-empty">No time logged on this ticket yet.</p>';
        } else {
            html += '<table class="list tt-table" width="100%"><thead><tr>'
                + '<th>Date</th><th>Agent</th><th>Time</th><th>Billable</th><th>Rate</th>'
                + (money ? '<th class="tt-num">Amount</th>' : '')
                + '<th>Description</th><th></th></tr></thead><tbody>';
            $.each(state.entries, function (_, e) {
                if (e.id === editingId) {
                    html += '<tr class="tt-editing"><td colspan="' + (money ? 8 : 7) + '">'
                        + '<form class="tt-form tt-edit" data-id="' + e.id + '" autocomplete="off">' + formFields(e)
                        + '<button type="submit" class="button action-button">Save</button> '
                        + '<button type="button" class="button tt-cancel">Cancel</button></form></td></tr>';
                    return;
                }
                var billableText = !e.billable ? '<span class="tt-muted">No</span>'
                    : fmtMinutes(e.billable_minutes) + (e.prepaid_minutes ? ' <span class="tt-muted">(' + fmtMinutes(e.prepaid_minutes) + ' prepaid)</span>' : '');
                html += '<tr data-id="' + e.id + '">'
                    + '<td>' + esc(e.work_date)
                    + (e.thread_entry_id ? ' <a class="tt-muted" href="#entry-' + e.thread_entry_id + '" title="Logged with a reply or note">&#9993;</a>' : '')
                    + '</td>'
                    + '<td>' + esc(e.staff_name) + '</td>'
                    + '<td>' + fmtMinutes(e.minutes) + '</td>'
                    + '<td>' + billableText + '</td>'
                    + '<td>' + (e.rate_name ? esc(e.rate_name) : '<span class="tt-muted">—</span>')
                    + (money && e.rate_cents != null ? ' <span class="tt-muted">' + fmtMoney(e.rate_cents) + '/hr</span>' : '') + '</td>'
                    + (money ? '<td class="tt-num">' + (e.billable ? fmtMoney(e.amount_cents) : '') + '</td>' : '')
                    + '<td class="tt-desc-cell">' + esc(e.description) + '</td>'
                    + '<td class="tt-actions">'
                    + (e.billed ? '<span class="tt-badge">Billed</span>'
                        : e.can_modify ? '<a href="#" class="tt-do-edit">Edit</a> · <a href="#" class="tt-do-delete">Delete</a>' : '')
                    + '</td></tr>';
            });
            html += '</tbody></table>';
        }
        $p.html(html);
        setTabLabel();

        clearInterval(ticker);
        if (state.timer && state.timer.running)
            ticker = setInterval(function () {
                if (!document.getElementById('ticket_time')) return clearInterval(ticker); // left the page (pjax)
                tick();
            }, 1000);
    }

    function showError(msg, fields) {
        var $p = $('#ticket_time');
        $p.find('.tt-f').removeClass('tt-invalid');
        var parts = [esc(msg)];
        $.each(fields || {}, function (name, text) {
            parts.push(esc(text));
            $p.find('[name="' + (name === 'minutes' ? 'time' : name) + '"]').closest('.tt-f').addClass('tt-invalid');
        });
        $p.find('.tt-error').html(parts.join('<br>')).show();
    }

    function collect($form) {
        var raw = $form.find('[name=time]').val(), minutes = parseTime(raw);
        if (minutes === null || minutes < 1) {
            showError('Enter the time as minutes (90), hours and minutes (1:30) or hours (1.5h).', {minutes: ''});
            return null;
        }
        return {
            work_date: $form.find('[name=work_date]').val(),
            minutes: minutes,
            rate_id: $form.find('[name=rate_id]').val(),
            billable: $form.find('[name=billable]').is(':checked') ? 1 : 0,
            description: $form.find('[name=description]').val(),
            from_timer: $form.find('[name=from_timer]').val() || ''
        };
    }

    // ---- events (delegated, so they survive re-renders and pjax) ----------------
    $(document)
        .off('.tt')
        .on('submit.tt', '#ticket_time .tt-add', function (ev) {
            ev.preventDefault();
            if (busy) return;
            var data = collect($(this));
            if (data) request('POST', cfg.url, data);
        })
        .on('submit.tt', '#ticket_time .tt-edit', function (ev) {
            ev.preventDefault();
            if (busy) return;
            var data = collect($(this));
            if (data) request('POST', cfg.url + '/' + $(this).data('id'), data);
        })
        .on('click.tt', '#ticket_time .tt-do-edit', function (ev) {
            ev.preventDefault();
            editingId = $(this).closest('tr').data('id');
            render();
        })
        .on('click.tt', '#ticket_time .tt-cancel', function (ev) {
            ev.preventDefault();
            editingId = null;
            render();
        })
        .on('click.tt', '#ticket_time .tt-timer-do', function (ev) {
            ev.preventDefault();
            if (busy) return;
            var action = $(this).data('action');
            if (action === 'discard' && !window.confirm('Discard this timer? The time on it will not be logged.')) return;
            request('POST', timerUrl(action), {}, true);
        })
        .on('click.tt', '#ticket_time .tt-timer-use', function (ev) {
            // Pause the timer and put its time in the Add form; adding the entry clears the timer.
            ev.preventDefault();
            if (busy) return;
            var minutes = Math.max(1, timerMinutes());
            var fill = function () {
                var $f = $('#ticket_time .tt-add');
                $f.find('[name=work_date]').val(today());
                $f.find('[name=time]').val(fmtMinutes(minutes));
                $f.find('[name=from_timer]').val('1');
                $f.find('[name=description]').trigger('focus');
            };
            if (state.timer.running) request('POST', timerUrl('pause'), {}, true).done(fill);
            else fill();
        })
        .on('click.tt', '.tt-log-usetimer', function (ev) {
            ev.preventDefault();
            var $box = $(this).closest('.tt-logbox');
            $box.find('[name=tt_time]').val(fmtMinutes(Math.max(1, timerMinutes())));
            $box.find('[name=tt_from_timer]').val('1');
        })
        .on('input.tt', '.tt-logbox [name=tt_time]', function () {
            // Typing a time by hand means it no longer comes from the timer.
            $(this).closest('.tt-logbox').find('[name=tt_from_timer]').val('');
        })
        .on('click.tt', '#ticket_time .tt-do-delete', function (ev) {
            ev.preventDefault();
            if (busy) return;
            var id = $(this).closest('tr').data('id');
            if (window.confirm('Delete this time entry? The change is recorded in the audit log.'))
                request('POST', cfg.url + '/' + id + '/delete', {});
        });

    // Refuse to post a reply or note whose "Log time" box can't be read. This listens in the capture
    // phase on the document, so it runs before osTicket's own submit handler on the form (which shows
    // the "Loading..." overlay and disables the Post button) and stops that handler from running.
    // Registered once per window: osTicket loads tickets with pjax, which re-runs this script.
    if (!window.TTSubmitGuard) {
        window.TTSubmitGuard = true;
        document.addEventListener('submit', function (ev) {
            var form = ev.target;
            // getAttribute, not form.id: these forms contain an input named "id" (the ticket id),
            // and form.id returns that input instead of the form's own id.
            var formId = form && form.getAttribute ? form.getAttribute('id') : null;
            if (formId !== 'reply' && formId !== 'note') return;
            var $t = $(form).find('[name=tt_time]'), v = $.trim($t.val() || '');
            if (!v || (parseTime(v) !== null && parseTime(v) >= 1)) return;
            ev.preventDefault();
            ev.stopPropagation();
            ev.stopImmediatePropagation();
            $t.closest('.tt-f').addClass('tt-invalid');
            window.alert('Log time: enter the time as 90, 1:30 or 1.5h, or leave it empty.');
            $t.trigger('focus');
        }, true);
    }

    $(function () {
        if (ensureTab()) load();
    });
})(window.jQuery);
