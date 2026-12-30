(function ($) {
    'use strict';

    const cfg = window.wctwpAdminConfig || {
        currencySymbol: '$',
        defaultUnit: 'pcs',
        isChinese: false,
        accentColor: '#FF5000',
        i18n: { remove: 'Remove', auto: 'Auto', emptyPreview: 'Add tiers below to preview.' }
    };

    function esc(str) {
        return $('<div>').text(String(str)).html();
    }

    function createRowHtml(prefix, min, max, value, label) {
        return (
            '<tr class="wctwp-tier-row">' +
            '<td><input type="number" min="1" step="1" name="' + prefix + '[min]" value="' + esc(min) + '" class="wctwp-input-min" required /></td>' +
            '<td><input type="number" min="1" step="1" name="' + prefix + '[max]" value="' + esc(max) + '" class="wctwp-input-max" placeholder="∞" /></td>' +
            '<td><input type="number" min="0" step="any" name="' + prefix + '[value]" value="' + esc(value) + '" class="wctwp-input-value" placeholder="0.00" /></td>' +
            '<td><input type="text" name="' + prefix + '[label]" value="' + esc(label) + '" class="wctwp-input-label" placeholder="' + esc(cfg.i18n.auto || 'Auto') + '" /></td>' +
            '<td><button type="button" class="button wctwp-remove-tier">' + esc(cfg.i18n.remove) + '</button></td>' +
            '</tr>'
        );
    }

    function reindexTable($table, basePrefix) {
        $table.find('tbody tr.wctwp-tier-row').each(function (idx) {
            const $row = $(this);
            $row.find('.wctwp-input-min').attr('name', basePrefix + '[' + idx + '][min]');
            $row.find('.wctwp-input-max').attr('name', basePrefix + '[' + idx + '][max]');
            $row.find('.wctwp-input-value').attr('name', basePrefix + '[' + idx + '][value]');
            $row.find('.wctwp-input-label').attr('name', basePrefix + '[' + idx + '][label]');
        });
    }

    function formatPreviewLabel(min, max, customLabel, isFirst, hasNext, unit) {
        if (customLabel) {
            return customLabel;
        }
        if (isFirst && (hasNext || !max)) {
            return cfg.isChinese ? min + unit + '起批' : min + '+ ' + unit;
        }
        if (!max) {
            return cfg.isChinese ? '≥' + min + unit : '≥' + min + ' ' + unit;
        }
        if (min === max) {
            return cfg.isChinese ? min + unit : min + ' ' + unit;
        }
        return cfg.isChinese ? min + '-' + max + unit : min + '-' + max + ' ' + unit;
    }

    function renderLivePreview() {
        const $preview = $('#wctwp_admin_live_preview');
        const $rows = $('#wctwp_product_tiers_table tbody tr.wctwp-tier-row');
        const unit = ($('#wctwp_unit_label').val() || '').trim() || cfg.defaultUnit;
        const pricingMode = $('#wctwp_pricing_mode').val() || 'fixed';
        const items = [];

        $rows.each(function () {
            const min = parseInt($(this).find('.wctwp-input-min').val(), 10);
            const maxRaw = $(this).find('.wctwp-input-max').val();
            const max = maxRaw ? parseInt(maxRaw, 10) : null;
            const valRaw = $(this).find('.wctwp-input-value').val();
            const label = ($(this).find('.wctwp-input-label').val() || '').trim();
            if (!isNaN(min) && min >= 1 && valRaw !== '' && !isNaN(parseFloat(valRaw))) {
                items.push({ min: min, max: max, val: parseFloat(valRaw), label: label });
            }
        });

        items.sort(function (a, b) {
            return a.min - b.min;
        });

        if (items.length === 0) {
            $preview.html('<span class="description">' + cfg.i18n.emptyPreview + '</span>');
            return;
        }

        let html = '';
        items.forEach(function (item, idx) {
            const isFirst = idx === 0;
            const hasNext = idx < items.length - 1;
            const effectiveMax = hasNext && (!item.max || item.max >= items[idx + 1].min)
                ? Math.max(item.min, items[idx + 1].min - 1)
                : item.max;
            const rangeText = formatPreviewLabel(item.min, effectiveMax, item.label, isFirst, hasNext, unit);

            let priceHtml = '';
            if (pricingMode === 'percentage_off') {
                priceHtml = '<span class="int">-' + item.val + '%</span>';
            } else {
                const strVal = String(item.val);
                const parts = strVal.split('.');
                priceHtml =
                    '<span class="sym">' + cfg.currencySymbol + '</span>' +
                    '<span class="int">' + parts[0] + '</span>' +
                    (parts[1] ? '<span class="dec">.' + parts[1] + '</span>' : '');
            }

            html +=
                '<div class="wctwp-admin-preview-item">' +
                '<div class="wctwp-admin-preview-price" style="color:' + cfg.accentColor + '">' + priceHtml + '</div>' +
                '<div class="wctwp-admin-preview-label">' + $('<div>').text(rangeText).html() + '</div>' +
                '</div>';
        });

        $preview.html(html);
    }

    let userManuallyDisabled = false;

    function maybeAutoEnable() {
        const $checkbox = $('#wctwp_enabled');
        if ($checkbox.length && !$checkbox.is(':checked') && !userManuallyDisabled) {
            $checkbox.prop('checked', true);
        }
    }

    $(document).on('change', '#wctwp_enabled', function () {
        userManuallyDisabled = !$(this).is(':checked');
    });

    $(document).on('click', '.wctwp-add-tier', function () {
        const $table = $('#wctwp_product_tiers_table');
        const idx = $table.find('tbody tr.wctwp-tier-row').length;
        const lastMax = parseInt($table.find('tbody tr.wctwp-tier-row:last .wctwp-input-max').val(), 10);
        const nextMin = !isNaN(lastMax) ? lastMax + 1 : 10;
        $table.find('tbody').append(createRowHtml('_wctwp_tiers[' + idx + ']', nextMin, '', '', ''));
        maybeAutoEnable();
        renderLivePreview();
    });

    $(document).on('click', '.wctwp-apply-preset', function () {
        const $table = $('#wctwp_product_tiers_table');
        const basePrice = parseFloat($('#_regular_price').val()) || 64.9;
        const p1 = Number(basePrice.toFixed(2));
        const p2 = Number((basePrice * 0.96).toFixed(2));
        const p3 = Number((basePrice * 0.92).toFixed(2));
        const $tbody = $table.find('tbody');
        $tbody.empty();
        $tbody.append(createRowHtml('_wctwp_tiers[0]', 1, 999, p1, ''));
        $tbody.append(createRowHtml('_wctwp_tiers[1]', 1000, 9999, p2, ''));
        $tbody.append(createRowHtml('_wctwp_tiers[2]', 10000, '', p3, ''));
        maybeAutoEnable();
        renderLivePreview();
    });

    $(document).on('click', '.wctwp-add-var-tier', function () {
        const loop = $(this).data('loop');
        const $table = $(this).siblings('.wctwp-var-tiers-table');
        const idx = $table.find('tbody tr.wctwp-tier-row').length;
        $table.find('tbody').append(createRowHtml('_wctwp_var_tiers[' + loop + '][' + idx + ']', 1, '', '', ''));
    });

    $(document).on('click', '.wctwp-remove-tier', function () {
        const $table = $(this).closest('.wctwp-tiers-table');
        if ($table.find('tbody tr.wctwp-tier-row').length <= 1) {
            $(this).closest('tr').find('input').val('');
            renderLivePreview();
            return;
        }
        $(this).closest('tr').remove();
        if ($table.attr('id') === 'wctwp_product_tiers_table') {
            reindexTable($table, '_wctwp_tiers');
            renderLivePreview();
        } else {
            const loop = $table.data('loop');
            reindexTable($table, '_wctwp_var_tiers[' + loop + ']');
        }
    });

    $(document).on('change', '.wctwp-var-override-toggle', function () {
        const $panel = $(this).closest('.wctwp-variation-box').find('.wctwp-var-override-panel');
        $panel.toggle($(this).is(':checked'));
    });

    $(document).on('input change', '#wctwp_product_tiers_table .wctwp-input-value', function () {
        if (String($(this).val() || '').trim() !== '') {
            maybeAutoEnable();
        }
    });

    $(document).on('input change', '#wctwp_product_tiers_table input, #wctwp_unit_label, #wctwp_pricing_mode', renderLivePreview);

    $(function () {
        renderLivePreview();
    });
})(jQuery);
