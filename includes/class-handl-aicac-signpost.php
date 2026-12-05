<?php
/**
 * AICAC-SIGNPOST (#521): reply link census.
 *
 * Reads recognized AI provider replies for websites they point visitors to.
 * Report-only: never changes the reply, never changes Allow or Deny.
 * Off by default. First external websites for a plugin are the baseline
 * (no alert). A later new website alerts once, through the existing alert
 * paths, and respects snooze. The site's own hostname is counted separately
 * and never alerts. Stored rows are hostnames, counts, and timestamps only.
 *
 * @package HandL_AICAC
 */

namespace HandL\AICAC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reply-link census and one-time new-website alerts.
 */
class Signpost {

	public const SETTINGS_OPTION = 'handl_aicac_signpost';

	public const CENSUS_OPTION = 'handl_aicac_signpost_seen';

	public const PAGE_SLUG = 'handl-aicac-signpost';

	public const ACTION_SAVE = 'handl_aicac_signpost_save';

	public const ACTION_EXPECT = 'handl_aicac_signpost_expect';

	public const POST_PRESENT = 'handl_aicac_signpost_present';

	public const POST_ENABLED = 'handl_aicac_signpost_enabled';

	public const POST_PLUGIN = 'handl_aicac_signpost_plugin';

	public const POST_HOST = 'handl_aicac_signpost_host';

	public const ALERT_KIND = 'signpost';

	/** @var int|null */
	private static $test_now = null;

	/** @var string|null */
	private static $test_plugin = null;

	/** @var string|null URL already counted from http_api_debug this pair. */
	private static $paired_url = null;

	/** @var list<array{plugin:string,hostname:string,alerted:bool}> */
	private static $last_alerts = array();

	public static function init(): void {
		add_action( 'http_api_debug', array( self::class, 'on_http_api_debug' ), 10, 5 );
		add_filter( 'http_response', array( self::class, 'on_http_response' ), 10, 3 );
		add_action( 'admin_menu', array( self::class, 'register_menu' ), 20 );
		add_action( 'admin_post_' . self::ACTION_SAVE, array( self::class, 'handle_save' ) );
		add_action( 'admin_post_' . self::ACTION_EXPECT, array( self::class, 'handle_expect' ) );
	}

	public static function reset_for_tests(): void {
		self::$test_now     = null;
		self::$test_plugin  = null;
		self::$paired_url   = null;
		self::$last_alerts  = array();
		delete_option( self::SETTINGS_OPTION );
		delete_option( self::CENSUS_OPTION );
	}

	public static function set_test_now( ?int $now ): void {
		self::$test_now = $now;
	}

	public static function set_test_plugin( ?string $plugin ): void {
		self::$test_plugin = $plugin;
	}

	public static function now(): int {
		if ( null !== self::$test_now ) {
			return self::$test_now;
		}
		if ( class_exists( Clock::class, false ) ) {
			return Clock::now();
		}

		return time();
	}

	/**
	 * @return list<array{plugin:string,hostname:string,alerted:bool}>
	 */
	public static function last_alerts(): array {
		return self::$last_alerts;
	}

	/**
	 * @return array{enabled:bool}
	 */
	public static function defaults(): array {
		return array(
			'enabled' => false,
		);
	}

	/**
	 * @return array{enabled:bool}
	 */
	public static function get_settings(): array {
		return self::sanitize_settings( get_option( self::SETTINGS_OPTION, array() ) );
	}

	/**
	 * @param mixed $raw Raw settings.
	 * @return array{enabled:bool}
	 */
	public static function sanitize_settings( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return self::defaults();
		}

		return array(
			'enabled' => ! empty( $raw['enabled'] ),
		);
	}

	/**
	 * @param array<string,mixed> $settings Incoming.
	 */
	public static function save_settings( array $settings ): bool {
		$clean  = self::sanitize_settings( $settings );
		$before = self::get_settings();
		if ( $clean === $before ) {
			return false;
		}
		if ( $clean === self::defaults() ) {
			delete_option( self::SETTINGS_OPTION );

			return true;
		}
		update_option( self::SETTINGS_OPTION, $clean, false );

		return true;
	}

	public static function is_enabled(): bool {
		return ! empty( self::get_settings()['enabled'] );
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public static function get_census(): array {
		return self::sanitize_census( get_option( self::CENSUS_OPTION, array() ) );
	}

	/**
	 * @param array<string,mixed> $census Census.
	 */
	public static function save_census( array $census ): void {
		$clean = self::sanitize_census( $census );
		if ( array() === $clean ) {
			delete_option( self::CENSUS_OPTION );

			return;
		}
		update_option( self::CENSUS_OPTION, $clean, false );
	}

	/**
	 * @param mixed $raw Raw census.
	 * @return array<string,array<string,mixed>>
	 */
	public static function sanitize_census( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $plugin => $row ) {
			$plugin = self::sanitize_plugin( (string) $plugin );
			if ( '' === $plugin || ! is_array( $row ) ) {
				continue;
			}
			$clean = self::sanitize_plugin_row( $row );
			if ( array() === $clean['hosts'] && empty( $clean['your_site']['count'] ) && empty( $clean['baselined'] ) ) {
				continue;
			}
			$out[ $plugin ] = $clean;
		}
		ksort( $out );

		return $out;
	}

	/**
	 * @param array<string,mixed> $row Raw plugin row.
	 * @return array{baselined:bool,hosts:array<string,array{first_seen:int,last_seen:int,count:int,expected:bool}>,your_site:array{first_seen:int,last_seen:int,count:int}}
	 */
	public static function sanitize_plugin_row( array $row ): array {
		$hosts = array();
		$raw_hosts = isset( $row['hosts'] ) && is_array( $row['hosts'] ) ? $row['hosts'] : array();
		foreach ( $raw_hosts as $host => $meta ) {
			$host = self::sanitize_host( (string) $host );
			if ( '' === $host || ! is_array( $meta ) ) {
				continue;
			}
			$first = isset( $meta['first_seen'] ) ? (int) $meta['first_seen'] : 0;
			$last  = isset( $meta['last_seen'] ) ? (int) $meta['last_seen'] : $first;
			$count = isset( $meta['count'] ) ? (int) $meta['count'] : 0;
			if ( $count < 1 || $first < 1 ) {
				continue;
			}
			if ( $last < $first ) {
				$last = $first;
			}
			$hosts[ $host ] = array(
				'first_seen' => $first,
				'last_seen'  => $last,
				'count'      => $count,
				'expected'   => ! empty( $meta['expected'] ),
			);
		}
		ksort( $hosts );

		$your = isset( $row['your_site'] ) && is_array( $row['your_site'] ) ? $row['your_site'] : array();
		$your_count = isset( $your['count'] ) ? (int) $your['count'] : 0;
		$your_first = isset( $your['first_seen'] ) ? (int) $your['first_seen'] : 0;
		$your_last  = isset( $your['last_seen'] ) ? (int) $your['last_seen'] : $your_first;
		$your_site  = array(
			'first_seen' => $your_count > 0 ? $your_first : 0,
			'last_seen'  => $your_count > 0 ? max( $your_last, $your_first ) : 0,
			'count'      => max( 0, $your_count ),
		);

		return array(
			'baselined' => ! empty( $row['baselined'] ),
			'hosts'     => $hosts,
			'your_site' => $your_site,
		);
	}

	public static function sanitize_plugin( string $raw ): string {
		if ( class_exists( Plugin_Profile::class, false ) && method_exists( Plugin_Profile::class, 'sanitize_plugin' ) ) {
			return Plugin_Profile::sanitize_plugin( $raw );
		}
		$plugin = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $raw ) : trim( $raw );
		$plugin = str_replace( '\\', '/', $plugin );
		if ( '' === $plugin || false !== strpos( $plugin, '..' ) ) {
			return '';
		}

		return $plugin;
	}

	public static function sanitize_host( string $raw ): string {
		$host = strtolower( trim( $raw ) );
		$host = rtrim( $host, '.' );
		if ( '' === $host || false !== strpos( $host, '/' ) || false !== strpos( $host, '?' ) || false !== strpos( $host, ' ' ) || false !== strpos( $host, '@' ) ) {
			return '';
		}
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return $host;
		}
		if ( ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
			return '';
		}

		return $host;
	}

	/**
	 * @param mixed $response Response or WP_Error.
	 * @param mixed $context  Hook context.
	 * @param mixed $class    Transport class.
	 * @param mixed $args     Request args.
	 * @param mixed $url      Request URL.
	 */
	public static function on_http_api_debug( $response, $context, $class, $args, $url ): void {
		unset( $class, $args );
		if ( 'response' !== (string) $context ) {
			return;
		}
		$url = is_string( $url ) ? $url : '';
		self::consider( $response, $url );
		self::$paired_url = $url;
	}

	/**
	 * Always returns the response unchanged.
	 *
	 * @param mixed $response Response or WP_Error.
	 * @param mixed $args     Request args.
	 * @param mixed $url      Request URL.
	 * @return mixed
	 */
	public static function on_http_response( $response, $args, $url ) {
		unset( $args );
		$url = is_string( $url ) ? $url : '';
		if ( null !== self::$paired_url && self::$paired_url === $url ) {
			self::$paired_url = null;

			return $response;
		}
		self::consider( $response, $url );

		return $response;
	}

	/**
	 * @param mixed  $response Response.
	 * @param string $url      Request URL.
	 */
	public static function consider( $response, string $url ): void {
		if ( ! self::is_enabled() ) {
			return;
		}
		if ( null === self::match_provider( $url ) ) {
			return;
		}
		$text = self::reply_text( $response );
		if ( '' === $text ) {
			return;
		}
		$hosts = self::hostnames_from_text( $text );
		if ( array() === $hosts ) {
			return;
		}
		self::record( $hosts );
	}

	/**
	 * Assistant text from a recognized reply shape. Streamed or unparseable
	 * bodies return an empty string and are not an error.
	 *
	 * @param mixed $response Response or WP_Error.
	 */
	public static function reply_text( $response ): string {
		if ( is_wp_error( $response ) ) {
			return '';
		}
		$body = '';
		if ( is_array( $response ) ) {
			$body = $response['body'] ?? '';
		} elseif ( is_string( $response ) ) {
			$body = $response;
		}
		if ( is_array( $body ) ) {
			return self::extract_reply( $body );
		}
		if ( ! is_string( $body ) || '' === trim( $body ) ) {
			return '';
		}
		if ( self::is_stream_body( $body ) ) {
			return '';
		}
		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) ) {
			return '';
		}
		if ( self::is_stream_json( $decoded ) ) {
			return '';
		}

		return self::extract_reply( $decoded );
	}

	public static function is_stream_body( string $body ): bool {
		$trim = ltrim( $body );
		if ( 0 === strpos( $trim, 'data:' ) ) {
			return true;
		}

		return false !== strpos( $body, "\ndata:" );
	}

	/**
	 * @param array<string,mixed> $decoded Decoded JSON.
	 */
	public static function is_stream_json( array $decoded ): bool {
		if ( ! isset( $decoded['choices'] ) || ! is_array( $decoded['choices'] ) ) {
			return false;
		}
		foreach ( $decoded['choices'] as $choice ) {
			if ( is_array( $choice ) && isset( $choice['delta'] ) && ! isset( $choice['message'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string,mixed> $decoded Decoded provider JSON.
	 */
	public static function extract_reply( array $decoded ): string {
		$parts = array();
		if ( isset( $decoded['choices'] ) && is_array( $decoded['choices'] ) ) {
			foreach ( $decoded['choices'] as $choice ) {
				if ( ! is_array( $choice ) ) {
					continue;
				}
				$message = isset( $choice['message'] ) && is_array( $choice['message'] ) ? $choice['message'] : array();
				$parts[] = self::content_to_text( $message['content'] ?? null );
			}
		}
		if ( isset( $decoded['content'] ) && is_array( $decoded['content'] ) ) {
			foreach ( $decoded['content'] as $block ) {
				if ( is_array( $block ) && isset( $block['text'] ) && is_string( $block['text'] ) ) {
					$parts[] = $block['text'];
				}
			}
		}
		if ( isset( $decoded['candidates'] ) && is_array( $decoded['candidates'] ) ) {
			foreach ( $decoded['candidates'] as $candidate ) {
				if ( ! is_array( $candidate ) ) {
					continue;
				}
				$content = isset( $candidate['content'] ) && is_array( $candidate['content'] ) ? $candidate['content'] : array();
				$blocks  = isset( $content['parts'] ) && is_array( $content['parts'] ) ? $content['parts'] : array();
				foreach ( $blocks as $block ) {
					if ( is_array( $block ) && isset( $block['text'] ) && is_string( $block['text'] ) ) {
						$parts[] = $block['text'];
					}
				}
			}
		}
		$kept = array();
		foreach ( $parts as $part ) {
			if ( '' !== $part ) {
				$kept[] = $part;
			}
		}

		return implode( "\n", $kept );
	}

	/**
	 * @param mixed $content Provider content field.
	 */
	public static function content_to_text( $content ): string {
		if ( is_string( $content ) ) {
			return $content;
		}
		if ( ! is_array( $content ) ) {
			return '';
		}
		$parts = array();
		foreach ( $content as $block ) {
			if ( is_string( $block ) ) {
				$parts[] = $block;
				continue;
			}
			if ( is_array( $block ) && isset( $block['text'] ) && is_string( $block['text'] ) ) {
				$parts[] = $block['text'];
			}
		}

		return implode( "\n", $parts );
	}

	/**
	 * Unique http(s) hostnames in reply text. Paths and queries are discarded.
	 *
	 * @return list<string>
	 */
	public static function hostnames_from_text( string $text ): array {
		if ( '' === $text || ! preg_match_all( '#https?://[^\s<>"\'\]\)\}]+#i', $text, $matches ) ) {
			return array();
		}
		$hosts = array();
		foreach ( $matches[0] as $raw ) {
			$raw  = rtrim( (string) $raw, '.,;:!?' );
			$host = function_exists( 'wp_parse_url' ) ? wp_parse_url( $raw, PHP_URL_HOST ) : parse_url( $raw, PHP_URL_HOST );
			if ( ! is_string( $host ) ) {
				continue;
			}
			$host = self::sanitize_host( $host );
			if ( '' === $host ) {
				continue;
			}
			$hosts[ $host ] = true;
		}
		$list = array_keys( $hosts );
		sort( $list );

		return $list;
	}

	public static function site_host(): string {
		$url  = function_exists( 'home_url' ) ? (string) home_url( '/' ) : '';
		$host = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url, PHP_URL_HOST ) : parse_url( $url, PHP_URL_HOST );

		return is_string( $host ) ? self::sanitize_host( $host ) : '';
	}

	public static function normalize_host( string $host ): string {
		$host = self::sanitize_host( $host );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}

		return $host;
	}

	public static function is_own_host( string $host ): bool {
		$site = self::normalize_host( self::site_host() );
		if ( '' === $site ) {
			return false;
		}

		return self::normalize_host( $host ) === $site;
	}

	/**
	 * @return array{id:string,host:string}|null
	 */
	public static function match_provider( string $url ): ?array {
		if ( '' === $url ) {
			return null;
		}
		$host = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url, PHP_URL_HOST ) : parse_url( $url, PHP_URL_HOST );
		$host = is_string( $host ) ? strtolower( $host ) : '';
		if ( '' === $host ) {
			return null;
		}
		if ( ! class_exists( Provider_Map::class, false ) || ! method_exists( Provider_Map::class, 'endpoint_signatures' ) ) {
			return null;
		}
		foreach ( Provider_Map::endpoint_signatures() as $id => $sig ) {
			if ( ! is_array( $sig ) ) {
				continue;
			}
			$hosts = isset( $sig['hosts'] ) && is_array( $sig['hosts'] ) ? $sig['hosts'] : array();
			foreach ( $hosts as $sig_host ) {
				$sig_host = strtolower( trim( (string) $sig_host ) );
				if ( '' === $sig_host ) {
					continue;
				}
				$suffix = '.' . $sig_host;
				if ( $host === $sig_host || ( strlen( $host ) > strlen( $suffix ) && substr( $host, -strlen( $suffix ) ) === $suffix ) ) {
					return array(
						'id'   => (string) $id,
						'host' => $host,
					);
				}
			}
		}

		return null;
	}

	/**
	 * @param list<string> $hosts Hostnames from one reply.
	 */
	private static function record( array $hosts ): void {
		$plugin   = self::caller_plugin();
		$now      = self::now();
		$map      = self::get_census();
		$row      = isset( $map[ $plugin ] ) && is_array( $map[ $plugin ] ) ? $map[ $plugin ] : array();
		$external = array();
		$own      = false;
		foreach ( $hosts as $host ) {
			$host = self::sanitize_host( $host );
			if ( '' === $host ) {
				continue;
			}
			if ( self::is_own_host( $host ) ) {
				$own = true;
				continue;
			}
			$external[ $host ] = true;
		}
		if ( ! $own && array() === $external ) {
			return;
		}

		$your = isset( $row['your_site'] ) && is_array( $row['your_site'] ) ? $row['your_site'] : array();
		if ( $own ) {
			$your['count'] = (int) ( $your['count'] ?? 0 ) + 1;
			if ( empty( $your['first_seen'] ) ) {
				$your['first_seen'] = $now;
			}
			$your['last_seen'] = $now;
		}
		$row['your_site'] = $your;

		$host_map    = isset( $row['hosts'] ) && is_array( $row['hosts'] ) ? $row['hosts'] : array();
		$is_baseline = empty( $row['baselined'] ) && array() !== $external;
		$to_alert    = array();
		foreach ( array_keys( $external ) as $host ) {
			if ( isset( $host_map[ $host ] ) && is_array( $host_map[ $host ] ) ) {
				$host_map[ $host ]['count']     = (int) $host_map[ $host ]['count'] + 1;
				$host_map[ $host ]['last_seen'] = $now;
				continue;
			}
			$host_map[ $host ] = array(
				'first_seen' => $now,
				'last_seen'  => $now,
				'count'      => 1,
				'expected'   => $is_baseline,
			);
			if ( ! $is_baseline ) {
				$to_alert[] = $host;
			}
		}
		$row['hosts'] = $host_map;
		if ( $is_baseline ) {
			$row['baselined'] = true;
		}
		$map[ $plugin ] = $row;
		self::save_census( $map );

		foreach ( $to_alert as $host ) {
			$fired = self::maybe_alert( $plugin, $host, $now );
			self::$last_alerts[] = array(
				'plugin'   => $plugin,
				'hostname' => $host,
				'alerted'  => $fired,
			);
		}
	}

	private static function maybe_alert( string $plugin, string $host, int $now ): bool {
		if ( class_exists( Alert_Snooze::class, false ) && Alert_Snooze::should_suppress( $plugin, self::ALERT_KIND, $now ) ) {
			return false;
		}
		if ( ! class_exists( Alerts::class, false ) ) {
			return false;
		}
		$policy = class_exists( Policy::class, false ) ? Policy::get_policy() : array();
		$to     = class_exists( Alert_Routing::class, false )
			? Alert_Routing::resolve_email( $policy, self::ALERT_KIND )
			: Alerts::resolve_email( $policy );
		if ( '' === $to ) {
			return false;
		}
		$ok = Alerts::safe_wp_mail( $to, self::build_subject( $plugin, $host ), self::build_body( $plugin, $host ) );

		$hook = Alerts::resolve_webhook( $policy );
		if ( '' !== $hook ) {
			Alerts::safe_wp_remote_post(
				$hook,
				array(
					'type'     => 'handl_aicac_signpost_alert',
					'plugin'   => self::plugin_label( $plugin ),
					'hostname' => $host,
					'site'     => function_exists( 'home_url' ) ? home_url( '/' ) : '',
				)
			);
		}

		return $ok;
	}

	public static function build_subject( string $plugin, string $host ): string {
		$site  = function_exists( 'get_bloginfo' )
			? wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
			: 'WordPress';
		$label = self::plugin_label( $plugin );

		return sprintf(
			/* translators: 1: site name, 2: plugin name, 3: hostname */
			__( '[%1$s] HandL: %2$s reply linked to %3$s', 'handl-ai-connector-access-control' ),
			$site,
			$label,
			$host
		);
	}

	public static function build_body( string $plugin, string $host ): string {
		$label = self::plugin_label( $plugin );
		$lines = array(
			__( 'HandL AI Connector Access Control — new website in an AI reply', 'handl-ai-connector-access-control' ),
			'',
			sprintf(
				/* translators: 1: plugin name, 2: hostname */
				__( '%1$s linked to %2$s.', 'handl-ai-connector-access-control' ),
				$label,
				$host
			),
			__( 'This alert names the plugin and the website only.', 'handl-ai-connector-access-control' ),
			__( 'The reply was not changed.', 'handl-ai-connector-access-control' ),
		);

		return implode( "\n", $lines );
	}

	public static function plugin_label( string $plugin ): string {
		if ( function_exists( 'get_plugins' ) ) {
			$all = get_plugins();
			if ( isset( $all[ $plugin ] ) && is_array( $all[ $plugin ] ) && ! empty( $all[ $plugin ]['Name'] ) ) {
				return (string) $all[ $plugin ]['Name'];
			}
		}
		$base = basename( str_replace( '\\', '/', $plugin ) );

		return '' !== $base ? $base : $plugin;
	}

	private static function caller_plugin(): string {
		if ( null !== self::$test_plugin ) {
			$plugin = self::sanitize_plugin( self::$test_plugin );

			return '' !== $plugin ? $plugin : 'unknown';
		}
		if ( class_exists( Attribution::class, false ) ) {
			$resolved = Attribution::resolve_from_backtrace();
			if ( is_array( $resolved ) && ! empty( $resolved['plugin'] ) && is_string( $resolved['plugin'] ) ) {
				$plugin = self::sanitize_plugin( $resolved['plugin'] );
				if ( '' !== $plugin ) {
					return $plugin;
				}
			}
		}

		return 'unknown';
	}

	/**
	 * @return bool True when the flag flipped.
	 */
	public static function mark_expected( string $plugin, string $host ): bool {
		$plugin = self::sanitize_plugin( $plugin );
		$host   = self::sanitize_host( $host );
		if ( '' === $plugin || '' === $host ) {
			return false;
		}
		$map = self::get_census();
		if ( ! isset( $map[ $plugin ]['hosts'][ $host ] ) || ! is_array( $map[ $plugin ]['hosts'][ $host ] ) ) {
			return false;
		}
		if ( ! empty( $map[ $plugin ]['hosts'][ $host ]['expected'] ) ) {
			return false;
		}
		$map[ $plugin ]['hosts'][ $host ]['expected'] = true;
		self::save_census( $map );

		return true;
	}

	public static function register_menu(): void {
		if ( ! class_exists( Caps::class, false ) || ! Caps::user_can_view() ) {
			return;
		}
		if ( ! function_exists( 'add_submenu_page' ) || ! class_exists( Admin::class, false ) ) {
			return;
		}
		add_submenu_page(
			Admin::MENU_SLUG,
			__( 'Reply links', 'handl-ai-connector-access-control' ),
			__( 'Reply links', 'handl-ai-connector-access-control' ),
			Caps::VIEW,
			self::PAGE_SLUG,
			array( self::class, 'render_page' )
		);
	}

	public static function render_page(): void {
		if ( ! class_exists( Caps::class, false ) || ! Caps::user_can_view() ) {
			return;
		}
		$settings   = self::get_settings();
		$census     = self::get_census();
		$can_manage = Caps::user_can_manage();

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Reply links', 'handl-ai-connector-access-control' ) . '</h1>';
		echo '<p class="description">' . esc_html__( 'See which websites AI replies point visitors to. A new website sends one alert. Replies are not changed.', 'handl-ai-connector-access-control' ) . '</p>';
		if ( empty( $settings['enabled'] ) ) {
			echo '<p>' . esc_html__( 'Reply links is off. New replies are not recorded.', 'handl-ai-connector-access-control' ) . '</p>';
		}

		if ( $can_manage ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_SAVE ) . '" />';
			echo '<input type="hidden" name="' . esc_attr( self::POST_PRESENT ) . '" value="1" />';
			if ( function_exists( 'wp_nonce_field' ) ) {
				wp_nonce_field( self::ACTION_SAVE );
			}
			echo '<p><label><input type="checkbox" name="' . esc_attr( self::POST_ENABLED ) . '" value="1" ' . checked( ! empty( $settings['enabled'] ), true, false ) . ' /> ';
			echo esc_html__( 'Record reply links and alert when a new website appears.', 'handl-ai-connector-access-control' );
			echo '</label></p>';
			if ( function_exists( 'submit_button' ) ) {
				submit_button( __( 'Save reply links', 'handl-ai-connector-access-control' ) );
			} else {
				echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save reply links', 'handl-ai-connector-access-control' ) . '</button></p>';
			}
			echo '</form>';
		}

		if ( array() === $census ) {
			echo '<p>' . esc_html__( 'No reply links recorded yet.', 'handl-ai-connector-access-control' ) . '</p>';
			echo '</div>';

			return;
		}

		echo '<p class="description">' . esc_html__( 'Your site is counted and never alerts. The first websites seen for a plugin do not alert.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<table class="widefat striped" style="max-width:60em;"><thead><tr>';
		echo '<th>' . esc_html__( 'Plugin', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th>' . esc_html__( 'Website', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th>' . esc_html__( 'First seen', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th>' . esc_html__( 'Count', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th></th>';
		echo '</tr></thead><tbody>';
		foreach ( $census as $plugin => $row ) {
			$label = self::plugin_label( $plugin );
			$hosts = isset( $row['hosts'] ) && is_array( $row['hosts'] ) ? $row['hosts'] : array();
			$your  = isset( $row['your_site'] ) && is_array( $row['your_site'] ) ? $row['your_site'] : array();
			if ( ! empty( $your['count'] ) ) {
				self::render_row( $label, __( 'Your site', 'handl-ai-connector-access-control' ), $your, '', '', false );
			}
			foreach ( $hosts as $host => $meta ) {
				if ( ! is_array( $meta ) ) {
					continue;
				}
				$expected = ! empty( $meta['expected'] );
				self::render_row( $label, (string) $host, $meta, $plugin, (string) $host, $can_manage && ! $expected );
			}
		}
		echo '</tbody></table>';
		echo '</div>';
	}

	/**
	 * @param array<string,mixed> $meta Row meta.
	 */
	private static function render_row( string $plugin_label, string $website, array $meta, string $plugin, string $host, bool $can_mark ): void {
		$first = isset( $meta['first_seen'] ) ? (int) $meta['first_seen'] : 0;
		$count = isset( $meta['count'] ) ? (int) $meta['count'] : 0;
		$when  = $first > 0 && function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i', $first ) : (string) $first;
		echo '<tr><td>' . esc_html( $plugin_label ) . '</td>';
		echo '<td>' . esc_html( $website ) . '</td>';
		echo '<td>' . esc_html( $when ) . '</td>';
		echo '<td>' . esc_html( (string) $count ) . '</td><td>';
		if ( $can_mark ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_EXPECT ) . '" />';
			echo '<input type="hidden" name="' . esc_attr( self::POST_PLUGIN ) . '" value="' . esc_attr( $plugin ) . '" />';
			echo '<input type="hidden" name="' . esc_attr( self::POST_HOST ) . '" value="' . esc_attr( $host ) . '" />';
			if ( function_exists( 'wp_nonce_field' ) ) {
				wp_nonce_field( self::ACTION_EXPECT );
			}
			echo '<button type="submit" class="button">' . esc_html__( 'Mark as expected', 'handl-ai-connector-access-control' ) . '</button>';
			echo '</form>';
		} elseif ( '' !== $host ) {
			echo esc_html__( 'Expected', 'handl-ai-connector-access-control' );
		}
		echo '</td></tr>';
	}

	public static function handle_save(): void {
		$back = class_exists( Halt::class, false ) ? Halt::admin_page_url( self::PAGE_SLUG ) : '';
		if ( ! class_exists( Caps::class, false ) || ! Caps::user_can_manage() ) {
			if ( class_exists( Halt::class, false ) ) {
				Halt::permission_denied( __( 'You do not have permission to save these settings.', 'handl-ai-connector-access-control' ), $back );
			}

			return;
		}
		if ( function_exists( 'check_admin_referer' ) ) {
			check_admin_referer( self::ACTION_SAVE );
		}
		if ( empty( $_POST[ self::POST_PRESENT ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( class_exists( Halt::class, false ) ) {
				Halt::security_check_failed( $back );
			}

			return;
		}
		self::save_settings(
			array(
				'enabled' => ! empty( $_POST[ self::POST_ENABLED ] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
			)
		);
		if ( class_exists( Halt::class, false ) ) {
			Halt::saved( __( 'Reply links saved.', 'handl-ai-connector-access-control' ), $back );
		}
	}

	public static function handle_expect(): void {
		$back = class_exists( Halt::class, false ) ? Halt::admin_page_url( self::PAGE_SLUG ) : '';
		if ( ! class_exists( Caps::class, false ) || ! Caps::user_can_manage() ) {
			if ( class_exists( Halt::class, false ) ) {
				Halt::permission_denied( __( 'You do not have permission to save these settings.', 'handl-ai-connector-access-control' ), $back );
			}

			return;
		}
		if ( function_exists( 'check_admin_referer' ) ) {
			check_admin_referer( self::ACTION_EXPECT );
		}
		$plugin = isset( $_POST[ self::POST_PLUGIN ] ) ? self::sanitize_plugin( (string) wp_unslash( $_POST[ self::POST_PLUGIN ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$host   = isset( $_POST[ self::POST_HOST ] ) ? self::sanitize_host( (string) wp_unslash( $_POST[ self::POST_HOST ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::mark_expected( $plugin, $host );
		if ( class_exists( Halt::class, false ) ) {
			Halt::saved( __( 'Reply links saved.', 'handl-ai-connector-access-control' ), $back );
		}
	}
}
