# WooCommerce Tiered Wholesale Pricing

1688-style horizontal tiered wholesale pricing plugin for WooCommerce.

## Features

- **1688-Style Horizontal Tier Bar**: Displays large integer + smaller currency/decimal typography and quantity ranges (`1件起批`, `1000-9999件`, `≥10000件` in Chinese sites, or `1+ pcs`, `1000-9999 pcs`, `≥10000 pcs` in English sites).
- **Zero Theme UI Intrusion**: Renders only its own scoped `.wctwp-tier-bar` component without altering surrounding theme layout.
- **Mix & Match or Per-SKU Mode**: Defaults to combining quantities across all variations of the same variable product (`Mix & Match`), with a global and per-product switch for `Per Variation` independent calculation.
- **MOQ Protection**: Enforces minimum order quantity on add-to-cart and cart updates.
- **Automatic Locale Adaptation**: Automatically adapts default unit labels (`件` vs `pcs`) and full UI translations (`zh_CN`, `zh_TW`, `en_US`) to the WordPress site language.
- **Shortcode Support**: `[wc_tiered_pricing]` (or `[wc_tiered_pricing id="123"]`).
- **WooCommerce HPOS & Blocks Ready**: Declares `custom_order_tables` and `cart_checkout_blocks` compatibility.
