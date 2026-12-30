<?php

declare(strict_types=1);

namespace WcTieredWholesalePricing\Support;

use WcTieredWholesalePricing\Domain\ArchiveDisplayMode;
use WcTieredWholesalePricing\Domain\MatrixDisplayMode;
use WcTieredWholesalePricing\Domain\VariableCalcMode;

defined('ABSPATH') || exit;

/**
 * Manages global plugin configuration stored in WordPress options.
 */
final class SettingsRepository
{
    public const OPTION_KEY = 'wctwp_settings';

    public const POS_AFTER_PRICE = 'after_price';
    public const POS_BEFORE_CART_FORM = 'before_cart_form';
    public const POS_BEFORE_ADD_BTN = 'before_add_btn';
    public const POS_SHORTCODE_ONLY = 'shortcode_only';

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $saved = get_option(self::OPTION_KEY, []);
        $defaults = $this->defaults();

        if (!is_array($saved)) {
            $this->cache = $defaults;
            return $this->cache;
        }

        $this->cache = array_merge($defaults, $saved);
        return $this->cache;
    }

    /**
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return [
            'variable_calc_mode' => VariableCalcMode::COMBINED->value,
            'enforce_moq' => true,
            'archive_display_mode' => ArchiveDisplayMode::RANGE->value,
            'display_position' => self::POS_AFTER_PRICE,
            'matrix_display_mode' => MatrixDisplayMode::MODAL->value,
            'accent_color' => '#FF5000',
            'strip_trailing_zeros' => true,
            'show_subtotal_hint' => true,
            'hide_default_price' => false,
            'default_unit' => '',
        ];
    }

    public function getVariableCalcMode(): VariableCalcMode
    {
        $raw = (string) ($this->all()['variable_calc_mode'] ?? VariableCalcMode::COMBINED->value);

        return VariableCalcMode::fromGlobalString($raw);
    }

    public function isMoqEnforced(): bool
    {
        return (bool) ($this->all()['enforce_moq'] ?? true);
    }

    public function getArchiveDisplayMode(): ArchiveDisplayMode
    {
        $raw = (string) ($this->all()['archive_display_mode'] ?? ArchiveDisplayMode::RANGE->value);

        return ArchiveDisplayMode::fromString($raw);
    }

    public function getDisplayPosition(): string
    {
        $raw = (string) ($this->all()['display_position'] ?? self::POS_AFTER_PRICE);
        $allowed = [
            self::POS_AFTER_PRICE,
            self::POS_BEFORE_CART_FORM,
            self::POS_BEFORE_ADD_BTN,
            self::POS_SHORTCODE_ONLY,
        ];

        return in_array($raw, $allowed, true) ? $raw : self::POS_AFTER_PRICE;
    }

    public function getAccentColor(): string
    {
        $color = (string) ($this->all()['accent_color'] ?? '#FF5000');
        $sanitized = sanitize_hex_color($color);

        return is_string($sanitized) && $sanitized !== '' ? $sanitized : '#FF5000';
    }

    public function shouldStripTrailingZeros(): bool
    {
        return (bool) ($this->all()['strip_trailing_zeros'] ?? true);
    }

    public function shouldShowSubtotalHint(): bool
    {
        return (bool) ($this->all()['show_subtotal_hint'] ?? true);
    }

    public function shouldHideDefaultPrice(): bool
    {
        return (bool) ($this->all()['hide_default_price'] ?? false);
    }

    public function getDefaultUnitLabel(): string
    {
        $custom = trim((string) ($this->all()['default_unit'] ?? ''));

        return $custom !== '' ? $custom : LocaleHelper::getDefaultUnitLabel();
    }

    public function getMatrixDisplayMode(): MatrixDisplayMode
    {
        $raw = (string) ($this->all()['matrix_display_mode'] ?? MatrixDisplayMode::MODAL->value);

        return MatrixDisplayMode::fromGlobalString($raw);
    }

    /**
     * Sanitizes and persists submitted settings array.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function sanitizeAndSave(array $input): array
    {
        $sanitized = $this->sanitize($input);
        update_option(self::OPTION_KEY, $sanitized);
        $this->cache = $sanitized;

        return $sanitized;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function sanitize(array $input): array
    {
        $calcRaw = isset($input['variable_calc_mode']) ? sanitize_key((string) $input['variable_calc_mode']) : VariableCalcMode::COMBINED->value;
        $archiveRaw = isset($input['archive_display_mode']) ? sanitize_key((string) $input['archive_display_mode']) : ArchiveDisplayMode::RANGE->value;
        $posRaw = isset($input['display_position']) ? sanitize_key((string) $input['display_position']) : self::POS_AFTER_PRICE;
        $matrixRaw = isset($input['matrix_display_mode']) ? sanitize_key((string) $input['matrix_display_mode']) : MatrixDisplayMode::MODAL->value;

        $allowedPositions = [
            self::POS_AFTER_PRICE,
            self::POS_BEFORE_CART_FORM,
            self::POS_BEFORE_ADD_BTN,
            self::POS_SHORTCODE_ONLY,
        ];

        $accent = isset($input['accent_color']) ? sanitize_hex_color((string) $input['accent_color']) : '#FF5000';

        return [
            'variable_calc_mode' => VariableCalcMode::fromGlobalString($calcRaw)->value,
            'enforce_moq' => !empty($input['enforce_moq']),
            'archive_display_mode' => ArchiveDisplayMode::fromString($archiveRaw)->value,
            'display_position' => in_array($posRaw, $allowedPositions, true) ? $posRaw : self::POS_AFTER_PRICE,
            'matrix_display_mode' => MatrixDisplayMode::fromGlobalString($matrixRaw)->value,
            'accent_color' => is_string($accent) && $accent !== '' ? $accent : '#FF5000',
            'strip_trailing_zeros' => !empty($input['strip_trailing_zeros']),
            'show_subtotal_hint' => !empty($input['show_subtotal_hint']),
            'hide_default_price' => !empty($input['hide_default_price']),
            'default_unit' => isset($input['default_unit']) ? sanitize_text_field((string) $input['default_unit']) : '',
        ];
    }
}
