(function () {
    'use strict';

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = String(str);
        return div.innerHTML;
    }

    function renderPriceParts(tier) {
        const sym = '<span class="wctwp-price-sym">' + escapeHtml(tier.symbol) + '</span>';
        const intPart = '<span class="wctwp-price-int">' + escapeHtml(tier.integer) + '</span>';
        const decPart = tier.decimal
            ? '<span class="wctwp-price-dec">' + escapeHtml(tier.decimalSep + tier.decimal) + '</span>'
            : '';

        switch (tier.position) {
            case 'right':
                return intPart + decPart + sym;
            case 'left_space':
                return sym + '<span class="wctwp-price-space">&nbsp;</span>' + intPart + decPart;
            case 'right_space':
                return intPart + decPart + '<span class="wctwp-price-space">&nbsp;</span>' + sym;
            default:
                return sym + intPart + decPart;
        }
    }

    function formatCurrency(amount, currency) {
        const decimals = typeof currency.decimals === 'number' ? currency.decimals : 2;
        const decSep = currency.decimalSep || '.';
        const thousandSep = currency.thousandSep || ',';
        const fixed = Number(amount || 0).toFixed(decimals);
        const parts = fixed.split('.');
        const intPart = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, thousandSep);
        let decPart = parts[1] || '';

        if (decPart && currency.stripZeros) {
            decPart = decPart.replace(/0+$/, '');
        }

        const numStr = decPart ? intPart + decSep + decPart : intPart;
        const sym = currency.symbol || '$';

        switch (currency.position) {
            case 'right':
                return numStr + sym;
            case 'left_space':
                return sym + ' ' + numStr;
            case 'right_space':
                return numStr + ' ' + sym;
            default:
                return sym + numStr;
        }
    }

    function formatMoney(amount, tierSample) {
        const decimals = tierSample.decimal ? tierSample.decimal.length : 0;
        const formattedNum = Number(amount).toLocaleString(undefined, {
            minimumFractionDigits: decimals > 0 ? Math.min(2, decimals) : 0,
            maximumFractionDigits: 2
        });

        switch (tierSample.position) {
            case 'right':
                return formattedNum + tierSample.symbol;
            case 'left_space':
                return tierSample.symbol + ' ' + formattedNum;
            case 'right_space':
                return formattedNum + ' ' + tierSample.symbol;
            default:
                return tierSample.symbol + formattedNum;
        }
    }

    function matchTierIndex(tiers, qty) {
        for (let i = 0; i < tiers.length; i++) {
            const t = tiers[i];
            if (qty >= t.min && (t.max === null || qty <= t.max)) {
                return i;
            }
        }
        return -1;
    }

    function buildMatrixController(mountEl, baseConfig, matrixConfig, isModal, accentColor, onClose) {
        const quantities = {};
        const variations = matrixConfig.variations || [];
        const primaryAttr = matrixConfig.primaryAttr;
        const secondaryAttrs = matrixConfig.secondaryAttrs || [];
        let selectedPrimary = primaryAttr && primaryAttr.options.length ? primaryAttr.options[0].slug : '';
        let activeFeedback = null;

        function getOptionLabel(attrMeta, slug) {
            if (!slug) {
                return '';
            }
            for (let i = 0; i < attrMeta.options.length; i++) {
                if (attrMeta.options[i].slug === slug) {
                    return attrMeta.options[i].label;
                }
            }
            return slug;
        }

        function getPrimaryTotals() {
            const totals = {};
            if (!primaryAttr) {
                return totals;
            }
            const pKey = primaryAttr.key;
            variations.forEach(function (v) {
                const q = quantities[v.id] || 0;
                if (q > 0) {
                    const slug = v.attributes[pKey] || '';
                    totals[slug] = (totals[slug] || 0) + q;
                }
            });
            return totals;
        }

        function getTotalSelectedQty() {
            let sum = 0;
            Object.keys(quantities).forEach(function (id) {
                sum += quantities[id] || 0;
            });
            return sum;
        }

        function resolveVariationUnitPrice(variation, batchTotalQty) {
            const varQty = quantities[variation.id] || 0;
            const cartQty =
                baseConfig.calcMode === 'combined'
                    ? Number(baseConfig.cartParentQty || 0)
                    : Number((baseConfig.cartVariationQtys && baseConfig.cartVariationQtys[variation.id]) || 0);

            const effectiveQty =
                baseConfig.calcMode === 'combined'
                    ? Math.max(1, batchTotalQty + cartQty)
                    : Math.max(1, varQty + cartQty);

            const tiers = variation.tiers && variation.tiers.length ? variation.tiers : baseConfig.tiers;
            const idx = matchTierIndex(tiers, effectiveQty);
            if (idx >= 0) {
                return {
                    unitPrice: Number(tiers[idx].unitPrice),
                    tierIndex: idx
                };
            }
            return {
                unitPrice: Number(variation.basePrice || 0),
                tierIndex: -1
            };
        }

        function getFilteredRows() {
            if (!primaryAttr) {
                return variations;
            }
            const pKey = primaryAttr.key;
            return variations.filter(function (v) {
                const val = v.attributes[pKey] || '';
                return val === '' || val === selectedPrimary;
            });
        }

        function formatSecondaryLabel(variation) {
            const parts = [];
            secondaryAttrs.forEach(function (attr) {
                const slug = variation.attributes[attr.key] || '';
                if (slug) {
                    parts.push(getOptionLabel(attr, slug));
                }
            });
            if (parts.length) {
                return parts.join(' / ');
            }
            if (primaryAttr) {
                const pSlug = variation.attributes[primaryAttr.key] || '';
                return getOptionLabel(primaryAttr, pSlug) || ('#' + variation.id);
            }
            return '#' + variation.id;
        }

        function render() {
            const batchTotal = getTotalSelectedQty();
            const cartParentQty = Number(baseConfig.cartParentQty || 0);
            const combinedQty = Math.max(1, batchTotal + (baseConfig.calcMode === 'combined' ? cartParentQty : 0));
            const activeTierIdx = matchTierIndex(baseConfig.tiers, combinedQty);
            const primaryTotals = getPrimaryTotals();
            const rows = getFilteredRows();

            let totalMoney = 0;
            variations.forEach(function (v) {
                const q = quantities[v.id] || 0;
                if (q > 0) {
                    const resolved = resolveVariationUnitPrice(v, batchTotal);
                    totalMoney += resolved.unitPrice * q;
                }
            });

            const tiersHtml = baseConfig.tiers
                .map(function (t, idx) {
                    const activeClass = idx === activeTierIdx ? ' is-active' : '';
                    return (
                        '<div class="wctwp-matrix-tier-col' + activeClass + '">' +
                        '<div class="wctwp-matrix-tier-price">' + escapeHtml(t.plainPrice) + '</div>' +
                        '<div class="wctwp-matrix-tier-range">' + escapeHtml(t.label) + '</div>' +
                        '</div>'
                    );
                })
                .join('');

            let primaryHtml = '';
            if (primaryAttr) {
                const selectedName = getOptionLabel(primaryAttr, selectedPrimary);
                const chipsHtml = primaryAttr.options
                    .map(function (opt) {
                        const isSel = opt.slug === selectedPrimary ? ' is-selected' : '';
                        const count = primaryTotals[opt.slug] || 0;
                        const badgeHtml = count > 0 ? '<span class="wctwp-swatch-badge">x' + count + '</span>' : '';
                        const innerHtml = opt.thumb
                            ? '<img src="' + escapeHtml(opt.thumb) + '" alt="' + escapeHtml(opt.label) + '" title="' + escapeHtml(opt.label) + '" />'
                            : '<span class="wctwp-swatch-text">' + escapeHtml(opt.label) + '</span>';

                        return (
                            '<button type="button" class="wctwp-swatch-chip' + isSel + '" data-primary-slug="' + escapeHtml(opt.slug) + '">' +
                            innerHtml +
                            badgeHtml +
                            '</button>'
                        );
                    })
                    .join('');

                primaryHtml =
                    '<p class="wctwp-matrix-section-title">' +
                    escapeHtml(primaryAttr.label) + ': ' + escapeHtml(selectedName) +
                    '</p>' +
                    '<div class="wctwp-matrix-swatches">' + chipsHtml + '</div>';
            }

            const secTitle = secondaryAttrs.length
                ? secondaryAttrs.map(function (a) { return a.label; }).join(' / ')
                : matrixConfig.i18n.optionsHeader;

            const rowsHtml = rows
                .map(function (v) {
                    const q = quantities[v.id] || 0;
                    const resolved = resolveVariationUnitPrice(v, batchTotal);
                    const formattedUnit = formatCurrency(resolved.unitPrice, matrixConfig.currency);
                    const rowLabel = formatSecondaryLabel(v);
                    const hasQtyClass = q > 0 ? ' has-qty' : '';
                    const maxAttr = v.maxQty !== null && v.maxQty !== undefined ? ' max="' + v.maxQty + '"' : '';
                    const disabledMinus = q <= 0 ? ' disabled' : '';
                    const disabledPlus = !v.inStock || (v.maxQty !== null && q >= v.maxQty) ? ' disabled' : '';

                    const controlHtml = !v.inStock
                        ? '<span class="wctwp-row-oos">' + escapeHtml(matrixConfig.i18n.outOfStock) + '</span>'
                        : '<div class="wctwp-stepper">' +
                          '<button type="button" class="wctwp-stepper-btn wctwp-step-minus" data-var-id="' + v.id + '"' + disabledMinus + '>−</button>' +
                          '<input type="number" class="wctwp-stepper-input" data-var-id="' + v.id + '" min="0"' + maxAttr + ' step="1" value="' + q + '" />' +
                          '<button type="button" class="wctwp-stepper-btn wctwp-step-plus" data-var-id="' + v.id + '"' + disabledPlus + '>+</button>' +
                          '</div>';

                    return (
                        '<div class="wctwp-matrix-row' + hasQtyClass + '" data-var-id="' + v.id + '">' +
                        '<span class="wctwp-row-option-pill">' + escapeHtml(rowLabel) + '</span>' +
                        '<div class="wctwp-row-right">' +
                        '<span class="wctwp-row-price">' + escapeHtml(formattedUnit) + '</span>' +
                        controlHtml +
                        '</div>' +
                        '</div>'
                    );
                })
                .join('');

            let moqWarnHtml = '';
            if (baseConfig.enforceMoq && baseConfig.moq > 1 && baseConfig.calcMode === 'combined') {
                const needed = baseConfig.moq - (batchTotal + cartParentQty);
                if (needed > 0 && batchTotal > 0) {
                    moqWarnHtml =
                        '<span class="wctwp-matrix-moq-warn">' +
                        escapeHtml(matrixConfig.i18n.moqRemaining.replace('%d', String(needed))) +
                        '</span>';
                }
            }

            let feedbackHtml = '';
            if (activeFeedback) {
                const cls = activeFeedback.ok ? 'is-success' : 'is-error';
                const linkHtml = activeFeedback.cartUrl
                    ? '<a href="' + escapeHtml(activeFeedback.cartUrl) + '">' + escapeHtml(matrixConfig.i18n.viewCart) + '</a>'
                    : '';
                feedbackHtml = '<div class="wctwp-matrix-feedback ' + cls + '">' + escapeHtml(activeFeedback.text) + linkHtml + '</div>';
            }

            const headerHtml = isModal
                ? '<div class="wctwp-modal-header">' +
                  '<h3 class="wctwp-modal-title">' + escapeHtml(matrixConfig.i18n.modalTitle) + '</h3>' +
                  '<button type="button" class="wctwp-modal-close" aria-label="Close">×</button>' +
                  '</div>'
                : '';

            const bodyHtml =
                headerHtml +
                '<div class="wctwp-matrix-body">' +
                '<div class="wctwp-matrix-tiers">' + tiersHtml + '</div>' +
                primaryHtml +
                '<p class="wctwp-matrix-section-title">' + escapeHtml(secTitle) + '</p>' +
                '<div class="wctwp-matrix-rows">' + rowsHtml + '</div>' +
                '</div>' +
                '<div class="wctwp-matrix-footer">' +
                '<div class="wctwp-matrix-summary">' +
                '<span>' + escapeHtml(matrixConfig.i18n.selectedTotal) + ' <strong>' + batchTotal + ' ' + escapeHtml(baseConfig.unitLabel) + '</strong> · ' +
                escapeHtml(matrixConfig.i18n.totalLabel) + ' <strong>' + escapeHtml(formatCurrency(totalMoney, matrixConfig.currency)) + '</strong></span>' +
                moqWarnHtml +
                '</div>' +
                '<button type="button" class="wctwp-matrix-submit-btn">' + escapeHtml(matrixConfig.i18n.addToCart) + '</button>' +
                feedbackHtml +
                '</div>';

            if (isModal) {
                mountEl.innerHTML = '<div class="wctwp-modal-dialog" role="dialog" aria-modal="true">' + bodyHtml + '</div>';
            } else {
                mountEl.innerHTML = '<div class="wctwp-matrix-card">' + bodyHtml + '</div>';
            }
        }

        function setQuantity(varId, nextQty) {
            const target = variations.find(function (v) { return v.id === varId; });
            if (!target || !target.inStock) {
                return;
            }
            let clamped = Math.max(0, parseInt(nextQty, 10) || 0);
            if (target.maxQty !== null && target.maxQty !== undefined) {
                clamped = Math.min(clamped, target.maxQty);
            }
            quantities[varId] = clamped;
            activeFeedback = null;
            render();
        }

        mountEl.addEventListener('click', function (evt) {
            if (isModal && (evt.target === mountEl || evt.target.closest('.wctwp-modal-close'))) {
                if (typeof onClose === 'function') {
                    onClose();
                }
                return;
            }

            const swatchBtn = evt.target.closest('.wctwp-swatch-chip');
            if (swatchBtn) {
                selectedPrimary = swatchBtn.getAttribute('data-primary-slug') || '';
                render();
                return;
            }

            const minusBtn = evt.target.closest('.wctwp-step-minus');
            if (minusBtn) {
                const varId = parseInt(minusBtn.getAttribute('data-var-id') || '0', 10);
                setQuantity(varId, (quantities[varId] || 0) - 1);
                return;
            }

            const plusBtn = evt.target.closest('.wctwp-step-plus');
            if (plusBtn) {
                const varId = parseInt(plusBtn.getAttribute('data-var-id') || '0', 10);
                setQuantity(varId, (quantities[varId] || 0) + 1);
                return;
            }

            const submitBtn = evt.target.closest('.wctwp-matrix-submit-btn');
            if (submitBtn) {
                handleBatchSubmit(submitBtn);
            }
        });

        mountEl.addEventListener('change', function (evt) {
            const input = evt.target.closest('.wctwp-stepper-input');
            if (!input) {
                return;
            }
            const varId = parseInt(input.getAttribute('data-var-id') || '0', 10);
            setQuantity(varId, input.value);
        });

        function handleBatchSubmit(btn) {
            const payloadItems = [];
            Object.keys(quantities).forEach(function (idStr) {
                const qty = quantities[idStr] || 0;
                if (qty > 0) {
                    payloadItems.push({ variation_id: parseInt(idStr, 10), qty: qty });
                }
            });

            if (!payloadItems.length) {
                activeFeedback = { ok: false, text: matrixConfig.i18n.selectAtLeastOne };
                render();
                return;
            }

            btn.disabled = true;
            btn.textContent = matrixConfig.i18n.adding;

            const body = new URLSearchParams();
            body.set('action', 'wctwp_batch_add_to_cart');
            body.set('nonce', matrixConfig.nonce);
            body.set('product_id', String(matrixConfig.productId));
            body.set('items', JSON.stringify(payloadItems));

            fetch(matrixConfig.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: body.toString()
            })
                .then(function (resp) {
                    return resp.json();
                })
                .then(function (res) {
                    if (!res || !res.success) {
                        const errText = (res && res.data && res.data.message) || matrixConfig.i18n.networkError;
                        activeFeedback = { ok: false, text: errText };
                        render();
                        return;
                    }

                    const data = res.data || {};
                    const addedTotal = Number(data.totalQty || 0);
                    baseConfig.cartParentQty = Number(baseConfig.cartParentQty || 0) + addedTotal;
                    payloadItems.forEach(function (it) {
                        if (!baseConfig.cartVariationQtys) {
                            baseConfig.cartVariationQtys = {};
                        }
                        baseConfig.cartVariationQtys[it.variation_id] =
                            Number(baseConfig.cartVariationQtys[it.variation_id] || 0) + it.qty;
                        quantities[it.variation_id] = 0;
                    });

                    if (data.fragments && window.jQuery) {
                        Object.keys(data.fragments).forEach(function (selector) {
                            window.jQuery(selector).replaceWith(data.fragments[selector]);
                        });
                        window.jQuery(document.body).trigger('added_to_cart', [data.fragments, data.cartHash || '', window.jQuery(btn)]);
                        window.jQuery(document.body).trigger('wc_fragment_refresh');
                    }

                    activeFeedback = {
                        ok: true,
                        text: data.message || matrixConfig.i18n.addedSuccess.replace('%d', String(addedTotal)),
                        cartUrl: data.cartUrl || matrixConfig.cartUrl
                    };
                    render();
                })
                .catch(function () {
                    activeFeedback = { ok: false, text: matrixConfig.i18n.networkError };
                    render();
                });
        }

        if (isModal) {
            mountEl.style.setProperty('--wctwp-accent', accentColor || '#ff5000');
        }

        render();
    }

    function initBar(barEl) {
        const rawConfig = barEl.getAttribute('data-wctwp-config');
        if (!rawConfig) {
            return;
        }

        let baseConfig;
        try {
            baseConfig = JSON.parse(rawConfig);
        } catch (e) {
            return;
        }

        let activeConfig = baseConfig;
        let selectedVariationId = 0;

        const container = barEl.closest('.product, .summary, form.cart') || document;
        const qtyInput = container.querySelector('form.cart input.qty') || document.querySelector('form.cart input.qty');

        function renderGrid(config) {
            const grid = barEl.querySelector('.wctwp-tiers-grid');
            if (!grid || !Array.isArray(config.tiers)) {
                return;
            }

            grid.innerHTML = config.tiers
                .map(function (tier, idx) {
                    return (
                        '<button type="button" class="wctwp-tier-item" role="listitem" data-tier-index="' +
                        idx +
                        '" data-tier-min="' +
                        tier.min +
                        '">' +
                        '<div class="wctwp-tier-price">' +
                        renderPriceParts(tier) +
                        '</div>' +
                        '<div class="wctwp-tier-range">' +
                        escapeHtml(tier.label) +
                        '</div>' +
                        '</button>'
                    );
                })
                .join('');
        }

        function getCartOffset(config) {
            if (config.calcMode === 'combined') {
                return Number(config.cartParentQty || 0);
            }
            if (config.cartVariationQtys) {
                return Number(config.cartVariationQtys[selectedVariationId] || 0);
            }
            return 0;
        }

        function updateActiveState() {
            const inputQty = qtyInput ? Math.max(1, parseInt(qtyInput.value, 10) || 1) : activeConfig.moq || 1;
            const cartQty = getCartOffset(activeConfig);
            const effectiveQty = inputQty + cartQty;
            const matchedIdx = matchTierIndex(activeConfig.tiers, effectiveQty);

            const items = barEl.querySelectorAll('.wctwp-tier-item');
            items.forEach(function (el, idx) {
                el.classList.toggle('is-active', idx === matchedIdx);
            });

            const hintEl = barEl.querySelector('.wctwp-live-hint');
            if (!hintEl || !activeConfig.showSubtotalHint) {
                return;
            }

            const matchedTier = matchedIdx >= 0 ? activeConfig.tiers[matchedIdx] : null;
            if (!matchedTier) {
                hintEl.innerHTML = '';
                return;
            }

            const subtotal = matchedTier.unitPrice * inputQty;
            const pieces = [];
            pieces.push(
                '<span>' +
                    escapeHtml(activeConfig.i18n.unitPrice) +
                    ': <strong class="wctwp-hint-strong">' +
                    escapeHtml(matchedTier.plainPrice) +
                    '</strong></span>'
            );
            pieces.push(
                '<span>' +
                    escapeHtml(activeConfig.i18n.subtotal) +
                    ': <strong class="wctwp-hint-strong">' +
                    escapeHtml(formatMoney(subtotal, matchedTier)) +
                    '</strong></span>'
            );

            if (cartQty > 0) {
                const inCartLabel = activeConfig.i18n.inCart.replace('%d', String(cartQty));
                pieces.push('<span class="wctwp-hint-badge">' + escapeHtml(inCartLabel) + '</span>');
            } else if (activeConfig.calcMode === 'combined' && selectedVariationId > 0) {
                pieces.push('<span class="wctwp-hint-badge">' + escapeHtml(activeConfig.i18n.mixedTag) + '</span>');
            }

            hintEl.innerHTML = pieces.join('');
        }

        // Click tier card -> populate quantity input with tier's minimum quantity.
        barEl.addEventListener('click', function (evt) {
            const btn = evt.target.closest('.wctwp-tier-item');
            if (btn && qtyInput) {
                const tierMin = parseInt(btn.getAttribute('data-tier-min') || '1', 10);
                if (!isNaN(tierMin) && tierMin >= 1) {
                    qtyInput.value = String(tierMin);
                    qtyInput.dispatchEvent(new Event('input', { bubbles: true }));
                    qtyInput.dispatchEvent(new Event('change', { bubbles: true }));
                    if (window.jQuery) {
                        window.jQuery(qtyInput).trigger('change');
                    }
                }
            }
        });

        if (qtyInput) {
            qtyInput.addEventListener('input', updateActiveState);
            qtyInput.addEventListener('change', updateActiveState);
            if (window.jQuery) {
                window.jQuery(qtyInput).on('input change', updateActiveState);
            }
        }

        // Listen for WooCommerce variation selection events (compatible with themes & swatch plugins).
        if (window.jQuery) {
            const $form = window.jQuery(container).find('form.variations_form');
            if ($form.length) {
                $form.on('found_variation', function (_evt, variation) {
                    selectedVariationId = Number(variation && variation.variation_id ? variation.variation_id : 0);
                    if (variation && variation.wctwp_tiers && Array.isArray(variation.wctwp_tiers.tiers)) {
                        activeConfig = variation.wctwp_tiers;
                        renderGrid(activeConfig);
                    }
                    updateActiveState();
                });

                $form.on('reset_data', function () {
                    selectedVariationId = 0;
                    activeConfig = baseConfig;
                    renderGrid(activeConfig);
                    updateActiveState();
                });
            }
        }

        // Initialize multi-variation bulk matrix (Modal or Inline).
        const rawMatrix = barEl.getAttribute('data-wctwp-matrix');
        const matrixMode = barEl.getAttribute('data-wctwp-matrix-mode') || 'off';
        if (rawMatrix && matrixMode !== 'off') {
            try {
                const matrixConfig = JSON.parse(rawMatrix);
                const accentColor = getComputedStyle(barEl).getPropertyValue('--wctwp-accent').trim() || '#ff5000';

                if (matrixMode === 'inline') {
                    const inlineMount = barEl.querySelector('.wctwp-matrix-inline-mount');
                    if (inlineMount) {
                        buildMatrixController(inlineMount, baseConfig, matrixConfig, false, accentColor, null);
                    }
                } else if (matrixMode === 'modal') {
                    const triggerBtn = barEl.querySelector('.wctwp-matrix-trigger-btn');
                    if (triggerBtn) {
                        let modalEl = null;
                        triggerBtn.addEventListener('click', function () {
                            if (modalEl) {
                                modalEl.style.display = 'flex';
                                return;
                            }
                            modalEl = document.createElement('div');
                            modalEl.className = 'wctwp-modal-root';
                            document.body.appendChild(modalEl);
                            buildMatrixController(modalEl, baseConfig, matrixConfig, true, accentColor, function () {
                                modalEl.style.display = 'none';
                            });
                        });
                    }
                }
            } catch (e) {
                // Ignore malformed matrix payload.
            }
        }

        updateActiveState();
    }

    function autoMountIfNeeded() {
        if (document.querySelector('.wctwp-tier-bar')) {
            return;
        }
        const tpl = document.getElementById('wctwp-auto-mount-template');
        if (!tpl || !tpl.content) {
            return;
        }
        const target =
            document.querySelector('form.cart') ||
            document.querySelector('.single_add_to_cart_button') ||
            document.querySelector('.product .summary');
        if (!target || !target.parentNode) {
            return;
        }
        target.parentNode.insertBefore(tpl.content.cloneNode(true), target);
        tpl.remove();
    }

    function boot() {
        autoMountIfNeeded();
        document.querySelectorAll('.wctwp-tier-bar').forEach(initBar);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
