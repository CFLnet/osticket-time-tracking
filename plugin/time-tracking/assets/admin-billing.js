/* Billing setup page (Admin Panel > Applications > Billing setup).
 * Inlined by TTAjaxApi::adminPage. All data comes from /scp/ajax.php/timetracking/admin/…,
 * which requires an osTicket admin and validates everything. */
(function ($) {
    'use strict';
    var cfg = window.TTAdminConfig;
    if (!cfg || !$) return;

    var state = null, editing = {rate: null, org: null}, busy = false;

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
        });
    }
    function money(c) { return '$' + ((c || 0) / 100).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
    function plain(c) { return ((c || 0) / 100).toFixed(2); }
    function hours(m) {
        m = m || 0;
        var h = m / 60;
        return (Math.round(h * 100) / 100) + 'h';
    }
    function today() {
        var d = new Date(), p = function (n) { return (n < 10 ? '0' : '') + n; };
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate());
    }
    function rateById(id) {
        var found = null;
        $.each(state.rates, function (_, r) { if (r.id === id) found = r; });
        return found;
    }
    function rateOptions(selected, emptyLabel, activeOnly) {
        var html = '<option value="">' + esc(emptyLabel) + '</option>';
        $.each(state.rates, function (_, r) {
            if (activeOnly && !r.active && r.id !== selected) return;
            html += '<option value="' + r.id + '"' + (r.id === selected ? ' selected' : '') + '>'
                + esc(r.name + ' (' + money(r.rate_cents) + '/hr)' + (r.active ? '' : ' — inactive')) + '</option>';
        });
        return html;
    }

    // ---- server ---------------------------------------------------------------
    /** onSuccess runs before the re-render (e.g. to leave edit mode). */
    function call(method, path, data, $scope, onSuccess) {
        if (busy) return $.Deferred().reject();
        busy = true;
        var sectionId = $scope && $scope.length ? $scope.closest('.tt-section').attr('id') : null;
        return $.ajax({url: cfg.url + path, type: method, data: data, dataType: 'json'})
            .always(function () { busy = false; })
            .done(function (resp) {
                if (onSuccess) onSuccess();
                state = resp; render();
                if (sectionId) $('#' + sectionId).find('.tt-msg').removeClass('tt-bad').addClass('tt-ok')
                    .text('Saved.').show().delay(2500).fadeOut();
            })
            .fail(function (xhr) {
                var body = xhr.responseJSON || {};
                showError($scope, body.error || ('Something went wrong (' + xhr.status + ').'), body.fields || {});
            });
    }
    function showError($scope, msg, fields) {
        $scope = $scope && $scope.length ? $scope : $('#tt-admin');
        var $box = $scope.closest('.tt-section').find('.tt-msg');
        $scope.find('.tt-invalid').removeClass('tt-invalid');
        var parts = [esc(msg)];
        $.each(fields, function (name, text) {
            parts.push(esc(text));
            $scope.find('[name="' + name + '"]').addClass('tt-invalid');
        });
        $box.removeClass('tt-ok').addClass('tt-bad').html(parts.join('<br>')).show();
    }

    // ---- rendering ------------------------------------------------------------
    function section(id, title, hint, body) {
        return '<div class="tt-section" id="' + id + '"><h3>' + esc(title) + '</h3>'
            + (hint ? '<p class="tt-hint">' + hint + '</p>' : '')
            + '<div class="tt-msg" style="display:none"></div>' + body + '</div>';
    }

    function ratesSection() {
        var rows = '';
        $.each(state.rates, function (_, r) {
            if (editing.rate === r.id) {
                rows += '<tr class="tt-edit-row" data-id="' + r.id + '">' + rateInputs(r)
                    + '<td class="tt-actions"><button type="button" class="button action-button tt-rate-save">Save</button> '
                    + '<a href="#" class="tt-cancel">Cancel</a></td></tr>';
            } else {
                rows += '<tr data-id="' + r.id + '"' + (r.active ? '' : ' class="tt-inactive"') + '>'
                    + '<td>' + esc(r.name) + '</td><td class="tt-num">' + money(r.rate_cents) + '/hr</td>'
                    + '<td>' + (r.qb_item_name ? esc(r.qb_item_name) : '<span class="tt-warn">Not set</span>') + '</td>'
                    + '<td>' + (r.active ? 'Active' : 'Inactive') + '</td>'
                    + '<td class="tt-actions"><a href="#" class="tt-rate-edit">Edit</a></td></tr>';
            }
        });
        rows += '<tr class="tt-new-row">' + rateInputs(null)
            + '<td class="tt-actions"><button type="button" class="button tt-rate-save">Add rate</button></td></tr>';

        var defaultRate = '<div class="tt-inline"><label>Default rate for organizations without one '
            + '<select name="default_rate_id">' + rateOptions(state.default_rate_id, '— None (bills $0) —', true) + '</select></label> '
            + '<button type="button" class="button tt-default-save">Save</button></div>';

        return section('tt-rates', 'Service rates',
            'Each rate needs its QuickBooks product/service name, spelled exactly as in QuickBooks. '
            + 'Changing a price only affects time logged afterwards; existing entries keep the rate they were logged at. '
            + 'Rates can be made inactive but not deleted.',
            '<table class="list tt-table" width="100%"><thead><tr><th>Name</th><th class="tt-num">Hourly price</th>'
            + '<th>QuickBooks product/service</th><th>Status</th><th></th></tr></thead><tbody>' + rows + '</tbody></table>'
            + defaultRate);
    }

    function rateInputs(r) {
        r = r || {name: '', rate_cents: null, qb_item_name: '', active: true};
        return '<td><input type="text" name="name" maxlength="128" value="' + esc(r.name) + '" placeholder="e.g. Remote Support"></td>'
            + '<td class="tt-num">$<input type="text" name="rate" size="8" value="' + (r.rate_cents == null ? '' : plain(r.rate_cents)) + '" placeholder="125.00">/hr</td>'
            + '<td><input type="text" name="qb_item_name" maxlength="255" value="' + esc(r.qb_item_name) + '" placeholder="Name in QuickBooks"></td>'
            + '<td><label><input type="checkbox" name="active" value="1"' + (r.active ? ' checked' : '') + '> Active</label></td>';
    }

    function orgsSection() {
        var d = state.plugin_defaults, rows = '';
        $.each(state.orgs, function (_, o) {
            var pp = o.prepaid;
            var prepaid = pp ? '<span class="' + (pp.low ? 'tt-warn' : '') + '">' + hours(Math.max(0, pp.remaining_minutes)) + ' left</span>'
                : '<span class="tt-muted">—</span>';
            if (editing.org === o.id) {
                rows += '<tr class="tt-edit-row" data-id="' + o.id + '"><td>' + esc(o.name) + '</td>'
                    + '<td><select name="default_rate_id">' + rateOptions(o.default_rate_id, 'Use the default rate', true) + '</select></td>'
                    + '<td><input type="text" name="increment_minutes" size="4" value="' + (o.increment_minutes == null ? '' : o.increment_minutes) + '" placeholder="' + d.increment + '"> min</td>'
                    + '<td><input type="text" name="minimum_minutes" size="4" value="' + (o.minimum_minutes == null ? '' : o.minimum_minutes) + '" placeholder="' + d.minimum + '"> min</td>'
                    + '<td><input type="text" name="qb_customer_name" maxlength="255" value="' + esc(o.qb_customer_name) + '" placeholder="Customer name in QuickBooks"></td>'
                    + '<td class="tt-nowrap"><label><input type="checkbox" name="default_billable" value="1"' + (o.default_billable ? ' checked' : '') + '> Billable</label></td>'
                    + '<td>' + prepaid + '</td>'
                    + '<td class="tt-actions"><button type="button" class="button action-button tt-org-save">Save</button> '
                    + '<a href="#" class="tt-cancel">Cancel</a></td></tr>';
                return;
            }
            var rate = o.default_rate_id ? rateById(o.default_rate_id) : null;
            rows += '<tr data-id="' + o.id + '"><td>' + esc(o.name) + '</td>'
                + '<td>' + (rate ? esc(rate.name) : '<span class="tt-muted">Default</span>') + '</td>'
                + '<td>' + (o.increment_minutes == null ? '<span class="tt-muted">' + d.increment + ' min (default)</span>' : o.increment_minutes + ' min') + '</td>'
                + '<td>' + (o.minimum_minutes == null ? '<span class="tt-muted">' + d.minimum + ' min (default)</span>' : o.minimum_minutes + ' min') + '</td>'
                + '<td>' + (o.qb_customer_name ? esc(o.qb_customer_name) : '<span class="tt-warn">Not set</span>') + '</td>'
                + '<td>' + (o.default_billable ? 'Billable' : '<b>Not billable</b>') + '</td>'
                + '<td>' + prepaid + '</td>'
                + '<td class="tt-actions"><a href="#" class="tt-org-edit">Edit</a></td></tr>';
        });
        return section('tt-orgs', 'Organizations',
            'Billing increment rounds each entry up (for example 15 minutes). The minimum is the least billed for any entry. '
            + 'Leave either empty to use the plugin defaults (' + d.increment + ' and ' + d.minimum + ' minutes), '
            + 'which are set in the plugin\'s settings. The QuickBooks customer name must match QuickBooks exactly. '
            + '"New time" is how the Billable box starts when an agent logs time: set it to not billable for managed-service '
            + 'clients whose work is included, so agents tick Billable only for out-of-scope work.',
            state.orgs.length
                ? '<table class="list tt-table" width="100%"><thead><tr><th>Organization</th><th>Default rate</th><th>Increment</th>'
                    + '<th>Minimum</th><th>QuickBooks customer</th><th>New time</th><th>Prepaid</th><th></th></tr></thead><tbody>' + rows + '</tbody></table>'
                : '<p class="tt-muted">No organizations yet. Add them under Users &gt; Organizations.</p>');
    }

    function blocksSection() {
        var orgOpts = '<option value="">Choose…</option>', rows = '';
        $.each(state.orgs, function (_, o) {
            orgOpts += '<option value="' + o.id + '">' + esc(o.name) + '</option>';
            $.each(o.blocks, function (_, b) {
                rows += '<tr data-id="' + b.id + '"><td>' + esc(o.name) + '</td><td>' + esc(b.purchased_date) + '</td>'
                    + '<td class="tt-num">' + hours(b.minutes) + '</td><td class="tt-num">' + hours(b.used_minutes) + '</td>'
                    + '<td class="tt-num">' + hours(b.minutes - b.used_minutes) + '</td>'
                    + '<td>' + esc(b.notes) + '</td>'
                    + '<td class="tt-actions"><a href="#" class="tt-block-delete">Delete</a></td></tr>';
            });
        });
        var form = '<div class="tt-inline tt-block-form">'
            + '<label>Organization <select name="org_id">' + orgOpts + '</select></label>'
            + '<label>Hours bought <input type="text" name="hours" size="6" placeholder="10"></label>'
            + '<label>Date bought <input type="date" name="purchased_date" value="' + today() + '"></label>'
            + '<label class="tt-grow">Notes <input type="text" name="notes" maxlength="2000" placeholder="e.g. Invoice 1043"></label>'
            + '<button type="button" class="button action-button tt-block-add">Add hours</button></div>';
        return section('tt-blocks', 'Prepaid hour blocks',
            'Billable time draws down the oldest block first, starting from the date the hours were bought. '
            + 'Time beyond the blocks is billed at the normal rate. Low-balance warning: under '
            + state.plugin_defaults.low_hours + ' hours.',
            form + (rows
                ? '<table class="list tt-table" width="100%"><thead><tr><th>Organization</th><th>Bought</th><th class="tt-num">Hours</th>'
                    + '<th class="tt-num">Used</th><th class="tt-num">Left</th><th>Notes</th><th></th></tr></thead><tbody>' + rows + '</tbody></table>'
                : '<p class="tt-muted">No prepaid blocks yet.</p>'));
    }

    function render() {
        $('#tt-admin').html(ratesSection() + orgsSection() + blocksSection());
    }

    function fields($scope) {
        var data = {};
        $scope.find('input, select').each(function () {
            if (this.type === 'checkbox') data[this.name] = this.checked ? 1 : 0;
            else data[this.name] = $(this).val();
        });
        return data;
    }

    // ---- events -----------------------------------------------------------------
    $(document)
        .off('.ttadmin')
        .on('click.ttadmin', '#tt-admin .tt-rate-edit', function (e) {
            e.preventDefault(); editing.rate = $(this).closest('tr').data('id'); render();
        })
        .on('click.ttadmin', '#tt-admin .tt-org-edit', function (e) {
            e.preventDefault(); editing.org = $(this).closest('tr').data('id'); render();
        })
        .on('click.ttadmin', '#tt-admin .tt-cancel', function (e) {
            e.preventDefault(); editing = {rate: null, org: null}; render();
        })
        .on('click.ttadmin', '#tt-admin .tt-rate-save', function () {
            var $row = $(this).closest('tr'), id = $row.data('id');
            call('POST', '/rates' + (id ? '/' + id : ''), fields($row), $row, function () { editing.rate = null; });
        })
        .on('click.ttadmin', '#tt-admin .tt-default-save', function () {
            var $box = $(this).closest('.tt-inline');
            call('POST', '/default-rate', fields($box), $box);
        })
        .on('click.ttadmin', '#tt-admin .tt-org-save', function () {
            var $row = $(this).closest('tr');
            call('POST', '/orgs/' + $row.data('id'), fields($row), $row, function () { editing.org = null; });
        })
        .on('click.ttadmin', '#tt-admin .tt-block-add', function () {
            var $form = $(this).closest('.tt-block-form'), data = fields($form);
            if (!data.org_id) { showError($form, 'Choose an organization.', {org_id: ''}); return; }
            call('POST', '/orgs/' + data.org_id + '/blocks', data, $form);
        })
        .on('click.ttadmin', '#tt-admin .tt-block-delete', function (e) {
            e.preventDefault();
            var $row = $(this).closest('tr');
            if (window.confirm('Delete this prepaid block? Time it covered will be billed at the normal rate.'))
                call('POST', '/blocks/' + $row.data('id') + '/delete', {}, $row);
        });

    $(function () {
        $.ajax({url: cfg.url + '/billing/data', dataType: 'json'})
            .done(function (resp) { state = resp; render(); })
            .fail(function (xhr) { $('#tt-admin').html('<p class="tt-warn">Could not load billing setup (' + xhr.status + ').</p>'); });
    });
})(window.jQuery);
