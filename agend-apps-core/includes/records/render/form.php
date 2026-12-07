<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function agend_apps_records_form_notice( string $message ): string {
	return '<p class="agend-form__notice" role="status">' . esc_html( $message ) . '</p>';
}

function agend_apps_records_render_form( array $settings, array $opts = array() ): string {
	$preview      = ! empty( $opts['preview'] );
	$show_notices = $preview || current_user_can( 'manage_options' );
	$form_id      = (string) ( $settings['form_id'] ?? '' );

	if ( '' === $form_id ) {
		return $preview ? agend_apps_records_form_notice( __( 'Choose a published form in the block or widget settings.', 'agend-apps-core' ) ) : '';
	}

	$resolved = agend_apps_forms_find( $form_id );

	if ( is_wp_error( $resolved ) ) {
		return $show_notices ? agend_apps_records_form_notice( __( 'This published form could not be loaded. Check the form and the Agend connection.', 'agend-apps-core' ) ) : '';
	}

	$form       = $resolved['link'];
	$definition = $resolved['definition'];

	if ( ! agend_apps_forms_can_render( $definition ) ) {
		$notice = '';
		if ( $preview ) {
			$types = agend_apps_forms_unsupported_types( $definition );
			if ( ! empty( $definition['creates_login'] ) ) {
				$types[] = __( 'Create a login', 'agend-apps-core' );
			}
			if ( 'cart' === ( $definition['confirmation_mode'] ?? '' ) ) {
				$types[] = __( 'Add to cart', 'agend-apps-core' );
			}

			$notice = agend_apps_records_form_notice(
				$types
					? sprintf(
						__( 'This form opens on the member portal. Features unavailable on the website: %s.', 'agend-apps-core' ),
						implode( ', ', $types )
					)
					: __( 'This form opens on the member portal.', 'agend-apps-core' )
			);
		}

		$url = esc_url( $form['url'], array( 'https' ) );

		if ( '' === $url ) {
			return $notice;
		}

		if ( ! $preview ) {
			wp_enqueue_style( 'agend-apps-records-form' );
		}

		return $notice . '<a class="agend-form__button wp-element-button" href="' . $url . '">' . esc_html( $form['name'] ) . '</a>';
	}

	$site_key = (string) ( $definition['organisation_turnstile_site_key'] ?? '' );

	if ( '' === $site_key ) {
		return $show_notices
			? agend_apps_records_form_notice( __( 'Set up Turnstile for this organisation and website in Agend Dashboard under Bot protection.', 'agend-apps-core' ) )
			: '';
	}

	if ( ! $preview ) {
		wp_enqueue_style( 'agend-apps-records-form' );
		wp_enqueue_script( 'agend-apps-records-form' );
	}

	$id          = wp_unique_id( 'agend-form-' );
	$endpoint    = rest_url( 'agend-apps/v1/forms/' . rawurlencode( $form_id ) . '/submissions' );
	$nonce       = ! $preview && is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '';
	$button      = trim( (string) ( $settings['button_label'] ?? '' ) ) ?: __( 'Submit', 'agend-apps-core' );
	$colour      = sanitize_hex_color( (string) ( $settings['button_colour'] ?? '' ) );
	$description = (string) ( $definition['description'] ?? '' );
	$initial     = ! $preview ? ' data-agend-form' : '';

	ob_start();
	?>
	<div class="agend-form<?php echo $colour ? ' agend-form--button-colour' : ''; ?>"<?php echo $initial; ?> data-endpoint="<?php echo esc_url( $endpoint ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" data-site-key="<?php echo esc_attr( $site_key ); ?>"<?php if ( $colour ) : ?> style="--agend-form-button-background:<?php echo esc_attr( $colour ); ?>"<?php endif; ?>>
		<form aria-label="<?php echo esc_attr( $definition['name'] ?? $form['name'] ); ?>">
			<?php if ( '' !== $description ) : ?>
				<p><?php echo esc_html( $description ); ?></p>
			<?php endif; ?>
			<fieldset<?php echo $preview ? ' disabled' : ''; ?> class="agend-form__fields">
				<?php
				foreach ( $definition['fields'] as $index => $field ) {
					echo agend_apps_records_render_form_field( $field, $id . '-' . $index ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				?>
			</fieldset>
			<?php if ( ! $preview ) : ?>
				<div data-agend-form-captcha></div>
			<?php endif; ?>
			<p class="agend-form__status" data-agend-form-status role="alert" hidden></p>
			<button class="agend-form__button wp-element-button" type="submit" disabled><?php echo esc_html( $button ); ?></button>
		</form>
		<p class="agend-form__confirmation" data-agend-form-confirmation role="status" tabindex="-1" hidden></p>
		<?php if ( ! $preview ) : ?>
			<noscript><?php esc_html_e( 'Enable JavaScript to submit this form.', 'agend-apps-core' ); ?></noscript>
		<?php endif; ?>
	</div>
	<?php
	return (string) ob_get_clean();
}

function agend_apps_records_render_form_field( array $field, string $id ): string {
	$type        = (string) $field['field_type'];
	$field_id    = (string) $field['id'];
	$label       = (string) ( $field['label'] ?? '' );
	$placeholder = (string) ( $field['placeholder'] ?? '' );
	$help        = (string) ( $field['help_text'] ?? '' );
	$default     = (string) ( $field['default_value'] ?? '' );
	$required    = ! empty( $field['required'] );
	$marker      = $required ? ' <span aria-hidden="true">*</span>' : '';
	$required_ui = $required ? ' required' : '';
	$described   = esc_attr( trim( ( '' !== $help ? $id . '-help ' : '' ) . $id . '-error' ) );
	$group       = in_array( $type, array( 'checkboxes', 'radio', 'name' ), true );

	switch ( $type ) {
		case 'hidden':
			return '<input type="hidden" data-field-id="' . esc_attr( $field_id ) . '" data-field-type="hidden" value="' . esc_attr( $default ) . '">';
		case 'section_heading':
			return '<h3 class="agend-form__heading">' . esc_html( $label ) . '</h3>';
		case 'content_block':
			return '<div class="agend-form__content">' . wp_kses_post( (string) ( $field['rich_text'] ?? $label ) ) . '</div>';
	}

	ob_start();
	?>
	<div class="agend-form__field" data-field-id="<?php echo esc_attr( $field_id ); ?>" data-field-type="<?php echo esc_attr( $type ); ?>">
		<?php if ( $group ) : ?>
			<fieldset aria-describedby="<?php echo $described; ?>">
				<legend><?php echo esc_html( $label ) . $marker; ?></legend>
		<?php elseif ( ! in_array( $type, array( 'checkbox', 'consent' ), true ) ) : ?>
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ) . $marker; ?></label>
		<?php endif; ?>

		<?php
		switch ( $type ) {
			case 'textarea':
				?>
				<textarea id="<?php echo esc_attr( $id ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>" aria-describedby="<?php echo $described; ?>" rows="4"<?php echo $required_ui; ?>><?php echo esc_textarea( $default ); ?></textarea>
				<?php
				break;

			case 'select':
				?>
				<select id="<?php echo esc_attr( $id ); ?>" aria-describedby="<?php echo $described; ?>"<?php echo $required_ui; ?>>
					<option value=""><?php echo esc_html( $placeholder ?: __( 'Choose an option', 'agend-apps-core' ) ); ?></option>
					<?php foreach ( $field['options'] as $option ) : ?>
						<option value="<?php echo esc_attr( $option ); ?>"<?php echo $option === $default ? ' selected' : ''; ?>><?php echo esc_html( $option ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php
				break;

			case 'radio':
			case 'checkboxes':
				$is_radio = 'radio' === $type;
				foreach ( $field['options'] as $option ) {
					$state = $is_radio ? $required_ui . ( $option === $default ? ' checked' : '' ) : '';
					?>
					<label class="agend-form__choice">
						<input type="<?php echo $is_radio ? 'radio' : 'checkbox'; ?>" name="<?php echo esc_attr( $id ); ?>" value="<?php echo esc_attr( $option ); ?>"<?php echo $state; ?>>
						<?php echo esc_html( $option ); ?>
					</label>
					<?php
				}
				break;

			case 'name':
				$parts = array(
					'first' => array( __( 'First name', 'agend-apps-core' ), 'given-name' ),
					'last'  => array( __( 'Last name', 'agend-apps-core' ), 'family-name' ),
				);
				?>
				<div class="agend-form__name">
					<?php foreach ( $parts as $part => $part_settings ) : ?>
						<label>
							<?php echo esc_html( $part_settings[0] ); ?>
							<input type="text" data-part="<?php echo esc_attr( $part ); ?>" autocomplete="<?php echo esc_attr( $part_settings[1] ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>"<?php echo $required_ui; ?>>
						</label>
					<?php endforeach; ?>
				</div>
				<?php
				break;

			case 'checkbox':
			case 'consent':
				$agreement = 'consent' === $type ? ( (string) ( $field['rich_text'] ?? '' ) ?: esc_html( $label ) ) : esc_html( $label );
				$terms     = 'consent' === $type ? esc_url( (string) ( $field['terms_url'] ?? '' ), array( 'https' ) ) : '';
				?>
				<div class="agend-form__choice">
					<input id="<?php echo esc_attr( $id ); ?>" type="checkbox" aria-describedby="<?php echo $described; ?>"<?php echo $required_ui; ?><?php echo 'checkbox' === $type && 'true' === $default ? ' checked' : ''; ?>>
					<label for="<?php echo esc_attr( $id ); ?>">
						<?php echo wp_kses( $agreement, array( 'a' => array( 'href' => true ), 'strong' => array(), 'em' => array(), 'b' => array(), 'i' => array(), 'u' => array(), 'br' => array(), 'span' => array() ) ) . $marker; ?>
					</label>
				</div>
				<?php if ( '' !== $terms ) : ?>
					<a href="<?php echo $terms; ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Read the terms', 'agend-apps-core' ); ?></a>
				<?php endif; ?>
				<?php
				break;

			default:
				$input_types = array( 'email' => 'email', 'phone' => 'tel', 'date' => 'date' );
				?>
				<input type="<?php echo esc_attr( $input_types[ $type ] ?? 'text' ); ?>" id="<?php echo esc_attr( $id ); ?>" value="<?php echo esc_attr( $default ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>" aria-describedby="<?php echo $described; ?>"<?php echo $required_ui; ?><?php echo 'number' === $type ? ' inputmode="decimal"' : ''; ?>>
				<?php
				break;
		}
		?>

		<?php if ( $group ) : ?>
			</fieldset>
		<?php endif; ?>
		<?php if ( '' !== $help ) : ?>
			<p class="agend-form__help" id="<?php echo esc_attr( $id . '-help' ); ?>"><?php echo esc_html( $help ); ?></p>
		<?php endif; ?>
		<p class="agend-form__error" id="<?php echo esc_attr( $id . '-error' ); ?>" data-agend-form-error hidden></p>
	</div>
	<?php

	return (string) ob_get_clean();
}
