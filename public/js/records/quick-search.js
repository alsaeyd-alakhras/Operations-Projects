/*
 * البحث السريع بجانب التبويبات: اسم المريض (يحتوي على) والعملية (قيمة من القائمة).
 * يكتب في فلتري العمودين نفسيهما (RecordsTable.setFilter)، ويتبع حالتهما عند «مسح الفلاتر» أو فلتر العمود.
 */
jQuery(function ($) {
    'use strict';

    var $name = $('#rec-quick-name');
    var $operation = $('#rec-quick-operation');
    var timer = null;
    var syncing = false;

    if ($operation.length && $.fn.select2) {
        $operation.select2({
            theme: 'bootstrap4', dir: 'rtl', width: '100%', allowClear: true, placeholder: 'العملية...',
            dropdownParent: $operation.parent(),
            language: { noResults: function () { return 'لا توجد نتائج'; } }
        });
    }

    function applyName() {
        clearTimeout(timer);
        var term = $.trim($name.val());
        var current = RecordsTable.getState().filters.name;
        if (term) {
            if (current && current.contains === term) return;
            RecordsTable.setFilter('name', { values: [], empty: false, contains: term, nonempty: false });
        } else if (current && current.contains) {
            RecordsTable.setFilter('name', null);
        }
    }

    $name.on('input', function () { clearTimeout(timer); timer = setTimeout(applyName, 450); })
        // «search»: زر المسح داخل الحقل
        .on('search', applyName)
        .on('keydown', function (event) { if (event.key === 'Enter') { event.preventDefault(); applyName(); } });

    $operation.on('change', function () {
        if (syncing) return;
        var value = $operation.val();
        RecordsTable.setFilter('operation', value ? { values: [value], empty: false, contains: '', nonempty: false } : null);
    });

    // الحقلان يعكسان الفلتر المطبق فعلاً
    $('#records-table').on('rec:state', function (event, state) {
        var name = (state.filters.name && state.filters.name.contains) || '';
        // لا نعيد كتابة الحقل أثناء الكتابة فيه
        if ($name.length && (document.activeElement !== $name[0] || !name) && $.trim($name.val()) !== name) {
            clearTimeout(timer);
            $name.val(name);
        }
        var operation = state.filters.operation;
        var value = operation && !operation.contains && !operation.empty && !operation.nonempty && operation.values && operation.values.length === 1 ? operation.values[0] : '';
        if ($operation.length && ($operation.val() || '') !== value) {
            syncing = true;
            $operation.val(value).trigger('change');
            syncing = false;
        }
    });
});
