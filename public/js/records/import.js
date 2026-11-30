/* صفحة استيراد الإكسيل (records/import): فحص حجم الملف قبل رفعه، اختيار المؤسسة، ومنع الإرسال مرتين. */
jQuery(function ($) {
    'use strict';
    var $upload = $('#importUploadForm');
    var $confirm = $('#importConfirmForm');

    /* الزر المضغوط يتعطل ويعرض نص الانتظار */
    function busy($form) {
        var $button = $form.find('button[data-busy]');
        $button.data('label', $button.html()).prop('disabled', true).text($button.data('busy'));
        $form.data('sent', true);
    }

    // الرجوع بزر المتصفح يعيد الصفحة من الذاكرة بأزرارها معطلة
    $(window).on('pageshow', function (event) {
        if (!event.originalEvent.persisted) return;
        $('button[data-busy]').each(function () {
            var $button = $(this);
            if ($button.data('label')) $button.html($button.data('label')).prop('disabled', false);
            $button.closest('form').data('sent', false);
        });
    });

    function fileError(message) {
        $('#importFileError').text(message).prop('hidden', !message);
    }

    $('#importFile').on('change', function () {
        var file = this.files && this.files[0];
        var message = '';
        if (file && !/\.xlsx$/i.test(file.name)) {
            message = 'الملف يجب أن يكون بصيغة xlsx';
        } else if (file && file.size > $upload.data('max-kb') * 1024) {
            message = 'حجم الملف أكبر من ' + ($upload.data('max-kb') / 1024) + ' ميغابايت';
        }
        fileError(message);
        if (message) this.value = '';
    });

    $upload.on('submit', function (event) {
        if ($upload.data('sent')) { event.preventDefault(); return; }
        busy($upload);
    });

    if (!$confirm.length) return;

    var $select = $('#financier_number');
    if ($.fn.select2) {
        $select.select2({
            theme: 'bootstrap4',
            dir: 'rtl',
            width: '100%',
            dropdownParent: $select.parent(),
            language: { noResults: function () { return 'لا توجد مؤسسة بهذا الاسم أو الرقم'; } }
        });
    }

    $confirm.on('change', 'input[name="organisation_mode"]', function () {
        var mode = this.value;
        $confirm.find('.imp-org').each(function () {
            var active = $(this).data('mode') === mode;
            $(this).prop('hidden', !active).find('input, select').prop('disabled', !active);
        });
    });

    /* تغيير رقم المؤسسة الجديدة يلغي تأكيد الرقم السابق */
    $('#organisation_number').on('input', function () {
        $confirm.find('input[name="organisation_confirmed"]').prop('checked', false);
    });

    $confirm.on('submit', function (event) {
        if ($confirm.data('sent')) { event.preventDefault(); return; }
        $confirm.find('.imp-error--client').remove();
        var $missing = $confirm.find('.imp-org:not([hidden])').find('select, input[type="text"]').filter(function () {
            return !$.trim($(this).val());
        });
        if ($missing.length) {
            event.preventDefault();
            var $field = $missing.first();
            var message = $field.is('select') ? 'اختر المؤسسة التي رشحت هذه الحالات' : 'أكمل بيانات المؤسسة الجديدة';
            $('<p class="imp-error imp-error--client" role="alert"></p>').text(message).appendTo($field.parent());
            $field.parent()[0].scrollIntoView({ block: 'center' });
            if ($field.hasClass('select2-hidden-accessible')) $field.select2('open');
            else $field.trigger('focus');
            return;
        }
        busy($confirm);
    });
});
