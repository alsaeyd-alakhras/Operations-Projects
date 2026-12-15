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

    var columns = [
        { data: 'DT_RowIndex', name: 'DT_RowIndex', orderable: false, className: 'text-center' },
        plain('financier_number', { className: 'text-center fin-number' }),
        plain('name', { className: 'sticky', render: function (data, type, row) {
            if (type !== 'display') return data;
            return '<span class="fin-name">' + (data || '') + '</span>' +
                (row.incomplete ? ' <span class="rec-chip rec-chip--amber fin-incomplete" title="أكمل المرحلة والمبلغ وعدد الحالات من التعديل">بيانات ناقصة</span>' : '');
        } }),
        plain('type', { render: function (data) { return config.types[data] || ''; } }),
        plain('stage'),
        plain('maneger_name'),
        number('amount_ils', 2),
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
            if (row.attachment_url) html += '<a class="btn btn-sm p-1 btn-icon text-primary" href="' + row.attachment_url + '" target="_blank" rel="noopener" title="مرفق التخصيص" aria-label="مرفق التخصيص"><i class="fe fe-paperclip"></i></a>';
            if (can.printCases) html += action('fin-print', 'fe-printer', 'طباعة تقرير الممول', id);
            if (can.update) {
                html += '<a class="btn btn-sm p-1 btn-icon text-primary edit_row" href="' + urls.edit.replace(':id', id) + '" title="تعديل" aria-label="تعديل"><i class="fe fe-edit"></i></a>';
                html += action('archived_row', config.archived ? 'fe-chevrons-up' : 'fe-archive', config.archived ? 'استعادة' : 'أرشفة', id);
            }
            if (can['delete']) html += action('delete_row', 'fe-trash', 'حذف', id, 'text-danger');
            return html;
        } }
    ];

    var table = RecordsTable.init({
        archived: config.archived,
        userId: config.userId,
        storageKey: 'fin-cols:' + config.userId,
        startOnLastPage: false,
        totals: ['amount_ils'],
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
