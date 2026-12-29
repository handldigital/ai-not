<?php
/**
 * PHPUnit bootstrap for HandL AICAC unit tests.
 *
 * Loads production classes without a full WordPress install by defining
 * ABSPATH and stubbing the few WP helpers the decision engine / alerts call.
 *
 * @package HandL_AICAC
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/../' );
}

if ( ! defined( 'HANDL_AICAC_DIR' ) ) {
	define( 'HANDL_AICAC_DIR', dirname( __DIR__ ) );
}

if ( ! defined( 'WPMU_PLUGIN_DIR' ) ) {
	$handl_aicac_phpunit_mu = sys_get_temp_dir() . '/handl-aicac-phpunit-mu-plugins';
	if ( ! is_dir( $handl_aicac_phpunit_mu ) && ! mkdir( $handl_aicac_phpunit_mu, 0755, true ) && ! is_dir( $handl_aicac_phpunit_mu ) ) {
		fwrite( STDERR, "Could not create PHPUnit mu-plugins dir: {$handl_aicac_phpunit_mu}\n" );
	} else {
		define( 'WPMU_PLUGIN_DIR', $handl_aicac_phpunit_mu );
	}
}

if ( ! defined( 'HANDL_AICAC_VERSION' ) ) {
	define( 'HANDL_AICAC_VERSION', '1.6.0' );
}

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

if ( ! defined( 'WEEK_IN_SECONDS' ) ) {
	define( 'WEEK_IN_SECONDS', 604800 );
}

if ( ! defined( 'HANDL_AICAC_PHPUNIT' ) ) {
	define( 'HANDL_AICAC_PHPUNIT', true );
}

if ( ! function_exists( 'handl_aicac_now' ) ) {
	/**
	 * PHPUnit-only wall clock; HANDL_AICAC_TEST_NOW env shifts "now" for expiry guards.
	 */
	function handl_aicac_now(): int {
		$override = getenv( 'HANDL_AICAC_TEST_NOW' );
		if ( false !== $override && '' !== $override ) {
			return (int) $override;
		}

		return time();
	}
}

if ( ! defined( 'ENT_QUOTES' ) ) {
	// PHP already defines ENT_QUOTES; keep guard for completeness.
}

if ( ! class_exists( 'WP_Error', false ) ) {
	/**
	 * Minimal WP_Error stand-in for HTTP failure paths.
	 */
	class WP_Error {
		/** @var string */
		public $code;
		/** @var string */
		public $message;

		public function __construct( string $code = '', string $message = '' ) {
			$this->code    = $code;
			$this->message = $message;
		}

		public function get_error_message(): string {
			return $this->message;
		}
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	/**
	 * Minimal stand-in for WordPress sanitize_text_field().
	 *
	 * @param string $str Raw string.
	 */
	function sanitize_text_field( $str ): string {
		$str = (string) $str;
		$str = strip_tags( $str );
		$str = preg_replace( '/[\r\n\t]+/', ' ', $str ) ?? $str;
		return trim( $str );
	}
}


if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	/**
	 * @param string $str Raw string.
	 */
	function sanitize_textarea_field( $str ): string {
		$str = (string) $str;
		$str = strip_tags( $str );
		return trim( $str );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	/**
	 * @param string $key Raw key.
	 */
	function sanitize_key( $key ): string {
		$key = strtolower( (string) $key );
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', $key );
	}
}

if ( ! function_exists( 'sanitize_user' ) ) {
	/**
	 * Minimal stand-in for WordPress sanitize_user().
	 *
	 * @param string $username Raw username.
	 * @param bool   $strict   Unused in the stub.
	 */
	function sanitize_user( $username, $strict = false ): string {
		unset( $strict );
		$username = (string) $username;
		$username = strip_tags( $username );
		$username = preg_replace( '/[^a-zA-Z0-9 _.\-@]/', '', $username ) ?? $username;

		return trim( $username );
	}
}

if ( ! function_exists( 'sanitize_email' ) ) {
	/**
	 * @param string $email Raw email.
	 */
	function sanitize_email( $email ): string {
		$email = trim( (string) $email );
		$email = filter_var( $email, FILTER_SANITIZE_EMAIL );
		return is_string( $email ) ? $email : '';
	}
}

if ( ! function_exists( 'is_email' ) ) {
	/**
	 * @param string $email Candidate.
	 */
	function is_email( $email ) {
		return false !== filter_var( (string) $email, FILTER_VALIDATE_EMAIL ) ? (string) $email : false;
	}
}

if ( ! function_exists( '__' ) ) {
	/**
	 * Identity stub for WordPress i18n.
	 *
	 * @param string $text   Text.
	 * @param string $domain Text domain (unused).
	 */
	function __( $text, $domain = 'default' ): string {
		unset( $domain );
		return (string) $text;
	}
}

if ( ! function_exists( '_n' ) ) {
	/**
	 * @param string $single Singular.
	 * @param string $plural Plural.
	 * @param int    $number Count.
	 */
	function _n( $single, $plural, $number, $domain = 'default' ): string {
		unset( $domain );
		return 1 === (int) $number ? (string) $single : (string) $plural;
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	/**
	 * @param string $text Text.
	 */
	function esc_html( $text ): string {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	/**
	 * @param string $text Text.
	 * @param string $domain Domain.
	 */
	function esc_html__( $text, $domain = 'default' ): string {
		return esc_html( __( $text, $domain ) );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	/**
	 * @param string $url URL.
	 */
	function esc_url( $url ): string {
		return (string) $url;
	}
}


if ( ! function_exists( 'is_multisite' ) ) {
	/**
	 * Default false so Network_Admin::init() is a no-op in unit tests (AC1).
	 * Tests may flip $GLOBALS['handl_aicac_test_is_multisite'].
	 */
	function is_multisite(): bool {
		return ! empty( $GLOBALS['handl_aicac_test_is_multisite'] );
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	/**
	 * Minimal esc_url_raw: keep http(s) URLs; drop others when allowlisted.
	 *
	 * @param string       $url       Raw URL.
	 * @param list<string>|null $protocols Allowed schemes.
	 */
	function esc_url_raw( $url, $protocols = null ): string {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		$allowed = is_array( $protocols ) ? $protocols : array( 'http', 'https' );
		$allowed = array_map( 'strtolower', $allowed );
		if ( ! in_array( $scheme, $allowed, true ) ) {
			return '';
		}
		return $url;
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	/**
	 * @param string $url URL.
	 * @param int    $component Component.
	 * @return mixed
	 */
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( (string) $url, $component );
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * @param mixed $data Data.
	 */
	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}
}

if ( ! function_exists( 'wp_specialchars_decode' ) ) {
	/**
	 * @param string $text Text.
	 * @param int    $quote_style Quote style.
	 */
	function wp_specialchars_decode( $text, $quote_style = ENT_NOQUOTES ): string {
		return html_entity_decode( (string) $text, $quote_style, 'UTF-8' );
	}
}

if ( ! function_exists( 'wp_date' ) ) {
	/**
	 * @param string   $format Format.
	 * @param int|null $timestamp Timestamp.
	 */
	function wp_date( $format, $timestamp = null, $timezone = null ): string {
		unset( $timezone );
		return gmdate( (string) $format, null === $timestamp ? time() : (int) $timestamp );
	}
}

if ( ! function_exists( 'wp_timezone' ) ) {
	function wp_timezone(): \DateTimeZone {
		return new \DateTimeZone( 'UTC' );
	}
}

if ( ! function_exists( 'get_bloginfo' ) ) {
	/**
	 * @param string $show Field.
	 */
	function get_bloginfo( $show = '' ): string {
		unset( $show );
		return 'Test Site';
	}
}

if ( ! function_exists( 'home_url' ) ) {
	/**
	 * @param string $path Path.
	 */
	function home_url( $path = '' ): string {
		return 'https://example.test' . (string) $path;
	}
}

if ( ! function_exists( 'get_privacy_policy_url' ) ) {
	function get_privacy_policy_url(): string {
		if ( isset( $GLOBALS['handl_aicac_test_privacy_url'] ) ) {
			return (string) $GLOBALS['handl_aicac_test_privacy_url'];
		}

		return 'https://example.test/privacy-policy/';
	}
}

if ( ! function_exists( 'rest_url' ) ) {
	/**
	 * @param string $path Path.
	 */
	function rest_url( $path = '' ): string {
		return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'add_rewrite_rule' ) ) {
	/**
	 * @param string $regex Regex.
	 * @param string $query Query.
	 * @param string $after Position.
	 */
	function add_rewrite_rule( $regex, $query, $after = 'bottom' ): void {
		if ( ! isset( $GLOBALS['handl_aicac_test_rewrite_rules'] ) || ! is_array( $GLOBALS['handl_aicac_test_rewrite_rules'] ) ) {
			$GLOBALS['handl_aicac_test_rewrite_rules'] = array();
		}
		$GLOBALS['handl_aicac_test_rewrite_rules'][] = array(
			'regex' => (string) $regex,
			'query' => (string) $query,
			'after' => (string) $after,
		);
	}
}

if ( ! function_exists( 'get_query_var' ) ) {
	/**
	 * @param string $var Query var.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	function get_query_var( $var, $default = '' ) {
		$store = $GLOBALS['handl_aicac_test_query_vars'] ?? array();
		if ( is_array( $store ) && array_key_exists( (string) $var, $store ) ) {
			return $store[ (string) $var ];
		}

		return $default;
	}
}

if ( ! function_exists( 'status_header' ) ) {
	/**
	 * @param int $code HTTP status.
	 */
	function status_header( $code ): void {
		$GLOBALS['handl_aicac_test_status_header'] = (int) $code;
	}
}

if ( ! function_exists( 'flush_rewrite_rules' ) ) {
	/**
	 * @param bool $hard Hard flush.
	 */
	function flush_rewrite_rules( $hard = true ): void {
		$GLOBALS['handl_aicac_test_flush_rewrite'] = (bool) $hard;
	}
}

if ( ! function_exists( 'register_rest_route' ) ) {
	/**
	 * @param string              $namespace Namespace.
	 * @param string              $route     Route.
	 * @param array<string,mixed> $args      Args.
	 */
	function register_rest_route( $namespace, $route, $args = array() ): bool {
		if ( ! isset( $GLOBALS['handl_aicac_test_rest_routes'] ) || ! is_array( $GLOBALS['handl_aicac_test_rest_routes'] ) ) {
			$GLOBALS['handl_aicac_test_rest_routes'] = array();
		}
		$GLOBALS['handl_aicac_test_rest_routes'][] = array(
			'namespace' => (string) $namespace,
			'route'     => (string) $route,
			'args'      => $args,
		);
		return true;
	}
}

if ( ! function_exists( '__return_true' ) ) {
	function __return_true() {
		return true;
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	/**
	 * @param string $path Path.
	 */
	function admin_url( $path = '' ): string {
		return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'add_query_arg' ) ) {
	/**
	 * Minimal add_query_arg stand-in for unit tests (uses http_build_query).
	 *
	 * @param array<string,mixed>|string $key
	 * @param mixed                      $value
	 * @param string|null                $url
	 */
	function add_query_arg( $key, $value = null, $url = null ): string {
		if ( is_array( $key ) ) {
			$params = $key;
			$url    = is_string( $value ) ? $value : (string) $url;
		} else {
			$params = array( (string) $key => $value );
			$url    = (string) $url;
		}
		if ( '' === $url ) {
			$url = 'https://example.test/wp-admin/options-general.php';
		}
		$sep = false !== strpos( $url, '?' ) ? '&' : '?';
		return $url . $sep . http_build_query( $params );
	}
}

if ( ! function_exists( 'get_option' ) ) {
	/**
	 * @param string $key Option key.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	function get_option( $key, $default = false ) {
		$store = $GLOBALS['handl_aicac_test_options'] ?? array();
		if ( array_key_exists( (string) $key, $store ) ) {
			return $store[ (string) $key ];
		}
		if ( 'admin_email' === $key ) {
			return 'admin@example.com';
		}
		return $default;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	/**
	 * @param string $key Option key.
	 * @param mixed  $value Value.
	 */
	function update_option( $key, $value, $autoload = null ): bool {
		unset( $autoload );
		if ( ! isset( $GLOBALS['handl_aicac_test_options'] ) || ! is_array( $GLOBALS['handl_aicac_test_options'] ) ) {
			$GLOBALS['handl_aicac_test_options'] = array();
		}
		$GLOBALS['handl_aicac_test_options'][ (string) $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	/**
	 * @param string $key Option key.
	 */
	function delete_option( $key ): bool {
		if ( isset( $GLOBALS['handl_aicac_test_options'] ) && is_array( $GLOBALS['handl_aicac_test_options'] ) ) {
			unset( $GLOBALS['handl_aicac_test_options'][ (string) $key ] );
		}
		return true;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	/**
	 * Capture hooks for Network_Admin init tests.
	 *
	 * @param string   $hook          Hook name.
	 * @param callable $callback      Callback.
	 * @param int      $priority      Priority.
	 * @param int      $accepted_args Accepted args.
	 */
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): bool {
		unset( $callback, $priority, $accepted_args );
		if ( ! isset( $GLOBALS['handl_aicac_test_added_actions'] ) || ! is_array( $GLOBALS['handl_aicac_test_added_actions'] ) ) {
			$GLOBALS['handl_aicac_test_added_actions'] = array();
		}
		$GLOBALS['handl_aicac_test_added_actions'][] = (string) $hook;
		return true;
	}
}

if ( ! function_exists( 'translate_user_role' ) ) {
	/**
	 * @param string $name Role display name.
	 */
	function translate_user_role( $name ): string {
		return (string) $name;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	/**
	 * Capability stub for REST / auditor permission tests.
	 *
	 * @param string $capability Capability slug.
	 */
	function current_user_can( $capability ): bool {
		if ( isset( $GLOBALS['handl_aicac_test_caps'] ) && is_array( $GLOBALS['handl_aicac_test_caps'] ) ) {
			$map = $GLOBALS['handl_aicac_test_caps'];
			$key = (string) $capability;
			if ( array_key_exists( $key, $map ) ) {
				return (bool) $map[ $key ];
			}
			return false;
		}
		if ( array_key_exists( 'handl_aicac_test_current_user_can', $GLOBALS ) ) {
			return (bool) $GLOBALS['handl_aicac_test_current_user_can'];
		}
		return true;
	}
}



if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		$store = $GLOBALS['handl_aicac_test_transients'] ?? array();
		return array_key_exists( (string) $key, $store ) ? $store[ (string) $key ] : false;
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $expiration = 0 ): bool {
		unset( $expiration );
		if ( ! isset( $GLOBALS['handl_aicac_test_transients'] ) || ! is_array( $GLOBALS['handl_aicac_test_transients'] ) ) {
			$GLOBALS['handl_aicac_test_transients'] = array();
		}
		$GLOBALS['handl_aicac_test_transients'][ (string) $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $key ): bool {
		if ( isset( $GLOBALS['handl_aicac_test_transients'] ) && is_array( $GLOBALS['handl_aicac_test_transients'] ) ) {
			unset( $GLOBALS['handl_aicac_test_transients'][ (string) $key ] );
		}
		return true;
	}
}

if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( $number, $decimals = 0 ) {
		return number_format( (float) $number, (int) $decimals, '.', ',' );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ): string {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ): string {
		unset( $domain );
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! defined( 'WEEK_IN_SECONDS' ) ) {
	define( 'WEEK_IN_SECONDS', 604800 );
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	/**
	 * @param string $hook Hook.
	 * @param array  $args Args.
	 * @return int|false
	 */
	function wp_next_scheduled( $hook, $args = array() ) {
		unset( $args );
		$cron = $GLOBALS['handl_aicac_test_cron'] ?? array();
		return isset( $cron[ (string) $hook ] ) ? (int) $cron[ (string) $hook ] : false;
	}
}

if ( ! function_exists( 'wp_schedule_event' ) ) {
	/**
	 * @param int    $timestamp Timestamp.
	 * @param string $recurrence Recurrence.
	 * @param string $hook Hook.
	 * @param array  $args Args.
	 */
	function wp_schedule_event( $timestamp, $recurrence, $hook, $args = array() ): bool {
		unset( $recurrence, $args );
		if ( ! isset( $GLOBALS['handl_aicac_test_cron'] ) || ! is_array( $GLOBALS['handl_aicac_test_cron'] ) ) {
			$GLOBALS['handl_aicac_test_cron'] = array();
		}
		$GLOBALS['handl_aicac_test_cron'][ (string) $hook ] = (int) $timestamp;
		return true;
	}
}

if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	/**
	 * @param int    $timestamp Timestamp.
	 * @param string $hook Hook.
	 * @param array  $args Args.
	 */
	function wp_schedule_single_event( $timestamp, $hook, $args = array() ): bool {
		unset( $args );
		if ( ! isset( $GLOBALS['handl_aicac_test_cron'] ) || ! is_array( $GLOBALS['handl_aicac_test_cron'] ) ) {
			$GLOBALS['handl_aicac_test_cron'] = array();
		}
		$GLOBALS['handl_aicac_test_cron'][ (string) $hook ] = (int) $timestamp;
		return true;
	}
}

if ( ! function_exists( 'wp_unschedule_event' ) ) {
	/**
	 * @param int    $timestamp Timestamp.
	 * @param string $hook Hook.
	 * @param array  $args Args.
	 */
	function wp_unschedule_event( $timestamp, $hook, $args = array() ): bool {
		unset( $timestamp, $args );
		if ( isset( $GLOBALS['handl_aicac_test_cron'][ (string) $hook ] ) ) {
			unset( $GLOBALS['handl_aicac_test_cron'][ (string) $hook ] );
		}
		return true;
	}
}

if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook, $args = array() ) {
		unset( $args );
		if ( isset( $GLOBALS['handl_aicac_test_cron'][ (string) $hook ] ) ) {
			unset( $GLOBALS['handl_aicac_test_cron'][ (string) $hook ] );
		}
		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	/**
	 * Minimal stand-in so mu-stub templates can load in unit tests.
	 *
	 * @param string   $hook
	 * @param callable $callback
	 * @param int      $priority
	 * @param int      $accepted_args
	 */
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ): bool {
		unset( $callback, $priority, $accepted_args );
		if ( ! isset( $GLOBALS['handl_aicac_test_added_filters'] ) || ! is_array( $GLOBALS['handl_aicac_test_added_filters'] ) ) {
			$GLOBALS['handl_aicac_test_added_filters'] = array();
		}
		$GLOBALS['handl_aicac_test_added_filters'][] = (string) $hook;
		return true;
	}
}

if ( ! function_exists( 'add_shortcode' ) ) {
	/**
	 * @param string   $tag      Shortcode tag.
	 * @param callable $callback Render callback.
	 */
	function add_shortcode( $tag, $callback ): void {
		unset( $callback );
		if ( ! isset( $GLOBALS['handl_aicac_test_shortcodes'] ) || ! is_array( $GLOBALS['handl_aicac_test_shortcodes'] ) ) {
			$GLOBALS['handl_aicac_test_shortcodes'] = array();
		}
		$GLOBALS['handl_aicac_test_shortcodes'][] = (string) $tag;
	}
}

if ( ! function_exists( 'register_block_type' ) ) {
	/**
	 * @param string              $name Block name.
	 * @param array<string,mixed> $args Args.
	 */
	function register_block_type( $name, $args = array() ): void {
		unset( $args );
		if ( ! isset( $GLOBALS['handl_aicac_test_blocks'] ) || ! is_array( $GLOBALS['handl_aicac_test_blocks'] ) ) {
			$GLOBALS['handl_aicac_test_blocks'] = array();
		}
		$GLOBALS['handl_aicac_test_blocks'][] = (string) $name;
	}
}

if ( ! function_exists( 'is_privacy_policy' ) ) {
	function is_privacy_policy(): bool {
		return ! empty( $GLOBALS['handl_aicac_test_is_privacy_policy'] );
	}
}

if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
	/**
	 * @param string $plugin_name Plugin name.
	 * @param string $content     Suggested text.
	 */
	function wp_add_privacy_policy_content( $plugin_name, $content ): void {
		$GLOBALS['handl_aicac_test_privacy_guide'][] = array(
			'plugin'  => (string) $plugin_name,
			'content' => (string) $content,
		);
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * @param string $hook Hook name.
	 * @param mixed  $value Value.
	 * @return mixed
	 */
	function apply_filters( $hook, $value ) {
		$args = func_get_args();
		if ( isset( $GLOBALS['handl_aicac_test_filters'][ (string) $args[0] ] ) && is_callable( $GLOBALS['handl_aicac_test_filters'][ (string) $args[0] ] ) ) {
			return call_user_func_array( $GLOBALS['handl_aicac_test_filters'][ (string) $args[0] ], array_slice( $args, 1 ) );
		}
		return $value;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	/**
	 * @param string $hook Hook name.
	 * @param mixed  ...$args Hook args.
	 */
	function do_action( $hook, ...$args ): void {
		$map = $GLOBALS['handl_aicac_test_do_actions'] ?? array();
		$key = (string) $hook;
		if ( isset( $map[ $key ] ) && is_callable( $map[ $key ] ) ) {
			call_user_func_array( $map[ $key ], $args );
		}
	}
}

if ( ! function_exists( 'wp_mail' ) ) {
	/**
	 * @param string|list<string> $to Recipients.
	 * @param string              $subject Subject.
	 * @param string              $message Body.
	 */
	function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ): bool {
		if ( isset( $GLOBALS['handl_aicac_wp_mail'] ) && is_callable( $GLOBALS['handl_aicac_wp_mail'] ) ) {
			$cb = new \ReflectionFunction( \Closure::fromCallable( $GLOBALS['handl_aicac_wp_mail'] ) );
			$n  = $cb->getNumberOfParameters();
			if ( $n >= 5 ) {
				return (bool) call_user_func( $GLOBALS['handl_aicac_wp_mail'], $to, $subject, $message, $headers, $attachments );
			}
			unset( $headers, $attachments );
			return (bool) call_user_func( $GLOBALS['handl_aicac_wp_mail'], $to, $subject, $message );
		}
		unset( $headers, $attachments );
		return true;
	}
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	/**
	 * @param string $hook Hook.
	 * @return int|false
	 */
	function wp_next_scheduled( $hook ) {
		$cron = $GLOBALS['handl_aicac_test_cron'] ?? array();
		return isset( $cron[ (string) $hook ] ) ? (int) $cron[ (string) $hook ] : false;
	}
}

if ( ! function_exists( 'wp_schedule_event' ) ) {
	/**
	 * @param int    $timestamp Timestamp.
	 * @param string $recurrence Recurrence.
	 * @param string $hook Hook.
	 */
	function wp_schedule_event( $timestamp, $recurrence, $hook ): bool {
		unset( $recurrence );
		if ( ! isset( $GLOBALS['handl_aicac_test_cron'] ) || ! is_array( $GLOBALS['handl_aicac_test_cron'] ) ) {
			$GLOBALS['handl_aicac_test_cron'] = array();
		}
		$GLOBALS['handl_aicac_test_cron'][ (string) $hook ] = (int) $timestamp;
		return true;
	}
}

if ( ! function_exists( 'wp_unschedule_event' ) ) {
	/**
	 * @param int    $timestamp Timestamp.
	 * @param string $hook Hook.
	 */
	function wp_unschedule_event( $timestamp, $hook ): bool {
		unset( $timestamp );
		if ( isset( $GLOBALS['handl_aicac_test_cron'][ (string) $hook ] ) ) {
			unset( $GLOBALS['handl_aicac_test_cron'][ (string) $hook ] );
		}
		return true;
	}
}

if ( ! function_exists( 'wp_supports_ai' ) ) {
	/**
	 * Stub: default true; tests may set $GLOBALS['handl_aicac_wp_supports_ai'] = false.
	 */
	function wp_supports_ai(): bool {
		if ( array_key_exists( 'handl_aicac_wp_supports_ai', $GLOBALS ) ) {
			return (bool) $GLOBALS['handl_aicac_wp_supports_ai'];
		}
		return true;
	}
}

if ( ! function_exists( 'wp_remote_post' ) ) {
	/**
	 * @param string               $url URL.
	 * @param array<string,mixed>  $args Args.
	 * @return array|WP_Error
	 */
	function wp_remote_post( $url, $args = array() ) {
		if ( isset( $GLOBALS['handl_aicac_wp_remote_post'] ) && is_callable( $GLOBALS['handl_aicac_wp_remote_post'] ) ) {
			return call_user_func( $GLOBALS['handl_aicac_wp_remote_post'], (string) $url, (array) $args );
		}
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => 'ok',
		);
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	/**
	 * @param mixed $thing Value.
	 */
	function is_wp_error( $thing ): bool {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	/**
	 * @param array|WP_Error $response Response.
	 */
	function wp_remote_retrieve_response_code( $response ): int {
		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			return 0;
		}
		return isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
	}
}

require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-clock.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-operations.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cost.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cost-receipt.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-model-force.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-spend-threshold.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-budget.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-rate-cap.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-soft-deny.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-carpool.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-seatbelt.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-forecast.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-governance-coverage.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-usage-trends.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-daily-trends.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-provider-map.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-log-storage.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-log-retention.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-anomaly.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-latency.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-waiting-room.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-drift.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-went-ai.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-retry-storm.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-incident.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-siem.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-analytics.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-email-template.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-alert-health.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-webhook-delivery-log.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-alerts.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-alert-routing.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-alert-snooze.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-inbox-actions.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-access-request.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-weekly-report.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-monthly-report.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-governance-digest.php';

if ( ! defined( 'HANDL_AICAC_FILE' ) ) {
	define( 'HANDL_AICAC_FILE', HANDL_AICAC_DIR . '/handl-ai-connector-access-control.php' );
}
if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
	define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/handl-aicac-plugins' );
}
if ( ! function_exists( 'wp_normalize_path' ) ) {
	/**
	 * @param string $path Path.
	 */
	function wp_normalize_path( $path ): string {
		$path = str_replace( '\\', '/', (string) $path );
		$path = preg_replace( '|/+|', '/', $path ) ?? $path;
		return $path;
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int {
		return isset( $GLOBALS['handl_aicac_test_user_id'] ) ? (int) $GLOBALS['handl_aicac_test_user_id'] : 0;
	}
}
if ( ! function_exists( 'get_userdata' ) ) {
	/**
	 * @param int $user_id User id.
	 * @return object|false
	 */
	function get_userdata( $user_id ) {
		$uid = (int) $user_id;
		$store = $GLOBALS['handl_aicac_test_users'] ?? array();
		if ( $uid <= 0 || ! isset( $store[ $uid ] ) || ! is_array( $store[ $uid ] ) ) {
			return false;
		}
		return (object) $store[ $uid ];
	}
}
if ( ! function_exists( 'get_user_by' ) ) {
	/**
	 * @param string     $field id|ID|slug|email|login.
	 * @param string|int $value Lookup value.
	 * @return object|false
	 */
	function get_user_by( $field, $value ) {
		$store = $GLOBALS['handl_aicac_test_users'] ?? array();
		$field = (string) $field;
		foreach ( $store as $uid => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$obj = (object) array_merge( $row, array( 'ID' => (int) $uid ) );
			if ( ( 'id' === $field || 'ID' === $field ) && (int) $uid === (int) $value ) {
				return $obj;
			}
			if ( 'email' === $field && isset( $row['user_email'] ) && strtolower( (string) $row['user_email'] ) === strtolower( (string) $value ) ) {
				return $obj;
			}
			if ( 'login' === $field && isset( $row['user_login'] ) && (string) $row['user_login'] === (string) $value ) {
				return $obj;
			}
			if ( 'slug' === $field && isset( $row['user_nicename'] ) && (string) $row['user_nicename'] === (string) $value ) {
				return $obj;
			}
		}
		return false;
	}
}
if ( ! function_exists( 'get_user_meta' ) ) {
	/**
	 * @param int    $user_id User id.
	 * @param string $key     Meta key.
	 * @param bool   $single  Single.
	 * @return mixed
	 */
	function get_user_meta( $user_id, $key = '', $single = false ) {
		$store = $GLOBALS['handl_aicac_test_user_meta'] ?? array();
		$uid   = (string) (int) $user_id;
		$k     = (string) $key;
		if ( ! isset( $store[ $uid ] ) || ! is_array( $store[ $uid ] ) || ! array_key_exists( $k, $store[ $uid ] ) ) {
			return $single ? '' : array();
		}
		return $single ? $store[ $uid ][ $k ] : array( $store[ $uid ][ $k ] );
	}
}
if ( ! function_exists( 'update_user_meta' ) ) {
	/**
	 * @param int    $user_id User id.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Value.
	 */
	function update_user_meta( $user_id, $key, $value, $prev = '' ): bool {
		unset( $prev );
		if ( ! isset( $GLOBALS['handl_aicac_test_user_meta'] ) || ! is_array( $GLOBALS['handl_aicac_test_user_meta'] ) ) {
			$GLOBALS['handl_aicac_test_user_meta'] = array();
		}
		$uid = (string) (int) $user_id;
		if ( ! isset( $GLOBALS['handl_aicac_test_user_meta'][ $uid ] ) || ! is_array( $GLOBALS['handl_aicac_test_user_meta'][ $uid ] ) ) {
			$GLOBALS['handl_aicac_test_user_meta'][ $uid ] = array();
		}
		$GLOBALS['handl_aicac_test_user_meta'][ $uid ][ (string) $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_user_meta' ) ) {
	function delete_user_meta( $user_id, $key, $meta_value = '' ): bool {
		unset( $meta_value );
		$uid = (string) (int) $user_id;
		$k   = (string) $key;
		if ( isset( $GLOBALS['handl_aicac_test_user_meta'][ $uid ] ) && is_array( $GLOBALS['handl_aicac_test_user_meta'][ $uid ] ) ) {
			unset( $GLOBALS['handl_aicac_test_user_meta'][ $uid ][ $k ] );
		}
		return true;
	}
}
if ( ! function_exists( 'get_post_meta' ) ) {
	/**
	 * @param int    $post_id Post id.
	 * @param string $key     Meta key.
	 * @param bool   $single  Single.
	 * @return mixed
	 */
	function get_post_meta( $post_id, $key = '', $single = false ) {
		$store = $GLOBALS['handl_aicac_test_post_meta'] ?? array();
		$pid   = (string) (int) $post_id;
		$k     = (string) $key;
		if ( ! isset( $store[ $pid ] ) || ! is_array( $store[ $pid ] ) || ! array_key_exists( $k, $store[ $pid ] ) ) {
			return $single ? '' : array();
		}
		return $single ? $store[ $pid ][ $k ] : array( $store[ $pid ][ $k ] );
	}
}
if ( ! function_exists( 'update_post_meta' ) ) {
	/**
	 * @param int    $post_id Post id.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Value.
	 */
	function update_post_meta( $post_id, $key, $value, $prev = '' ): bool {
		unset( $prev );
		if ( ! isset( $GLOBALS['handl_aicac_test_post_meta'] ) || ! is_array( $GLOBALS['handl_aicac_test_post_meta'] ) ) {
			$GLOBALS['handl_aicac_test_post_meta'] = array();
		}
		$pid = (string) (int) $post_id;
		if ( ! isset( $GLOBALS['handl_aicac_test_post_meta'][ $pid ] ) || ! is_array( $GLOBALS['handl_aicac_test_post_meta'][ $pid ] ) ) {
			$GLOBALS['handl_aicac_test_post_meta'][ $pid ] = array();
		}
		$GLOBALS['handl_aicac_test_post_meta'][ $pid ][ (string) $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( $post_id, $key, $meta_value = '' ): bool {
		unset( $meta_value );
		$pid = (string) (int) $post_id;
		$k   = (string) $key;
		if ( isset( $GLOBALS['handl_aicac_test_post_meta'][ $pid ] ) && is_array( $GLOBALS['handl_aicac_test_post_meta'][ $pid ] ) ) {
			unset( $GLOBALS['handl_aicac_test_post_meta'][ $pid ][ $k ] );
		}
		return true;
	}
}
if ( ! function_exists( 'get_plugins' ) ) {
	/**
	 * @return array<string,array<string,mixed>>
	 */
	function get_plugins(): array {
		if ( isset( $GLOBALS['handl_aicac_test_plugins'] ) && is_array( $GLOBALS['handl_aicac_test_plugins'] ) ) {
			return $GLOBALS['handl_aicac_test_plugins'];
		}
		return array();
	}
}

if ( ! function_exists( 'wp_get_themes' ) ) {
	/**
	 * @return array<string,mixed>
	 */
	function wp_get_themes(): array {
		if ( isset( $GLOBALS['handl_aicac_test_themes'] ) && is_array( $GLOBALS['handl_aicac_test_themes'] ) ) {
			return $GLOBALS['handl_aicac_test_themes'];
		}
		return array();
	}
}

if ( ! function_exists( 'get_theme_root' ) ) {
	function get_theme_root(): string {
		if ( isset( $GLOBALS['handl_aicac_test_theme_root'] ) && is_string( $GLOBALS['handl_aicac_test_theme_root'] ) && '' !== $GLOBALS['handl_aicac_test_theme_root'] ) {
			return $GLOBALS['handl_aicac_test_theme_root'];
		}
		return sys_get_temp_dir() . '/handl-aicac-themes';
	}
}

if ( ! function_exists( 'wp_nonce_field' ) ) {
	/**
	 * @param mixed $action Action.
	 * @param string $name Field name.
	 * @param bool $referer Referer.
	 * @param bool $echo Echo.
	 */
	function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $echo = true ) {
		unset( $action, $referer );
		$html = '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="testnonce" />';
		if ( $echo ) {
			echo $html;
		}
		return $html;
	}
}

if ( ! function_exists( 'submit_button' ) ) {
	/**
	 * @param string $text Text.
	 * @param string $type Type.
	 * @param string $name Name.
	 * @param bool   $wrap Wrap.
	 * @param mixed  $other Other.
	 */
	function submit_button( $text = '', $type = 'primary', $name = 'submit', $wrap = true, $other = array() ) {
		unset( $type, $wrap, $other );
		echo '<input type="submit" name="' . esc_attr( (string) $name ) . '" class="button" value="' . esc_attr( (string) $text ) . '" />';
	}
}

if ( ! function_exists( 'check_admin_referer' ) ) {
	/**
	 * @param string $action Action.
	 * @param string $query_arg Query arg.
	 */
	function check_admin_referer( $action = -1, $query_arg = '_wpnonce' ): bool {
		unset( $action, $query_arg );
		return true;
	}
}

if ( ! function_exists( 'wp_salt' ) ) {
	/**
	 * @param string $scheme Scheme.
	 */
	function wp_salt( $scheme = 'auth' ): string {
		return 'handl-aicac-test-salt-' . (string) $scheme;
	}
}

if ( ! function_exists( 'wp_generate_password' ) ) {
	/**
	 * @param int  $length Length.
	 * @param bool $special_chars Special.
	 * @param bool $extra_special_chars Extra.
	 */
	function wp_generate_password( $length = 12, $special_chars = true, $extra_special_chars = false ): string {
		unset( $special_chars, $extra_special_chars );
		$length = max( 1, (int) $length );
		return substr( bin2hex( random_bytes( (int) ceil( $length / 2 ) ) ), 0, $length );
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	/**
	 * @param string $action Action.
	 */
	function wp_create_nonce( $action = -1 ): string {
		return 'test-nonce-' . md5( (string) $action );
	}
}

if ( ! function_exists( 'wp_verify_nonce' ) ) {
	/**
	 * @param string $nonce Nonce.
	 * @param string $action Action.
	 */
	function wp_verify_nonce( $nonce, $action = -1 ) {
		unset( $nonce, $action );
		return 1;
	}
}

if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in(): bool {
		return get_current_user_id() > 0;
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	/**
	 * @param mixed $value Value.
	 * @return mixed
	 */
	function wp_unslash( $value ) {
		return $value;
	}
}

require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-attribution.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-prompt-snapshot.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-shadow-ai.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-canary.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-keyscan.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-temp-allow.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-rule-notes.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-review-due.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-version-watch.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-dead-rules.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-new-plugin.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-quiet-hours.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-break-glass.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-freeze.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-pii-warn.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-mcp-gate.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-residency.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-policy.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-selftest.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-policy-simulator.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-policy-checks.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-onboarding.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-checklist.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-whats-new.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-leads.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-policy-transfer.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-switch-import.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-presets.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-policy-packs.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-policy-backup.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-policy-snapshots.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-audit-export.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-audit-evidence.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-plugin-profile.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-plugin-chips.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-graduate.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-differentiator-messaging.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-pager.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-settings-search.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-caps.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-halt.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-plugin.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-admin.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-network-admin.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-site-health.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-tamper.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-mu-guard.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-rest.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-share.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-dashboard-widget.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-adminbar.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-disclosure.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-badge.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-ai-json.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-llms-txt.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-user-quota.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-privacy-hooks.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-preflight-scan.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-chat-notify.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-threat-feed.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-rates-feed.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-demo-mode.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-why.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-first-deny.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-review-nudge.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-rescan-schedule.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-exit-interview.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-request-chat.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-outcome-replay.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-save-guard.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-offboard.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-dormant.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-provision.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-chargeback.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-recert.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-key-custody.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-my-ai.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-touched.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-aup.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-embargo.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-visitor.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-register.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-rollback.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-model-eol.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-spot-check.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-legal-hold.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-volume.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-carbon.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-train-exposure.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-ai-act.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-concentration.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-friction.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-drill.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-key-age.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-footprint.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-unattended.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-crosscheck.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-limbo.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-reconcile.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cron-pulse.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-sundial.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-witness.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-gatekeeper.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-doppelganger.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-tombstone.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-postcard.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-env-policy.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-coach.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-welcome-back.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-botwatch.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-dividend.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-coldcase.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-manners.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-dejavu.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-fineprint.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-stowaway.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-handshake.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-wallflower.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-chatterbox.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-rescan.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-threat-feed.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-user-quota.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-circuit-breaker.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-noise.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-succession.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-sleepwalker.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-dossier.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-chameleon.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-weather.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-rush-hour.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-snowflake.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-rate-shock.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-deputy.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-relic.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-deny-receipt.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-roommates.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-luggage.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-neighbors.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-understudy.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-taint.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-lookback.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-litmus.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-foyer.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-tripwire.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-optout.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-quarantine.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-phrasebook.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-prompter.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-toolbelt.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-prehistory.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-signpost.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-front-door.php';
require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-vault.php';
require_once __DIR__ . '/stubs/namespace-filter-input.php';
