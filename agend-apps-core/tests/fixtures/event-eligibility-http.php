<?php
/** Test-only HTTP entry point. Viewer inputs configure doubles, never production. @package Agend\Tests */
// The virtual-page path needs the object-accepting WordPress post constructor
// and a query that carries normal WordPress properties. Keep these local to CGI.
class WP_Post extends stdClass {
	public $ID = 0;
	public $post_type = 'page';
	public $post_status = 'publish';
	public $post_author = 0;
	public $post_date = '';
	public $post_date_gmt = '';
	public $post_modified = '';
	public $post_modified_gmt = '';
	public function __construct( $fields = array() ) { foreach ( $fields as $key => $value ) { $this->$key = $value; } }
}
class WP_Query extends stdClass {}
function setup_postdata( $post ) {}
function get_the_ID() { return $GLOBALS['post']->ID ?? 0; }
require_once __DIR__ . '/event-eligibility-runtime.php';

Agend_Test_WP::reset();
$viewer = $_GET['viewer'] ?? 'eligible';
$surface = $_GET['surface'] ?? 'both';
Agend_Test_WP::set_filter( 'agend_apps_bearer_token', 'signed-out' === $viewer ? '' : 'member-' . $viewer );
Agend_Test_WP::set_filter( 'agend_apps_events_get_tickets_response', 'outage' === $viewer ? new WP_Error( 'offline' ) : array( 'data' => array(
	array(
		'ticket' => array( 'description' => "Complete the form first.\n[when eligible]\n<a href=\"https://example.test/private-enrol\">Enrol now</a>" ),
		'audience' => 'no-restriction' === $viewer ? null : array( 'eligible' => 'eligible' === $viewer ),
	),
) ) );
add_action( 'agend_content_access_uncacheable_render', static function () { header( 'X-Test-Cache-Bypass: yes' ); } );
$extra = array( 'is_detail' => 'card' !== $surface, 'host_page_id' => 1 );
$type = 'non-event' === $surface ? 'course' : 'event';
Agend_Apps_Records_Record_Context::push( $type, array( 'slug' => 'intake', 'name' => 'Course intake' ), $extra );
$driver = new Agend_Content_Access_Elementor();
$html = '';
if ( in_array( $surface, array( 'rule', 'inverse', 'both', 'non-event', 'card' ), true ) ) {
	$rules = 'inverse' === $surface ? array( 'not_eligible' ) : ( 'both' === $surface ? array( 'eligible', 'not_eligible' ) : array( 'eligible' ) );
	foreach ( $rules as $rule ) {
		$element = new class( $rule ) {
			private string $rule;
			public function __construct( string $rule ) { $this->rule = $rule; }
			public function get_settings_for_display(): array { return array( Agend_Content_Access_Rules::ELEMENTOR_RULES_KEY => array( 'agend_event_ticket:' . $this->rule ) ); }
		};
		if ( $driver->maybe_suppress( true, $element ) ) {
			$html .= '<section id="' . $rule . '">Steps</section>';
		}
	}
}
if ( in_array( $surface, array( 'note', 'both', 'virtual' ), true ) ) {
	$html .= agend_apps_records_render_field( 'event:eligible_ticket_note', 'event', array( 'slug' => 'intake' ), $extra );
}
if ( 'ordinary' === $surface ) {
	$html = agend_apps_records_render_field( 'event:name', 'event', array( 'name' => 'Course intake' ), $extra );
}

if ( 'virtual' === $surface ) {
	require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/settings.php';
	require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/pages.php';
	require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/ssr-detail.php';
	$GLOBALS['wp_query'] = new WP_Query();
	$GLOBALS['wpdb'] = new wpdb();
	agend_apps_records_ssr_swap_to_virtual_page( new WP_Post( array( 'ID' => 1 ) ), 'intake', 'Intake', $html, 'event/', static function () {} );
	$cached = wp_cache_get( $GLOBALS['post']->ID, 'posts' );
	header( 'X-Test-Shared-Body: ' . ( '' === $cached->post_content ? 'empty' : 'unsafe' ) );
	// Use the stub's ordered dispatcher: plain apply_filters models one callback.
	$html = Agend_Test_WP::apply_registered( 'the_content', $cached->post_content );
}
header( 'X-Test-Do-Not-Cache: ' . ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ? 'yes' : 'no' ) );
echo $html;
