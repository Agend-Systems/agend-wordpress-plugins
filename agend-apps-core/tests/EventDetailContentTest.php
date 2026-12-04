<?php
/** @package Agend\Tests */
declare( strict_types=1 );

namespace Agend\Tests\Core;

use Agend\Tests\TestCase;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use WP_Post;

require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/assets.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/ssr-detail.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/fragments.php';

final class EventDetailContentTest extends TestCase {
	private function render( array $extra = array(), string $content = '' ): string {
		$event = array_merge( array(
			'name' => 'Annual Conference',
			'description' => '<p>About the event.</p>',
			'timezone' => 'Australia/Adelaide',
			'start_date' => '2027-02-28T14:00:00+10:30',
			'end_date' => '2027-03-03T16:00:00+10:30',
		), $extra );
		return agend_apps_records_render_events_detail( $event, 'conference', new WP_Post( array( 'ID' => 1, 'post_content' => $content ) ) );
	}

	public static function headingSettings(): array {
		$cases = array();
		foreach ( array( 'block', 'elementor' ) as $editor ) {
			$cases[ "$editor/default" ] = array( $editor, array(), 'About This Event' );
			$cases[ "$editor/on" ] = array( $editor, array( 'show_about_heading' => 'block' === $editor ? true : 'yes' ), 'About This Event' );
			$cases[ "$editor/off" ] = array( $editor, array( 'show_about_heading' => 'block' === $editor ? false : '', 'about_heading_text' => 'Hidden heading' ), null );
			$cases[ "$editor/custom" ] = array( $editor, array( 'about_heading_text' => 'Programme <Overview> & Details' ), 'Programme &lt;Overview&gt; &amp; Details' );
			$cases[ "$editor/empty" ] = array( $editor, array( 'about_heading_text' => '' ), 'About This Event' );
			$cases[ "$editor/whitespace" ] = array( $editor, array( 'about_heading_text' => " \t\n\r " ), 'About This Event' );
			$cases[ "$editor/padded" ] = array( $editor, array( 'about_heading_text' => " \tProgramme Overview\n " ), 'Programme Overview' );
		}
		return $cases;
	}

	#[Test]
	#[DataProvider( 'headingSettings' )]
	public function should_honour_the_saved_about_heading_without_changing_other_sections( string $editor, array $settings, ?string $title ): void {
		$content = '<!-- wp:group --><!-- wp:agend-apps/events-catalogue ' . wp_json_encode( $settings ) . ' /--><!-- /wp:group -->';
		if ( 'elementor' === $editor ) {
			update_post_meta( 1, '_elementor_edit_mode', 'builder' );
			update_post_meta( 1, '_elementor_data', wp_json_encode( array( array(
				'elType' => 'container',
				'elements' => array( array( 'elType' => 'widget', 'widgetType' => 'agend-events-catalogue', 'settings' => $settings ) ),
			) ) ) );
			// Elementor settings win over obsolete block content.
			$content = '<!-- wp:agend-apps/events-catalogue {"about_heading_text":"Stale heading"} /-->';
		}
		$html = $this->render( array(
			'speakers' => array( array( 'name' => 'Alex' ) ),
			'gallery_images' => array( 'https://example.test/one.jpg' ),
			'sponsors' => array( array( 'name' => 'Sponsor' ) ),
		), $content );

		self::assertSame( 1, preg_match( '/<section class="agend-ev-detail__section">(.*?)<\/section>/s', $html, $section ) );
		self::assertStringContainsString( '<div class="agend-ev-detail__body-text"><p>About the event.</p></div>', $section[1] );
		if ( null === $title ) {
			self::assertStringNotContainsString( '<h2', $section[1] );
		} else {
			self::assertStringContainsString( '<h2 class="agend-ev-detail__section-title">' . $title . '</h2>', $section[1] );
		}
		foreach ( array( 'Presenters', 'Gallery', 'Sponsors' ) as $heading ) {
			self::assertStringContainsString( '<h2 class="agend-ev-detail__section-title">' . $heading . '</h2>', $html );
		}
	}

	#[Test]
	public function should_preserve_the_default_heading_when_the_host_has_no_catalogue_settings(): void {
		self::assertStringContainsString( '<h2 class="agend-ev-detail__section-title">About This Event</h2>', $this->render() );
	}

	#[Test]
	public function should_ignore_old_elementor_settings_after_switching_back_to_blocks(): void {
		update_post_meta( 1, '_elementor_data', array( array( 'elType' => 'widget', 'widgetType' => 'agend-events-catalogue', 'settings' => array( 'show_about_heading' => '' ) ) ) );
		self::assertStringContainsString( '>About This Event</h2>', $this->render() );
	}

	#[Test]
	public function should_not_add_a_heading_or_description_section_when_the_description_is_empty(): void {
		$html = $this->render( array( 'description' => '' ) );
		self::assertStringNotContainsString( '>About This Event<', $html );
		self::assertStringNotContainsString( 'agend-ev-detail__body-text', $html );
	}

	#[Test]
	public function should_render_presenters_after_description_when_speakers_are_present(): void {
		$html = $this->render( array( 'speakers' => array(
			array( 'name' => 'Alex <Example>', 'title' => 'Director & Founder', 'bio' => '<p>Presenter biography.</p>', 'photo_url' => 'https://example.test/photo.jpg' ),
			array( 'name' => 'Sam Example' ),
		) ) );
		self::assertStringContainsString( 'Presenters', $html );
		self::assertStringContainsString( 'Alex &lt;Example&gt;', $html );
		self::assertStringContainsString( 'Director &amp; Founder', $html );
		self::assertStringContainsString( '<p>Presenter biography.</p>', $html );
		self::assertStringContainsString( 'src="https://example.test/photo.jpg"', $html );
		self::assertStringContainsString( 'alt="Alex &lt;Example&gt;"', $html );
		self::assertStringContainsString( 'Sam Example', $html );
		self::assertSame( 1, substr_count( $html, 'class="agend-ev-detail__presenter-photo"' ) );
		self::assertLessThan( strpos( $html, '>Presenters<' ), strpos( $html, 'About the event.' ) );
	}

	#[Test]
	public function should_render_gallery_when_images_are_present(): void {
		$html = $this->render( array( 'gallery_images' => array( 'https://example.test/one.jpg', 'https://example.test/two.jpg' ) ) );
		self::assertStringContainsString( '>Gallery<', $html );
		self::assertStringContainsString( 'src="https://example.test/one.jpg"', $html );
		self::assertStringContainsString( 'src="https://example.test/two.jpg"', $html );
		self::assertStringContainsString( 'alt="Annual Conference"', $html );
	}

	#[Test]
	public function should_omit_optional_sections_when_speakers_and_gallery_are_empty(): void {
		$html = $this->render( array( 'speakers' => array(), 'gallery_images' => array() ) );
		self::assertStringNotContainsString( '>Presenters<', $html );
		self::assertStringNotContainsString( '>Gallery<', $html );
	}

	#[Test]
	public function should_show_full_range_when_event_ends_on_another_day(): void {
		self::assertStringContainsString( 'Sunday, 28 February 2027, 2:00 pm - Wednesday, 3 March 2027, 4:00 pm', $this->render() );
	}

	#[Test]
	public function should_keep_single_day_format_when_event_ends_on_the_same_local_day(): void {
		self::assertSame( 'Sunday, 28 February 2027, 2:00 pm – 4:00 pm ACDT', agend_apps_records_ssr_ev_date_time( '2027-02-28T14:00:00+10:30', '2027-02-28T16:00:00+10:30', new DateTimeZone( 'Australia/Adelaide' ) ) );
	}

	#[Test]
	public function should_use_event_timezone_when_utc_dates_differ_but_local_day_matches(): void {
		self::assertSame( 'Monday, 1 March 2027, 10:00 am – 11:00 am ACDT', agend_apps_records_ssr_ev_date_time( '2027-02-28T23:30:00Z', '2027-03-01T00:30:00Z', new DateTimeZone( 'Australia/Adelaide' ) ) );
	}
}
