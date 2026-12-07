<?php
/**
 * @package Agend\Tests
 */

declare( strict_types=1 );

namespace Agend\Tests\Core;

use Agend\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/app-urls.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/assets.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/ssr-detail.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/fragments.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/fields.php';

/**
 * Course member prices, server-rendered: the Course Pricing panel shows the
 * member price beside the course price and marks the signed-in member's own
 * price (`viewer_price`, on a bearer-enriched read) as theirs, mirroring
 * coursePriceRows() in assets/js/courses-catalogue.js. The record fields a
 * card template uses read the same prices.
 */
final class CourseMemberPriceTest extends TestCase {

	private const PLAIN = array(
		'id'             => 'c0ffee00-0000-4000-8000-000000000001',
		'title'          => 'First Aid Basics',
		'is_free'        => false,
		'base_price'     => 120,
		'member_price'   => null,
		'member_pricing' => 'none',
	);

	/**
	 * @param array $overrides Fields to change on the plain course.
	 * @return array
	 */
	private function course( array $overrides = array() ): array {
		return array_merge( self::PLAIN, $overrides );
	}

	/**
	 * @param array $course The course.
	 * @return array<int, array{0: string, 1: string, 2: bool, 3: bool}> Label, value, yours, other.
	 */
	private function rows( array $course ): array {
		return array_map(
			static function ( array $row ): array {
				return array( $row['label'], $row['value'], $row['yours'], $row['other'] );
			},
			agend_apps_records_ssr_lms_price_rows( $course )
		);
	}

	private function panel( array $course ): string {
		return agend_apps_records_fragment_course_enrolment( $course, 'first-aid-basics' );
	}

	#[Test]
	public function should_show_free_for_members_beside_the_course_price(): void {
		$rows = $this->rows( $this->course( array( 'base_price' => 89, 'member_price' => 0, 'member_pricing' => 'free' ) ) );

		self::assertSame( array( array( 'Members', 'Free', false, false ), array( 'Non-Members', '$89.00', false, false ) ), $rows );
	}

	#[Test]
	public function should_show_the_discounted_member_price_beside_the_course_price(): void {
		$rows = $this->rows( $this->course( array( 'member_price' => 60, 'member_pricing' => 'discounted' ) ) );

		self::assertSame( array( array( 'Members', '$60.00', false, false ), array( 'Non-Members', '$120.00', false, false ) ), $rows );
	}

	#[Test]
	public function should_render_the_panel_with_a_row_per_price_and_the_free_member_price_marked_free(): void {
		$html = $this->panel( $this->course( array( 'base_price' => 89, 'member_price' => 0, 'member_pricing' => 'free' ) ) );

		self::assertStringContainsString(
			'<div class="agend-lms-detail__price-row"><span class="agend-lms-detail__price-label">Members</span><span class="agend-lms-detail__price-value is-free">Free</span></div>'
			. '<div class="agend-lms-detail__price-row"><span class="agend-lms-detail__price-label">Non-Members</span><span class="agend-lms-detail__price-value">$89.00</span></div>',
			$html
		);
	}

	#[Test]
	public function should_render_a_course_without_a_member_price_as_one_price_row(): void {
		$html = $this->panel( self::PLAIN );

		self::assertSame( 1, substr_count( $html, 'agend-lms-detail__price-row' ) );
		self::assertStringContainsString(
			'<div class="agend-lms-detail__price-row"><span class="agend-lms-detail__price-label">Price</span><span class="agend-lms-detail__price-value">$120.00</span></div>',
			$html
		);
	}

	#[Test]
	public function should_render_a_free_course_as_free_whatever_its_member_price(): void {
		self::assertSame( array( array( 'Price', 'Free', false, false ) ), $this->rows( $this->course( array( 'is_free' => true, 'member_price' => 0, 'member_pricing' => 'free', 'viewer_price' => 0 ) ) ) );
	}

	#[Test]
	public function should_mark_no_row_when_the_course_carries_no_viewer_price(): void {
		$rows = $this->rows( $this->course( array( 'member_price' => 60, 'member_pricing' => 'discounted' ) ) );

		self::assertSame( array( false, false ), array_column( $rows, 2 ) );
		self::assertSame( array( false, false ), array_column( $rows, 3 ) );
	}

	#[Test]
	public function should_mark_the_member_row_when_the_viewer_pays_the_member_price(): void {
		$html = $this->panel( $this->course( array( 'base_price' => 89, 'member_price' => 0, 'member_pricing' => 'free', 'viewer_price' => 0 ) ) );

		self::assertStringContainsString( '<div class="agend-lms-detail__price-row is-yours"><span class="agend-lms-detail__price-label">Members</span>', $html );
		self::assertStringContainsString( '<div class="agend-lms-detail__price-row is-other"><span class="agend-lms-detail__price-label">Non-Members</span>', $html );
	}

	#[Test]
	public function should_mark_the_non_member_row_when_a_signed_in_non_member_pays_the_course_price(): void {
		$rows = $this->rows( $this->course( array( 'member_price' => 60, 'member_pricing' => 'discounted', 'viewer_price' => 120 ) ) );

		self::assertSame( array( array( 'Members', '$60.00', false, true ), array( 'Non-Members', '$120.00', true, false ) ), $rows );
	}

	#[Test]
	public function should_add_a_your_price_row_when_the_viewer_pays_a_membership_tier_price(): void {
		$rows = $this->rows( $this->course( array( 'member_price' => 60, 'member_pricing' => 'discounted', 'viewer_price' => 30 ) ) );

		self::assertSame(
			array(
				array( 'Members', '$60.00', false, true ),
				array( 'Non-Members', '$120.00', false, true ),
				array( 'Your price', '$30.00', true, false ),
			),
			$rows
		);
	}

	#[Test]
	public function should_keep_a_single_price_unmarked_when_the_viewer_pays_the_course_price(): void {
		self::assertSame( array( array( 'Price', '$120.00', false, false ) ), $this->rows( $this->course( array( 'viewer_price' => 120 ) ) ) );
	}

	#[Test]
	public function should_use_the_site_label_for_the_non_member_price_and_escape_it(): void {
		add_filter(
			'agend_apps_non_member_label',
			static function (): string {
				return '<b>Public</b>';
			}
		);

		$html = agend_apps_records_ssr_lms_price_rows_html( $this->course( array( 'member_price' => 60, 'member_pricing' => 'discounted' ) ) );

		self::assertStringContainsString( '<span class="agend-lms-detail__price-label">&lt;b&gt;Public&lt;/b&gt;</span>', $html );
		self::assertStringNotContainsString( '<b>', $html );
	}

	#[Test]
	public function should_read_the_viewer_price_as_the_course_price_field_when_the_read_carries_it(): void {
		self::assertSame( 30, agend_apps_records_field_value( 'course:price', 'course', $this->course( array( 'viewer_price' => 30 ) ) ) );
		self::assertSame( 120, agend_apps_records_field_value( 'course:price', 'course', self::PLAIN ) );
		self::assertSame( 0, agend_apps_records_field_value( 'course:price', 'course', $this->course( array( 'is_free' => true, 'viewer_price' => 30 ) ) ) );
	}

	#[Test]
	public function should_read_the_member_and_non_member_price_fields(): void {
		$free = $this->course( array( 'base_price' => 89, 'member_price' => 0, 'member_pricing' => 'free', 'viewer_price' => 0 ) );

		self::assertSame( 0, agend_apps_records_field_value( 'course:member_price', 'course', $free ) );
		self::assertSame( 89, agend_apps_records_field_value( 'course:non_member_price', 'course', $free ) );
		self::assertNull( agend_apps_records_field_value( 'course:member_price', 'course', self::PLAIN ) );
		self::assertSame( 'Free', agend_apps_records_format_field( 0, 'price' ) );
	}
}
