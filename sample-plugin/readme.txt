=== Licensed Sample Plugin ===
Contributors: yourname
Tags: license, licensing, updates
Requires at least: 5.8
Tested up to: 6.6
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later

A complete starting point for licensing a WordPress plugin and serving auto-updates
through Licensetorun.com.

== Description ==

This is a ready-to-rename sample plugin. It demonstrates:

* A "Settings → <Item> License" page where customers paste their license key.
* Site activation against the licensing API (one seat per site domain).
* Auto-updates wired into the native WordPress update system, gated by a valid
  license and delivered via short-lived signed download URLs.

== Installation ==

1. Copy the `sample-plugin` folder into `wp-content/plugins/` and rename it.
2. Open `licensed-sample-plugin.php` and set `LSP_API_BASE` and `LSP_PRODUCT_ID`
   (the product's public id, from your Licensetorun.com dashboard).
3. Activate the plugin, then go to **Settings → Licensed Sample Plugin License**
   and enter a license key.

== Releasing updates ==

Bump the `Version:` header and `LSP_VERSION`, then publish a matching release in the
dashboard. Licensed sites will see the update in **Dashboard → Updates**.

== Changelog ==

= 1.0.0 =
* Initial sample.
