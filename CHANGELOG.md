# Changelog

All notable changes to the WordPress Licensing Client are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.0] - 2026-12-17

### Added
- Native **WordPress theme** support (`'type' => 'theme'`) with associative-array
  update payloads and **Appearance → `<Item> License`** menu registration.
- WordPress 5.8+ `Update URI` filters (`update_plugins_{$host}` and
  `update_themes_{$host}`) to prevent WordPress.org slug collisions.
- `no_update` transient population so WordPress 5.5+ **Enable auto-updates**
  toggles appear even when already on the latest version.
- On-demand signed download URL refresh via `upgrader_package_options` and
  versioned zip folder normalization via `upgrader_source_selection`.
- Built-in cached `is_valid()` helper that clears on activate/deactivate/swap
  and never caches transient network errors.
- WordPress Multisite network-activation support (`network_admin_menu`,
  `get_site_option`, `get_site_transient`, `network_home_url`).
- Real admin error/success notices, expiry date, and seat usage display on the
  settings screen, plus optional `allow_local` dev-domain exemption.
- Collision-safe `Licensetorun_Client_V1` class name (keeping `Licensing_Client`
  as a backward-compatible alias).

### Fixed
- Prevented duplicate `/update` API requests per page load via request-level and
  transient caching (still bypassed on `?force-check=1`).

## [1.0.0] - 2026-06-17

Initial release.

### Added
- Single-file drop-in `class-licensing-client.php` — copy into any plugin or
  theme and instantiate.
- License settings screen (**Settings → "<Item> License"**) where users paste
  their key; saving calls `/activate` to consume a seat for the site.
- Hooks `pre_set_site_transient_update_plugins` and `plugins_api` so releases
  appear in the native WordPress update flow with a changelog modal.
- Updates download from the short-lived **signed URL** returned by `/update`,
  so only licensed sites can pull the package.
- Theme support notes (swap to `pre_set_site_transient_update_themes`).
- Complete installable sample plugin under `sample-plugin/` to rename and build
  on.

[Unreleased]: https://github.com/licensetorun/wordpress-licensing-client/compare/v1.1.0...HEAD
[1.1.0]: https://github.com/licensetorun/wordpress-licensing-client/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/licensetorun/wordpress-licensing-client/releases/tag/v1.0.0
