{{--
    Cancel-by-coin modal. Trigger buttons (class js-currency-cancel) carry:
        data-symbol, data-preview-url, data-cancel-url
--}}
<div class="modal fade" id="currencyCancelModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="currencyCancelTitle">لغو ارز</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="currencyCancelBody"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" id="currencyCancelClose">انصراف</button>
                <button type="button" class="btn btn-danger" id="currencyCancelConfirm" disabled>
                    <i class="fas fa-ban me-1"></i> تایید و لغو
                </button>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', function() {
        var modalEl = document.getElementById('currencyCancelModal');
        if (!modalEl || typeof bootstrap === 'undefined') return;

        var modal = new bootstrap.Modal(modalEl);
        var bodyEl = document.getElementById('currencyCancelBody');
        var titleEl = document.getElementById('currencyCancelTitle');
        var confirmBtn = document.getElementById('currencyCancelConfirm');
        var closeBtn = document.getElementById('currencyCancelClose');
        var csrf = '{{ csrf_token() }}';
        var statusUrlTemplate = @json(route('admin.bot.currency.cancellation.status', ['cancellation' => '__ID__']));
        var active = null;
        var pollTimer = null;
        var reloadOnClose = false;

        function toast(text, ok) {
            Toastify({
                text: text,
                duration: ok ? 3000 : 5000,
                close: true,
                gravity: 'top',
                position: 'right',
                style: { background: ok ? '#28C76F' : '#EA5455' },
            }).showToast();
        }

        function esc(v) {
            var d = document.createElement('div');
            d.textContent = v === null || v === undefined ? '' : String(v);
            return d.innerHTML;
        }

        function fmt(v, maxDec) {
            var n = parseFloat(v);
            if (!isFinite(n)) return '—';
            return n.toLocaleString('en-US', { maximumFractionDigits: maxDec === undefined ? 8 : maxDec });
        }

        function request(method, url, payload) {
            var opts = {
                method: method,
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
            };
            if (payload) {
                opts.headers['Content-Type'] = 'application/json';
                opts.body = JSON.stringify(payload);
            }
            return fetch(url, opts).then(function(res) {
                return res.text().then(function(text) {
                    var data = null;
                    try { data = text ? JSON.parse(text) : null; } catch (e) {}
                    if (!data) data = { ok: false, error: 'پاسخ نامعتبر از سرور (HTTP ' + res.status + ').' };
                    if (!res.ok && data.ok !== false) {
                        data.ok = false;
                        data.error = data.message || data.error || ('خطا (HTTP ' + res.status + ')');
                    }
                    return data;
                });
            });
        }

        function spinner(text) {
            return '<div class="text-center py-4"><div class="spinner-border text-danger" role="status"></div>' +
                '<div class="small text-muted mt-2">' + text + '</div></div>';
        }

        function renderError(message) {
            bodyEl.innerHTML = '<div class="alert alert-danger mb-0"><i class="fas fa-exclamation-triangle me-1"></i>' +
                esc(message) + '</div>';
            confirmBtn.disabled = true;
        }

        function stat(label, value, extraClass, valueId) {
            return '<div class="col-6 col-md-3"><div class="p-2 border rounded h-100 ' + (extraClass || '') + '">' +
                '<small class="text-muted d-block">' + label + '</small>' +
                '<strong class="font-number"' + (valueId ? ' id="' + valueId + '"' : '') + '>' + value + '</strong></div></div>';
        }

        var USDT = ' <small class="text-muted">USDT</small>';

        // Without profit payout a tier in profit refunds only its principal (no performance fee).
        function knownExchanges(d) {
            return (d.reference_exchanges || []).filter(function(r) { return r && r.slug; });
        }

        // Name written on the cancel/sell switches: the exchange those open
        // tiers actually sit on, when they all sit on the exchange the cancel
        // request is sent to. Otherwise the request's own exchange.
        function actionExchangeName(d) {
            var rows = knownExchanges(d);
            var cancel = d.cancel_exchange || {};
            if (rows.length === 1 && cancel.slug && rows[0].slug === cancel.slug && rows[0].name) {
                return rows[0].name;
            }
            if (cancel.name) return cancel.name;
            if (rows.length === 1 && rows[0].name) return rows[0].name;
            return 'صرافی مرجع';
        }

        function exchangeBanner(d) {
            if (!Object.prototype.hasOwnProperty.call(d, 'reference_exchanges')) return '';
            var rows = knownExchanges(d);
            var cancel = d.cancel_exchange || {};
            var cancelName = esc(cancel.name || 'صرافی مرجع');
            if (!rows.length) {
                return '<div class="alert alert-warning py-2 mb-3"><i class="fas fa-exchange-alt me-1"></i>' +
                    'صرافی مرجع این پله‌ها در رکورد سفارش ثبت نشده است. درخواست لغو به <strong>' +
                    cancelName + '</strong> فرستاده می‌شود.</div>';
            }
            if (rows.length === 1) {
                var r = rows[0];
                var name = esc(r.name);
                var text = '<strong>' + fmt(r.placed || 0, 0) + '</strong> پله فروش ثبت‌شده روی <strong>' + name + '</strong>';
                if ((r.waiting || 0) > 0) {
                    text += ' و <strong>' + fmt(r.waiting, 0) + '</strong> پله که هنوز سفارشی در ' + name + ' ندارد';
                }
                var mismatch = !!(cancel.slug && r.slug !== cancel.slug && (parseInt(r.placed, 10) || 0) > 0);
                var extra = mismatch
                    ? 'درخواست لغو به <strong>' + cancelName + '</strong> می‌رود، نه به ' + name + '.'
                    : 'با روشن کردن لغو، همین پله‌های ثبت‌شده در <strong>' + name + '</strong> لغو می‌شوند.';
                return '<div class="alert ' + (mismatch ? 'alert-warning' : 'alert-info') + ' py-2 mb-3">' +
                    '<i class="fas fa-exchange-alt me-1"></i>صرافی مرجع این سفارش‌ها: <strong>' + name + '</strong>' +
                    '<div class="mt-1">' + text + '.</div><div class="mt-1">' + extra + '</div></div>';
            }
            var list = '<ul class="mb-0 mt-1">';
            rows.forEach(function(r) {
                list += '<li><strong>' + esc(r.name) + '</strong> — ' + fmt(r.placed || 0, 0) + ' پله ثبت‌شده';
                if ((r.waiting || 0) > 0) {
                    list += '، ' + fmt(r.waiting, 0) + ' پله در انتظار ثبت';
                }
                list += '</li>';
            });
            list += '</ul>';
            return '<div class="alert alert-warning py-2 mb-3"><i class="fas fa-exchange-alt me-1"></i>' +
                'پله‌های فروش باز این کاربران روی چند صرافی مرجع است:' + list +
                '<div class="mt-1">درخواست لغو فقط به <strong>' + cancelName +
                '</strong> فرستاده می‌شود. پله‌هایی که روی صرافی دیگری هستند با این عملیات در همان صرافی لغو نمی‌شوند.</div></div>';
        }

        // row.refund is principal + net profit with the loss absorbed. gross_pnl nets
        // the row's profit and loss tiers, so row.loss is needed to apply each switch.
        function estimate(row, payProfit, deductLoss) {
            var pnl = parseFloat(row.gross_pnl) || 0;
            var loss = parseFloat(row.loss) || 0;
            var charged = deductLoss ? loss : 0;
            var applied = Math.round(((payProfit ? pnl + loss : 0) - charged) * 1e8) / 1e8 || 0;
            var pnlText = fmt(pnl, 4);
            var appliedText = fmt(applied, 4);
            return {
                pnl: pnlText === appliedText
                    ? pnlText
                    : '<s class="text-muted" title="سود/زیان بازار؛ عدد بعدی سهمی است که به کاربر می‌رسد">' + pnlText + '</s> ' + appliedText,
                pnlClass: applied > 0 ? 'text-success' : (applied < 0 ? 'text-danger' : ''),
                fee: payProfit ? row.performance_fee : 0,
                refund: (parseFloat(payProfit ? row.refund : row.principal) || 0) - charged,
            };
        }

        function renderPreview(d) {
            var t = d.totals || {};
            var sym = esc(d.currency.symbol);
            var exName = esc(actionExchangeName(d));
            var blocked = false;
            var html = '';

            if (d.running) {
                blocked = true;
                html += '<div class="alert alert-warning"><i class="fas fa-spinner fa-spin me-1"></i>' +
                    'لغو دیگری برای این ارز (#' + esc(d.running) + ') در حال اجراست.</div>';
            }
            var fl = d.in_flight || {};
            if ((fl.buys_in_flight || 0) > 0 || (fl.sells_pending || 0) > 0) {
                blocked = true;
                html += '<div class="alert alert-warning"><i class="fas fa-hourglass-half me-1"></i>' +
                    'برخی سفارش‌های ' + sym + ' هنوز در حال خرید (' + (fl.buys_in_flight || 0) + ') یا ثبت پله‌های فروش (' +
                    (fl.sells_pending || 0) + ') هستند. تا پایان پردازش، لغو امکان‌پذیر نیست.</div>';
            }
            if (!(parseFloat(d.live_price) > 0)) {
                html += '<div class="alert alert-danger py-2 small"><i class="fas fa-exclamation-triangle me-1"></i>' +
                    'قیمت لحظه‌ای ' + sym + ' در دسترس نیست؛ برآوردها ناقص است و بدون فروش در ' + exName + ' لغو اجرا نمی‌شود.</div>';
            }

            html += exchangeBanner(d);

            html += '<div class="row g-2 text-center mb-3">' +
                stat('کاربران درگیر', fmt(t.users, 0)) +
                stat('سفارش‌ها / پله‌های باز', fmt(t.orders, 0) + ' / ' + fmt(t.sell_orders, 0)) +
                stat('کل مقدار ' + sym, fmt(t.amount)) +
                stat('قیمت لحظه‌ای', fmt(d.live_price) + ' <small class="text-muted">USDT</small>') +
                stat('اصل سرمایه', fmt(t.principal, 4) + ' <small class="text-muted">USDT</small>') +
                stat('ارزش لحظه‌ای', fmt(t.current_value, 4) + ' <small class="text-muted">USDT</small>') +
                stat('کارمزد عملکرد (' + fmt(d.performance_fee_percent, 2) + '٪ از سود)', fmt(t.performance_fee, 4) + USDT,
                    'text-warning', 'ccTotalFee') +
                stat('برگشتی برآوردی به کیف پول ربات', fmt(t.refund, 4) + USDT, 'border-success', 'ccTotalRefund') +
                '</div>';

            html += '<div class="small text-muted mb-3" id="ccFormulaHint"></div>';

            var users = d.users || [];
            var showExchangeCol = users.some(function(u) { return (u.exchanges || []).length > 0; });
            if (users.length) {
                html += '<div class="table-responsive mb-3" style="max-height:280px">' +
                    '<table class="table table-sm table-bordered align-middle mb-0"><thead class="table-light"><tr>' +
                    '<th>کاربر</th>' + (showExchangeCol ? '<th>صرافی مرجع</th>' : '') +
                    '<th>سفارش / پله</th><th>مقدار</th><th>اصل سرمایه</th><th>ارزش لحظه‌ای</th>' +
                    '<th>سود/زیان</th><th>کارمزد عملکرد</th><th>برگشتی برآوردی</th></tr></thead><tbody>';
                users.forEach(function(u, i) {
                    html += '<tr>' +
                        '<td><small>' + esc(u.email || u.mobile || ('#' + u.user_id)) + '</small></td>' +
                        (showExchangeCol ? '<td>' + esc((u.exchanges || []).join('، ') || '—') + '</td>' : '') +
                        '<td class="font-number">' + u.orders_count + ' / ' + u.tiers + '</td>' +
                        '<td class="font-number">' + fmt(u.amount) + '</td>' +
                        '<td class="font-number">' + fmt(u.principal, 4) + '</td>' +
                        '<td class="font-number">' + fmt(u.current_value, 4) + '</td>' +
                        '<td class="font-number" data-cc-pnl="' + i + '"></td>' +
                        '<td class="font-number text-warning" data-cc-fee="' + i + '"></td>' +
                        '<td class="font-number text-success fw-bold" data-cc-refund="' + i + '"></td>' +
                        '</tr>';
                });
                html += '</tbody></table></div>';
            } else {
                blocked = true;
                html += '<div class="alert alert-secondary">برای این ارز پله فروش بازی در سفارش کاربران وجود ندارد.</div>';
            }

            var profitTiers = parseInt(t.profit_tiers, 10) || 0;
            html += '<div class="border rounded p-3 mb-3" style="background:rgba(0,0,0,.015)">' +
                '<h6 class="mb-3"><i class="fas fa-hand-holding-usd me-1"></i> سود پله‌های در سود</h6>' +
                '<div class="form-check form-switch mb-2">' +
                '<input class="form-check-input" type="checkbox" id="ccPayProfit" checked' + (profitTiers ? '' : ' disabled') + '>' +
                '<label class="form-check-label" for="ccPayProfit">پرداخت سود به کاربر (پس از کسر کارمزد عملکرد)</label></div>' +
                '<div class="small mt-2" id="ccProfitHint"></div>' +
                '</div>';

            // Stays available with no tier at a loss: the price can drop before the settlement.
            var lossTiers = parseInt(t.loss_tiers, 10) || 0;
            var hasPrice = parseFloat(d.live_price) > 0;
            html += '<div class="border rounded p-3 mb-3" style="background:rgba(0,0,0,.015)">' +
                '<h6 class="mb-3"><i class="fas fa-chart-line-down me-1"></i> ضرر پله‌های در ضرر</h6>' +
                '<div class="form-check form-switch mb-2">' +
                '<input class="form-check-input" type="checkbox" id="ccDeductLoss"' + (hasPrice ? '' : ' disabled') + '>' +
                '<label class="form-check-label" for="ccDeductLoss">کسر ضرر از پول برگشتی کاربر</label></div>' +
                '<div class="small mt-2" id="ccLossHint"></div>' +
                '</div>';

            html += '<div class="border rounded p-3 mb-3" style="background:rgba(0,0,0,.015)">' +
                '<h6 class="mb-3"><i class="fas fa-exchange-alt me-1"></i> تعیین تکلیف ' + sym + ' در ' + exName + '</h6>' +
                '<div class="form-check form-switch mb-2">' +
                '<input class="form-check-input" type="checkbox" id="ccCancelOnExchange">' +
                '<label class="form-check-label" for="ccCancelOnExchange">لغو همه پله‌های فروش ' + sym + ' در ' + exName + '</label></div>' +
                '<div class="form-check form-switch mb-2">' +
                '<input class="form-check-input" type="checkbox" id="ccSellOnExchange" disabled>' +
                '<label class="form-check-label" for="ccSellOnExchange">فروش ' + sym + ' در ' + exName + ' بعد از لغو پله‌ها (یک سفارش Market برای کل مقدار)</label></div>' +
                '<div class="small mt-2" id="ccModeHint"></div>' +
                '</div>';

            html += '<div class="mb-3">' +
                '<label class="form-label fw-semibold" for="ccReason">دلیل لغو <span class="text-danger">*</span></label>' +
                '<textarea class="form-control" id="ccReason" rows="3" maxlength="2000" ' +
                'placeholder="مثلاً: حذف ' + sym + ' از ' + exName + ' / توقف معاملات این ارز"></textarea>' +
                '<div class="form-text">این متن روی کارت اجرای خرید و توضیحات سیستمی هر سفارش درگیر ثبت می‌شود.</div></div>';

            html += '<div class="alert alert-warning py-2 small mb-0"><i class="fas fa-power-off me-1"></i>' +
                (d.signal_active
                    ? 'سیگنال ' + sym + ' همزمان با شروع لغو غیرفعال می‌شود تا ربات دوباره این ارز را نخرد.'
                    : 'سیگنال ' + sym + ' در حال حاضر فعال نیست.') +
                ' لغو در پس‌زمینه اجرا می‌شود و نتیجه همین‌جا نمایش داده می‌شود.</div>';

            bodyEl.innerHTML = html;

            var cancelSw = document.getElementById('ccCancelOnExchange');
            var sellSw = document.getElementById('ccSellOnExchange');
            var hint = document.getElementById('ccModeHint');

            function syncSwitches() {
                if (!cancelSw.checked) sellSw.checked = false;
                sellSw.disabled = !cancelSw.checked;
                if (sellSw.checked) {
                    hint.className = 'small mt-2 text-danger';
                    hint.innerHTML = '<i class="fas fa-info-circle me-1"></i>ابتدا پله‌های فروش باز در ' + exName + ' لغو می‌شوند، سپس مجموع ' +
                        sym + ' آزادشده با یک سفارش Market فروخته می‌شود و همه کاربران با میانگین قیمت همان فروش تسویه می‌شوند.';
                } else if (cancelSw.checked) {
                    hint.className = 'small mt-2 text-warning';
                    hint.innerHTML = '<i class="fas fa-info-circle me-1"></i>پله‌های فروش در ' + exName + ' لغو می‌شوند اما ' + sym +
                        ' در حساب ' + exName + ' باقی می‌ماند. تسویه کاربران با قیمت لحظه‌ای انجام می‌شود.';
                } else {
                    hint.className = 'small mt-2 text-muted';
                    hint.innerHTML = '<i class="fas fa-info-circle me-1"></i>هیچ ارتباطی با ' + exName + ' برقرار نمی‌شود؛ پله‌ها فقط در سیستم لغو ' +
                        'و کاربران با قیمت لحظه‌ای تسویه می‌شوند. سفارش‌های فروش در ' + exName + ' دست نمی‌خورند.';
                }
            }
            cancelSw.addEventListener('change', syncSwitches);
            sellSw.addEventListener('change', syncSwitches);
            syncSwitches();

            var profitSw = document.getElementById('ccPayProfit');
            var profitHint = document.getElementById('ccProfitHint');
            var lossSw = document.getElementById('ccDeductLoss');
            var lossHint = document.getElementById('ccLossHint');
            var formulaHint = document.getElementById('ccFormulaHint');

            function syncPnl() {
                var pay = profitSw.checked;
                var deduct = lossSw.checked;
                users.forEach(function(u, i) {
                    var e = estimate(u, pay, deduct);
                    var pnlCell = bodyEl.querySelector('[data-cc-pnl="' + i + '"]');
                    pnlCell.className = 'font-number ' + e.pnlClass;
                    pnlCell.innerHTML = e.pnl;
                    bodyEl.querySelector('[data-cc-fee="' + i + '"]').textContent = fmt(e.fee, 4);
                    bodyEl.querySelector('[data-cc-refund="' + i + '"]').textContent = fmt(e.refund, 4);
                });
                var tot = estimate(t, pay, deduct);
                document.getElementById('ccTotalFee').innerHTML = fmt(tot.fee, 4) + USDT;
                document.getElementById('ccTotalRefund').innerHTML = fmt(tot.refund, 4) + USDT;

                if (!profitTiers) {
                    profitHint.className = 'small mt-2 text-muted';
                    profitHint.innerHTML = '<i class="fas fa-info-circle me-1"></i>در حال حاضر هیچ پله‌ای از ' + sym +
                        ' در سود نیست؛ این گزینه روی برگشتی اثری ندارد.';
                } else if (pay) {
                    profitHint.className = 'small mt-2 text-success';
                    profitHint.innerHTML = '<i class="fas fa-info-circle me-1"></i>برای ' + profitTiers +
                        ' پله در سود: کارمزد عملکرد از سود کسر و باقی سود همراه اصل سرمایه به کاربر برمی‌گردد.';
                } else {
                    profitHint.className = 'small mt-2 text-warning';
                    profitHint.innerHTML = '<i class="fas fa-info-circle me-1"></i>برای ' + profitTiers +
                        ' پله در سود: فقط اصل سرمایه به کاربر برمی‌گردد؛ سودی پرداخت و کارمزد عملکردی کسر نمی‌شود.';
                }

                var lossIcon = '<i class="fas fa-info-circle me-1"></i>';
                var lossSum = '<strong class="font-number">' + fmt(t.loss, 4) + '</strong> USDT';
                if (!hasPrice) {
                    lossHint.className = 'small mt-2 text-muted';
                    lossHint.innerHTML = lossIcon + 'قیمت لحظه‌ای ' + sym + ' در دسترس نیست؛ کسر ضرر از کاربر ممکن نیست.';
                } else if (!lossTiers) {
                    lossHint.className = 'small mt-2 text-muted';
                    lossHint.innerHTML = lossIcon + 'در حال حاضر هیچ پله‌ای از ' + sym +
                        ' در ضرر نیست. اگر قیمت تسویه از قیمت خرید پایین‌تر بیاید، ' +
                        (deduct ? 'ضرر از پول برگشتی کاربر کسر می‌شود.' : 'ضرر را صرافی متقبل می‌شود.');
                } else if (deduct) {
                    lossHint.className = 'small mt-2 text-danger';
                    lossHint.innerHTML = lossIcon + 'برای ' + lossTiers + ' پله در ضرر: حدود ' + lossSum +
                        ' از پول برگشتی کاربران کسر می‌شود. مبلغ نهایی با قیمت لحظه تسویه محاسبه می‌شود.';
                } else {
                    lossHint.className = 'small mt-2 text-success';
                    lossHint.innerHTML = lossIcon + 'برای ' + lossTiers +
                        ' پله در ضرر: اصل سرمایه کامل به کاربر برمی‌گردد و حدود ' + lossSum + ' ضرر را صرافی متقبل می‌شود.';
                }

                formulaHint.innerHTML = '<i class="fas fa-calculator me-1"></i>برای هر کاربر: ' + (pay
                    ? 'اگر ارز در سود باشد، اصل سرمایه + (سود − کارمزد عملکرد) برمی‌گردد؛ '
                    : 'اگر ارز در سود باشد، فقط اصل سرمایه برمی‌گردد؛ ') + (deduct
                    ? 'اگر در ضرر باشد، اصل سرمایه − ضرر برمی‌گردد. '
                    : 'اگر در ضرر باشد، دقیقاً اصل سرمایه برمی‌گردد. ') +
                    'کارمزد شبکه و کارمزد ' + exName + ' از کاربر کسر نمی‌شود.';
            }
            profitSw.addEventListener('change', syncPnl);
            lossSw.addEventListener('change', syncPnl);
            syncPnl();

            confirmBtn.disabled = blocked;
        }

        function renderStatus(c) {
            var finished = c.finished;
            var cls = c.status === 'DONE' ? 'success' : (c.status === 'FAILED' ? 'danger' : 'warning');
            var html = '<div class="alert alert-' + cls + '">' +
                (finished ? '' : '<span class="spinner-border spinner-border-sm me-2"></span>') +
                'لغو #' + c.id + ' — ' + esc(c.currency_symbol) + ': <strong>' + esc(c.status_label) + '</strong></div>';

            if (c.error) {
                html += '<div class="alert alert-danger small">' + esc(c.error) + '</div>';
            }
            if (c.sell_error) {
                html += '<div class="alert alert-warning small"><i class="fas fa-exclamation-triangle me-1"></i>' +
                    'فروش در صرافی مرجع ناموفق بود و تسویه با قیمت لحظه‌ای انجام شد: ' + esc(c.sell_error) + '</div>';
            }
            if (c.status === 'DONE') {
                html += '<div class="row g-2 text-center">' +
                    stat('کاربران', fmt(c.users_count, 0)) +
                    stat('سفارش‌ها / پله‌های لغوشده', fmt(c.orders_count, 0) + ' / ' + fmt(c.sell_orders_count, 0)) +
                    stat('قیمت تسویه', fmt(c.settlement_price) + ' <small class="text-muted">' +
                        (c.price_source === 'market_sell' ? 'فروش واقعی' : 'لحظه‌ای') + '</small>') +
                    stat('برگشتی به کیف پول ربات', fmt(c.total_refund, 4) + ' <small class="text-muted">USDT</small>', 'border-success') +
                    '</div>';
                if (c.skipped_count > 0) {
                    html += '<div class="alert alert-warning small mt-3 mb-0">' + c.skipped_count +
                        ' پله لغو نشد (در صرافی مرجع پر شده بود یا لغو آن در صرافی ناموفق بود) و باز باقی ماند.</div>';
                }
            }
            bodyEl.innerHTML = html;
        }

        function poll(id) {
            var url = statusUrlTemplate.replace('__ID__', id);
            request('GET', url).then(function(d) {
                if (!d.ok || !d.cancellation) return;
                renderStatus(d.cancellation);
                if (d.cancellation.finished) {
                    clearInterval(pollTimer);
                    pollTimer = null;
                    closeBtn.textContent = 'بستن';
                    if (d.cancellation.status === 'DONE') {
                        toast('لغو ' + d.cancellation.currency_symbol + ' انجام شد.', true);
                    } else {
                        toast('لغو ' + d.cancellation.currency_symbol + ' ناموفق بود.', false);
                    }
                }
            });
        }

        document.querySelectorAll('.js-currency-cancel').forEach(function(btn) {
            btn.addEventListener('click', function() {
                active = { symbol: btn.dataset.symbol, cancelUrl: btn.dataset.cancelUrl };
                titleEl.textContent = 'لغو ارز ' + btn.dataset.symbol + ' در سفارش‌های همه کاربران';
                confirmBtn.classList.remove('d-none');
                confirmBtn.disabled = true;
                closeBtn.textContent = 'انصراف';
                bodyEl.innerHTML = spinner('در حال دریافت پیش‌نمایش لغو…');
                modal.show();

                request('POST', btn.dataset.previewUrl).then(function(d) {
                    if (d.ok === false) {
                        renderError(d.error || 'خطا در دریافت پیش‌نمایش لغو.');
                        return;
                    }
                    renderPreview(d);
                }).catch(function(err) {
                    renderError('ارتباط با سرور برقرار نشد: ' + (err && err.message ? err.message : String(err)));
                });
            });
        });

        confirmBtn.addEventListener('click', function() {
            if (!active) return;
            var reasonEl = document.getElementById('ccReason');
            var reason = reasonEl ? reasonEl.value.trim() : '';
            if (reason.length < 3) {
                reasonEl.classList.add('is-invalid');
                toast('نوشتن دلیل لغو الزامی است.', false);
                return;
            }
            reasonEl.classList.remove('is-invalid');

            var payload = {
                cancel_on_exchange: document.getElementById('ccCancelOnExchange').checked,
                sell_on_exchange: document.getElementById('ccSellOnExchange').checked,
                pay_profit: document.getElementById('ccPayProfit').checked,
                deduct_loss: document.getElementById('ccDeductLoss').checked,
                reason: reason,
            };

            confirmBtn.disabled = true;
            confirmBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> در حال ثبت…';

            request('POST', active.cancelUrl, payload).then(function(d) {
                if (d.ok === false) {
                    toast(d.error || 'خطا در ثبت لغو.', false);
                    confirmBtn.disabled = false;
                    return;
                }
                toast(d.message || 'لغو در صف اجرا قرار گرفت.', true);
                reloadOnClose = true;
                confirmBtn.classList.add('d-none');
                bodyEl.innerHTML = spinner('لغو در صف اجرا قرار گرفت…');
                poll(d.cancellation_id);
                pollTimer = setInterval(function() { poll(d.cancellation_id); }, 3000);
            }).catch(function(err) {
                toast('ارتباط با سرور برقرار نشد: ' + (err && err.message ? err.message : String(err)), false);
                confirmBtn.disabled = false;
            }).finally(function() {
                confirmBtn.innerHTML = '<i class="fas fa-ban me-1"></i> تایید و لغو';
            });
        });

        modalEl.addEventListener('hidden.bs.modal', function() {
            if (pollTimer) {
                clearInterval(pollTimer);
                pollTimer = null;
            }
            if (reloadOnClose) window.location.reload();
        });
    });
</script>
@endpush
