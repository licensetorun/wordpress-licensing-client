<?php
/**
 * Drop-in licensing + auto-update client for WordPress plugins.
 *
 * Copy this file into your plugin, then in your main plugin file:
 *
 *   require_once __DIR__ . '/class-licensing-client.php';
 *
 *   new Licensing_Client( array(
 *       'api_base'    => 'https://your-licensing-app.test',   // no trailing slash
 *       'product_id'  => 'PRODUCT-PUBLIC-UUID',               // from the dashboard
 *       'plugin_file' => __FILE__,                            // main plugin file
 *       'version'     => '1.0.0',                             // current version
 *       'item_name'   => 'My Awesome Plugin',
 *   ) );
 *
 * It adds a "License" settings page (Settings → <Item> License), activates the
 * site against the API, and wires WordPress's update system to your releases.
 *
 * @package LicensingClient
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Licensing_Client' ) ) :

class Licensing_Client {

	/** @var array<string,string> */
	private $config;

	/** @var string Option key storing the license key. */
	private $key_option;

	/** @var string Option key storing the activation status. */
	private $status_option;

	/** @var string Plugin basename, e.g. my-plugin/my-plugin.php */
	private $basename;

	/** @var string Plugin slug, e.g. my-plugin */
	private $slug;

	/**
	 * @param array<string,string> $config
	 */
	public function __construct( array $config ) {
		$this->config = wp_parse_args(
			$config,
			array(
				'api_base'    => '',
				'product_id'  => '',
				'plugin_file' => '',
				'version'     => '1.0.0',
				'item_name'   => 'Plugin',
			)
		);

		$this->basename      = plugin_basename( $this->config['plugin_file'] );
		$this->slug          = dirname( $this->basename );
		$this->key_option    = 'licensing_' . md5( $this->config['product_id'] ) . '_key';
		$this->status_option = 'licensing_' . md5( $this->config['product_id'] ) . '_status';

		// Settings UI.
		add_action( 'admin_menu', array( $this, 'register_settings_page' ) );
		add_action( 'admin_init', array( $this, 'handle_form' ) );

		// Update integration.
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_information' ), 20, 3 );
	}

	/* ---------------------------------------------------------------------
	 * Installation identity
	 * ------------------------------------------------------------------- */

	/** The unique instance identifier for this site (its home URL host). */
	private function instance() {
		return wp_parse_url( home_url(), PHP_URL_HOST );
	}

	private function license_key() {
		return trim( (string) get_option( $this->key_option, '' ) );
	}

	private function is_active() {
		return 'active' === get_option( $this->status_option, '' );
	}

	/* ---------------------------------------------------------------------
	 * API calls
	 * ------------------------------------------------------------------- */

	private function endpoint( $path ) {
		return rtrim( $this->config['api_base'], '/' )
			. '/api/v1/products/' . rawurlencode( $this->config['product_id'] ) . '/' . ltrim( $path, '/' );
	}

	/**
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
				'timeout' => 15,
				'headers' => array( 'Accept' => 'application/json' ),
				'body'    => 'GET' === $method ? null : $payload,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'   => false,
				'code' => 0,
				'body' => array( 'message' => $response->get_error_message() ),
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

	public function activate() {
		$result = $this->request( 'activate' );
		update_option( $this->status_option, $result['ok'] ? 'active' : 'inactive' );
		return $result;
	}

	public function deactivate() {
		$result = $this->request( 'deactivate' );
		update_option( $this->status_option, 'inactive' );
		return $result;
	}

	/**
	 * Validate the license + this installation. Safe to call often (cache it).
	 *
	 * @return array{ok:bool,code:int,body:array<string,mixed>}
	 */
	public function validate() {
		return $this->request( 'validate' );
	}

	/** Move this site's seat to a new instance (e.g. after a domain change). */
	public function swap( $from_instance, $to_instance ) {
		return $this->request(
			'swap',
			array(
				'from_instance' => $from_instance,
				'to_instance'   => $to_instance,
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Update system integration
	 * ------------------------------------------------------------------- */

	/** @return object|null Cached remote release info, or null. */
	private function remote_release() {
		if ( ! $this->license_key() ) {
			return null;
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
			return null;
		}

		return (object) $result['body'];
	}

	/**
	 * @param mixed $transient
	 * @return mixed
	 */
	public function check_for_update( $transient ) {
		if ( empty( $transient->checked ) ) {
			return $transient;
		}

		$release = $this->remote_release();

		if ( $release && ! empty( $release->update_available ) && ! empty( $release->download_url ) ) {
			$transient->response[ $this->basename ] = (object) array(
				'slug'        => $this->slug,
				'plugin'      => $this->basename,
				'new_version' => $release->version,
				'package'     => $release->download_url,
				'url'         => isset( $release->homepage ) ? $release->homepage : '',
				'tested'      => isset( $release->tested_wp ) ? $release->tested_wp : '',
				'requires'    => isset( $release->requires_wp ) ? $release->requires_wp : '',
				'requires_php' => isset( $release->requires_php ) ? $release->requires_php : '',
			);
		}

		return $transient;
	}

	/**
	 * Populate the "View version details" modal.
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
			'tested'        => isset( $release->tested_wp ) ? $release->tested_wp : '',
			'requires'      => isset( $release->requires_wp ) ? $release->requires_wp : '',
			'requires_php'  => isset( $release->requires_php ) ? $release->requires_php : '',
			'download_link' => isset( $release->download_url ) ? $release->download_url : '',
			'sections'      => array(
				'changelog' => isset( $release->changelog ) ? wpautop( $release->changelog ) : '',
			),
		);
	}

	/* ---------------------------------------------------------------------
	 * Settings page
	 * ------------------------------------------------------------------- */

	public function register_settings_page() {
		add_options_page(
			$this->config['item_name'] . ' License',
			$this->config['item_name'] . ' License',
			'manage_options',
			'licensing-' . $this->slug,
			array( $this, 'render_settings_page' )
		);
	}

	public function handle_form() {
		if ( empty( $_POST['licensing_action'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( 'licensing_' . $this->slug );

		if ( 'save' === $_POST['licensing_action'] ) {
			update_option( $this->key_option, sanitize_text_field( wp_unslash( $_POST['license_key'] ?? '' ) ) );
			$this->activate();
		} elseif ( 'deactivate' === $_POST['licensing_action'] ) {
			$this->deactivate();
		}
	}

	public function render_settings_page() {
		$active = $this->is_active();
		?>
		<div class="wrap">
			<h1><?php echo esc_html( $this->config['item_name'] ); ?> License</h1>
			<p>Status:
				<strong style="color:<?php echo $active ? 'green' : 'crimson'; ?>">
					<?php echo $active ? 'Active' : 'Inactive'; ?>
				</strong>
			</p>
			<form method="post">
				<?php wp_nonce_field( 'licensing_' . $this->slug ); ?>
				<table class="form-table">
					<tr>
						<th><label for="license_key">License key</label></th>
						<td>
							<input type="text" id="license_key" name="license_key" class="regular-text"
								value="<?php echo esc_attr( $this->license_key() ); ?>" />
						</td>
					</tr>
				</table>
				<input type="hidden" name="licensing_action" value="save" />
				<?php submit_button( 'Save & Activate' ); ?>
			</form>

			<?php if ( $active ) : ?>
				<form method="post">
					<?php wp_nonce_field( 'licensing_' . $this->slug ); ?>
					<input type="hidden" name="licensing_action" value="deactivate" />
					<?php submit_button( 'Deactivate', 'secondary' ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}
}

endif;
