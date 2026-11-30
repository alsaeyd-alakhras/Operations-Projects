/*
 * الأساس المشترك لسكربتات صفحة السجلات. يُحمّل أولاً (docs/phase1-contracts.md).
 * الأحداث: 'form:filled' {mode: 'create'|'edit', record}، 'record:saved' (رد السيرفر)، 'done:before' {id, row}.
 */
window.RecordsPage = (function ($) {
    'use strict';

    var handlers = {};
    var columns = {};
    var focus = new URLSearchParams(window.location.search).get('focus');

    return {
        config: {},
        table: null,
        // معاملات إضافية تُرسل مع طلبات الجدول والفلاتر والتصدير
        params: focus ? { focus: focus } : {},

        on: function (name, handler) { (handlers[name] = handlers[name] || []).push(handler); },
        // يستدعي المستمعين، ويرجع وعداً ينتظر ما أرجعوه من وعود (ويفشل إن فشل أحدها)
        run: function (name, payload) {
            return $.when.apply($, (handlers[name] || []).map(function (handler) { return handler(payload); }));
        },

        // عمود تضيفه ميزة أخرى في موضع محجوز: factory(config) ترجع تعريف العمود أو null
        registerColumn: function (slot, factory) { columns[slot] = factory; },
        slotColumns: function (slot) {
            var column = columns[slot] ? columns[slot](this.config) : null;
            return column ? [column] : [];
        },

        url: function (template, id) { return template.replace(':id', id); },
        reload: function () { if (this.table) this.table.ajax.reload(null, false); },
        // أعداد التبويبات بعد أي إجراء يغير مكان حالة
        refreshCounts: function () {
            var url = this.config.urls && this.config.urls.stageCounts;
            if (!url) return;
            $.getJSON(url).done(function (json) {
                $.each((json && json.counts) || {}, function (stage, count) {
                    $('.rec-tab[data-stage="' + stage + '"] .rec-tab__count').text(Number(count).toLocaleString('en-US'));
                });
            });
        },
        formatNumber: function (number, min) {
            // التحقق إذا كانت القيمة فارغة أو غير صالحة كرقم
            if (number === null || number === undefined || isNaN(number)) {
                return '';
            }
            return new Intl.NumberFormat('en-US', { minimumFractionDigits: min || 0, maximumFractionDigits: 2 }).format(number);
        }
    };
}(jQuery));

jQuery(function ($) {
    'use strict';
    document.documentElement.classList.toggle('rec-dark', curentTheme === 'dark');
    $('#stickyTableLight').prop('disabled', curentTheme !== 'light'); // تشغيل النمط Light
    $('#stickyTableDark').prop('disabled', curentTheme === 'light'); // تشغيل النمط Dark
});
