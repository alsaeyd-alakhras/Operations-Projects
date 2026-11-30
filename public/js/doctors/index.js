/* صفحة أطباء يافا: البحث الفوري، نافذة الدمج، وتأكيد الحذف. */
(function () {
    'use strict';

    /** نفس توحيد App\Models\Doctor::normalize حتى يطابق البحث صيغ data-search. */
    function normalizeName(value) {
        return String(value || '')
            .replace(/[ً-ٰٟـ‎‏]/g, '')
            .replace(/[أإآٱ]/g, 'ا')
            .replace(/ة/g, 'ه')
            .replace(/ى/g, 'ي')
            .replace(/\s+/g, ' ')
            .trim()
            .replace(/^(?:(?:(?:ال)?دكتور[هة]?|د)(?:\s*[.\/]\s*|\s+))+/, '')
            .toLowerCase();
    }

    var search = document.getElementById('doctorSearch');
    var rows = Array.prototype.slice.call(document.querySelectorAll('.doc-row'));
    var emptyRow = document.querySelector('.doc-empty');
    var counter = document.getElementById('doctorSearchCount');

    function filter() {
        var term = normalizeName(search.value);
        var visible = 0;
        rows.forEach(function (row) {
            var match = term === '' || row.getAttribute('data-search').indexOf(term) !== -1;
            row.hidden = !match;
            if (match) {
                visible += 1;
            }
        });
        emptyRow.hidden = visible > 0;
        counter.textContent = term === '' ? '' : visible + ' من ' + rows.length;
    }

    if (search) {
        search.addEventListener('input', filter);
        filter(); // المتصفح قد يعيد نص البحث بعد الرجوع للصفحة
    }

    document.querySelectorAll('.doc-delete-form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!window.confirm(form.getAttribute('data-confirm'))) {
                event.preventDefault();
            }
        });
    });

    var $modal = window.jQuery ? window.jQuery('#mergeDoctor') : null;
    if (!$modal || !$modal.length) {
        return;
    }

    var $target = $modal.find('#mergeTarget');
    var $submit = $modal.find('#mergeSubmit');
    // قائمة الأهداف كاملة؛ تُبنى من جديد لكل فتح بدون الطبيب المدموج
    var options = $target.find('option').toArray().map(function (option) {
        return { value: option.value, text: option.text };
    });

    function initSelect() {
        if ($target.data('select2')) {
            $target.select2('destroy');
        }
        if (window.jQuery.fn.select2) {
            $target.select2({
                theme: 'bootstrap4',
                dir: 'rtl',
                width: '100%',
                dropdownParent: $modal,
                language: { noResults: function () { return 'لا نتائج'; } },
                // البحث يتجاهل فرق الهمزة والتاء المربوطة
                matcher: function (params, data) {
                    var term = normalizeName(params.term);
                    return term === '' || normalizeName(data.text).indexOf(term) !== -1 ? data : null;
                }
            });
        }
    }

    window.jQuery('.doc-merge-btn').on('click', function () {
        var row = this.closest('.doc-row');
        var id = row.getAttribute('data-id');

        $modal.find('#mergeSource').val(id);
        $modal.find('.merge-source-name').text('«' + row.getAttribute('data-name') + '»');
        $target.empty();
        options.forEach(function (option) {
            if (option.value !== id) {
                $target.append(new Option(option.text, option.value));
            }
        });
        $target.val('');
        $submit.prop('disabled', true);
        $modal.modal('show');
    });

    $modal.on('shown.bs.modal', initSelect);
    $target.on('change', function () {
        $submit.prop('disabled', !$target.val());
    });
    // منع الإرسال المكرر
    $modal.find('form').on('submit', function () {
        $submit.prop('disabled', true);
    });
})();
