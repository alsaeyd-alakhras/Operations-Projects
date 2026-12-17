/*
 * البحث في كل الصفحات (خطة 2.2).
 * - نتائج الصفحة الحالية تبقى في الجدول، وما في غيرها يظهر في «موجود في صفحات أخرى» فوق الجدول،
 *   من البحث العام ومن فلاتر الاسم والهوية والجوال، ومن داخل قائمة الفلتر أثناء الكتابة.
 * - ضغطة على النتيجة تفتح صفحتها بـ ?focus=ID (RecordsPage.params.focus يُرسل مع طلبات الجدول).
 * - أي بحث أو فلتر جديد ينهي العرض المفرد، فيعمل على الصفحة كلها.
 * تُسجل المستمعات وقت التحميل (قبل إنشاء الجدول)، وكلها على document.
 */
(function ($) {
    'use strict';

    var page = window.RecordsPage;
    var config = page.config;
    var search = config.search;
    if (!search) return;

    var TABLE = '#records-table';

    function number(value) { return Number(value || 0).toLocaleString('en-US'); }
    function el(tag, className, text) {
        var $element = $('<' + tag + '>');
        if (className) $element.addClass(className);
        if (text !== undefined && text !== null) $element.text(text);
        return $element;
    }
    function longEnough(text) { return $.trim(text || '').length >= search.minLength; }

    // طلب واحد حي لكل مكان: الجديد يلغي السابق، ولا يُقبل رد قديم
    function channel(delay) {
        var timer = null, xhr = null, token = 0;
        function cancel() {
            token++;
            clearTimeout(timer);
            if (xhr) { xhr.abort(); xhr = null; }
        }
        return {
            cancel: cancel,
            send: function (params, done, fail) {
                cancel();
                var mine = token;
                timer = setTimeout(function () {
                    xhr = $.ajax({ url: search.url, data: $.extend({ stage: config.stage }, params), dataType: 'json' })
                        .done(function (json) { if (mine === token) done(json || {}); })
                        .fail(function (request) { if (mine === token && fail) fail(request); });
                }, delay);
            }
        };
    }

    // ===== نتيجة واحدة (للقائمة العلوية ولقائمة الفلتر) =====
    var DETAILS = [['patient_ID', 'هوية'], ['phone_number1', 'جوال'], ['phone_number2', 'جوال 2'], ['date', '']];

    function item(result) {
        var $link = el('a', 'rec-hit').attr('href', result.url);
        $link.append(el('span', 'rec-hit__page rec-hit__page--' + result.stage, result.stage_label));
        $link.append(el('b', 'rec-hit__name', result.name));
        if (result.closure_reason_label) {
            $link.append(el('span', 'rec-hit__detail').append(el('small', '', 'سبب الإغلاق')).append(el('bdi', '', result.closure_reason_label)));
        }
        DETAILS.forEach(function (detail) {
            var value = result[detail[0]];
            if (value === undefined || value === null || value === '') return;
            var $detail = el('span', 'rec-hit__detail');
            if (detail[1]) $detail.append(el('small', '', detail[1]));
            $detail.append(el('bdi', '', value));
            $link.append($detail);
        });
        return el('li').append($link);
    }

    function archiveNote(count) {
        return el('p', 'rec-found__note').append(el('i', 'fe fe-lock').attr('aria-hidden', 'true'))
            .append(el('span', '', 'توجد ' + number(count) + ' نتيجة ضمن الحالات المغلقة، ولا تملك صلاحية عرضها.'));
    }

    // ===== القائمة فوق الجدول =====
    var $panel = function () { return $('#rec-search-panel'); };
    var panelRequest = channel(150);
    var current = null;     // {params, key} للبحث المطبق على الجدول
    var response = null;    // آخر رد له
    var tableCount = null;  // عدد نتائج الجدول بعد الفلاتر
    var seenCount = null;   // العدد الذي رافق آخر طلب للقائمة (تغيره يعني أن حالة انتقلت أو حُذفت)
    var fresh = false;      // طلب القائمة أُرسل مع تحميل الجدول الجاري
    var dismissed = false;
    var otherFilters = false;

    // معايير القائمة من حالة الجدول: البحث العام وفلاتر أعمدة التعريف
    function criteria(state) {
        var q = $.trim(state.q || ''), filters = {};
        $.each(search.columns, function (_, column) {
            var filter = (state.filters || {})[column];
            if (!filter) return;
            var values = filter.values || [], contains = $.trim(filter.contains || '');
            if (values.length || contains) filters[column] = { values: values, contains: contains };
        });
        var useful = longEnough(q) || Object.keys(filters).some(function (column) {
            return filters[column].values.length || longEnough(filters[column].contains);
        });
        return useful ? { q: q, filters: JSON.stringify(filters) } : null;
    }

    // فلاتر أخرى (سنة، فترة، أعمدة غير التعريف) قد تخفي مطابقة موجودة في هذه الصفحة
    function hasOtherFilters(state) {
        var columns = Object.keys(state.filters || {}).filter(function (column) { return $.inArray(column, search.columns) === -1; });
        return !!(columns.length || (state.year && state.year !== 'all' && state.year !== 'recent') || state.from_date || state.to_date || state.from_age || state.to_age);
    }

    function hidePanel() { $panel().prop('hidden', true).empty(); $('#rec-search-status').text(''); }

    function clearPanel() {
        panelRequest.cancel();
        current = response = null;
        hidePanel();
    }

    function render() {
        if (!current || !response || dismissed) return;
        var data = response, results = data.results || [];
        var hiddenHere = otherFilters && tableCount === 0 && data.here > 0;
        var nowhere = tableCount === 0 && !data.here && !data.total && !data.archive_hidden;
        if (!data.active || !(data.total || data.archive_hidden || hiddenHere || nowhere)) { hidePanel(); return; }

        var $box = $panel().empty();
        var title = data.total || data.archive_hidden ? 'موجود في صفحات أخرى' : 'البحث في كل الصفحات';
        var $head = el('div', 'rec-found__head').append(el('h2', 'rec-found__title', title));
        $.each(data.pages || [], function (_, found) {
            $head.append(el('span', 'rec-hit__page rec-hit__page--' + found.stage, found.stage_label + ' ' + number(found.count)));
        });
        $head.append(el('button', 'rec-found__close').attr({ type: 'button', 'aria-label': 'إخفاء نتائج الصفحات الأخرى', title: 'إخفاء' })
            .append(el('i', 'fe fe-x').attr('aria-hidden', 'true')));
        $box.append($head);

        if (results.length) {
            var $list = el('ul', 'rec-found__list');
            $.each(results, function (_, result) { $list.append(item(result)); });
            $box.append($list);
        }
        if (data.total > results.length) {
            $box.append(el('p', 'rec-found__note', 'يظهر ' + number(results.length) + ' من ' + number(data.total) + '، أكمل الاسم أو الرقم لتضييق النتائج.'));
        }
        if (data.archive_hidden) $box.append(archiveNote(data.archive_hidden));
        if (hiddenHere) {
            $box.append(el('p', 'rec-found__note', 'في هذه الصفحة ' + number(data.here) + ' حالة مطابقة تخفيها فلاتر أخرى مطبقة (مثل السنة).'));
        }
        if (nowhere) $box.append(el('p', 'rec-found__note', 'لا توجد حالة مطابقة بالاسم أو الهوية أو الجوال في أي صفحة.'));
        $box.prop('hidden', false);
        $('#rec-search-status').text(data.total ? 'موجود في صفحات أخرى: ' + number(data.total) : '');
    }

    function fetchPanel() {
        panelRequest.send(current, function (json) { response = json; render(); }, function () {
            response = null;
            if (dismissed) return;
            var $retry = el('button', 'rec-found__retry', 'إعادة المحاولة').attr('type', 'button');
            $panel().empty().append(el('p', 'rec-found__note rec-found__note--error', 'تعذر البحث في الصفحات الأخرى.').append($retry)).prop('hidden', false);
        });
    }

    $(document)
        .on('rec:state', TABLE, function (event, state) {
            var params = criteria(state);
            otherFilters = hasOtherFilters(state);
            if (!params) { clearPanel(); return; }
            var changed = !current || current.q !== params.q || current.filters !== params.filters;
            current = params;
            fresh = true;
            if (changed) { dismissed = false; response = null; hidePanel(); }
            fetchPanel();
        })
        .on('click', '.rec-found__close', function () { dismissed = true; hidePanel(); })
        .on('click', '.rec-found__retry', function () { hidePanel(); fetchPanel(); })
        .on('click', '#refreshData', function () { if (current) fetchPanel(); });

    page.on('record:saved', function () { if (current) fetchPanel(); });

    // ===== العرض المفرد (?focus=ID) =====
    var focusRequest = channel(0);

    // أي بحث أو فلتر مع الطلب يعني أن المستخدم خرج من العرض المفرد
    function searching(data) {
        return !!(data.q || (data.filters && data.filters !== '{}') || (data.year && data.year !== config.defaultYear) ||
            data.from_date || data.to_date || data.from_age || data.to_age);
    }

    function dropFocus() {
        if (!page.params.focus) return;
        delete page.params.focus;
        focusRequest.cancel();
        $('#rec-focus-bar').prop('hidden', true);
        if (window.history && window.history.replaceState) {
            var url = new URL(window.location.href);
            url.searchParams.delete('focus');
            window.history.replaceState(null, '', url.toString());
        }
    }

    function focusMessage(message, link) {
        var $bar = $('#rec-focus-bar');
        $bar.find('.rec-focus__text').text(message);
        $bar.find('.rec-focus__go').prop('hidden', !link).attr('href', link ? link.url : null).text(link ? link.label : '');
    }

    // الحالة المطلوبة ليست في جدول هذه الصفحة (انتقلت أو حُذفت أو رابط قديم): نقول أين هي
    function locate() {
        focusRequest.send({ focus: page.params.focus }, function (json) {
            var found = json.focus;
            if (!found) { focusMessage('هذه الحالة غير موجودة أو غير متاحة لحسابك.'); return; }
            if (!found.url) { focusMessage('هذه الحالة مغلقة، ولا تملك صلاحية عرضها.'); return; }
            if (found.stage === config.stage) { focusMessage('تعذر عرض الحالة، حدّث الصفحة.'); return; }
            focusMessage('الحالة «' + found.name + '» ليست في هذه الصفحة، موجودة في (' + found.stage_label + ').', { url: found.url, label: 'انتقل إليها' });
        }, function () { focusMessage('لا توجد الحالة المطلوبة في هذه الصفحة.'); });
    }

    // زر «مسح الفلاتر» يعرض الصفحة كلها. مستمع مباشر على الزر ليسبق إعادة تحميل الجدول
    $('#records-search-reset').on('click', dropFocus);

    $(document)
        // قبل إرسال طلب الجدول (بعد إضافة المعاملات)
        .on('preXhr.dt', TABLE, function (event, settings, data) {
            tableCount = null;
            if (page.params.focus && searching(data)) {
                dropFocus();
                delete data.focus;
            }
        })
        // قوائم قيم الأعمدة تعرض قيم الصفحة كلها، لا قيم الحالة المعروضة وحدها
        .on('rec:options-params', TABLE, function (event, params) { delete params.focus; })
        .on('xhr.dt', TABLE, function (event, settings, json) {
            if (!json || !json.data) return;
            // رد طلب أقدم وصل متأخراً (الجدول نفسه يتجاهله)
            if (json.draw !== undefined && Number(json.draw) < settings.iDraw) return;
            tableCount = Number(json.recordsFiltered || 0);
            if (current) {
                if (!fresh && seenCount !== tableCount) fetchPanel();
                else render();
                seenCount = tableCount;
                fresh = false;
            }
            if (!page.params.focus) return;
            var row = json.data[0];
            if (row) {
                focusRequest.cancel();
                focusMessage('تعرض الآن حالة واحدة: ' + RecordsTable.decode(row.name));
            } else {
                locate();
            }
        });

    // ===== داخل قائمة فلتر الاسم/الهوية/الجوال أثناء الكتابة =====
    // قائمة القيم تخص الصفحة الحالية، فتحتها يظهر ما في الصفحات الأخرى بدون الضغط على تطبيق
    var menus = {};

    // الرأس أعلى حاوية التمرير: قلب القائمة لأعلى (حين يطول محتواها) يخفيها، فتبقى للأسفل
    $.each(search.columns, function (_, column) {
        $('.records-page .btn-filter[data-col="' + column + '"]').attr('data-flip', 'false');
    });

    function removeFound($menu) {
        $menu.removeClass('has-found').find('.rec-found-mini').remove();
    }

    function clearMenu($menu) {
        var column = String($menu.data('col'));
        if (menus[column]) menus[column].cancel();
        removeFound($menu);
    }

    function searchMenu(menu) {
        var $menu = $(menu), column = String($menu.data('col'));
        if ($.inArray(column, search.columns) === -1) return;
        var term = $.trim($menu.find('.rec-filter-search').val());
        if (!longEnough(term)) { clearMenu($menu); return; }
        menus[column] = menus[column] || channel(300);
        var filters = {};
        filters[column] = { values: [], contains: term };
        // الرد السابق لا يبقى تحت نص مختلف
        removeFound($menu);
        menus[column].send({ filters: JSON.stringify(filters) }, function (json) {
            removeFound($menu);
            var results = (json.results || []).slice(0, 6);
            if (!json.total && !json.archive_hidden) return;
            var $box = el('div', 'rec-found-mini').attr('aria-live', 'polite');
            $box.append(el('h3', 'rec-found-mini__title', 'موجود في صفحات أخرى' + (json.total ? ' (' + number(json.total) + ')' : '')));
            if (results.length) {
                var $list = el('ul', 'rec-found-mini__list');
                $.each(results, function (_, result) { $list.append(item(result)); });
                $box.append($list);
            }
            if (json.total > results.length) $box.append(el('p', 'rec-found__note', 'اضغط ✓ لعرض المزيد فوق الجدول.'));
            if (json.archive_hidden) $box.append(archiveNote(json.archive_hidden));
            $box.insertBefore($menu.find('.rec-filter-foot'));
            $menu.addClass('has-found');
        });
    }

    $(document)
        .on('input', '.records-page .rec-filter-search', function () {
            searchMenu($(this).closest('.filterDropdownMenu')[0]);
        })
        .on('shown.bs.dropdown', '.records-page .filter-dropdown .dropdown', function () {
            $(this).find('.filterDropdownMenu').each(function () { searchMenu(this); });
        })
        .on('click', '.records-page .rec-filter-clear', function () {
            clearMenu($(this).closest('.filterDropdownMenu'));
        })
        .on('click', '#records-search-reset', function () {
            $('.filterDropdownMenu').each(function () { clearMenu($(this)); });
        });
}(jQuery));
