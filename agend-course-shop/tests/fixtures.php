<?php
/**
 * WooCommerce and database doubles for the course shop.
 *
 * @package Agend\Tests
 */

declare( strict_types=1 );

final class Agend_Test_Course_Shop_Date {
	private int $timestamp;
	public function __construct( int $timestamp ) {
		$this->timestamp = $timestamp;
	}
	public function getTimestamp(): int {
		return $this->timestamp;
	}
}

final class Agend_Test_Course_Shop_Line {
	public array $data;
	public function __construct( array $data ) {
		$this->data = $data + array( 'variation' => 0, 'quantity' => 1, 'total' => '250.00', 'tax' => '25.00', 'meta' => array() );
	}
	public function get_id(): int {
		return $this->data['id'];
	}
	public function get_product_id(): int {
		return $this->data['product'] ?? 0;
	}
	public function get_variation_id(): int {
		return $this->data['variation'];
	}
	public function get_quantity(): int {
		return $this->data['quantity'];
	}
	public function get_name(): string {
		return 'Course';
	}
	public function get_total(): string {
		return $this->data['total'];
	}
	public function get_total_tax(): string {
		return $this->data['tax'];
	}
	public function get_meta( string $key, bool $single = true ) {
		unset( $single );
		return $this->data['meta'][ $key ] ?? '';
	}
}

final class Agend_Test_Course_Shop_Order {
	public array $data;
	public function __construct( array $data ) {
		$this->data = $data + array( 'type' => 'shop_order', 'status' => 'processing', 'customer' => 10, 'paid' => 1000, 'lines' => array(), 'refunds' => array(), 'amount' => '0' );
	}
	public function get_id(): int {
		return $this->data['id'];
	}
	public function get_type(): string {
		return $this->data['type'];
	}
	public function get_status(): string {
		return $this->data['status'];
	}
	public function get_meta( string $key, bool $single = true ): string {
		unset( $single );
		return (string) ( $this->data['meta'][ $key ] ?? '' );
	}
	public function update_meta_data( string $key, string $value ): void {
		$this->data['meta'][ $key ] = $value;
	}
	public function save_meta_data(): void {
	}
	public function get_payment_method(): string {
		return $this->data['method'] ?? 'stripe';
	}
	public function has_status( array $statuses ): bool {
		return in_array( $this->data['status'], $statuses, true );
	}
	public function get_order_number(): string {
		return (string) $this->data['id'];
	}
	public function get_currency(): string {
		return 'AUD';
	}
	public function get_customer_id(): int {
		return $this->data['customer'];
	}
	public function get_items( string $type = 'line_item' ): array {
		unset( $type );
		return $this->data['lines'];
	}
	public function get_refunds(): array {
		return $this->data['refunds'];
	}
	public function get_total(): string {
		return '275.00';
	}
	public function get_amount(): string {
		return $this->data['amount'];
	}
	public function get_date_created(): Agend_Test_Course_Shop_Date {
		return new Agend_Test_Course_Shop_Date( 900 );
	}
	public function get_date_paid(): ?Agend_Test_Course_Shop_Date {
		return $this->data['paid'] ? new Agend_Test_Course_Shop_Date( $this->data['paid'] ) : null;
	}
	public function get_billing_email(): string {
		return 'learner@example.test';
	}
	public function get_billing_first_name(): string {
		return 'Sam';
	}
	public function get_billing_last_name(): string {
		return 'Example';
	}
}

final class Agend_Test_Course_Shop_DB extends wpdb {
	public string $lock = '1';
	public function get_var( $query = null, $x = 0, $y = 0 ) {
		unset( $x, $y );
		return str_contains( (string) $query, 'GET_LOCK' ) ? $this->lock : '1';
	}
	public function get_results( string $query, $output = null ): array {
		unset( $query, $output );
		$rows = array();
		foreach ( Agend_Test_WP::$options as $name => $value ) {
			if ( str_starts_with( (string) $name, 'agend_course_shop_job_' ) ) {
				$rows[] = (object) array( 'option_name' => $name, 'option_value' => maybe_serialize( $value ) );
			}
		}
		return $rows;
	}
	private function matches( array $where ): bool {
		$name = $where['option_name'];
		return array_key_exists( $name, Agend_Test_WP::$options ) && maybe_serialize( Agend_Test_WP::$options[ $name ] ) === $where['option_value'];
	}
	public function delete( $table, $where, $format = null ) {
		unset( $table, $format );
		if ( ! $this->matches( $where ) ) {
			return 0;
		}
		unset( Agend_Test_WP::$options[ $where['option_name'] ] );
		return 1;
	}
	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		unset( $table, $format, $where_format );
		if ( ! $this->matches( $where ) ) {
			return 0;
		}
		Agend_Test_WP::$options[ $where['option_name'] ] = maybe_unserialize( $data['option_value'] );
		return 1;
	}
}

if ( ! function_exists( 'wc_get_order' ) ) {
	function wc_get_order( $id ) {
		return $GLOBALS['agend_course_shop_orders'][ (int) $id ] ?? false;
	}
}
if ( ! function_exists( 'wc_get_order_item_meta' ) ) {
	function wc_get_order_item_meta( $id, $key, $single = true ) {
		unset( $single );
		return $GLOBALS['agend_course_shop_line_meta'][ (int) $id ][ $key ] ?? '';
	}
	function wc_update_order_item_meta( $id, $key, $value ) {
		$GLOBALS['agend_course_shop_line_meta'][ (int) $id ][ $key ] = $value;
		return true;
	}
}
if ( ! defined( 'WEEK_IN_SECONDS' ) ) {
	define( 'WEEK_IN_SECONDS', 7 * DAY_IN_SECONDS );
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}
