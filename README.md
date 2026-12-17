# WordPress Licensing Client

A single-file, drop-in SDK that adds license activation, cached feature gating,
and native WordPress auto-updates to any WordPress **plugin or theme** — backed
by [Licensetorun.com](https://licensetorun.com) or your self-hosted server.

End users never install a separate companion plugin — you bundle
`class-licensing-client.php` directly inside your plugin or theme.

Compatible with **WordPress 5.8 – 6.7+** and **PHP 7.4 – 8.4+** (including
Multisite and native WP auto-updates).

## Plugin setup

1. Copy `class-licensing-client.php` into your plugin (e.g. `includes/`).
2. Add `Update URI: https://licensetorun.com` to your main plugin header so
   WordPress.org can never collide with or overwrite your premium plugin.
3. Boot `Licensetorun_Client_V1` in your main plugin file:

```php
/**
 * Plugin Name: My Awesome Plugin
 * Version:     1.0.0
 * Update URI:  https://licensetorun.com
 */

require_once __DIR__ . '/includes/class-licensing-client.php';

$license = new Licensetorun_Client_V1( array(
    'api_base'    => 'https://licensetorun.com', // no trailing slash
    'product_id'  => 'PRODUCT-PUBLIC-UUID',      // Product → Integration tab
    'plugin_file' => __FILE__,                   // main plugin file
    'version'     => '1.0.0',                    // must match plugin header
    'item_name'   => 'My Awesome Plugin',
) );

// Gate premium features anywhere (cached for 1 hour by default):
if ( $license->is_valid() ) {
    // ...licensed functionality...
}
```

## Theme setup

1. Copy `class-licensing-client.php` into your theme (e.g. `inc/`).
2. Add `Update URI: https://licensetorun.com` to your theme's `style.css` header.
3. Boot `Licensetorun_Client_V1` in `functions.php` with `'type' => 'theme'`:

```php
require_once get_template_directory() . '/inc/class-licensing-client.php';

$license = new Licensetorun_Client_V1( array(
    'api_base'   => 'https://licensetorun.com',
    'product_id' => 'PRODUCT-PUBLIC-UUID',
    'type'       => 'theme',
    'version'    => wp_get_theme()->get( 'Version' ),
    'item_name'  => 'My Awesome Theme',
) );
```

Theme licenses appear under **Appearance → `<Item> License`** and return the
associative-array format WordPress expects for theme auto-updates.

## What it does

- **Settings screen** with real activation error notices, expiry date, seat count,
  and one-click seat deactivation (auto-switches to **Network Admin → Settings**
  for network-activated Multisite plugins).
- **Native WP auto-updates** — populates both `response` and `no_update` so the
  WordPress **Enable auto-updates** toggle works, supports WP 5.8+ `Update URI`
  filters, refreshes signed download URLs right before upgrade (avoiding cached
  403 errors), and normalizes versioned zip root folders.
- **Built-in cached validation** — `$license->is_valid()` caches for 1 hour by
  default, clears immediately on activate/deactivate/swap, and never caches
  transient network outages.
- **Optional local/dev bypass** — pass `'allow_local' => true` to let
  `localhost`, `*.local`, and `*.test` installs run without consuming a seat.
- **Collision-safe** — uses `Licensetorun_Client_V1` (with a backward-compatible
  `Licensing_Client` alias) so multiple plugins on the same site don't clash.

## Options

| Option | Default | Description |
|---|---|---|
| `api_base` | `https://licensetorun.com` | Licensing server base URL (no trailing slash). |
| `product_id` | `''` | Product public UUID from the dashboard. |
| `type` | `'plugin'` | `'plugin'` or `'theme'`. |
| `plugin_file` | `''` | Main plugin file (`__FILE__`) for plugins. |
| `theme_slug` | `get_stylesheet()` | Theme directory slug for themes. |
| `version` | `'1.0.0'` | Current installed version. |
| `item_name` | `'Product'` | Display name shown on the license screen & update modal. |
| `cache_ttl` | `3600` | Seconds to cache `is_valid()` (`0` disables). |
| `update_ttl` | `1800` | Seconds to cache `/update` checks (`0` disables). |
| `show_settings` | `true` | Set `false` to build your own UI around `activate()`/`deactivate()`. |
| `menu_parent` | `null` | Optional parent menu slug for `add_submenu_page()`. |
| `network` | auto | Force Multisite network mode (`true`/`false`). |
| `allow_local` | `false` | Allow local dev domains without consuming a seat. |
