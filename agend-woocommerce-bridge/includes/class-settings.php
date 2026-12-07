<?php
/**
 * Connection settings. The secret is never rendered back into the form.
 *
 * @package Agend_WooCommerce_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Owns the bridge's settings, independent of Core's API key. */
final class Agend_WooCommerce_Bridge_Settings {
	const CONNECTION = 'agend_woocommerce_bridge_connection';
	const SECRET     = 'agend_woocommerce_bridge_secret';

	/** Registers an administrator-only settings page and save handler. */
	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_agend_woocommerce_bridge_save', array( __CLASS__, 'save' ) );
	}

	/** Gets the connection id, with no line breaks allowed in headers. */
	public static function connection(): string {
		return sanitize_text_field( (string) get_option( self::CONNECTION, '' ) );
	}

	/** Gets the signing secret for delivery only. */
	public static function secret(): string {
		return (string) get_option( self::SECRET, '' );
	}

	/** Reuses Core's unversioned API root and root URL filter. */
	public static function base_url(): string {
		return class_exists( 'Agend_Apps_Settings' ) ? rtrim( Agend_Apps_Settings::get_root_url(), '/' ) : '';
	}

	/** Adds the settings page. */
	public static function menu(): void {
		add_options_page( 'Agend WooCommerce Bridge', 'Agend WooCommerce Bridge', 'manage_options', 'agend-woocommerce-bridge', array( __CLASS__, 'render' ) );
	}

	/** Saves credentials without autoload; an empty secret preserves the value. */
	public static function save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'agend-woocommerce-bridge' ) );
		}
		check_admin_referer( 'agend_woocommerce_bridge_save' );
		$connection = isset( $_POST['connection'] ) && is_string( $_POST['connection'] ) ? sanitize_text_field( wp_unslash( $_POST['connection'] ) ) : '';
		$secret     = isset( $_POST['secret'] ) && is_string( $_POST['secret'] ) ? wp_unslash( $_POST['secret'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Signing bytes must be preserved exactly.
		self::store( $connection, $secret );
		wp_safe_redirect( admin_url( 'options-general.php?page=agend-woocommerce-bridge' ) );
		exit;
	}

	/**
	 * Stores credentials without autoloading them; blank retains the old secret.
	 *
	 * @param string $connection Connection id.
	 * @param string $secret Exact signing bytes, or blank to retain.
	 */
	public static function store( string $connection, string $secret ): void {
		update_option( self::CONNECTION, sanitize_text_field( $connection ), false );
		if ( '' !== $secret ) {
			update_option( self::SECRET, $secret, false );
		}
	}

	/** Renders connection configuration without exposing stored credentials. */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Agend WooCommerce Bridge', 'agend-woocommerce-bridge' ); ?></h1>
			<p><?php esc_html_e( 'Requires Agend Apps Core, WooCommerce Memberships and WooCommerce Subscriptions. Daily reconcile includes team seats.', 'agend-woocommerce-bridge' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="agend_woocommerce_bridge_save" />
				<?php wp_nonce_field( 'agend_woocommerce_bridge_save' ); ?>
				<p><label><?php esc_html_e( 'Connection ID', 'agend-woocommerce-bridge' ); ?><br />
					<input name="connection" type="text" class="regular-text" value="<?php echo esc_attr( self::connection() ); ?>" /></label></p>
				<p><label><?php esc_html_e( 'Connection secret (leave blank to retain)', 'agend-woocommerce-bridge' ); ?><br />
					<input name="secret" type="password" class="regular-text" value="" autocomplete="new-password" /></label></p>
				<?php submit_button(); ?>
			</form>
			<h2><?php esc_html_e( 'Reconcile', 'agend-woocommerce-bridge' ); ?></h2>
			<?php
			$outcome = get_option( Agend_WooCommerce_Bridge_Reconcile::OUTCOME, array() );
			$report  = get_option( Agend_WooCommerce_Bridge_Reconcile::REPORT, array() );
			$time    = (int) get_option( Agend_WooCommerce_Bridge_Reconcile::REPORT_TIME, 0 );
			?>
			<p>
			<?php
			if ( $outcome ) {
				echo esc_html( 'Last run: ' . $outcome['outcome'] . ( isset( $outcome['reason'] ) ? ' (' . $outcome['reason'] . ')' : '' ) . ' at ' . wp_date( 'c', (int) $outcome['time'] ) . '.' );
			} else {
				esc_html_e( 'No reconcile run recorded.', 'agend-woocommerce-bridge' );
			}
			?>
			</p>
			<p>
			<?php
			if ( $report ) {
				echo esc_html( 'Last completed report: ' . wp_date( 'c', $time ) . '. ' . Agend_WooCommerce_Bridge_Reconcile::summary( $report ) );
			} else {
				esc_html_e( 'No completed reconcile report.', 'agend-woocommerce-bridge' );
			}
			?>
			</p>
		</div>
		<?php
	}
}
