<?php
/**
 * WP-CLI double, loaded only by isolated CLI tests.
 *
 * @package Agend\Tests
 */

/** Records CLI registration and output without printing credentials. */
final class WP_CLI {
	/**
	 * Registered command names and classes.
	 *
	 * @var array
	 */
	public static $commands = array();
	/**
	 * Count-only CLI messages.
	 *
	 * @var array
	 */
	public static $messages = array();
	public static function add_command( $name, $command ): void {
		self::$commands[ $name ] = $command;
	}
	public static function success( $message ): void {
		self::$messages[] = $message;
	}
	public static function line( $message ): void {
		self::$messages[] = $message;
	}
	public static function error( $message ): void {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The test records CLI output; it does not render HTML.
	}
}
