/*
 * نافذة إضافة/تعديل السجل. الإعدادات: RecordsPage.config.form (partials/form-assets.blade.php).
 * قواعد الفحص هنا تطابق App\Support\RecordRules وRecordFormController، والسيرفر هو الحكم.
 */
jQuery(function ($) {
    'use strict';

    var page = window.RecordsPage;
    var config = page.config;
    var settings = config.form;
    var urls = settings.urls;
    var $modal = $('#editRecord');
    var $form = $('#editForm');
    var $alerts = $('#alerts');
    var $confirm = $('#duplicateConfirm');
    var $picker = $('#org_picker');

    var record = {
        id: '', done: '', date: '', name: '', financier_number: '', address: '', displacement_address: '',
        displacement_status: '', income_status: '', family_burden: '', distributed: '', branch_id: '',
        eligible: '', branch_notes: '', management_status: '', management_notes: '', age: '', patient_ID: '',
        phone_number1: '', phone_number2: '', operation: '', doctor: '', amount: '', doctor_share: '',
        anesthesia: '', anesthesiologists_share: '', bed: '', private: '', notes: '', notes_2: '',
        nomination_source: '', user_name: '', user_id: '', user: ''
    };

    /* السجل القديم: قواعد اليوم، وعلى ما تغير فقط */
    var LEGACY_REQUIRED = ['name', 'date', 'patient_ID', 'phone_number1', 'operation', 'doctor', 'amount'];
    var MONEY = ['amount', 'doctor_share', 'anesthesiologists_share', 'bed', 'private'];
    var DUPLICATE_COLUMNS = [
        ['date', 'التاريخ'], ['name', 'الاسم'], ['operation', 'العملية'], ['doctor', 'الطبيب'],
        ['stage_label', 'الصفحة'], ['branch_name', 'الفرع']
    ];
    var text = {
        required: 'هذا الحقل مطلوب',
        number: 'أدخل رقماً صحيحاً',
        patientId: 'رقم الهوية 9 أرقام',
        phone: 'رقم الجوال 10 أرقام تبدأ بـ05',
        age: 'العمر رقم بين 0 و150',
        reason: 'سبب الرفض مطلوب',
        chooseOrganisation: 'اختر المؤسسة من القائمة أو أضفها',
        finishOrganisation: 'أكمل إضافة المؤسسة أو ألغها',
        branchChange: 'تغيير الفرع يمسح رد المكتب السابق',
        branchLocked: 'لا يمكن تغيير الفرع بعد قرار الإدارة',
        fix: 'يرجى تصحيح الحقول المظللة.',
        generic: 'هنالك خطأ في إدخال الداتا يرجى التحقق منها.'
    };

    // حالة النافذة المفتوحة؛ session يزيد مع كل فتح أو إغلاق فتُهمل ردود الطلبات القديمة
    var state = { session: 0, mode: 'create', original: {}, kept: {}, workflow: {} };
    var loading = false;

    // البحث داخل نموذج التعديل فقط (معرفات مثل file تتكرر في باقي الصفحة)
    // حقول المبالغ الموجودة في النموذج (حقل «خاص» غائب ما دام مخفياً)
    function moneyKeys() { return MONEY.filter(function (key) { return field(key).length; }); }
    function field(key) {
        return $form.find('#' + key);
    }
    function group(input) { return input.closest('.form-group'); }
    function empty(value) { return value === null || value === undefined; }
    function yesNo(value) { return empty(value) ? '' : (value ? '1' : '0'); }
    function val(key) {
        var value = field(key).val();
        return empty(value) ? '' : $.trim(String(value));
    }
    function squish(value) { return $.trim(String(value || '').replace(/[\s ]+/g, ' ')); }
    function latinDigits(value) {
        return String(value)
            .replace(/[٠-٩]/g, function (d) { return d.charCodeAt(0) - 0x0660; })
            .replace(/[۰-۹]/g, function (d) { return d.charCodeAt(0) - 0x06F0; })
            .replace(/٫/g, '.');
    }
    /* نفس App\Support\ArabicText::normalize */
    function normalize(value) {
        return squish(String(value || '')
            .replace(/[ً-ٰٟـ‎‏]/g, '')
            .replace(/[أإآٱ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي')).toLowerCase();
    }
    /* نفس App\Models\Doctor::normalize: تتجاهل «د» و«دكتور» */
    function doctorKey(name) {
        var title = /^(?:(?:ال)?دكتور[ةه]?|د)(?:\s*[.\/]\s*|\s+)/;
        var value = squish(name);
        var previous;
        do {
            previous = value;
            value = value.replace(title, '');
        } while (value !== previous);
        return normalize(value);
    }

    // ===== تعطيل الحقول =====

    // الحالة التي رسمها السيرفر (صلاحيات وأعمدة)؛ أقفال السجل تُضاف فوقها ولا ترفعها
    $.each(record, function (key) {
        var input = field(key);
        if (input.length) input.data('base', { disabled: input.prop('disabled'), readonly: input.prop('readonly') });
    });
    function baseDisabled(key) {
        var base = field(key).data('base');
        return !base || base.disabled;
    }
    function lock(key) { field(key).prop('disabled', true); }
    function restoreFields() {
        $.each(record, function (key) {
            var input = field(key);
            var base = input.data('base');
            if (!base) return;
            input.prop('disabled', base.disabled);
            if (input.is('input, textarea')) input.prop('readonly', base.readonly);
            input.find('option').prop('disabled', false).prop('hidden', false);
        });
    }
    function hint(id, message) { $form.find('#' + id).text(message || '').toggle(!!message); }

    // قيمة قديمة لا يستطيع الحقل عرضها كما هي ولم يلمسها المستخدم
    function isKept(key) {
        return Object.prototype.hasOwnProperty.call(state.kept, key) && field(key).val() === state.kept[key];
    }
    function active(key) {
        var input = field(key);
        return input.length > 0 && !input.is(':disabled') && !isKept(key);
    }
    function changed(key) { return state.mode === 'create' || val(key) !== state.original[key]; }
    // السجل الجديد، أو القديم الذي اختيرت له جهة ترشيح: القواعد الكاملة
    function strict() { return state.mode === 'create' || !state.legacy || val('nomination_source') !== ''; }
    function institution() { return val('nomination_source') === settings.institution; }

    // قيمة الحقل كما تُقارن بما فُتحت به النافذة («تمت» بحالة التأشير لا بقيمة المربع)
    function snapshot(key) { return key === 'done' ? yesNo(field(key).is(':checked')) : val(key); }

    // ما يُرسل: حقول النموذج الموجودة وغير المعطلة فقط، كي لا يمسح السيرفر ما لم يظهر للمستخدم.
    // وفي التعديل ما غيّره المستخدم فقط: حفظ نافذة فُتحت من قبل لا يُرجع قرار إدارة أو «تمت» غيّرهما غيره.
    function formData() {
        var data = {};
        $.each(record, function (key) {
            var input = field(key);
            if (!input.length || input.is(':disabled') || isKept(key)) return;
            if (state.mode === 'edit' && snapshot(key) === state.original[key]) return;
            data[key] = key === 'done' ? (input.is(':checked') ? 1 : 0) : input.val();
        });
        return data;
    }

    // ===== select2 (الطبيب والمؤسسة) =====

    function initSelect($select, options) {
        if (!$.fn.select2 || !$select.length) return;
        $select.select2($.extend({
            theme: 'bootstrap4',
            dir: 'rtl',
            width: '100%',
            dropdownParent: $select.parent(),
            insertTag: function (data, tag) { data.push(tag); }, // الاسم الجديد بعد النتائج المطابقة
            language: {
                noResults: function () { return 'لا توجد نتائج'; },
                searching: function () { return 'جاري البحث…'; }
            }
        }, options));
    }
    function newTagTemplate(prefix) {
        return function (item) {
            return item.isNew ? $('<span class="rec-s2-new"></span>').text(prefix + ': «' + item.text + '»') : item.text;
        };
    }

    // --- الطبيب ---
    var doctors = [];
    var doctorsRequest = null;

    function doctorNames(doctor) { return [doctor.name].concat(doctor.aliases || []); }
    // النص المحفوظ في السجل يبقى خياراً كما هو حرفياً حتى لو لم يكن في القائمة
    function buildDoctorOptions(selected) {
        var $doctor = field('doctor');
        var found = selected === '';
        var options = [new Option('', '')];
        $.each(doctors, function (_, doctor) {
            var option = new Option(doctor.name, doctor.name);
            $(option).data('aliases', doctor.aliases);
            options.push(option);
            if (doctor.name === selected) found = true;
        });
        if (!found) options.push(new Option(selected, selected));
        $doctor.empty().append(options).val(selected);
    }
    function setDoctor(value) {
        buildDoctorOptions(empty(value) ? '' : String(value));
        field('doctor').trigger('change.select2');
    }
    function loadDoctors() {
        if (!settings.canDoctors || doctorsRequest) return;
        doctorsRequest = $.getJSON(urls.doctorOptions).done(function (response) {
            doctors = response.doctors;
            var current = field('doctor').val();
            setDoctor(current);
        }).fail(function () {
            doctorsRequest = null; // يبقى الاسم قابلاً للكتابة، وتُعاد المحاولة في الفتح التالي
        });
    }

    initSelect(field('doctor'), {
        placeholder: 'اختر أو اكتب اسم الطبيب',
        tags: true,
        matcher: function (params, data) {
            var term = doctorKey(params.term);
            if (!term) return data;
            if (data.id === '') return null;
            var names = [data.text].concat((data.element && $(data.element).data('aliases')) || []);
            return names.some(function (name) { return doctorKey(name).indexOf(term) !== -1; }) ? data : null;
        },
        createTag: function (params) {
            var term = squish(params.term);
            var key = doctorKey(term);
            var known = doctors.some(function (doctor) {
                return doctorNames(doctor).some(function (name) { return doctorKey(name) === key; });
            });
            return !key || known ? null : { id: term, text: term, isNew: true };
        },
        templateResult: newTagTemplate('إضافة طبيب جديد')
    });

    // --- المؤسسة (الممول) ---
    var organisations = null;
    var organisationsRequest = null;

    function findOrganisation(number) {
        return $.grep(organisations || [], function (item) { return item.number === number; })[0];
    }
    function buildOrganisations() {
        if (!$picker.length) return;
        var number = val('financier_number');
        var options = [new Option('', '')];
        $.each(organisations || [], function (_, item) {
            options.push(new Option((item.name ? item.name + ' — ' : '') + 'رقم ' + item.number + (item.archived ? ' (مؤرشف)' : ''), item.number));
        });
        if (number !== '' && !findOrganisation(number)) {
            options.push(new Option('رقم ' + number + (organisations ? ' (غير مسجل في الممولين)' : ''), number));
        }
        $picker.empty().append(options).val(number).trigger('change.select2');
    }
    function loadOrganisations() {
        if (!settings.canOrganisations || organisationsRequest) return;
        organisationsRequest = $.getJSON(urls.organisations).done(function (response) {
            organisations = response.organisations;
            syncOrganisation();
        }).fail(function () {
            organisationsRequest = null;
        });
    }
    function syncOrganisation() {
        var $box = $('#organisationBox');
        var $number = field('financier_number');
        if (!$box.length) return;
        var show = institution() && !$number.is(':disabled');
        $box.toggle(show);
        if (show) {
            loadOrganisations();
            buildOrganisations();
        } else {
            closeAddPanel();
        }
        // مع «مؤسسة» يأتي الرقم من القائمة؛ يبقى قابلاً للكتابة إن تعذر تحميلها
        $number.prop('readonly', show && organisations !== null);
    }
    function pickNumber(number) {
        state.pickedNumber = number;
        field('financier_number').val(number);
        clearError(field('financier_number'));
        clearError($picker);
    }

    initSelect($picker, {
        placeholder: 'ابحث باسم المؤسسة أو رقمها',
        tags: !!settings.canAddOrganisation,
        matcher: function (params, data) {
            var term = normalize(latinDigits(params.term || ''));
            if (!term) return data;
            return data.id !== '' && normalize(data.text).indexOf(term) !== -1 ? data : null;
        },
        createTag: function (params) {
            var term = squish(params.term);
            if (!term) return null;
            var digits = latinDigits(term);
            var isNumber = /^\d+$/.test(digits);
            var known = (organisations || []).some(function (item) {
                return isNumber ? item.number === digits : normalize(item.name) === normalize(term);
            });
            return known ? null : { id: 'new:' + term, text: term, isNew: true };
        },
        templateResult: newTagTemplate('إضافة مؤسسة جديدة')
    });

    $picker.on('select2:select', function (event) {
        var id = String(event.params.data.id);
        if (id.indexOf('new:') === 0) {
            setTimeout(function () {
                buildOrganisations();
                openAddPanel(id.slice(4));
            }, 0);
            return;
        }
        pickNumber(id);
        closeAddPanel();
    });

    // --- إضافة مؤسسة من النموذج ---
    var numberTimer = null;
    var numberSequence = 0;

    function addPanelOpen() { return $('#orgAdd').is(':visible'); }
    function organisationMessage(message, kind) {
        $('#orgAddMessage').text(message || '').attr('class', 'rec-org-add__message' + (kind ? ' is-' + kind : '')).toggle(!!message);
    }
    function resetAddButton() { $('#orgAddSave').text('إضافة المؤسسة').prop('disabled', false); }
    function openAddPanel(term) {
        if (!$('#orgAdd').length) return;
        var name = squish(term);
        var number = '';
        var current = val('financier_number');
        if (/^\d+$/.test(latinDigits(name))) {
            number = latinDigits(name);
            name = '';
        } else if (current !== '' && organisations && !findOrganisation(current)) {
            number = current;
        }
        clearError($picker);
        state.confirmedNumber = null;
        $('#org_new_name').val(name);
        $('#org_new_number').val(number);
        organisationMessage('');
        resetAddButton();
        $('#orgAdd').show();
        checkNumber();
        setTimeout(function () { $(name === '' ? '#org_new_name' : '#org_new_number').trigger('focus'); }, 60);
    }
    function closeAddPanel() {
        clearTimeout(numberTimer);
        numberSequence++;
        $('#orgAdd').hide();
    }
    // رقم فارغ: يُملأ المقترح. رقم مكتوب: تنبيه إن كان لممول أو في سجلات بلا ممول
    function checkNumber() {
        var number = $.trim($('#org_new_number').val() || '');
        var sequence = ++numberSequence;
        if (number !== '' && !/^\d{1,12}$/.test(number)) {
            organisationMessage('رقم الممول أرقام فقط', 'error');
            return;
        }
        $.getJSON(urls.checkNumber, number === '' ? {} : { number: number }).done(function (response) {
            if (sequence !== numberSequence) return;
            if (number === '') {
                if ($('#org_new_number').val() === '') {
                    $('#org_new_number').val(response.suggested);
                    organisationMessage('الرقم المقترح ' + response.suggested);
                }
            } else if (response.exists) {
                organisationMessage('الرقم مستخدم للممول' + (response.name ? ' «' + response.name + '»' : '') + '. اختره من القائمة أو اكتب رقماً آخر (المقترح ' + response.suggested + ')', 'error');
            } else if (response.records_count) {
                organisationMessage(response.warning + '. الرقم المقترح: ' + response.suggested, 'warning');
            } else {
                organisationMessage('الرقم متاح');
            }
        });
    }
    function addOrganisation() {
        var name = squish($('#org_new_name').val());
        var number = $.trim($('#org_new_number').val());
        if (name === '') {
            organisationMessage('اكتب اسم المؤسسة', 'error');
            $('#org_new_name').trigger('focus');
            return;
        }
        if (!/^\d{1,12}$/.test(number)) {
            organisationMessage('اكتب رقم الممول (أرقام فقط)', 'error');
            $('#org_new_number').trigger('focus');
            return;
        }
        var session = state.session;
        $('#orgAddSave').prop('disabled', true);
        $.ajax({
            url: urls.storeOrganisation,
            method: 'POST',
            dataType: 'json',
            headers: { 'X-CSRF-TOKEN': config.csrf },
            data: { name: name, financier_number: number, confirmed: state.confirmedNumber === number ? 1 : 0 },
            success: function (response) {
                if (organisations) {
                    organisations.push(response.organisation);
                } else {
                    organisationsRequest = null;
                }
                if (session !== state.session) return;
                pickNumber(response.organisation.number);
                closeAddPanel();
                syncOrganisation();
                $picker.next('.select2').find('.select2-selection').trigger('focus');
            },
            error: function (xhr) {
                if (session !== state.session) return;
                var data = xhr.responseJSON || {};
                if (data.needs_confirmation) {
                    state.confirmedNumber = number;
                    organisationMessage(data.message, 'warning');
                    $('#orgAddSave').text('نعم، استخدم الرقم ' + number);
                } else {
                    organisationMessage(serverErrors(xhr) ? $.map(serverErrors(xhr), function (message) { return message; }).join('، ') : failureMessage(xhr), 'error');
                }
            },
            complete: function () { $('#orgAddSave').prop('disabled', false); }
        });
    }

    $form.on('click', '#orgNewButton', function () { openAddPanel(''); });
    $form.on('click', '#orgAddSave', addOrganisation);
    $form.on('click', '#orgAddCancel', function () {
        closeAddPanel();
        clearError($picker);
    });
    $form.on('keydown', '#org_new_name, #org_new_number', function (event) {
        if (event.key === 'Enter' && !event.ctrlKey && !event.metaKey) {
            event.preventDefault();
            addOrganisation();
        }
    });

    // --- لوحة المفاتيح مع select2 ---
    var $openSelect = null;
    var DROPDOWN_ROOM = 270;
    var pointerDown = false;

    document.addEventListener('mousedown', function () { pointerDown = true; }, true);
    document.addEventListener('mouseup', function () { pointerDown = false; }, true);

    // تحريك محتوى النافذة والزر مضغوط يضع غير ما ضُغط تحت المؤشر، فيؤجَّل إلى ما بعد رفعه
    function afterPointer(action) {
        if (!pointerDown) {
            action();
            return;
        }
        document.addEventListener('mouseup', function () { setTimeout(action, 0); }, { capture: true, once: true });
    }
    // ما ينقص تحت الحقل حتى تظهر القائمة داخل النافذة، دون أن يختفي الحقل من أعلاها
    function missingRoom($select) {
        var body = $form.find('.rec-form__body')[0];
        var box = $select.next('.select2')[0];
        if (!body || !box) return 0;
        var outer = body.getBoundingClientRect();
        var inner = box.getBoundingClientRect();
        return Math.max(0, Math.min(DROPDOWN_ROOM - (outer.bottom - inner.bottom), inner.top - outer.top - 40));
    }

    $form.on('select2:opening', 'select', function (event) {
        var $select = $(this);
        var missing = missingRoom($select);
        if (missing < 1) return;
        // لو رُفع الحقل الآن صارت القائمة تحت المؤشر، فيختار رفع الزر أحد خياراتها ويغلقها
        if (pointerDown) {
            event.preventDefault();
            afterPointer(function () { $select.select2('open'); });
            return;
        }
        // select2 يثبّت التمرير أثناء الفتح، فنرفع الحقل ونترك مساحة للقائمة قبله
        var $body = $form.find('.rec-form__body').css('padding-bottom', DROPDOWN_ROOM);
        $body.scrollTop($body.scrollTop() + Math.ceil(missing));
    });
    $form.on('select2:open', 'select', function () { $openSelect = $(this); });
    $form.on('select2:close', 'select', function () {
        $openSelect = null;
        afterPointer(function () {
            if (!$openSelect) $form.find('.rec-form__body').css('padding-bottom', '');
        });
    });
    // الكتابة على القائمة المغلقة تفتحها وتبدأ البحث
    $form.on('keydown', '.select2-selection', function (event) {
        if (event.ctrlKey || event.metaKey || event.altKey || !event.key || event.key.length !== 1 || event.key === ' ') return;
        var $select = $(this).closest('.select2').prev('select');
        if (!$select.length || $select.is(':disabled')) return;
        event.preventDefault();
        $select.select2('open');
        $form.find('.select2-container--open .select2-search__field').val(event.key).trigger('input');
    });
    // Tab بعد الكتابة يعتمد الخيار المظلل بدل ضياع المكتوب
    document.addEventListener('keydown', function (event) {
        var target = event.target;
        if (event.key !== 'Tab' || !$openSelect || !$form[0] || !$form[0].contains(target)) return;
        if (!$(target).hasClass('select2-search__field') || !$.trim(target.value)) return;
        event.preventDefault();
        event.stopPropagation();
        $openSelect.data('select2').trigger('results:select', {});
    }, true);

    // ===== حالة النموذج =====

    // تعبئة النموذج من رد السيرفر (إضافة أو تعديل)
    function fill(response) {
        $.each(record, function (key) { record[key] = response[key]; });
        record.distributed = yesNo(response.distributed);
        record.eligible = yesNo(response.eligible);
        $.each(record, function (key, value) {
            var input = field(key);
            if (!input.length) return;
            if (key === 'done') {
                input.prop('checked', value == 1);
                return;
            }
            if (key === 'doctor') {
                setDoctor(value);
                return;
            }
            var wanted = empty(value) ? '' : String(value);
            input.val(wanted);
            if (wanted !== '' && input.val() !== wanted) state.kept[key] = input.val();
        });
    }

    // ما يظهر وما يُقفل بحسب الإضافة/التعديل وحالة السجل
    function applyMode() {
        var editing = state.mode === 'edit';
        var flags = state.workflow;

        $form.find('.editForm').toggle(editing);
        $form.find('.rec-decision').toggle(editing);
        if (!editing) {
            $.each(['done', 'eligible', 'branch_notes', 'management_status', 'management_notes'], function (_, key) { lock(key); });
        }

        // جهة الترشيح لا تُفرَّغ؛ الخيار الفارغ للسجل القديم فقط
        if (!state.legacy && val('nomination_source') !== '') {
            field('nomination_source').find('option[value=""]').prop('disabled', true).prop('hidden', true);
        }
        field('branch_id').find('option[value=""]')
            .text(state.legacy ? 'بدون فرع' : 'اختر الفرع')
            .prop('disabled', val('branch_id') !== '' && !settings.isSuperAdmin);

        var locked = editing && flags.branch_locked;
        if (locked) lock('branch_id');
        hint('branchHint', locked && field('branch_id').length && !baseDisabled('branch_id') ? text.branchLocked : '');

        var doneBlock = editing && !baseDisabled('done') ? flags.done_block : null;
        // من يوافق ويعمل «تمت» في نفس الحفظ يبقى المربع متاحاً له
        if (doneBlock && !(config.can.management && !flags.decision_block)) lock('done');
        hint('doneHint', doneBlock);
        hint('decisionHint', editing ? flags.decision_block : '');

        var replyBlock = editing && config.isBranchUser ? flags.reply_block : null;
        if (replyBlock) {
            lock('eligible');
            lock('branch_notes');
        }
        hint('replyHint', replyBlock);
        $('#legacyNote').toggle(state.legacy && !config.isBranchUser);
    }

    // المكتب: الملاحظات تظهر عند اختيار القرار، وإجبارية مع «لا يستحق»
    function updateBranchReply() {
        if (!config.isBranchUser) return;
        var eligible = val('eligible');
        var $notes = group(field('branch_notes'));
        // لا يختفي الحقل أثناء الكتابة فيه
        $notes.toggle(eligible !== '' || val('branch_notes') !== '' || $notes.hasClass('has-error') || field('branch_notes').is(':focus'));
        if (state.workflow.reply_block) return;
        hint('replyHint', eligible === '0' ? 'اكتب سبب الرفض في الملاحظات' : (eligible === '1' ? 'الملاحظة اختيارية' : ''));
    }

    function updateBranchHint() {
        if (config.isBranchUser || state.workflow.branch_locked) return;
        var clears = state.mode === 'edit' && state.original.eligible !== '' && val('branch_id') !== state.original.branch_id;
        hint('branchHint', clears ? text.branchChange : '');
    }

    function updateRequired() {
        var keys = [];
        if (!config.isBranchUser) {
            keys = (strict() ? settings.required : LEGACY_REQUIRED).slice();
            if (institution()) keys.push('financier_number');
        }
        if (val('eligible') === '0') keys.push('branch_notes');
        if (val('management_status') === 'rejected') keys.push('management_notes');

        $form.find('.form-group').removeClass('is-required');
        $.each(record, function (key) { field(key).removeAttr('aria-required'); });
        $.each(keys, function (_, key) {
            if (!active(key) || (key === 'date' && !settings.canDate)) return;
            field(key).attr('aria-required', 'true');
            group(field(key)).addClass('is-required');
        });
    }

    function updateDependents() {
        updateBranchReply();
        updateBranchHint();
        syncOrganisation();
        updateRequired();
    }

    // ===== رسائل الأخطاء =====

    function clearError(input) {
        var $group = group(input);
        if (!$group.hasClass('has-error')) return;
        $group.removeClass('has-error').find('.rec-field-error').remove();
        input.removeClass('is-invalid').removeAttr('aria-invalid');
        if (!$form.find('.has-error').length) $alerts.hide();
    }
    function clearErrors() {
        $form.find('.rec-field-error').remove();
        $form.find('.has-error').removeClass('has-error');
        $form.find('.is-invalid').removeClass('is-invalid').removeAttr('aria-invalid');
        $alerts.hide().text('');
    }
    function showAlert(message) {
        $alerts.text(message).show();
        $form.find('.rec-form__body').scrollTop(0);
    }
    // errors: الحقل => رسالة. ما ليس له حقل ظاهر يُعرض أعلى النموذج. النافذة تبقى مفتوحة بما أدخله المستخدم
    function showErrors(errors) {
        var unplaced = [];
        if (config.isBranchUser && errors.branch_notes) group(field('branch_notes')).show();
        $.each(errors, function (key, message) {
            var input = key === 'org_picker' || (key === 'financier_number' && $picker.is(':enabled') && $('#organisationBox').is(':visible'))
                ? $picker : field(key);
            var $group = group(input);
            if (!input.length || !$group.is(':visible')) {
                unplaced.push(message);
                return;
            }
            if ($group.hasClass('has-error')) return;
            $group.addClass('has-error').append($('<div class="rec-field-error"></div>').text(message));
            input.addClass('is-invalid').attr('aria-invalid', 'true');
        });

        var $first = $form.find('.has-error').first();
        $alerts.text(($first.length ? [text.fix] : []).concat(unplaced).join('\n')).show();
        if (!$first.length) {
            $form.find('.rec-form__body').scrollTop(0);
            return;
        }
        var $target = $first.find('.select2-selection');
        if (!$target.length) $target = $first.find('input, select, textarea').filter(':enabled:visible').first();
        if ($target.length) {
            $target[0].scrollIntoView({ block: 'center' });
            $target.trigger('focus');
        }
    }
    function serverErrors(xhr) {
        var errors = xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors;
        if (!errors) return null;
        var first = {};
        $.each(errors, function (key, messages) { first[key] = messages[0]; });
        return first;
    }
    function failureMessage(xhr) {
        if (xhr.status === 0) return 'تعذر الاتصال بالسيرفر. بياناتك ما زالت في النموذج، حاول مرة أخرى.';
        if (xhr.status === 401 || xhr.status === 419) return 'انتهت صلاحية الجلسة. حدّث الصفحة وسجّل الدخول ثم أعد الإدخال.';
        if (xhr.status === 403) return 'لا تملك صلاحية هذا الإجراء.';
        return text.generic;
    }

    // ===== الفحص قبل الإرسال =====

    function validate() {
        var errors = {};
        function add(key, message) { if (!errors[key]) errors[key] = message; }
        // الحقل المفعّل المكتوب فيه ما لا يطابق الصيغة
        function check(key, valid, message) {
            if (active(key) && val(key) !== '' && !valid(val(key))) add(key, message);
        }
        function matches(pattern) { return function (value) { return pattern.test(value); }; }
        function between(min, max) {
            return function (value) { return !isNaN(Number(value)) && Number(value) >= min && Number(value) <= max; };
        }

        if (!config.isBranchUser) {
            var full = strict();
            $.each(moneyKeys(), function (_, key) {
                var input = field(key)[0];
                if (active(key) && input.validity && input.validity.badInput) add(key, text.number);
            });
            $.each(full ? settings.required : LEGACY_REQUIRED, function (_, key) {
                if (!active(key) || (key === 'date' && !settings.canDate)) return;
                if ((full || changed(key)) && val(key) === '') add(key, text.required);
            });
            if (full) {
                check('patient_ID', matches(/^[0-9]{9}$/), text.patientId);
                check('phone_number1', matches(/^05[0-9]{8}$/), text.phone);
                check('phone_number2', matches(/^05[0-9]{8}$/), text.phone);
                check('age', between(0, 150), text.age);
                check('financier_number', matches(/^[0-9]{1,12}$/), text.number);
                $.each(moneyKeys(), function (_, key) { check(key, between(0, 999999999999), text.number); });
            } else {
                if (changed('patient_ID')) check('patient_ID', matches(/^[0-9]+$/), 'رقم الهوية أرقام فقط');
                if (active('age') && changed('age') && (val('age') === '' || !between(0, 150)(val('age')))) add('age', text.age);
            }
            if (institution()) {
                var numberChanged = changed('nomination_source') || changed('financier_number');
                if (addPanelOpen()) add('org_picker', text.finishOrganisation);
                if (active('financier_number') && (full || numberChanged)) {
                    if (val('financier_number') === '') {
                        add('financier_number', text.chooseOrganisation);
                    } else if (numberChanged && organisations && !findOrganisation(val('financier_number'))) {
                        add('financier_number', text.chooseOrganisation);
                    }
                }
            }
        }
        // نفس RecordWorkflow: السبب مطلوب عند تغيير الرد أو القرار إلى الرفض (أو مسح ملاحظته)
        if (config.isBranchUser && active('branch_notes') && val('eligible') === '0'
            && (changed('eligible') || changed('branch_notes')) && val('branch_notes') === '') {
            add('branch_notes', text.reason);
        }
        if (active('management_status') && val('management_status') === 'rejected'
            && (changed('management_status') || changed('management_notes')) && val('management_notes') === '') {
            add('management_notes', text.reason);
        }
        return errors;
    }

    // ===== الهوية المكررة: تنبيه قبل الحفظ، لا منع =====

    function duplicateNeeded() {
        return settings.canCheckDuplicate && active('patient_ID') && val('patient_ID') !== '' && changed('patient_ID');
    }
    function fetchDuplicates(id) {
        return $.ajax({
            url: urls.checkDuplicate,
            dataType: 'json',
            timeout: 8000,
            data: { patient_ID: id, ignore: state.mode === 'edit' ? record.id : '' }
        });
    }
    function archivedNote(count) { return 'يوجد ' + count + ' سجل في الأرشيف لا تملك صلاحية عرضه.'; }

    // تنبيه مبكر تحت رقم الهوية، قبل تعبئة بقية النموذج
    function refreshDuplicateHint(finished) {
        var $hint = $('#duplicateHint');
        var id = val('patient_ID');
        if (!duplicateNeeded() || (!finished && id.length !== 9)) {
            if (!duplicateNeeded() || id !== state.hintId) {
                state.hintId = null;
                $hint.hide().empty();
            }
            return;
        }
        if (id === state.hintId) return;
        state.hintId = id;
        $hint.hide().empty();
        var session = state.session;
        fetchDuplicates(id).done(function (result) {
            if (session !== state.session || state.hintId !== id || !result.total) return;
            var $box = $('<div class="rec-dup-hint__box"></div>')
                .append($('<strong></strong>').text('رقم الهوية مسجل سابقاً (' + result.total + ')'));
            var $list = $('<ul></ul>').appendTo($box);
            $.each(result.records.slice(0, 3), function (_, row) {
                $list.append($('<li></li>').text($.map(DUPLICATE_COLUMNS, function (column) {
                    return row[column[0]] ? column[1] + ': ' + row[column[0]] : null;
                }).join(' · ')));
            });
            if (result.hidden_archived) $box.append($('<div></div>').text(archivedNote(result.hidden_archived)));
            $hint.empty().append($box).show();
        }).fail(function () {
            if (state.hintId === id) state.hintId = null;
        });
    }

    function formParts() { return $form.children('.rec-form__head, .rec-form__body, .rec-form__foot'); }

    function showDuplicates(result, id) {
        var $list = $('#duplicateList').empty();
        $('#duplicateTitle span').text('رقم الهوية ' + id + ' مسجل سابقاً (' + result.total + ')');
        if (result.records.length) {
            // الأعمدة غير المسموحة للمستخدم لا يرسلها السيرفر
            var columns = $.grep(DUPLICATE_COLUMNS, function (column) { return result.records[0].hasOwnProperty(column[0]); });
            var $table = $('<table><thead><tr></tr></thead><tbody></tbody></table>');
            $.each(columns, function (_, column) { $table.find('thead tr').append($('<th></th>').text(column[1])); });
            $table.find('thead tr').append('<th></th>');
            $.each(result.records, function (_, row) {
                var $row = $('<tr></tr>').appendTo($table.find('tbody'));
                $.each(columns, function (_, column) {
                    $row.append($('<td></td>').attr('data-label', column[1]).text(row[column[0]] || '—'));
                });
                var $link = $('<td data-label="السجل"></td>').appendTo($row);
                if (row.url) $link.append($('<a target="_blank" rel="noopener">فتح</a>').attr('href', row.url));
            });
            $list.append($table);
        }
        var shown = result.records.length;
        if (result.total > shown + result.hidden_archived) {
            $list.append($('<p class="rec-confirm__note"></p>').text('تُعرض أحدث ' + shown + ' سجلات فقط.'));
        }
        if (result.hidden_archived) {
            $list.append($('<p class="rec-confirm__note"></p>').text(archivedNote(result.hidden_archived)));
        }
        state.confirmId = id;
        formParts().prop('inert', true);
        $confirm.show();
        $('#duplicateBack').trigger('focus');
    }
    function hideDuplicates() {
        $confirm.hide();
        formParts().prop('inert', false);
    }

    $form.on('click', '#duplicateBack', function () {
        hideDuplicates();
        field('patient_ID').trigger('focus');
    });
    $form.on('click', '#duplicateSave', function () {
        state.confirmedId = state.confirmId;
        hideDuplicates();
        save();
    });

    // ===== الفتح والحفظ =====

    function openForm(mode, response) {
        state = {
            session: state.session + 1, mode: mode, workflow: response.workflow || {}, original: {}, kept: {},
            legacy: false, saving: false, confirmedId: null, confirmId: null, hintId: null,
            manualNumber: '', pickedNumber: null, confirmedNumber: null
        };
        state.legacy = mode === 'edit' && !!state.workflow.legacy;

        restoreFields();
        clearErrors();
        hideDuplicates();
        closeAddPanel();
        $('#duplicateHint').hide().empty();
        fill(response);
        $.each(record, function (key) { state.original[key] = snapshot(key); });

        var editing = mode === 'edit';
        $('#addRecord').remove();
        $('#update').remove();
        $('#recordFormTitle').text(editing ? 'تعديل السجل' : 'إضافة سجل جديد');
        // المكتب بعد قرار الإدارة أو «تمت» أو الأرشفة: مشاهدة فقط
        if (!(editing && config.isBranchUser && state.workflow.reply_block && !config.can.management)) {
            $('#btns_form').append(editing
                ? '<button type="button" id="update" class="btn rec-btn rec-btn--primary" title="Ctrl + Enter"><i class="fe fe-check"></i> حفظ التعديلات</button>'
                : '<button type="button" id="addRecord" class="btn rec-btn rec-btn--primary" title="Ctrl + Enter"><i class="fe fe-plus"></i> إضافة السجل</button>');
        }
        applyMode();
        updateDependents();
        loadDoctors();
        page.run('form:filled', { mode: mode, record: response });
        $modal.modal('show');
    }

    function load(url, mode) {
        if (loading) return;
        loading = true;
        $.ajax({
            url: url,
            method: 'GET',
            success: function (response) { openForm(mode, response); },
            error: function (xhr, status, error) {
                console.error('AJAX error:', status, error);
                alert('هنالك خطأ في الإتصال بالسيرفر.');
            },
            complete: function () { loading = false; }
        });
    }

    function setSaving(saving) {
        state.saving = saving;
        $('#addRecord, #update').prop('disabled', saving);
    }

    function save() {
        if (state.saving || !$('#addRecord, #update').length) return;
        clearErrors();
        var errors = validate();
        if (!$.isEmptyObject(errors)) {
            showErrors(errors);
            return;
        }
        var id = val('patient_ID');
        if (!duplicateNeeded() || state.confirmedId === id) {
            submit();
            return;
        }
        var session = state.session;
        setSaving(true);
        fetchDuplicates(id).done(function (result) {
            if (session !== state.session) return;
            setSaving(false);
            if (val('patient_ID') !== id) {
                save();
            } else if (result.total > 0) {
                showDuplicates(result, id);
            } else {
                state.confirmedId = id;
                submit();
            }
        }).fail(function () {
            // تعذر الفحص لا يمنع الحفظ
            if (session !== state.session) return;
            setSaving(false);
            submit();
        });
    }

    function submit() {
        var session = state.session;
        var creating = state.mode === 'create';
        setSaving(true);
        $.ajax({
            url: creating ? urls.store : page.url(urls.update, record.id),
            method: creating ? 'POST' : 'PUT',
            headers: { 'X-CSRF-TOKEN': config.csrf },
            data: formData(),
            success: function (response) {
                // قد يكون الحفظ أضاف طبيباً
                doctorsRequest = null;
                organisationsRequest = null;
                if (session === state.session) $modal.modal('hide');
                page.reload();
                alert(creating ? 'تم إضافة سجل جديد بنجاح' : 'تم التعديل بنجاح');
                page.run('record:saved', response);
            },
            error: function (xhr, status, error) {
                console.error('AJAX error:', status, error);
                var errors = serverErrors(xhr);
                if (session !== state.session) {
                    alert('لم يُحفظ السجل: ' + (errors ? $.map(errors, function (message) { return message; }).join('\n') : failureMessage(xhr)));
                    return;
                }
                setSaving(false);
                if (errors) {
                    showErrors(errors);
                } else {
                    showAlert(failureMessage(xhr));
                }
            }
        });
    }

    // ===== الأحداث =====

    $(document).on('click', '.edit_row', function () {
        load(page.url(urls.edit, $(this).data('id')), 'edit');
    });
    $(document).on('click', '#createNew', function () {
        load(urls.create, 'create');
    });
    $(document).on('click', '#update, #addRecord', save);

    // الأرقام العربية المكتوبة تتحول إلى إنجليزية (يسبق بقية مستمعي input)
    $form.on('input', '#patient_ID, #phone_number1, #phone_number2, #age, #financier_number, #org_new_number', function () {
        var converted = latinDigits(this.value);
        if (converted === this.value) return;
        var position = this.selectionStart;
        this.value = converted;
        this.setSelectionRange(position, position);
    });
    // الخطأ يزول مع أول تعديل (لا مع change للحقول النصية: يُطلق عند مغادرة الحقل بعد ظهور الخطأ)
    function fieldTouched() {
        if (this.id) clearError($(this));
    }
    $form.on('input', 'input, textarea', fieldTouched);
    $form.on('change', 'select', fieldTouched);
    $form.on('input', '#org_new_number', function () {
        state.confirmedNumber = null;
        resetAddButton();
        organisationMessage('');
        clearTimeout(numberTimer);
        numberSequence++;
        if (this.value !== '') numberTimer = setTimeout(checkNumber, 400);
    });
    $form.on('input change', '#patient_ID', function (event) {
        refreshDuplicateHint(event.type === 'change');
    });
    $form.on('input change', '#eligible, #branch_notes', function () {
        updateBranchReply();
        updateRequired();
    });
    $form.on('change', '#management_status', updateRequired);
    $form.on('change', '#branch_id', updateDependents);
    $form.on('change', '#nomination_source', function () {
        if (institution()) {
            state.manualNumber = val('financier_number');
            state.pickedNumber = null;
        } else if (state.pickedNumber !== null && val('financier_number') === state.pickedNumber) {
            // الرقم جاء من اختيار المؤسسة: يرجع ما كان قبلها
            field('financier_number').val(state.manualNumber);
            state.pickedNumber = null;
        }
        $form.find('.has-error').has('#financier_number, #org_picker').find('input, select').each(function () { clearError($(this)); });
        updateDependents();
    });
    $form.on('input', '#amount', function () {
        var amount = $(this).val();
        $.each({ doctor_share: 0.4, private: 0.05 }, function (key, ratio) {
            field(key).val((amount * ratio).toFixed(2));
            clearError(field(key));
        });
    });

    $form.on('submit', function (event) { event.preventDefault(); });
    $form.on('keydown', function (event) {
        if (event.key === 'Escape' && $confirm.is(':visible')) {
            $('#duplicateBack').trigger('click');
        } else if (event.key === 'Enter' && (event.ctrlKey || event.metaKey) && !$confirm.is(':visible')) {
            event.preventDefault();
            save();
        }
    });

    $modal.on('shown.bs.modal', function (event) {
        if (event.target !== this) return;
        $form.find('.rec-form__body').scrollTop(0);
        var $first = field(config.isBranchUser ? 'eligible' : 'name');
        if ($first.is(':enabled')) $first.trigger('focus');
    });
    $modal.on('hidden.bs.modal', function (event) {
        if (event.target !== this) return;
        state.session++;
        if ($openSelect) $openSelect.select2('close');
        hideDuplicates();
        closeAddPanel();
    });
});
