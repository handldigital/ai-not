<?php
/**
 * AICAC-FRONT-DOOR (#532): after Activate, show where the plugin is.
 *
 * One Plugins-row link, and one redirect after a single manual wp-admin
 * activation. Reuses the existing Settings label. README-FREE.
 *
 * @package HandL_AICAC
 */

namespace HandL\AICAC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugins-row link and one-shot activation redirect.
 */
final class Front_Door {

	public const OPTION_KEY = 'handl_aicac_front_door';

	public const LINK_KEY = 'handl-aicac-front-door';

	/**
	 * Existing label. Do not invent a new string for this link.
	 */
	public const LINK_LABEL = 'Settings';

	public const TTL = 3600;

	/** @var bool */
	private static $booted = false;

	/** @var string */
	private static $last_redirect = '';

	public static function init(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		add_action( 'admin_init', array( self::class, 'maybe_redirect' ), 1 );
		$file = self::plugin_basename();
		add_filter( 'plugin_action_links_' . $file, array( self::class, 'filter_action_links' ) );
		add_filter( 'network_admin_plugin_action_links_' . $file, array( self::class, 'filter_action_links' ) );
	}

	/**
	 * Activation-hook entry. Arms a one-shot redirect only for a single
	 * manual wp-admin activation, including Add New's AJAX action
	 * activate-plugin. The AJAX response itself never redirects. Never arms
	 * on bulk, network, CLI, REST, cron, or any other AJAX action.
	 */
	public static function on_activate(): void {
		if ( ! self::activation_should_arm() ) {
			return;
		}
		$uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		update_option(
			self::OPTION_KEY,
			array(
				'user' => $uid,
				'at'   => self::now(),
			),
			false
		);
	}

	/**
	 * @param array<string, string> $links
	 * @return array<string, string>
	 */
	public static function filter_action_links( array $links ): array {
		unset( $links[ self::LINK_KEY ] );
		if ( ! self::user_can_open() ) {
			return $links;
		}
		$link = '<a href="' . esc_url( self::destination_url() ) . '">' . esc_html__( 'Settings', 'handl-ai-connector-access-control' ) . '</a>';

		return array( self::LINK_KEY => $link ) + $links;
	}

	/**
	 * Consume the flag on the next real admin page and redirect once.
	 */
	public static function maybe_redirect(): void {
		if ( ! self::is_armed() ) {
			return;
		}
		if ( ! self::is_followup_admin_page() ) {
			return;
		}
		if ( self::flag_expired() ) {
			self::disarm();
			return;
		}

		$owner = self::armed_user_id();
		$current = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $owner > 0 && $current !== $owner ) {
			return;
		}

		self::disarm();

		if ( self::is_bulk_or_network() || ! self::user_can_open() ) {
			return;
		}

		self::send( self::destination_url() );
	}

	public static function destination_url(): string {
		$args = array();
		if ( self::setup_unfinished() ) {
			$args['handl_aicac_onboard'] = '1';
		}
		if ( class_exists( Admin::class ) && method_exists( Admin::class, 'screen_url' ) ) {
			return Admin::screen_url( 'dashboard', $args );
		}
		$url = function_exists( 'admin_url' ) ? admin_url( 'admin.php' ) : '';
		$query = array_merge( array( 'page' => 'handl-aicac' ), $args );
		if ( function_exists( 'add_query_arg' ) ) {
			return add_query_arg( $query, $url );
		}
		return $url;
	}

	public static function setup_unfinished(): bool {
		if ( ! class_exists( Onboarding::class ) ) {
			return false;
		}
		$state = Onboarding::get_state();
		if ( empty( $state['eligible'] ) ) {
			return false;
		}

		return Onboarding::STATUS_COMPLETE !== (string) ( $state['status'] ?? '' );
	}

	public static function user_can_open(): bool {
		if ( ! function_exists( 'current_user_can' ) ) {
			return false;
		}
		$cap = class_exists( Caps::class ) ? Caps::VIEW : 'manage_options';

		return current_user_can( $cap );
	}

	public static function plugin_basename(): string {
		if ( function_exists( 'plugin_basename' ) && defined( 'HANDL_AICAC_FILE' ) ) {
			return plugin_basename( HANDL_AICAC_FILE );
		}
		$file = defined( 'HANDL_AICAC_FILE' ) ? str_replace( '\\', '/', HANDL_AICAC_FILE ) : '';
		$marker = '/plugins/';
		$pos = strpos( $file, $marker );
		if ( false !== $pos ) {
			return substr( $file, $pos + strlen( $marker ) );
		}

		return 'handl-ai-connector-access-control/handl-ai-connector-access-control.php';
	}

	public static function last_redirect(): string {
		return self::$last_redirect;
	}

	public static function reset_for_tests(): void {
		self::$booted = false;
		self::$last_redirect = '';
		delete_option( self::OPTION_KEY );
	}

	private static function activation_should_arm(): bool {
		if ( self::is_cli() || self::is_rest() || self::is_cron() ) {
			return false;
		}
		if ( self::is_bulk_or_network() ) {
			return false;
		}
		if ( self::is_ajax() ) {
			return self::is_ajax_activate_plugin();
		}

		return true;
	}

	/**
	 * Add New → Activate posts action=activate-plugin to admin-ajax.php.
	 * That is the door most people use. Other AJAX stays excluded.
	 */
	private static function is_ajax_activate_plugin(): bool {
		if ( ! isset( $_REQUEST['action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return false;
		}
		$action = sanitize_key( wp_unslash( (string) $_REQUEST['action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		return 'activate-plugin' === $action;
	}

	private static function is_followup_admin_page(): bool {
		if ( self::is_cli() || self::is_ajax() || self::is_rest() || self::is_cron() ) {
			return false;
		}
		if ( array_key_exists( 'handl_aicac_test_is_admin', $GLOBALS ) ) {
			return (bool) $GLOBALS['handl_aicac_test_is_admin'];
		}

		return function_exists( 'is_admin' ) && is_admin();
	}

	private static function is_bulk_or_network(): bool {
		if ( self::is_network() ) {
			return true;
		}
		if ( isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return true;
		}
		foreach ( array( 'action', 'action2' ) as $key ) {
			if ( ! isset( $_REQUEST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				continue;
			}
			$action = sanitize_key( wp_unslash( (string) $_REQUEST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( 'activate-selected' === $action || 'activate-multi' === $action ) {
				return true;
			}
		}

		return false;
	}

	private static function is_armed(): bool {
		$raw = get_option( self::OPTION_KEY, null );

		return is_array( $raw );
	}

	private static function now(): int {
		if ( isset( $GLOBALS['handl_aicac_test_now'] ) ) {
			return (int) $GLOBALS['handl_aicac_test_now'];
		}
		if ( class_exists( Clock::class ) ) {
			return Clock::now();
		}

		return time();
	}

	private static function armed_at(): int {
		$raw = get_option( self::OPTION_KEY, null );
		if ( ! is_array( $raw ) ) {
			return 0;
		}

		return (int) ( $raw['at'] ?? 0 );
	}

	private static function flag_expired(): bool {
		$at = self::armed_at();
		if ( $at <= 0 ) {
			return true;
		}

		return ( self::now() - $at ) > self::TTL;
	}

	private static function armed_user_id(): int {
		$raw = get_option( self::OPTION_KEY, null );
		if ( ! is_array( $raw ) ) {
			return 0;
		}

		return (int) ( $raw['user'] ?? 0 );
	}

	private static function disarm(): void {
		delete_option( self::OPTION_KEY );
	}

	private static function send( string $url ): void {
		self::$last_redirect = $url;
		if ( function_exists( 'wp_safe_redirect' ) ) {
			wp_safe_redirect( $url );
			exit;
		}
	}

	private static function is_cli(): bool {
		if ( ! empty( $GLOBALS['handl_aicac_test_wp_cli'] ) ) {
			return true;
		}

		return defined( 'WP_CLI' ) && WP_CLI;
	}

	private static function is_ajax(): bool {
		if ( ! empty( $GLOBALS['handl_aicac_test_doing_ajax'] ) ) {
			return true;
		}
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return true;
		}

		return defined( 'DOING_AJAX' ) && DOING_AJAX;
	}

	private static function is_rest(): bool {
		if ( ! empty( $GLOBALS['handl_aicac_test_rest_request'] ) ) {
			return true;
		}

		return defined( 'REST_REQUEST' ) && REST_REQUEST;
	}

	private static function is_cron(): bool {
		if ( ! empty( $GLOBALS['handl_aicac_test_doing_cron'] ) ) {
			return true;
		}
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return true;
		}

		return defined( 'DOING_CRON' ) && DOING_CRON;
	}

	private static function is_network(): bool {
		if ( ! empty( $GLOBALS['handl_aicac_test_is_network_admin'] ) ) {
			return true;
		}
		if ( function_exists( 'is_network_admin' ) && is_network_admin() ) {
			return true;
		}

		return isset( $_REQUEST['networkwide'] ) && '' !== (string) wp_unslash( $_REQUEST['networkwide'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}
}

if ( ! class_exists( \PHPUnit\Framework\TestCase::class ) ) {
	Front_Door::init();
}
