<?php
/**
 * Plugin Name:       Licensed Sample Plugin
 * Plugin URI:        https://licensetorun.com
 * Description:        A complete starting point showing license activation and auto-updates via Licensetorun.com. Rename it and drop your own code into the gated section.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Your Name
 * License:           GPL-2.0-or-later
 * Text Domain:       licensed-sample-plugin
 *
 * HOW TO MAKE THIS YOUR OWN
 * -------------------------
 * 1. Rename this folder + file and update the header above.
 * 2. Set LSP_API_BASE and LSP_PRODUCT_ID below (Product page → "public id" in the dashboard).
 * 3. Bump 'version' here and in the header on every release; publish the matching
 *    release in the dashboard and customers auto-update from WP admin.
 * 4. Put your real premium logic inside lsp_is_licensed() checks.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ---- Configure these two values ------------------------------------------ */
define( 'LSP_API_BASE', 'https://licensetorun.com' );        // your Licensetorun.com URL, no trailing slash
define( 'LSP_PRODUCT_ID', 'PRODUCT-PUBLIC-UUID' );            // from the product page in the dashboard
define( 'LSP_VERSION', '1.0.0' );
define( 'LSP_ITEM_NAME', 'Licensed Sample Plugin' );
/* -------------------------------------------------------------------------- */

require_once __DIR__ . '/includes/class-licensing-client.php';

/**
 * Boot the licensing client. It adds a "Settings → Licensed Sample Plugin License"
 * page, activates the site, and wires WordPress's update system to your releases.
 */
function lsp_licensing() {
	static $client = null;

	if ( null === $client ) {
		$client = new Licensing_Client(
			array(
				'api_base'    => LSP_API_BASE,
				'product_id'  => LSP_PRODUCT_ID,
				'plugin_file' => __FILE__,
				'version'     => LSP_VERSION,
				'item_name'   => LSP_ITEM_NAME,
			)
		);
	}

	return $client;
}
add_action( 'plugins_loaded', 'lsp_licensing' );

/**
 * Is this site licensed right now? Cached for an hour so it's cheap to call.
 *
 * @return bool
 */
function lsp_is_licensed() {
	$cached = get_transient( 'lsp_license_valid' );
	if ( false !== $cached ) {
		return '1' === $cached;
	}

	$result = lsp_licensing()->validate();
	$valid  = ! empty( $result['ok'] );

	set_transient( 'lsp_license_valid', $valid ? '1' : '0', HOUR_IN_SECONDS );

	return $valid;
}

/* ----------------------------------------------------------------------------
 * EXAMPLE: gate a feature behind a valid license.
 * Replace the body of lsp_premium_feature() with your real functionality.
 * ------------------------------------------------------------------------- */

add_action( 'admin_notices', 'lsp_premium_feature' );
function lsp_premium_feature() {
	if ( ! lsp_is_licensed() ) {
		return; // not licensed — your premium feature stays off.
	}

	// ↓↓↓ Your licensed functionality goes here. ↓↓↓
	echo '<div class="notice notice-success"><p><strong>'
		. esc_html( LSP_ITEM_NAME )
		. ':</strong> license active — premium features are enabled.</p></div>';
}
