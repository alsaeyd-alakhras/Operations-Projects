/* نموذج الممول: الرقم المقترح، والتنبيه قبل الحفظ برقم مستخدم (خطة 1.5) */
jQuery(function ($) {
    'use strict';

    initAllocation();

    var $check = $('#fin-number-check');
    if (!$check.length) return;
    var $input = $('#financier_number'), $note = $check.find('.fin-note'), $suggest = $check.find('.fin-suggest');
    var url = $check.data('url'), except = $check.data('except') || '', original = String($check.attr('data-original') || '');
    var timer, request, confirmText = '';

    function show(message, danger) {
        $note.text(message || '').prop('hidden', !message).toggleClass('fin-note--danger', !!danger);
    }

    function check() {
        var number = $.trim($input.val());
        if (request) request.abort();
        confirmText = '';
        // رقم ممول الجمعية الجديد يأتي من التخصيص فلا يُفحص هنا
        if ($('input[name="type"]:checked').val() === 'association' && !$('#fin-allocation').data('exists')) {
            show('');
            $suggest.prop('hidden', true);
            return;
        }
        request = $.getJSON(url, { number: number, except: except }).done(function (json) {
            var unchanged = original !== '' && number === original;
            if (!unchanged && number && json.exists) {
                show('هذا الرقم مستخدم لممول آخر.', true);
            } else if (!unchanged && number && json.records_count > 0) {
                confirmText = 'الرقم ' + number + ' مستخدم في ' + json.records_count + ' حالة بلا ممول. سترتبط بهذا الممول، ولن يمكن تغيير رقمه بعد الحفظ.';
                show(confirmText);
            } else {
                show('');
            }
            var offer = json.suggested && String(json.suggested) !== number && !unchanged;
            $suggest.prop('hidden', !offer).data('number', json.suggested).text('استخدم الرقم المقترح: ' + json.suggested);
        });
    }

    $input.on('input change', function () {
        confirmText = '';
        clearTimeout(timer);
        timer = setTimeout(check, 300);
    });
    $input.on('blur', function () { clearTimeout(timer); check(); });
    $('input[name="type"]').on('change', check);
    $suggest.on('click', function () { $input.val($(this).data('number')); check(); });
    $input.closest('form').on('submit', function (event) {
        if (confirmText && !window.confirm(confirmText + '\nهل تريد الحفظ؟')) event.preventDefault();
    });
    check();
});

/* نوع الممول: قائمة تخصيصات قسم الصحة تُحمّل من السيرفر عند اختيار «من الجمعية» */
function initAllocation() {
    'use strict';
    var $ = window.jQuery;
    var $section = $('#fin-allocation');
    if (!$section.length) return;
    var $box = $('#fin-allocation-box'), $select = $('#allocation');
    var $state = $('#fin-allocation-state'), $name = $('#name'), $amount = $('#amount_ils'), $number = $('#financier_number');
    var exists = !!$section.data('exists'), linked = !!$section.data('linked'), wanted = String($section.attr('data-old') || '');
    var numberLocked = $number.is('[readonly]');
    var items = null, byKey = {}, loading = false, original = null;

    function message(text, danger) { $state.text(text || '').toggleClass('fin-note--danger', !!danger); }

    function money(item) { return Number(item.amount_ils).toLocaleString('en-US', { maximumFractionDigits: 2 }) + ' ش'; }
    function budget(item) { return 'موازنة ' + item.budget_number + ' لسنة ' + item.year; }
    function blocked(item) {
        if (item.ambiguous) return 'أكثر من مؤسسة لنفس الرقم';
        return item.linked_to ? 'مربوط بالممول: ' + item.linked_to : '';
    }
    function normalize(text) {
        return String(text).toLowerCase().replace(/[أإآ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي')
            .replace(/[٠-٩]/g, function (digit) { return digit.charCodeAt(0) - 1632; });
    }

    // سطران لكل تخصيص: المؤسسة، ثم رقم الموازنة والمبلغ
    function row(option) {
        var item = byKey[option.id];
        if (!item) return option.text;
        var $row = $('<div class="fin-alloc">');
        $('<strong>').text(item.organization_name).appendTo($row);
        $('<small>').text(budget(item) + ' · ' + money(item)).appendTo($row);
        if (blocked(item)) $('<em>').text(blocked(item)).appendTo($row);
        return $row;
    }

    function build() {
        $.each(items, function (_, item) {
            byKey[item.key] = item;
            $select.append($('<option>').val(item.key)
                .text(item.organization_name + ' — ' + budget(item) + ' — ' + money(item))
                .prop('disabled', !!blocked(item)));
        });
        $select.select2({
            theme: 'bootstrap4',
            dir: 'rtl',
            width: '100%',
            dropdownParent: $select.parent(),
            placeholder: 'اضغط وابحث باسم المؤسسة أو رقم الموازنة',
            templateResult: row,
            matcher: function (params, data) {
                var item = byKey[data.id], term = normalize($.trim(params.term || ''));
                if (!term) return data;
                return item && normalize(item.organization_name + ' ' + item.budget_number + ' ' + item.year).indexOf(term) !== -1 ? data : null;
            },
            language: { noResults: function () { return 'لا توجد نتائج'; } }
        });
        $select.val(wanted).trigger('change.select2');
    }

    function restore() {
        if (!original) return;
        $name.val(original.name);
        $amount.val(original.amount);
        $number.val(original.number);
    }

    function apply() {
        var key = $select.val();
        var item = $.grep(items || [], function (entry) { return entry.key === key; })[0];
        message('');
        if (!item) return restore();
        $name.val(item.organization_name);
        $amount.val(item.amount_ils);
        if (!exists) $number.val(item.financier_number);
        message((exists ? 'تعبّى الاسم والمبلغ من التخصيص.' : 'تعبّى الاسم ورقم الممول والمبلغ من التخصيص.') +
            (item.rate_estimated ? ' تنبيه: لبعض البنود سعر صرف غير مسجل فحُسب على 3.6.' : ''));
    }

    function load() {
        if (items || loading) return;
        loading = true;
        message('جارٍ تحميل التخصيصات...');
        $.getJSON($section.data('url')).done(function (response) {
            items = response.allocations;
            message(items.length ? '' : 'لا توجد تخصيصات لقسم الصحة في برنامج التخصيصات.');
            build();
            if (wanted) apply();
            wanted = '';
        }).fail(function (xhr) {
            message((xhr.responseJSON && xhr.responseJSON.message) || 'تعذر تحميل التخصيصات.', true);
        }).always(function () { loading = false; });
    }

    function toggle(show) {
        $box.prop('hidden', !show);
        $select.prop('disabled', !show);
        if (show) {
            original = original || { name: $name.val(), amount: $amount.val(), number: $number.val() };
            $name.add($amount).add($number).prop('readonly', true);
            load();
            if (items) apply();
        } else if (original) {
            $name.add($amount).prop('readonly', false);
            $number.prop('readonly', numberLocked);
            restore();
            original = null;
        }
    }

    $select.on('change', apply);
    $('input[name="type"]').on('change', function () { toggle(this.value === 'association'); });
    $('#fin-allocation-refresh').on('click', function () {
        $(this).prop('hidden', true);
        toggle(true);
    });
    if (linked) {
        if (wanted) $('#fin-allocation-refresh').trigger('click');
    } else if ($('input[name="type"]:checked').val() === 'association') {
        toggle(true);
    }
}
