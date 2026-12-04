/**
 * Admin dashboard: the page renders instantly with skeletons, then every box
 * fetches its own endpoint in parallel and fills in as soon as its data arrives.
 */

'use strict';

(function () {
    const BASE = '/admin/dashboard/ajax';
    const REFRESH_MS = 60000;
    const DEFAULT_LOGO = '/images/coins/default.png';

    const charts = {};
    const financial = { type: 'withdrawals', period: 'all', request: 0 };

    // ---------- helpers ----------

    const $ = id => document.getElementById(id);

    const esc = value =>
        String(value ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

    const num = (value, digits = 2) =>
        Number(value || 0).toLocaleString('en-US', { maximumFractionDigits: digits });

    const usd = value => `${num(value)} <small class="dh-unit">USDT</small>`;

    const compact = value =>
        Number(value || 0).toLocaleString('en-US', { notation: 'compact', maximumFractionDigits: 1 });

    const changePill = (change, suffix = '') => {
        if (change === null || change === undefined) {
            return '<span class="dh-change dh-change-flat">—</span>';
        }
        const up = change >= 0;
        return `<span class="dh-change ${up ? 'dh-change-up' : 'dh-change-down'}">
            <i class="fa fa-arrow-${up ? 'up' : 'down'}"></i>${Math.abs(change)}%${suffix}</span>`;
    };

    const logo = (src, alt) =>
        `<img src="${esc(src || DEFAULT_LOGO)}" alt="${esc(alt)}" class="dh-coin" loading="lazy" onerror="this.onerror=null;this.src='${DEFAULT_LOGO}'">`;

    const empty = (text = 'داده‌ای برای نمایش وجود ندارد') =>
        `<div class="dh-empty"><i class="fa fa-inbox"></i><span>${text}</span></div>`;

    const errorBox = retry =>
        `<div class="dh-empty dh-error"><i class="fa fa-circle-exclamation"></i><span>خطا در بارگذاری</span>
            <button type="button" class="btn btn-sm btn-label-danger mt-2" data-retry="${retry}">تلاش مجدد</button></div>`;

    function toastError(text) {
        if (typeof Toastify !== 'function') return;
        Toastify({
            text,
            duration: 5000,
            close: true,
            gravity: 'top',
            position: 'right',
            stopOnFocus: true,
            style: { background: '#EA5455' },
        }).showToast();
    }

    async function getJson(path) {
        const response = await fetch(BASE + path, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        if (!response.ok) throw new Error(`HTTP ${response.status}`);
        return response.json();
    }

    /** Fetch → render; on failure show an inline retry and a toast. */
    async function widget(name, path, render, container) {
        try {
            render(await getJson(path));
        } catch (error) {
            console.error(`Dashboard widget "${name}" failed:`, error);
            if (container) container.innerHTML = errorBox(name);
            toastError('خطا در بارگذاری بخشی از پیشخوان');
        }
    }

    function css(variable, fallback) {
        return getComputedStyle(document.documentElement).getPropertyValue(variable).trim() || fallback;
    }

    function renderChart(key, el, options) {
        if (!el || typeof ApexCharts === 'undefined') return;
        if (charts[key]) charts[key].destroy();
        el.innerHTML = '';
        charts[key] = new ApexCharts(el, {
            ...options,
            chart: { fontFamily: 'inherit', foreColor: css('--bs-secondary-color', '#8a8d93'), toolbar: { show: false }, ...options.chart },
        });
        charts[key].render();
    }

    function sparkline(key, el, labels, series, color, formatter = v => num(v)) {
        renderChart(key, el, {
            series: [{ name: '', data: series }],
            chart: { type: 'area', height: 56, sparkline: { enabled: true }, animations: { speed: 400 } },
            stroke: { curve: 'smooth', width: 2 },
            fill: { type: 'gradient', gradient: { opacityFrom: 0.35, opacityTo: 0 } },
            colors: [color],
            xaxis: { categories: labels },
            tooltip: { x: { show: true }, y: { formatter, title: { formatter: () => '' } } },
        });
    }

    // ---------- KPIs ----------

    function loadUsers() {
        return widget('users', '/users', d => {
            $('kpi-users').innerHTML = `
                <div class="dh-kpi-value">${num(d.total, 0)}</div>
                <div class="dh-kpi-meta">
                    <span class="text-success fw-medium">+${num(d.today, 0)} امروز</span>
                    <span class="dh-sep"></span>
                    <span><span class="dh-live-dot"></span>${num(d.online, 0)} آنلاین</span>
                </div>
                <div class="dh-kpi-foot">${num(d.thisWeek, 0)} ثبت‌نام در ۷ روز ${changePill(d.change, ' نسبت به هفته قبل')}</div>`;
            sparkline('users', $('spark-users'), d.labels, d.series, '#7367F0', v => `${num(v, 0)} ثبت‌نام`);
        }, $('kpi-users'));
    }

    function loadVolume() {
        return widget('volume', '/trading-volume', d => {
            $('kpi-volume').innerHTML = `
                <div class="dh-kpi-value">${usd(d.today)}</div>
                <div class="dh-kpi-meta">
                    <span>Spot: <b>${num(d.todaySpot)}</b></span>
                    <span class="dh-sep"></span>
                    <span>OTC: <b>${num(d.todayOtc)}</b></span>
                </div>
                <div class="dh-kpi-foot">۷ روز: ${num(d.week)} ${changePill(d.change, ' نسبت به دیروز')}</div>`;
            sparkline('volume', $('spark-volume'), d.labels, d.series, '#00CFE8', v => `${num(v)} USDT`);
        }, $('kpi-volume'));
    }

    function loadRevenue() {
        return widget('revenue', '/revenue', d => {
            const sources = d.sources
                .map(s => `<span>${esc(s.label)}: <b>${num(s.value)}</b></span>`)
                .join('<span class="dh-sep"></span>');
            $('kpi-revenue').innerHTML = `
                <div class="dh-kpi-value">${usd(d.today)}</div>
                <div class="dh-kpi-meta flex-wrap">${sources}</div>
                <div class="dh-kpi-foot">۷ روز: ${num(d.week)} ${changePill(d.change, ' نسبت به دیروز')}</div>`;
            sparkline('revenue', $('spark-revenue'), d.labels, d.series, '#28C76F', v => `${num(v)} USDT`);
        }, $('kpi-revenue'));
    }

    // ---------- user assets (KPI + list) ----------

    function loadAssets() {
        return widget('assets', '/user-assets', d => {
            $('kpi-assets').innerHTML = `
                <div class="dh-kpi-value">${usd(d.total)}</div>
                <div class="dh-kpi-meta">
                    <span>${num(d.holders, 0)} کاربر دارای موجودی</span>
                </div>
                <div class="dh-kpi-foot flex-column align-items-start gap-1">
                    <span>مسدود (برداشت/سفارش): <b>${num(d.locked)}</b></span>
                    <span>کیف پول خود صرافی: <b>${num(d.exchangeTotal)}</b></span>
                </div>`;

            const list = $('user-assets');
            if (!d.currencies.length) {
                list.innerHTML = empty();
                return;
            }
            list.innerHTML = `<div class="dh-list">${d.currencies.map(c => `
                <div class="dh-list-item">
                    ${logo(c.logo, c.symbol)}
                    <div class="dh-list-main">
                        <div class="d-flex justify-content-between align-items-center">
                            <span class="fw-semibold">${esc(c.symbol)}</span>
                            <span class="fw-semibold font-number">${usd(c.usdt)}</span>
                        </div>
                        <div class="d-flex justify-content-between text-muted small">
                            <span class="font-number">${esc(c.amount)} ${esc(c.symbol)} · ${num(c.holders, 0)} نفر</span>
                            <span>${c.share}%</span>
                        </div>
                        <div class="dh-bar"><span style="width:${Math.max(c.share, 1)}%"></span></div>
                    </div>
                </div>`).join('')}</div>`;
        }, $('user-assets'));
    }

    // ---------- action center ----------

    function loadActions() {
        return widget('actions', '/pending-actions', d => {
            const total = $('actions-total');
            total.textContent = d.total ? `${num(d.total, 0)} مورد` : 'همه چیز مرتب است';
            total.className = `badge rounded-pill ${d.total ? 'bg-danger' : 'bg-label-success'}`;

            if (!d.groups.length) {
                $('actions-list').innerHTML = empty('موردی برای نمایش با دسترسی شما وجود ندارد');
                return;
            }

            $('actions-list').innerHTML = d.groups.map(g => {
                const active = g.count > 0;
                return `
                <button type="button" class="dh-action ${active ? 'is-active' : ''}" data-action-type="${esc(g.type)}" ${active ? '' : 'disabled'}>
                    <span class="dh-icon dh-icon-sm bg-label-${active ? esc(g.color) : 'secondary'}"><i class="fa ${esc(g.icon)}"></i></span>
                    <span class="dh-action-text">
                        <span class="dh-action-label">${esc(g.label)}</span>
                        <span class="dh-action-hint">${esc(g.hint)}</span>
                    </span>
                    ${active
                        ? `<span class="badge rounded-pill bg-${esc(g.color)} dh-action-count">${num(g.count, 0)}</span><i class="fa fa-chevron-left dh-action-arrow"></i>`
                        : '<i class="fa fa-circle-check text-success"></i>'}
                </button>`;
            }).join('');
        }, $('actions-list'));
    }

    async function openAction(type) {
        const modalEl = $('dh-action-modal');
        const body = $('dh-action-body');
        $('dh-action-title').textContent = 'در حال بارگذاری…';
        body.innerHTML = Array(4).fill('<div class="dh-skeleton-row"><span class="dh-skeleton"></span></div>').join('');
        bootstrap.Modal.getOrCreateInstance(modalEl).show();

        try {
            const d = await getJson(`/pending-actions/${encodeURIComponent(type)}`);
            $('dh-action-title').textContent = `${d.label} (${num(d.total, 0)})`;
            $('dh-action-all').href = d.url;

            if (!d.items.length) {
                body.innerHTML = empty('موردی وجود ندارد');
                return;
            }

            const more = d.total > d.items.length
                ? `<div class="text-center text-muted small mt-3">${num(d.items.length, 0)} مورد از ${num(d.total, 0)} مورد نمایش داده شده است.</div>`
                : '';

            body.innerHTML = `<div class="dh-items">${d.items.map(item => `
                <a class="dh-item" href="${esc(item.url)}" target="_blank" rel="noopener">
                    ${item.logo ? logo(item.logo, item.symbol) : '<span class="dh-icon dh-icon-sm bg-label-primary"><i class="fa fa-ticket"></i></span>'}
                    <div class="dh-item-main">
                        <div class="dh-item-top">
                            <span class="fw-semibold">${esc(item.title)}</span>
                            <span class="badge bg-label-${esc(item.status_color)}">${esc(item.status)}</span>
                        </div>
                        <div class="dh-item-sub">
                            <span>${esc(item.subtitle)}</span>
                            ${item.amount !== null ? `<span class="font-number fw-medium">${esc(item.amount)} ${esc(item.symbol)}</span>` : ''}
                        </div>
                        ${item.reason ? `<div class="dh-item-reason"><i class="fa fa-circle-info"></i>${esc(item.reason)}</div>` : ''}
                    </div>
                    <span class="dh-item-time">${esc(item.time)}</span>
                </a>`).join('')}</div>${more}`;
        } catch (error) {
            console.error('Pending action items failed:', error);
            $('dh-action-title').textContent = 'خطا';
            body.innerHTML = empty('خطا در بارگذاری جزئیات');
            toastError('خطا در بارگذاری جزئیات اقدامات در انتظار');
        }
    }

    // ---------- cash flow ----------

    function loadCashFlow() {
        return widget('cashflow', '/cash-flow', d => {
            const netClass = d.totalNet >= 0 ? 'text-success' : 'text-danger';
            $('cashflow-totals').innerHTML = `
                <div><span class="dh-dot bg-success"></span>واریز <b>${num(d.totalDeposits)}</b></div>
                <div><span class="dh-dot bg-danger"></span>برداشت <b>${num(d.totalWithdrawals)}</b></div>
                <div><span class="dh-dot bg-primary"></span>خالص <b class="${netClass}">${num(d.totalNet)}</b></div>`;

            renderChart('cashflow', $('cashflow-chart'), {
                series: [
                    { name: 'واریز', type: 'column', data: d.deposits },
                    { name: 'برداشت', type: 'column', data: d.withdrawals },
                    { name: 'خالص', type: 'line', data: d.net },
                ],
                chart: { height: 300, type: 'line' },
                colors: ['#28C76F', '#EA5455', '#7367F0'],
                plotOptions: { bar: { columnWidth: '55%', borderRadius: 4 } },
                stroke: { width: [0, 0, 3], curve: 'smooth' },
                dataLabels: { enabled: false },
                legend: { show: false }, // the header strip is the legend
                grid: { borderColor: css('--bs-border-color', '#eee'), strokeDashArray: 4 },
                xaxis: { categories: d.labels },
                yaxis: { labels: { formatter: v => compact(v) } },
                tooltip: { shared: true, intersect: false, y: { formatter: v => `${num(v)} USDT` } },
            });
        }, $('cashflow-chart'));
    }

    // ---------- top pairs ----------

    function pairList(container, pairs, color) {
        if (!pairs.length) {
            container.innerHTML = empty('در ۷ روز اخیر معامله‌ای ثبت نشده');
            return;
        }
        container.innerHTML = `<div class="dh-list">${pairs.map((p, i) => `
            <div class="dh-list-item">
                <span class="dh-rank bg-label-${color}">${i + 1}</span>
                ${logo(p.logo, p.base)}
                <div class="dh-list-main">
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="fw-semibold">${esc(p.pair)}</span>
                        <span class="fw-semibold font-number">${usd(p.volume)}</span>
                    </div>
                    <div class="text-muted small">${num(p.trades, 0)} معامله</div>
                    <div class="dh-bar dh-bar-${color}"><span style="width:${Math.max(p.share, 2)}%"></span></div>
                </div>
            </div>`).join('')}</div>`;
    }

    function loadPairs() {
        return widget('pairs', '/top-trading-pairs', d => {
            pairList($('top-spot-pairs'), d.spotPairs, 'primary');
            pairList($('top-otc-pairs'), d.otcPairs, 'success');
        }, $('top-spot-pairs'));
    }

    // ---------- OTC split ----------

    function loadOtcSplit() {
        return widget('otc-split', '/otc-split', d => {
            const el = $('otc-split');
            if (!d.buy.count && !d.sell.count) {
                el.innerHTML = empty('در ۷ روز اخیر معامله OTC ثبت نشده');
                return;
            }
            el.innerHTML = `
                <div id="otc-split-chart"></div>
                <div class="dh-split">
                    <div><span class="dh-dot" style="background:#00CFE8"></span>خرید<b class="font-number">${num(d.buy.count, 0)}</b><small>${num(d.buy.volume)} USDT</small></div>
                    <div><span class="dh-dot" style="background:#7367F0"></span>فروش<b class="font-number">${num(d.sell.count, 0)}</b><small>${num(d.sell.volume)} USDT</small></div>
                </div>`;
            renderChart('otc-split', $('otc-split-chart'), {
                series: [d.buy.count, d.sell.count],
                labels: ['خرید', 'فروش'],
                chart: { type: 'donut', height: 210 },
                colors: ['#00CFE8', '#7367F0'],
                legend: { show: false },
                dataLabels: { enabled: false },
                stroke: { width: 0 },
                plotOptions: {
                    pie: {
                        donut: {
                            size: '72%',
                            labels: {
                                show: true,
                                value: { formatter: v => num(v, 0) },
                                total: { show: true, label: 'معاملات', formatter: w => num(w.globals.seriesTotals.reduce((a, b) => a + b, 0), 0) },
                            },
                        },
                    },
                },
            });
        }, $('otc-split'));
    }

    // ---------- financial summary ----------

    function loadFinancial() {
        const container = $('financial-content');
        const request = ++financial.request;
        container.classList.add('dh-loading');

        return widget('financial', `/financial-summary?type=${financial.type}&period=${financial.period}`, d => {
            if (request !== financial.request) return; // a newer tab/period was chosen meanwhile
            container.classList.remove('dh-loading');

            if (!d.items.length) {
                container.innerHTML = empty('در این بازه داده‌ای ثبت نشده');
                return;
            }

            container.innerHTML = `
                <div class="dh-stat-strip mb-3">
                    <div>ارزش کل <b>${usd(d.total)}</b></div>
                    <div>تعداد رکورد <b>${num(d.count, 0)}</b></div>
                    <div>تعداد ارز <b>${num(d.items.length, 0)}</b></div>
                </div>
                <div class="dh-table-wrap">
                    <table class="table dh-table mb-0">
                        <thead><tr><th>ارز</th><th>مقدار</th><th>ارزش (USDT)</th><th>تعداد</th><th class="dh-share-col">سهم</th></tr></thead>
                        <tbody>${d.items.map(i => `
                            <tr>
                                <td><div class="d-flex align-items-center gap-2">${logo(i.logo, i.symbol)}<span class="fw-semibold">${esc(i.symbol)}</span></div></td>
                                <td class="font-number">${esc(i.amount)}</td>
                                <td class="font-number fw-medium">${num(i.usdt)}</td>
                                <td class="font-number">${num(i.count, 0)}</td>
                                <td class="dh-share-col"><div class="d-flex align-items-center gap-2"><div class="dh-bar flex-grow-1"><span style="width:${Math.max(i.share, 1)}%"></span></div><small class="font-number">${i.share}%</small></div></td>
                            </tr>`).join('')}
                        </tbody>
                    </table>
                </div>`;
        }, container);
    }

    function bindFinancialControls() {
        $('financial-tabs').addEventListener('click', e => {
            const tab = e.target.closest('[data-type]');
            if (!tab || tab.classList.contains('active')) return;
            document.querySelectorAll('#financial-tabs .dh-tab').forEach(t => t.classList.toggle('active', t === tab));
            financial.type = tab.dataset.type;
            loadFinancial();
        });

        $('financial-period').addEventListener('click', e => {
            const button = e.target.closest('[data-period]');
            if (!button || button.classList.contains('active')) return;
            document.querySelectorAll('#financial-period .btn').forEach(b => b.classList.toggle('active', b === button));
            financial.period = button.dataset.period;
            loadFinancial();
        });
    }

    // ---------- boot ----------

    const loaders = {
        users: loadUsers,
        volume: loadVolume,
        revenue: loadRevenue,
        assets: loadAssets,
        actions: loadActions,
        cashflow: loadCashFlow,
        pairs: loadPairs,
        'otc-split': loadOtcSplit,
        financial: loadFinancial,
    };

    function loadAll() {
        Object.values(loaders).forEach(load => load());
    }

    function refreshLive() {
        if (document.hidden) return;
        loadUsers();
        loadVolume();
        loadRevenue();
        loadActions();
    }

    function boot() {
        bindFinancialControls();

        document.addEventListener('click', e => {
            const retry = e.target.closest('[data-retry]');
            if (retry && loaders[retry.dataset.retry]) loaders[retry.dataset.retry]();

            const action = e.target.closest('[data-action-type]');
            if (action && !action.disabled) openAction(action.dataset.actionType);
        });

        $('dh-refresh').addEventListener('click', loadAll);

        loadAll();
        setInterval(refreshLive, REFRESH_MS);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
