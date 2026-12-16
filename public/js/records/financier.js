/*
 * تغيير ممول الحالة من صف الجدول: قائمة بالممولين الموجودين، ونافذة لإضافة ممول جديد ثم تحديده.
 * الحفظ عبر records.update بحقل financier_number وحده؛ المسارات من RecordsPage.config.form.urls.
 */
jQuery(function ($) {
    'use strict';

    var page = window.RecordsPage;
    var config = page.config;
    var settings = config.financier;
    var urls = config.form && config.form.urls;
    if (!settings || !urls) return;

    var decode = RecordsTable.decode;
    var list = null;          // الممولون، تُجلب مرة وتُعاد بعد أي حفظ قد يضيف ممولاً
    var $pop = null;
    var target = null;        // {id, name, number} للحالة المفتوحة
    var saving = false;

    function firstError(xhr) {
        var errors = xhr && xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors;
        if (errors) return $.map(errors, function (messages) { return messages; }).join('، ');
        if (xhr && xhr.status === 403) return 'ليست لديك صلاحية لهذا الإجراء.';
        if (xhr && xhr.status === 404) return 'السجل غير موجود، حدّث الصفحة.';
        return 'تعذر الحفظ، حاول مرة أخرى.';
    }

    // توحيد البحث: أرقام عربية وحروف متشابهة
    function searchable(text) {
        return String(text || '').toLowerCase()
            .replace(/[٠-٩]/g, function (digit) { return digit.charCodeAt(0) - 0x660; })
            .replace(/[أإآ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي');
    }

    function closePop() {
        if (!$pop) return;
        var $current = $pop;
        $pop = null;
        var $select = $current.find('select');
        if ($select.data('select2')) $select.select2('destroy');
        $current.remove();
    }

    function save(record, number) {
        if (saving || number === record.number) return;
        saving = true;
        $.ajax({
            url: page.url(urls.update, record.id), method: 'PUT', dataType: 'json',
            headers: { 'X-CSRF-TOKEN': config.csrf }, data: { financier_number: number }
        }).done(function (response) {
            page.reload();
            RecordsTable.toast('تم تغيير ممول «' + record.name + '»');
            page.run('record:saved', response);
        }).fail(function (xhr) {
            // السجل غير المكتمل يرفضه التحقق بحقول أخرى: تُكمل من نافذة التعديل
            RecordsTable.toast('لم يتغير ممول «' + record.name + '»: ' + firstError(xhr), 'error');
        }).always(function () { saving = false; });
    }

    function optionLabel(item) {
        return (item.name ? item.name + ' — ' : '') + 'رقم ' + page.financierNumber(item.number) + (item.archived ? ' (مؤرشف)' : '');
    }

    function fill(record) {
        var $select = $pop.find('select').empty().append(new Option('', ''));
        var known = false;
        $.each(list, function (_, item) {
            if (item.number === record.number) known = true;
            $select.append(new Option(optionLabel(item), item.number));
        });
        if (record.number && !known) $select.append(new Option('رقم ' + page.financierNumber(record.number) + ' (غير مسجل في الممولين)', record.number));
        $select.val(record.number).prop('disabled', false);
        $select.select2({
            theme: 'bootstrap4', dir: 'rtl', width: '100%', placeholder: 'ابحث باسم الممول أو رقمه', dropdownParent: $pop,
            language: { noResults: function () { return 'لا يوجد ممول مطابق'; } },
            matcher: function (params, data) {
                var term = searchable($.trim(params.term || ''));
                if (!term) return data;
                if (data.id === '') return null;
                // بالمعروض أو بالرقم المخزّن (سنة + رقم الموازنة)
                return searchable(data.text + ' ' + data.id).indexOf(term) !== -1 ? data : null;
            }
        });
        $select.on('select2:select', function (event) {
            var number = String(event.params.data.id);
            closePop();
            if (number) save(record, number);
        });
        $select.select2('open');
    }

    function place(button) {
        var r = button.getBoundingClientRect(), w = $pop.outerWidth(), h = $pop.outerHeight();
        var left = Math.max(8, Math.min(window.innerWidth - w - 8, r.left + r.width / 2 - w / 2));
        // مساحة لقائمة الخيارات تحت الحقل
        var top = Math.max(8, Math.min(r.bottom + 6, window.innerHeight - h - 270));
        $pop.css({ left: left, top: top });
    }

    function open(button, record) {
        closePop();
        target = record;
        $pop = $('<div class="rec-fin-pop" dir="rtl" role="dialog" aria-label="تغيير الممول"></div>')
            .append($('<div class="rec-fin-pop__head"></div>')
                .append($('<b></b>').text(record.name))
                .append('<button type="button" class="rec-fin-pop__close" aria-label="إغلاق"><i class="fe fe-x"></i></button>'))
            .append($('<select aria-label="الممول" disabled></select>').append(new Option('جاري التحميل...', '')));
        if (settings.canAdd) $pop.append('<button type="button" class="rec-link rec-fin-pop__new"><i class="fe fe-plus"></i> ممول جديد</button>');
        $pop.appendTo('body');
        place(button);

        if (list) { fill(record); return; }
        var $current = $pop;
        $.getJSON(urls.organisations).done(function (response) {
            list = response.organisations || [];
            if ($pop === $current) fill(record);
        }).fail(function (xhr) {
            if ($pop !== $current) return;
            closePop();
            RecordsTable.toast(firstError(xhr), 'error');
        });
    }

    $(document)
        .on('click', '.rec-fin-change', function () {
            var row = page.table.row($(this).closest('tr')).data();
            if (!row) return;
            open(this, { id: row.id, name: decode(row.name), number: $.trim(decode(row.financier_number)) });
        })
        .on('click', '.rec-fin-pop__close', closePop)
        // mousedown: select2 يحذف عناصر قائمته قبل وصول click
        .on('mousedown', function (event) {
            if ($pop && !$(event.target).closest('.rec-fin-pop, .rec-fin-change').length) closePop();
        })
        .on('keydown', function (event) { if (event.key === 'Escape') closePop(); });

    // الصف تغير مكانه. حاوية التمرير يبنيها DataTables بعد تحميل ملف اللغة
    $('#records-table').on('init.dt', function () { $(this).closest('.dt-layout-table').on('scroll', closePop); });
    $('#records-table').on('preXhr.dt', closePop);

    // قد يضيف حفظ النموذج ممولاً
    page.on('record:saved', function () { list = null; });

    // ===== إضافة ممول جديد =====
    var $modal = $('#finAddModal');
    if (!$modal.length) return;
    var confirmedNumber = null;
    var numberTimer = null;
    var sequence = 0;
    var adding = false;

    function message(text, kind) {
        $('#finAddMessage').text(text || '').attr('class', 'rec-org-add__message' + (kind ? ' is-' + kind : '')).prop('hidden', !text);
    }
    function resetButton() { $('#finAddSave').text('إضافة وتحديد').prop('disabled', false); }
    function numberValue() {
        return $.trim($('#finAddNumber').val()).replace(/[٠-٩]/g, function (digit) { return digit.charCodeAt(0) - 0x660; });
    }

    // رقم فارغ: يُملأ المقترح. رقم مكتوب: تنبيه إن كان لممول أو في سجلات بلا ممول
    function checkNumber() {
        var number = numberValue(), mine = ++sequence;
        if (number !== '' && !/^\d{1,12}$/.test(number)) { message('رقم الممول أرقام فقط', 'error'); return; }
        $.getJSON(urls.checkNumber, number === '' ? {} : { number: number }).done(function (response) {
            if (mine !== sequence) return;
            if (number === '') {
                if (numberValue() === '') { $('#finAddNumber').val(response.suggested); message('الرقم المقترح ' + response.suggested); }
            } else if (response.exists) {
                message('الرقم مستخدم للممول' + (response.name ? ' «' + response.name + '»' : '') + '. اختره من القائمة أو اكتب رقماً آخر (المقترح ' + response.suggested + ')', 'error');
            } else if (response.records_count) {
                message(response.warning + '. الرقم المقترح: ' + response.suggested, 'warning');
            } else {
                message('الرقم متاح');
            }
        });
    }

    $(document).on('click', '.rec-fin-pop__new', function () {
        var typed = $.trim($pop.find('.select2-search__field').val() || '');
        var record = target;
        closePop();
        confirmedNumber = null;
        $('#finAddCase').text(record.name);
        $('#finAddName').val(typed);
        $('#finAddNumber').val('');
        message('');
        resetButton();
        $modal.data('record', record).modal('show');
        checkNumber();
    });
    $modal.on('shown.bs.modal', function () { $('#finAddName').trigger('focus'); });
    $('#finAddNumber').on('input', function () {
        confirmedNumber = null;
        resetButton();
        message('');
        clearTimeout(numberTimer);
        sequence++;
        if (this.value !== '') numberTimer = setTimeout(checkNumber, 400);
    });

    $('#finAddForm').on('submit', function (event) {
        event.preventDefault();
        if (adding) return;
        var record = $modal.data('record');
        var name = $.trim($('#finAddName').val()), number = numberValue();
        if (!name) { message('اكتب اسم الممول', 'error'); $('#finAddName').trigger('focus'); return; }
        if (!/^\d{1,12}$/.test(number)) { message('اكتب رقم الممول (أرقام فقط)', 'error'); $('#finAddNumber').trigger('focus'); return; }
        adding = true;
        $('#finAddSave').prop('disabled', true);
        $.ajax({
            url: urls.storeOrganisation, method: 'POST', dataType: 'json', headers: { 'X-CSRF-TOKEN': config.csrf },
            data: { name: name, financier_number: number, confirmed: confirmedNumber === number ? 1 : 0 }
        }).done(function (response) {
            list = null;
            page.run('financiers:changed');
            $modal.modal('hide');
            save(record, String(response.organisation.number));
        }).fail(function (xhr) {
            var data = xhr.responseJSON || {};
            if (data.needs_confirmation) {
                confirmedNumber = number;
                message(data.message, 'warning');
                $('#finAddSave').text('نعم، استخدم الرقم ' + number);
            } else {
                message(firstError(xhr), 'error');
            }
        }).always(function () {
            adding = false;
            $('#finAddSave').prop('disabled', false);
        });
    });
});
