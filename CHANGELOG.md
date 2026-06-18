# Changelog

All notable changes to the WordPress Licensing Client are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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

[Unreleased]: https://github.com/licensetorun/wordpress-licensing-client/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/licensetorun/wordpress-licensing-client/releases/tag/v1.0.0
