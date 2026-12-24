<?php
/**
 * WordPress function stubs for the unit suite.
 *
 * Loaded once by tests/bootstrap.php. PHP cannot redeclare a function, so every
 * stub here is declared exactly once and all mutable state lives in
 * {@see Agend_Test_WP}, which each test resets. That is what makes the stubs
 * safe to share across the whole suite.
 *
 * Only functions the code under test actually calls are stubbed. Adding one
 * "just in case" hides a missing dependency that a real WordPress install would
 * surface, so add on demand.
 *
 * @package Agend\Tests
 */

declare( strict_types=1 );

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return stripslashes_deep( $value );
	}
}

if ( ! function_exists( 'stripslashes_deep' ) ) {
	function stripslashes_deep( $value ) {
		return is_array( $value ) ? array_map( 'stripslashes_deep', $value ) : stripslashes( $value );
	}
}

/**
 * Mutable state behind the stubs.
 *
 * Reset between tests by Agend\Tests\TestCase::setUp().
 */
final class Agend_Test_WP {

	/** @var array<string, mixed> */
	public static array $transients = array();

	/**
	 * The expiry each transient was last written with, in seconds, keyed like
	 * {@see $transients}. The stub store never expires anything, so this is how
	 * a test asserts on the lifetime a caller asked for.
	 *
	 * @var array<string, int>
	 */
	public static array $transient_ttls = array();

	/**
	 * Site (network-wide) transients: a separate store from {@see $transients}
	 * because plugin updates are network-wide (`get_site_transient()` /
	 * `set_site_transient()`) even on a single-site install.
	 *
	 * @var array<string, mixed>
	 */
	public static array $site_transients = array();

	/** @var array<string, array<int, callable>> */
	public static array $actions = array();

	/** hook => list of priorities, in registration order (mirrors $actions). */
	public static array $action_priorities = array();

	/** @var array<string, int> */
	public static array $did_action = array();

	/** @var array<string, callable> Filter callbacks keyed by hook name. */
	public static array $filters = array();

	/**
	 * Every add_filter() registration, in order, keyed by hook name.
	 *
	 * {@see $filters} keeps ONE callback per hook, which is all most tests need
	 * and what they set directly. This is the record alongside it, for a test
	 * that has to see what was registered at which priority, or run a chain of
	 * callbacks the way WordPress would ({@see apply_registered()}).
	 *
	 * @var array<string, array<int, array{callback: callable, priority: int, args: int}>>
	 */
	public static array $filter_registry = array();

	/** @var array<string, mixed> The "database": what get_option()/update_option() persist. */
	public static array $options = array();

	/** @var array<string, mixed> Explicit autoload arguments supplied by option writers. */
	public static array $option_autoloads = array();

	/**
	 * The per-request object cache, modelled faithfully enough that a value
	 * fetched once stays pinned for the rest of "the request" even if
	 * {@see $options} changes underneath it (e.g. a simulated concurrent
	 * write via {@see write_option_bypassing_cache()}), exactly like WP's own
	 * WP_Object_Cache: a value already loaded into its request-local runtime
	 * cache is not invalidated by another process's write to a persistent
	 * cache backend, only by an explicit wp_cache_delete().
	 *
	 * @var array<string, array<string, mixed>> [group][key] => value.
	 */
	public static array $object_cache = array();

	/** @var array<int, array{url: string, headers: array<string, string>}> */
	public static array $requests = array();

	/** @var callable|null Observer invoked after recording an HTTP request. */
	public static $request_observer = null;

	/** @var callable|null Observer invoked before cron schedule/removal mutations. */
	public static $cron_observer = null;

	/** @var array Queries issued through get_posts(). */
	public static array $post_queries = array();

	/** @var array<int, array{namespace: string, route: string, args: array}> Routes passed to register_rest_route(), in call order. */
	public static array $rest_routes = array();

	/** @var array<int, array<string, mixed>> Meta boxes passed to add_meta_box(), in call order. */
	public static array $meta_boxes = array();

	/** @var array<int, array{post_type: string, key: string, args: array}> Meta passed to register_post_meta(), in call order. */
	public static array $registered_post_meta = array();

	/** @var array<int, array{object_type: string, name: string, args: array}> Fields passed to register_rest_field(), in call order. */
	public static array $registered_rest_fields = array();

	/** @var int[] User ids for which WordPress auth cookies were issued. */
	public static array $auth_cookie_users = array();
	/** @var bool[] Remember flags passed to WordPress auth cookies. */
	public static array $auth_cookie_remembers = array();

	/** @var mixed Value the next agend_apps_crm_get_tiers() call returns. */
	public static $tiers_response = array();

	/** @var array<int, array> Query each agend_apps_crm_get_tiers() call received, in call order. */
	public static array $tiers_queries = array();

	/** @var array<int, array{timestamp: int, hook: string, args: array<int, mixed>}> WP-Cron events scheduled via wp_schedule_single_event(). */
	public static array $scheduled_events = array();

	public static int $queried_object_id = 0;

	public static array $query_vars = array();

	/** @var bool Whether the active theme declares theme.json (wp_theme_has_theme_json()). */
	public static bool $theme_has_theme_json = false;

	/** @var array The merged Global Styles tree returned by wp_get_global_styles(). */
	public static array $global_styles = array();

	/**
	 * Canned `wp_remote_request()` responses, consumed one per call (FIFO).
	 * Empty means the default (200, `{"call": N}`) behaviour.
	 *
	 * @var array<int, array{status:int, body:string}>
	 */
	public static array $canned_responses = array();

	/** @var array<int, array{location: string, status: int}> Recorded `wp_safe_redirect()` calls. */
	public static array $redirects = array();

	/** @var int[] Codes passed to `status_header()`, in call order. */
	public static array $status_codes = array();

	/**
	 * Inline CSS added with `wp_add_inline_style()`, keyed by style handle.
	 *
	 * @var array<string, string[]>
	 */
	public static array $inline_styles = array();

	/** Number of `wp_update_plugins()` calls recorded. */
	public static int $wp_update_plugins_calls = 0;

	/** How many times wp_update_themes() was called. */
	public static int $wp_update_themes_calls = 0;

	/** @var string[] Style handles recorded by `wp_enqueue_style()`, in call order. */
	public static array $enqueued_styles = array();

	/** @var string[] Script handles recorded by `wp_enqueue_script()`, in call order. */
	public static array $enqueued_scripts = array();

	/**
	 * The arguments of each `wp_enqueue_style()` call, keyed by handle, for a
	 * test that needs the src or version and not just the handle.
	 *
	 * @var array<string, array{src: string, deps: array, ver: string|bool|null, media: string}>
	 */
	public static array $enqueued_style_args = array();

	/**
	 * The arguments of each `wp_enqueue_script()` call, keyed by handle, for a
	 * test that needs the src, dependencies or version and not just the handle.
	 *
	 * @var array<string, array{src: string, deps: array, ver: string|bool|null, args: mixed}>
	 */
	public static array $enqueued_script_args = array();

	/**
	 * Script translations registered by `wp_set_script_translations()`, keyed by handle.
	 *
	 * @var array<string, array{domain: string, path: string|null}>
	 */
	public static array $script_translations = array();

	/**
	 * Extra style data set by `wp_style_add_data()`, keyed by handle then key.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public static array $style_data = array();

	/**
	 * Value `wp_style_engine_get_stylesheet_from_context()` returns. A test
	 * sets this directly to simulate block-supports layout CSS having been
	 * generated during a render; '' (the default) simulates an empty store.
	 */
	public static string $style_engine_stylesheet = '';

	/**
	 * Settings API registry, page => section id => {title, callback, fields}.
	 * Backs the `add_settings_section()`/`add_settings_field()`/
	 * `do_settings_sections()` stubs, so a test can render a settings page the
	 * way WordPress lays it out.
	 *
	 * @var array<string, array<string, array{title: string, callback: mixed, fields: array<string, array{title: string, callback: mixed}>}>>
	 */
	public static array $settings_sections = array();

	/**
	 * Registered role slug => display name, as `wp_roles()->get_names()`
	 * returns. Backs the `wp_roles()`/`WP_Roles` stubs below, used by
	 * `agend_apps_connect_member_roles()`.
	 *
	 * @var array<string, string>
	 */
	public static array $roles = array(
		'administrator' => 'Administrator',
		'editor'        => 'Editor',
		'author'        => 'Author',
		'contributor'   => 'Contributor',
		'subscriber'    => 'Subscriber',
	);

	/** Resets every stub back to a clean state. */
	public static function reset(): void {
		self::$queried_object_id    = 0;
		self::$query_vars           = array();
		self::$theme_has_theme_json = false;
		self::$global_styles        = array();
		self::$transients        = array();
		self::$transient_ttls    = array();
		self::$site_transients   = array();
		self::$actions           = array();
		self::$action_priorities = array();
		self::$did_action        = array();
		self::$filters           = array();
		self::$filter_registry   = array();
		self::$options           = array();
		self::$option_autoloads  = array();
		self::$object_cache      = array();
		self::$requests          = array();
		self::$request_observer = null;
		self::$cron_observer = null;
		self::$post_queries = array();
		self::$rest_routes       = array();
		self::$meta_boxes        = array();
		self::$registered_post_meta   = array();
		self::$registered_rest_fields = array();
		self::$auth_cookie_users = array();
		self::$auth_cookie_remembers = array();
		self::$tiers_response    = array();
		self::$tiers_queries     = array();
		self::$scheduled_events  = array();
		self::$canned_responses  = array();
		self::$redirects         = array();
		self::$status_codes      = array();
		self::$inline_styles     = array();
		self::$wp_update_plugins_calls = 0;
		self::$wp_update_themes_calls  = 0;
		self::$enqueued_styles   = array();
		self::$enqueued_scripts  = array();
		self::$enqueued_style_args = array();
		self::$enqueued_script_args = array();
		self::$script_translations = array();
		self::$style_data = array();
		self::$style_engine_stylesheet = '';
		self::$settings_sections = array();
		self::$roles             = array(
			'administrator' => 'Administrator',
			'editor'        => 'Editor',
			'author'        => 'Author',
			'contributor'   => 'Contributor',
			'subscriber'    => 'Subscriber',
		);
	}

	/**
	 * Queues the next `wp_remote_request()` call to return a specific status
	 * and JSON body, so a test can drive a gateway response
	 * (non-2xx included) without a live HTTP call.
	 *
	 * @param int          $status HTTP status code.
	 * @param array|string $body   Response body; arrays are JSON-encoded.
	 */
	public static function queue_response( int $status, $body, array $headers = array() ): void {
		self::$canned_responses[] = array(
			'status'  => $status,
			'body'    => is_string( $body ) ? $body : (string) json_encode( $body ),
			'headers' => array_change_key_case( $headers, CASE_LOWER ),
		);
	}

	/**
	 * Queues the next `wp_remote_request()` call to fail at the transport
	 * layer, as a DNS failure or timeout does.
	 */
	public static function queue_transport_error( string $code, string $message ): void {
		self::$canned_responses[] = array( 'error' => new WP_Error( $code, $message ) );
	}

	/**
	 * Runs every callback registered on a hook, in WordPress's order: by
	 * priority, and by registration order within one priority.
	 *
	 * @param string $hook  Hook name.
	 * @param mixed  $value Value to filter.
	 * @param mixed  ...$args Extra arguments, passed to callbacks that accept them.
	 * @return mixed
	 */
	public static function apply_registered( string $hook, $value, ...$args ) {
		$entries = array();

		foreach ( self::$filter_registry[ $hook ] ?? array() as $order => $entry ) {
			$entries[] = array( $entry['priority'], $order, $entry );
		}

		usort(
			$entries,
			static fn( array $a, array $b ): int => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] )
		);

		foreach ( $entries as $item ) {
			$entry = $item[2];
			$value = call_user_func_array(
				$entry['callback'],
				array_slice( array_merge( array( $value ), $args ), 0, $entry['args'] )
			);
		}

		return $value;
	}

	/**
	 * Sets the value a filter hook resolves to.
	 *
	 * @param string $hook  Hook name.
	 * @param mixed  $value Value to return.
	 */
	public static function set_filter( string $hook, $value ): void {
		self::$filters[ $hook ] = static function () use ( $value ) {
			return $value;
		};
	}

	/**
	 * Writes straight to the "database" ({@see $options}), bypassing the
	 * object cache entirely -- simulating a write from another process (a
	 * concurrent request, sharing the same persistent object-cache backend
	 * but not this process's already-populated request-local copy of it).
	 * update_option() refreshes the cache on write, so it cannot model this;
	 * this is the seam a test uses to prove a re-read is actually fresh
	 * rather than fresh only because nothing was ever cached to begin with.
	 *
	 * @param mixed $value
	 */
	public static function write_option_bypassing_cache( string $key, $value ): void {
		self::$options[ $key ] = $value;
	}
}

// ---------------------------------------------------------------------------
// Transients
// ---------------------------------------------------------------------------

function get_transient( string $key ) {
	return array_key_exists( $key, Agend_Test_WP::$transients )
		? Agend_Test_WP::$transients[ $key ]
		: false;
}

function set_transient( string $key, $value, int $ttl = 0 ): bool {
	Agend_Test_WP::$transients[ $key ]     = $value;
	Agend_Test_WP::$transient_ttls[ $key ] = $ttl;
	return true;
}

if ( ! function_exists( 'maybe_serialize' ) ) {
	/** Core's contract minus double-serialising an already serialised string. */
	function maybe_serialize( $data ) {
		return is_array( $data ) || is_object( $data ) ? serialize( $data ) : $data; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	}
}

if ( ! function_exists( 'maybe_unserialize' ) ) {
	function maybe_unserialize( $data ) {
		if ( ! is_string( $data ) ) {
			return $data;
		}

		$value = @unserialize( $data, array( 'allowed_classes' => false ) ); // phpcs:ignore

		return false === $value && 'b:0;' !== $data ? $data : $value;
	}
}

if ( ! function_exists( 'current_time' ) ) {
	/**
	 * Fixed, deterministic timestamp: nothing under test asserts on wall-clock
	 * time, and a real one would make a snapshot assertion flaky.
	 */
	function current_time( string $type, $gmt = 0 ) {
		return 'timestamp' === $type ? 1_700_000_000 : '2023-11-14 22:13:20';
	}
}

function delete_transient( string $key ): bool {
	unset( Agend_Test_WP::$transients[ $key ] );
	return true;
}

if ( ! function_exists( 'get_site_transient' ) ) {
	function get_site_transient( string $key ) {
		return array_key_exists( $key, Agend_Test_WP::$site_transients )
			? Agend_Test_WP::$site_transients[ $key ]
			: false;
	}
}

if ( ! function_exists( 'set_site_transient' ) ) {
	function set_site_transient( string $key, $value, int $ttl = 0 ): bool {
		Agend_Test_WP::$site_transients[ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_site_transient' ) ) {
	function delete_site_transient( string $key ): bool {
		unset( Agend_Test_WP::$site_transients[ $key ] );
		return true;
	}
}

// ---------------------------------------------------------------------------
// Hooks
// ---------------------------------------------------------------------------

function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	Agend_Test_WP::$actions[ $hook ][]           = $callback;
	Agend_Test_WP::$action_priorities[ $hook ][] = $priority;
	return true;
}

/**
 * Removes the SAME callback instance previously passed to add_action() (the
 * only form the code under test uses: a closure held in a local variable
 * across the matching add_action()/remove_action() pair), matched by
 * identity as WP core's own remove_action() matches by identity for a
 * closure.
 */
function remove_action( string $hook, $callback, int $priority = 10 ): bool {
	if ( ! isset( Agend_Test_WP::$actions[ $hook ] ) ) {
		return false;
	}

	$index = array_search( $callback, Agend_Test_WP::$actions[ $hook ], true );

	if ( false === $index ) {
		return false;
	}

	unset( Agend_Test_WP::$actions[ $hook ][ $index ] );
	unset( Agend_Test_WP::$action_priorities[ $hook ][ $index ] );

	return true;
}

function do_action( string $hook, ...$args ): void {
	Agend_Test_WP::$did_action[ $hook ] = ( Agend_Test_WP::$did_action[ $hook ] ?? 0 ) + 1;

	foreach ( Agend_Test_WP::$actions[ $hook ] ?? array() as $callback ) {
		call_user_func_array( $callback, $args );
	}
}

function did_action( string $hook ): int {
	return Agend_Test_WP::$did_action[ $hook ] ?? 0;
}

function apply_filters( string $hook, $value, ...$args ) {
	if ( isset( Agend_Test_WP::$filters[ $hook ] ) ) {
		return ( Agend_Test_WP::$filters[ $hook ] )( $value, ...$args );
	}

	return $value;
}

function add_filter( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	Agend_Test_WP::$filters[ $hook ]           = $callback;
	Agend_Test_WP::$filter_registry[ $hook ][] = array(
		'callback' => $callback,
		'priority' => $priority,
		'args'     => $args,
	);
	return true;
}

/**
 * Single-callback model like add_filter(): removing a hook's callback
 * clears the hook. The callback and priority are accepted for signature
 * parity and not compared.
 */
function remove_filter( string $hook, $callback = null, int $priority = 10 ): bool {
	unset( Agend_Test_WP::$filters[ $hook ], Agend_Test_WP::$filter_registry[ $hook ] );
	return true;
}

/**
 * Deprecated-hook variant of {@see apply_filters()}: runs the same filter
 * machinery against `$args[0]` under the OLD hook name, so a test (or a
 * site's real `add_filter()`) registered on the pre-rename name still
 * changes the result.
 *
 * @param string $hook        The deprecated hook name.
 * @param array  $args        `array( $value, ...$extra )`.
 * @param string $version     Unused; kept for signature parity with WordPress.
 * @param string $replacement Unused; kept for signature parity with WordPress.
 */
function apply_filters_deprecated( string $hook, array $args, string $version = '', string $replacement = '' ) {
	$value = array_shift( $args );

	return apply_filters( $hook, $value, ...$args );
}

/** No-op: the stub harness does not assert on deprecation notices. */
function _deprecated_function( string $function, string $version, string $replacement = '' ): void {}

// ---------------------------------------------------------------------------
// Options, escaping, i18n
// ---------------------------------------------------------------------------

// ---------------------------------------------------------------------------
// Object cache (options group only -- nothing else in this suite needs it)
// ---------------------------------------------------------------------------

function wp_cache_get( $key, string $group = '', bool $force = false, &$found = null ) {
	$found = false;

	if ( array_key_exists( $group, Agend_Test_WP::$object_cache ) && array_key_exists( $key, Agend_Test_WP::$object_cache[ $group ] ) ) {
		$found = true;
		return Agend_Test_WP::$object_cache[ $group ][ $key ];
	}

	return false;
}

function wp_cache_set( $key, $value, string $group = '', int $expire = 0 ): bool {
	Agend_Test_WP::$object_cache[ $group ][ $key ] = $value;
	return true;
}

/**
 * Matches WP core: fails (does not overwrite) when the key is already
 * cached, since it is meant for "cache this if nobody has yet".
 */
function wp_cache_add( $key, $value, string $group = '', int $expire = 0 ): bool {
	if ( array_key_exists( $group, Agend_Test_WP::$object_cache ) && array_key_exists( $key, Agend_Test_WP::$object_cache[ $group ] ) ) {
		return false;
	}

	Agend_Test_WP::$object_cache[ $group ][ $key ] = $value;
	return true;
}

function wp_cache_delete( $key, string $group = '' ): bool {
	$existed = array_key_exists( $group, Agend_Test_WP::$object_cache ) && array_key_exists( $key, Agend_Test_WP::$object_cache[ $group ] );
	unset( Agend_Test_WP::$object_cache[ $group ][ $key ] );
	return $existed;
}

// ---------------------------------------------------------------------------
// Options
// ---------------------------------------------------------------------------

/**
 * Modelled on WP core's own get_option(): a cache hit (including a cached
 * "this key does not exist", tracked the same way core tracks it -- an
 * array of known-missing keys under the 'notoptions' cache key) short-
 * circuits the "database" read entirely. That is what makes a value fetched
 * once stay pinned for the rest of a simulated request even after
 * {@see Agend_Test_WP::write_option_bypassing_cache()} changes the
 * database underneath it, exactly like a real persistent object cache.
 */
function get_option( string $key, $default = false ) {
	$found  = false;
	$cached = wp_cache_get( $key, 'options', false, $found );
	if ( $found ) {
		return $cached;
	}

	$notoptions = wp_cache_get( 'notoptions', 'options' );
	if ( is_array( $notoptions ) && in_array( $key, $notoptions, true ) ) {
		return $default;
	}

	if ( array_key_exists( $key, Agend_Test_WP::$options ) ) {
		$value = Agend_Test_WP::$options[ $key ];
		wp_cache_set( $key, $value, 'options' );
		return $value;
	}

	$notoptions   = is_array( $notoptions ) ? $notoptions : array();
	$notoptions[] = $key;
	wp_cache_set( 'notoptions', $notoptions, 'options' );

	return $default;
}

function update_option( string $key, $value, $autoload = null ): bool {
	Agend_Test_WP::$options[ $key ] = $value;
	Agend_Test_WP::$option_autoloads[ $key ] = $autoload;
	wp_cache_set( $key, $value, 'options' );
	agend_test_forget_notoption( $key );
	return true;
}

/**
 * Fails when the option already exists, matching WordPress's add_option()
 * closely enough for callers that rely on that failure being the
 * database's rather than a get-then-set race.
 */
function add_option( string $key, $value, string $deprecated = '', $autoload = null ): bool {
	if ( array_key_exists( $key, Agend_Test_WP::$options ) ) {
		return false;
	}

	Agend_Test_WP::$options[ $key ] = $value;
	Agend_Test_WP::$option_autoloads[ $key ] = $autoload;
	wp_cache_set( $key, $value, 'options' );
	agend_test_forget_notoption( $key );
	return true;
}

function delete_option( string $key ): bool {
	$existed = array_key_exists( $key, Agend_Test_WP::$options );
	unset( Agend_Test_WP::$options[ $key ] );
	wp_cache_delete( $key, 'options' );
	return $existed;
}

/** Removes $key from the cached 'notoptions' list, if present. */
function agend_test_forget_notoption( string $key ): void {
	$notoptions = wp_cache_get( 'notoptions', 'options' );
	if ( is_array( $notoptions ) && in_array( $key, $notoptions, true ) ) {
		wp_cache_set( 'notoptions', array_values( array_diff( $notoptions, array( $key ) ) ), 'options' );
	}
}

// ---------------------------------------------------------------------------
// $wpdb (the job lock only: query() and get_var() recognise exactly the
// three query shapes the lock issues -- an INSERT IGNORE, a compare-and-swap
// UPDATE, and a compare-and-delete DELETE -- plus the SELECT that reads the
// lock row directly. Named exactly `wpdb`, matching WP core's own class, so
// `$wpdb instanceof wpdb` in production code resolves true against this
// double the same way it would against the real class.)
// ---------------------------------------------------------------------------

if ( ! class_exists( 'wpdb' ) ) {
	/**
	 * Deliberately narrow: this suite's only direct-SQL caller is the
	 * directory sync job lock (Agend_Directory_Sync_Job::acquire_lock() /
	 * release_lock()), so this only needs to understand the handful of query
	 * shapes that code issues, operating on {@see Agend_Test_WP::$options} --
	 * the same "database" get_option()/update_option() use, since in
	 * production these are literally the same wp_options table -- but
	 * bypassing the object cache entirely, exactly like real direct SQL
	 * does.
	 */
	class wpdb {
		public string $options = 'wp_options';

		public string $usermeta = 'wp_usermeta';

		public string $prefix = 'wp_';

		public string $posts = 'wp_posts';

		public string $postmeta = 'wp_postmeta';

		public string $comments = 'wp_comments';

		/** @var string[] Every query() passed in, for assertions on SQL the stub does not model. */
		public array $queries = array();

		/** @var array<int, int|false> Return values for the next query() calls that match no modelled pattern. */
		public array $query_results = array();

		/** @var array<int, array<string, mixed>> Rows get_results() returns. */
		public array $results = array();

		/** @var int Rows affected by the most recent query(). */
		public $rows_affected = 0;

		public string $last_error = '';

		/**
		 * Minimal %s/%d placeholder substitution -- not SQL-injection-safe
		 * escaping, just enough to build a string query() can pattern-match,
		 * since nothing here ever executes against a real database.
		 */
		public function prepare( string $query, ...$args ): string {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}

			$i = 0;
			return (string) preg_replace_callback(
				'/%[sd]/',
				static function ( array $m ) use ( $args, &$i ): string {
					$value = $args[ $i ] ?? '';
					$i++;

					return '%d' === $m[0]
						? (string) (int) $value
						: "'" . addslashes( (string) $value ) . "'";
				},
				$query
			);
		}

		public function esc_like( string $text ): string {
			return addcslashes( $text, '_%\\' );
		}

		/**
		 * @return int|false Rows affected, matching wpdb::query()'s return for
		 *                    a write query.
		 */
		public function query( string $query ) {
			$this->rows_affected = 0;
			$this->queries[]     = $query;

			if ( 1 === preg_match( "/^INSERT IGNORE INTO .*? \\(option_name, option_value, autoload\\) VALUES \\('(.*?)', '(.*?)', 'no'\\)$/s", $query, $m ) ) {
				$name = stripslashes( $m[1] );
				if ( array_key_exists( $name, Agend_Test_WP::$options ) ) {
					return 0;
				}
				Agend_Test_WP::$options[ $name ] = stripslashes( $m[2] );
				$this->rows_affected             = 1;
				return 1;
			}

			if ( 1 === preg_match( "/^UPDATE .*? SET option_value = '(.*?)' WHERE option_name = '(.*?)' AND option_value = '(.*?)'$/s", $query, $m ) ) {
				$new  = stripslashes( $m[1] );
				$name = stripslashes( $m[2] );
				$old  = stripslashes( $m[3] );
				if ( array_key_exists( $name, Agend_Test_WP::$options ) && (string) maybe_serialize( Agend_Test_WP::$options[ $name ] ) === $old ) {
					// As MySQL does: a row the UPDATE matches but leaves unchanged
					// is not counted as affected.
					if ( $new === $old ) {
						return 0;
					}
					Agend_Test_WP::$options[ $name ] = maybe_unserialize( $new );
					$this->rows_affected             = 1;
					return 1;
				}
				return 0;
			}

			if ( 1 === preg_match( "/^DELETE FROM .*? WHERE option_name = '(.*?)' AND option_value = '(.*?)'$/s", $query, $m ) ) {
				$name  = stripslashes( $m[1] );
				$value = stripslashes( $m[2] );
				if ( array_key_exists( $name, Agend_Test_WP::$options ) && (string) maybe_serialize( Agend_Test_WP::$options[ $name ] ) === $value ) {
					unset( Agend_Test_WP::$options[ $name ] );
					$this->rows_affected = 1;
					return 1;
				}
				return 0;
			}

			// The member session's and token worker's compare-and-set writes and
			// the compare-and-delete, against the same registry get_user_meta()
			// reads. The registry holds values unserialised, as get_user_meta()
			// returns them, so an array is compared in the serialised form the
			// database row would hold.
			if ( 1 === preg_match( "/^UPDATE wp_usermeta SET meta_value = '(.*?)' WHERE user_id = (\\d+) AND meta_key = '(.*?)' AND meta_value = '(.*?)'$/s", $query, $m ) ) {
				$user_id = (int) $m[2];
				$key     = stripslashes( $m[3] );
				if ( stripslashes( $m[4] ) === maybe_serialize( $GLOBALS['agend_test_user_meta'][ $user_id ][ $key ] ?? null ) ) {
					$GLOBALS['agend_test_user_meta'][ $user_id ][ $key ] = maybe_unserialize( stripslashes( $m[1] ) );
					$this->rows_affected                                  = 1;
					return 1;
				}
				return 0;
			}

			if ( 1 === preg_match( "/^DELETE FROM wp_usermeta WHERE user_id = (\\d+) AND meta_key = '(.*?)' AND meta_value = '(.*?)'$/s", $query, $m ) ) {
				$user_id = (int) $m[1];
				$key     = stripslashes( $m[2] );
				if ( stripslashes( $m[3] ) === ( $GLOBALS['agend_test_user_meta'][ $user_id ][ $key ] ?? null ) ) {
					unset( $GLOBALS['agend_test_user_meta'][ $user_id ][ $key ] );
					$this->rows_affected = 1;
					return 1;
				}
				return 0;
			}

			if ( ! empty( $this->query_results ) ) {
				return array_shift( $this->query_results );
			}

			return false;
		}

		public function get_charset_collate(): string {
			return 'DEFAULT CHARACTER SET utf8mb4';
		}

		/** @return array<int, array<string, mixed>> */
		public function get_results( string $query, $output = null ): array {
			$this->queries[] = $query;
			return $this->results;
		}

		/** @return array<string, mixed>|null */
		public function get_row( string $query, $output = null ) {
			$this->queries[] = $query;
			return $this->results[0] ?? null;
		}

		/** @return string[] */
		public function get_col( string $query ): array {
			$this->queries[] = $query;

			if ( 1 === preg_match( "/^SELECT user_id FROM wp_usermeta WHERE meta_key = '(.*?)'$/s", $query, $m ) ) {
				$key = stripslashes( $m[1] );
				$ids = array();
				foreach ( (array) ( $GLOBALS['agend_test_user_meta'] ?? array() ) as $user_id => $meta ) {
					if ( is_array( $meta ) && array_key_exists( $key, $meta ) ) {
						$ids[] = (string) $user_id;
					}
				}
				return $ids;
			}

			if ( preg_match( "/^SELECT option_name FROM .*? WHERE option_name LIKE '(.*?)' ORDER BY option_name$/s", $query, $matches ) ) {
				$prefix = str_replace( array( '\\_', '\\%' ), array( '_', '%' ), stripslashes( $matches[1] ) );
				$prefix = substr( $prefix, 0, -1 );
				$keys   = array_filter( array_keys( Agend_Test_WP::$options ), static fn( $name ) => str_starts_with( $name, $prefix ) );
				sort( $keys );
				return array_values( $keys );
			}

			// The posts that carry any of two meta keys AND have a comment, which is what the
			// comment exclusion asks. The comments table is not modelled: a test lists the posts
			// that have comments in `$GLOBALS['agend_test_posts_with_comments']`.
			if ( 1 === preg_match( "/^SELECT DISTINCT m\\.post_id FROM wp_postmeta AS m INNER JOIN wp_comments AS c ON c\\.comment_post_ID = m\\.post_id WHERE m\\.meta_key IN \\( '(.*?)', '(.*?)' \\)$/s", $query, $m ) ) {
				$keys = array( stripslashes( $m[1] ), stripslashes( $m[2] ) );
				$ids  = array();

				foreach ( (array) ( $GLOBALS['agend_test_post_meta'] ?? array() ) as $post_id => $meta ) {
					if ( ! in_array( (int) $post_id, (array) ( $GLOBALS['agend_test_posts_with_comments'] ?? array() ), true ) ) {
						continue;
					}

					foreach ( $keys as $key ) {
						if ( is_array( $meta ) && array_key_exists( $key, $meta ) ) {
							$ids[] = (string) $post_id;
							break;
						}
					}
				}

				return $ids;
			}

			return array();
		}

		/** @return string|null */
		public function get_var( string $query ) {
			if ( 1 === preg_match( "/^SELECT option_value FROM .*? WHERE option_name = '(.*?)'$/s", $query, $m ) ) {
				$name = stripslashes( $m[1] );
				return array_key_exists( $name, Agend_Test_WP::$options ) ? (string) Agend_Test_WP::$options[ $name ] : null;
			}

			return null;
		}
	}
}

if ( ! isset( $GLOBALS['wpdb'] ) || ! ( $GLOBALS['wpdb'] instanceof wpdb ) ) {
	$GLOBALS['wpdb'] = new wpdb();
}

/** Minimal paragraph wrapper. Enough for assertions; not WordPress's algorithm. */
function wpautop( $text, $br = true ): string {
	$text = trim( (string) $text );
	return '' === $text ? '' : '<p>' . $text . '</p>';
}

/**
 * Minimal `sanitize_title()` stand-in: transliterates common Latin-1
 * accented characters to their ASCII base letter, then applies WordPress's
 * lowercase-hyphenate-collapse-trim algorithm.
 *
 * A byte-stripping fallback (drop anything non-ASCII) would make an
 * accented entitlement name slugify to nothing, which is exactly the
 * "transliterates rather than drops" behaviour the gate-key conversion
 * needs to be exercised against. Not WordPress's full transliteration
 * table -- just enough Latin-1 coverage for the entitlement names this
 * plugin actually sees.
 */
function sanitize_title( $title, $fallback_title = '', $context = 'save' ): string {
	$title = (string) $title;

	$accents = array(
		'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a',
		'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
		'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
		'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ø' => 'o',
		'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
		'ý' => 'y', 'ÿ' => 'y',
		'ñ' => 'n', 'ç' => 'c', 'ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe',
	);

	$title = strtr( strtolower( $title ), $accents );
	$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
	$title = trim( (string) $title, '-' );

	return $title;
}

/**
 * Minimal stand-in for WordPress's sanitize_text_field(): strips tags,
 * collapses line breaks and extra whitespace to a single space, trims. Not a
 * full re-implementation (WP's version also strips %-encoded octets) --
 * enough for the plain single-line settings values this test suite
 * exercises.
 */
function sanitize_text_field( $value ): string {
	$value = strip_tags( (string) $value );
	$value = preg_replace( '/[\r\n\t ]+/', ' ', $value );
	return trim( (string) $value );
}

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	/** Minimal `sanitize_textarea_field()` stand-in: strips tags, keeps line breaks. */
	function sanitize_textarea_field( $value ): string {
		return trim( strip_tags( (string) $value ) );
	}
}

if ( ! function_exists( 'sanitize_email' ) ) {
	/** Minimal `sanitize_email()` stand-in: removes invalid characters and requires an @. */
	function sanitize_email( $email ): string {
		$email = filter_var( (string) $email, FILTER_SANITIZE_EMAIL );
		return false === strpos( $email, '@' ) ? '' : $email;
	}
}

function esc_url( $url ): string {
	return htmlspecialchars( (string) $url, ENT_QUOTES );
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	/**
	 * Minimal stand-in: trims, and adds `http://` to a schemeless address as
	 * WordPress does. No kses/scheme allow-listing.
	 */
	function esc_url_raw( $url ): string {
		$url = trim( (string) $url );
		if ( '' !== $url && false === strpos( $url, ':' ) && ! in_array( $url[0], array( '/', '#', '?' ), true ) && ! preg_match( '/^[a-z0-9-]+?\.php/i', $url ) ) {
			$url = 'http://' . $url;
		}
		return $url;
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	/**
	 * Thin wrapper over PHP's parse_url(), matching WP's own fallback shape,
	 * including the optional `$component` (e.g. `PHP_URL_HOST`) argument.
	 */
	function wp_parse_url( string $url, int $component = -1 ) {
		return -1 === $component ? parse_url( $url ) : parse_url( $url, $component );
	}
}

if ( ! function_exists( 'wp_get_environment_type' ) ) {
	/** Defaults to 'production' -- the strictest/safest value, matching WP's own default. */
	function wp_get_environment_type(): string {
		return (string) ( $GLOBALS['agend_test_environment_type'] ?? 'production' );
	}
}

function add_query_arg( ...$args ) {
	if ( is_array( $args[0] ) ) {
		// `add_query_arg( array $args, string $url = '' )`.
		$pairs = $args[0];
		$url   = (string) ( $args[1] ?? '' );
	} else {
		// `add_query_arg( string $key, string $value, string $url = '' )`.
		$pairs = array( $args[0] => $args[1] ?? '' );
		$url   = (string) ( $args[2] ?? '' );
	}

	if ( array() === $pairs ) {
		return $url;
	}

	$query = array();

	foreach ( $pairs as $key => $value ) {
		$query[] = rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
	}

	$sep = str_contains( $url, '?' ) ? '&' : '?';

	return $url . $sep . implode( '&', $query );
}

if ( ! function_exists( 'remove_query_arg' ) ) {
	/** Removes one query key from a URL; enough for the single-key calls under test. */
	function remove_query_arg( $key, $url = '' ) {
		$stripped = (string) preg_replace( '/([?&])' . preg_quote( (string) $key, '/' ) . '=[^&#]*(&|$)/', '$1', (string) $url );
		return rtrim( $stripped, '?&' );
	}
}

if ( ! function_exists( 'wp_lostpassword_url' ) ) {
	function wp_lostpassword_url( string $redirect = '' ): string {
		return home_url( '/wp-login.php?action=lostpassword' );
	}
}

if ( ! function_exists( 'wp_specialchars_decode' ) ) {
	function wp_specialchars_decode( $text, $quote_style = ENT_NOQUOTES ): string {
		return htmlspecialchars_decode( (string) $text, $quote_style );
	}
}

function home_url( $path = '' ): string {
	// A test may put the site in a subdirectory by setting this global.
	return ( $GLOBALS['agend_test_home_url'] ?? 'https://example.test' ) . $path;
}

if ( ! function_exists( 'site_url' ) ) {
	function site_url( $path = '', $scheme = null ): string {
		return 'https://example.test' . ( '' !== $path && '/' !== $path[0] ? '/' : '' ) . $path;
	}
}

if ( ! function_exists( 'wp_login_url' ) ) {
	/**
	 * Minimal stand-in for WordPress's wp_login_url(): a fixed login page under
	 * the stub site root, with an optional redirect query arg appended.
	 *
	 * @param string $redirect     Redirect URL after login.
	 * @param bool   $force_reauth Ignored; the stub has no session state to force.
	 * @return string
	 */
	function wp_login_url( string $redirect = '', bool $force_reauth = false ): string {
		$url = home_url( '/wp-login.php' );

		if ( '' !== $redirect ) {
			$url = add_query_arg( 'redirect_to', rawurlencode( $redirect ), $url );
		}

		if ( $force_reauth ) {
			$url = add_query_arg( 'reauth', '1', $url );
		}

		return $url;
	}
}

if ( ! function_exists( 'wp_validate_redirect' ) ) {
	/**
	 * Minimal stand-in for WordPress's wp_validate_redirect(): a value with no
	 * host (a relative path/query) is trusted as-is; an absolute URL is
	 * trusted only when its host matches home_url()'s host; anything else
	 * (including an empty location) falls back to `$default`.
	 *
	 * @param string $location Redirect target to validate.
	 * @param string $default  Fallback when the location is not local.
	 * @return string
	 */
	function wp_validate_redirect( string $location, string $default = '' ): string {
		if ( '' === $location ) {
			return $default;
		}

		$parsed = wp_parse_url( $location );

		if ( ! is_array( $parsed ) || ! isset( $parsed['host'] ) ) {
			return $location;
		}

		$home_host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );

		return ( $parsed['host'] === $home_host ) ? $location : $default;
	}
}

if ( ! function_exists( 'wp_logout_url' ) ) {
	/**
	 * Minimal stand-in for WordPress's wp_logout_url(): the stub login page with
	 * the logout action, and an optional redirect query arg appended.
	 *
	 * @param string $redirect Redirect URL after logout.
	 * @return string
	 */
	function wp_logout_url( string $redirect = '' ): string {
		$url = home_url( '/wp-login.php?action=logout' );

		if ( '' !== $redirect ) {
			$url = add_query_arg( 'redirect_to', rawurlencode( $redirect ), $url );
		}

		return $url;
	}
}

function esc_html( $text ): string {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function esc_html__( $text, $domain = null ): string {
	return (string) $text;
}

function __( $text, $domain = null ): string {
	return (string) $text;
}

function _n( $single, $plural, $number, $domain = null ): string {
	return (string) ( 1 === (int) $number ? $single : $plural );
}

/**
 * The configured site timezone, defaulting to UTC for deterministic fixtures.
 */
function wp_timezone(): DateTimeZone {
	return new DateTimeZone( (string) get_option( 'timezone_string', 'UTC' ) );
}

/**
 * Formats a timestamp in a given (or the site) timezone, mirroring wp_date()
 * closely enough for the date-formatting unit tests: no WP_Locale month/day
 * translation, since the format strings under test do not need it.
 */
function wp_date( string $format, ?int $timestamp = null, ?DateTimeZone $timezone = null ): string|false {
	$timestamp = $timestamp ?? time();
	$timezone  = $timezone ?? wp_timezone();
	$datetime  = new DateTime( '@' . $timestamp );
	$datetime->setTimezone( $timezone );
	return $datetime->format( $format );
}

function wp_json_encode( $data ) {
	return json_encode( $data );
}

/**
 * Minimal `wp_list_pluck()` stand-in: extracts one column from a list of
 * arrays or objects, keyed by the source array's own numeric position.
 *
 * @param array<int, mixed> $list        List of arrays/objects.
 * @param int|string        $field       Field to pluck.
 * @param int|string|null   $index_key   Ignored; the entitlement mirror never re-indexes.
 * @return array<int, mixed>
 */
function wp_list_pluck( array $list, $field, $index_key = null ): array {
	unset( $index_key );

	return array_map(
		static function ( $item ) use ( $field ) {
			return is_array( $item ) ? ( $item[ $field ] ?? null ) : ( $item->$field ?? null );
		},
		$list
	);
}

function plugin_dir_path( string $file ): string {
	return dirname( $file ) . '/';
}

function plugin_dir_url( string $file ): string {
	return 'https://example.test/wp-content/plugins/' . basename( dirname( $file ) ) . '/';
}

// ---------------------------------------------------------------------------
// HTTP
// ---------------------------------------------------------------------------

/**
 * Records the request and returns a body that differs per call, so a cached
 * response is always distinguishable from a freshly fetched one.
 */
function wp_remote_request( string $url, array $args = array() ) {
	// `body` is recorded as sent, i.e. already JSON-encoded by
	// Agend_Apps_API::request(), so a test asserting on it exercises the whole
	// encode path rather than the array the caller happened to build. Needed
	// for any field whose ABSENCE changes gateway behaviour, where proving the
	// builder returned it is not the same as proving it reached the wire.
	Agend_Test_WP::$requests[] = array(
		'url'     => $url,
		'method'  => $args['method'] ?? null,
		'timeout' => $args['timeout'] ?? null,
		'headers' => $args['headers'] ?? array(),
		'body'    => $args['body'] ?? null,
	);

	if ( is_callable( Agend_Test_WP::$request_observer ) ) {
		( Agend_Test_WP::$request_observer )( $url, $args );
	}

	if ( ! empty( Agend_Test_WP::$canned_responses ) ) {
		$next = array_shift( Agend_Test_WP::$canned_responses );

		if ( isset( $next['error'] ) ) {
			return $next['error'];
		}

		return array(
			'body'        => $next['body'],
			'status_code' => $next['status'],
			'headers'     => $next['headers'] ?? array(),
		);
	}

	return array(
		'body' => (string) json_encode( array( 'call' => count( Agend_Test_WP::$requests ) ) ),
	);
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	/** Thin `wp_remote_request()` wrapper, matching WordPress's own. */
	function wp_remote_get( string $url, array $args = array() ) {
		$args['method'] = 'GET';
		return wp_remote_request( $url, $args );
	}
}

function wp_remote_retrieve_body( $response ): string {
	return $response['body'] ?? '';
}

function wp_remote_retrieve_response_code( $response ): int {
	return isset( $response['status_code'] ) ? (int) $response['status_code'] : 200;
}

/**
 * Per-header stub.
 *
 * Returning one value for every header made the API client read the content
 * type as its remaining rate-limit budget and throttle itself, which cost a
 * debugging cycle. Header names are matched explicitly for that reason.
 */
function wp_remote_retrieve_header( $response, string $header ) {
	if ( isset( $response['headers'][ strtolower( $header ) ] ) ) {
		return $response['headers'][ strtolower( $header ) ];
	}

	switch ( strtolower( $header ) ) {
		case 'x-ratelimit-remaining':
			return '999';
		case 'x-ratelimit-reset':
			return (string) ( time() + 60 );
		case 'content-type':
			return 'application/json';
		default:
			return '';
	}
}

function is_wp_error( $thing ): bool {
	return $thing instanceof WP_Error;
}

if ( ! class_exists( 'WP_Error' ) ) {
	/** Minimal WP_Error stand-in. */
	class WP_Error {
		private string $code;
		private string $message;
		private array $data;

		public function __construct( string $code = '', string $message = '', $data = array() ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = is_array( $data ) ? $data : array( $data );
		}

		public function get_error_code(): string {
			return $this->code;
		}

		/** @var string[] */
		private array $extra_codes = array();

		public function add( string $code, string $message = '', $data = '' ): void {
			$this->extra_codes[] = $code;
		}

		public function get_error_codes(): array {
			return array_merge( '' === $this->code ? array() : array( $this->code ), $this->extra_codes );
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}
	}
}

// ---------------------------------------------------------------------------
// WP-Cron
// ---------------------------------------------------------------------------

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 24 * 60 * 60 );
}

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 60 * 60 );
}

if ( ! function_exists( 'get_bloginfo' ) ) {
	/** Fixed 'version' value; the updater's tests only assert the User-Agent is well-formed. */
	function get_bloginfo( string $show = '' ): string {
		if ( 'name' === $show ) {
			return (string) ( $GLOBALS['agend_test_blogname'] ?? 'Example Site' );
		}
		return 'version' === $show ? '6.8' : '';
	}
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	/**
	 * Reports whether an event with the given hook + args is already scheduled.
	 *
	 * @param string             $hook Cron hook name.
	 * @param array<int, mixed>  $args Cron event args.
	 * @return int|false Timestamp of the scheduled event, or false when none is scheduled.
	 */
	function wp_next_scheduled( string $hook, array $args = array() ) {
		foreach ( Agend_Test_WP::$scheduled_events as $event ) {
			if ( $event['hook'] === $hook && $event['args'] === $args ) {
				return $event['timestamp'];
			}
		}

		return false;
	}
}

if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	/**
	 * Records a single scheduled cron event.
	 *
	 * @param int                $timestamp Unix timestamp for the event.
	 * @param string             $hook      Cron hook name.
	 * @param array<int, mixed>  $args      Cron event args.
	 * @return bool
	 */
	function wp_schedule_single_event( int $timestamp, string $hook, array $args = array() ): bool {
		Agend_Test_WP::$scheduled_events[] = array(
			'timestamp' => $timestamp,
			'hook'      => $hook,
			'args'      => $args,
		);

		return true;
	}
}

if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	/**
	 * Removes every recorded event for a hook.
	 *
	 * @param string            $hook Cron hook name.
	 * @param array<int, mixed> $args Only matching event arguments are removed.
	 * @return int Number of events removed.
	 */
	function wp_clear_scheduled_hook( string $hook, array $args = array() ): int {
		$before                          = count( Agend_Test_WP::$scheduled_events );
		Agend_Test_WP::$scheduled_events = array_values(
			array_filter(
				Agend_Test_WP::$scheduled_events,
				static fn( array $event ): bool => $event['hook'] !== $hook || $event['args'] !== $args
			)
		);

		return $before - count( Agend_Test_WP::$scheduled_events );
	}
}

if ( ! function_exists( 'wp_schedule_event' ) ) {
	/**
	 * Records a recurring scheduled cron event in the same store as
	 * {@see wp_schedule_single_event()}, so wp_next_scheduled() sees it.
	 *
	 * @param int               $timestamp  First run.
	 * @param string            $recurrence Schedule name, e.g. `hourly`.
	 * @param string            $hook       Cron hook name.
	 * @param array<int, mixed> $args       Cron event args.
	 * @return bool
	 */
	function wp_schedule_event( int $timestamp, string $recurrence, string $hook, array $args = array() ): bool {
		if ( is_callable( Agend_Test_WP::$cron_observer ) ) {
			( Agend_Test_WP::$cron_observer )( 'schedule', $hook );
		}
		Agend_Test_WP::$scheduled_events[] = array(
			'timestamp'  => $timestamp,
			'hook'       => $hook,
			'args'       => $args,
			'recurrence' => $recurrence,
		);

		return true;
	}
}

/**
 * Post meta store for tests that exercise document-level promotion.
 *
 * Deliberately a real read/write pair rather than a no-op: the promotion walk
 * only counts as tested if the rewritten document can be read back and
 * asserted on.
 */
if ( ! isset( $GLOBALS['agend_test_post_meta'] ) ) {
	$GLOBALS['agend_test_post_meta'] = array();
}

if ( ! function_exists( 'wp_is_post_revision' ) ) {
	/**
	 * No test post is a revision unless it is listed in
	 * `$GLOBALS['agend_test_revisions']` (post id => parent id), which is what
	 * WordPress returns: the parent's id, or false.
	 */
	function wp_is_post_revision( $post_id ) {
		return $GLOBALS['agend_test_revisions'][ (int) $post_id ] ?? false;
	}
}

if ( ! function_exists( 'wp_is_post_autosave' ) ) {
	/**
	 * No test post is an autosave unless it is listed in
	 * `$GLOBALS['agend_test_autosaves']` (post id => parent id).
	 */
	function wp_is_post_autosave( $post_id ) {
		return $GLOBALS['agend_test_autosaves'][ (int) $post_id ] ?? false;
	}
}

if ( ! function_exists( 'get_post_types' ) ) {
	/**
	 * Registered post types, `$GLOBALS['agend_test_post_types']` or post and page.
	 * Ignores `$args`: a test that needs a narrower set sets the global.
	 */
	function get_post_types( $args = array(), $output = 'names' ) {
		return $GLOBALS['agend_test_post_types'] ?? array( 'post' => 'post', 'page' => 'page' );
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key = '', $single = false ) {
		// Core's short-circuit: a `get_post_metadata` callback may answer for the
		// read, and a list answer to a single read is read at its first entry.
		$check = Agend_Test_WP::apply_registered( 'get_post_metadata', null, $post_id, $key, $single, 'post' );

		if ( null !== $check ) {
			return $single && is_array( $check ) ? ( $check[0] ?? '' ) : $check;
		}

		$value = $GLOBALS['agend_test_post_meta'][ (int) $post_id ][ $key ] ?? '';

		return $single ? $value : array( $value );
	}
}

if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( $post_id, $key, $value ) {
		$GLOBALS['agend_test_post_meta'][ (int) $post_id ][ $key ] = $value;

		return true;
	}
}

if ( ! function_exists( 'wp_slash' ) ) {
	function wp_slash( $value ) {
		return $value;
	}
}

/**
 * Current-user stubs for the condition runtime tests.
 *
 * Driven by globals so a test can move the visitor between signed-out,
 * signed-in and a specific user without rebuilding WordPress.
 */
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in(): bool {
		return ! empty( $GLOBALS['agend_test_current_user_id'] );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int {
		return (int) ( $GLOBALS['agend_test_current_user_id'] ?? 0 );
	}
}

if ( ! class_exists( 'Agend_Test_User' ) ) {
	/**
	 * Minimal WP_User stand-in for the condition providers.
	 *
	 * Roles come from a global so a test can move the visitor between roles
	 * without a user table.
	 */
	class Agend_Test_User {
		public array $roles = array();
		public int $ID;

		public function __construct( array $roles = array(), int $id = 0 ) {
			$this->roles = $roles;
			$this->ID    = $id;
		}

		public function exists(): bool {
			return ! empty( $GLOBALS['agend_test_current_user_id'] );
		}
	}
}

if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user() {
		return new Agend_Test_User(
			(array) ( $GLOBALS['agend_test_current_user_roles'] ?? array() ),
			(int) ( $GLOBALS['agend_test_current_user_id'] ?? 0 )
		);
	}
}

if ( ! function_exists( 'wp_set_current_user' ) ) {
	/**
	 * Swaps the effective current user, as impersonation code (e.g. the
	 * membership snapshot sync) relies on.
	 */
	function wp_set_current_user( int $user_id ) {
		$GLOBALS['agend_test_current_user_id'] = $user_id;

		return wp_get_current_user();
	}
}

if ( ! function_exists( 'wp_set_auth_cookie' ) ) {
	function wp_set_auth_cookie( int $user_id, bool $remember = false ): void {
		Agend_Test_WP::$auth_cookie_users[] = $user_id;
		Agend_Test_WP::$auth_cookie_remembers[] = $remember;
	}
}

if ( ! function_exists( 'wp_doing_cron' ) ) {
	/** Never a cron request in the unit harness unless a test says otherwise. */
	function wp_doing_cron(): bool {
		return ! empty( $GLOBALS['agend_test_doing_cron'] );
	}
}

if ( ! function_exists( 'wp_doing_ajax' ) ) {
	/** Never an AJAX request in the unit harness unless a test says otherwise. */
	function wp_doing_ajax(): bool {
		return ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ! empty( $GLOBALS['agend_test_doing_ajax'] );
	}
}

if ( ! function_exists( 'is_admin' ) ) {
	/** Never wp-admin in the unit harness unless a test says otherwise. */
	function is_admin(): bool {
		return ! empty( $GLOBALS['agend_test_is_admin'] );
	}
}

if ( ! function_exists( 'wp_is_serving_rest_request' ) ) {
	/**
	 * Never a REST request in the unit harness unless a test sets
	 * `$GLOBALS['agend_test_rest_request']`. The real function reads the
	 * `REST_REQUEST` constant, which cannot be undone once defined, so a test
	 * could not put the next one back.
	 */
	function wp_is_serving_rest_request(): bool {
		return ! empty( $GLOBALS['agend_test_rest_request'] );
	}
}

if ( ! function_exists( 'is_feed' ) ) {
	/** Never a feed request in the unit harness unless a test says otherwise. */
	function is_feed(): bool {
		return ! empty( $GLOBALS['agend_test_is_feed'] );
	}
}

if ( ! function_exists( 'is_embed' ) ) {
	/** Never an embed request in the unit harness unless a test says otherwise. */
	function is_embed(): bool {
		return ! empty( $GLOBALS['agend_test_is_embed'] );
	}
}

if ( ! function_exists( 'is_main_query' ) ) {
	/** The main query unless a test says otherwise (a secondary query on the same request). */
	function is_main_query(): bool {
		return empty( $GLOBALS['agend_test_not_main_query'] );
	}
}

if ( ! function_exists( 'in_the_loop' ) ) {
	/** Not inside a loop unless a test sets `$GLOBALS['agend_test_in_the_loop']`. */
	function in_the_loop(): bool {
		return ! empty( $GLOBALS['agend_test_in_the_loop'] );
	}
}

if ( ! function_exists( 'nocache_headers' ) ) {
	/** No-op: the unit harness sends no real HTTP headers. */
	function nocache_headers(): void {}
}

if ( ! class_exists( 'WP_User' ) ) {
	/**
	 * Minimal WP_User stand-in.
	 *
	 * A real class rather than a stdClass cast, because production code
	 * type-hints `WP_User` (e.g. the `wp_login` and
	 * `wp_saml_idp_user_attributes_lightsaml` handlers), and a cast object
	 * would fail that type check on a real site while slipping past a test.
	 *
	 * Carries the password/email/name fields the login-bridge decision layer
	 * reads; a test registers an instance in `$GLOBALS['agend_test_users']`
	 * (or via {@see agend_apps_test_register_user()}) so `get_user_by()` can
	 * resolve it.
	 */
	class WP_User {
		public int $ID;
		public array $roles = array();
		public string $user_login = '';
		public string $user_email = '';
		public string $user_pass  = '';
		public string $first_name = '';
		public string $last_name  = '';

		public function __construct( int $id = 0 ) {
			$this->ID = $id;
		}
	}
}

if ( ! isset( $GLOBALS['agend_test_users'] ) ) {
	$GLOBALS['agend_test_users'] = array();
}

if ( ! function_exists( 'get_userdata' ) ) {
	/** `get_userdata()` stand-in over the `agend_test_users` registry of WP_User instances. */
	function get_userdata( $user_id ) {
		foreach ( (array) $GLOBALS['agend_test_users'] as $user ) {
			if ( $user instanceof WP_User && (int) $user_id === $user->ID ) {
				return $user;
			}
		}
		return false;
	}
}

if ( ! function_exists( 'get_users' ) ) {
	/**
	 * User query stub, for the one lookup the plugins make: by an exact user
	 * meta value, as `array( 'meta_key' => ..., 'meta_value' => ..., 'fields' =>
	 * 'ID', 'number' => N )`. It scans the same `agend_test_user_meta` registry
	 * `get_user_meta()` reads, so a test links users by writing meta and needs no
	 * user objects. Returns ids for `fields` 'ID' and bare `WP_User` shells
	 * otherwise, in ascending id order, honouring `number`.
	 *
	 * A suite that needs a richer query double (Loop Sync's, over its own user
	 * registry) names it in `$GLOBALS['agend_test_get_users']`, which the base
	 * TestCase clears before every test.
	 *
	 * @param array $args Query args.
	 * @return array<int, int|WP_User>
	 */
	function get_users( array $args = array() ) {
		$override = $GLOBALS['agend_test_get_users'] ?? null;

		if ( is_callable( $override ) ) {
			return $override( $args );
		}

		$ids = array();

		foreach ( (array) ( $GLOBALS['agend_test_user_meta'] ?? array() ) as $user_id => $meta ) {
			$value = isset( $args['meta_key'] ) ? ( $meta[ $args['meta_key'] ] ?? null ) : null;

			if ( isset( $args['meta_value'] ) && is_scalar( $value ) && (string) $value === (string) $args['meta_value'] ) {
				$ids[] = (int) $user_id;
			}
		}

		sort( $ids );

		if ( isset( $args['number'] ) && (int) $args['number'] > 0 ) {
			$ids = array_slice( $ids, 0, (int) $args['number'] );
		}

		return 'ID' === ( $args['fields'] ?? '' )
			? $ids
			: array_map( static fn( int $id ) => new WP_User( $id ), $ids );
	}
}

if ( ! function_exists( 'get_user_by' ) ) {
	/**
	 * User lookup stub, backed by the `$GLOBALS['agend_test_users']` registry
	 * a test populates directly (`$GLOBALS['agend_test_users'][] = $user;`).
	 *
	 * @param string     $field 'email', 'login' or 'id'.
	 * @param string|int $value Value to match.
	 * @return WP_User|false
	 */
	function get_user_by( string $field, $value ) {
		foreach ( (array) $GLOBALS['agend_test_users'] as $user ) {
			if ( ! ( $user instanceof WP_User ) ) {
				continue;
			}

			if ( 'email' === $field && strtolower( $user->user_email ) === strtolower( (string) $value ) ) {
				return $user;
			}

			if ( 'login' === $field && strtolower( $user->user_login ) === strtolower( (string) $value ) ) {
				return $user;
			}

			if ( 'id' === $field && $user->ID === (int) $value ) {
				return $user;
			}
		}

		return false;
	}
}

if ( ! function_exists( 'wp_check_password' ) ) {
	/**
	 * Password-check stub. Real WordPress hashes the password; the tests
	 * that drive this stub set a user's `user_pass` to the plaintext they
	 * expect, so a direct comparison is the correct fake here.
	 *
	 * @param string     $password Plaintext password submitted.
	 * @param string     $hash     Stored password ('hash' in name only here).
	 * @param string|int $user_id  Ignored; matches the real signature.
	 * @return bool
	 */
	function wp_check_password( string $password, string $hash, $user_id = '' ): bool {
		unset( $user_id );

		return '' !== $hash && $password === $hash;
	}
}

if ( ! function_exists( 'is_email' ) ) {
	/**
	 * @param mixed $email Value to validate.
	 * @return string|false The email when valid, false otherwise.
	 */
	function is_email( $email ) {
		return false !== filter_var( (string) $email, FILTER_VALIDATE_EMAIL ) ? (string) $email : false;
	}
}

if ( ! class_exists( 'WP_Roles' ) ) {
	/** Minimal WP_Roles stand-in: only `get_names()`, backed by Agend_Test_WP::$roles. */
	class WP_Roles {
		/**
		 * Role slug => role definition, as WordPress exposes it. Built from the
		 * same registry as `get_names()` so the two cannot disagree. Only the
		 * `name` of each definition is modelled; capabilities are not.
		 *
		 * @var array<string, array{name: string}>
		 */
		public array $roles = array();

		public function __construct() {
			foreach ( Agend_Test_WP::$roles as $slug => $name ) {
				$this->roles[ $slug ] = array( 'name' => $name );
			}
		}

		/** @return array<string, string> */
		public function get_names(): array {
			return Agend_Test_WP::$roles;
		}
	}
}

if ( ! function_exists( 'wp_roles' ) ) {
	function wp_roles(): WP_Roles {
		return new WP_Roles();
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	/**
	 * Capability stub, true by default; a test denies a capability via
	 * `$GLOBALS['agend_test_current_user_can'][$capability] = false;`.
	 *
	 * @param string $capability Capability to check.
	 * @return bool
	 */
	function current_user_can( string $capability ): bool {
		// A capability granted for one object only, as `edit_post` is for a post
		// the user wrote: `$GLOBALS['agend_test_current_user_can_for'][ $cap ][ $id ]`.
		// Consulted before the blanket answer, which stays the default.
		$arguments = func_get_args();

		if ( isset( $arguments[1] ) && isset( $GLOBALS['agend_test_current_user_can_for'][ $capability ][ (int) $arguments[1] ] ) ) {
			return (bool) $GLOBALS['agend_test_current_user_can_for'][ $capability ][ (int) $arguments[1] ];
		}

		return (bool) ( $GLOBALS['agend_test_current_user_can'][ $capability ] ?? true );
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	/**
	 * A deterministic nonce per action. Real WordPress binds a nonce to the
	 * session token in the request's auth cookie; `agend_test_session_token`
	 * models that (empty by default, so every existing nonce is unchanged), so
	 * a test can show a nonce minted before and after the cookie changes
	 * differs, as it does in production during a sign-in.
	 */
	function wp_create_nonce( $action = -1 ): string {
		return 'test-nonce-' . md5( (string) $action . (string) ( $GLOBALS['agend_test_session_token'] ?? '' ) );
	}
}

if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	/**
	 * A real, distinct v4-shaped string per call (random, not constant), so
	 * `agend_apps_ensure_external_id()`'s write-once and uniqueness guarantees
	 * can actually be asserted against two different calls.
	 */
	function wp_generate_uuid4(): string {
		return sprintf(
			'%04x%04x-%04x-4%03x-%04x-%04x%04x%04x',
			random_int( 0, 0xffff ),
			random_int( 0, 0xffff ),
			random_int( 0, 0xffff ),
			random_int( 0, 0x0fff ),
			random_int( 0x8000, 0xbfff ),
			random_int( 0, 0xffff ),
			random_int( 0, 0xffff ),
			random_int( 0, 0xffff )
		);
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( string $path = '' ): string {
		return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'self_admin_url' ) ) {
	/** Single-site stand-in: the test suite has no multisite/network context. */
	function self_admin_url( string $path = '' ): string {
		return admin_url( $path );
	}
}

if ( ! function_exists( 'wp_nonce_url' ) ) {
	function wp_nonce_url( string $actionurl, $action = -1 ): string {
		$sep = str_contains( $actionurl, '?' ) ? '&' : '?';
		return $actionurl . $sep . '_wpnonce=' . wp_create_nonce( $action );
	}
}

if ( ! function_exists( 'check_admin_referer' ) ) {
	/**
	 * No-op stand-in: the unit suite does not exercise nonce forgery, so this
	 * only records that the check happened (via `did_action()`-style counting
	 * is unnecessary; the calling code's own capability/behaviour is what
	 * tests assert on).
	 */
	function check_admin_referer( $action = -1, $query_arg = '_wpnonce' ) {
		return true;
	}
}

if ( ! function_exists( 'human_time_diff' ) ) {
	/**
	 * Minimal stand-in for WordPress's human_time_diff(): the elapsed time
	 * rounded to a single whole unit ("2 mins", "3 hours"), enough for a view
	 * under test to render without asserting on exact wording.
	 */
	function human_time_diff( int $from, int $to = 0 ): string {
		$diff = abs( ( 0 === $to ? time() : $to ) - $from );

		if ( $diff < HOUR_IN_SECONDS ) {
			return max( 1, (int) round( $diff / MINUTE_IN_SECONDS ) ) . ' mins';
		}

		return ( $diff < DAY_IN_SECONDS ? (int) round( $diff / HOUR_IN_SECONDS ) . ' hours' : (int) round( $diff / DAY_IN_SECONDS ) . ' days' );
	}
}

if ( ! function_exists( 'wp_safe_redirect' ) ) {
	/** Records the redirect location rather than sending real headers. */
	function wp_safe_redirect( string $location, int $status = 302 ): bool {
		Agend_Test_WP::$redirects[] = array(
			'location' => $location,
			'status'   => $status,
		);
		return true;
	}
}

if ( ! function_exists( 'wp_update_plugins' ) ) {
	/** Records that a forced update check was requested. */
	function wp_update_plugins(): void {
		++Agend_Test_WP::$wp_update_plugins_calls;
	}
}

if ( ! function_exists( 'wp_update_themes' ) ) {
	/** Records that a forced theme update check was requested. */
	function wp_update_themes(): void {
		++Agend_Test_WP::$wp_update_themes_calls;
	}
}

if ( ! function_exists( 'wp_die' ) ) {
	/**
	 * Throws rather than exiting the process, so a test can assert the
	 * permission-denied path without killing the test runner.
	 */
	function wp_die( $message = '', $title = '', $args = array() ) {
		throw new Agend_Test_WP_Die_Exception( (string) $message );
	}
}

if ( ! class_exists( 'Agend_Test_WP_Die_Exception' ) ) {
	/** Thrown by the `wp_die()` stub so a test can assert on it. */
	class Agend_Test_WP_Die_Exception extends \RuntimeException {}
}

// ---------------------------------------------------------------------------
// REST API — minimal stand-ins so a controller class (which extends
// WP_REST_Controller) can be instantiated and its route methods called
// directly in a test, bypassing `register_routes()`/dispatch entirely.
// ---------------------------------------------------------------------------

if ( ! class_exists( 'WP_REST_Server' ) ) {
	class WP_REST_Server {
		const READABLE   = 'GET';
		const CREATABLE  = 'POST';
		const EDITABLE   = 'POST, PUT, PATCH';
		const DELETABLE  = 'DELETE';
		const ALLMETHODS = 'GET, POST, PUT, PATCH, DELETE';
	}
}

if ( ! function_exists( 'wp_get_session_token' ) ) {
	function wp_get_session_token(): string {
		return (string) ( $GLOBALS['agend_test_session_token'] ?? '' );
	}
}

if ( ! function_exists( 'wp_is_uuid' ) ) {
	function wp_is_uuid( $uuid ): bool {
		return is_string( $uuid ) && 1 === preg_match( '/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD', $uuid );
	}
}

if ( ! function_exists( 'wp_unique_id' ) ) {
	function wp_unique_id( string $prefix = '' ): string {
		static $id = 0;
		return $prefix . (string) ++$id;
	}
}

if ( ! function_exists( 'esc_textarea' ) ) {
	function esc_textarea( $text ): string {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	/**
	 * Minimal WP_REST_Request stand-in: a test builds one and sets params
	 * directly, bypassing WordPress's own routing/sanitisation.
	 */
	class WP_REST_Request {
		private string $method;
		private string $route;

		/** @var array<string, mixed> */
		private array $params = array();

		private array $url_params = array();

		/** @var array<string, string> */
		private array $headers = array();

		public function __construct( string $method = 'GET', string $route = '' ) {
			$this->method = $method;
			$this->route  = $route;
		}

		public function get_method(): string {
			return $this->method;
		}

		public function get_route(): string {
			return $this->route;
		}

		public function set_param( string $key, $value ): void {
			$this->params[ $key ] = $value;
		}

		public function set_url_params( array $params ): void {
			$this->url_params = $params;
		}

		public function get_url_params(): array {
			return $this->url_params;
		}

		public function get_param( string $key ) {
			return $this->params[ $key ] ?? null;
		}

		/**
		 * @return array<string, mixed>
		 */
		public function get_params(): array {
			return $this->params;
		}

		public function set_header( string $key, string $value ): void {
			$this->headers[ strtolower( $key ) ] = $value;
		}

		public function get_header( string $key ) {
			return $this->headers[ strtolower( $key ) ] ?? null;
		}

		private string $body = '';

		public function set_body( string $body ): void {
			$this->body = $body;
		}

		public function get_body(): string {
			return $this->body;
		}

		/** The JSON body decoded, or null, as core returns for a non-JSON body. */
		public function get_json_params() {
			$decoded = json_decode( $this->body, true );
			return is_array( $decoded ) ? $decoded : null;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	/**
	 * Minimal WP_REST_Response stand-in: a test reads back `get_data()`,
	 * `get_status()` and `get_headers()`, matching the real class's public
	 * surface (including `header()`) so a test can assert on a header a
	 * controller set, e.g. the identity-link endpoint's `no-store`
	 * Cache-Control.
	 */
	class WP_REST_Response {
		private $data;
		private int $status;

		/** @var array<string, string> */
		private array $headers = array();

		public function __construct( $data = null, int $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}

		public function get_data() {
			return $this->data;
		}

		public function set_data( $data ): void {
			$this->data = $data;
		}

		public function get_status(): int {
			return $this->status;
		}

		/**
		 * @param string $key     Header name.
		 * @param mixed  $value   Header value.
		 * @param bool   $replace Whether to replace an existing header of the same name.
		 */
		public function header( string $key, $value, bool $replace = true ): void {
			if ( ! $replace && isset( $this->headers[ $key ] ) ) {
				return;
			}

			$this->headers[ $key ] = (string) $value;
		}

		/** @return array<string, string> */
		public function get_headers(): array {
			return $this->headers;
		}
	}
}

if ( ! class_exists( 'WP_REST_Controller' ) ) {
	abstract class WP_REST_Controller {}
}

if ( ! function_exists( 'register_rest_route' ) ) {
	/**
	 * Recording stub: route registration itself is WordPress dispatch
	 * machinery, out of scope for these unit tests, which call a
	 * controller's route method directly. The registration is recorded in
	 * `Agend_Test_WP::$rest_routes` so a test can assert which routes a plugin
	 * registers and with what callbacks and arguments.
	 */
	function register_rest_route( string $namespace, string $route, array $args = array(), bool $override = false ) {
		unset( $override );

		Agend_Test_WP::$rest_routes[] = array(
			'namespace' => $namespace,
			'route'     => $route,
			'args'      => $args,
		);

		return true;
	}
}

if ( ! function_exists( 'get_current_screen' ) ) {
	/** The admin screen a test sets in `$GLOBALS['agend_test_current_screen']`, or none. */
	function get_current_screen() {
		return $GLOBALS['agend_test_current_screen'] ?? null;
	}
}

if ( ! function_exists( 'register_post_meta' ) ) {
	/**
	 * Records the registration in `Agend_Test_WP::$registered_post_meta` so a test can
	 * assert what a plugin registers and with what arguments, `show_in_rest` and
	 * `auth_callback` included. The `auth_callback` is NOT hooked: a test calls it.
	 */
	function register_post_meta( string $post_type, string $key, array $args = array() ): bool {
		Agend_Test_WP::$registered_post_meta[] = array(
			'post_type' => $post_type,
			'key'       => $key,
			'args'      => $args,
		);

		return true;
	}
}

if ( ! function_exists( 'register_rest_field' ) ) {
	/**
	 * Records the registration in `Agend_Test_WP::$registered_rest_fields` so a test
	 * can assert which fields a plugin adds to which object, in which context, and
	 * call their callbacks.
	 *
	 * @param string|string[] $object_type Object type or types.
	 */
	function register_rest_field( $object_type, string $name, array $args = array() ): void {
		foreach ( (array) $object_type as $type ) {
			Agend_Test_WP::$registered_rest_fields[] = array(
				'object_type' => $type,
				'name'        => $name,
				'args'        => $args,
			);
		}
	}
}

if ( ! function_exists( 'add_meta_box' ) ) {
	/**
	 * Recording stub: the box is not rendered, only noted in
	 * `Agend_Test_WP::$meta_boxes`, so a test can assert how a plugin registers
	 * one, including the callback args WordPress reads.
	 *
	 * @param string|string[] $screen
	 */
	function add_meta_box( string $id, string $title, $callback, $screen = null, string $context = 'advanced', string $priority = 'default', $callback_args = null ): void {
		Agend_Test_WP::$meta_boxes[] = array(
			'id'            => $id,
			'title'         => $title,
			'callback'      => $callback,
			'screen'        => $screen,
			'context'       => $context,
			'priority'      => $priority,
			'callback_args' => $callback_args,
		);
	}
}

if ( ! function_exists( 'rest_authorization_required_code' ) ) {
	/** 401 for a visitor who is not signed in, 403 for one who is but is refused, as WordPress does. */
	function rest_authorization_required_code(): int {
		return is_user_logged_in() ? 403 : 401;
	}
}

if ( ! function_exists( 'wp_verify_nonce' ) ) {
	function wp_verify_nonce( $nonce, $action = -1 ) {
		return $nonce === wp_create_nonce( $action ) ? 1 : false;
	}
}

if ( ! function_exists( 'get_user_meta' ) ) {
	/**
	 * User meta stub, backed by a global registry keyed by user id then meta
	 * key. Mirrors {@see get_post_meta()}'s `$single` contract.
	 */
	function get_user_meta( int $user_id, string $key = '', bool $single = false ) {
		$value = $GLOBALS['agend_test_user_meta'][ $user_id ][ $key ] ?? '';

		return $single ? $value : array( $value );
	}
}

if ( ! function_exists( 'update_user_meta' ) ) {
	function update_user_meta( int $user_id, string $key, $value ) {
		$GLOBALS['agend_test_user_meta'][ $user_id ][ $key ] = $value;

		return true;
	}
}

if ( ! function_exists( 'add_user_meta' ) ) {
	/**
	 * Mirrors real WordPress's `$unique` contract: when true, refuses to add
	 * (returns false) if the user already has a value for that key. This is
	 * the write-once guard `agend_apps_ensure_external_id()` relies on to lose
	 * a mint race cleanly instead of overwriting a value another call already
	 * stored.
	 */
	function add_user_meta( int $user_id, string $key, $value, bool $unique = false ) {
		if ( $unique && array_key_exists( $key, $GLOBALS['agend_test_user_meta'][ $user_id ] ?? array() ) ) {
			return false;
		}

		$GLOBALS['agend_test_user_meta'][ $user_id ][ $key ] = $value;

		return true;
	}
}

if ( ! function_exists( 'delete_metadata' ) ) {
	/**
	 * Models only the `$delete_all` user-meta form the plugin uses: remove a
	 * key from every user.
	 */
	function delete_metadata( string $meta_type, int $object_id, string $meta_key, $meta_value = '', bool $delete_all = false ): bool {
		if ( 'user' !== $meta_type ) {
			return false;
		}

		$targets = $delete_all ? array_keys( (array) ( $GLOBALS['agend_test_user_meta'] ?? array() ) ) : array( $object_id );

		foreach ( $targets as $user_id ) {
			unset( $GLOBALS['agend_test_user_meta'][ $user_id ][ $meta_key ] );
		}

		return true;
	}
}

if ( ! function_exists( 'wp_salt' ) ) {
	/** A fixed salt per scheme, so the encrypted-at-rest stores round-trip. */
	function wp_salt( string $scheme = 'auth' ): string {
		return 'agend-test-salt-' . $scheme;
	}
}

if ( ! function_exists( 'wp_hash' ) ) {
	/** Core's contract: an HMAC of the data under the scheme's salt. */
	function wp_hash( $data, string $scheme = 'auth', string $algo = 'md5' ): string {
		return hash_hmac( $algo, (string) $data, wp_salt( $scheme ) );
	}
}

if ( ! function_exists( 'delete_user_meta' ) ) {
	function delete_user_meta( int $user_id, string $key ): bool {
		unset( $GLOBALS['agend_test_user_meta'][ $user_id ][ $key ] );

		return true;
	}
}

if ( ! class_exists( 'WP_Post' ) ) {
	/**
	 * Minimal WP_Post stand-in.
	 *
	 * A real class rather than a stdClass cast, because production code checks
	 * `instanceof WP_Post` before trusting a post, and a cast object would slip
	 * past a test while failing on a real site.
	 */
	class WP_Post {
		public int $ID = 0;
		public string $post_status = 'publish';
		public string $post_content = '';
		public string $post_title = '';
		public string $post_type = 'page';
		public string $post_modified_gmt = '';
		public string $post_name = '';
		public string $post_excerpt = '';
		public string $post_date_gmt = '';
		public int $post_author = 0;
		public string $post_password = '';

		/** @var string|null As in core: the sanitising context the object was read in, 'raw' for a stored post. */
		public $filter = 'raw';

		public function __construct( array $fields = array() ) {
			foreach ( $fields as $key => $value ) {
				if ( property_exists( $this, $key ) ) {
					$this->$key = $value;
				}
			}
		}
	}
}

if ( ! class_exists( 'WP_Query' ) ) {
	/**
	 * Minimal WP_Query stand-in: the query vars, and the two reads a
	 * `pre_get_posts` callback makes. A real class, because production code
	 * checks `instanceof WP_Query` before it touches a query.
	 */
	class WP_Query {
		/** @var array<string, mixed> */
		public array $query_vars = array();

		public bool $is_main = true;

		public function __construct( array $query_vars = array() ) {
			$this->query_vars = $query_vars;
		}

		/** The var, or '' as WordPress returns for one that is not set. */
		public function get( $query_var, $default_value = '' ) {
			return $this->query_vars[ $query_var ] ?? $default_value;
		}

		public function set( $query_var, $value ): void {
			$this->query_vars[ $query_var ] = $value;
		}

		public function is_main_query(): bool {
			return $this->is_main;
		}
	}
}

if ( ! function_exists( 'rest_sanitize_request_arg' ) ) {
	/**
	 * Matches WordPress for a `number` argument, the only type the routes
	 * under test sanitise this way: the value as a float. WordPress calls it
	 * as ( $value, $request, $param ).
	 *
	 * @param mixed  $value   Raw value.
	 * @param object $request The request.
	 * @param string $param   The argument name.
	 * @return float
	 */
	function rest_sanitize_request_arg( $value, $request = null, $param = '' ): float { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return (float) $value;
	}
}

if ( ! function_exists( 'rest_sanitize_boolean' ) ) {
	/**
	 * Matches WordPress: the strings 'false', '0' and '' are false, anything
	 * else is cast.
	 *
	 * @param mixed $value Value to read as a boolean.
	 * @return bool
	 */
	function rest_sanitize_boolean( $value ): bool {
		if ( is_string( $value ) ) {
			$value = strtolower( $value );
			if ( in_array( $value, array( 'false', '0', '' ), true ) ) {
				return false;
			}
		}
		return (bool) $value;
	}
}

if ( ! function_exists( 'wp_parse_list' ) ) {
	/**
	 * Matches WordPress: a string splits on commas and whitespace, an array
	 * keeps its scalar entries.
	 *
	 * @param array|string $input_list List of values.
	 * @return array
	 */
	function wp_parse_list( $input_list ): array {
		if ( ! is_array( $input_list ) ) {
			return preg_split( '/[\s,]+/', (string) $input_list, -1, PREG_SPLIT_NO_EMPTY );
		}
		return array_filter( $input_list, 'is_scalar' );
	}
}

if ( ! function_exists( 'get_post' ) ) {
	/**
	 * Post lookup stub, backed by a global registry of field arrays.
	 *
	 * Returns null for an unknown id, matching WordPress, so a test can cover
	 * the missing-post path without a database.
	 */
	function get_post( $id = null ) {
		// A post object read in the `raw` context is returned as it is. One read in
		// any other context is read again, as core's `WP_Post::filter( 'raw' )` does:
		// a copy whose body was changed and that is not marked `raw` comes back as
		// the stored post.
		if ( $id instanceof WP_Post ) {
			if ( 'raw' === $id->filter || ! isset( $GLOBALS['agend_test_posts'][ $id->ID ] ) ) {
				return $id;
			}

			$stored = $GLOBALS['agend_test_posts'][ $id->ID ];

			return $stored instanceof WP_Post ? $stored : new WP_Post( (array) $stored );
		}

		// No argument means the post WordPress is currently rendering, as in
		// core: `$GLOBALS['post']`, which a test sets to put a post "in the loop".
		if ( null === $id ) {
			$current = $GLOBALS['post'] ?? null;

			return $current instanceof WP_Post ? $current : null;
		}

		$fields = $GLOBALS['agend_test_posts'][ (int) $id ] ?? null;

		if ( null === $fields ) {
			return null;
		}

		return $fields instanceof WP_Post ? $fields : new WP_Post( (array) $fields );
	}
}

if ( ! function_exists( '_prime_post_caches' ) ) {
	/**
	 * Cache priming stub: the registry is already in memory, so there is nothing
	 * to load. Each call is recorded in `$GLOBALS['agend_test_primed_caches']`, so a
	 * test can assert that a batch was primed in one call and not one id at a time.
	 *
	 * @param int[] $ids               Post ids.
	 * @param bool  $update_term_cache Whether the terms are primed too.
	 * @param bool  $update_meta_cache Whether the meta is primed too.
	 */
	function _prime_post_caches( $ids, $update_term_cache = true, $update_meta_cache = true ): void {
		$GLOBALS['agend_test_primed_caches'][] = array(
			'function' => '_prime_post_caches',
			'ids'      => array_values( (array) $ids ),
			'terms'    => (bool) $update_term_cache,
			'meta'     => (bool) $update_meta_cache,
		);
	}
}

if ( ! function_exists( 'update_meta_cache' ) ) {
	/**
	 * Meta cache priming stub, recorded as `_prime_post_caches()` is.
	 *
	 * @param string $meta_type  Meta type.
	 * @param int[]  $object_ids Object ids.
	 * @return array|false
	 */
	function update_meta_cache( $meta_type, $object_ids ) {
		$GLOBALS['agend_test_primed_caches'][] = array(
			'function' => 'update_meta_cache',
			'type'     => (string) $meta_type,
			'ids'      => array_values( (array) $object_ids ),
		);

		return array();
	}
}

if ( ! function_exists( 'get_permalink' ) ) {
	/**
	 * Permalink stub: one distinguishable URL per known post id, built from
	 * the id alone (the stub `WP_Post` carries no `post_name`, so this does
	 * not attempt to mirror WordPress's slug-based permalink structure).
	 *
	 * @param int|WP_Post $post Post id, or a post object.
	 * @return string|false The permalink, or false when the post is unknown.
	 */
	function get_permalink( $post = 0 ) {
		$id       = is_object( $post ) ? (int) ( $post->ID ?? 0 ) : (int) $post;
		$post_obj = get_post( $id );

		if ( ! ( $post_obj instanceof WP_Post ) ) {
			return false;
		}

		// A test that needs a permalink on another host, or in another shape, names it.
		return $GLOBALS['agend_test_permalinks'][ $post_obj->ID ] ?? 'https://example.test/page-' . $post_obj->ID . '/';
	}
}

if ( ! function_exists( 'trailingslashit' ) ) {
	/**
	 * Ensures a single trailing slash, matching WordPress's helper.
	 *
	 * @param string $value The string to slash.
	 * @return string
	 */
	function trailingslashit( string $value ): string {
		return rtrim( $value, '/\\' ) . '/';
	}
}

if ( ! function_exists( 'untrailingslashit' ) ) {
	/**
	 * Removes any trailing slashes, matching WordPress's helper.
	 *
	 * @param string $value The string to unslash.
	 * @return string
	 */
	function untrailingslashit( string $value ): string {
		return rtrim( $value, '/\\' );
	}
}

if ( ! function_exists( 'absint' ) ) {
	/**
	 * Absolute integer cast, matching WordPress's helper.
	 *
	 * @param mixed $value The value to cast.
	 * @return int
	 */
	function absint( $value ): int {
		return abs( (int) $value );
	}
}

if ( ! function_exists( 'wp_kses_post' ) ) {
	/**
	 * Post-content sanitiser stub: strips everything but a basic allow-list.
	 * Tests assert the allow-list boundary (script gone, strong kept), not
	 * WordPress's full kses ruleset.
	 *
	 * @param string $content The HTML.
	 * @return string
	 */
	function wp_kses_post( $content ): string {
		return strip_tags( (string) $content, '<p><a><strong><em><b><i><ul><ol><li><br><h1><h2><h3><h4><h5><h6><blockquote><span><div><img>' );
	}
}

if ( ! function_exists( 'wp_kses' ) ) {
	/**
	 * Minimal stand-in: keeps only the tags the allow list names. Attributes
	 * are not filtered, so a test that cares about an attribute asserts on the
	 * allow list itself.
	 *
	 * @param string $content Markup.
	 * @param array  $allowed Allowed tags as WordPress takes them: tag => attributes.
	 */
	function wp_kses( $content, $allowed = array() ): string {
		$tags = '';
		foreach ( array_keys( (array) $allowed ) as $tag ) {
			$tags .= '<' . $tag . '>';
		}
		return strip_tags( (string) $content, $tags );
	}
}

if ( ! function_exists( 'number_format_i18n' ) ) {
	/**
	 * Locale-agnostic number formatter, matching the en_AU result.
	 *
	 * @param float $number   The number.
	 * @param int   $decimals Decimal places.
	 * @return string
	 */
	function number_format_i18n( $number, $decimals = 0 ): string {
		return number_format( (float) $number, (int) $decimals, '.', ',' );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ): string {
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}
}

if ( ! function_exists( 'esc_attr__' ) ) {
	function esc_attr__( $text, $domain = null ): string {
		return esc_attr( (string) $text );
	}
}

if ( ! function_exists( 'esc_attr_e' ) ) {
	function esc_attr_e( $text, $domain = null ): void {
		echo esc_attr( (string) $text );
	}
}

if ( ! function_exists( 'sanitize_hex_color' ) ) {
	/**
	 * Minimal `sanitize_hex_color()` stand-in, matching WordPress's own
	 * contract: a 3- or 6-digit `#` hex colour passes through unchanged, an
	 * empty string passes through as an empty string, and anything else
	 * (including a value entirely absent from a settings array) returns
	 * `null` -- callers use the `?:` (Elvis) operator to fall back to a
	 * default, which treats `null` and `''` alike.
	 *
	 * @param string $color The value to validate.
	 * @return string|null
	 */
	function sanitize_hex_color( $color ) {
		$color = (string) $color;

		if ( '' === $color ) {
			return '';
		}

		return preg_match( '/^#([A-Fa-f0-9]{3}){1,2}$/', $color ) ? $color : null;
	}
}

if ( ! function_exists( 'sanitize_html_class' ) ) {
	/** Minimal stand-in: WordPress keeps letters, digits, _ and -, dropping everything else. */
	function sanitize_html_class( $class, $fallback = '' ): string {
		$sanitized = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $class );
		return '' !== $sanitized ? $sanitized : (string) $fallback;
	}
}

// ---------------------------------------------------------------------------
// Front-end render context (queried page, permalinks, REST, escaping)
// ---------------------------------------------------------------------------

function esc_html_e( string $text, string $domain = 'default' ): void {
	echo esc_html( $text );
}

function rest_url( string $path = '' ): string {
	return 'https://example.test/wp-json/' . ltrim( $path, '/' );
}

function get_queried_object_id(): int {
	return Agend_Test_WP::$queried_object_id;
}

function get_query_var( string $var, $default = '' ) {
	return Agend_Test_WP::$query_vars[ $var ] ?? $default;
}

function wp_timezone_string(): string {
	return 'Australia/Sydney';
}

/**
 * Whether the active theme declares theme.json (block theme, or a classic
 * theme opting into Global Styles). {@see Agend_Test_WP::$theme_has_theme_json}
 * is the test double a case sets directly; there is no real WordPress here.
 */
function wp_theme_has_theme_json(): bool {
	return Agend_Test_WP::$theme_has_theme_json;
}

/**
 * The merged Global Styles tree. {@see Agend_Test_WP::$global_styles} is the
 * test double a case sets directly, shaped exactly like the real merged
 * styles array (Decision 2.3 paths).
 */
function wp_get_global_styles(): array {
	return Agend_Test_WP::$global_styles;
}

// ---------------------------------------------------------------------------
// Block editor (wp_block templates, block rendering, style engine), added
// for the block-editor template renderer/source, which parses and renders a
// `wp_block` post's own content directly rather than going through a real
// WordPress+Gutenberg install.
// ---------------------------------------------------------------------------

if ( ! function_exists( 'get_post_type' ) ) {
	/**
	 * @param int|WP_Post|null $post Post id or object.
	 * @return string|false
	 */
	function get_post_type( $post = null ) {
		$post_obj = is_object( $post ) ? $post : get_post( $post );

		return ( $post_obj instanceof WP_Post ) ? $post_obj->post_type : false;
	}
}

if ( ! function_exists( 'get_post_status' ) ) {
	/**
	 * @param int|WP_Post|null $post Post id or object.
	 * @return string|false
	 */
	function get_post_status( $post = null ) {
		$post_obj = is_object( $post ) ? $post : get_post( $post );

		return ( $post_obj instanceof WP_Post ) ? $post_obj->post_status : false;
	}
}

if ( ! function_exists( 'get_the_title' ) ) {
	/**
	 * @param int|WP_Post|null $post Post id or object.
	 * @return string
	 */
	function get_the_title( $post = null ): string {
		$post_obj = is_object( $post ) ? $post : get_post( $post );

		return ( $post_obj instanceof WP_Post ) ? $post_obj->post_title : '';
	}
}

if ( ! function_exists( 'metadata_exists' ) ) {
	/**
	 * Whether a meta row exists for the key, whatever its value. Only the post
	 * store is modelled, which is the only one the unit tests write to.
	 */
	function metadata_exists( $meta_type, $object_id, $meta_key ): bool {
		return 'post' === $meta_type
			&& array_key_exists( $meta_key, $GLOBALS['agend_test_post_meta'][ (int) $object_id ] ?? array() );
	}
}

if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( $post_id, $key ): bool {
		unset( $GLOBALS['agend_test_post_meta'][ (int) $post_id ][ $key ] );

		return true;
	}
}

if ( ! class_exists( 'WP_Block_Type' ) ) {
	/**
	 * Minimal `WP_Block_Type` stand-in: only the public properties
	 * `Agend_Apps_Block_Template_Renderer::ensure_styles()` (style handles)
	 * and the `render_block()` stub below (the dynamic render callback) read.
	 */
	class WP_Block_Type {
		public string $name;

		/** @var string[] */
		public array $style_handles = array();

		/** @var string[] */
		public array $view_script_handles = array();

		/** @var callable|null */
		public $render_callback = null;

		/** Whether the block renders its own inner blocks, so core does not render them first. */
		public bool $skip_inner_blocks = false;

		/** @var array<string, array> The block's attribute schema, after `register_block_type_args`. */
		public array $attributes = array();

		public function __construct( string $name, array $args = array() ) {
			$this->name = $name;

			// The real constructor runs this filter over every block type's
			// arguments, which is what lets a plugin add an attribute to all of
			// them. With no callback registered it returns the arguments as given.
			$args = apply_filters( 'register_block_type_args', $args, $name );

			if ( isset( $args['attributes'] ) && is_array( $args['attributes'] ) ) {
				$this->attributes = $args['attributes'];
			}

			if ( isset( $args['style_handles'] ) ) {
				$this->style_handles = (array) $args['style_handles'];
			} elseif ( isset( $args['style'] ) ) {
				$this->style_handles = (array) $args['style'];
			}

			if ( isset( $args['view_script_handles'] ) ) {
				$this->view_script_handles = (array) $args['view_script_handles'];
			} elseif ( isset( $args['viewScript'] ) ) {
				$this->view_script_handles = (array) $args['viewScript'];
			}

			if ( isset( $args['render_callback'] ) ) {
				$this->render_callback = $args['render_callback'];
			}

			$this->skip_inner_blocks = ! empty( $args['skip_inner_blocks'] );
		}
	}
}

if ( ! class_exists( 'WP_Block_Type_Registry' ) ) {
	/**
	 * Minimal `WP_Block_Type_Registry` stand-in: a name => `WP_Block_Type` map,
	 * enough for `ensure_styles()` to resolve a block's style handles and for
	 * the `render_block()` stub to find a dynamic block's render callback.
	 */
	final class WP_Block_Type_Registry {
		private static ?self $instance = null;

		/** @var array<string, WP_Block_Type> */
		private array $registered = array();

		public static function get_instance(): self {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}

			return self::$instance;
		}

		public function register( string $name, array $args = array() ): WP_Block_Type {
			$block_type = new WP_Block_Type( $name, $args );

			$this->registered[ $name ] = $block_type;

			return $block_type;
		}

		public function get_registered( string $name ): ?WP_Block_Type {
			return $this->registered[ $name ] ?? null;
		}

		public function is_registered( string $name ): bool {
			return isset( $this->registered[ $name ] );
		}

		public function unregister( string $name ): void {
			unset( $this->registered[ $name ] );
		}

		/** Clears every registered block type. Called by Agend\Tests\TestCase::setUp(). */
		public function reset(): void {
			$this->registered = array();
		}
	}
}

if ( ! function_exists( 'register_block_type' ) ) {
	/**
	 * Minimal `register_block_type()` stand-in: only the (name, args) form
	 * these tests use, not the metadata-file-path form real WordPress also
	 * accepts.
	 *
	 * @param string $name Block name, e.g. 'agend-apps/record-field'.
	 * @param array  $args Block args (style_handles, render_callback, ...).
	 * @return WP_Block_Type
	 */
	function register_block_type( string $name, array $args = array() ): WP_Block_Type {
		return WP_Block_Type_Registry::get_instance()->register( $name, $args );
	}
}

if ( ! function_exists( 'agend_test_freeform_block' ) ) {
	/**
	 * A parsed-block array for a run of plain (non-block) content, matching
	 * the shape `parse_blocks()` gives a freeform segment (`blockName` null).
	 *
	 * @param string $html Raw HTML/text between two blocks.
	 * @return array<string, mixed>
	 */
	function agend_test_freeform_block( string $html ): array {
		return array(
			'blockName'    => null,
			'attrs'        => array(),
			'innerBlocks'  => array(),
			'innerHTML'    => $html,
			'innerContent' => array( $html ),
		);
	}
}

if ( ! function_exists( 'agend_test_next_block_token' ) ) {
	/**
	 * Finds the next block comment delimiter at or after `$from`.
	 *
	 * A comment that merely starts like a delimiter but does not parse as one is
	 * left in the surrounding text, exactly as WordPress leaves it.
	 *
	 * @param string $content Serialized block content.
	 * @param int    $from    Byte offset to search from.
	 * @return array{kind: string, start: int, end: int, name: string, attrs: array}|null
	 *         `kind` is `open`, `close` or `void` (self-closing).
	 */
	function agend_test_next_block_token( string $content, int $from ): ?array {
		$offset = $from;

		while ( 1 === preg_match( '#<!--\s+(/)?wp:#', $content, $found, PREG_OFFSET_CAPTURE, $offset ) ) {
			$start = $found[0][1];
			$end   = strpos( $content, '-->', $start );

			if ( false === $end ) {
				return null;
			}

			$end += 3;
			$tag  = substr( $content, $start, $end - $start );

			if ( 1 === preg_match( '#^<!--\s+(/)?wp:([a-z][a-z0-9_-]*(?:/[a-z][a-z0-9_-]*)?)\s*(\{.*\})?\s*(/)?-->$#s', $tag, $m ) ) {
				$attrs = array();

				if ( ! empty( $m[3] ) ) {
					$decoded = json_decode( $m[3], true );
					$attrs   = is_array( $decoded ) ? $decoded : array();
				}

				return array(
					'kind'  => '' !== $m[1] ? 'close' : ( '' !== ( $m[4] ?? '' ) ? 'void' : 'open' ),
					'start' => $start,
					'end'   => $end,
					// A block comment with no namespace is a core block.
					'name'  => false === strpos( $m[2], '/' ) ? 'core/' . $m[2] : $m[2],
					'attrs' => $attrs,
				);
			}

			$offset = $start + 1;
		}

		return null;
	}
}

if ( ! function_exists( 'agend_test_attach_block_text' ) ) {
	/**
	 * Files a run of text where WordPress files it: inside the block being
	 * parsed (`innerHTML`, and in position in `innerContent`), or, at the top
	 * level, as a freeform block of its own.
	 *
	 * @param string                           $text   Text found between two delimiters.
	 * @param array<int, array<string, mixed>> $stack  Blocks currently open, innermost last.
	 * @param array<int, array<string, mixed>> $output Top-level blocks so far.
	 */
	function agend_test_attach_block_text( string $text, array &$stack, array &$output ): void {
		if ( '' === $text ) {
			return;
		}

		if ( array() === $stack ) {
			$output[] = agend_test_freeform_block( $text );
			return;
		}

		$top                              = count( $stack ) - 1;
		$stack[ $top ]['innerHTML']      .= $text;
		$stack[ $top ]['innerContent'][]  = $text;
	}
}

if ( ! function_exists( 'agend_test_attach_block' ) ) {
	/**
	 * Files a finished block: at the top level, or as the next inner block of
	 * the block that encloses it, leaving the `null` placeholder WordPress
	 * leaves in that parent's `innerContent`.
	 *
	 * @param array<string, mixed>             $block  Finished block.
	 * @param array<int, array<string, mixed>> $stack  Blocks still open, innermost last.
	 * @param array<int, array<string, mixed>> $output Top-level blocks so far.
	 */
	function agend_test_attach_block( array $block, array &$stack, array &$output ): void {
		if ( array() === $stack ) {
			$output[] = $block;
			return;
		}

		$top                              = count( $stack ) - 1;
		$stack[ $top ]['innerBlocks'][]   = $block;
		$stack[ $top ]['innerContent'][]  = null;
	}
}

if ( ! function_exists( 'agend_test_parse_block_list' ) ) {
	/**
	 * Parses serialized block content into the arrays `WP_Block_Parser` returns.
	 *
	 * Faithful where code that REBUILDS a block's markup depends on it. Text
	 * directly inside a block is that block's own `innerHTML`, and sits in
	 * `innerContent` in its original position; each inner block leaves a `null`
	 * there to mark where it went. An earlier version of this stub turned the
	 * text inside every block into freeform INNER blocks and left `innerHTML`
	 * and `innerContent` empty, which no consumer that reads the markup could
	 * tell from a block with no markup at all.
	 *
	 * Text between top-level blocks becomes a freeform block, whitespace-only
	 * runs included: WordPress emits the "\n\n" between two blocks as a block of
	 * its own, and code that walks the top level has to cope with it.
	 *
	 * An unclosed block is closed at the end of the content, and a closing
	 * comment with no opener is kept as text.
	 *
	 * @param string $content Serialized block content.
	 * @return array<int, array<string, mixed>>
	 */
	function agend_test_parse_block_list( string $content ): array {
		$output = array();
		$stack  = array();
		$cursor = 0;

		while ( null !== ( $token = agend_test_next_block_token( $content, $cursor ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			agend_test_attach_block_text( substr( $content, $cursor, $token['start'] - $cursor ), $stack, $output );

			$cursor = $token['end'];

			if ( 'close' === $token['kind'] ) {
				if ( array() === $stack ) {
					agend_test_attach_block_text( substr( $content, $token['start'], $token['end'] - $token['start'] ), $stack, $output );
					continue;
				}

				agend_test_attach_block( array_pop( $stack ), $stack, $output );
				continue;
			}

			$block = array(
				'blockName'    => $token['name'],
				'attrs'        => $token['attrs'],
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			);

			if ( 'void' === $token['kind'] ) {
				agend_test_attach_block( $block, $stack, $output );
				continue;
			}

			$stack[] = $block;
		}

		agend_test_attach_block_text( substr( $content, $cursor ), $stack, $output );

		while ( array() !== $stack ) {
			agend_test_attach_block( array_pop( $stack ), $stack, $output );
		}

		return $output;
	}
}

if ( ! function_exists( 'parse_blocks' ) ) {
	/**
	 * Minimal block-comment parser for the unit suite.
	 *
	 * Real WordPress ships a proper streaming tokenizer (`WP_Block_Parser`);
	 * this stand-in only needs to correctly parse the plain
	 * `<!-- wp:namespace/name {"attr":"value"} -->...<!-- /wp:namespace/name -->`
	 * and self-closing `<!-- wp:namespace/name {...} /-->` comment forms this
	 * plugin's own fixtures use, with arbitrary nesting. A block comment with
	 * no namespace (e.g. `<!-- wp:paragraph -->`) is normalised to
	 * `core/paragraph`, matching WordPress's own default.
	 *
	 * @param string $content Serialized block content.
	 * @return array<int, array{blockName: string|null, attrs: array, innerBlocks: array, innerHTML: string, innerContent: array}>
	 */
	function parse_blocks( string $content ): array {
		return agend_test_parse_block_list( $content );
	}
}

if ( ! function_exists( 'agend_test_blocks_contain' ) ) {
	/**
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param string                            $name   Block name to look for.
	 * @return bool
	 */
	function agend_test_blocks_contain( array $blocks, string $name ): bool {
		foreach ( $blocks as $block ) {
			if ( ( $block['blockName'] ?? null ) === $name ) {
				return true;
			}

			if ( ! empty( $block['innerBlocks'] ) && agend_test_blocks_contain( $block['innerBlocks'], $name ) ) {
				return true;
			}
		}

		return false;
	}
}

if ( ! function_exists( 'has_block' ) ) {
	/**
	 * `has_block()` stand-in, matching WordPress's own algorithm rather than a
	 * more thorough one.
	 *
	 * Real `has_block()` (`wp-includes/blocks.php`) does NOT parse: it
	 * substring-searches the serialised content for `'<!-- wp:' . $name . ' '`,
	 * trailing space included, and prepends `core/` to a name given without a
	 * namespace. An earlier version of this stub recursively searched parsed
	 * blocks for an exact name match instead. That is stricter than production
	 * in one direction (a name that is a prefix of another block's name matches
	 * in WordPress but not in a parsed exact-match search) and more thorough in
	 * another, and a stub that answers differently from the function it stands
	 * in for turns a green suite into false confidence. Both serialised forms
	 * carry the space this searches for: `<!-- wp:name {"a":1} -->` and the
	 * attribute-less `<!-- wp:name /-->`.
	 *
	 * Nested blocks are still found, because WordPress serialises them as
	 * literal nested comments inside the same string. A block referenced only
	 * through a synced pattern is NOT found, by either implementation, which is
	 * the documented limitation in
	 * Agend_Apps_Block_Template_Source::page_contains_surface().
	 *
	 * @param string                  $block_name Block name to look for.
	 * @param int|WP_Post|string|null $post       Post id, post object, raw content, or null.
	 * @return bool
	 */
	function has_block( string $block_name, $post = null ): bool {
		if ( is_string( $post ) ) {
			$content = $post;
		} else {
			$post_obj = is_object( $post ) ? $post : get_post( $post );
			$content  = ( $post_obj instanceof WP_Post ) ? (string) $post_obj->post_content : '';
		}

		if ( false === strpos( $content, '<!-- wp:' ) ) {
			return false;
		}

		if ( false === strpos( $block_name, '/' ) ) {
			$block_name = 'core/' . $block_name;
		}

		if ( false !== strpos( $content, '<!-- wp:' . $block_name . ' ' ) ) {
			return true;
		}

		// WordPress also accepts a core block serialised without its namespace.
		$unprefixed = 0 === strpos( $block_name, 'core/' ) ? substr( $block_name, 5 ) : $block_name;

		return $unprefixed !== $block_name
			&& false !== strpos( $content, '<!-- wp:' . $unprefixed . ' ' );
	}
}

if ( ! function_exists( 'has_blocks' ) ) {
	/**
	 * `has_blocks()` stand-in, matching WordPress: a substring search for the
	 * opening of a block comment, no parsing, on the raw content of a post or on
	 * a string.
	 *
	 * @param int|WP_Post|string|null $post Post id, post object or raw content.
	 * @return bool
	 */
	function has_blocks( $post = null ): bool {
		if ( ! is_string( $post ) ) {
			$post_obj = is_object( $post ) ? $post : get_post( $post );
			$post     = ( $post_obj instanceof WP_Post ) ? (string) $post_obj->post_content : '';
		}

		return false !== strpos( $post, '<!-- wp:' );
	}
}

if ( ! class_exists( 'WP_Block' ) ) {
	/**
	 * Minimal `WP_Block`: the instance core builds for a block, with its inner
	 * blocks as instances too, so a render callback can do what core's Navigation
	 * and Widget Group do and render its children itself with
	 * `$inner_block->render()`.
	 *
	 * `render()` follows core's order, which is what the access tests depend on:
	 * each inner block is offered to `pre_render_block` and rendered only if that
	 * returns null; a dynamic block's callback then gets `( attributes, content,
	 * block )`; and the result is filtered through `render_block` for EVERY block
	 * however its render was reached, which is the hook a backstop for the blocks
	 * that skip `pre_render_block` has to sit on.
	 *
	 * Inner blocks are placed where `innerContent` puts them, as WordPress does: a
	 * `null` entry is the next inner block, a string is markup. A hand-built block
	 * array with no `innerContent` falls back to its `innerHTML` followed by its
	 * inner blocks.
	 */
	class WP_Block {
		public array $parsed_block;

		public ?string $name;

		public array $attributes;

		public array $context;

		/** @var WP_Block[] */
		public array $inner_blocks = array();

		public array $inner_content;

		public ?WP_Block_Type $block_type;

		public function __construct( array $block, array $context = array() ) {
			$this->parsed_block  = $block;
			$this->name          = isset( $block['blockName'] ) && is_string( $block['blockName'] ) ? $block['blockName'] : null;
			$this->attributes    = (array) ( $block['attrs'] ?? array() );
			$this->context       = $context;
			$this->inner_content = (array) ( $block['innerContent'] ?? array() );
			$this->block_type    = null !== $this->name ? WP_Block_Type_Registry::get_instance()->get_registered( $this->name ) : null;

			foreach ( (array) ( $block['innerBlocks'] ?? array() ) as $inner_block ) {
				$this->inner_blocks[] = new WP_Block( (array) $inner_block, $context );
			}
		}

		/**
		 * @param array $options `dynamic`: whether to call a dynamic block's callback.
		 * @return string
		 */
		public function render( array $options = array() ): string {
			$dynamic = ! array_key_exists( 'dynamic', $options ) || ! empty( $options['dynamic'] );
			$inner   = '';

			if ( ! $dynamic || null === $this->block_type || ! $this->block_type->skip_inner_blocks ) {
				if ( array() !== $this->inner_content ) {
					$next = 0;

					foreach ( $this->inner_content as $chunk ) {
						if ( null === $chunk ) {
							if ( isset( $this->inner_blocks[ $next ] ) ) {
								$inner .= $this->render_inner_block( $this->inner_blocks[ $next ] );
							}

							++$next;
							continue;
						}

						$inner .= (string) $chunk;
					}
				} else {
					$inner = (string) ( $this->parsed_block['innerHTML'] ?? '' );

					foreach ( $this->inner_blocks as $inner_block ) {
						$inner .= $this->render_inner_block( $inner_block );
					}
				}
			}

			$output = $inner;

			if ( $dynamic && $this->block_type instanceof WP_Block_Type && is_callable( $this->block_type->render_callback ) ) {
				$output = (string) call_user_func( $this->block_type->render_callback, $this->attributes, $inner, $this );
			}

			return (string) Agend_Test_WP::apply_registered( 'render_block', $output, $this->parsed_block, $this );
		}

		/** An inner block is offered to `pre_render_block` first, as `WP_Block::render()` does. */
		private function render_inner_block( WP_Block $inner_block ): string {
			$pre = Agend_Test_WP::apply_registered( 'pre_render_block', null, $inner_block->parsed_block, $this );

			return null !== $pre ? (string) $pre : $inner_block->render();
		}
	}
}

if ( ! function_exists( 'render_block' ) ) {
	/**
	 * Minimal `render_block()` stand-in: renders a single parsed block array
	 * (as returned by `parse_blocks()`) as core does, through a {@see WP_Block}.
	 *
	 * Like WordPress, it first runs the `pre_render_block` chain
	 * ({@see Agend_Test_WP::apply_registered()}, so every registered callback
	 * runs in priority order) and returns a non-null result WITHOUT rendering the
	 * block or any of its inner blocks. {@see WP_Block::render()} applies the same
	 * filter to each inner block, so a short-circuited container never renders its
	 * children, which is what the access-control tests need to be able to assert.
	 *
	 * @param array             $block        Parsed block array.
	 * @param array|object|null $parent_block The parent block, for inner blocks.
	 * @return string
	 */
	function render_block( array $block, $parent_block = null ): string {
		$pre = Agend_Test_WP::apply_registered( 'pre_render_block', null, $block, $parent_block );

		if ( null !== $pre ) {
			return (string) $pre;
		}

		// As core does: the post being rendered is the block's `postId` context,
		// which is how a block such as Footnotes finds the post it belongs to.
		$post    = $GLOBALS['post'] ?? null;
		$context = $post instanceof WP_Post ? array( 'postId' => $post->ID ) : array();

		return ( new WP_Block( $block, $context ) )->render();
	}
}

if ( ! function_exists( 'do_blocks' ) ) {
	/**
	 * Minimal `do_blocks()` stand-in: parses the content and renders each
	 * top-level block through {@see render_block()}, so the `pre_render_block`
	 * chain applies to every block, as it does in WordPress.
	 *
	 * @param string $content Serialized block content.
	 * @return string
	 */
	function do_blocks( string $content ): string {
		$output = '';

		foreach ( parse_blocks( $content ) as $block ) {
			$output .= render_block( $block );
		}

		return $output;
	}
}

if ( ! function_exists( 'has_filter' ) ) {
	/**
	 * `has_filter()` stand-in over {@see Agend_Test_WP::$filter_registry}: the
	 * priority the callback was registered at, or false. A method callback is the
	 * SAME object and method, and any other callback the same value, as core's
	 * unique ids compare: two instances of one class are two callbacks.
	 *
	 * @param string         $hook     Hook name.
	 * @param callable|false $callback Callback to look for, or false for any.
	 * @return int|bool
	 */
	function has_filter( string $hook, $callback = false ) {
		foreach ( Agend_Test_WP::$filter_registry[ $hook ] ?? array() as $entry ) {
			if ( false === $callback ) {
				return true;
			}

			$registered = $entry['callback'];

			if ( is_array( $registered ) && is_array( $callback ) ) {
				if ( $registered[0] === $callback[0] && $registered[1] === $callback[1] ) {
					return $entry['priority'];
				}

				continue;
			}

			if ( $registered === $callback ) {
				return $entry['priority'];
			}
		}

		return false;
	}
}

if ( ! function_exists( 'strip_core_block_namespace' ) ) {
	/** Core's: a `core/` prefix is not written into block comments. */
	function strip_core_block_namespace( $block_name = null ) {
		if ( is_string( $block_name ) && 0 === strpos( $block_name, 'core/' ) ) {
			return substr( $block_name, 5 );
		}

		return $block_name;
	}
}

if ( ! function_exists( 'serialize_block_attributes' ) ) {
	/** Core's escaping of a block's attributes for its comment delimiter. */
	function serialize_block_attributes( $block_attributes ) {
		$encoded = (string) json_encode( $block_attributes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return str_replace(
			array( '--', '<', '>', '&', '\\"' ),
			array( '\\u002d\\u002d', '\\u003c', '\\u003e', '\\u0026', '\\u0022' ),
			$encoded
		);
	}
}

if ( ! function_exists( 'get_comment_delimited_block_content' ) ) {
	/** Core's: the comment delimiters around a block's inner content. */
	function get_comment_delimited_block_content( $block_name, $block_attributes, $block_content ) {
		if ( is_null( $block_name ) ) {
			return $block_content;
		}

		$serialized_block_name = strip_core_block_namespace( $block_name );
		$serialized_attributes = empty( $block_attributes ) ? '' : serialize_block_attributes( $block_attributes ) . ' ';

		if ( empty( $block_content ) ) {
			return sprintf( '<!-- wp:%s %s/-->', $serialized_block_name, $serialized_attributes );
		}

		return sprintf(
			'<!-- wp:%s %s-->%s<!-- /wp:%s -->',
			$serialized_block_name,
			$serialized_attributes,
			$block_content,
			$serialized_block_name
		);
	}
}

if ( ! function_exists( 'serialize_block' ) ) {
	/**
	 * Core's `serialize_block()`. Faithful on the point that matters to code that
	 * REMOVES inner blocks: the children are taken from `innerBlocks` in the order
	 * `innerContent` has a `null` placeholder for them, so a block whose
	 * `innerContent` still holds a placeholder for a child that was removed does
	 * not serialise.
	 */
	function serialize_block( $block ) {
		$block_content = '';
		$index         = 0;

		foreach ( $block['innerContent'] as $chunk ) {
			$block_content .= is_string( $chunk ) ? $chunk : serialize_block( $block['innerBlocks'][ $index++ ] );
		}

		if ( ! is_array( $block['attrs'] ) ) {
			$block['attrs'] = array();
		}

		return get_comment_delimited_block_content( $block['blockName'], $block['attrs'], $block_content );
	}
}

if ( ! function_exists( 'serialize_blocks' ) ) {
	function serialize_blocks( $blocks ) {
		return implode( '', array_map( 'serialize_block', $blocks ) );
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text, $remove_breaks = false ) {
		$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
		$text = strip_tags( $text );

		if ( $remove_breaks ) {
			$text = preg_replace( '/[\r\n\t ]+/', ' ', $text );
		}

		return trim( $text );
	}
}

if ( ! function_exists( 'wp_trim_words' ) ) {
	/** Core's `wp_trim_words()` for a language that separates words with spaces. */
	function wp_trim_words( $text, $num_words = 55, $more = null ) {
		if ( null === $more ) {
			$more = '&hellip;';
		}

		$words = preg_split( "/[\n\r\t ]+/", wp_strip_all_tags( $text ), $num_words + 1, PREG_SPLIT_NO_EMPTY );

		if ( count( $words ) > $num_words ) {
			array_pop( $words );

			return implode( ' ', $words ) . $more;
		}

		return implode( ' ', $words );
	}
}

if ( ! function_exists( '_excerpt_render_inner_blocks' ) ) {
	/**
	 * Verbatim `_excerpt_render_inner_blocks()` from WordPress 6.7 (wp-includes/blocks.php).
	 *
	 * Kept faithful on purpose. This is the function that renders a wrapper's
	 * LEAF children through `render_block()` and never renders the wrapper itself,
	 * so a restriction on the wrapper never reaches `pre_render_block`. A stub
	 * that rendered the wrapper would hide that.
	 */
	function _excerpt_render_inner_blocks( $parsed_block, $allowed_blocks ) {
		$output = '';

		foreach ( $parsed_block['innerBlocks'] as $inner_block ) {
			if ( ! in_array( $inner_block['blockName'], $allowed_blocks, true ) ) {
				continue;
			}

			if ( empty( $inner_block['innerBlocks'] ) ) {
				$output .= render_block( $inner_block );
			} else {
				$output .= _excerpt_render_inner_blocks( $inner_block, $allowed_blocks );
			}
		}

		return $output;
	}
}

if ( ! function_exists( 'excerpt_remove_blocks' ) ) {
	/** Verbatim `excerpt_remove_blocks()` from WordPress 6.7 (wp-includes/blocks.php). See {@see _excerpt_render_inner_blocks()}. */
	function excerpt_remove_blocks( $content ) {
		if ( ! has_blocks( $content ) ) {
			return $content;
		}

		$allowed_inner_blocks = array(
			null,
			'core/freeform',
			'core/heading',
			'core/html',
			'core/list',
			'core/media-text',
			'core/paragraph',
			'core/preformatted',
			'core/pullquote',
			'core/quote',
			'core/table',
			'core/verse',
		);

		$allowed_wrapper_blocks = array(
			'core/columns',
			'core/column',
			'core/group',
		);

		$allowed_wrapper_blocks = apply_filters( 'excerpt_allowed_wrapper_blocks', $allowed_wrapper_blocks );
		$allowed_blocks         = array_merge( $allowed_inner_blocks, $allowed_wrapper_blocks );
		$allowed_blocks         = apply_filters( 'excerpt_allowed_blocks', $allowed_blocks );
		$blocks                 = parse_blocks( $content );
		$output                 = '';

		foreach ( $blocks as $block ) {
			if ( in_array( $block['blockName'], $allowed_blocks, true ) ) {
				if ( ! empty( $block['innerBlocks'] ) ) {
					if ( in_array( $block['blockName'], $allowed_wrapper_blocks, true ) ) {
						$output .= _excerpt_render_inner_blocks( $block, $allowed_blocks );
						continue;
					}

					// Skip the block if it has disallowed or nested inner blocks.
					foreach ( $block['innerBlocks'] as $inner_block ) {
						if ( ! in_array( $inner_block['blockName'], $allowed_inner_blocks, true ) || ! empty( $inner_block['innerBlocks'] ) ) {
							continue 2;
						}
					}
				}

				$output .= render_block( $block );
			}
		}

		return $output;
	}
}

if ( ! function_exists( 'wp_trim_excerpt' ) ) {
	/**
	 * `wp_trim_excerpt()` as core builds it: the manual excerpt untouched, else
	 * the post's body, blocks reduced by `excerpt_remove_blocks()`, run through
	 * `the_content` and cut to a length. Reads the body from the post OBJECT it is
	 * given, as core does through `get_post( $post )`.
	 */
	function wp_trim_excerpt( $text = '', $post = null ) {
		$raw_excerpt = $text;

		if ( '' === trim( (string) $text ) ) {
			$post = get_post( $post );
			$text = $post instanceof WP_Post ? (string) $post->post_content : '';
			$text = excerpt_remove_blocks( $text );
			$text = apply_filters( 'the_content', $text );
			$text = str_replace( ']]>', ']]&gt;', (string) $text );

			$excerpt_length = (int) apply_filters( 'excerpt_length', 55 );
			$excerpt_more   = apply_filters( 'excerpt_more', ' [&hellip;]' );
			$text           = wp_trim_words( $text, $excerpt_length, $excerpt_more );
		}

		return apply_filters( 'wp_trim_excerpt', $text, $raw_excerpt );
	}
}

if ( ! function_exists( 'get_the_excerpt' ) ) {
	/**
	 * `get_the_excerpt()`: the whole `get_the_excerpt` chain over the manual
	 * excerpt. A test registers `wp_trim_excerpt` on it at priority 10, as core's
	 * default filters do.
	 */
	function get_the_excerpt( $post = null ) {
		$post = get_post( $post );

		if ( ! $post instanceof WP_Post ) {
			return '';
		}

		return Agend_Test_WP::apply_registered( 'get_the_excerpt', $post->post_excerpt, $post );
	}
}

if ( ! function_exists( 'wp_enqueue_style' ) ) {
	/** Records the handle, and its src and version, so a test can assert on exactly what was enqueued. */
	function wp_enqueue_style( string $handle, string $src = '', array $deps = array(), $ver = false, string $media = 'all' ): void {
		Agend_Test_WP::$enqueued_styles[] = $handle;

		Agend_Test_WP::$enqueued_style_args[ $handle ] = array(
			'src'   => $src,
			'deps'  => $deps,
			'ver'   => $ver,
			'media' => $media,
		);
	}
}

if ( ! function_exists( 'wp_enqueue_script' ) ) {
	/** Records the handle so a test can assert on exactly what was enqueued. */
	function wp_enqueue_script( string $handle, string $src = '', array $deps = array(), $ver = false, $args = array() ): void {
		Agend_Test_WP::$enqueued_scripts[] = $handle;

		Agend_Test_WP::$enqueued_script_args[ $handle ] = array(
			'src'  => $src,
			'deps' => $deps,
			'ver'  => $ver,
			'args' => $args,
		);
	}
}

if ( ! function_exists( 'wp_set_script_translations' ) ) {
	/** Records the text domain and path, so a test can assert a script is made translatable. */
	function wp_set_script_translations( string $handle, string $domain = 'default', ?string $path = null ): bool {
		Agend_Test_WP::$script_translations[ $handle ] = array(
			'domain' => $domain,
			'path'   => $path,
		);

		return true;
	}
}

if ( ! function_exists( 'wp_style_add_data' ) ) {
	/** Records the data, so a test can assert, for example, that a stylesheet declares its RTL twin. */
	function wp_style_add_data( string $handle, string $key, $value ): bool {
		Agend_Test_WP::$style_data[ $handle ][ $key ] = $value;

		return true;
	}
}

if ( ! function_exists( 'wp_dequeue_script' ) ) {
	/** Drops the handle from the recorded enqueues, as WordPress drops it from its queue. */
	function wp_dequeue_script( string $handle ): void {
		Agend_Test_WP::$enqueued_scripts = array_values( array_diff( Agend_Test_WP::$enqueued_scripts, array( $handle ) ) );
	}
}

if ( ! function_exists( 'wp_dequeue_style' ) ) {
	/** Drops the handle from the recorded enqueues, as WordPress drops it from its queue. */
	function wp_dequeue_style( string $handle ): void {
		Agend_Test_WP::$enqueued_styles = array_values( array_diff( Agend_Test_WP::$enqueued_styles, array( $handle ) ) );
	}
}

if ( ! function_exists( 'wp_style_engine_get_stylesheet_from_context' ) ) {
	/**
	 * Test double for the style engine's block-supports capture.
	 * {@see Agend_Test_WP::$style_engine_stylesheet} is the string a test sets
	 * directly to simulate layout CSS having been generated during a render.
	 *
	 * @param string $context Style engine context, e.g. 'block-supports'.
	 * @param array  $options Ignored.
	 * @return string
	 */
	function wp_style_engine_get_stylesheet_from_context( string $context, array $options = array() ): string {
		return Agend_Test_WP::$style_engine_stylesheet;
	}
}

// ---------------------------------------------------------------------------
// Settings API: records sections and fields, and renders them in the same
// <h2> / section callback / form-table shape WordPress uses.
// ---------------------------------------------------------------------------

if ( ! function_exists( 'add_settings_section' ) ) {
	function add_settings_section( string $id, string $title, $callback, string $page ): void {
		Agend_Test_WP::$settings_sections[ $page ][ $id ] = array(
			'title'    => $title,
			'callback' => $callback,
			'fields'   => Agend_Test_WP::$settings_sections[ $page ][ $id ]['fields'] ?? array(),
		);
	}
}

if ( ! function_exists( 'add_settings_field' ) ) {
	function add_settings_field( string $id, string $title, $callback, string $page, string $section = 'default', array $args = array() ): void {
		Agend_Test_WP::$settings_sections[ $page ][ $section ]['fields'][ $id ] = array(
			'title'    => $title,
			'callback' => $callback,
		);
	}
}

if ( ! function_exists( 'register_deactivation_hook' ) ) {
	function register_deactivation_hook( string $file, $callback ): void {
		add_action( 'deactivate_' . basename( dirname( $file ) ) . '/' . basename( $file ), $callback );
	}
}

if ( ! function_exists( 'register_setting' ) ) {
	function register_setting( string $option_group, string $option_name, array $args = array() ): void {
	}
}

if ( ! function_exists( 'settings_fields' ) ) {
	function settings_fields( string $option_group ): void {
		echo '<input type="hidden" name="option_page" value="' . esc_attr( $option_group ) . '" />';
		echo '<input type="hidden" name="action" value="update" />';
	}
}

if ( ! function_exists( 'do_settings_sections' ) ) {
	function do_settings_sections( string $page ): void {
		foreach ( Agend_Test_WP::$settings_sections[ $page ] ?? array() as $section ) {
			echo '<h2>' . esc_html( $section['title'] ) . '</h2>';

			if ( is_callable( $section['callback'] ) ) {
				call_user_func( $section['callback'] );
			}

			echo '<table class="form-table" role="presentation">';
			foreach ( $section['fields'] ?? array() as $field ) {
				echo '<tr><th scope="row">' . esc_html( $field['title'] ) . '</th><td>';
				call_user_func( $field['callback'] );
				echo '</td></tr>';
			}
			echo '</table>';
		}
	}
}

if ( ! function_exists( 'submit_button' ) ) {
	function submit_button( $text = null, $type = 'primary', $name = 'submit', $wrap = true, $other_attributes = null ): void {
		echo '<input type="submit" class="button" value="' . esc_attr( (string) ( $text ?? 'Save Changes' ) ) . '" />';
	}
}

if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field( $action = -1, string $name = '_wpnonce', bool $referer = true, bool $display = true ): string {
		$field = '<input type="hidden" name="' . esc_attr( $name ) . '" value="nonce" />';

		if ( $display ) {
			echo $field; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		return $field;
	}
}

if ( ! function_exists( 'checked' ) ) {
	function checked( $checked, $current = true, bool $display = true ): string {
		$result = ( (string) $checked === (string) $current ) ? " checked='checked'" : '';

		if ( $display ) {
			echo $result; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		return $result;
	}
}

// ---------------------------------------------------------------------------
// Post queries, the page gate and the source connector (agend-content-access)
// ---------------------------------------------------------------------------

if ( ! function_exists( 'get_posts' ) ) {
	/**
	 * Post query over the `agend_test_posts` registry, honouring only the args
	 * the code under test passes: type, status and a title sort.
	 */
	function get_posts( array $args = array() ): array {
		Agend_Test_WP::$post_queries[] = $args;
		$types  = (array) ( $args['post_type'] ?? 'post' );
		$status = $args['post_status'] ?? 'publish';
		$found  = array();

		foreach ( array_keys( $GLOBALS['agend_test_posts'] ?? array() ) as $id ) {
			$post = get_post( $id );

			if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, $types, true ) ) {
				continue;
			}

			if ( 'any' !== $status && ! in_array( $post->post_status, (array) $status, true ) ) {
				continue;
			}

			if ( isset( $args['meta_key'] ) && (string) get_post_meta( $id, $args['meta_key'], true ) !== (string) ( $args['meta_value'] ?? '' ) ) {
				continue;
			}

			if ( isset( $args['meta_query'] ) && ! agend_test_meta_query_matches( $id, $args['meta_query'] ) ) {
				continue;
			}

			// `has_password => false` leaves password-protected posts out, as core does.
			if ( false === ( $args['has_password'] ?? null ) && '' !== $post->post_password ) {
				continue;
			}

			$found[] = $post;
		}

		usort(
			$found,
			static function ( $a, $b ): int {
				return strcmp( $a->post_title, $b->post_title );
			}
		);

		if ( 'ID' === ( $args['orderby'] ?? '' ) ) {
			usort( $found, static fn( $a, $b ) => $a->ID <=> $b->ID );
		}
		if ( isset( $args['posts_per_page'] ) && $args['posts_per_page'] > 0 ) {
			$found = array_slice( $found, $args['offset'] ?? 0, $args['posts_per_page'] );
		}
		return 'ids' === ( $args['fields'] ?? '' ) ? array_column( $found, 'ID' ) : $found;
	}
}

/** Evaluates the nested metadata conditions the holding queries use. */
function agend_test_meta_query_matches( int $id, array $query ): bool {
	if ( isset( $query['key'] ) ) {
		$meta = $GLOBALS['agend_test_post_meta'][ $id ] ?? array();
		if ( 'NOT EXISTS' === ( $query['compare'] ?? '' ) ) {
			return ! array_key_exists( $query['key'], $meta );
		}
		return array_key_exists( $query['key'], $meta ) && in_array( (string) $meta[ $query['key'] ], (array) ( $query['value'] ?? '' ), true );
	}
	$checks = array();
	foreach ( $query as $key => $clause ) {
		if ( is_int( $key ) ) {
			$checks[] = agend_test_meta_query_matches( $id, $clause );
		}
	}
	return 'OR' === ( $query['relation'] ?? 'AND' ) ? in_array( true, $checks, true ) : ! in_array( false, $checks, true );
}

if ( ! function_exists( 'rest_ensure_response' ) ) {
	/** Wraps plain data in a response and passes a response or an error through. */
	function rest_ensure_response( $response ) {
		if ( $response instanceof WP_Error || $response instanceof WP_REST_Response ) {
			return $response;
		}

		return new WP_REST_Response( $response );
	}
}

if ( ! function_exists( 'disabled' ) ) {
	function disabled( $disabled, $current = true, bool $display = true ): string {
		$result = ( (string) $disabled === (string) $current ) ? " disabled='disabled'" : '';

		if ( $display ) {
			echo $result; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		return $result;
	}
}

if ( ! function_exists( 'has_excerpt' ) ) {
	function has_excerpt( $post = 0 ): bool {
		return is_object( $post ) && '' !== (string) ( $post->post_excerpt ?? '' );
	}
}

if ( ! function_exists( 'get_the_author_meta' ) ) {
	function get_the_author_meta( $field = '', $user_id = false ): string {
		return 'Test Author';
	}
}

if ( ! function_exists( 'get_the_post_thumbnail_url' ) ) {
	function get_the_post_thumbnail_url( $post = null, $size = 'post-thumbnail' ) {
		return false;
	}
}

if ( ! function_exists( 'get_object_taxonomies' ) ) {
	function get_object_taxonomies( $object_type, $output = 'names' ): array {
		return array();
	}
}

if ( ! function_exists( 'get_locale' ) ) {
	function get_locale(): string {
		return 'en_AU';
	}
}

if ( ! function_exists( 'is_singular' ) ) {
	/** Not a singular request unless a test sets `$GLOBALS['agend_test_is_singular']`. */
	function is_singular( $post_types = '' ): bool {
		return ! empty( $GLOBALS['agend_test_is_singular'] );
	}
}

if ( ! function_exists( 'get_queried_object' ) ) {
	/** The object a test sets in `$GLOBALS['agend_test_queried_object']`, else null. */
	function get_queried_object() {
		return $GLOBALS['agend_test_queried_object'] ?? null;
	}
}

if ( ! function_exists( 'status_header' ) ) {
	/** Records the code rather than sending it, so a test can assert what a gate answered. */
	function status_header( $code, $description = '' ): void {
		Agend_Test_WP::$status_codes[] = (int) $code;
	}
}

if ( ! function_exists( 'wp_get_referer' ) ) {
	/**
	 * The referer as core reads it: the `_wp_http_referer` request parameter first, and
	 * only then the `Referer` header, which is what makes the function unfit for deciding
	 * where a visitor is sent. Falls back to `$GLOBALS['agend_test_referer']`, else false,
	 * as core answers a request that has none. Core also drops a referer equal to the
	 * current URL and one `wp_validate_redirect()` refuses; this does neither, so
	 * the code under test has to make those checks itself, which it must.
	 *
	 * @return string|false
	 */
	function wp_get_referer() {
		$referer = ! empty( $_REQUEST['_wp_http_referer'] )
			? wp_unslash( $_REQUEST['_wp_http_referer'] )
			: ( ! empty( $_SERVER['HTTP_REFERER'] ) ? wp_unslash( $_SERVER['HTTP_REFERER'] ) : ( $GLOBALS['agend_test_referer'] ?? false ) );

		return is_string( $referer ) && '' !== $referer ? $referer : false;
	}
}

if ( ! function_exists( 'wp_register_style' ) ) {
	/** Registers nothing: only the enqueue and the inline CSS are asserted on. */
	function wp_register_style( string $handle, $src, array $deps = array(), $ver = false, string $media = 'all' ): bool {
		return true;
	}
}

if ( ! function_exists( 'wp_add_inline_style' ) ) {
	/** Records the CSS, keyed by handle. */
	function wp_add_inline_style( string $handle, string $css ): bool {
		Agend_Test_WP::$inline_styles[ $handle ][] = $css;

		return true;
	}
}

if ( ! function_exists( 'wp_style_is' ) ) {
	/** Only the `enqueued` list is modelled. */
	function wp_style_is( string $handle, string $list = 'enqueued' ): bool {
		return 'enqueued' === $list && in_array( $handle, Agend_Test_WP::$enqueued_styles, true );
	}
}

if ( ! function_exists( 'add_shortcode' ) ) {
	/** Registers the callback in `$GLOBALS['agend_test_shortcodes']`. */
	function add_shortcode( string $tag, $callback ): void {
		$GLOBALS['agend_test_shortcodes'][ $tag ] = $callback;
	}
}

if ( ! function_exists( 'do_shortcode' ) ) {
	/** Runs bare `[tag]` shortcodes through their registered callback. No attributes, no enclosing content. */
	function do_shortcode( string $content ): string {
		return (string) preg_replace_callback(
			'/\[(\w+)\]/',
			static function ( array $match ): string {
				$callback = $GLOBALS['agend_test_shortcodes'][ $match[1] ] ?? null;

				return null === $callback ? $match[0] : (string) call_user_func( $callback, array(), '', $match[1] );
			},
			$content
		);
	}
}

if ( ! function_exists( 'register_block_pattern' ) ) {
	/** Records the pattern in `$GLOBALS['agend_test_block_patterns']`. */
	function register_block_pattern( string $name, array $properties ): bool {
		$GLOBALS['agend_test_block_patterns'][ $name ] = $properties;

		return true;
	}
}

if ( ! function_exists( 'register_block_pattern_category' ) ) {
	/** Records the category in `$GLOBALS['agend_test_block_pattern_categories']`. */
	function register_block_pattern_category( string $name, array $properties ): bool {
		$GLOBALS['agend_test_block_pattern_categories'][ $name ] = $properties;

		return true;
	}
}

if ( ! function_exists( 'get_post_type_object' ) ) {
	/** A post type's object, from `$GLOBALS['agend_test_post_type_objects']` (type => singular name), else null. */
	function get_post_type_object( string $post_type ) {
		$name = $GLOBALS['agend_test_post_type_objects'][ $post_type ] ?? null;

		return null === $name ? null : (object) array( 'labels' => (object) array( 'singular_name' => $name ) );
	}
}

// ---------------------------------------------------------------------------
// The theme and the document shell, for the denied-page template
// ---------------------------------------------------------------------------

if ( ! function_exists( 'agend_test_theme_call' ) ) {
	/**
	 * Records one call the template made, in order, in `$GLOBALS['agend_test_theme_calls']`, and
	 * prints a marker for it so a test can see where the placeholder sat between them.
	 */
	function agend_test_theme_call( string $name ): void {
		$GLOBALS['agend_test_theme_calls'][] = $name;

		echo '<!--' . $name . '-->';
	}
}

if ( ! function_exists( 'get_header' ) ) {
	/** A classic theme's header. Records itself. */
	function get_header( $name = null, $args = array() ): void {
		agend_test_theme_call( 'get_header' );
	}
}

if ( ! function_exists( 'get_footer' ) ) {
	/** A classic theme's footer. Records itself. */
	function get_footer( $name = null, $args = array() ): void {
		agend_test_theme_call( 'get_footer' );
	}
}

if ( ! function_exists( 'wp_head' ) ) {
	function wp_head(): void {
		agend_test_theme_call( 'wp_head' );
	}
}

if ( ! function_exists( 'wp_body_open' ) ) {
	function wp_body_open(): void {
		agend_test_theme_call( 'wp_body_open' );
	}
}

if ( ! function_exists( 'wp_footer' ) ) {
	function wp_footer(): void {
		agend_test_theme_call( 'wp_footer' );
	}
}

if ( ! function_exists( 'language_attributes' ) ) {
	function language_attributes(): void {
		echo 'lang="en-AU"';
	}
}

if ( ! function_exists( 'bloginfo' ) ) {
	function bloginfo( $show = '' ): void {
		echo 'UTF-8';
	}
}

if ( ! function_exists( 'body_class' ) ) {
	function body_class( $class = '' ): void {
		echo 'class="' . esc_attr( (string) $class ) . '"';
	}
}

if ( ! function_exists( 'get_stylesheet' ) ) {
	/** The active theme's directory name. */
	function get_stylesheet(): string {
		return 'test-theme';
	}
}

if ( ! function_exists( 'wp_is_block_theme' ) ) {
	/** A classic theme unless a test sets `$GLOBALS['agend_test_block_theme']`. */
	function wp_is_block_theme(): bool {
		return ! empty( $GLOBALS['agend_test_block_theme'] );
	}
}

if ( ! function_exists( 'is_comment_feed' ) ) {
	/** Not a comment feed unless a test sets `$GLOBALS['agend_test_is_comment_feed']`. */
	function is_comment_feed(): bool {
		return ! empty( $GLOBALS['agend_test_is_comment_feed'] );
	}
}

if ( ! function_exists( 'get_comment' ) ) {
	/** A comment object from `$GLOBALS['agend_test_comments']` (id => post id), else null. */
	function get_comment( $comment_id = null ) {
		$post_id = $GLOBALS['agend_test_comments'][ (int) $comment_id ] ?? null;

		return null === $post_id ? null : (object) array(
			'comment_ID'      => (int) $comment_id,
			'comment_post_ID' => (int) $post_id,
		);
	}
}

if ( ! function_exists( 'wp_unschedule_hook' ) ) {
	/** Removes all events for the given hook, regardless of argument values. */
	function wp_unschedule_hook( string $hook ) {
		if ( is_callable( Agend_Test_WP::$cron_observer ) ) {
			( Agend_Test_WP::$cron_observer )( 'unschedule', $hook );
		}
		$before = count( Agend_Test_WP::$scheduled_events );
		Agend_Test_WP::$scheduled_events = array_values( array_filter( Agend_Test_WP::$scheduled_events, static fn( $event ) => $event['hook'] !== $hook ) );
		return $before - count( Agend_Test_WP::$scheduled_events );
	}
}
