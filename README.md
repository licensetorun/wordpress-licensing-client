# WordPress Licensing Client

A single-file, drop-in client that adds license activation and automatic updates
to any WordPress plugin, backed by this licensing platform.

## Install

1. Copy `class-licensing-client.php` into your plugin (e.g. `includes/`).
2. In your main plugin file, boot it:

```php
require_once __DIR__ . '/includes/class-licensing-client.php';

new Licensing_Client( array(
    'api_base'    => 'https://your-licensing-app.com', // your platform URL, no trailing slash
    'product_id'  => 'PRODUCT-PUBLIC-UUID',            // copy from Product → Integration tab
    'plugin_file' => __FILE__,                          // your main plugin file
    'version'     => '1.0.0',                           // must match your plugin header version
    'item_name'   => 'My Awesome Plugin',
) );
```

## What it does

- Adds **Settings → "<Item> License"** where the user pastes their key.
- On save, calls `POST /activate` to consume a seat for this site (the site host
  is used as the activation `instance`).
- Hooks `pre_set_site_transient_update_plugins` so WordPress shows your new
  releases, and `plugins_api` so the "View details" modal shows the changelog.
- Updates download from the short-lived **signed URL** returned by `/update`,
  so only licensed sites can pull the package.

## Themes

The same API works for themes — swap the update hooks for
`pre_set_site_transient_update_themes` and use your theme directory as the slug.

## Standalone apps

Non-WordPress apps just call the JSON API directly:

```
POST /api/v1/products/{product_id}/activate   { license_key, instance }
POST /api/v1/products/{product_id}/validate   { license_key, instance }
GET  /api/v1/products/{product_id}/update?license_key=...&version=...&instance=...
```
