/* جدول السجلات: الأعمدة، أزرار الصف، الحذف والأرشفة. الترتيب يطابق partials/table.blade.php */
jQuery(function ($) {
    'use strict';

    var page = window.RecordsPage;
    var config = page.config;
    var urls = config.urls;
    var can = config.can;

    function plain(name, extra) { return $.extend({ data: name, name: name, orderable: false }, extra); }
    function money(name) {
        return plain(name, { className: 'rec-num', render: function (data) { return config.canFinancial ? page.formatNumber(data, 2) : ''; } });
    }
    function label(name) {
        return plain(name, { render: function (data, type, row) { return row[name + '_label'] || ''; } });
    }

    var columns = [
        { data: 'DT_RowIndex', name: 'DT_RowIndex', orderable: false, className: 'text-center' }, // عمود الترقيم التلقائي
        plain('done', { className: 'text-center', render: function (data) { return '<input type="checkbox" ' + (data == 1 ? 'checked' : '') + ' disabled>'; } }),
        plain('date'),
        plain('name', { className: 'sticky' }),
        plain('financier', { className: 'text-center' }),
        plain('financier_number', { className: 'text-center' }),
        plain('age'),
        plain('patient_ID'),
        plain('phone_number1'),
        plain('phone_number2'),
        plain('operation'),
        plain('doctor', { className: 'text-center' }),
        plain('eligible_label'),
        plain('branch_name'),
        plain('branch_notes', { render: RecordsTable.noteRender }),
        RecordsTable.managementColumn({ canManage: can.management, url: urls.management, csrf: config.csrf, showServerError: true })
    ].concat(page.slotColumns('consent'), [
        plain('amount', { className: 'rec-num', render: function (data) { return page.formatNumber(data, 2); } }),
        money('doctor_share'),
        plain('anesthesia'),
        money('anesthesiologists_share'),
        money('bed'),
        money('private'),
        plain('address'),
        plain('displacement_address'),
        label('displacement_status'),
        label('income_status'),
        label('family_burden'),
        plain('distributed', { render: function (data, type, row) {
            if (type === 'display') {
                return row.distributed_label === 'نعم' ? '<span class="rec-chip rec-chip--yes">نعم</span>' : row.distributed_label === 'لا' ? '<span class="rec-chip rec-chip--no">لا</span>' : '';
            }
            return row.distributed_label || '';
        } }),
        plain('notes'),
        plain('notes_2'),
        plain('user_name'),
        { data: 'edit', name: 'actions', orderable: false, searchable: false, className: 'rec-actions', render: function (data, type, row) {
            if (type !== 'display') return '';
            var html = '';
            if (can.update) {
                html += '<button class="btn btn-sm p-1 btn-icon text-primary edit_row" data-id="' + data + '" title="تعديل"><i class="fe fe-edit"></i></button>';
            }
            if (!config.isBranchUser) {
                if (can.archived) {
                    html += '<button class="btn btn-sm p-1 btn-icon text-primary archived_row" data-id="' + (row.archived || data) + '" title="' + (config.archived ? 'استرجاع' : 'أرشفة') + '"><i class="fe ' + (config.archived ? 'fe-chevrons-up' : 'fe-archive') + '"></i></button>';
                }
                if (can['delete']) {
                    html += '<button class="btn btn-icon p-1 text-danger delete_row" data-id="' + (row['delete'] || data) + '" title="حذف"><i class="fe fe-trash"></i></button>';
                }
            }
            return html;
        } }
    ]);

    var options = {
        archived: config.archived,
        userId: config.userId,
        defaultHidden: config.defaultHidden,
        canFinancial: config.canFinancial,
        financialColumns: ['doctor_share', 'anesthesia', 'anesthesiologists_share', 'bed', 'private'],
        urls: { index: urls.index, filterOptions: urls.filterOptions },
        languageUrl: config.languageUrl,
        params: function () { return page.params; },
        columns: columns
    };
    if (config.allowedColumns) options.allowedColumns = config.allowedColumns;
    page.table = RecordsTable.init(options);

    // ===== الحذف =====
    $(document).on('click', '.delete_row', function () {
        var id = $(this).data('id');
        if (!confirm('هل أنت متأكد من حذف العنصر؟')) return;
        $.ajax({
            url: page.url(urls.destroy, id),
            method: 'DELETE',
            data: { _token: config.csrf },
            success: function () {
                alert('تم حذف العنصر بنجاح');
                page.reload();
            },
            error: function (xhr, status, error) {
                console.error('AJAX error:', status, error);
                alert('هنالك خطاء في عملية الحذف.');
            }
        });
    });

    // ===== الأرشفة والاسترجاع =====
    $(document).on('click', '.archived_row', function () {
        $.ajax({
            url: urls.archivedRow,
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': config.csrf },
            data: { id: $(this).data('id'), type: config.archived ? 'restore' : 'archived' },
            success: function () {
                page.reload();
                alert('تم تحديث حالة السجل بنجاح');
            },
            error: function (xhr, status, error) {
                console.error('AJAX error:', status, error);
                alert('هنالك خطأ في الإتصال بالسيرفر.');
            }
        });
    });
});
