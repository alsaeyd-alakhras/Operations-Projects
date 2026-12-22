/*
 * ملف الخروج: عمود الجدول، قسمه في نافذة السجل، والإرفاق الاختياري مع «تمت».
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

    // زر «الملفات»: عدد المرفوع من ثلاثة، ويحمرّ لحالة منفذة بلا ملف خروج؛ التفاصيل في نافذة صغيرة
    function cell(data, type, row) {
        var count = Number(row.files_count || 0);
        if (type !== 'display') return count + '/3';
        if (!row.files_url) return '<span class="rec-consent__none">' + count + '/3</span>';
        var missing = !row.has_exit_file && Number(row.done) === 1;
        return '<button type="button" class="rec-files-btn' + (missing ? ' is-missing' : '') + '" title="عرض ملفات الحالة" aria-label="عرض ملفات الحالة"><i class="fe fe-paperclip" aria-hidden="true"></i> ' + count + '/3</button>';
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
                return /[\u0600-\u06FF]/.test(json.message || '') ? json.message : 'ليست لديك صلاحية رفع ملف الخروج لهذه الحالة.';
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
            if (!$.isEmptyObject(uploading)) return 'الملف ما زال يُرفع.';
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
            if (!current.uploadUrl || (current.hasFile && !confirm('سيحل «' + file.name + '» محل ملف الخروج الحالي، ولا يمكن استرجاع الملف السابق. متابعة؟'))) {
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
                    formMessage('تم رفع ملف الخروج.', 'ok');
                }
                if (!visible()) notice().success('تم رفع ملف الخروج');
            }, function (reason) {
                if (form && form.id === current.id) {
                    input.disabled = false;
                    input.value = '';
                    formMessage(reason, 'error');
                }
                if (!visible()) notice().error('لم يُرفع ملف الخروج: ' + reason);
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
            uploadWithNotice(id, page.url(settings.storeUrl, id), file, 'ملف الخروج',
                'أُضيف السجل، لكن لم يُرفع ملف الخروج: ', ' ارفعه من عمود «الملفات» أو من «تعديل».');
        });

        // ===== نافذة الملفات الصغيرة =====

        var $files = $('#filesModal');
        var filesRow = null; // الصف المفتوح: {id, name, url}

        function filesError(message) { $('#filesModalError').text(message || '').toggleClass('d-none', !message); }

        function renderFiles(json) {
            var $list = $('#filesModalList').empty();
            $.each(json.files || [], function (i, file) {
                var $item = $('<div class="rec-files__item"></div>');
                var $title = $('<div class="rec-files__title"></div>').append($('<span></span>').text(file.label));
                $title.append($('<small></small>').text(file.required ? 'إلزامي عند «تمت»' : 'اختياري'));
                $item.append($title);
                var meta = file.uploaded
                    ? (file.name || '') + ' — رفعه ' + (file.by || 'غير معروف') + (file.at ? ' في ' + file.at : '')
                    : 'لم يُرفع';
                $item.append($('<p class="rec-files__meta"></p>').text(meta));
                var $actions = $('<div class="rec-files__actions"></div>');
                if (file.url) {
                    $actions.append($('<a class="rec-consent__open" target="_blank" rel="noopener"></a>').attr('href', file.url)
                        .append('<i class="fe fe-external-link" aria-hidden="true"></i> فتح'));
                }
                if (file.upload_url) {
                    var $input = $('<input type="file" class="rec-consent-input rec-files__input">')
                        .attr('accept', '.' + settings.extensions.join(',.'))
                        .attr('aria-label', (file.uploaded ? 'استبدال ' : 'رفع ') + file.label)
                        .data('url', file.upload_url).data('replacing', file.uploaded).data('label', file.label);
                    $actions.append($input);
                }
                $item.append($actions).append('<p class="rec-files__msg" role="status"></p>');
                $list.append($item);
            });
            var $done = $('#filesModalDone');
            if (json.done && json.done_by) $done.removeClass('d-none').text('أكّد «تمت العملية»: ' + json.done_by + (json.done_at ? ' في ' + json.done_at : ''));
            else $done.addClass('d-none').text('');
        }

        function loadFiles() {
            filesError('');
            return $.getJSON(filesRow.url).done(renderFiles).fail(function (xhr) {
                filesError(xhr.status === 403 ? 'ليست لديك صلاحية عرض ملفات هذه الحالة.' : 'تعذر تحميل الملفات، حاول مرة أخرى.');
            });
        }

        $(document).on('click', '.rec-files-btn', function () {
            var row = page.table.row($(this).closest('tr')).data();
            if (!row || !row.files_url) return;
            filesRow = { id: row.id, name: RecordsTable.decode(row.name), url: RecordsTable.decode(row.files_url) };
            $('#filesModalName').text(filesRow.name);
            $('#filesModalList').empty();
            $('#filesModalDone').addClass('d-none');
            loadFiles();
            $files.modal('show');
        });

        $files.on('change', '.rec-files__input', function () {
            var $input = $(this);
            var file = this.files && this.files[0];
            var $msg = $input.closest('.rec-files__item').find('.rec-files__msg').removeClass('is-error').text('');
            if (!file || !filesRow) return;
            var problem = fileProblem(file);
            if (problem) { $input.val(''); $msg.addClass('is-error').text(problem); return; }
            if ($input.data('replacing') && !confirm('سيحل «' + file.name + '» محل ' + $input.data('label') + ' الحالي، ولا يمكن استرجاع الملف السابق. متابعة؟')) { $input.val(''); return; }
            var current = filesRow;
            $input.prop('disabled', true);
            $msg.text('جاري الرفع…');
            send(current.id, RecordsTable.decode($input.data('url')), file, function (percent) { $msg.text('جاري الرفع… ' + percent + '%'); })
                .promise.then(function () {
                    page.reload();
                    if (filesRow === current) loadFiles();
                }, function (reason) {
                    $input.prop('disabled', false).val('');
                    $msg.addClass('is-error').text(reason);
                });
        });

        // ===== مع «تمت»: ملف الخروج إلزامي، والهوية وأخرى اختياريان =====

        var $done = $('#doneModal');
        var DONE_INPUTS = [
            { type: 'exit', $input: $('#consentDoneFile'), label: 'ملف الخروج' },
            { type: 'identity', $input: $('#consentDoneIdentity'), label: 'ملف الهوية' },
            { type: 'other', $input: $('#consentDoneOther'), label: 'ملف «أخرى»' }
        ];
        var $doneFile = $('#consentDoneFile');
        var doneUpload = null;

        function doneMessage(message, kind) {
            $('#consentDoneMessage').text(message || '').attr('class', 'rec-consent-box__message' + (kind ? ' is-' + kind : ''));
        }
        function doneClearButton() { $('#consentDoneClear').toggle(!!$doneFile.val() && !$doneFile.prop('disabled')); }
        function doneInputs(disabled) { $.each(DONE_INPUTS, function (i, item) { item.$input.prop('disabled', disabled); }); }
        function chosen(item) { var input = item.$input[0]; return input && input.files && input.files[0]; }

        $done.on('show.bs.modal', function (event) {
            if (event.target !== this) return;
            var info = $done.data('rec') || {};
            var row = info.row || {};
            $.each(DONE_INPUTS, function (i, item) { item.$input.val('').prop('disabled', false); });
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
        $done.on('change', 'input[type=file]', function () {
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

        // يرفع الملفات المختارة واحداً بعد آخر؛ يرجع وعداً يُرفض برسالة عربية عند أول فشل
        function uploadChosen(payload, items, index) {
            if (index >= items.length) return $.Deferred().resolve().promise();
            var item = items[index];
            var url = settings.fileUrl ? settings.fileUrl.replace(':id', payload.id).replace(':type', item.type) : RecordsTable.decode(payload.row.consent_upload_url);
            var upload = send(payload.id, url, chosen(item), function (percent) { doneMessage('جاري رفع ' + item.label + '… ' + percent + '%'); });
            doneUpload = upload;
            return upload.promise.then(function (response) {
                doneUpload = null;
                // إعادة المحاولة بعد فشل «تمت» لا ترفع الملف مرة ثانية
                item.$input.val('');
                if (item.type === 'exit') {
                    payload.row.has_exit_file = true;
                    if (response.consent_url) {
                        payload.row.consent_url = response.consent_url;
                        $('#consentDoneCurrent').show();
                        $('#consentDoneOpen').attr('href', response.consent_url);
                    }
                }
                return uploadChosen(payload, items, index + 1);
            }, function (reason) {
                doneUpload = null;
                return $.Deferred().reject(item.label + ': ' + reason).promise();
            });
        }

        // «تمت» لا تُرسل إلا بعد ملف الخروج (مرفوع سابقاً أو مختار الآن) ورفع كل المختار
        page.on('done:before', function (payload) {
            var items = $.grep(DONE_INPUTS, function (item) { return !!chosen(item); });
            var hasExit = !!payload.row.has_exit_file || !!chosen(DONE_INPUTS[0]);
            if (!hasExit) {
                doneMessage('');
                return $.Deferred().reject('ملف الخروج إلزامي: اختر ملف الخروج قبل تحديد «تمت العملية».').promise();
            }
            for (var i = 0; i < items.length; i++) {
                var problem = fileProblem(chosen(items[i]));
                if (problem) {
                    doneMessage('');
                    return $.Deferred().reject(items[i].label + ': ' + problem).promise();
                }
            }
            if (!items.length) return;
            doneInputs(true);
            doneClearButton();
            doneMessage('جاري رفع الملفات…');
            return uploadChosen(payload, items, 0).then(function () {
                doneInputs(false);
                doneMessage('تم رفع الملفات.', 'ok');
                page.reload();
            }, function (reason) {
                doneInputs(false);
                doneMessage('');
                doneClearButton();
                page.reload();
                if (!$done.hasClass('show')) {
                    notice().error('لم يكتمل رفع الملفات ولم تُحدد «تمت»: ' + reason);
                }
                return $.Deferred().reject(reason).promise();
            });
        });
    });
}(jQuery));
