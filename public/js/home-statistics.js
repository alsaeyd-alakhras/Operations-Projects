/* إحصائيات يافا في الصفحة الرئيسية: تجلب الأرقام من dashboard.statistics وترسمها بـ ApexCharts. */
(function () {
    'use strict';

    var config = window.homeStatistics;
    var root = document.getElementById('statistics');
    if (!config || !root) return;

    var form = document.getElementById('stFilters');
    var body = document.getElementById('stBody');
    var errorBox = document.getElementById('stError');
    var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var charts = {};
    var request = null;
    var TOP = { doctors: 15, operations: 15, organisations: 10 };

    function format(value) {
        return Number(value || 0).toLocaleString('en-US');
    }

    function percent(part, total) {
        return total ? Math.round((part / total) * 100) + '%' : '0%';
    }

    function escapeHtml(text) {
        return String(text).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /* أسماء من قاعدة البيانات تدخل الرسم: لا وسوم */
    function safe(text) {
        return String(text).replace(/</g, '‹').replace(/>/g, '›');
    }

    function css(name) {
        return getComputedStyle(root).getPropertyValue(name).trim();
    }

    function element(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function card(key) {
        return root.querySelector('[data-card="' + key + '"]');
    }

    /* ---------- جدول بديل لكل رسم ---------- */
    function table(headings, rows, footer) {
        var node = element('table');
        var head = node.createTHead().insertRow();
        headings.forEach(function (heading) {
            var th = element('th', null, heading);
            th.scope = 'col';
            head.appendChild(th);
        });
        function addRow(section, cells) {
            var tr = section.insertRow();
            cells.forEach(function (cell, i) {
                var td = element(i === 0 ? 'th' : 'td', null, typeof cell === 'number' ? format(cell) : cell);
                if (i === 0) td.scope = 'row';
                tr.appendChild(td);
            });
        }
        var tbody = node.createTBody();
        rows.forEach(function (cells) { addRow(tbody, cells); });
        if (footer) addRow(node.createTFoot(), footer);
        return node;
    }

    /* ---------- الرسوم ---------- */
    function destroy(key) {
        if (charts[key]) {
            charts[key].destroy();
            delete charts[key];
        }
    }

    /* يظهر البطاقة بحالتها (بيانات أو فارغة) ويعيد false إذا لم يبق ما يُرسم */
    function prepare(key, hasTable, hasChart, summary) {
        var node = card(key);
        destroy(key);
        node.querySelector('[data-empty]').hidden = hasTable;
        node.querySelector('.st-details').hidden = !hasTable;
        node.querySelector('.st-scroll').hidden = !hasChart;
        node.querySelector('[data-chart]').textContent = '';
        node.querySelector('[data-table]').textContent = '';
        var note = node.querySelector('[data-summary]');
        note.textContent = summary || '';
        note.hidden = !summary;
        return hasChart;
    }

    function draw(key, options) {
        charts[key] = new ApexCharts(card(key).querySelector('[data-chart]'), options);
        charts[key].render();
    }

    function tooltip(title, lines) {
        return '<div class="st-tooltip" dir="rtl"><strong>' + escapeHtml(title) + '</strong>' + lines.map(function (line) {
            return '<div><i style="background:' + line.color + '"></i>' + escapeHtml(line.name) + ': <b>' + format(line.value) + '</b></div>';
        }).join('') + '</div>';
    }

    function baseOptions(height, series, colors, titles) {
        var muted = css('--rec-muted');
        return {
            chart: {
                type: 'bar',
                height: height,
                background: 'transparent',
                toolbar: { show: false },
                zoom: { enabled: false },
                animations: { enabled: !reducedMotion }
            },
            theme: { mode: document.documentElement.classList.contains('rec-dark') ? 'dark' : 'light' },
            series: series,
            colors: colors,
            fill: { opacity: 1, colors: colors },
            dataLabels: { enabled: false },
            stroke: { show: true, width: series.length > 1 ? 2 : 0, colors: [css('--rec-surface')] },
            grid: { borderColor: css('--rec-line'), strokeDashArray: 0 },
            legend: {
                show: series.length > 1,
                position: 'top',
                // الأسطورة بالاتجاه العربي (home.css)، و'left' هنا تعني بداية السطر أي يمينه
                horizontalAlign: 'left',
                labels: { colors: muted },
                markers: { fillColors: colors }
            },
            tooltip: {
                shared: true,
                intersect: false,
                custom: function (context) {
                    var lines = series.map(function (item, i) {
                        return { name: item.name, value: item.data[context.dataPointIndex], color: colors[i] };
                    });
                    return tooltip(titles[context.dataPointIndex], lines);
                }
            }
        };
    }

    /* أعمدة أفقية: التسميات يمين، والعمود يمتد نحو اليسار */
    function barOptions(labels, series, colors, stacked) {
        var narrow = window.innerWidth < 640;
        var limit = narrow ? 16 : 28;
        var options = baseOptions(labels.length * 30 + (series.length > 1 ? 90 : 50), series, colors, labels);
        var axisStyle = { colors: css('--rec-muted'), fontSize: '12px' };
        options.chart.stacked = stacked;
        // الأعمدة الأفقية: التلميح على العمود نفسه (ويعرض كل أقسامه)
        options.tooltip.shared = false;
        options.tooltip.intersect = true;
        options.plotOptions = { bar: { horizontal: true, barHeight: '65%' } };
        options.xaxis = {
            categories: labels.map(safe),
            labels: { style: axisStyle, formatter: function (value) { return typeof value === 'number' ? format(Math.round(value)) : value; } },
            axisBorder: { show: false }
        };
        options.yaxis = {
            opposite: true,
            reversed: true,
            labels: {
                style: { color: css('--rec-muted'), fontSize: '12px' },
                maxWidth: narrow ? 120 : 200,
                formatter: function (value) {
                    if (typeof value !== 'string') return format(value);
                    var text = value.length > limit ? value.slice(0, limit - 1) + '…' : value;
                    // الرسم LTR: يُفرض اتجاه عربي على التسمية حتى لا تنقلب الأقواس وعلامة القص
                    return '\u202B' + text + '\u202C';
                }
            }
        };
        options.grid.xaxis = { lines: { show: true } };
        options.grid.yaxis = { lines: { show: false } };
        return options;
    }

    function monthLabel(month) {
        var parts = month.split('-');
        return Number(parts[1]) + '/' + parts[0];
    }

    function renderMonthly(rows) {
        var hasData = rows.length > 0;
        if (!prepare('monthly', hasData, hasData)) return;
        var split = rows[0].done !== null;
        // الأقدم على اليمين
        var ordered = rows.slice().reverse();
        var labels = ordered.map(function (row) { return monthLabel(row.month); });
        var series = split ? [
            { name: 'نُفذت', data: ordered.map(function (row) { return row.done; }) },
            { name: 'لم تُنفذ', data: ordered.map(function (row) { return row.total - row.done; }) }
        ] : [{ name: 'الحالات', data: ordered.map(function (row) { return row.total; }) }];
        var colors = split ? [css('--st-done'), css('--st-new')] : [css('--st-new')];
        var options = baseOptions(300, series, colors, labels);
        var axisStyle = { colors: css('--rec-muted'), fontSize: '11px' };
        options.chart.stacked = true;
        options.plotOptions = { bar: { columnWidth: '60%' } };
        options.xaxis = { categories: labels, labels: { style: axisStyle, rotate: -45 }, axisBorder: { show: false }, axisTicks: { show: false } };
        // أشهر كثيرة على شاشة ضيقة: تمرير أفقي بدل أعمدة متلاصقة
        var width = rows.length * 24 + 60;
        var scrolls = width > card('monthly').querySelector('.st-scroll').clientWidth;
        card('monthly').querySelector('[data-chart]').style.minWidth = width + 'px';
        // التمرير يبدأ من اليسار (الأحدث)، فينتقل المحور والأسطورة إليه حتى يظهرا
        options.yaxis = {
            opposite: !scrolls,
            labels: { style: { color: css('--rec-muted') }, formatter: function (value) { return format(Math.round(value)); } }
        };
        if (scrolls) options.legend.horizontalAlign = 'right';
        draw('monthly', options);
        card('monthly').querySelector('[data-table]').appendChild(table(
            split ? ['الشهر', 'الحالات', 'منها نُفذت'] : ['الشهر', 'الحالات'],
            rows.map(function (row) {
                return split ? [monthLabel(row.month), row.total, row.done] : [monthLabel(row.month), row.total];
            })
        ));
    }

    function renderBranches(rows, includesArchive) {
        var stages = Object.keys(config.stages).filter(function (key) { return includesArchive || key !== 'archived'; });
        var branches = rows.filter(function (row) { return row.id !== null && row.total > 0; });
        var none = rows.filter(function (row) { return row.id === null; })[0];
        var summary = none ? 'بلا فرع: ' + format(none.total) + ' حالة (في الجدول فقط، لا تظهر في الرسم).' : '';
        if (branches.length === 0 && rows.length > 0) summary += ' لا توجد حالات مسجلة على فرع ضمن هذا الفلتر.';

        var hasChart = prepare('branches', rows.length > 0, branches.length > 0, summary.trim());
        if (rows.length === 0) return;
        card('branches').querySelector('[data-table]').appendChild(table(
            ['الفرع'].concat(stages.map(function (key) { return config.stages[key]; }), ['الإجمالي']),
            rows.map(function (row) {
                return [row.label].concat(stages.map(function (key) { return row.counts[key]; }), [row.total]);
            })
        ));
        if (!hasChart) return;
        var series = stages.map(function (key) {
            return { name: config.stages[key], data: branches.map(function (row) { return row.counts[key]; }) };
        });
        draw('branches', barOptions(
            branches.map(function (row) { return row.label; }),
            series,
            stages.map(function (key) { return css('--st-' + key); }),
            true
        ));
    }

    function renderBars(key, rows, tableRows, summary) {
        var hasData = tableRows.length > 0;
        var hasChart = prepare(key, hasData, rows.some(function (row) { return row.count > 0; }), summary);
        if (!hasData) return;
        card(key).querySelector('[data-table]').appendChild(table(['البند', 'الحالات'], tableRows));
        if (!hasChart) return;
        draw(key, barOptions(
            rows.map(function (row) { return row.label; }),
            [{ name: 'الحالات', data: rows.map(function (row) { return row.count; }) }],
            [css('--st-new')],
            false
        ));
    }

    function renderSources(rows) {
        var used = rows.filter(function (row) { return row.count > 0; });
        renderBars('sources', used, used.map(function (row) { return [row.label, row.count]; }));
    }

    /* طبيب / عملية / مؤسسة: أعلى القيم في الرسم، والبقية في الجدول */
    function renderRanked(key, data) {
        var top = data.rows.slice(0, TOP[key]);
        var rows = data.rows.map(function (row) { return [row.label, row.count]; });
        if (data.other) rows.push(['البقية (' + format(data.groups - data.rows.length) + ')', data.other]);
        if (data.blank) rows.push(['غير محدد', data.blank]);
        var parts = [];
        if (data.groups > top.length) parts.push('الرسم لأعلى ' + top.length + ' من أصل ' + format(data.groups) + '.');
        if (data.blank) parts.push('غير محدد: ' + format(data.blank) + '.');
        renderBars(key, top, rows, parts.join(' '));
    }

    function renderConsent(data) {
        var node = card('consent');
        var content = node.querySelector('[data-content]');
        content.textContent = '';
        node.querySelector('[data-empty]').hidden = data.all.total > 0;
        if (!data.all.total) return;
        [['كل الحالات', data.all], ['الحالات المنفذة', data.done]].forEach(function (item) {
            var values = item[1];
            if (!values || !values.total) return;
            var block = element('div', 'st-meter');
            block.appendChild(element('strong', null, item[0]));
            var track = element('div', 'st-meter__track');
            track.setAttribute('role', 'meter');
            track.setAttribute('aria-label', 'نسبة الإقرار المرفوع: ' + item[0]);
            track.setAttribute('aria-valuemin', '0');
            track.setAttribute('aria-valuemax', String(values.total));
            track.setAttribute('aria-valuenow', String(values.uploaded));
            var fill = element('span');
            fill.style.width = (values.uploaded / values.total * 100) + '%';
            track.appendChild(fill);
            block.appendChild(track);
            block.appendChild(element('span', 'st-meter__text',
                'مرفوع: ' + format(values.uploaded) + ' (' + percent(values.uploaded, values.total) + ')' +
                ' · لم يُرفع: ' + format(values.missing) + ' · من ' + format(values.total)));
            content.appendChild(block);
        });
    }

    function renderMoney(data) {
        var content = card('money').querySelector('[data-content]');
        content.textContent = '';
        var tiles = element('ul', 'st-tiles st-tiles--money');
        data.fields.forEach(function (field) {
            var tile = element('li', 'st-tile');
            tile.appendChild(element('span', 'st-tile__label', field.label));
            tile.appendChild(element('b', 'st-tile__value', format(data.totals[field.key])));
            tiles.appendChild(tile);
        });
        content.appendChild(tiles);
        var wrap = element('div', 'st-table');
        wrap.appendChild(table(
            ['الصفحة'].concat(data.fields.map(function (field) { return field.label; })),
            data.stages.map(function (stage) {
                return [stage.label].concat(data.fields.map(function (field) { return stage.values[field.key]; }));
            }),
            ['الإجمالي'].concat(data.fields.map(function (field) { return data.totals[field.key]; }))
        ));
        content.appendChild(wrap);
    }

    function render(data) {
        root.querySelector('[data-total]').textContent = format(data.total);
        root.querySelectorAll('[data-stage]').forEach(function (node) {
            node.textContent = format(data.stages[node.getAttribute('data-stage')]);
        });
        root.querySelectorAll('[data-pending]').forEach(function (node) {
            node.textContent = format(data.pending[node.getAttribute('data-pending')]);
        });
        var noBranch = root.querySelector('[data-no-branch]');
        if (noBranch) {
            noBranch.hidden = !data.pending.no_branch;
            noBranch.querySelector('b').textContent = format(data.pending.no_branch);
        }
        if (data.monthly) renderMonthly(data.monthly);
        if (data.branches) renderBranches(data.branches, data.includes_archive);
        if (data.sources) renderSources(data.sources);
        ['organisations', 'doctors', 'operations'].forEach(function (key) {
            if (data[key]) renderRanked(key, data[key]);
        });
        if (data.consent) renderConsent(data.consent);
        if (data.money) renderMoney(data.money);
    }

    /* ---------- الجلب والفلاتر ---------- */
    function query() {
        var params = new URLSearchParams();
        new FormData(form).forEach(function (value, name) {
            if (value === '' || (name === 'year' && value === 'all') || (name === 'new_only' && value === '0')) return;
            params.append(name, value);
        });
        return params.toString();
    }

    function showError(message) {
        errorBox.querySelector('span').textContent = message;
        errorBox.hidden = false;
        body.classList.add('st-body--stale');
    }

    function load() {
        if (request) request.abort();
        var current = request = new AbortController();
        var search = query();
        body.setAttribute('aria-busy', 'true');
        errorBox.hidden = true;

        fetch(config.url + (search ? '?' + search : ''), {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            signal: current.signal
        }).then(function (response) {
            return response.json().then(function (data) {
                if (response.ok) return data;
                var error = new Error();
                if (response.status === 422) error.userMessage = data.message;
                if (response.status === 401 || response.status === 419) error.userMessage = 'انتهت الجلسة، حدّث الصفحة وسجل الدخول.';
                if (response.status === 403) error.userMessage = 'لا تملك صلاحية عرض الإحصائيات.';
                throw error;
            });
        }).then(function (data) {
            if (current !== request) return;
            body.classList.remove('st-body--stale');
            body.setAttribute('aria-busy', 'false');
            render(data);
        }).catch(function (error) {
            if (current !== request || error.name === 'AbortError') return;
            body.setAttribute('aria-busy', 'false');
            if (window.console) console.error(error);
            showError(error.userMessage || 'تعذر تحميل الإحصائيات.');
        });
    }

    /* السنة والفترة بديلان: اختيار أحدهما يفرغ الآخر */
    form.addEventListener('change', function (event) {
        var name = event.target.name;
        if (name === 'year' && event.target.value !== 'all') {
            if (form.elements.from_date) form.elements.from_date.value = '';
            if (form.elements.to_date) form.elements.to_date.value = '';
        }
        if ((name === 'from_date' || name === 'to_date') && event.target.value) form.elements.year.value = 'all';
        load();
    });
    form.addEventListener('reset', function () { setTimeout(load, 0); });
    form.addEventListener('submit', function (event) { event.preventDefault(); });
    document.getElementById('stRetry').addEventListener('click', load);

    load();
})();
