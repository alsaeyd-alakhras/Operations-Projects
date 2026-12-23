/* نموذج الممول: الرقم المقترح، والتنبيه قبل الحفظ برقم مستخدم (خطة 1.5) */
jQuery(function ($) {
    'use strict';

    // أسماء الملفات المختارة داخل منطقة الرفع
    $('.fin-file__input').on('change', function () {
        var $box = $(this).closest('.fin-file'), $name = $box.find('strong');
        var names = $.map(this.files, function (file) { return file.name; });
        $box.toggleClass('has-file', names.length > 0);
        $name.text(names.length ? names.join('، ') : $name.data('empty'));
    }).on('dragenter dragover', function () { $(this).closest('.fin-file').addClass('is-over'); })
      .on('dragleave drop', function () { $(this).closest('.fin-file').removeClass('is-over'); });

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
        request = $.getJSON(url, { number: number, except: except, type: $('input[name="type"]:checked').val() || 'external' }).done(function (json) {
            var unchanged = original !== '' && number === original;
            if (!unchanged && number && json.exists) {
                show('هذا الرقم مستخدم لممول آخر.', true);
            } else if (!unchanged && number && json.records_count > 0) {
                confirmText = 'الرقم ' + number + ' مستخدم في ' + json.records_count + ' حالة بلا ممول. سترتبط بهذا الممول.';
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

/*
 * نوع الممول: قائمة تخصيصات قسم الصحة تُبحث من السيرفر أثناء الكتابة (أحدث 100).
 * الاسم والمبلغ يعبّآن عند اختيار المستخدم فقط، ويبقيان قابلين للتعديل.
 */
function initAllocation() {
    'use strict';
    var $ = window.jQuery;
    var $section = $('#fin-allocation');
    if (!$section.length) return;
    var $box = $('#fin-allocation-box'), $select = $('#allocation');
    var $state = $('#fin-allocation-state'), $name = $('#name'), $amount = $('#amount_ils'), $number = $('#financier_number');
    var $numberGroup = $('#fin-number-group'), $budgetGroup = $('#fin-alloc-number');
    var url = $section.data('url');
    var exists = !!$section.data('exists'), linked = !!$section.data('linked'), wanted = String($section.attr('data-old') || '');
    var ready = false, original = null;

    // ممول جديد: يبدّل الرقم المقترح بحسب النوع ما دام المستخدم لم يكتب رقماً آخر
    function suggestForType(type) {
        if (exists || $number.prop('readonly')) return;
        var ext = String($numberGroup.data('suggest-external')), assoc = String($numberGroup.data('suggest-association'));
        var current = $.trim($number.val());
        if (current === '' || current === ext || current === assoc) {
            $number.val(type === 'association' ? assoc : ext).trigger('change');
        }
    }

    function message(text, danger) { $state.text(text || '').toggleClass('fin-note--danger', !!danger); }

    function money(item) { return Number(item.amount_ils).toLocaleString('en-US', { maximumFractionDigits: 2 }) + ' ش'; }
    // رقم الموازنة يتكرر بين السنوات، فيُعرض معه تاريخ التخصيص
    function budget(item) { return 'موازنة ' + item.budget_number + ' · ' + (item.date || item.year); }
    function label(item) { return item.organization_name + ' — ' + budget(item) + ' — ' + money(item); }
    function blocked(item) {
        if (item.ambiguous) return 'أكثر من مؤسسة لنفس الرقم';
        return item.linked_to ? 'مربوط بالممول: ' + item.linked_to : '';
    }
    function option(item) { return { id: item.key, text: label(item), item: item, disabled: !!blocked(item) }; }

    // سطران لكل تخصيص: المؤسسة، ثم رقم الموازنة وتاريخه والمبلغ
    function row(data) {
        var item = data.item;
        if (!item) return data.text;
        var $row = $('<div class="fin-alloc">');
        $('<strong>').text(item.organization_name).appendTo($row);
        $('<small>').text(budget(item) + ' · ' + money(item)).appendTo($row);
        if (blocked(item)) $('<em>').text(blocked(item)).appendTo($row);
        return $row;
    }

    function showNumber(item) {
        $('#fin-alloc-number-value').val(item ? item.budget_number : '');
        $('#fin-alloc-number-year').text(item ? 'سنة التخصيص ' + item.year : '');
    }

    function apply(item) {
        $name.val(item.organization_name);
        $amount.val(item.amount_ils);
        showNumber(item);
        message('تعبّى الاسم والمبلغ ورقم التخصيص من التخصيص المختار' +
            '، ويمكنك تعديل الاسم والمبلغ.' + (item.rate_estimated ? ' تنبيه: لبعض البنود سعر صرف غير مسجل فحُسب على 3.6.' : ''));
    }

    function build() {
        if (ready) return;
        ready = true;
        $select.select2({
            theme: 'bootstrap4',
            dir: 'rtl',
            width: '100%',
            dropdownParent: $select.parent(),
            placeholder: 'اضغط وابحث باسم المؤسسة أو رقم الموازنة',
            templateResult: row,
            ajax: {
                url: url,
                dataType: 'json',
                delay: 350,
                data: function (params) { return { q: $.trim(params.term || '') }; },
                transport: function (params, success, failure) {
                    var request = $.ajax(params);
                    request.then(function (response) {
                        message('');
                        success(response);
                    }, function (xhr) {
                        if (xhr.statusText === 'abort') return;
                        message((xhr.responseJSON && xhr.responseJSON.message) || 'تعذر تحميل التخصيصات.', true);
                        failure();
                    });
                    return request;
                },
                processResults: function (response) {
                    var results = $.map(response.allocations, option);
                    if (response.truncated) {
                        results.push({ id: 'more', disabled: true, text: 'تظهر أحدث ' + results.length + ' فقط، اكتب اسم المؤسسة أو رقم الموازنة للتضييق' });
                    }
                    return { results: results };
                }
            },
            language: {
                noResults: function () { return 'لا توجد نتائج'; },
                searching: function () { return 'جارٍ البحث...'; },
                errorLoading: function () { return 'تعذر تحميل التخصيصات'; }
            }
        });
        if (wanted) preselect(wanted);
        wanted = '';
    }

    // بعد خطأ في الحفظ: يعيد الاختيار السابق دون تغيير الاسم والمبلغ اللذين كتبهما المستخدم
    function preselect(key) {
        $.getJSON(url, { key: key }).done(function (response) {
            var item = response.allocations[0];
            if (!item || blocked(item) || $select.val()) return;
            $select.append(new Option(label(item), item.key, true, true)).trigger('change');
            showNumber(item);
        });
    }

    function toggle(show) {
        if (linked) {
            // ممول مربوط: التبديل يخفي التخصيص ويفصله عند الحفظ، والرجوع يعيده بلا فقد شيء
            $('#fin-linked-info').prop('hidden', !show);
            $('#fin-detach-note').prop('hidden', show);
            $budgetGroup.prop('hidden', !show);
            return;
        }
        $box.prop('hidden', !show);
        $select.prop('disabled', !show);
        // رقم الممول عادي وله ترقيمه المقترح حسب النوع، ورقم التخصيص حقل آخر يأتي من التخصيص المختار
        $budgetGroup.prop('hidden', !show && !linked);
        suggestForType(show ? 'association' : 'external');
        if (show) {
            original = original || { name: $name.val(), amount: $amount.val() };
            build();
        } else if (original) {
            if ($select.val()) {
                $name.val(original.name);
                $amount.val(original.amount);
                $select.val(null).trigger('change');
                showNumber(null);
            }
            message('');
            original = null;
        }
    }

    $select.on('select2:select', function (event) { apply(event.params.data.item); });
    $('input[name="type"]').on('change', function () { toggle(this.value === 'association'); });
    // ممول مربوط: تخصيصه لا يتغير، والزر يعيد تعبئة الاسم والمبلغ منه
    function refresh(button, fill) {
        var key = String($section.attr('data-current') || '');
        $box.prop('hidden', false).children('.row').prop('hidden', true);
        message('جارٍ التحميل...');
        $.getJSON(url, { key: key }).done(function (response) {
            var item = response.allocations[0];
            if (!item || item.ambiguous) {
                message(item ? blocked(item) : 'التخصيص غير موجود في برنامج التخصيصات.', true);
                return;
            }
            $select.empty().append(new Option(label(item), item.key, true, true)).prop('disabled', false);
            $(button).prop('hidden', true);
            if (fill) apply(item);
            else message('');
        }).fail(function (xhr) {
            message((xhr.responseJSON && xhr.responseJSON.message) || 'تعذر تحميل التخصيصات.', true);
        });
    }

    $('#fin-allocation-refresh').on('click', function () { refresh(this, true); });
    if (linked) {
        if (wanted) refresh($('#fin-allocation-refresh')[0], false);
    } else if ($('input[name="type"]:checked').val() === 'association') {
        toggle(true);
    }
}
