<?php
defined( 'ABSPATH' ) || exit;

function agend_loop_conversation_connection(): array {
	$settings = (array) get_option( 'agend_loop_connection', array() );
	return array(
		'url' => untrailingslashit( defined( 'AGEND_LOOP_SUPABASE_URL' ) ? AGEND_LOOP_SUPABASE_URL : ( $settings['url'] ?? '' ) ),
		'key' => defined( 'AGEND_LOOP_PUBLISHABLE_KEY' ) ? AGEND_LOOP_PUBLISHABLE_KEY : ( $settings['key'] ?? '' ),
	);
}

add_action( 'admin_init', static function () {
	register_setting( 'agend_loop_conversation', 'agend_loop_connection', array(
		'type' => 'array',
		'sanitize_callback' => static function ( $input ) {
			$url = esc_url_raw( trim( (string) ( $input['url'] ?? '' ) ), array( 'https' ) );
			$key = trim( (string) ( $input['key'] ?? '' ) );
			if ( ! $url || ! agend_loop_conversation_public_key( $key ) ) {
				add_settings_error( 'agend_loop_connection', 'invalid', 'Enter the HTTPS project URL and its publishable or anonymous key.' );
				return (array) get_option( 'agend_loop_connection', array() );
			}
			return array( 'url' => untrailingslashit( $url ), 'key' => $key );
		},
	) );
} );

add_action( 'admin_menu', static function () {
	add_options_page( 'Loop Conversations', 'Loop Conversations', 'manage_options', 'agend-loop-conversations', static function () {
		$settings = agend_loop_conversation_connection();
		?>
		<div class="wrap"><h1>Loop Conversations</h1>
		<?php settings_errors( 'agend_loop_connection' ); ?>
		<p>Use the Supabase project for the organisation connected in Agend Apps. The member signs in using the site's existing login.</p>
		<?php if ( defined( 'AGEND_LOOP_SUPABASE_URL' ) && defined( 'AGEND_LOOP_PUBLISHABLE_KEY' ) ) : ?>
			<p>The connection is configured in wp-config.php.</p>
		<?php else : ?>
			<form action="options.php" method="post">
			<?php settings_fields( 'agend_loop_conversation' ); ?>
			<p><label>Project URL<br><input class="regular-text" required type="url" name="agend_loop_connection[url]" value="<?php echo esc_attr( $settings['url'] ); ?>"></label></p>
			<p><label>Publishable key<br><input class="regular-text" required type="text" name="agend_loop_connection[key]" value="<?php echo esc_attr( $settings['key'] ); ?>"></label></p>
			<?php submit_button(); ?></form>
		<?php endif; ?>
		<?php agend_loop_fast_form(); ?></div>
		<?php
	} );
} );
