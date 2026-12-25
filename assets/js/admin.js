/* WP Dorna — admin behaviour. Vanilla JS, one module per screen. */
(function () {
    'use strict';

    var cfg = window.wpDorna;
    if (!cfg) {
        return;
    }

    var t = cfg.i18n;

    function fa(n) {
        return Number(n || 0).toLocaleString('fa-IR');
    }

    function $(selector, root) {
        return (root || document).querySelector(selector);
    }

    function $all(selector, root) {
        return Array.prototype.slice.call((root || document).querySelectorAll(selector));
    }

    function sleep(ms) {
        return new Promise(function (resolve) { setTimeout(resolve, ms); });
    }

    /** POSTs to admin-ajax; resolves {ok, data}, rejects with a readable message. */
    function post(action, data) {
        var body = new FormData();
        body.append('action', 'wp_dorna_' + action);
        body.append('nonce', cfg.nonce);
        Object.keys(data || {}).forEach(function (key) { body.append(key, data[key]); });

        return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (response) { return response.json(); })
            .then(function (json) { return { ok: !!json.success, data: json.data || {} }; })
            .catch(function () { throw new Error(t.networkError); });
    }

    function say(element, text, tone) {
        if (!element) {
            return;
        }
        element.hidden = !text;
        element.textContent = text || '';
        element.style.color = tone === 'bad' ? 'var(--bad)' : (tone === 'good' ? 'var(--good)' : '');
    }

    function setProgress(root, percent) {
        var bar = $('.wpd-progress', root);
        if (!bar) {
            return;
        }
        bar.setAttribute('aria-valuenow', percent);
        $('.wpd-progress__fill', bar).style.width = percent + '%';
        $('.wpd-progress__label', root).textContent = fa(percent) + '٪';
    }

    /* ───────────── full sync ───────────── */
    function fullSync() {
        var root = $('#wpd-fs');
        if (!root || !cfg.fullSync) {
            return;
        }

        var state = cfg.fullSync;
        var timer = null;
        var busy = false;

        var tones = { running: 'info', completed: 'good', paused: 'warn', failed: 'bad' };
        var visible = {
            start: ['idle', 'completed', 'cancelled'],
            pause: ['running'],
            resume: ['paused', 'failed'],
            cancel: ['running', 'paused', 'failed']
        };

        function eta(s) {
            if (s.status !== 'running' || !s.pages_left) {
                return '';
            }
            return 'زمان باقی‌مانده: حدود ' + fa(Math.max(1, Math.ceil(s.pages_left * (s.delay + 1) / 60))) + ' دقیقه';
        }

        function note(s) {
            var parts = [];
            if (s.status === 'running' && s.consecutive_errors > 0) {
                parts.push('خطایی در سینک رخ داد؛ بعد از چند لحظه دوباره تلاش می‌شود (' + fa(s.consecutive_errors) + ' از ۵).');
            }
            if (s.status === 'failed' && s.last_error) {
                parts.push('آخرین خطا: ' + s.last_error + ' — بعد از رفع مشکل «ادامه» را بزنید.');
            }
            if (s.status === 'completed') {
                parts.push('از این به بعد تغییرات هر دقیقه به‌صورت خودکار دریافت می‌شود.');
            }
            if (s.stock_held > 0) {
                parts.push('موجودی ' + fa(s.stock_held) + ' کالا به‌دلیل سفارش‌های هنوز ارسال‌نشده به درنا تغییر نکرد.');
            }
            if (s.inactive > 0) {
                parts.push(fa(s.inactive) + ' کالا در درنا غیرفعال است و تغییری نکرد.');
            }
            return parts.join(' ');
        }

        function render(s) {
            $('#wpd-fs-status').textContent = t.states[s.status] || s.status;
            $('#wpd-fs-badge').className = 'wpd-badge is-' + (tones[s.status] || 'mut');
            $('#wpd-fs-eta').textContent = eta(s);
            setProgress(root, s.percent);

            ['checked', 'total', 'updated', 'unchanged', 'missing', 'failed'].forEach(function (key) {
                $('#wpd-fs-' + key).textContent = fa(s[key]);
            });

            say($('#wpd-fs-note'), note(s));

            $all('[data-fs]', root).forEach(function (button) {
                button.hidden = visible[button.getAttribute('data-fs')].indexOf(s.status) === -1;
            });

            var errors = $('#wpd-fs-errors');
            errors.textContent = '';
            (s.errors || []).forEach(function (line) {
                var li = document.createElement('li');
                li.textContent = line;
                errors.appendChild(li);
            });

            var issues = s.link_issues || [];
            $('#wpd-fs-issues').hidden = !issues.length;
            $('#wpd-fs-issues-count').textContent = fa(issues.length);
            var issueList = $('#wpd-fs-issues-list');
            issueList.textContent = '';
            issues.forEach(function (item) {
                var li = document.createElement('li');
                var link = document.createElement('a');
                link.href = 'post.php?post=' + encodeURIComponent(item.woo_product_id) + '&action=edit';
                link.textContent = item.sku || ('محصول ' + fa(item.woo_product_id));
                li.appendChild(link);
                var reasons = {
                    duplicate_sku: 'این کد برای چند محصول سایت ثبت شده؛ کدها را بررسی کنید تا هر کالا یکتا باشد.',
                    write_failed: 'بروزرسانی این محصول انجام نشد؛ گزارش‌های افزونه و وضعیت محصول را بررسی کنید.',
                    product_missing: 'کالا در کسب‌وکار متصل پیدا نشد؛ وجود کالا و اتصال سایت را بررسی کنید.',
                    sku_mismatch: 'کد کالا در درنا با کد ارسال‌شده فرق دارد؛ کد محصول را بررسی کنید.',
                    group_mismatch: 'گروه ثبت‌شده برای کالا در درنا با سایت تفاوت دارد؛ گروه کالا را بررسی کنید.',
                    local_product_link: 'این مدل در سایت به کالای دیگری در درنا وصل است؛ اتصال قبلی را بررسی کنید.',
                    local_group_link: 'گروه ثبت‌شده روی محصول سایت با گروه کالا در درنا فرق دارد؛ اتصال گروه را بررسی کنید.',
                    product_or_sku: 'کد کالا با درنا یکسان نیست یا کالا دیگر در دسترس نیست؛ کد و کالای متناظر را بررسی کنید.',
                    group: 'گروه این کالا با درنا یکسان نیست؛ گروه و مدل کالا را بررسی کنید.',
                    duplicate_product: 'این کالای درنا چند بار در اتصال‌ها دیده شده؛ اتصال تکراری را بررسی کنید.',
                    duplicate_site_product: 'این محصول سایت به چند کالا پیشنهاد شده؛ اتصال تکراری را بررسی کنید.',
                    product_link: 'کالای درنا قبلاً به محصول یا مدل دیگری در سایت وصل شده است؛ اتصال قبلی را بررسی کنید.',
                    target_link: 'مدل سایت قبلاً به کالای دیگری در درنا وصل شده است؛ اتصال قبلی را بررسی کنید.',
                    group_link: 'گروه کالا قبلاً به محصول دیگری در سایت وصل شده است؛ اتصال گروه را بررسی کنید.',
                    group_batch: 'گروه کالا به بیش از یک محصول سایت اشاره می‌کند؛ اتصال گروه را بررسی کنید.',
                    existing_link: 'این کالا یا گروه آن اتصال دیگری دارد؛ اتصال قبلی را بررسی و در صورت نیاز اصلاح کنید.'
                };
                var detail = item.existing_woo_product_id ? ' شناسه محصول سایت: ' + fa(item.existing_woo_product_id) : '';
                detail += item.existing_woo_variation_id ? '، شناسه مدل: ' + fa(item.existing_woo_variation_id) : '';
                detail += item.existing_dorna_product_id ? ' شناسه کالای درنا: ' + fa(item.existing_dorna_product_id) : '';
                detail += item.expected_dorna_group_id ? ' شناسه گروه درنا: ' + fa(item.expected_dorna_group_id) : '';
                detail += item.expected_sku ? ' کد کالا در درنا: ' + item.expected_sku : '';
                li.appendChild(document.createTextNode(' — ' + (reasons[item.reason] || reasons.existing_link) + detail));
                issueList.appendChild(li);
            });

            var report = $('#wpd-fs-report');
            report.hidden = !(s.status === 'completed' && s.not_in_dorna > 0);
            $('#wpd-fs-report-count').textContent = fa(s.not_in_dorna);
            $('#wpd-fs-report-list').value = (s.not_in_dorna_skus || []).join('\n');

            schedule();
        }

        function schedule() {
            if (state.status === 'running' && !timer) {
                // The server paces the calls itself; an early tick is a no-op.
                timer = setInterval(function () { request('tick'); }, Math.max(2, state.delay) * 1000);
            } else if (state.status !== 'running' && timer) {
                clearInterval(timer);
                timer = null;
            }
        }

        function request(command) {
            if (busy) {
                return;
            }
            busy = true;

            post('full_sync', { command: command }).then(function (result) {
                if (result.ok) {
                    state = result.data;
                    render(state);
                } else {
                    window.alert(result.data.message);
                }
            }).catch(function (error) {
                say($('#wpd-fs-note'), error.message + ' سینک در پس‌زمینه ادامه دارد.', 'bad');
            }).then(function () { busy = false; });
        }

        $all('[data-fs]', root).forEach(function (button) {
            button.addEventListener('click', function () {
                var command = button.getAttribute('data-fs');
                if (command === 'cancel' && !window.confirm(t.confirmCancel)) {
                    return;
                }
                request(command);
            });
        });

        render(state);
    }

    /* ───────────── import ───────────── */
    function importer() {
        var root = $('#wpd-import');
        if (!root) {
            return;
        }

        var scanButton = $('[data-import="scan"]', root);
        var runButton = $('[data-import="run"]', root);
        var note = $('#wpd-import-note');
        var progress = $('#wpd-import-progress');
        var tableBox = $('#wpd-import-table');
        var rows = $('#wpd-import-rows');
        var empty = $('#wpd-import-empty');
        var products = [];
        var SHOWN = 200;

        function bar(percent) {
            progress.hidden = false;
            $('#wpd-import-fill').style.width = percent + '%';
            $('#wpd-import-percent').textContent = fa(percent) + '٪';
            $('.wpd-progress', progress).setAttribute('aria-valuenow', percent);
        }

        function cell(text) {
            var td = document.createElement('td');
            td.textContent = text;
            return td;
        }

        function drawRows() {
            rows.textContent = '';
            products.slice(0, SHOWN).forEach(function (product) {
                var tr = document.createElement('tr');
                var sku = cell(product.sku);
                sku.setAttribute('dir', 'ltr');
                sku.style.textAlign = 'right';
                tr.appendChild(cell(product.name));
                tr.appendChild(sku);
                tr.appendChild(cell(product.stock === null ? '—' : fa(product.stock)));
                var state = cell('در انتظار');
                state.setAttribute('data-sku-state', product.sku);
                tr.appendChild(state);
                rows.appendChild(tr);
            });

            if (products.length > SHOWN) {
                var tr = document.createElement('tr');
                var td = cell('و ' + fa(products.length - SHOWN) + ' کالای دیگر');
                td.colSpan = 4;
                tr.appendChild(td);
                rows.appendChild(tr);
            }
        }

        function setRowState(sku, text) {
            var el = $all('[data-sku-state]', rows).filter(function (node) {
                return node.getAttribute('data-sku-state') === sku;
            })[0];
            if (el) {
                el.textContent = text;
            }
        }

        async function scan() {
            scanButton.disabled = true;
            runButton.hidden = true;
            tableBox.hidden = true;
            empty.hidden = true;
            say(note, 'در حال بررسی کالاهای درنا…');

            var page = 1;
            var last = 1;

            try {
                while (page <= last) {
                    var result = await post('import_scan', { page: page });
                    if (!result.ok) {
                        say(note, result.data.message, 'bad');
                        scanButton.disabled = false;
                        return;
                    }
                    last = Math.max(1, result.data.last_page);
                    bar(Math.floor((page / last) * 100));
                    say(note, 'صفحه ' + fa(page) + ' از ' + fa(last) + ' — ' + fa(result.data.queued) + ' کالای جدید پیدا شد');
                    page++;
                    if (page <= last) {
                        await sleep(1500); // gentle on Dorna's server
                    }
                }

                var list = await post('import_list');
                products = list.data.products || [];
            } catch (error) {
                say(note, error.message, 'bad');
                scanButton.disabled = false;
                return;
            }

            scanButton.disabled = false;
            progress.hidden = true;

            if (!products.length) {
                say(note, '');
                empty.hidden = false;
                return;
            }

            say(note, fa(products.length) + ' کالای جدید آماده‌ی ورود است.');
            drawRows();
            tableBox.hidden = false;
            runButton.hidden = false;
        }

        async function run() {
            runButton.disabled = true;
            scanButton.disabled = true;
            var done = 0;
            var failed = 0;

            for (var i = 0; i < products.length; i++) {
                var product = products[i];
                setRowState(product.sku, 'در حال ورود…');
                try {
                    var result = await post('import_product', { sku: product.sku });
                    if (result.ok) {
                        done++;
                        setRowState(product.sku, 'وارد شد ✓');
                    } else {
                        failed++;
                        setRowState(product.sku, result.data.message);
                    }
                } catch (error) {
                    failed++;
                    setRowState(product.sku, error.message);
                }
                bar(Math.floor(((i + 1) / products.length) * 100));
            }

            say(note, fa(done) + ' کالا وارد شد' + (failed ? ' و ' + fa(failed) + ' مورد ناموفق بود.' : '.') + ' کالاها پیش‌نویس هستند؛ بعد از بررسی منتشر کنید.', failed ? '' : 'good');
            runButton.hidden = true;
            scanButton.disabled = false;
        }

        scanButton.addEventListener('click', scan);
        runButton.addEventListener('click', run);
    }

    /* ───────────── orders ───────────── */
    function orders() {
        function sendOne(id) {
            return post('send_order', { order_id: id });
        }

        $all('[data-orders="retry"]').forEach(function (button) {
            button.addEventListener('click', function () {
                var row = button.closest('tr');
                var cellState = $('[data-state]', row);
                button.disabled = true;
                button.textContent = t.sending;

                sendOne(button.getAttribute('data-order-id')).then(function (result) {
                    if (result.ok) {
                        window.location.reload();
                        return;
                    }
                    button.disabled = false;
                    button.textContent = 'ارسال دوباره';
                    var reason = document.createElement('span');
                    reason.className = 'wpd-sub';
                    reason.style.color = 'var(--bad)';
                    reason.textContent = result.data.message;
                    cellState.appendChild(reason);
                }).catch(function (error) {
                    button.disabled = false;
                    button.textContent = 'ارسال دوباره';
                    window.alert(error.message);
                });
            });
        });

        var all = $('[data-orders="retry-all"]');
        if (all) {
            all.addEventListener('click', async function () {
                var note = $('#wpd-orders-note');
                all.disabled = true;
                try {
                    var list = await post('unsent_orders');
                    var ids = list.data.ids || [];
                    var ok = 0;
                    for (var i = 0; i < ids.length; i++) {
                        say(note, 'در حال ارسال سفارش ' + fa(i + 1) + ' از ' + fa(ids.length) + '…');
                        var result = await sendOne(ids[i]);
                        ok += result.ok ? 1 : 0;
                        await sleep(1000); // one invoice per second
                    }
                    say(note, fa(ok) + ' از ' + fa(ids.length) + ' سفارش ثبت شد.', ok === ids.length ? 'good' : '');
                    await sleep(1200);
                    window.location.reload();
                } catch (error) {
                    say(note, error.message, 'bad');
                    all.disabled = false;
                }
            });
        }

        $all('[data-orders="send-box"]').forEach(function (button) {
            button.addEventListener('click', function () {
                var message = $('[data-box-message]', button.parentNode);
                button.disabled = true;
                button.textContent = t.sending;

                sendOne(button.getAttribute('data-order-id')).then(function (result) {
                    if (result.ok) {
                        window.location.reload();
                        return;
                    }
                    button.disabled = false;
                    button.textContent = t.send;
                    say(message, result.data.message, 'bad');
                }).catch(function (error) {
                    button.disabled = false;
                    button.textContent = t.send;
                    say(message, error.message, 'bad');
                });
            });
        });
    }

    /* ───────────── product, settings, logs ───────────── */
    function misc() {
        $all('[data-product-sync]').forEach(function (button) {
            var box = button.closest('[data-immediate-sync]');
            var dialog = $('[data-sync-dialog]', box);
            var confirm = $('[data-sync-confirm]', box);
            var cancel = $('[data-sync-cancel]', box);
            var close = $('[data-sync-close]', box);
            var intro = $('[data-sync-intro]', box);
            var resultBox = $('[data-sync-result]', box);
            var message = $('[data-sync-message]', box);
            var summaryBox = $('[data-sync-summary]', box);
            var reloadHint = $('[data-sync-reload-hint]', box);
            var conflictBox = $('[data-link-conflict]', box);
            var details = $('[data-link-details]', box);
            var replace = $('[data-link-replace]', box);
            var initialConfirm = confirm.textContent;
            var initialCancel = cancel.textContent;
            var conflict = null;
            var busy = false;
            var mustReload = false;

            function closeOrReload() {
                if (busy) { return; }
                if (mustReload) { window.location.reload(); return; }
                dialog.close();
                button.focus();
            }
            function showResult(text, summary, error, uncertain) {
                summary = summary || {};
                resultBox.hidden = false;
                resultBox.classList.toggle('is-error', !!error);
                message.textContent = text || '';
                summaryBox.textContent = '';
                var counts = [
                    ['updated', t.syncUpdated],
                    ['stock_held', t.syncStockHeld],
                    ['stock_missing', t.syncStockMissing]
                ];
                counts.forEach(function (entry) {
                    var count = Number(summary[entry[0]] || 0);
                    if (!count) { return; }
                    var line = document.createElement('p');
                    line.textContent = entry[1] + ': ' + fa(count);
                    summaryBox.appendChild(line);
                });
                mustReload = !!uncertain || Number(summary.updated || 0) > 0;
                reloadHint.hidden = !mustReload;
                reloadHint.textContent = mustReload ? t.syncReloadHint : '';
                cancel.textContent = mustReload ? t.syncReload : initialCancel;
                cancel.classList.toggle('is-primary', mustReload);
                cancel.classList.toggle('is-ghost', !mustReload);
                confirm.hidden = mustReload || !!conflict;
                if (mustReload) { cancel.focus(); }
            }
            function sync(confirmed) {
                var data = { product_id: button.getAttribute('data-product-sync') };
                if (confirmed && conflict) { data.confirmation = conflict.confirmation; }
                busy = true;
                confirm.disabled = true;
                cancel.disabled = true;
                close.disabled = true;
                replace.disabled = true;
                confirm.textContent = t.syncing;
                post('sync_product', data).then(function (result) {
                    busy = false;
                    confirm.disabled = false;
                    cancel.disabled = false;
                    close.disabled = false;
                    replace.disabled = false;
                    confirm.textContent = initialConfirm;
                    conflict = result.ok ? null : (result.data.conflict || null);
                    conflictBox.hidden = !conflict;
                    if (conflict) {
                        var rows = (conflict.changes || []).map(function (change) {
                            var oldName = change.old_name || t.unknownProduct;
                            var oldSku = change.old_sku ? ' (' + change.old_sku + ')' : '';
                            var newName = change.new_name || t.unknownProduct;
                            return t.currentProduct + ': ' + oldName + oldSku + ' — ' + t.productId + ' ' + change.old_id + '\n'
                                + t.newProduct + ': ' + newName + ' (' + change.new_sku + ') — ' + t.productId + ' ' + change.new_id;
                        });
                        (conflict.moves || []).forEach(function (move) {
                            rows.push(t.productCode + ' ' + move.sku + ' — ' + t.oldVariation + ': ' + fa(move.old_variation_id) + '، ' + t.newVariation + ': ' + fa(move.new_variation_id));
                        });
                        if (conflict.old_group && conflict.old_group !== conflict.new_group) {
                            rows.push(t.groupChanged + ': ' + conflict.old_group + ' → ' + (conflict.new_group || '—'));
                        }
                        details.textContent = rows.join('\n\n');
                    }
                    intro.hidden = result.ok;
                    showResult(result.data.message, result.data.summary, !result.ok, result.ok && !result.data.summary);
                }).catch(function () {
                    busy = false;
                    confirm.disabled = false;
                    cancel.disabled = false;
                    close.disabled = false;
                    replace.disabled = false;
                    confirm.textContent = initialConfirm;
                    conflict = null;
                    conflictBox.hidden = true;
                    showResult(t.syncUncertain, {}, true, true);
                });
            }
            button.addEventListener('click', function () {
                conflict = null;
                mustReload = false;
                intro.hidden = false;
                resultBox.hidden = true;
                conflictBox.hidden = true;
                confirm.hidden = false;
                cancel.textContent = initialCancel;
                cancel.classList.remove('is-primary');
                cancel.classList.add('is-ghost');
                dialog.showModal();
                confirm.focus();
            });
            confirm.addEventListener('click', function () { sync(false); });
            replace.addEventListener('click', function () { sync(true); });
            cancel.addEventListener('click', closeOrReload);
            close.addEventListener('click', closeOrReload);
            dialog.addEventListener('cancel', function (event) { event.preventDefault(); closeOrReload(); });
            dialog.addEventListener('click', function (event) {
                if (event.target !== dialog || busy) { return; }
                var bounds = dialog.getBoundingClientRect();
                if (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom) { closeOrReload(); }
            });
        });

        // WooCommerce loads variations asynchronously; place the control immediately below each SKU.
        function placeVariationLinks(root) {
            $all('[data-variation-link]', root).forEach(function (box) {
                var row = box.closest('.woocommerce_variation');
                var sku = row && row.querySelector('input[name^="variable_sku["]');
                var field = sku && sku.closest('.form-field');
                if (field && field.nextElementSibling !== box) {
                    field.insertAdjacentElement('afterend', box);
                }
            });
        }
        var variationsPanel = $('#variable_product_options');
        if (variationsPanel) {
            placeVariationLinks(variationsPanel);
            new MutationObserver(function () { placeVariationLinks(variationsPanel); }).observe(variationsPanel, { childList: true, subtree: true });
        }

        // Search and connect inside dynamically loaded WooCommerce variation rows.
        document.addEventListener('click', function (event) {
            var action = event.target.closest('[data-connect-open], [data-dialog-close], [data-search-submit], [data-connect-confirm], [data-connect-cancel], [data-product-choice]');
            if (!action) { return; }
            var box = action.closest('[data-variation-link]');
            var panel = $('[data-search-panel]', box);
            var input = $('[data-search-input]', box);
            var results = $('[data-search-results]', box);
            var info = $('[data-search-message]', box);
            var selection = $('[data-search-selection]', box);
            var parentId = box.getAttribute('data-product-id');
            var variationId = box.getAttribute('data-variation-id');
            if (action.hasAttribute('data-connect-open')) {
                var row = box.closest('.woocommerce_variation');
                var currentSku = row ? row.querySelector('input[name^="variable_sku["]') : document.querySelector('#_sku');
                if (!input.value && currentSku) { input.value = currentSku.value; }
                box.wpDornaOpener = action;
                if (!panel.wpDornaInitialized) {
                    panel.wpDornaInitialized = true;
                    panel.addEventListener('cancel', function (e) {
                        e.preventDefault();
                        if (!$('[data-connect-confirm]', box).disabled) {
                            panel.close();
                            if (box.wpDornaOpener) { box.wpDornaOpener.focus(); }
                        }
                    });
                    panel.addEventListener('close', function () {
                        if (panel.open) { return; }
                        box.wpDornaSearchSequence = (box.wpDornaSearchSequence || 0) + 1;
                        var searchButton = $('[data-search-submit]', box);
                        searchButton.disabled = false;
                        searchButton.textContent = t.searchProducts;
                        selection.hidden = true;
                        results.hidden = false;
                        box.wpDornaSelection = null;
                        if (box.wpDornaOpener && box.wpDornaOpener.offsetParent !== null) { box.wpDornaOpener.focus(); }
                    });
                    panel.addEventListener('click', function (e) {
                        if (e.target !== panel || $('[data-connect-confirm]', box).disabled) { return; }
                        var bounds = panel.getBoundingClientRect();
                        if (e.clientX < bounds.left || e.clientX > bounds.right || e.clientY < bounds.top || e.clientY > bounds.bottom) { panel.close(); if (box.wpDornaOpener) { box.wpDornaOpener.focus(); } }
                    });
                }
                panel.showModal();
                input.focus();
                return;
            }
            if (action.hasAttribute('data-dialog-close')) {
                if (!$('[data-connect-confirm]', box).disabled) { panel.close(); if (box.wpDornaOpener) { box.wpDornaOpener.focus(); } }
                return;
            }
            if (action.hasAttribute('data-connect-cancel')) {
                box.wpDornaSelection = null;
                selection.hidden = true;
                results.hidden = false;
                return;
            }
            if (action.hasAttribute('data-product-choice')) {
                var chosen = box.wpDornaProducts && box.wpDornaProducts[Number(action.getAttribute('data-product-choice'))];
                if (!chosen) { return; }
                box.wpDornaSelection = chosen;
                var chosenValues = chosen.variant_values && typeof chosen.variant_values === 'object' ? Object.keys(chosen.variant_values).map(function (key) { return key + ': ' + chosen.variant_values[key]; }).join('، ') : '';
                $('[data-selected-label]', box).textContent = chosen.name + ' — ' + t.productCode + ': ' + chosen.sku + (chosenValues ? ' — ' + chosenValues : '');
                results.hidden = true;
                selection.hidden = false;
                $('[data-connect-confirm]', box).focus();
                return;
            }
            if (action.hasAttribute('data-search-submit')) {
                var query = input.value.trim();
                var sequence = (box.wpDornaSearchSequence || 0) + 1;
                box.wpDornaSearchSequence = sequence;
                action.disabled = true;
                action.textContent = t.searchingProducts;
                selection.hidden = true;
                results.hidden = false;
                results.textContent = '';
                say(info, '');
                post('search_variation_products', { product_id: parentId, variation_id: variationId, query: query }).then(function (response) {
                    if (box.wpDornaSearchSequence !== sequence) { return; }
                    action.disabled = false;
                    action.textContent = t.searchProducts;
                    if (!response.ok) { say(info, response.data.message, 'bad'); return; }
                    var products = Array.isArray(response.data.products) ? response.data.products : [];
                    box.wpDornaProducts = products;
                    if (!products.length) { say(info, t.noProducts); return; }
                    products.forEach(function (product, index) {
                        var item = document.createElement('div');
                        item.className = 'wpd-variation-search__result';
                        var label = document.createElement('div');
                        var name = document.createElement('strong');
                        name.textContent = product.name;
                        var detail = document.createElement('small');
                        var values = product.variant_values && typeof product.variant_values === 'object' ? Object.keys(product.variant_values).map(function (key) { return key + ': ' + product.variant_values[key]; }).join('، ') : '';
                        detail.textContent = t.productCode + ': ' + product.sku + (values ? ' — ' + values : '');
                        label.appendChild(name);
                        label.appendChild(detail);
                        item.appendChild(label);
                        var linkedElsewhere = product.linked_product_id && (String(product.linked_product_id) !== parentId || String(product.linked_variation_id || '') !== (variationId === '0' ? '' : variationId));
                        if (linkedElsewhere) {
                            var link = document.createElement('a');
                            link.href = cfg.productEditUrl + encodeURIComponent(product.linked_product_id) + '&action=edit';
                            link.textContent = t.connectedElsewhere + ' — ' + t.viewProduct;
                            link.target = '_blank';
                            link.rel = 'noopener noreferrer';
                            item.appendChild(link);
                        } else {
                            var choose = document.createElement('button');
                            choose.type = 'button';
                            choose.className = 'wpd-btn is-small';
                            choose.setAttribute('data-product-choice', index);
                            choose.textContent = t.chooseProduct;
                            item.appendChild(choose);
                        }
                        results.appendChild(item);
                    });
                    if (response.data.has_more) { say(info, t.moreProducts); }
                }).catch(function (error) {
                    if (box.wpDornaSearchSequence !== sequence) { return; }
                    action.disabled = false;
                    action.textContent = t.searchProducts;
                    say(info, error.message, 'bad');
                });
                return;
            }
            if (action.hasAttribute('data-connect-confirm') && box.wpDornaSelection) {
                var selected = box.wpDornaSelection;
                var cancel = $('[data-connect-cancel]', box);
                var search = $('[data-search-submit]', box);
                action.disabled = true;
                cancel.disabled = true;
                search.disabled = true;
                input.disabled = true;
                action.textContent = t.connecting;
                say(info, '');
                post('connect_variation', { product_id: parentId, variation_id: variationId, dorna_id: selected.id, sku: selected.sku }).then(function (response) {
                    action.disabled = false;
                    cancel.disabled = false;
                    search.disabled = false;
                    input.disabled = false;
                    action.textContent = t.confirmConnect;
                    if (!response.ok) { say(info, response.data.message, 'bad'); return; }
                    var row = box.closest('.woocommerce_variation');
                    var sku = row ? row.querySelector('input[name^="variable_sku["]') : document.querySelector('#_sku');
                    if (sku) {
                        sku.value = response.data.sku;
                        sku.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                    $('[data-disconnect-variation]', box).setAttribute('data-dorna-id', response.data.id);
                    $('[data-unconnected]', box).hidden = true;
                    $('[data-connected]', box).hidden = false;
                    panel.close();
                    $('[data-disconnect-variation]', box).focus();
                    selection.hidden = true;
                    results.textContent = '';
                    box.wpDornaSelection = null;
                    say($('[data-variation-message]', box), response.data.message, 'good');
                }).catch(function (error) {
                    action.disabled = false;
                    cancel.disabled = false;
                    search.disabled = false;
                    input.disabled = false;
                    action.textContent = t.confirmConnect;
                    say(info, error.message, 'bad');
                });
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && event.target.matches('[data-search-input]')) {
                event.preventDefault();
                $('[data-search-submit]', event.target.closest('[data-variation-link]')).click();
            }
        });

        // WooCommerce loads and paginates variations dynamically, so delegate clicks.
        document.addEventListener('click', function (event) {
            var button = event.target.closest('[data-disconnect-variation]');
            if (!button || !window.confirm(t.confirmVariationDisconnect)) {
                return;
            }
            var box = button.closest('[data-variation-link]');
            var message = $('[data-variation-message]', box);
            button.disabled = true;
            button.textContent = t.disconnecting;
            post('disconnect_variation', {
                product_id: button.getAttribute('data-product-id'),
                variation_id: button.getAttribute('data-disconnect-variation'),
                dorna_id: button.getAttribute('data-dorna-id')
            }).then(function (result) {
                if (!result.ok) {
                    button.disabled = false;
                    button.textContent = t.disconnectVariation;
                    say(message, result.data.message, 'bad');
                    return;
                }
                var variation = button.closest('.woocommerce_variation');
                var sku = variation ? variation.querySelector('input[name^="variable_sku["]') : document.querySelector('#_sku');
                if (sku) {
                    sku.value = '';
                    sku.dispatchEvent(new Event('change', { bubbles: true }));
                }
                $('[data-connected]', box).hidden = true;
                $('[data-unconnected]', box).hidden = false;
                button.disabled = false;
                button.textContent = t.disconnectVariation;
                button.setAttribute('data-dorna-id', '0');
                say(message, result.data.message, 'good');
            }).catch(function (error) {
                button.disabled = false;
                button.textContent = t.disconnectVariation;
                say(message, error.message, 'bad');
            });
        });

        var test = $('[data-settings="test"]');
        if (test) {
            test.addEventListener('click', function () {
                var out = $('#wpd-test-result');
                test.disabled = true;
                say(out, 'در حال آزمایش…');

                post('test_connection').then(function (result) {
                    say(out, result.data.message, result.ok ? 'good' : 'bad');
                }).catch(function (error) {
                    say(out, error.message, 'bad');
                }).then(function () { test.disabled = false; });
            });
        }

        var clear = $('[data-logs="clear"]');
        if (clear) {
            clear.addEventListener('click', function () {
                if (!window.confirm(t.confirmClear)) {
                    return;
                }
                post('clear_logs').then(function () { window.location.reload(); });
            });
        }
    }

    /* ───────────── schedule, first-run checklist, confirmations ───────────── */
    function schedule() {
        $all('[data-schedule-form]').forEach(function (form) {
            var mode = $('[data-schedule="mode"]', form);
            var wrap = form.closest('.wpd-card') || form.parentNode;

            function toggle() {
                $('[data-schedule="weekday"]', form).hidden = mode.value !== 'weekly';
                $('[data-schedule="hour"]', form).hidden = mode.value === 'off';
            }

            mode.addEventListener('change', toggle);
            toggle();

            form.addEventListener('submit', function (event) {
                event.preventDefault();
                var button = $('button[type="submit"]', form);
                var note = $('[data-schedule="message"]', wrap);
                var data = {};
                $all('select', form).forEach(function (select) { data[select.name] = select.value; });

                button.disabled = true;
                post('save_schedule', data).then(function (result) {
                    if (!result.ok) {
                        say(note, result.data.message, 'bad');
                        return;
                    }
                    var text = result.data.mode === 'off' ? result.data.message : result.data.message + (result.data.next_due ? ' — اجرای بعدی: ' + result.data.next_due : '');
                    say(note, text, 'good');
                }).catch(function (error) {
                    say(note, error.message, 'bad');
                }).then(function () { button.disabled = false; });
            });
        });

        $all('[data-wizard-step]').forEach(function (button) {
            button.addEventListener('click', function () {
                post('wizard_step', { step: button.getAttribute('data-wizard-step') }).then(function () { window.location.reload(); });
            });
        });

        $all('[data-wizard-finish]').forEach(function (button) {
            button.addEventListener('click', function () {
                post('wizard_finish').then(function (result) {
                    window.location.href = result.data.url || window.location.href;
                });
            });
        });

        $all('form[data-confirm="disconnect"]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (!window.confirm(t.confirmDisconnect)) {
                    event.preventDefault();
                }
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        schedule();
        fullSync();
        importer();
        orders();
        misc();
    });
})();
