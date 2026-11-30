/* نموذج الممول: الرقم المقترح، والتنبيه قبل الحفظ برقم مستخدم (خطة 1.5) */
jQuery(function ($) {
    'use strict';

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
    $suggest.on('click', function () { $input.val($(this).data('number')); check(); });
    $input.closest('form').on('submit', function (event) {
        if (confirmText && !window.confirm(confirmText + '\nهل تريد الحفظ؟')) event.preventDefault();
    });
    check();
});
