<?php
/**
 * The settings page, under WooCommerce, and the comparison command.
 *
 * @package Agend_Member_Prices
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Admin page. */
final class Agend_Member_Prices_Admin {
	const PAGE = 'agend-member-prices';

	/** Registers the page and the command. */
	public static function register(): void {
		add_action(
			'admin_menu',
			static function (): void {
				add_submenu_page( 'woocommerce', __( 'Agend member prices', 'agend-member-prices' ), __( 'Member prices', 'agend-member-prices' ), 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render' ) );
			}
		);
		add_action( 'admin_post_agend_member_prices', array( __CLASS__, 'handle' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'agend-member-prices compare', array( __CLASS__, 'command' ) );
		}
	}

	/** Compares every member's price with WooCommerce Memberships. Changes nothing. */
	public static function command(): void {
		if ( ! Agend_Member_Prices_Compare::available() ) {
			WP_CLI::error( 'WooCommerce Memberships is not active.' );
		}
		$result = Agend_Member_Prices_Compare::run();
		foreach ( $result['different'] as $row ) {
			WP_CLI::line( sprintf( 'product %d: %s before, %s after, %d people (first user %d)', $row['product'], $row['before'], $row['after'], count( $row['users'] ), $row['users'][0] ) );
		}
		$summary = sprintf( '%d people, %d prices, %d different, %d people unknown', $result['people'], $result['prices'], count( $result['different'] ), count( $result['unknown'] ) );
		$result['different'] || $result['unknown'] ? WP_CLI::warning( $summary ) : WP_CLI::success( $summary );
	}

	/** Handles every form on the page. */
	public static function handle(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'agend-member-prices' ) );
		}
		check_admin_referer( 'agend_member_prices' );
		$input    = wp_unslash( $_POST );
		$task     = sanitize_key( $input['task'] ?? '' );
		$settings = Agend_Member_Prices_Settings::get();
		$said     = __( 'Saved.', 'agend-member-prices' );
		$changes  = null;
		if ( 'mode' === $task ) {
			$mode    = sanitize_key( $input['mode'] ?? 'off' );
			$changes = array(
				'mode'  => $mode,
				'stack' => ! empty( $input['stack'] ),
			);
			$blocker = 'live' === $mode ? Agend_Member_Prices_Compare::blocker( $changes ) : '';
			if ( $blocker && empty( $input['accept'] ) ) {
				$changes = null;
				$said    = $blocker . ' ' . __( 'Nothing was changed.', 'agend-member-prices' );
			}
		} elseif ( 'copy' === $task && Agend_Member_Prices_Compare::available() ) {
			$copy    = Agend_Member_Prices_Compare::copy( array_filter( array_map( 'sanitize_text_field', (array) ( $input['plans'] ?? array() ) ) ) );
			$changes = array( 'mode' => 'live' === $settings['mode'] ? 'compare' : $settings['mode'] ) + $copy['changes'];
			/* translators: %d: number of rules. */
			$said = sprintf( __( '%d rules copied.', 'agend-member-prices' ), count( $copy['changes']['rules'] ) ) . ' ' . implode( ' ', $copy['left'] );
		} elseif ( 'compare' === $task && Agend_Member_Prices_Compare::available() ) {
			Agend_Member_Prices_Compare::run();
			$said = __( 'Compared. The result is below.', 'agend-member-prices' );
		} elseif ( 'add' === $task ) {
			$changes = array(
				'rules' => array_merge(
					$settings['rules'],
					array(
						array(
							'tier'       => sanitize_text_field( $input['tier'] ?? '' ),
							'who'        => sanitize_key( $input['who'] ?? 'any' ),
							'products'   => wp_parse_id_list( $input['products'] ?? '' ),
							'categories' => wp_parse_id_list( $input['categories'] ?? '' ),
							'type'       => sanitize_key( $input['type'] ?? 'amount' ),
							'value'      => (float) wc_format_decimal( $input['value'] ?? 0 ),
						),
					)
				),
			);
		} elseif ( 'remove' === $task ) {
			$changes = array( 'rules' => array_filter( $settings['rules'], static fn( array $rule ): bool => $rule['id'] !== ( $input['rule'] ?? '' ) ) );
		}
		if ( $changes ) {
			Agend_Member_Prices_Settings::save( $changes, get_current_user_id() );
		}
		set_transient( 'agend_member_prices_said_' . get_current_user_id(), $said, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/** Renders the page. */
	public static function render(): void {
		$settings = Agend_Member_Prices_Settings::get();
		$plans    = Agend_Member_Prices_Standing::plans();
		$said     = (string) get_transient( 'agend_member_prices_said_' . get_current_user_id() );
		delete_transient( 'agend_member_prices_said_' . get_current_user_id() );
		echo '<div class="wrap"><h1>' . esc_html__( 'Agend member prices', 'agend-member-prices' ) . '</h1>';
		if ( '' !== $said ) {
			echo '<div class="notice notice-info"><p>' . esc_html( $said ) . '</p></div>';
		}
		if ( is_wp_error( $plans ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The plans could not be read from Agend. Check the connection before changing rules.', 'agend-member-prices' ) . '</p></div>';
			$plans = array();
		}
		self::mode( $settings );
		if ( Agend_Member_Prices_Compare::available() ) {
			self::source( $settings, $plans );
		}
		self::rules( $settings, $plans );
		echo '</div>';
	}

	/** Shows the switch. */
	private static function mode( array $settings ): void {
		$modes = array(
			'off'     => __( 'Off: standard prices from this plugin', 'agend-member-prices' ),
			'compare' => __( 'Compare: check prices, change nothing', 'agend-member-prices' ),
			'live'    => __( 'Live: members get these prices', 'agend-member-prices' ),
		);
		self::form( 'mode' );
		echo '<p><label>' . esc_html__( 'Member prices', 'agend-member-prices' ) . ' <select name="mode">';
		foreach ( $modes as $mode => $label ) {
			echo '<option value="' . esc_attr( $mode ) . '"' . selected( $settings['mode'], $mode, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label></p><p><label><input type="checkbox" name="stack" value="1"' . checked( $settings['stack'], true, false ) . ' /> ' . esc_html__( 'Someone with two plans gets both discounts. Otherwise they get the better one.', 'agend-member-prices' ) . '</label></p>';
		$blocker = Agend_Member_Prices_Compare::blocker();
		if ( $blocker ) {
			echo '<p>' . esc_html( $blocker ) . '</p><p><label><input type="checkbox" name="accept" value="1" /> ' . esc_html__( 'Go live anyway. The differences are approved.', 'agend-member-prices' ) . '</label></p>';
		}
		submit_button( __( 'Save', 'agend-member-prices' ), 'primary', '', false );
		echo '</form>';
	}

	/** Shows the copy and comparison with WooCommerce Memberships. */
	private static function source( array $settings, array $plans ): void {
		echo '<h2>' . esc_html__( 'WooCommerce Memberships', 'agend-member-prices' ) . '</h2>';
		self::form( 'copy' );
		echo '<table class="form-table"><tbody>';
		foreach ( array_unique( array_column( Agend_Member_Prices_Compare::source_rules(), 'membership_plan_id' ) ) as $plan ) {
			echo '<tr><th scope="row"><label for="agend-plan-' . esc_attr( (string) $plan ) . '">' . esc_html( get_the_title( $plan ) ) . '</label></th><td><select id="agend-plan-' . esc_attr( (string) $plan ) . '" name="plans[' . esc_attr( (string) $plan ) . ']">';
			self::options( array( '' => __( 'Choose the Agend plan', 'agend-member-prices' ) ) + $plans, $settings['plans'][ $plan ] ?? '' );
			echo '</select></td></tr>';
		}
		echo '</tbody></table>';
		submit_button( __( 'Copy its discounts, replacing the rules below', 'agend-member-prices' ), 'secondary', '', false );
		echo '</form> ';
		self::form( 'compare' );
		submit_button( __( 'Compare everyone\'s prices', 'agend-member-prices' ), 'secondary', '', false );
		echo '</form>';
		$result = get_option( Agend_Member_Prices_Compare::RESULT, array() );
		if ( ! $result ) {
			return;
		}
		/* translators: 1: date, 2: people, 3: prices, 4: differences, 5: unknown people. */
		echo '<p>' . esc_html( sprintf( __( 'Last compared %1$s: %2$d people, %3$d prices, %4$d different, %5$d people Agend could not answer for.', 'agend-member-prices' ), wp_date( 'j M Y H:i', $result['at'] ), $result['people'], $result['prices'], count( $result['different'] ), count( $result['unknown'] ) ) ) . '</p>';
		if ( $result['different'] ) {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Product', 'agend-member-prices' ) . '</th><th>' . esc_html__( 'Before', 'agend-member-prices' ) . '</th><th>' . esc_html__( 'After', 'agend-member-prices' ) . '</th><th>' . esc_html__( 'People', 'agend-member-prices' ) . '</th></tr></thead><tbody>';
			foreach ( array_slice( $result['different'], 0, 200 ) as $row ) {
				$first = get_userdata( $row['users'][0] );
				/* translators: 1: number of people, 2: one person's email. */
				$who = sprintf( __( '%1$d, such as %2$s', 'agend-member-prices' ), count( $row['users'] ), $first ? $first->user_email : '-' );
				echo '<tr><td>' . esc_html( get_the_title( $row['product'] ) ) . '</td><td>' . wp_kses_post( wc_price( $row['before'] ) ) . '</td><td>' . wp_kses_post( wc_price( $row['after'] ) ) . '</td><td>' . esc_html( $who ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
	}

	/** Lists the rules, with a form to add one. */
	private static function rules( array $settings, array $plans ): void {
		$who = array(
			'any'  => __( 'Everyone on the plan', 'agend-member-prices' ),
			'own'  => __( 'Only the person who holds it', 'agend-member-prices' ),
			'seat' => __( 'Only people with a seat', 'agend-member-prices' ),
		);
		echo '<h2>' . esc_html__( 'Rules', 'agend-member-prices' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Plan', 'agend-member-prices' ) . '</th><th>' . esc_html__( 'Who', 'agend-member-prices' ) . '</th><th>' . esc_html__( 'Products', 'agend-member-prices' ) . '</th><th>' . esc_html__( 'Comes off', 'agend-member-prices' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $settings['rules'] as $rule ) {
			$names = array_map( 'get_the_title', $rule['products'] );
			foreach ( $rule['categories'] as $category ) {
				$term    = get_term( $category, 'product_cat' );
				$names[] = $term instanceof WP_Term ? $term->name : '#' . $category;
			}
			echo '<tr><td>' . esc_html( $plans[ $rule['tier'] ] ?? __( 'Missing plan', 'agend-member-prices' ) ) . '</td><td>' . esc_html( $who[ $rule['who'] ] ) . '</td><td>' . esc_html( $names ? implode( ', ', $names ) : __( 'Every product', 'agend-member-prices' ) ) . '</td><td>' . ( 'percentage' === $rule['type'] ? esc_html( $rule['value'] . '%' ) : wp_kses_post( wc_price( $rule['value'] ) ) ) . '</td><td>';
			self::form( 'remove' );
			echo '<input type="hidden" name="rule" value="' . esc_attr( $rule['id'] ) . '" />';
			submit_button( __( 'Remove', 'agend-member-prices' ), 'small', '', false );
			echo '</form></td></tr>';
		}
		echo '</tbody></table><h3>' . esc_html__( 'Add a rule', 'agend-member-prices' ) . '</h3>';
		self::form( 'add' );
		echo '<p><label>' . esc_html__( 'Plan', 'agend-member-prices' ) . ' <select name="tier">';
		self::options( $plans, '' );
		echo '</select></label> <label>' . esc_html__( 'Who', 'agend-member-prices' ) . ' <select name="who">';
		self::options( $who, 'any' );
		echo '</select></label></p><p><label>' . esc_html__( 'Product ids', 'agend-member-prices' ) . ' <input type="text" name="products" /></label> <label>' . esc_html__( 'Category ids', 'agend-member-prices' ) . ' <input type="text" name="categories" /></label> ' . esc_html__( 'Leave both empty for every product.', 'agend-member-prices' ) . '</p><p><label>' . esc_html__( 'Comes off', 'agend-member-prices' ) . ' <input type="text" name="value" class="small-text" /></label> <select name="type" aria-label="' . esc_attr__( 'Unit', 'agend-member-prices' ) . '">';
		self::options(
			array(
				'amount'     => get_woocommerce_currency(),
				'percentage' => '%',
			),
			'amount'
		);
		echo '</select></p>';
		submit_button( __( 'Add', 'agend-member-prices' ), 'secondary', '', false );
		echo '</form>';
	}

	/** Shows options. */
	private static function options( array $options, string $chosen ): void {
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value, $chosen, false ) . '>' . esc_html( $label ) . '</option>';
		}
	}

	/** Opens a form. */
	private static function form( string $task ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:4px 8px 4px 0"><input type="hidden" name="action" value="agend_member_prices" /><input type="hidden" name="task" value="' . esc_attr( $task ) . '" />';
		wp_nonce_field( 'agend_member_prices', '_wpnonce', false );
	}
}
