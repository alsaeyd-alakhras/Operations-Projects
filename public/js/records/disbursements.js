/*
 * «تم التنفيذ»: شرائح الصرف (RecordsPage.params.payment)، تحديد الحالات، معاينة الصرف وتأكيده.
 * يُحمّل بعد table.js. مربعات الاختيار وزر الصف تضاف بعد كل رسم للجدول.
 */
(function ($) {
    'use strict';

    var page = window.RecordsPage;
    var config = page.config.payout;
    var query = new URLSearchParams(window.location.search);
    var payment = query.get('payment');
    var financier = query.get('financier');

    // قبل جاهزية الصفحة: يدخل في أول طلب للجدول
    if (payment === 'unfunded' || payment === 'ready') page.params.payment = payment;

    jQuery(function () {
        var $table = $('#records-table');
        var $bar = $('.rec-payout');
        var selected = {}; // id => true؛ يبقى بين الصفحات والبحث حتى «إلغاء التحديد»
        var shown = null; // عدد السجلات الظاهر أسفل الجدول
        var countsRequest = null;
        var preview = null;
        var previewRequest = null;
        var mode = null;
        var ids = [];

        function text(value) { return $('<div>').text(value === null || value === undefined ? '' : value).html(); }
        function number(value) { return Number(value || 0).toLocaleString('en-US'); }

        // نفس ما يرسله الجدول
        function tableParams() {
            var state = RecordsTable.getState();
            state.filters = JSON.stringify(state.filters);
            return $.extend({ stage: page.config.stage }, state, page.params);
        }
        function post(url, data) {
            return $.ajax({ url: url, method: 'POST', dataType: 'json', headers: { 'X-CSRF-TOKEN': page.config.csrf }, data: data });
        }
        function message(xhr) {
            var json = xhr && xhr.responseJSON;
            if (xhr && xhr.status === 422 && json) return json.errors ? $.map(json.errors, function (list) { return list[0]; }).join(' ') : json.message;
            if (xhr && xhr.status === 403) return 'ليست لديك صلاحية لهذا الإجراء.';
            return 'تعذر الاتصال بالسيرفر.';
        }

        // ===== الشرائح =====
        function syncChips() {
            var current = page.params.payment || 'all';
            $bar.find('.rec-payout__chip').each(function () {
                var on = $(this).data('payment') === current;
                $(this).toggleClass('is-active', on).attr('aria-pressed', on ? 'true' : 'false');
            });
        }
        // حد السنوات الافتراضي يقيّد الأعداد و«كل المطابق» أيضاً، فيُذكر صراحة
        function syncScope() {
            var state = RecordsTable.getState();
            var limited = state.year === 'recent'  && !state.q && $.isEmptyObject(state.filters)
                 && !state.from_date && !state.to_date && !state.from_age && !state.to_age;
            $bar.find('.rec-payout__scope').toggleClass('d-none', !limited).text('المعروض: ' + $bar.data('year-label'));
        }
        function loadCounts() {
            if (countsRequest) countsRequest.abort();
            var params = tableParams();
            delete params.payment;
            countsRequest = post(config.countsUrl, params).done(function (json) {
                $.each((json && json.counts) || {}, function (key, count) {
                    $bar.find('.rec-payout__chip[data-payment="' + key + '"] b').text(number(count));
                });
            });
        }
        $bar.on('click', '.rec-payout__chip', function () {
            var value = $(this).data('payment');
            if (value === 'all') delete page.params.payment; else page.params.payment = value;
            syncChips();
            page.table.ajax.reload(null, true);
        });
        $table.on('xhr.dt', function (_, __, json) {
            if (!json) return;
            shown = Number(json.recordsFiltered || 0);
            syncScope();
            loadCounts();
        });
        syncChips();

        // ===== القادم من صفحة الممولين =====
        if (financier) {
            var applied = false;
            var applyFinancier = function () {
                if (applied) return;
                applied = true;
                // «الكل» في السنة حتى لا توحي القائمة بحد لا يسري على هذا العرض
                $('#records-year').val('all');
                $('#records-search-apply').trigger('click');
                // «بحث» يبدّل حالة قائمته، فنعيدها مغلقة
                $('.records-search-menu').closest('.dropdown').find('[data-toggle="dropdown"]').dropdown('toggle');
                RecordsTable.setFilter('financier_number', { values: [financier] });
            };
            $table.on('rec:state', function (_, state) {
                var filter = state.filters.financier_number;
                var on = !!(filter && filter.values && filter.values.length === 1 && String(filter.values[0]) === financier);
                $bar.find('.rec-payout__financier').toggleClass('d-none', !on).find('b').text(page.financierNumber(financier));
            });
            $bar.on('click', '.rec-payout__financier-x', function () { RecordsTable.setFilter('financier_number', null); });
            var settings = page.table.settings()[0];
            if (settings && settings._bInitComplete) applyFinancier(); else $table.on('init.dt', applyFinancier);
        }

        if (!config.canDisburse) return;

        // ===== التحديد =====
        function syncSelection() {
            var count = Object.keys(selected).length;
            $('#payoutSelected').prop('disabled', !count).find('b').text(number(count));
            $('#payoutClear').toggleClass('d-none', !count);
            $table.find('.rec-payout__check').each(function () { this.checked = !!selected[$(this).val()]; });
        }
        function decorate() {
            page.table.rows().every(function () {
                var row = this.data(), tr = this.node();
                if (!row || !tr) return;
                var id = row.edit || row.id;
                var name = page.table.cell(tr, 'name:name').node();
                var actions = page.table.cell(tr, 'actions:name').node();
                $(tr).find('.rec-payout__check, .rec-payout__row').remove();
                if (row.disbursement_id) {
                    delete selected[id];
                    if (actions) $(actions).append($('<a class="btn btn-sm p-1 btn-icon text-success rec-payout__row" title="دفعة الصرف" aria-label="دفعة الصرف"><i class="fe fe-check-square"></i></a>')
                        .attr('href', config.batchUrl.replace(/0$/, row.disbursement_id)));
                    return;
                }
                if (name) $(name).prepend($('<input type="checkbox" class="rec-payout__check" aria-label="تحديد للصرف">').val(id));
                if (actions) $(actions).append($('<button type="button" class="btn btn-sm p-1 btn-icon text-success rec-payout__row" title="صرف هذه الحالة" aria-label="صرف هذه الحالة"><i class="fe fe-credit-card"></i></button>').attr('data-id', id));
            });
            $('#payoutSelectAll b').text('(' + number(page.table.page.info().recordsDisplay) + ')');
            syncSelection();
        }
        $table.on('draw.dt', decorate);
        $table.on('change', '.rec-payout__check', function () {
            if (this.checked) selected[this.value] = true; else delete selected[this.value];
            syncSelection();
        });
        $('#payoutSelectPage').on('click', function () {
            $table.find('.rec-payout__check').each(function () { selected[this.value] = true; });
            syncSelection();
        });
        // تحديد كل المطابق للفلتر عبر الصفحات (القابل للصرف فقط)
        $('#payoutSelectAll').on('click', function () {
            var $button = $(this).prop('disabled', true);
            post(config.selectableUrl, $.extend(tableParams(), { mode: 'filter' })).done(function (json) {
                $.each(json.ids, function (index, id) { selected[id] = true; });
                syncSelection();
                if (!json.ids.length) window.alert('لا توجد حالات غير مصروفة في هذا العرض.');
            }).fail(function (xhr) { window.alert(message(xhr)); }).always(function () { $button.prop('disabled', false); });
        });
        $('#payoutClear').on('click', function () { selected = {}; syncSelection(); });

        // ===== المعاينة والتأكيد =====
        var $modal = $('#payoutModal');
        function error(value) { $('#payoutError').toggleClass('d-none', !value).text(value || ''); }
        // يبطل المعاينة الحالية، ومعها أي طلب معاينة لم يصل رده بعد
        function discard() {
            if (previewRequest) previewRequest.abort();
            previewRequest = null;
            preview = null;
            $('#payoutPreview, #payoutFields, #payoutConfirm').addClass('d-none');
            $('#payoutPreview').empty();
        }
        function open(nextMode, nextIds) {
            mode = nextMode;
            ids = nextIds || [];
            discard();
            error('');
            $('#payoutNotes').val('');
            $('#payoutPasteStep, #payoutCheck').toggleClass('d-none', mode !== 'patients');
            $modal.modal('show');
            if (mode !== 'patients') load();
        }
        function load() {
            var data = { mode: mode };
            if (mode === 'ids') data.ids = ids.join(',');
            if (mode === 'filter') $.extend(data, tableParams(), { mode: mode });
            if (mode === 'patients') data.patients = $('#payoutPatients').val();
            var expected = shown;
            discard();
            error('');
            $('#payoutPreview').removeClass('d-none').html('<p class="rec-dialog__text">جارٍ التحضير...</p>');
            previewRequest = post(config.previewUrl, data).done(function (json) {
                preview = json;
                render(json, expected);
            }).fail(function (xhr, status) {
                if (status === 'abort') return;
                $('#payoutPreview').addClass('d-none').empty();
                error(message(xhr));
            });
        }
        function table(head, rows) {
            return '<div class="rec-payout__scroll"><table class="table table-sm rec-payout__table"><thead><tr>' +
                head.map(function (cell) { return '<th>' + cell + '</th>'; }).join('') + '</tr></thead><tbody>' +
                rows.map(function (row) { return '<tr>' + row.map(function (cell) { return '<td>' + cell + '</td>'; }).join('') + '</tr>'; }).join('') +
                '</tbody></table></div>';
        }
        function render(json, expected) {
            var html = '';
            if (mode === 'filter') {
                html += '<p class="rec-dialog__text">الحالات المطابقة للفلتر: <strong>' + number(json.matched) + '</strong>' +
                    ($bar.find('.rec-payout__scope').hasClass('d-none') ? '' : ' (' + text($bar.data('year-label')) + ' فقط)') + '</p>';
                if (expected !== null && expected !== json.matched) {
                    html += '<p class="rec-payout__warn">العدد الظاهر في الجدول ' + number(expected) + '؛ تغيرت البيانات، حدّث الجدول وراجع قبل التأكيد.</p>';
                }
            }
            html += '<p class="rec-payout__sum">سيُصرف لـ <strong>' + number(json.count) + '</strong> حالة بمجموع <strong>' + number(json.total) + '</strong></p>';
            if (json.multiple.length) html += '<p class="rec-payout__warn">هويات لها أكثر من حالة مستحقة (تُصرف كلها): <bdi>' + text(json.multiple.join('، ')) + '</bdi></p>';
            if (json.by_doctor.length) {
                html += table(['الطبيب', 'عدد الحالات', 'المجموع'], json.by_doctor.map(function (row) {
                    return [text(row.doctor), number(row.count), number(row.total)];
                }));
            }
            if (json.cases.length) {
                html += '<details><summary>الحالات (' + number(json.cases.length) + ')</summary>' +
                    table(['المريض', 'الهوية', 'التاريخ', 'الطبيب', 'المبلغ'], json.cases.map(function (row) {
                        return [text(row.name), text(row.patient_ID), text(row.date), text(row.doctor), number(row.amount)];
                    })) + '</details>';
            }
            if (json.excluded.length) {
                html += '<details' + (mode === 'filter' ? '' : ' open') + '><summary>المستبعدة (' + number(json.excluded.length) + ')</summary>' +
                    table(['المريض', 'الهوية', 'السبب'], json.excluded.map(function (row) {
                        return [text(row.name), text(row.patient_ID), text(row.reason)];
                    })) + '</details>';
            }
            if (json.not_found.length) {
                html += '<details open><summary>هويات غير موجودة (' + number(json.not_found.length) + ')</summary><p dir="ltr">' + text(json.not_found.join(', ')) + '</p></details>';
            }
            $('#payoutPreview').removeClass('d-none').html(html);
            $('#payoutFields, #payoutConfirm').toggleClass('d-none', !json.count);
            $('#payoutConfirm').prop('disabled', false);
        }

        $('#payoutSelected').on('click', function () { open('ids', Object.keys(selected)); });
        $('#payoutFilter').on('click', function () { open('filter'); });
        $('#payoutPaste').on('click', function () { open('patients'); });
        $table.on('click', 'button.rec-payout__row', function () { open('ids', [$(this).data('id')]); });
        $('#payoutCheck').on('click', load);
        // تعديل النص الملصق يبطل المعاينة السابقة
        $('#payoutPatients').on('input', discard);
        $('#payoutConfirm').on('click', function () {
            if (!preview || !preview.count) return;
            var $button = $(this).prop('disabled', true);
            var paid = preview.cases.map(function (row) { return row.id; });
            error('');
            post(config.storeUrl, {
                ids: paid.join(','),
                expected_count: preview.count,
                expected_total: preview.total,
                signature: preview.signature,
                paid_on: $('#payoutDate').val(),
                notes: $('#payoutNotes').val()
            }).done(function (batch) {
                paid.forEach(function (id) { delete selected[id]; });
                discard();
                $('#payoutPasteStep, #payoutCheck').addClass('d-none');
                $('#payoutPatients').val('');
                $('#payoutPreview').removeClass('d-none')
                    .html('<p class="rec-payout__sum">سُجلت دفعة الصرف رقم <strong>' + number(batch.id) + '</strong>: ' + number(batch.count) + ' حالة بمجموع <strong>' + number(batch.total) + '</strong></p>')
                    .append($('<a class="rec-btn">فتح الدفعة وكشفها</a>').attr('href', batch.url));
                syncSelection();
                page.reload();
                page.refreshCounts();
            }).fail(function (xhr) {
                $button.prop('disabled', false);
                error(message(xhr));
            });
        });
    });
}(jQuery));
