<?php
/**
 * Dedicated Events/Courses catalogue pages.
 *
 * A catalogue widget's detail routing has always resolved against whatever
 * page hosts the widget instance (see routing.php and
 * ssr-detail.php), so a catalogue placed as a homepage
 * CTA turns the homepage into the detail page for whatever item a visitor
 * opens. This class lets a site nominate one dedicated page per catalogue
 * type; every widget instance then links back to that page instead of taking
 * over its own host page. With no page configured for a type, behaviour is
 * unchanged from before this class existed.
 *
 * Loaded unconditionally from the plugin bootstrap, like the settings file,
 * so the wp:4 redirect below and the widgets' page_url()/detail_url() calls
 * work even before Elementor or Agend Apps Core finish bootstrapping.
 *
 * @package Agend_Apps_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Static accessor for the dedicated catalogue pages (Events, Courses).
 */
class Agend_Apps_Records_Pages {
	/** Ordered category-to-template rows, stored independently of Agend events. */
	const EVENT_CATEGORY_TEMPLATES_OPTION = 'agend_apps_event_category_templates';

	/** Sanitises rows and applies the staff-specified order, keeping ties stable. */
	public static function sanitize_event_category_templates( $value ): array {
		$rows = array();
		foreach ( is_array( $value ) ? array_values( $value ) : array() as $index => $row ) {
			if ( ! is_array( $row ) || ! is_scalar( $row['category_id'] ?? null ) || ! is_scalar( $row['template_id'] ?? null ) ) {
				continue;
			}
			$category = sanitize_text_field( (string) $row['category_id'] );
			$template = absint( $row['template_id'] );
			if ( '' === $category || 0 === $template ) {
				continue;
			}
			$rows[] = array( 'category_id' => $category, 'template_id' => $template, 'order' => is_numeric( $row['order'] ?? null ) ? (float) $row['order'] : $index + 1, 'index' => $index );
		}
		usort( $rows, static function ( array $a, array $b ): int {
			return ( $a['order'] <=> $b['order'] ) ?: ( $a['index'] <=> $b['index'] );
		} );
		return array_map( static function ( array $row ): array {
			return array( 'category_id' => $row['category_id'], 'template_id' => $row['template_id'] );
		}, $rows );
	}

	/** Ordered mappings. Invalid or empty rows never override the default. */
	public static function event_category_templates(): array {
		return self::sanitize_event_category_templates( get_option( self::EVENT_CATEGORY_TEMPLATES_OPTION, array() ) );
	}

	/** The first configured category present on this event wins. */
	public static function event_detail_template_id( array $event ): int {
		$categories = array();
		foreach ( (array) ( $event['categories'] ?? array() ) as $category ) {
			$id = is_array( $category ) ? ( $category['id'] ?? $category['category_id'] ?? '' ) : $category;
			if ( is_scalar( $id ) && '' !== (string) $id ) {
				$categories[] = (string) $id;
			}
		}
		foreach ( array( $event['category_id'] ?? '', $event['category']['id'] ?? '', $event['primary_category']['id'] ?? '' ) as $id ) {
			if ( is_scalar( $id ) && '' !== (string) $id ) {
				$categories[] = (string) $id;
			}
		}
		foreach ( self::event_category_templates() as $row ) {
			if ( in_array( $row['category_id'], $categories, true ) ) {
				return $row['template_id'];
			}
		}
		return self::detail_template_id( 'event' );
	}

	/** Category mappings also enable server rendering without a default template. */
	public static function has_detail_template( string $type ): bool {
		return self::detail_template_id( $type ) > 0 || ( 'event' === $type && array() !== self::event_category_templates() );
	}

	/**
	 * Per-type configuration: the option storing the configured page id, the
	 * detail URL path segment, the rewrite-endpoint query var, and the legacy
	 * (non-pretty) query-string parameter name.
	 *
	 * @return array<string, array{option: string, segment: string, query_var: string, legacy: string}>
	 */
	public static function types(): array {
		return array(
			'event'  => array(
				'option'    => AGEND_APPS_RECORDS_EVENTS_PAGE_OPTION,
				'segment'   => 'event/',
				'query_var' => 'event',
				'legacy'    => 'agend_event',
			),
			'course' => array(
				'option'    => AGEND_APPS_RECORDS_COURSES_PAGE_OPTION,
				'segment'   => 'course/',
				'query_var' => 'course',
				'legacy'    => 'agend_course',
			),
			// /{page}/job/{slug}/ arrives on the namespaced `agend_job`
			// query var, which is also the plain-permalink parameter.
			'job'    => array(
				'option'    => AGEND_APPS_RECORDS_JOBS_PAGE_OPTION,
				'segment'   => 'job/',
				'query_var' => 'agend_job',
				'legacy'    => 'agend_job',
			),
			// The directory detail path is /{page}/listing/{slug}/ like the
			// others, but the slug arrives on a namespaced private query var
			// (see routing.php).
			'listing' => array(
				'option'    => AGEND_APPS_RECORDS_DIRECTORY_PAGE_OPTION,
				'segment'   => 'listing/',
				'query_var' => 'agend_dir_listing',
				'legacy'    => 'agend_listing',
			),
		);
	}

	/**
	 * Resolves the configured dedicated page id for a catalogue type.
	 *
	 * Returns 0 for an unknown type, an unset option, or a configured page
	 * that is no longer a published page (trashed, deleted, or converted to
	 * another post type), the same as unset, so a widget silently falls back
	 * to today's host-page behaviour rather than linking to a dead page.
	 *
	 * @param string $type 'event' or 'course'.
	 * @return int The dedicated page id, or 0 when unset/invalid.
	 */
	public static function page_id( string $type ): int {
		$types = self::types();
		if ( ! isset( $types[ $type ] ) ) {
			return 0;
		}

		$id = absint( get_option( $types[ $type ]['option'], 0 ) );
		if ( 0 === $id ) {
			return 0;
		}

		$post = get_post( $id );
		if ( ! ( $post instanceof WP_Post ) || 'page' !== $post->post_type || 'publish' !== $post->post_status ) {
			return 0;
		}

		/**
		 * Filters the resolved dedicated page id for a catalogue type.
		 *
		 * Only ever called with a validated, published page id, so a filter
		 * cannot use this hook to resurrect a trashed page; it can only
		 * redirect an already-valid configuration elsewhere.
		 *
		 * @param int    $id   The validated dedicated page id.
		 * @param string $type 'event' or 'course'.
		 */
		$id = absint( apply_filters( 'agend_apps_records_dedicated_page_id', $id, $type ) );

		// A site's existing add_filter() on the pre-rename hook name still
		// applies for one release.
		return absint( apply_filters_deprecated( 'agend_elementor_dedicated_page_id', array( $id, $type ), '1.8.0', 'agend_apps_records_dedicated_page_id' ) );
	}

	/**
	 * The dedicated page's URL, or an empty string when unset.
	 *
	 * @param string $type 'event' or 'course'.
	 * @return string The page URL, or ''.
	 */
	public static function page_url( string $type ): string {
		$id = self::page_id( $type );
		if ( 0 === $id ) {
			return '';
		}

		$url = get_permalink( $id );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Builds an item's detail URL against a given host page id.
	 *
	 * Pretty permalinks: {page}/{segment}{slug}/. Otherwise the legacy
	 * ?agend_event=/?agend_course= query parameter appended to the page URL.
	 * An empty slug returns the bare page URL (no dangling path segment or
	 * query parameter).
	 *
	 * @param array<string, string> $type_cfg One entry from self::types().
	 * @param int                   $page_id  The host page id to build against.
	 * @param string                $slug     The item slug.
	 * @return string The detail URL, or '' when the page id has no permalink.
	 */
	private static function build_url( array $type_cfg, int $page_id, string $slug ): string {
		$base = get_permalink( $page_id );
		if ( ! is_string( $base ) || '' === $base ) {
			return '';
		}

		if ( '' === $slug ) {
			return $base;
		}

		if ( get_option( 'permalink_structure' ) ) {
			return trailingslashit( $base ) . $type_cfg['segment'] . rawurlencode( $slug ) . '/';
		}

		$sep = false !== strpos( $base, '?' ) ? '&' : '?';
		return $base . $sep . $type_cfg['legacy'] . '=' . rawurlencode( $slug );
	}

	/**
	 * Resolves an item's detail URL: the configured dedicated page when set,
	 * else the given fallback host page (today's behaviour, unchanged).
	 *
	 * @param string $type              'event' or 'course'.
	 * @param string $slug              The item slug.
	 * @param int    $fallback_page_id  The host page id to fall back to when
	 *                                  no dedicated page is configured.
	 * @return string The detail URL, or '' when neither page resolves.
	 */
	public static function detail_url( string $type, string $slug, int $fallback_page_id = 0 ): string {
		$types = self::types();
		if ( ! isset( $types[ $type ] ) ) {
			return '';
		}
		$type_cfg = $types[ $type ];

		$dedicated_id = self::page_id( $type );
		$page_id      = $dedicated_id > 0 ? $dedicated_id : $fallback_page_id;

		$url = $page_id > 0 ? self::build_url( $type_cfg, $page_id, $slug ) : '';

		/**
		 * Filters a catalogue item's resolved detail URL.
		 *
		 * @param string $url     The resolved detail URL, or ''.
		 * @param string $type    'event' or 'course'.
		 * @param string $slug    The item slug.
		 * @param int    $page_id The host page id the URL was built against (0 when unresolved).
		 */
		$url = (string) apply_filters( 'agend_apps_records_detail_url', $url, $type, $slug, $page_id );

		// A site's existing add_filter() on the pre-rename hook name still
		// applies for one release.
		return (string) apply_filters_deprecated( 'agend_elementor_detail_url', array( $url, $type, $slug, $page_id ), '1.8.0', 'agend_apps_records_detail_url' );
	}

	/**
	 * Whether the given page id is the configured dedicated page for a type.
	 *
	 * @param string $type    'event' or 'course'.
	 * @param int    $page_id The page id to test.
	 * @return bool True when $page_id is the configured dedicated page.
	 */
	public static function is_dedicated_page( string $type, int $page_id ): bool {
		return $page_id > 0 && $page_id === self::page_id( $type );
	}

	/**
	 * Decides whether a request for an item on the given page should redirect
	 * to the dedicated page instead.
	 *
	 * Empty when the slug is empty, when no dedicated page is configured for
	 * the type, or when the current page already is the dedicated page.
	 *
	 * @param string $type             'event' or 'course'.
	 * @param string $slug             The item slug.
	 * @param int    $current_page_id  The page id the request landed on.
	 * @return string The dedicated page's detail URL to redirect to, or ''.
	 */
	public static function redirect_target( string $type, string $slug, int $current_page_id ): string {
		if ( '' === $slug ) {
			return '';
		}
		if ( 0 === self::page_id( $type ) ) {
			return '';
		}
		if ( self::is_dedicated_page( $type, $current_page_id ) ) {
			return '';
		}

		return self::detail_url( $type, $slug );
	}

	/**
	 * Decides where a visitor is sent instead of an item's detail URL when
	 * the detail is behind a sign-in.
	 *
	 * The pure decision a catalogue's rendered detail links and a request-time
	 * redirect share, so the two cannot disagree about who is gated. The
	 * sign-in URL carries the detail URL as its return address, so a visitor
	 * lands back on the detail once they have signed in.
	 *
	 * Empty when the detail is not gated (`$require_login` off), when the
	 * visitor is already signed in, or when there is no detail URL to return
	 * to; the caller then keeps the detail URL as it is.
	 *
	 * @param string $detail_url    The item's detail URL.
	 * @param bool   $require_login Whether the detail requires a signed-in visitor.
	 * @return string The sign-in URL to use instead, or ''.
	 */
	public static function login_target( string $detail_url, bool $require_login ): string {
		if ( ! $require_login || '' === $detail_url || is_user_logged_in() ) {
			return '';
		}

		return wp_login_url( $detail_url );
	}

	/**
	 * The configured Elementor detail template id for a type, or 0 when none.
	 *
	 * Nothing reads this until the detail-template settings fields exist; the
	 * option names are fixed here so those fields and the SSR resolvers agree.
	 *
	 * @param string $type 'event' or 'course'.
	 * @return int The template post id, or 0.
	 */
	public static function detail_template_id( string $type ): int {
		if ( ! isset( self::types()[ $type ] ) ) {
			return 0;
		}
		return absint( get_option( 'agend_elementor_' . $type . '_detail_template', 0 ) );
	}
}

/** Registers the ordered overrides beside the existing default detail template. */
function agend_apps_records_register_event_category_templates(): void {
	register_setting( 'agend_elementor_settings', Agend_Apps_Records_Pages::EVENT_CATEGORY_TEMPLATES_OPTION, array(
		'type' => 'array',
		'sanitize_callback' => array( 'Agend_Apps_Records_Pages', 'sanitize_event_category_templates' ),
		'default' => array(),
	) );
	add_settings_field( Agend_Apps_Records_Pages::EVENT_CATEGORY_TEMPLATES_OPTION, __( 'Event category detail templates', 'agend-apps-core' ), 'agend_apps_records_settings_field_event_category_templates', 'agend-elementor', 'agend_elementor_section_pages' );
}
add_action( 'admin_init', 'agend_apps_records_register_event_category_templates' );

/** Staff can add a mapping in the empty row and change the numeric order. */
function agend_apps_records_settings_field_event_category_templates(): void {
	$rows       = Agend_Apps_Records_Pages::event_category_templates();
	$response   = function_exists( 'agend_apps_events_get_categories' ) ? agend_apps_events_get_categories() : null;
	$categories = array();
	foreach ( ! is_wp_error( $response ) && is_array( $response['data'] ?? null ) ? $response['data'] : array() as $category ) {
		if ( is_array( $category ) && is_scalar( $category['id'] ?? null ) && is_scalar( $category['name'] ?? null ) ) {
			$categories[ (string) $category['id'] ] = (string) $category['name'];
		}
	}
	$templates = class_exists( 'Agend_Apps_Templates' ) ? Agend_Apps_Templates::options( __( 'Select a template', 'agend-apps-core' ) ) : array( '' => __( 'Select a template', 'agend-apps-core' ) );
	// Retain saved mappings even if a catalogue or a template is unavailable.
	foreach ( $rows as $row ) {
		if ( ! isset( $categories[ $row['category_id'] ] ) ) {
			$categories[ $row['category_id'] ] = $row['category_id'];
		}
		if ( ! isset( $templates[ $row['template_id'] ] ) ) {
			$templates[ $row['template_id'] ] = sprintf( __( 'Template #%d (unavailable)', 'agend-apps-core' ), $row['template_id'] );
		}
	}
	$rows[] = array( 'category_id' => '', 'template_id' => 0 );
	echo '<table><thead><tr><th>' . esc_html__( 'Order', 'agend-apps-core' ) . '</th><th>' . esc_html__( 'Event category', 'agend-apps-core' ) . '</th><th>' . esc_html__( 'Detail template', 'agend-apps-core' ) . '</th></tr></thead><tbody>';
	foreach ( $rows as $index => $row ) {
		$name = Agend_Apps_Records_Pages::EVENT_CATEGORY_TEMPLATES_OPTION . '[' . $index . ']';
		echo '<tr><td><input type="number" min="1" class="small-text" name="' . esc_attr( $name . '[order]' ) . '" value="' . esc_attr( (string) ( $index + 1 ) ) . '" aria-label="' . esc_attr__( 'Order', 'agend-apps-core' ) . '" /></td><td><select name="' . esc_attr( $name . '[category_id]' ) . '" aria-label="' . esc_attr__( 'Event category', 'agend-apps-core' ) . '"><option value="">' . esc_html__( 'No override', 'agend-apps-core' ) . '</option>';
		foreach ( $categories as $id => $label ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $row['category_id'], (string) $id, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td><td><select name="' . esc_attr( $name . '[template_id]' ) . '" aria-label="' . esc_attr__( 'Detail template', 'agend-apps-core' ) . '">';
		foreach ( $templates as $id => $label ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $row['template_id'], (int) $id, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';
	}
	echo '</tbody></table><p class="description">' . esc_html__( 'The first listed matching category wins. Change Order and save to reorder. Use the empty row and save to add another mapping. Choose No override to remove a row. Events without a matching category use the default event detail template.', 'agend-apps-core' ) . '</p>';
}

/**
 * Redirects a catalogue detail request to its dedicated page.
 *
 * Runs on `wp` at priority 4, before the SSR virtual-page swap at priority 5
 * (ssr-detail.php), so a request that lands on a
 * non-dedicated page with an item slug is sent to the dedicated page before
 * anything renders there. GET requests only, and only for the main query on
 * a normal front-end document request.
 */
function agend_apps_records_maybe_redirect_to_dedicated_page(): void {
	if ( is_admin() || wp_doing_ajax() || is_feed() || is_embed() ) {
		return;
	}
	if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
		return;
	}
	if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) {
		return;
	}

	global $wp_query;
	if ( ! $wp_query->is_main_query() ) {
		return;
	}

	$current_page_id = get_queried_object_id();

	foreach ( Agend_Apps_Records_Pages::types() as $type => $cfg ) {
		// The pretty path sets the rewrite-endpoint query var directly; the
		// legacy ?agend_event=/?agend_course= form arrives as a public query
		// var too (registered in routing.php), so both
		// forms are visible the same way here.
		$slug = sanitize_title( (string) get_query_var( $cfg['query_var'] ) );
		if ( '' === $slug ) {
			$slug = sanitize_title( (string) get_query_var( $cfg['legacy'] ) );
		}
		if ( '' === $slug ) {
			continue;
		}

		$target = Agend_Apps_Records_Pages::redirect_target( $type, $slug, $current_page_id );
		if ( '' === $target ) {
			continue;
		}

		wp_safe_redirect( esc_url_raw( $target ), 301 );
		exit;
	}
}
add_action( 'wp', 'agend_apps_records_maybe_redirect_to_dedicated_page', 4 );
