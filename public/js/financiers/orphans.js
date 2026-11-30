/* أرقام السجلات بدون ممول: بحث بالرقم ونافذة الإضافة */
jQuery(function ($) {
    'use strict';

    var $rows = $('#fin-orphan-table tbody tr[data-number]');
    var $modal = $('#fin-orphan-modal');

    function format(value) { return Number(value).toLocaleString('en-US'); }

    $('#fin-orphan-search').on('input', function () {
        var term = $.trim(this.value), count = 0, registered = 0, done = 0;
        $rows.each(function () {
            var $row = $(this), show = String($row.data('number')).indexOf(term) !== -1;
            this.hidden = !show;
            if (!show) return;
            count++;
            registered += Number($row.data('registered'));
            done += Number($row.data('done'));
        });
        $('#fin-orphan-none').prop('hidden', count > 0 || !$rows.length);
        $('#fin-orphan-count').text(format(count));
        $('#fin-orphan-registered').text(format(registered));
        $('#fin-orphan-done').text(format(done));
    });

    $('#fin-orphan-table').on('click', '.fin-orphan-add', function () {
        var $button = $(this);
        $modal.find('.alert').remove();
        $('#orphan_number').val($button.attr('data-number'));
        $('#orphan_name').val('');
        $('#fin-orphan-note').text('مسجل على هذا الرقم ' + format($button.data('registered')) + ' حالة. لن يمكن تغيير رقم الممول بعد إضافته.');
        $modal.modal('show');
    });

    $modal.on('shown.bs.modal', function () { $('#orphan_name').trigger('focus'); });
    // خطأ تحقق من السيرفر: تُفتح النافذة بالقيم السابقة
    if ($modal.data('open')) $modal.modal('show');
});
