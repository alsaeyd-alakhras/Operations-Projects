/* جدول الممولين. ترتيب الأعمدة يطابق dashboard/financiers/index.blade.php */
jQuery(function ($) {
    'use strict';

    var config = window.FinancierPage;
    var urls = config.urls;
    var can = config.can;

    if (typeof curentTheme !== 'undefined') document.documentElement.classList.toggle('rec-dark', curentTheme === 'dark');

    // قيم الصفوف تصل من السيرفر مهرّبة (HTML)، فلا تُهرّب مرة ثانية
    function plainText(html) { return $('<textarea>').html(html || '').text(); }
    function format(value, decimals) {
        if (value === null || value === undefined || value === '' || isNaN(value)) return '';
        return Number(value).toLocaleString('en-US', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
    }
    function plain(name, extra) { return $.extend({ data: name, name: name, orderable: false }, extra); }
    function number(name, decimals) {
        return plain(name, { className: 'rec-num', render: function (data) { return format(data, decimals); } });
    }
    function flag(name) {
        return plain(name, { className: 'text-center', render: function (data, type) {
            var on = Number(data) === 1;
            if (type !== 'display') return on ? 'نعم' : 'لا';
            return '<span class="adm-flag' + (on ? ' adm-flag--on' : '') + '" title="' + (on ? 'نعم' : 'لا') + '">' +
                (on ? '<i class="fe fe-check"></i>' : '') + '<span class="sr-only">' + (on ? 'نعم' : 'لا') + '</span></span>';
        } });
    }
    function action(cls, icon, title, id, color) {
        return '<button type="button" class="btn btn-sm p-1 btn-icon ' + (color || 'text-primary') + ' ' + cls + '" data-id="' + id + '" title="' + title + '" aria-label="' + title + '"><i class="fe ' + icon + '"></i></button>';
    }

    // رقم ممول الجمعية يُعرض برقم الموازنة وسنته بجانبه (القيمة المخزنة لا تتغير)
    function financierNumber(data, type, row) {
        if (type !== 'display' || !row.number_year) return data;
        return '<span dir="ltr">' + row.number_short + '</span> <small class="fin-year" title="سنة التخصيص">' + row.number_year + '</small>';
    }
    // المتبقي من مبلغ الممول بعد تكاليف حالاته، مع شريط بنسبته؛ السالب (تجاوز المبلغ) مميز
    function remaining(data, type, row) {
        if (data === null || data === undefined || data === '') return '';
        var value = Number(data), total = Number(row.amount_ils);
        if (type !== 'display') return value;
        var percent = total > 0 ? Math.max(0, Math.min(100, Math.round(value / total * 100))) : 0;
        var over = value < 0;
        var title = over ? 'التكاليف تجاوزت المبلغ' : 'المتبقي ' + percent + '% من المبلغ';
        return '<div class="fin-rem' + (over ? ' fin-rem--over' : percent <= 10 ? ' fin-rem--low' : '') + '" title="' + title + '">' +
            '<span dir="ltr">' + format(value, 2) + '</span>' +
            '<span class="fin-rem__bar" aria-hidden="true"><i style="width:' + (over ? 100 : percent) + '%"></i></span></div>';
    }
    var costColumns = config.showsCosts ? [
        number('cost_total', 2),
        plain('remaining', { className: 'rec-num', render: remaining })
    ] : [];

    var columns = [
        { data: 'DT_RowIndex', name: 'DT_RowIndex', orderable: false, className: 'text-center' },
        plain('financier_number', { className: 'text-center fin-number', render: financierNumber }),
        plain('allocation_number', { className: 'text-center fin-number', render: function (data, type, row) {
            if (type !== 'display' || !data) return data || '';
            return '<bdi title="رقم التخصيص وسنته">' + data + ' · ' + row.allocation_year + '</bdi>';
        } }),
        plain('name', { className: 'sticky', render: function (data, type, row) {
            if (type !== 'display') return data;
            return '<span class="fin-name">' + (data || '') + '</span>' +
                (row.incomplete ? ' <span class="rec-chip rec-chip--amber fin-incomplete" title="أكمل المبلغ من التعديل">بيانات ناقصة</span>' : '');
        } }),
        plain('type', { render: function (data) { return config.types[data] || ''; } }),
        plain('stage'),
        plain('maneger_name'),
        number('amount_ils', 2)
    ].concat(costColumns, [
        number('number_cases', 0),
        number('registered_cases', 0),
        number('done_cases', 0),
        flag('completion_project'),
        flag('push_project'),
        flag('project_distribution'),
        flag('project_archive'),
        { data: 'edit', name: 'actions', orderable: false, searchable: false, className: 'rec-actions', render: function (id, type, row) {
            if (type !== 'display') return '';
            var html = '';
            if (can.update && Number(row.notices_count) > 0) html += '<a class="btn btn-sm p-1 btn-icon text-info" href="' + urls.edit.replace(':id', row.edit) + '#notices" title="إشعارات الصرف (' + row.notices_count + ')" aria-label="إشعارات الصرف"><i class="fe fe-layers"></i></a>';
            if (row.receipt_url) html += '<a class="btn btn-sm p-1 btn-icon text-success" href="' + row.receipt_url + '" target="_blank" rel="noopener" title="سند القبض" aria-label="سند القبض"><i class="fe fe-file-text"></i></a>';
            if (row.attachment_url) html += '<a class="btn btn-sm p-1 btn-icon text-primary" href="' + row.attachment_url + '" target="_blank" rel="noopener" title="مرفق التخصيص" aria-label="مرفق التخصيص"><i class="fe fe-paperclip"></i></a>';
            if (can.disburse && Number(row.done_cases) > 0) {
                var payout = urls.done + '?payment=ready&financier=' + encodeURIComponent(plainText(row.financier_number));
                html += '<a class="btn btn-sm p-1 btn-icon text-primary fin-payout" href="' + RecordsTable.escape(payout) + '" title="صرف حالات هذا الممول" aria-label="صرف حالات هذا الممول"><i class="fe fe-credit-card"></i></a>';
            }
            if (can.printCases) html += action('fin-print', 'fe-printer', 'طباعة تقرير الممول', id);
            if (can.update) {
                html += '<a class="btn btn-sm p-1 btn-icon text-primary edit_row" href="' + urls.edit.replace(':id', id) + '" title="تعديل" aria-label="تعديل"><i class="fe fe-edit"></i></a>';
                html += action('archived_row', config.archived ? 'fe-chevrons-up' : 'fe-archive', config.archived ? 'استعادة' : 'أرشفة', id);
            }
            if (can['delete']) html += action('delete_row', 'fe-trash', 'حذف', id, 'text-danger');
            return html;
        } }
    ]);

    var table = RecordsTable.init({
        archived: config.archived,
        userId: config.userId,
        storageKey: 'fin-cols:' + config.userId,
        startOnLastPage: false,
        totals: config.showsCosts ? ['amount_ils', 'cost_total', 'remaining'] : ['amount_ils'],
        canFinancial: true,
        financialColumns: [],
        urls: { index: urls.index, filterOptions: urls.filterOptions },
        languageUrl: config.languageUrl,
        columns: columns
    });
    $('.rec-foot-meta .rec-count').attr('title', 'عدد الممولين');

    // المجاميع العددية بدون كسور (المكون يعرض المبالغ بخانتين)
    $('#records-table').on('xhr.dt', function (_, __, json) {
        if (!json || !json.totals) return;
        $('#total_remaining').toggleClass('fin-rem--over', json.totals.remaining < 0).attr('dir', 'ltr');
        $.each(['number_cases', 'registered_cases', 'done_cases'], function (_, key) {
            $('#total_' + key).text(format(json.totals[key], 0));
        });
    });

    $('#records-table')
        .on('click', '.fin-print', function () {
            $('#finPrintSingleForm').find('[name="id"]').val($(this).data('id')).end().trigger('submit');
        })
        .on('click', '.archived_row', function () {
            $(this).prop('disabled', true);
            $('#finArchiveForm').find('[name="id"]').val($(this).data('id')).end().trigger('submit');
        })
        .on('click', '.delete_row', function () {
            var row = table.row($(this).closest('tr')).data();
            var message = 'هل أنت متأكد من حذف الممول «' + plainText(row.name) + '»؟';
            if (row.registered_cases > 0) {
                message += '\nمسجل على رقمه ' + row.registered_cases + ' حالة، وستظهر ضمن «أرقام في السجلات بدون ممول».';
            }
            if (!window.confirm(message)) return;
            $('#finDeleteForm').attr('action', urls.destroy.replace(':id', $(this).data('id'))).trigger('submit');
        });

    $('#printReport form').on('submit', function () { $('#printReport').modal('hide'); });
});
