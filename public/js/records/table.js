/* جدول السجلات: الأعمدة، أزرار الصف، الحذف والاستعادة. الترتيب يطابق partials/table.blade.php */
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

    // خلية «تمت»: زر ✓ لمن يستطيع، ومع سبب المنع لمن يملك الصلاحية والحالة لا تسمح (row.flags من السيرفر)
    function doneCell(data, type, row) {
        var done = data == 1;
        if (type !== 'display') return done ? 'نعم' : 'لا';
        var flags = row.flags || {};
        function button(cls, attributes, label) {
            return '<button type="button" class="rec-done' + cls + '" ' + attributes + ' title="' + label + '" aria-label="' + label + '"><i class="fe fe-check" aria-hidden="true"></i></button>';
        }
        if (flags.can_mark_done) return button(' rec-done-btn', 'data-action="mark"', 'تمت العملية');
        if (flags.can_unmark_done) return button(' is-done rec-done-btn', 'data-action="undo"', 'إلغاء «تمت»');
        // done_block نص مرمّز من السيرفر، فيصلح داخل الخاصية بعد فكه وإعادة ترميزه
        var reason = RecordsTable.escape(RecordsTable.decode(flags.done_block));
        if (can.done && reason) {
            return button(' is-blocked' + (done ? ' is-done' : ''), 'aria-disabled="true" data-reason="' + reason + '"', reason);
        }
        var state = done ? 'تمت العملية' : 'لم تتم';
        return '<span class="rec-done is-static' + (done ? ' is-done' : '') + '" role="img" title="' + state + '" aria-label="' + state + '">' + (done ? '<i class="fe fe-check" aria-hidden="true"></i>' : '') + '</span>';
    }

    // خلية الممول: الاسم أو الرقم، ومعها زر التغيير لمن يحق له على هذا الصف (row.can_financier)
    function financierCell(name, render) {
        return plain(name, { className: 'text-center', render: function (data, type, row) {
            if (type !== 'display') return data || '';
            var html = render(data);
            if (!row.can_financier) return html;
            return '<span class="rec-fin-cell"><span>' + html + '</span><button type="button" class="rec-fin-change" title="تغيير الممول" aria-label="تغيير الممول"><i class="fe fe-repeat" aria-hidden="true"></i></button></span>';
        } });
    }

    // «إغلاق الحالة» أو «استعادة» المغلقة؛ المنفذة زرها معطل بسببه (row.flags.close_block)
    function closureButton(id, row) {
        var flags = row.flags || {};
        function button(cls, attributes, label, icon) {
            return '<button type="button" class="btn btn-sm p-1 btn-icon text-primary ' + cls + '" data-id="' + id + '" ' + attributes + ' title="' + label + '" aria-label="' + label + '"><i class="fe ' + icon + '"></i></button>';
        }
        // حسب الصف لا الصفحة: «الكل» يخلط المغلقة وغيرها
        if (flags.stage === 'archived') return button('archived_row', 'data-type="restore"', 'استعادة', 'fe-chevrons-up');
        var reason = RecordsTable.escape(RecordsTable.decode(flags.close_block));
        if (reason) return button('rec-close-btn is-blocked', 'aria-disabled="true" data-reason="' + reason + '"', reason, 'fe-archive');
        return button('rec-close-btn', '', 'إغلاق الحالة', 'fe-archive');
    }

    // قرار الإدارة: معطل بسبب المنع لمن يملك الصلاحية
    var management = RecordsTable.managementColumn({
        canManage: can.management, url: urls.management, csrf: config.csrf, showServerError: true, partial: true,
        blockReason: function (row) { return row.flags && !row.flags.can_decide ? row.flags.decision_block : null; },
        // في صفحات «تم التنفيذ» و«مكتملة» و«الأرشيف» السبب نفسه لكل الصفوف فيكفي التلميح
        blockCaption: function (row) { return ['done', 'completed', 'archived'].indexOf(row.flags.stage) === -1; },
        confirmRejection: function (row) { return page.confirmRejection(row); },
        onSaved: function (response) {
            page.reload(); // القرار يغير ما يتاح على الصف («تمت») وقد ينقل الحالة
            page.refreshCounts();
            page.notifyMoved(response);
        }
    });

    var columns = [
        { data: 'DT_RowIndex', name: 'DT_RowIndex', orderable: false, className: 'text-center' }, // عمود الترقيم التلقائي
        plain('done', { className: 'text-center', render: doneCell }),
        plain('date'),
        plain('name', { className: 'sticky' }),
        financierCell('financier', function (data) { return data || ''; }),
        financierCell('financier_number', function (data) {
            return data ? '<bdi>' + RecordsTable.escape(page.financierNumber(RecordsTable.decode(data))) + '</bdi>' : '';
        }),
        plain('allocation', { className: 'text-center', render: function (data, type) { return type === 'display' && data ? '<bdi>' + RecordsTable.escape(RecordsTable.decode(data)) + '</bdi>' : (data || ''); } }),
        plain('age'),
        plain('patient_ID'),
        plain('phone_number1'),
        plain('phone_number2'),
        plain('operation'),
        plain('doctor', { className: 'text-center' }),
        plain('eligible_label'),
        plain('branch_name'),
        plain('branch_notes', { render: RecordsTable.noteRender }),
        management,
        label('nomination_source')
    ].concat(page.slotColumns('consent'), [
        plain('amount', { className: 'rec-num', render: function (data) { return page.formatNumber(data, 2); } }),
        money('doctor_share'),
        plain('anesthesia'),
        money('anesthesiologists_share'),
        money('bed'),
        config.showPrivate ? money('private') : null,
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
            if (row.rejection) {
                html += '<button type="button" class="btn btn-sm p-1 btn-icon rec-reason-btn" title="سبب الرفض" aria-label="سبب الرفض"><i class="fe fe-info"></i></button>';
            }
            if (can.update) {
                html += '<button class="btn btn-sm p-1 btn-icon text-primary edit_row" data-id="' + data + '" title="تعديل"><i class="fe fe-edit"></i></button>';
            }
            if (!config.isBranchUser) {
                if (can.archived) html += closureButton(row.archived || data, row);
                if (can['delete']) {
                    html += '<button class="btn btn-icon p-1 text-danger delete_row" data-id="' + (row['delete'] || data) + '" title="حذف"><i class="fe fe-trash"></i></button>';
                }
            }
            return html;
        } }
    ]);

    columns = columns.filter(Boolean); // «خاص» مخفي ما لم يُفعّل

    // صفحة «الكل»: أين الحالة
    if (config.page === 'all') {
        var chips = { 'new': 'gray', nomination: 'amber', done: 'green', completed: 'teal', rejected: 'red', archived: 'gray' };
        columns.splice(2, 0,
            { data: 'flags.stage_label', name: 'page_stage', orderable: false, className: 'text-center', render: function (data, type, row) {
                return type === 'display' ? '<span class="rec-chip rec-chip--' + chips[row.flags.stage] + '">' + data + '</span>' : data;
            } });
    }

    // أعمدة الإغلاق والقبض والصرف: الرأس (partials/table.blade.php) يحدد ما يظهر منها لهذه الصفحة وهذا المستخدم
    function present(definitions) {
        return definitions.filter(function (column) { return $('#records-table thead th[data-column="' + column.name + '"]').length; });
    }
    function insertAfter(name, added) {
        var at = columns.map(function (column) { return column.name; }).indexOf(name) + 1;
        Array.prototype.splice.apply(columns, [at, 0].concat(added));
    }
    insertAfter(config.page === 'all' ? 'page_stage' : 'name', present([
        { data: 'closure_reason_label', name: 'closure_reason', orderable: false, className: 'text-center' },
        plain('closure_notes', { render: RecordsTable.noteRender }),
        { data: 'closed_by_name', name: 'closed_by', orderable: false },
        { data: 'closed_at_label', name: 'closed_at', orderable: false, className: 'text-center' }
    ]));
    insertAfter('name', present([
        { data: 'funded_label', name: 'funded', orderable: false, className: 'text-center', render: function (data, type) {
            if (type !== 'display' || !data) return data || '';
            return '<span class="rec-chip rec-chip--' + (data === 'نعم' ? 'yes' : 'no') + '">' + data + '</span>';
        } },
        { data: 'paid_label', name: 'paid', orderable: false, className: 'text-center' },
        plain('paid_amount', { className: 'rec-num', render: function (data) { return page.formatNumber(data, 2); } })
    ]));

    var options = {
        archived: config.archived,
        userId: config.userId,
        defaultHidden: config.defaultHidden,
        canFinancial: config.canFinancial,
        defaultYear: config.defaultYear,
        optionLabel: function (column, value) { return column === 'financier_number' ? page.financierNumber(value) : value; },
        financialColumns: ['doctor_share', 'anesthesia', 'anesthesiologists_share', 'bed', 'private', 'paid_amount'],
        urls: { index: urls.index, filterOptions: urls.filterOptions },
        languageUrl: config.languageUrl,
        // إظهار/إخفاء الأعمدة يُحفظ لكل صفحة
        storageKey: 'rec-cols:' + config.userId + ':' + config.page,
        // الصفحة الحالية تُرسل مع طلبات قوائم الفلاتر والتصدير والطباعة
        params: function () { return $.extend({ stage: config.stage }, page.params); },
        columns: columns
    };
    if (config.allowedColumns) options.allowedColumns = config.allowedColumns.concat(['page_stage']);
    page.table = RecordsTable.init(options);

    // قوائم قيم الأعمدة تتبع ما يعرضه الجدول: مع أي بحث أو فلتر يشمل الجدول كل السنوات، فتشملها القوائم
    $('#records-table').on('rec:options-params', function (event, params) {
        if (params.year !== 'recent') return;
        var state = RecordsTable.getState();
        if (state.q || !$.isEmptyObject(state.filters) || state.from_date || state.to_date || state.from_age || state.to_age) params.year = 'all';
    });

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
                page.refreshCounts();
            },
            error: function (xhr, status, error) {
                console.error('AJAX error:', status, error);
                // رفض السيرفر بسببه (مثل حالة صُرف لها)
                var errors = xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors;
                alert(errors ? $.map(errors, function (messages) { return messages[0]; }).join(' ') : 'هنالك خطاء في عملية الحذف.');
            }
        });
    });

    // ===== استعادة المغلقة (الإغلاق ونافذته في stages.js) =====
    $(document).on('click', '.archived_row', function () {
        $.ajax({
            url: urls.archivedRow,
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': config.csrf },
            data: { id: $(this).data('id'), type: $(this).data('type') },
            success: function (response) {
                page.reload();
                page.refreshCounts();
                if (!page.notifyMoved(response)) RecordsTable.toast('تم تحديث حالة السجل');
            },
            error: function (xhr, status, error) {
                console.error('AJAX error:', status, error);
                alert('هنالك خطأ في الإتصال بالسيرفر.');
            }
        });
    });
});
