<?php
/**
 * Drop-in licensing + auto-update SDK for WordPress plugins and themes.
 *
 * Bundle this single file inside your plugin or theme (end users never install
 * a separate companion plugin). Supports WordPress 5.8 – 6.7+ and PHP 7.4 – 8.4+:
 *
 *   - Plugins AND themes (`'type' => 'plugin'` or `'theme'`)
 *   - Native WP auto-updates (`Update URI` header + `no_update` support)
 *   - On-demand fresh signed download URLs (prevents cached-transient 403s)
 *   - Built-in cached `$license->is_valid()` helper (never caches network blips)
 *   - Multisite / network-activated plugins & themes
 *   - Clean license settings page with real error notices, expiry & seat count
 *
 * Plugin example (add `Update URI: https://licensetorun.com` to your plugin header):
 *
 *   require_once __DIR__ . '/includes/class-licensing-client.php';
 *
 *   $license = new Licensetorun_Client_V1( array(
 *       'api_base'    => 'https://licensetorun.com',
 *       'product_id'  => 'PRODUCT-PUBLIC-UUID',
 *       'plugin_file' => __FILE__,
 *       'version'     => '1.0.0',
 *       'item_name'   => 'My Awesome Plugin',
 *   ) );
 *
 *   if ( $license->is_valid() ) {
 *       // ...licensed feature...
 *   }
 *
 * Theme example (add `Update URI: https://licensetorun.com` to style.css):
 *
 *   require_once get_template_directory() . '/inc/class-licensing-client.php';
 *
 *   $license = new Licensetorun_Client_V1( array(
 *       'api_base'   => 'https://licensetorun.com',
 *       'product_id' => 'PRODUCT-PUBLIC-UUID',
 *       'type'       => 'theme',
 *       'version'    => wp_get_theme()->get( 'Version' ),
 *       'item_name'  => 'My Awesome Theme',
 *   ) );
 *
 * @package LicensetorunWordPressClient
 * @version 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Licensetorun_Client_V1' ) ) :

class Licensetorun_Client_V1 {

	/** @var array<string,mixed> */
	private $config;

	/** @var string 'plugin' or 'theme' */
	private $type;

	/** @var bool Whether to use network-wide options/transients/admin menu. */
	private $network = false;

	/** @var string Option key storing the license key. */
	private $key_option;

	/** @var string Option key storing the activation status. */
	private $status_option;

	/** @var string Option key storing cached license metadata (expiry, seats). */
	private $meta_option;

	/** @var string Transient key for cached validation checks. */
	private $valid_transient;

	/** @var string Transient key for cached remote release checks. */
	private $release_transient;

	/** @var string Plugin basename (my-plugin/my-plugin.php) or theme stylesheet slug. */
	private $basename;

	/** @var string Directory slug (e.g. my-plugin or my-theme). */
	private $slug;

	/** @var string Hostname of api_base for WP 5.8+ Update URI filters. */
	private $update_host = '';

	/** @var object|false|null Per-request memoized release payload. */
	private $release_cache = null;

	/** @var array{type:string,message:string}|null Flash notice for the settings screen. */
	private $notice = null;

	/**
	 * @param array<string,mixed> $config {
	 *     @type string      $api_base      Base URL of the licensing server (no trailing slash).
	 *     @type string      $product_id    Product public UUID from the dashboard.
	 *     @type string      $type          'plugin' (default) or 'theme'.
	 *     @type string      $plugin_file   Main plugin file (__FILE__). Required when type is 'plugin'.
	 *     @type string      $theme_slug    Theme directory slug. Defaults to get_stylesheet() for themes.
	 *     @type string      $version       Current installed version.
	 *     @type string      $item_name     Human-readable plugin or theme name.
	 *     @type int         $cache_ttl     Seconds to cache is_valid() (default 3600; 0 disables).
	 *     @type int         $update_ttl    Seconds to cache /update checks (default 1800; 0 disables).
	 *     @type int         $timeout       HTTP request timeout in seconds (default 15).
	 *     @type bool        $show_settings Register the built-in License settings page (default true).
	 *     @type string|null $menu_parent   Optional parent slug for add_submenu_page().
	 *     @type string|null $capability    Required capability for the settings page.
	 *     @type bool|null   $network       Force multisite network mode (auto-detected when null).
	 *     @type bool        $allow_local   Treat localhost / *.local / *.test as valid without a seat (default false).
	 * }
	 */
	public function __construct( array $config ) {
		$this->config = wp_parse_args(
			$config,
			array(
				'api_base'      => 'https://licensetorun.com',
				'product_id'    => '',
				'type'          => 'plugin',
				'plugin_file'   => '',
				'theme_slug'    => '',
				'version'       => '',
				'item_name'     => 'Product',
				'cache_ttl'     => HOUR_IN_SECONDS,
				'update_ttl'    => 30 * MINUTE_IN_SECONDS,
				'timeout'       => 15,
				'show_settings' => true,
				'menu_parent'   => null,
				'capability'    => null,
				'network'       => null,
				'allow_local'   => false,
			)
		);

		$this->type = ( 'theme' === $this->config['type'] ) ? 'theme' : 'plugin';

		if ( 'theme' === $this->type ) {
			$slug           = ! empty( $this->config['theme_slug'] ) ? (string) $this->config['theme_slug'] : get_stylesheet();
			$this->slug     = sanitize_key( $slug ) ?: $slug;
			$this->basename = $this->slug;
			if ( '' === (string) $this->config['version'] && function_exists( 'wp_get_theme' ) ) {
				$this->config['version'] = (string) wp_get_theme( $this->slug )->get( 'Version' );
			}
		} else {
			$this->basename = plugin_basename( (string) $this->config['plugin_file'] );
			$dir            = dirname( $this->basename );
			$this->slug     = ( '.' === $dir || '' === $dir ) ? basename( $this->basename, '.php' ) : $dir;
		}

		if ( '' === (string) $this->config['version'] ) {
			$this->config['version'] = '1.0.0';
		}

		$this->network = $this->detect_network_mode();

		$hash                    = md5( (string) $this->config['product_id'] );
		$this->key_option        = 'licensing_' . $hash . '_key';
		$this->status_option     = 'licensing_' . $hash . '_status';
		$this->meta_option       = 'licensing_' . $hash . '_meta';
		$this->valid_transient   = 'licensing_' . $hash . '_valid';
		$this->release_transient = 'licensing_' . $hash . '_release';

		$parsed_host       = wp_parse_url( (string) $this->config['api_base'], PHP_URL_HOST );
		$this->update_host = is_string( $parsed_host ) ? strtolower( $parsed_host ) : '';

		// Settings UI.
		if ( ! empty( $this->config['show_settings'] ) ) {
			$menu_hook = $this->network ? 'network_admin_menu' : 'admin_menu';
			add_action( $menu_hook, array( $this, 'register_settings_page' ) );
			add_action( 'admin_init', array( $this, 'handle_form' ) );
		}

		// Update integration (plugins & themes + WP 5.8+ Update URI + fresh download URLs).
		if ( 'theme' === $this->type ) {
			add_filter( 'pre_set_site_transient_update_themes', array( $this, 'check_for_theme_update' ) );
			if ( '' !== $this->update_host ) {
				add_filter( 'update_themes_' . $this->update_host, array( $this, 'filter_update_uri_theme' ), 10, 4 );
			}
		} else {
			add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_update' ) );
			add_filter( 'plugins_api', array( $this, 'plugin_information' ), 20, 3 );
			if ( '' !== $this->update_host ) {
				add_filter( 'update_plugins_' . $this->update_host, array( $this, 'filter_update_uri_plugin' ), 10, 4 );
			}
		}

		// Refresh signed download URL right when an upgrade starts & normalize zip root dir.
		add_filter( 'upgrader_package_options', array( $this, 'refresh_package_url' ) );
		add_filter( 'upgrader_source_selection', array( $this, 'normalize_source_dir' ), 10, 4 );
	}

	/* ---------------------------------------------------------------------
	 * Installation identity & storage helpers
	 * ------------------------------------------------------------------- */

	private function detect_network_mode() {
		if ( null !== $this->config['network'] ) {
			return (bool) $this->config['network'];
		}
		if ( ! is_multisite() ) {
			return false;
		}
		if ( 'plugin' === $this->type ) {
			if ( ! function_exists( 'is_plugin_active_for_network' ) && defined( 'ABSPATH' ) ) {
				$plugin_file = ABSPATH . 'wp-admin/includes/plugin.php';
				if ( file_exists( $plugin_file ) ) {
					require_once $plugin_file;
				}
			}
			return function_exists( 'is_plugin_active_for_network' ) && is_plugin_active_for_network( $this->basename );
		}
		return false;
	}

	private function get_opt( $key, $default = '' ) {
		return $this->network ? get_site_option( $key, $default ) : get_option( $key, $default );
	}

	private function set_opt( $key, $value ) {
		return $this->network ? update_site_option( $key, $value ) : update_option( $key, $value );
	}

	private function get_cache( $key ) {
		return $this->network ? get_site_transient( $key ) : get_transient( $key );
	}

	private function set_cache( $key, $value, $ttl ) {
		return $this->network ? set_site_transient( $key, $value, $ttl ) : set_transient( $key, $value, $ttl );
	}

	private function delete_cache( $key ) {
		return $this->network ? delete_site_transient( $key ) : delete_transient( $key );
	}

	/** Clear cached validation and release checks. */
	public function clear_cache() {
		$this->release_cache = null;
		$this->delete_cache( $this->valid_transient );
		$this->delete_cache( $this->release_transient );
	}

	/** The unique instance identifier for this site (its home URL host). */
	public function instance() {
		$url  = $this->network && function_exists( 'network_home_url' ) ? network_home_url() : home_url();
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return is_string( $host ) && '' !== $host ? strtolower( $host ) : 'wordpress';
	}

	/** Whether this installation is running on a local/development domain. */
	public function is_local_site() {
		$host  = $this->instance();
		$local = in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true )
			|| (bool) preg_match( '/\.(local|test|localhost|invalid)$/i', $host );

		/**
		 * Filter whether the current site is treated as a local development install.
		 *
		 * @param bool   $local Whether the host matched default local patterns.
		 * @param string $host  The resolved site host.
		 */
		return (bool) apply_filters( 'licensetorun_is_local_site', $local, $host );
	}

	public function license_key() {
		return trim( (string) $this->get_opt( $this->key_option, '' ) );
	}

	public function is_active() {
		return 'active' === $this->get_opt( $this->status_option, '' );
	}

	/**
	 * Last known license metadata (status, expires_at, activations_used, max_activations).
	 *
	 * @return array<string,mixed>
	 */
	public function license_meta() {
		$meta = $this->get_opt( $this->meta_option, array() );
		return is_array( $meta ) ? $meta : array();
	}

	/* ---------------------------------------------------------------------
	 * API calls
	 * ------------------------------------------------------------------- */

	private function endpoint( $path ) {
		return rtrim( (string) $this->config['api_base'], '/' )
			. '/api/v1/products/' . rawurlencode( (string) $this->config['product_id'] ) . '/' . ltrim( $path, '/' );
	}

	/**
	 * @param string              $path
	 * @param array<string,mixed> $args
	 * @param string              $method
	 * @return array{ok:bool,code:int,body:array<string,mixed>}
	 */
	private function request( $path, $args = array(), $method = 'POST' ) {
		$defaults = array(
			'license_key' => $this->license_key(),
			'instance'    => $this->instance(),
		);

		$payload = array_merge( $defaults, $args );

		$response = wp_remote_request(
			$this->endpoint( $path ),
			array(
				'method'  => $method,
				'timeout' => (int) $this->config['timeout'],
				'headers' => array( 'Accept' => 'application/json' ),
				'body'    => 'GET' === $method ? null : $payload,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'   => false,
				'code' => 0,
				'body' => array(
					'error'   => 'network_error',
					'message' => $response->get_error_message(),
				),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		return array(
			'ok'   => $code >= 200 && $code < 300,
			'code' => $code,
			'body' => is_array( $body ) ? $body : array(),
		);
	}

	/** Activate this site's license key and consume a seat. */
	public function activate( $license_key = null ) {
		if ( null !== $license_key ) {
			$this->set_opt( $this->key_option, trim( (string) $license_key ) );
		}

		$result = $this->request(
			'activate',
			array(
				'label' => get_bloginfo( 'name' ) ?: $this->instance(),
			)
		);

		$this->set_opt( $this->status_option, $result['ok'] ? 'active' : 'inactive' );
		if ( ! empty( $result['body']['license'] ) && is_array( $result['body']['license'] ) ) {
			$this->set_opt( $this->meta_option, $result['body']['license'] );
		}
		$this->clear_cache();

		return $result;
	}

	/** Release the seat held by this site. */
	public function deactivate() {
		$result = $this->request( 'deactivate' );
		$this->set_opt( $this->status_option, 'inactive' );
		$this->set_opt( $this->meta_option, array() );
		$this->clear_cache();

		return $result;
	}

	/**
	 * Validate the license + this installation directly against the API.
	 *
	 * @return array{ok:bool,code:int,body:array<string,mixed>}
	 */
	public function validate() {
		if ( '' === $this->license_key() ) {
			return array(
				'ok'   => false,
				'code' => 0,
				'body' => array(
					'error'   => 'missing_license_key',
					'message' => 'No license key configured.',
				),
			);
		}

		$result = $this->request( 'validate' );

		if ( $result['code'] > 0 ) {
			$this->set_opt( $this->status_option, $result['ok'] ? 'active' : 'inactive' );
			if ( ! empty( $result['body']['license'] ) && is_array( $result['body']['license'] ) ) {
				$this->set_opt( $this->meta_option, $result['body']['license'] );
			}
		}

		return $result;
	}

	/**
	 * Cached boolean check for gating premium features. Safe to call on every request.
	 * Never caches transient transport errors (code === 0).
	 *
	 * @param bool $fresh Bypass the transient cache and call the API now.
	 * @return bool
	 */
	public function is_valid( $fresh = false ) {
		if ( ! empty( $this->config['allow_local'] ) && $this->is_local_site() ) {
			return true;
		}

		if ( '' === $this->license_key() ) {
			return false;
		}

		$ttl = (int) $this->config['cache_ttl'];

		if ( ! $fresh && $ttl > 0 ) {
			$cached = $this->get_cache( $this->valid_transient );
			if ( false !== $cached ) {
				return '1' === $cached;
			}
		}

		$result = $this->validate();

		// On a transient network outage, fall back to the last known status
		// without poisoning the cache for the full TTL.
		if ( 0 === $result['code'] ) {
			return $this->is_active();
		}

		$valid = ! empty( $result['ok'] );
		if ( $ttl > 0 ) {
			$this->set_cache( $this->valid_transient, $valid ? '1' : '0', $ttl );
		}

		return $valid;
	}

	/** Move this site's seat to a new instance (e.g. after a domain change). */
	public function swap( $from_instance, $to_instance ) {
		$result = $this->request(
			'swap',
			array(
				'from_instance' => $from_instance,
				'to_instance'   => $to_instance,
			)
		);
		$this->clear_cache();

		return $result;
	}

	/** List the installations currently holding a seat on this key. */
	public function activations() {
		return $this->request( 'activations' );
	}

	/* ---------------------------------------------------------------------
	 * Update system integration (Plugins & Themes, WP 5.8+ Update URI)
	 * ------------------------------------------------------------------- */

	/**
	 * Fetch the latest release metadata from /update, cached per request and in a transient.
	 *
	 * @param bool $force Bypass request and transient caches.
	 * @return object|null
	 */
	private function remote_release( $force = false ) {
		if ( '' === $this->license_key() ) {
			return null;
		}

		// Respect WordPress's "Check Again" button on Dashboard -> Updates.
		if ( ! empty( $_GET['force-check'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$force = true;
		}

		if ( ! $force && null !== $this->release_cache ) {
			return false === $this->release_cache ? null : $this->release_cache;
		}

		$ttl = (int) $this->config['update_ttl'];
		if ( ! $force && $ttl > 0 ) {
			$cached = $this->get_cache( $this->release_transient );
			if ( is_array( $cached ) && isset( $cached['version'] ) ) {
				$this->release_cache = (object) $cached;
				return $this->release_cache;
			}
		}

		$result = $this->request(
			'update?' . http_build_query(
				array(
					'license_key' => $this->license_key(),
					'instance'    => $this->instance(),
					'version'     => $this->config['version'],
				)
			),
			array(),
			'GET'
		);

		if ( ! $result['ok'] || empty( $result['body']['version'] ) ) {
			$this->release_cache = false;
			return null;
		}

		if ( $ttl > 0 ) {
			$this->set_cache( $this->release_transient, $result['body'], $ttl );
		}

		$this->release_cache = (object) $result['body'];
		return $this->release_cache;
	}

	/**
	 * Build the standard plugin update object expected by WordPress.
	 *
	 * @param object|null $release
	 * @param bool        $has_update
	 * @return object
	 */
	private function plugin_update_object( $release, $has_update ) {
		return (object) array(
			'id'           => $this->config['api_base'] . '/products/' . $this->config['product_id'],
			'slug'         => $this->slug,
			'plugin'       => $this->basename,
			'new_version'  => $has_update && $release ? (string) $release->version : (string) $this->config['version'],
			'url'          => ( $release && ! empty( $release->homepage ) ) ? (string) $release->homepage : '',
			'package'      => ( $has_update && $release && ! empty( $release->download_url ) ) ? (string) $release->download_url : '',
			'tested'       => ( $release && ! empty( $release->tested_wp ) ) ? (string) $release->tested_wp : '',
			'requires'     => ( $release && ! empty( $release->requires_wp ) ) ? (string) $release->requires_wp : '',
			'requires_php' => ( $release && ! empty( $release->requires_php ) ) ? (string) $release->requires_php : '',
		);
	}

	/**
	 * Build the associative array expected by WordPress for theme updates.
	 *
	 * @param object|null $release
	 * @param bool        $has_update
	 * @return array<string,string>
	 */
	private function theme_update_array( $release, $has_update ) {
		return array(
			'theme'        => $this->slug,
			'new_version'  => $has_update && $release ? (string) $release->version : (string) $this->config['version'],
			'url'          => ( $release && ! empty( $release->homepage ) ) ? (string) $release->homepage : '',
			'package'      => ( $has_update && $release && ! empty( $release->download_url ) ) ? (string) $release->download_url : '',
			'requires'     => ( $release && ! empty( $release->requires_wp ) ) ? (string) $release->requires_wp : '',
			'requires_php' => ( $release && ! empty( $release->requires_php ) ) ? (string) $release->requires_php : '',
		);
	}

	/**
	 * WP 5.8+ `update_plugins_{$hostname}` filter (triggered when plugin header has `Update URI`).
	 *
	 * @param array|false $update
	 * @param array       $plugin_data
	 * @param string      $plugin_file
	 * @param string[]    $locales
	 * @return array|false
	 */
	public function filter_update_uri_plugin( $update, $plugin_data, $plugin_file, $locales ) {
		if ( $plugin_file !== $this->basename ) {
			return $update;
		}

		$release = $this->remote_release();
		if ( ! $release ) {
			return $update;
		}

		$has_update = ! empty( $release->update_available ) && ! empty( $release->download_url );

		return array(
			'id'           => $this->config['api_base'] . '/products/' . $this->config['product_id'],
			'slug'         => $this->slug,
			'version'      => $has_update ? (string) $release->version : (string) $this->config['version'],
			'url'          => ! empty( $release->homepage ) ? (string) $release->homepage : '',
			'package'      => $has_update ? (string) $release->download_url : '',
			'tested'       => ! empty( $release->tested_wp ) ? (string) $release->tested_wp : '',
			'requires_php' => ! empty( $release->requires_php ) ? (string) $release->requires_php : '',
		);
	}

	/**
	 * WP 5.8+ `update_themes_{$hostname}` filter (triggered when style.css has `Update URI`).
	 *
	 * @param array|false $update
	 * @param array       $theme_data
	 * @param string      $theme_stylesheet
	 * @param string[]    $locales
	 * @return array|false
	 */
	public function filter_update_uri_theme( $update, $theme_data, $theme_stylesheet, $locales ) {
		if ( $theme_stylesheet !== $this->slug ) {
			return $update;
		}

		$release = $this->remote_release();
		if ( ! $release ) {
			return $update;
		}

		$has_update = ! empty( $release->update_available ) && ! empty( $release->download_url );

		return array(
			'id'           => $this->config['api_base'] . '/products/' . $this->config['product_id'],
			'theme'        => $this->slug,
			'version'      => $has_update ? (string) $release->version : (string) $this->config['version'],
			'url'          => ! empty( $release->homepage ) ? (string) $release->homepage : '',
			'package'      => $has_update ? (string) $release->download_url : '',
			'requires'     => ! empty( $release->requires_wp ) ? (string) $release->requires_wp : '',
			'requires_php' => ! empty( $release->requires_php ) ? (string) $release->requires_php : '',
		);
	}

	/**
	 * Inject plugin update (or no_update for native WP auto-updates toggle) into transient.
	 *
	 * @param mixed $transient
	 * @return mixed
	 */
	public function check_for_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}

		$release    = $this->remote_release();
		$has_update = $release && ! empty( $release->update_available ) && ! empty( $release->download_url );

		if ( $has_update ) {
			$transient->response[ $this->basename ] = $this->plugin_update_object( $release, true );
			unset( $transient->no_update[ $this->basename ] );
		} else {
			// Populating no_update enables the native "Enable auto-updates" toggle in WP 5.5+.
			$transient->no_update[ $this->basename ] = $this->plugin_update_object( $release, false );
			unset( $transient->response[ $this->basename ] );
		}

		return $transient;
	}

	/**
	 * Inject theme update (or no_update) as an associative array into the themes transient.
	 *
	 * @param mixed $transient
	 * @return mixed
	 */
	public function check_for_theme_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}

		$release    = $this->remote_release();
		$has_update = $release && ! empty( $release->update_available ) && ! empty( $release->download_url );

		if ( $has_update ) {
			$transient->response[ $this->slug ] = $this->theme_update_array( $release, true );
			unset( $transient->no_update[ $this->slug ] );
		} else {
			$transient->no_update[ $this->slug ] = $this->theme_update_array( $release, false );
			unset( $transient->response[ $this->slug ] );
		}

		return $transient;
	}

	/**
	 * Refresh our signed download URL immediately before WordPress downloads an update,
	 * so cached update transients never fail with 403 Forbidden due to link expiry.
	 *
	 * @param array<string,mixed> $options
	 * @return array<string,mixed>
	 */
	public function refresh_package_url( $options ) {
		if ( empty( $options['package'] ) || ! is_string( $options['package'] ) ) {
			return $options;
		}

		$prefix = $this->endpoint( 'releases/' );
		if ( 0 !== strpos( $options['package'], $prefix ) ) {
			return $options;
		}

		$release = $this->remote_release( true );
		if ( $release && ! empty( $release->download_url ) ) {
			$options['package'] = (string) $release->download_url;
		}

		return $options;
	}

	/**
	 * Normalize versioned zip root folders (e.g. my-plugin-1.2.0/ -> my-plugin/)
	 * during WordPress upgrades so the plugin/theme folder name stays intact.
	 *
	 * @param string      $source
	 * @param string      $remote_source
	 * @param mixed       $upgrader
	 * @param array|mixed $hook_extra
	 * @return string|\WP_Error
	 */
	public function normalize_source_dir( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;

		if ( ! is_array( $hook_extra ) || ! $wp_filesystem ) {
			return $source;
		}

		$is_mine = ( 'plugin' === $this->type && isset( $hook_extra['plugin'] ) && $hook_extra['plugin'] === $this->basename )
			|| ( 'theme' === $this->type && isset( $hook_extra['theme'] ) && $hook_extra['theme'] === $this->slug );

		if ( ! $is_mine ) {
			return $source;
		}

		$expected = trailingslashit( $remote_source ) . $this->slug . '/';
		if ( trailingslashit( $source ) === $expected ) {
			return $source;
		}

		if ( $wp_filesystem->move( $source, $expected, true ) ) {
			return $expected;
		}

		return $source;
	}

	/**
	 * Populate the "View version details" modal for plugins.
	 *
	 * @param false|object|array $result
	 * @param string             $action
	 * @param object             $args
	 * @return false|object|array
	 */
	public function plugin_information( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || $args->slug !== $this->slug ) {
			return $result;
		}

		$release = $this->remote_release();
		if ( ! $release ) {
			return $result;
		}

		return (object) array(
			'name'          => $this->config['item_name'],
			'slug'          => $this->slug,
			'version'       => $release->version,
			'homepage'      => isset( $release->homepage ) ? $release->homepage : '',
			'tested'        => isset( $release->tested_wp ) ? $release->tested_wp : '',
			'requires'      => isset( $release->requires_wp ) ? $release->requires_wp : '',
			'requires_php'  => isset( $release->requires_php ) ? $release->requires_php : '',
			'last_updated'  => isset( $release->released_at ) ? $release->released_at : '',
			'download_link' => isset( $release->download_url ) ? $release->download_url : '',
			'sections'      => array(
				'changelog' => isset( $release->changelog ) ? wpautop( esc_html( $release->changelog ) ) : '',
			),
		);
	}

	/* ---------------------------------------------------------------------
	 * Settings page
	 * ------------------------------------------------------------------- */

	private function required_capability() {
		if ( ! empty( $this->config['capability'] ) ) {
			return (string) $this->config['capability'];
		}
		return $this->network ? 'manage_network_options' : 'manage_options';
	}

	public function register_settings_page() {
		$title = $this->config['item_name'] . ' License';
		$slug  = 'licensing-' . $this->slug;
		$cap   = $this->required_capability();

		if ( ! empty( $this->config['menu_parent'] ) ) {
			add_submenu_page( $this->config['menu_parent'], $title, $title, $cap, $slug, array( $this, 'render_settings_page' ) );
			return;
		}

		if ( $this->network ) {
			add_submenu_page( 'settings.php', $title, $title, $cap, $slug, array( $this, 'render_settings_page' ) );
		} elseif ( 'theme' === $this->type ) {
			add_theme_page( $title, $title, $cap, $slug, array( $this, 'render_settings_page' ) );
		} else {
			add_options_page( $title, $title, $cap, $slug, array( $this, 'render_settings_page' ) );
		}
	}

	public function handle_form() {
		if ( empty( $_POST['licensing_action'] ) || empty( $_POST['licensing_slug'] ) || $_POST['licensing_slug'] !== $this->slug ) {
			return;
		}
		if ( ! current_user_can( $this->required_capability() ) ) {
			return;
		}

		check_admin_referer( 'licensing_' . $this->slug );

		$action = sanitize_text_field( wp_unslash( $_POST['licensing_action'] ) );

		if ( 'save' === $action ) {
			$key = sanitize_text_field( wp_unslash( $_POST['license_key'] ?? '' ) );
			$this->set_opt( $this->key_option, $key );

			if ( '' === $key ) {
				$this->set_opt( $this->status_option, 'inactive' );
				$this->clear_cache();
				$this->notice = array(
					'type'    => 'warning',
					'message' => 'Please enter a license key.',
				);
				return;
			}

			$result = $this->activate();
			if ( $result['ok'] ) {
				$this->notice = array(
					'type'    => 'success',
					'message' => 'License activated for ' . $this->instance() . '.',
				);
			} else {
				$msg          = ! empty( $result['body']['message'] ) ? (string) $result['body']['message'] : 'Could not activate license key.';
				$this->notice = array(
					'type'    => 'error',
					'message' => 'Activation failed: ' . $msg,
				);
			}
		} elseif ( 'deactivate' === $action ) {
			$result       = $this->deactivate();
			$this->notice = array(
				'type'    => $result['ok'] ? 'success' : 'warning',
				'message' => $result['ok']
					? 'License deactivated and seat released.'
					: 'Local license cleared' . ( ! empty( $result['body']['message'] ) ? ' (' . $result['body']['message'] . ')' : '' ) . '.',
			);
		}
	}

	public function render_settings_page() {
		$active = $this->is_active();
		$meta   = $this->license_meta();
		?>
		<div class="wrap">
			<h1><?php echo esc_html( $this->config['item_name'] ); ?> License</h1>

			<?php if ( $this->notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $this->notice['type'] ); ?> is-dismissible">
					<p><?php echo esc_html( $this->notice['message'] ); ?></p>
				</div>
			<?php endif; ?>

			<p>
				Status:
				<strong style="color:<?php echo $active ? '#059669' : '#dc2626'; ?>">
					<?php echo $active ? 'Active' : 'Inactive'; ?>
				</strong>
				<?php if ( $active && ! empty( $meta['expires_at'] ) ) : ?>
					&middot; Expires: <code><?php echo esc_html( gmdate( 'Y-m-d', strtotime( (string) $meta['expires_at'] ) ) ); ?></code>
				<?php elseif ( $active ) : ?>
					&middot; <span>Lifetime</span>
				<?php endif; ?>
				<?php if ( $active && isset( $meta['activations_used'], $meta['max_activations'] ) ) : ?>
					&middot; Seats: <code><?php echo (int) $meta['activations_used']; ?> / <?php echo (int) $meta['max_activations']; ?></code>
				<?php endif; ?>
			</p>

			<form method="post">
				<?php wp_nonce_field( 'licensing_' . $this->slug ); ?>
				<input type="hidden" name="licensing_slug" value="<?php echo esc_attr( $this->slug ); ?>" />
				<table class="form-table">
					<tr>
						<th><label for="license_key">License key</label></th>
						<td>
							<input type="text" id="license_key" name="license_key" class="regular-text"
								placeholder="XXXX-XXXX-XXXX-XXXX"
								value="<?php echo esc_attr( $this->license_key() ); ?>" />
							<p class="description">Site instance: <code><?php echo esc_html( $this->instance() ); ?></code></p>
						</td>
					</tr>
				</table>
				<input type="hidden" name="licensing_action" value="save" />
				<?php submit_button( $active ? 'Save & Re-activate' : 'Save & Activate' ); ?>
			</form>

			<?php if ( $active ) : ?>
				<form method="post">
					<?php wp_nonce_field( 'licensing_' . $this->slug ); ?>
					<input type="hidden" name="licensing_slug" value="<?php echo esc_attr( $this->slug ); ?>" />
					<input type="hidden" name="licensing_action" value="deactivate" />
					<?php submit_button( 'Deactivate Seat', 'secondary' ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}
}

endif;

// Backward-compatible alias for earlier v1.0 integrations.
if ( ! class_exists( 'Licensing_Client' ) ) :
	class Licensing_Client extends Licensetorun_Client_V1 {}
endif;
