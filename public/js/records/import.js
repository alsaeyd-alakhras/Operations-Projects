/* الاستيراد من صفحة الجدول: زر النافذة الحالية (إلى أن تحل محلها صفحة records/import). */
jQuery(function ($) {
    'use strict';
    $(document).on('click', '#import_excel_btn', function () {
        $('#editRecord').modal('hide');
        $('#importExcel').modal('show');
    });
});
