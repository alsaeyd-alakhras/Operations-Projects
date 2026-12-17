/*
 * إجراءات الانتقال بين الصفحات: زر «تمت» وإلغاؤه، «إغلاق الحالة»، سبب الرفض (طلبه وعرضه)، إشعار «انتقلت إلى (الصفحة)».
 *
 * «تمت»: زر الصف يفتح #doneModal؛ عند التأكيد يُرفع RecordsPage.run('done:before', {id, row})
 * ولا يُرسل الطلب إلا بعد نجاح الوعد (رفض الوعد بنص يعرضه في النافذة ويبقيها مفتوحة).
 * الإلغاء لا يرفع الحدث. بيانات الصف متاحة قبل show.bs.modal عبر $('#doneModal').data('rec') = {id, row, mode}.
 */
jQuery(function ($) {
    'use strict';

    var page = window.RecordsPage;
    var config = page.config;
    var urls = config.urls;
    var text = RecordsTable.decode;

    function rowOf(element) { return page.table.row($(element).closest('tr')).data(); }

    function serverMessage(xhr, fallback) {
        var errors = xhr && xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors;
        if (errors) return $.map(errors, function (messages) { return messages[0]; }).join(' ');
        if (xhr && xhr.status === 403) return 'ليست لديك صلاحية لهذا الإجراء.';
        if (xhr && xhr.status === 404) return 'السجل غير موجود، حدّث الصفحة.';
        return fallback;
    }

    function refresh() {
        page.reload();
        page.refreshCounts();
    }

    // ===== إشعار «انتقلت إلى (الصفحة)» =====
    // summary = RecordWorkflow::saveSummary؛ undo (اختياري) زر «تراجع». يرجع false إن لم يتغير مكان الحالة.
    page.notifyMoved = function (summary, undo) {
        if (!summary || !summary.moved) return false;
        var $box = $('#rec-toasts');
        if (!$box.length) $box = $('<div id="rec-toasts" class="rec-toasts" role="status" aria-live="polite"></div>').appendTo('body');
        var $notice = $('<div class="rec-toast rec-move"></div>').append($('<span></span>').text('انتقلت إلى (' + summary.stage_label + ')'));
        function remove() { $notice.fadeOut(200, function () { $notice.remove(); }); }
        if (summary.stage !== 'archived' || config.can.viewArchive) {
            $('<a class="rec-move__action">عرض</a>').attr('href', summary.stage_url + '?focus=' + encodeURIComponent(summary.record_id)).appendTo($notice);
        }
        if (undo) {
            $('<button type="button" class="rec-move__action">تراجع</button>').on('click', function () { $notice.remove(); undo(); }).appendTo($notice);
        }
        $('<button type="button" class="rec-move__close" aria-label="إغلاق الإشعار"><i class="fe fe-x"></i></button>').on('click', remove).appendTo($notice);
        $notice.appendTo($box);
        // يبقى ما دام المؤشر أو التركيز عليه
        var timer;
        function schedule() { clearTimeout(timer); timer = setTimeout(remove, 9000); }
        $notice.on('mouseenter focusin', function () { clearTimeout(timer); }).on('mouseleave focusout', schedule);
        schedule();
        return true;
    };

    // حفظ النموذج (form.js يعيد تحميل الجدول بنفسه)
    page.on('record:saved', function (summary) {
        page.notifyMoved(summary);
        page.refreshCounts();
    });

    $(document).on('click', '#refreshData', function () { page.refreshCounts(); });

    // زر الاستيراد في ذيل النموذج يفتح نافذة موجودة في صفحة «جديد» فقط
    if (config.page !== 'index') $('#import_excel_btn').remove();

    // ===== «تمت» وإلغاؤها =====
    var $done = $('#doneModal');
    var pending = null;

    function doneError(message) { $('#doneModalError').text(message || '').toggleClass('d-none', !message); }

    function unmark(id) {
        return $.ajax({ url: page.url(urls.unmarkDone, id), method: 'DELETE', dataType: 'json', headers: { 'X-CSRF-TOKEN': config.csrf } });
    }

    function afterDone(response, mode, id) {
        refresh();
        var undo = mode === 'mark' ? function () {
            unmark(id)
                .done(function (res) { refresh(); page.notifyMoved(res); })
                .fail(function (xhr) { RecordsTable.toast(serverMessage(xhr, 'تعذر إلغاء «تمت».'), 'error'); });
        } : null;
        if (!page.notifyMoved(response, undo)) RecordsTable.toast(response.message || 'تم الحفظ');
    }

    function openDone(row, mode) {
        var marking = mode === 'mark';
        pending = { id: row.id, row: row, mode: mode, busy: false };
        $done.data('rec', { id: row.id, row: row, mode: mode });
        $('#doneModalTitle').text(marking ? 'تأكيد تنفيذ العملية' : 'إلغاء «تمت العملية»');
        $('#doneModalText').text(marking ? 'ستنتقل الحالة إلى صفحة «تم التنفيذ».' : 'سترجع الحالة إلى صفحتها حسب رد المكتب وقرار الإدارة.');
        $('#doneModalName').text(text(row.name));
        $('#doneModalOperation').text(text(row.operation));
        $done.find('.rec-done-operation').toggle(!!row.operation);
        $done.find('.rec-done-extra').toggle(marking);
        $('#doneModalConfirm').text(marking ? 'تمت العملية' : 'إلغاء «تمت»').prop('disabled', false);
        doneError('');
        $done.modal('show');
    }

    function submitDone() {
        var current = pending;
        if (!current || current.busy) return;
        current.busy = true;
        var $button = $('#doneModalConfirm').prop('disabled', true);
        doneError('');

        function release(message) {
            current.busy = false;
            if (pending !== current) return;
            $button.prop('disabled', false);
            doneError(message);
        }

        function send() {
            // أُغلقت النافذة أثناء الانتظار: لا ننفذ
            if (pending !== current) return;
            var request = current.mode === 'mark'
                ? $.ajax({ url: page.url(urls.markDone, current.id), method: 'POST', dataType: 'json', headers: { 'X-CSRF-TOKEN': config.csrf } })
                : unmark(current.id);
            request.done(function (response) {
                $done.modal('hide');
                afterDone(response, current.mode, current.id);
            }).fail(function (xhr) {
                var message = serverMessage(xhr, 'تعذر حفظ حالة «تمت».');
                release(message);
                // أُغلقت النافذة قبل وصول الرد
                if (pending !== current) RecordsTable.toast(message, 'error');
                // الحالة تغيرت من مكان آخر: نحدّث الجدول ليظهر وضعها الحالي
                if (xhr.status === 422 || xhr.status === 404) refresh();
            });
        }

        var before = current.mode === 'mark' ? page.run('done:before', { id: current.id, row: current.row }) : $.when();
        before.then(send, function (reason) {
            release(typeof reason === 'string' && reason ? reason : serverMessage(reason, 'تعذرت المتابعة، لم تُحدد «تمت».'));
        });
    }

    $(document).on('click', '.rec-done-btn', function () {
        var row = rowOf(this);
        if (row) openDone(row, $(this).data('action'));
    });
    // زر معطل بسبب حالة السجل: السبب يظهر بالضغط أيضاً (لا مؤشر على الشاشات اللمسية)
    $(document).on('click', '.rec-done.is-blocked', function () {
        RecordsTable.toast($(this).attr('data-reason'), 'error');
    });
    $('#doneModalConfirm').on('click', submitDone);
    $done.on('hidden.bs.modal', function () { pending = null; });

    // ===== إغلاق الحالة =====
    var $close = $('#closeModal');
    var closing = null;

    function closeError(message) { $('#closeError').text(message || '').toggleClass('d-none', !message); }

    $(document).on('click', '.rec-close-btn', function () {
        var $button = $(this);
        if ($button.hasClass('is-blocked')) {
            RecordsTable.toast($button.attr('data-reason'), 'error');
            return;
        }
        var row = rowOf(this);
        if (!row) return;
        closing = { id: $button.data('id'), busy: false };
        $('#closeModalName').text(text(row.name));
        $('#closeForm')[0].reset();
        $('#closeReason, #closeNotes').removeAttr('aria-invalid');
        $('#closeNotesRequired').addClass('d-none');
        $('#closeSubmit').prop('disabled', false);
        closeError('');
        $close.modal('show');
    });
    $('#closeNotes').on('input', function () { closeError(''); });
    $('#closeReason').on('change', function () {
        closeError('');
        $('#closeReason, #closeNotes').removeAttr('aria-invalid');
        $('#closeNotesRequired').toggleClass('d-none', this.value !== 'other');
    });
    $('#closeForm').on('submit', function (event) {
        event.preventDefault();
        var current = closing;
        if (!current || current.busy) return;
        var reason = $('#closeReason').val(), notes = $.trim($('#closeNotes').val());
        $('#closeReason, #closeNotes').removeAttr('aria-invalid');
        if (!reason || (reason === 'other' && !notes)) {
            closeError(reason ? 'اكتب ملاحظة توضح السبب' : 'سبب الإغلاق مطلوب');
            $(reason ? '#closeNotes' : '#closeReason').attr('aria-invalid', 'true').trigger('focus');
            return;
        }
        current.busy = true;
        $('#closeSubmit').prop('disabled', true);
        closeError('');
        $.ajax({
            url: urls.archivedRow, method: 'POST', dataType: 'json', headers: { 'X-CSRF-TOKEN': config.csrf },
            data: { id: current.id, type: 'archived', reason: reason, notes: notes }
        }).done(function (response) {
            $close.modal('hide');
            refresh();
            if (!page.notifyMoved(response)) RecordsTable.toast('تم إغلاق الحالة');
        }).fail(function (xhr) {
            var message = serverMessage(xhr, 'تعذر إغلاق الحالة.');
            current.busy = false;
            // أُغلقت النافذة قبل وصول الرد
            if (closing !== current) { RecordsTable.toast(message, 'error'); return; }
            $('#closeSubmit').prop('disabled', false);
            closeError(message);
            if (xhr.status === 422 || xhr.status === 404) refresh();
        });
    });
    $close.on('shown.bs.modal', function () { $('#closeReason').trigger('focus'); });
    $close.on('hidden.bs.modal', function () { closing = null; });

    // ===== سبب رفض الإدارة (من الجدول) =====
    var $reject = $('#rejectModal');
    var rejection = null;

    page.confirmRejection = function (row) {
        if (rejection) rejection.reject();
        rejection = $.Deferred();
        $('#rejectModalName').text(text(row.name));
        $('#rejectReason').val(text(row.management_notes)).removeAttr('aria-invalid');
        $('#rejectError').addClass('d-none');
        $reject.modal('show');
        return rejection.promise();
    };
    $('#rejectForm').on('submit', function (event) {
        event.preventDefault();
        var reason = $.trim($('#rejectReason').val());
        if (!reason) {
            $('#rejectError').removeClass('d-none');
            $('#rejectReason').attr('aria-invalid', 'true').trigger('focus');
            return;
        }
        var deferred = rejection;
        rejection = null;
        $reject.modal('hide');
        if (deferred) deferred.resolve(reason);
    });
    $reject.on('shown.bs.modal', function () { $('#rejectReason').trigger('focus'); });
    // الإغلاق بدون تأكيد يرجع القائمة إلى قيمتها السابقة
    $reject.on('hidden.bs.modal', function () {
        if (!rejection) return;
        var deferred = rejection;
        rejection = null;
        deferred.reject();
    });

    // ===== عرض سبب الرفض =====
    $(document).on('click', '.rec-reason-btn', function () {
        var row = rowOf(this);
        if (!row || !row.rejection) return;
        var info = row.rejection;
        $('#reasonModalName').text(text(row.name));
        $('#reasonModalBy').text(text(info.by));
        $('#reasonModalText').text(info.hidden ? 'سبب الرفض غير متاح لحسابك.' : (text(info.reason) || 'لم يُذكر سبب.'));
        $('#reasonModal').modal('show');
    });
});
