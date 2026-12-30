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
            if (!btn || !qtyInput) {
                return;
            }
            const tierMin = parseInt(btn.getAttribute('data-tier-min') || '1', 10);
            if (!isNaN(tierMin) && tierMin >= 1) {
                qtyInput.value = String(tierMin);
                qtyInput.dispatchEvent(new Event('input', { bubbles: true }));
                qtyInput.dispatchEvent(new Event('change', { bubbles: true }));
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
