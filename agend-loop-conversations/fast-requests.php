<?php
/**
 * The optional setting that loads fewer plugins for Loop's own requests.
 */
defined( 'ABSPATH' ) || exit;

function agend_loop_fast_file(): string {
	return WPMU_PLUGIN_DIR . '/agend-loop-fast-requests.php';
}

function agend_loop_fast_code(): string {
	return "<?php\n/**\n * Plugin Name: Agend Loop faster requests\n * Description: Added by Agend Loop Conversations. Turn it off under Settings > Loop Conversations.\n */\n"
		. "defined( 'ABSPATH' ) || exit;\n"
		. '$agend_loop_loader = WP_PLUGIN_DIR . ' . var_export( '/' . basename( __DIR__ ) . '/fast-requests-loader.php', true ) . ";\n"
		. "if ( is_readable( \$agend_loop_loader ) ) {\n\trequire_once \$agend_loop_loader;\n\tagend_loop_fast_start();\n}\n";
}

function agend_loop_fast_installed(): bool {
	return is_readable( agend_loop_fast_file() ) && file_get_contents( agend_loop_fast_file() ) === agend_loop_fast_code();
}

function agend_loop_fast_sync(): void {
	$settings = (array) get_option( 'agend_loop_fast', array() );
	if ( empty( $settings['on'] ) ) {
		if ( agend_loop_fast_installed() ) {
			wp_delete_file( agend_loop_fast_file() );
		}
	} elseif ( ! agend_loop_fast_installed() && wp_is_file_mod_allowed( 'agend_loop_fast_requests' )
		&& wp_mkdir_p( WPMU_PLUGIN_DIR ) && wp_is_writable( WPMU_PLUGIN_DIR ) ) {
		file_put_contents( agend_loop_fast_file(), agend_loop_fast_code(), LOCK_EX );
	}
}
add_action( 'add_option_agend_loop_fast', 'agend_loop_fast_sync', 10, 0 );
add_action( 'update_option_agend_loop_fast', 'agend_loop_fast_sync', 10, 0 );

register_deactivation_hook( __DIR__ . '/agend-loop-conversations.php', static function () {
	delete_option( 'agend_loop_fast' );
	agend_loop_fast_sync();
} );

/** Agend, security and sign-in plugins start ticked. The administrator decides. */
function agend_loop_fast_suggested( string $file ): bool {
	return 1 === preg_match( '#agend|secur|fence|firewall|shield|cerber|sucuri|solid|2fa|factor|mfa|saml|sso|oauth|openid|jwt|auth|login|captcha|turnstile|cloudflare|maintenance#i', $file );
}

/** Suggestions apply only until the form is saved, even when it saved nothing to skip. */
function agend_loop_fast_kept( string $file, $settings ): bool {
	return agend_loop_fast_required( $file )
		|| ( is_array( $settings ) ? ! in_array( $file, (array) ( $settings['skip'] ?? array() ), true ) : agend_loop_fast_suggested( $file ) );
}

/** Stores what to skip, so a plugin activated later keeps running for Loop. */
function agend_loop_fast_sanitize( $input ): array {
	$input = (array) $input;
	if ( isset( $input['skip'] ) || empty( $input['form'] ) ) {
		// WordPress sanitises a new option twice. Pass the stored shape through.
		return array( 'on' => ! empty( $input['on'] ), 'skip' => array_values( array_filter( (array) ( $input['skip'] ?? array() ), 'is_string' ) ) );
	}
	$keep = array_filter( (array) ( $input['keep'] ?? array() ), 'is_string' );
	$skip = array_filter( (array) get_option( 'active_plugins', array() ), static function ( $file ) use ( $keep ) {
		return ! agend_loop_fast_required( $file ) && ! in_array( $file, $keep, true );
	} );
	return array( 'on' => ! empty( $input['on'] ), 'skip' => array_values( $skip ) );
}

add_action( 'admin_init', static function () {
	register_setting( 'agend_loop_fast', 'agend_loop_fast', array( 'type' => 'array', 'sanitize_callback' => 'agend_loop_fast_sanitize' ) );
} );

function agend_loop_fast_form(): void {
	if ( is_multisite() ) {
		return;
	}
	$settings = get_option( 'agend_loop_fast', null );
	$on       = ! empty( $settings['on'] );
	$names    = get_plugins();
	?>
	<h2>Faster Loop requests</h2>
	<p>WordPress normally starts every plugin each time a member opens a conversation or sends a message. Turn this on to start only the plugins you keep below. Pages are not affected.</p>
	<p><strong>Keep every plugin that controls security, sign-in or who can see content.</strong> Loop requests skip the rest, including any checks they make. If you keep a plugin that relies on another one, keep both. Plugins you activate later keep running until you save this form again.</p>
	<?php if ( $on && ! agend_loop_fast_installed() ) : ?>
		<div class="notice notice-warning inline"><p>This is not working yet because WordPress could not create <code><?php echo esc_html( agend_loop_fast_file() ); ?></code>. Ask your host to create it with this content:</p><pre><?php echo esc_html( agend_loop_fast_code() ); ?></pre></div>
	<?php endif; ?>
	<form action="options.php" method="post">
		<?php settings_fields( 'agend_loop_fast' ); ?>
		<input type="hidden" name="agend_loop_fast[form]" value="1">
		<p><label><input type="checkbox" name="agend_loop_fast[on]" value="1" <?php checked( $on ); ?>> Start only the plugins I keep for Loop requests</label></p>
		<fieldset><legend><strong>Keep running for Loop requests</strong></legend>
		<?php foreach ( (array) get_option( 'active_plugins', array() ) as $file ) :
			$required = agend_loop_fast_required( $file );
			$kept     = agend_loop_fast_kept( $file, $settings );
			?>
			<label style="display:block;margin:.35em 0"><input type="checkbox" name="agend_loop_fast[keep][]" value="<?php echo esc_attr( $file ); ?>" <?php checked( $kept ); ?> <?php disabled( $required ); ?>> <?php echo esc_html( ( $names[ $file ]['Name'] ?? $file ) . ( $required ? ' (always on)' : '' ) ); ?></label>
		<?php endforeach; ?>
		</fieldset>
		<?php submit_button( 'Save Loop request settings' ); ?>
	</form>
	<?php
}
