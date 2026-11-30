/*
 * ملف الإقرار: عمود الجدول، قسمه في نافذة السجل، والإرفاق الاختياري مع «تمت».
 * الإعدادات: RecordsPage.config.consent (partials/consent-assets.blade.php). السيرفر هو الحكم على الصلاحية والنوع والحجم.
 * صفوف الجدول تصل مرمّزة (HTML)، ورد نافذة السجل نص خام.
 */
(function ($) {
    'use strict';

    var page = window.RecordsPage;
    var uploading = {}; // رقم السجل => true أثناء رفع ملفه

    // العمود يُسجل عند تحميل الملف، بنفس شرط partials/consent-th
    page.registerColumn('consent', function (config) {
        if (!config.consent || !config.consent.canView) return null;
        return { data: 'consent', name: 'consent', orderable: false, searchable: false, className: 'text-center', defaultContent: '', render: cell };
    });

    function safe(value) { return RecordsTable.escape(RecordsTable.decode(value)); }

    function cell(data, type, row) {
        if (type !== 'display') return row.consent || '';
        var html = row.consent_url
            ? '<a class="rec-consent__open" href="' + safe(row.consent_url) + '" target="_blank" rel="noopener" title="فتح ملف الإقرار" aria-label="فتح ملف الإقرار"><i class="fe fe-file-text" aria-hidden="true"></i> فتح</a>'
            : '<span class="rec-consent__none">لم يُرفع</span>';
        if (row.consent_upload_url) {
            var label = row.consent_url ? 'استبدال ملف الإقرار' : 'رفع ملف الإقرار';
            var busy = uploading[row.id] ? ' disabled' : '';
            html += '<button type="button" class="rec-consent__upload" title="' + label + '" aria-label="' + label + '"' + busy + '><i class="fe fe-upload" aria-hidden="true"></i></button>';
        }
        return '<span class="rec-consent">' + html + '</span>';
    }

    jQuery(function () {
        var settings = page.config.consent;
        if (!settings) return;

        // ===== الفحص والرفع =====

        function megabytes(bytes) {
            // التقريب للأسفل كي لا يظهر الحد أكبر مما هو
            return (Math.floor(bytes / 1048576 * 10) / 10) + ' ميجابايت';
        }
        function fileProblem(file) {
            var match = /\.([^.]+)$/.exec(file.name);
            if (!match || settings.extensions.indexOf(match[1].toLowerCase()) === -1) {
                return 'نوع الملف غير مسموح. المسموح: PDF أو صورة (JPG وPNG وGIF وWEBP) أو مستند Word.';
            }
            if (!file.size) return 'الملف فارغ.';
            var size = Math.ceil(file.size / 1048576 * 10) / 10 + ' ميجابايت';
            if (file.size > settings.maxBytes) return 'حجم الملف ' + size + '، والحد الأقصى ' + megabytes(settings.maxBytes) + '.';
            if (file.size > settings.serverMaxBytes) {
                return 'حجم الملف ' + size + '، وإعدادات السيرفر الحالية تقبل حتى ' + megabytes(settings.serverMaxBytes) + ' فقط. صغّر الملف أو اطلب من مسؤول النظام رفع الحد.';
            }
            return '';
        }

        function failure(xhr, status) {
            if (status === 'abort') return 'أُلغي رفع الملف.';
            var tooLarge = 'رفض السيرفر الملف لأن حجمه أكبر من الحد المسموح (' + megabytes(settings.serverMaxBytes) + ').';
            // PHP قد يسقط الطلب كله ويطبع تحذيره قبل الرد، فيصل بحالة 200 ونص غير مقروء
            if (xhr.status === 413 || /POST Content-Length/i.test(xhr.responseText || '')) return tooLarge;
            var json = xhr.responseJSON || {};
            if (xhr.status === 422 && json.errors) return $.map(json.errors, function (messages) { return messages[0]; }).join(' ');
            if (xhr.status === 403) {
                // رسائل السيرفر العربية أدق؛ رسالة الإطار الإنجليزية تُستبدل
                return /[\u0600-\u06FF]/.test(json.message || '') ? json.message : 'ليست لديك صلاحية رفع ملف الإقرار لهذه الحالة.';
            }
            if (xhr.status === 404) return 'السجل غير موجود، حدّث الصفحة.';
            if (xhr.status === 401 || xhr.status === 419) return 'انتهت صلاحية الجلسة. حدّث الصفحة وسجّل الدخول ثم أعد الرفع.';
            if (xhr.status === 0) return 'انقطع الاتصال أثناء الرفع. تحقق من الشبكة، وقد يكون الملف أكبر مما يقبله السيرفر.';
            if (status === 'parsererror') return 'لم يؤكد السيرفر رفع الملف. حدّث الجدول للتأكد، وقد يكون الملف أكبر من الحد المسموح.';
            return 'تعذر رفع الملف، حاول مرة أخرى.';
        }

        // يرجع {promise, abort}؛ الوعد يُرفض برسالة عربية جاهزة للعرض
        function send(id, url, file, onProgress) {
            var deferred = $.Deferred();
            var problem = uploading[id] ? 'يوجد رفع جارٍ لملف هذه الحالة، انتظر حتى ينتهي.' : fileProblem(file);
            if (problem) {
                deferred.reject(problem);
                return { promise: deferred.promise(), abort: $.noop };
            }
            uploading[id] = true;
            var data = new FormData();
            data.append('consent', file);
            var request = $.ajax({
                url: url, method: 'POST', data: data, processData: false, contentType: false, dataType: 'json',
                headers: { 'X-CSRF-TOKEN': page.config.csrf },
                xhr: function () {
                    var xhr = $.ajaxSettings.xhr();
                    if (xhr.upload && onProgress) {
                        xhr.upload.addEventListener('progress', function (event) {
                            if (event.lengthComputable) onProgress(Math.round(event.loaded / event.total * 100));
                        });
                    }
                    return xhr;
                }
            });
            request.done(function (response) {
                delete uploading[id];
                if (response && response.record_id) deferred.resolve(response);
                else deferred.reject(failure(request, 'parsererror'));
            }).fail(function (xhr, status) {
                delete uploading[id];
                deferred.reject(failure(xhr, status));
            });
            return { promise: deferred.promise(), abort: function () { request.abort(); } };
        }

        // إشعار يبقى أثناء الرفع، وإشعار الخطأ يبقى حتى يغلقه المستخدم
        function notice() {
            var $box = $('#rec-toasts');
            if (!$box.length) $box = $('<div id="rec-toasts" class="rec-toasts" role="status" aria-live="polite"></div>').appendTo('body');
            var $text = $('<span></span>');
            var $close = $('<button type="button" class="rec-move__close" aria-label="إغلاق الإشعار"><i class="fe fe-x"></i></button>').hide();
            var $notice = $('<div class="rec-toast rec-consent-notice"></div>').append($text, $close).appendTo($box);
            function remove() { $notice.fadeOut(200, function () { $notice.remove(); }); }
            $close.on('click', remove);
            return {
                progress: function (message) { $text.text(message); },
                success: function (message) {
                    $notice.addClass('rec-toast--ok');
                    $text.text(message);
                    setTimeout(remove, 4000);
                },
                error: function (message) {
                    $notice.addClass('rec-toast--error').attr('role', 'alert');
                    $text.text(message);
                    $close.show();
                }
            };
        }

        // رفع خارج النوافذ: التقدم والنتيجة في إشعار
        function uploadWithNotice(id, url, file, subject, failurePrefix, failureSuffix) {
            var info = notice();
            info.progress('جاري رفع ' + subject + '…');
            var upload = send(id, url, file, function (percent) { info.progress('جاري رفع ' + subject + '… ' + percent + '%'); });
            upload.promise.then(function () {
                info.success('تم رفع ' + subject);
                page.reload();
            }, function (reason) {
                info.error((failurePrefix || 'لم يُرفع ' + subject + ': ') + reason + (failureSuffix || ''));
                page.reload();
            });
            return upload;
        }

        $(window).on('beforeunload.consent', function () {
            if (!$.isEmptyObject(uploading)) return 'ملف الإقرار ما زال يُرفع.';
        });

        // ===== من الجدول =====

        var $picker = $('<input type="file" class="d-none" id="consentTableFile" tabindex="-1" aria-hidden="true">')
            .attr('accept', '.' + settings.extensions.join(',.')).appendTo('body');
        var target = null;

        $(document).on('click', '.rec-consent__upload', function () {
            var row = page.table.row($(this).closest('tr')).data();
            if (!row || !row.consent_upload_url || uploading[row.id]) return;
            target = { id: row.id, url: RecordsTable.decode(row.consent_upload_url), replacing: !!row.consent_url, name: RecordsTable.decode(row.name) };
            $picker.val('').trigger('click');
        });
        $picker.on('change', function () {
            var file = this.files && this.files[0];
            var row = target;
            target = null;
            if (!file || !row) return;
            var problem = fileProblem(file);
            if (problem) {
                notice().error(problem);
                return;
            }
            if (row.replacing && !confirm('سيحل «' + file.name + '» محل ملف الإقرار الحالي للمريض «' + row.name + '»، ولا يمكن استرجاع الملف السابق. متابعة؟')) return;
            var $button = $('#records-table tbody tr').filter(function () {
                var data = page.table.row(this).data();
                return data && data.id === row.id;
            }).find('.rec-consent__upload').prop('disabled', true);
            uploadWithNotice(row.id, row.url, file, 'ملف إقرار «' + row.name + '»').promise.always(function () { $button.prop('disabled', false); });
        });

        // ===== نافذة السجل =====

        var form = null; // {mode, id, uploadUrl, hasFile} للنافذة المفتوحة

        function formMessage(message, kind) {
            $('#consentFormMessage').text(message || '').attr('class', 'rec-consent-box__message' + (kind ? ' is-' + kind : ''));
        }
        function formCurrent(url, name) {
            $('#consentFormStatus').text(url ? 'مرفوع' + (name ? ': ' + name : '') : 'لم يُرفع');
            $('#consentFormOpen').toggle(!!url).attr('href', url || null);
        }
        function formHint() {
            var hint = 'PDF أو صورة أو مستند Word. يُرفع الملف بعد حفظ السجل.';
            if (form.mode !== 'create') {
                // من لا يرى العمود لا يعرف إن كان للحالة ملف سابق
                var first = form.hasFile ? 'اختيار ملف جديد يستبدل الحالي. '
                    : (settings.canView ? 'PDF أو صورة أو مستند Word. ' : 'إن كان للحالة ملف سابق فسيُستبدل. ');
                hint = first + 'يُرفع الملف فور اختياره دون انتظار حفظ التعديلات.';
            }
            $('#consentFormHint').text(hint);
        }

        page.on('form:filled', function (payload) {
            var record = payload.record || {};
            var creating = payload.mode === 'create';
            // «consent» نص لمن يحق له المشاهدة، و null لغيره
            var viewable = !creating && !!record.consent;
            var uploadUrl = creating ? null : record.consent_upload_url;
            var uploadable = creating ? settings.canUpload : !!uploadUrl;

            form = { mode: payload.mode, id: record.id || null, uploadUrl: uploadUrl, hasFile: !!record.consent_url };
            formMessage('');
            $('#consentFormFile').val('').prop('disabled', !!(form.id && uploading[form.id]));
            if (form.id && uploading[form.id]) formMessage('جاري رفع ملف هذه الحالة…');
            $('#consentFormCurrent').toggle(viewable);
            if (viewable) formCurrent(record.consent_url, record.consent_name);
            $('#consentFormUpload').toggle(uploadable);
            if (uploadable) formHint();
            $('#consentField').toggle(viewable || uploadable);
        });

        $(document).on('change', '#consentFormFile', function () {
            var input = this;
            var file = input.files && input.files[0];
            var current = form;
            formMessage('');
            if (!file || !current) return;
            var problem = fileProblem(file);
            if (problem) {
                input.value = '';
                formMessage(problem, 'error');
                return;
            }
            if (current.mode === 'create') {
                formMessage('سيُرفع «' + file.name + '» بعد حفظ السجل.');
                return;
            }
            if (!current.uploadUrl || (current.hasFile && !confirm('سيحل «' + file.name + '» محل ملف الإقرار الحالي، ولا يمكن استرجاع الملف السابق. متابعة؟'))) {
                input.value = '';
                return;
            }
            input.disabled = true;
            formMessage('جاري رفع الملف…');
            // إن أُغلقت النافذة أو فُتحت لحالة أخرى قبل انتهاء الرفع تظهر النتيجة في إشعار
            function visible() { return form === current && $('#editRecord').hasClass('show'); }
            send(current.id, current.uploadUrl, file, function (percent) {
                if (visible()) formMessage('جاري رفع الملف… ' + percent + '%');
            }).promise.then(function (response) {
                page.reload();
                if (form && form.id === current.id) {
                    form.hasFile = true;
                    input.disabled = false;
                    input.value = '';
                    if (response.consent_url) {
                        $('#consentFormCurrent').show();
                        formCurrent(response.consent_url, response.consent_name);
                    }
                    formHint();
                    formMessage('تم رفع ملف الإقرار.', 'ok');
                }
                if (!visible()) notice().success('تم رفع ملف الإقرار');
            }, function (reason) {
                if (form && form.id === current.id) {
                    input.disabled = false;
                    input.value = '';
                    formMessage(reason, 'error');
                }
                if (!visible()) notice().error('لم يُرفع ملف الإقرار: ' + reason);
            });
        });

        // سجل جديد: الملف يُلتقط مع طلب الحفظ نفسه، فلا يذهب لسجل آخر إن أُعيد فتح النافذة قبل وصول الرد
        var pending = {};
        // prefilter لا ajaxSend: معالج النجاح هنا يجب أن يسبق success الذي يرفع record:saved
        $.ajaxPrefilter(function (options, original, request) {
            if (!form || form.mode !== 'create' || !settings.canUpload) return;
            if (!page.config.form || options.url !== page.config.form.urls.store || String(options.type).toUpperCase() !== 'POST') return;
            var input = document.getElementById('consentFormFile');
            var file = input && input.files && input.files[0];
            if (!file) return;
            request.done(function (response) {
                if (response && response.record_id) pending[response.record_id] = file;
            });
        });
        page.on('record:saved', function (response) {
            var id = response && response.record_id;
            var file = id && pending[id];
            if (!file) return;
            delete pending[id];
            uploadWithNotice(id, page.url(settings.storeUrl, id), file, 'ملف الإقرار',
                'أُضيف السجل، لكن لم يُرفع ملف الإقرار: ', ' ارفعه من عمود «الإقرار» أو من «تعديل».');
        });

        // ===== مع «تمت» =====

        var $done = $('#doneModal');
        var $doneFile = $('#consentDoneFile');
        var doneUpload = null;

        function doneMessage(message, kind) {
            $('#consentDoneMessage').text(message || '').attr('class', 'rec-consent-box__message' + (kind ? ' is-' + kind : ''));
        }
        function doneClearButton() { $('#consentDoneClear').toggle(!!$doneFile.val() && !$doneFile.prop('disabled')); }

        $done.on('show.bs.modal', function (event) {
            if (event.target !== this) return;
            var info = $done.data('rec') || {};
            var row = info.row || {};
            $doneFile.val('').prop('disabled', false);
            doneMessage('');
            doneClearButton();
            $('#consentDone').toggle(!!row.consent_upload_url);
            $('#consentDoneCurrent').toggle(!!row.consent_url);
            $('#consentDoneOpen').attr('href', row.consent_url ? RecordsTable.decode(row.consent_url) : null);
        });
        $done.on('hidden.bs.modal', function (event) {
            if (event.target !== this) return;
            // إغلاق النافذة أثناء الرفع يلغيه (ولا تُحدد «تمت»)
            if (doneUpload) doneUpload.abort();
        });
        $doneFile.on('change', function () {
            var file = this.files && this.files[0];
            var problem = file ? fileProblem(file) : '';
            doneMessage(problem, problem ? 'error' : '');
            // خطأ سابق من زر التأكيد لا يبقى بعد تغيير الملف
            $('#doneModalError').addClass('d-none').text('');
            doneClearButton();
        });
        $('#consentDoneClear').on('click', function () {
            $doneFile.val('').trigger('change').trigger('focus');
        });

        // «تمت» لا تُرسل إلا بعد رفع الملف المختار؛ بلا ملف تمضي مباشرة
        page.on('done:before', function (payload) {
            var input = $doneFile[0];
            var file = input && input.files && input.files[0];
            var url = payload.row && payload.row.consent_upload_url;
            if (!file || !url) return;
            var problem = fileProblem(file);
            if (problem) {
                doneMessage('');
                return $.Deferred().reject(problem + ' أزل الملف للتأكيد بدونه.').promise();
            }
            $doneFile.prop('disabled', true);
            doneClearButton();
            doneMessage('جاري رفع الملف…');
            var upload = send(payload.id, RecordsTable.decode(url), file, function (percent) { doneMessage('جاري رفع الملف… ' + percent + '%'); });
            doneUpload = upload;
            return upload.promise.then(function (response) {
                doneUpload = null;
                // إعادة المحاولة بعد فشل «تمت» لا ترفع الملف مرة ثانية
                $doneFile.val('').prop('disabled', false);
                doneMessage('تم رفع ملف الإقرار.', 'ok');
                if (response.consent_url) {
                    payload.row.consent_url = response.consent_url;
                    $('#consentDoneCurrent').show();
                    $('#consentDoneOpen').attr('href', response.consent_url);
                }
                page.reload();
            }, function (reason) {
                doneUpload = null;
                $doneFile.prop('disabled', false);
                doneMessage('');
                doneClearButton();
                if (!$done.hasClass('show')) {
                    notice().error('لم يكتمل رفع ملف الإقرار ولم تُحدد «تمت»: ' + reason);
                    page.reload();
                }
                return $.Deferred().reject(reason + ' يمكنك إزالة الملف والتأكيد بدونه.').promise();
            });
        });
    });
}(jQuery));
