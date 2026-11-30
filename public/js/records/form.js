/* نافذة إضافة/تعديل السجل. الإعدادات: RecordsPage.config.form (partials/form-assets.blade.php) */
jQuery(function ($) {
    'use strict';

    var page = window.RecordsPage;
    var config = page.config;
    var urls = config.form.urls;
    var genericError = 'هنالك خطأ في إدخال الداتا يرجى التحقق منها.';

    $.validator.messages.required = 'هذا الحقل مطلوب';
    $('#editForm').validate({
        ignore: ':hidden, :disabled',
        rules: {
            name: {
                required: true,
                maxlength: 255
            }
        },
        messages: {
            name: 'يرجى إدخال اسم المريض'
        }
    });

    var record = {
        id: '', done: '', date: '', name: '', financier_number: '', address: '', displacement_address: '',
        displacement_status: '', income_status: '', family_burden: '', distributed: '', branch_id: '',
        eligible: '', branch_notes: '', management_status: '', management_notes: '', age: '', patient_ID: '',
        phone_number1: '', phone_number2: '', operation: '', doctor: '', amount: '', doctor_share: '',
        anesthesia: '', anesthesiologists_share: '', bed: '', private: '', notes: '', notes_2: '',
        user_name: '', user_id: '', user: ''
    };

    // البحث داخل نموذج التعديل فقط (معرفات مثل file تتكرر في باقي الصفحة)
    function field(key) {
        return $('#editForm').find('#' + key);
    }

    // ما يُرسل: حقول النموذج الموجودة وغير المعطلة فقط، كي لا يمسح السيرفر ما لم يظهر للمستخدم
    function formData() {
        var data = {};
        $.each(record, function (key) {
            var input = field(key);
            if (!input.length || input.is(':disabled')) return;
            data[key] = key === 'done' ? (input.is(':checked') ? 1 : 0) : input.val();
        });
        return data;
    }

    function empty(value) { return value === null || value === undefined; }
    function yesNo(value) { return empty(value) ? '' : (value ? '1' : '0'); }

    // تعبئة النموذج من رد السيرفر (إضافة أو تعديل)
    function fill(response) {
        $.each(record, function (key) { record[key] = response[key]; });
        record.distributed = yesNo(response.distributed);
        record.eligible = yesNo(response.eligible);
        $.each(['branch_id', 'branch_notes', 'management_status', 'management_notes'], function (_, key) {
            if (empty(response[key])) record[key] = '';
        });
        $.each(record, function (key, value) {
            var input = field(key);
            if (input.length) {
                input.val(value);
            }
            if (key === 'done') {
                field('done').prop('checked', value == 1).val('');
            }
        });
    }

    function showModal(mode, response) {
        var editing = mode === 'edit';
        $('#addRecord').remove();
        $('#update').remove();
        $('#alerts').hide();
        $('#recordFormTitle').text(editing ? 'تعديل السجل' : 'إضافة سجل جديد');
        $('#btns_form').append(editing
            ? '<button type="button" id="update" class="btn rec-btn rec-btn--primary"><i class="fe fe-check"></i> حفظ التعديلات</button>'
            : '<button type="button" id="addRecord" class="btn rec-btn rec-btn--primary"><i class="fe fe-plus"></i> إضافة السجل</button>');
        $('.editForm').css('display', editing ? 'block' : 'none'); // حقول لا تظهر عند الإضافة
        page.run('form:filled', { mode: mode, record: response });
        $('#editRecord').modal('show');
    }

    function load(url, mode) {
        $.ajax({
            url: url,
            method: 'GET',
            success: function (response) {
                fill(response);
                showModal(mode, response);
            },
            error: function (xhr, status, error) {
                console.error('AJAX error:', status, error);
                alert('هنالك خطأ في الإتصال بالسيرفر.');
            }
        });
    }

    // رسالة السيرفر (مثل قواعد الانتقال) إن وُجدت
    function serverMessage(xhr) {
        var errors = xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors;
        return errors ? $.map(errors, function (messages) { return messages[0]; }).join('\n') : genericError;
    }

    function save(method, url, successMessage) {
        if (!$('#editForm').validate().form()) {
            $('#alerts').text('يرجى تصحيح الأخطاء في النموذج قبل المتابعة.').slideDown();
            return;
        }
        $('#alerts').slideUp();
        $.ajax({
            url: url,
            method: method,
            headers: { 'X-CSRF-TOKEN': config.csrf },
            data: formData(),
            success: function (response) {
                $('#editRecord').modal('hide');
                page.reload();
                alert(successMessage);
                page.run('record:saved', response);
            },
            error: function (xhr, status, error) {
                console.error('AJAX error:', status, error);
                alert(serverMessage(xhr));
            }
        });
    }

    $(document).on('click', '.edit_row', function () {
        load(page.url(urls.edit, $(this).data('id')), 'edit');
    });
    $(document).on('click', '#createNew', function () {
        load(urls.create, 'create');
    });
    $(document).on('click', '#update', function () {
        save('PUT', page.url(urls.update, record.id), 'تم التعديل بنجاح');
    });
    $(document).on('click', '#addRecord', function () {
        save('POST', urls.store, 'تم إضافة سجل جديد بنجاح');
    });

    $('#amount').on('input', function () {
        var amount = $(this).val();
        $('#doctor_share').val((amount * 0.4).toFixed(2));
        $('#private').val((amount * 0.05).toFixed(2));
    });
});
