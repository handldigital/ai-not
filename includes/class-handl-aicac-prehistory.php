<?php
/**
 * AICAC-PREHISTORY (#510) / AICAC-DOORWAY (#529): one-shot "before AICAC"
 * report from an uploaded server access log (Apache/nginx combined format).
 *
 * Aggregates only. Raw log lines, IPs, and query strings are never stored,
 * logged, or re-echoed. Reuses Botwatch::match_ua / roster read-only.
 * Own submenu + own option. README-FREE. Zero admin.php / botwatch.php edits.
 * Accepts real server log names and gzip; upload cap is min(50 MB, PHP limit).
 *
 * @package HandL_AICAC
 */

namespace HandL\AICAC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parse an uploaded access log into a privacy-safe AI-crawler summary.
 */
final class Prehistory {

	public const OPTION = 'handl_aicac_prehistory';

	public const PAGE_SLUG = 'handl-aicac-prehistory';

	public const ACTION_UPLOAD = 'handl_aicac_prehistory_upload';

	public const ACTION_DELETE = 'handl_aicac_prehistory_delete';

	public const FILE_FIELD = 'handl_aicac_prehistory_log';

	/** Hard cap: first 50 MB only. */
	public const MAX_BYTES = 52428800;

	public const TOP_PATHS = 10;

	/** Botwatch span (seconds) required before showing before/after. */
	public const BOTWATCH_COMPARE_SECONDS = 604800; // 7 days.

	/** @var bool */
	private static $registered = false;

	/** @var int|null */
	private static $test_now = null;

	/** @var string|null Injected file path for tests (skips is_uploaded_file). */
	private static $test_upload_path = null;

	/** @var array<string,mixed>|null Injected Botwatch ledger for compare tests. */
	private static $test_botwatch_ledger = null;

	/** @var int|null Override MAX_BYTES in tests. */
	private static $test_max_bytes = null;

	/** @var int|null Override wp_max_upload_size() in tests. */
	private static $test_server_upload_limit = null;

	public static function init(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'admin_menu', array( self::class, 'register_menu' ), 20 );
		add_action( 'admin_post_' . self::ACTION_UPLOAD, array( self::class, 'handle_upload' ) );
		add_action( 'admin_post_' . self::ACTION_DELETE, array( self::class, 'handle_delete' ) );
	}

	public static function reset_for_tests(): void {
		self::$registered           = false;
		self::$test_now             = null;
		self::$test_upload_path     = null;
		self::$test_botwatch_ledger     = null;
		self::$test_max_bytes           = null;
		self::$test_server_upload_limit = null;
	}

	public static function set_test_now( ?int $now ): void {
		self::$test_now = $now;
	}

	public static function set_test_upload_path( ?string $path ): void {
		self::$test_upload_path = $path;
	}

	/**
	 * @param array<string,mixed>|null $ledger
	 */
	public static function set_test_botwatch_ledger( ?array $ledger ): void {
		self::$test_botwatch_ledger = $ledger;
	}

	public static function set_test_max_bytes( ?int $bytes ): void {
		self::$test_max_bytes = null === $bytes ? null : max( 1, $bytes );
	}

	public static function set_test_server_upload_limit( ?int $bytes ): void {
		self::$test_server_upload_limit = null === $bytes ? null : max( 1, $bytes );
	}

	public static function max_bytes(): int {
		return null !== self::$test_max_bytes ? (int) self::$test_max_bytes : self::MAX_BYTES;
	}

	/**
	 * PHP / WordPress upload ceiling in bytes, or 0 when unknown.
	 */
	public static function server_upload_limit(): int {
		if ( null !== self::$test_server_upload_limit ) {
			return (int) self::$test_server_upload_limit;
		}
		if ( function_exists( 'wp_max_upload_size' ) ) {
			return max( 0, (int) wp_max_upload_size() );
		}

		return 0;
	}

	/**
	 * Smaller of the 50 MB product cap and the server upload limit.
	 */
	public static function effective_upload_limit(): int {
		$product = self::max_bytes();
		$server  = self::server_upload_limit();
		if ( $server > 0 ) {
			return min( $product, $server );
		}

		return $product;
	}

	public static function format_limit_label( int $bytes ): string {
		if ( function_exists( 'size_format' ) ) {
			$formatted = size_format( $bytes, 0 );
			if ( is_string( $formatted ) && '' !== $formatted ) {
				return $formatted;
			}
		}
		if ( $bytes >= 1048576 && 0 === $bytes % 1048576 ) {
			return (string) (int) ( $bytes / 1048576 ) . ' MB';
		}
		if ( $bytes >= 1024 && 0 === $bytes % 1024 ) {
			return (string) (int) ( $bytes / 1024 ) . ' KB';
		}

		return (string) $bytes . ' B';
	}

	public static function now(): int {
		if ( null !== self::$test_now ) {
			return (int) self::$test_now;
		}
		if ( class_exists( Clock::class, false ) && method_exists( Clock::class, 'now' ) ) {
			return (int) Clock::now();
		}

		return time();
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
			__( 'Before AI Not', 'handl-ai-connector-access-control' ),
			__( 'Before AI Not', 'handl-ai-connector-access-control' ),
			Caps::VIEW,
			self::PAGE_SLUG,
			array( self::class, 'render_page' )
		);
	}

	/**
	 * @return array<string,mixed>|null Sanitized summary or null.
	 */
	public static function get_summary(): ?array {
		$raw = get_option( self::OPTION, null );
		if ( null === $raw || false === $raw ) {
			return null;
		}
		$clean = self::sanitize_summary( $raw );

		return empty( $clean['crawlers'] ) && empty( $clean['top_paths'] ) && 0 === (int) $clean['lines_matched']
			? ( ! empty( $clean['generated_at'] ) ? $clean : null )
			: $clean;
	}

	/**
	 * @param array<string,mixed> $summary Summary.
	 */
	public static function save_summary( array $summary ): void {
		$clean = self::sanitize_summary( $summary );
		update_option( self::OPTION, $clean, false );
	}

	public static function delete_summary(): void {
		delete_option( self::OPTION );
	}

	/**
	 * @param mixed $raw Raw option.
	 * @return array{
	 *   generated_at:int,
	 *   truncated:bool,
	 *   bytes_read:int,
	 *   lines_scanned:int,
	 *   lines_matched:int,
	 *   range_start:int,
	 *   range_end:int,
	 *   crawlers:array<string,array{id:string,label:string,hits:int,first_seen:int,last_seen:int}>,
	 *   top_paths:list<array{path:string,hits:int}>,
	 *   headline:string
	 * }
	 */
	public static function sanitize_summary( $raw ): array {
		$empty = array(
			'generated_at'  => 0,
			'truncated'     => false,
			'bytes_read'    => 0,
			'lines_scanned' => 0,
			'lines_matched' => 0,
			'range_start'   => 0,
			'range_end'     => 0,
			'crawlers'      => array(),
			'top_paths'     => array(),
			'headline'      => '',
		);
		if ( ! is_array( $raw ) ) {
			return $empty;
		}

		$crawlers = array();
		if ( isset( $raw['crawlers'] ) && is_array( $raw['crawlers'] ) ) {
			foreach ( $raw['crawlers'] as $id => $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$key = sanitize_key( (string) ( $row['id'] ?? $id ) );
				if ( '' === $key ) {
					continue;
				}
				$crawlers[ $key ] = array(
					'id'         => $key,
					'label'      => sanitize_text_field( (string) ( $row['label'] ?? $key ) ),
					'hits'       => max( 0, (int) ( $row['hits'] ?? 0 ) ),
					'first_seen' => max( 0, (int) ( $row['first_seen'] ?? 0 ) ),
					'last_seen'  => max( 0, (int) ( $row['last_seen'] ?? 0 ) ),
				);
			}
		}

		$top = array();
		if ( isset( $raw['top_paths'] ) && is_array( $raw['top_paths'] ) ) {
			foreach ( $raw['top_paths'] as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$path = self::sanitize_path( (string) ( $row['path'] ?? '' ) );
				if ( '' === $path ) {
					continue;
				}
				$top[] = array(
					'path' => $path,
					'hits' => max( 0, (int) ( $row['hits'] ?? 0 ) ),
				);
				if ( count( $top ) >= self::TOP_PATHS ) {
					break;
				}
			}
		}

		$headline = sanitize_text_field( (string) ( $raw['headline'] ?? '' ) );
		if ( strlen( $headline ) > 500 ) {
			$headline = substr( $headline, 0, 500 );
		}

		return array(
			'generated_at'  => max( 0, (int) ( $raw['generated_at'] ?? 0 ) ),
			'truncated'     => ! empty( $raw['truncated'] ),
			'bytes_read'    => max( 0, (int) ( $raw['bytes_read'] ?? 0 ) ),
			'lines_scanned' => max( 0, (int) ( $raw['lines_scanned'] ?? 0 ) ),
			'lines_matched' => max( 0, (int) ( $raw['lines_matched'] ?? 0 ) ),
			'range_start'   => max( 0, (int) ( $raw['range_start'] ?? 0 ) ),
			'range_end'     => max( 0, (int) ( $raw['range_end'] ?? 0 ) ),
			'crawlers'      => $crawlers,
			'top_paths'     => $top,
			'headline'      => $headline,
		);
	}

	public static function sanitize_path( string $path ): string {
		if ( class_exists( Botwatch::class, false ) && method_exists( Botwatch::class, 'sanitize_path' ) ) {
			return Botwatch::sanitize_path( $path );
		}
		$path = trim( $path );
		if ( '' === $path ) {
			return '';
		}
		$path = strtok( $path, '?#' );
		$path = is_string( $path ) ? $path : '/';
		if ( '' === $path || '/' !== $path[0] ) {
			$path = '/' . ltrim( $path, '/' );
		}
		$path = sanitize_text_field( $path );
		if ( strlen( $path ) > 250 ) {
			$path = substr( $path, 0, 250 );
		}

		return $path;
	}

	/**
	 * Parse combined-format log text (or stream contents) into a summary.
	 *
	 * @param string $content Log bytes (may be truncated by caller to MAX_BYTES).
	 * @param bool   $truncated Whether the source was cut at MAX_BYTES.
	 * @param int    $bytes_read Bytes actually read from the source.
	 * @return array{ok:bool,error?:string,summary?:array<string,mixed>}
	 */
	public static function parse_content( string $content, bool $truncated = false, int $bytes_read = 0 ): array {
		if ( '' === $content ) {
			return array(
				'ok'    => false,
				'error' => 'empty',
			);
		}
		if ( false !== strpos( $content, "\0" ) ) {
			return array(
				'ok'    => false,
				'error' => 'binary',
			);
		}

		$crawlers     = array();
		$path_hits    = array();
		$lines_scanned = 0;
		$lines_matched = 0;
		$range_start   = 0;
		$range_end     = 0;
		$format_hits   = 0;

		$lines = preg_split( "/\r\n|\n|\r/", $content );
		if ( ! is_array( $lines ) ) {
			return array(
				'ok'    => false,
				'error' => 'garbage',
			);
		}

		foreach ( $lines as $line ) {
			if ( '' === $line ) {
				continue;
			}
			++$lines_scanned;
			$parsed = self::parse_combined_line( $line );
			if ( null === $parsed ) {
				continue;
			}
			++$format_hits;

			$bot = self::match_crawler( $parsed['ua'] );
			if ( null === $bot ) {
				continue;
			}
			++$lines_matched;

			$id    = (string) $bot['id'];
			$label = (string) $bot['label'];
			$ts    = (int) $parsed['ts'];
			$path  = self::sanitize_path( (string) $parsed['path'] );

			if ( ! isset( $crawlers[ $id ] ) ) {
				$crawlers[ $id ] = array(
					'id'         => $id,
					'label'      => $label,
					'hits'       => 0,
					'first_seen' => $ts,
					'last_seen'  => $ts,
				);
			}
			$crawlers[ $id ]['hits']++;
			if ( $ts > 0 ) {
				if ( 0 === (int) $crawlers[ $id ]['first_seen'] || $ts < (int) $crawlers[ $id ]['first_seen'] ) {
					$crawlers[ $id ]['first_seen'] = $ts;
				}
				if ( $ts > (int) $crawlers[ $id ]['last_seen'] ) {
					$crawlers[ $id ]['last_seen'] = $ts;
				}
				if ( 0 === $range_start || $ts < $range_start ) {
					$range_start = $ts;
				}
				if ( $ts > $range_end ) {
					$range_end = $ts;
				}
			}

			if ( '' !== $path ) {
				if ( ! isset( $path_hits[ $path ] ) ) {
					$path_hits[ $path ] = 0;
				}
				$path_hits[ $path ]++;
			}
		}

		if ( 0 === $format_hits ) {
			return array(
				'ok'    => false,
				'error' => 'garbage',
			);
		}

		arsort( $path_hits, SORT_NUMERIC );
		$top = array();
		foreach ( $path_hits as $path => $hits ) {
			$top[] = array(
				'path' => (string) $path,
				'hits' => (int) $hits,
			);
			if ( count( $top ) >= self::TOP_PATHS ) {
				break;
			}
		}

		uasort(
			$crawlers,
			static function ( array $a, array $b ): int {
				return ( (int) $b['hits'] ) <=> ( (int) $a['hits'] );
			}
		);

		$bytes = $bytes_read > 0 ? $bytes_read : strlen( $content );
		$summary = array(
			'generated_at'  => self::now(),
			'truncated'     => $truncated,
			'bytes_read'    => $bytes,
			'lines_scanned' => $lines_scanned,
			'lines_matched' => $lines_matched,
			'range_start'   => $range_start,
			'range_end'     => $range_end,
			'crawlers'      => $crawlers,
			'top_paths'     => $top,
			'headline'      => '',
		);
		$summary['headline'] = self::build_headline( $summary );

		return array(
			'ok'      => true,
			'summary' => self::sanitize_summary( $summary ),
		);
	}

	/**
	 * Stream-parse a local file up to MAX_BYTES.
	 *
	 * @return array{ok:bool,error?:string,summary?:array<string,mixed>}
	 */
	public static function parse_file( string $path ): array {
		if ( '' === $path || ! is_readable( $path ) ) {
			return array(
				'ok'    => false,
				'error' => 'upload_failed',
			);
		}

		if ( self::file_is_gzip( $path ) ) {
			return self::parse_gzip_file( $path );
		}

		$fh = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $fh ) {
			return array(
				'ok'    => false,
				'error' => 'upload_failed',
			);
		}

		$cap     = self::max_bytes();
		$content = '';
		while ( strlen( $content ) < $cap ) {
			$need  = min( 8192, $cap - strlen( $content ) );
			$chunk = fread( $fh, $need ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $chunk ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return array(
					'ok'    => false,
					'error' => 'upload_failed',
				);
			}
			if ( '' === $chunk ) {
				break;
			}
			if ( false !== strpos( $chunk, "\0" ) ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return array(
					'ok'    => false,
					'error' => 'binary',
				);
			}
			$content .= $chunk;
		}

		$truncated = false;
		if ( strlen( $content ) >= $cap ) {
			$extra     = fread( $fh, 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$truncated = is_string( $extra ) && '' !== $extra;
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return self::parse_content( $content, $truncated, strlen( $content ) );
	}

	private static function file_is_gzip( string $path ): bool {
		$fh = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $fh ) {
			return false;
		}
		$magic = fread( $fh, 2 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return is_string( $magic ) && "\x1f\x8b" === $magic;
	}

	/**
	 * Stream-decompress a gzip log. Cap applies to uncompressed bytes read.
	 *
	 * @return array{ok:bool,error?:string,summary?:array<string,mixed>}
	 */
	private static function parse_gzip_file( string $path ): array {
		if ( ! function_exists( 'gzopen' ) || ! function_exists( 'gzread' ) ) {
			return array(
				'ok'    => false,
				'error' => 'binary',
			);
		}

		$fh = gzopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_gzopen
		if ( false === $fh ) {
			return array(
				'ok'    => false,
				'error' => 'binary',
			);
		}

		$cap     = self::max_bytes();
		$content = '';
		while ( strlen( $content ) < $cap ) {
			$need  = min( 8192, $cap - strlen( $content ) );
			$chunk = gzread( $fh, $need ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_gzread
			if ( false === $chunk ) {
				gzclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_gzclose
				return array(
					'ok'    => false,
					'error' => 'upload_failed',
				);
			}
			if ( '' === $chunk ) {
				break;
			}
			if ( false !== strpos( $chunk, "\0" ) ) {
				gzclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_gzclose
				return array(
					'ok'    => false,
					'error' => 'binary',
				);
			}
			$content .= $chunk;
		}

		$truncated = false;
		if ( strlen( $content ) >= $cap ) {
			$extra     = gzread( $fh, 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_gzread
			$truncated = is_string( $extra ) && '' !== $extra;
		}
		gzclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_gzclose

		return self::parse_content( $content, $truncated, strlen( $content ) );
	}

	/**
	 * @return array{ua:string,path:string,ts:int}|null
	 */
	public static function parse_combined_line( string $line ): ?array {
		$line = rtrim( $line, "\r\n" );
		if ( '' === $line || strlen( $line ) > 16384 ) {
			return null;
		}

		// Combined / common: host ident user [date] "METHOD path proto" status size "ref" "ua"
		if ( ! preg_match(
			'/^\S+\s+\S+\s+\S+\s+\[([^\]]+)\]\s+"(\S+)\s+([^"]*?)\s+HTTP\/[\d.]+"\s+\S+\s+\S+\s+"[^"]*"\s+"(.*)"\s*$/s',
			$line,
			$m
		) ) {
			// Slightly looser: allow missing HTTP version in request.
			if ( ! preg_match(
				'/^\S+\s+\S+\s+\S+\s+\[([^\]]+)\]\s+"(\S+)\s+([^"]+)"\s+\S+\s+\S+\s+"[^"]*"\s+"(.*)"\s*$/s',
				$line,
				$m
			) ) {
				return null;
			}
		}

		$ts = self::parse_log_time( (string) $m[1] );
		if ( $ts <= 0 ) {
			return null;
		}

		$request_target = trim( (string) $m[3] );
		// When looser form matched, request may still include "HTTP/x".
		if ( preg_match( '/^(\S+)\s+HTTP\/[\d.]+$/i', $request_target, $rm ) ) {
			$request_target = (string) $rm[1];
		}

		$path = $request_target;
		$qpos = strpos( $path, '?' );
		if ( false !== $qpos ) {
			$path = substr( $path, 0, $qpos );
		}

		return array(
			'ua'   => (string) $m[4],
			'path' => $path,
			'ts'   => $ts,
		);
	}

	public static function parse_log_time( string $stamp ): int {
		$stamp = trim( $stamp );
		// 10/Oct/2000:13:55:36 -0700
		$dt = \DateTimeImmutable::createFromFormat( 'd/M/Y:H:i:s O', $stamp );
		if ( $dt instanceof \DateTimeImmutable ) {
			return $dt->getTimestamp();
		}
		$dt = \DateTimeImmutable::createFromFormat( 'd/M/Y:H:i:s', $stamp );
		if ( $dt instanceof \DateTimeImmutable ) {
			return $dt->getTimestamp();
		}

		return 0;
	}

	/**
	 * @return array{id:string,label:string,ua:string}|null
	 */
	public static function match_crawler( string $ua ): ?array {
		if ( ! class_exists( Botwatch::class, false ) || ! method_exists( Botwatch::class, 'match_ua' ) ) {
			return null;
		}

		return Botwatch::match_ua( $ua );
	}

	/**
	 * @param array<string,mixed> $summary Summary.
	 */
	public static function build_headline( array $summary ): string {
		$crawlers = isset( $summary['crawlers'] ) && is_array( $summary['crawlers'] ) ? $summary['crawlers'] : array();
		$total    = (int) ( $summary['lines_matched'] ?? 0 );
		$start    = (int) ( $summary['range_start'] ?? 0 );
		$end      = (int) ( $summary['range_end'] ?? 0 );
		$count    = count( $crawlers );

		if ( 0 === $total || 0 === $count ) {
			return __( 'No listed AI crawlers found in the uploaded log.', 'handl-ai-connector-access-control' );
		}

		$top_label = '';
		$top_hits  = 0;
		foreach ( $crawlers as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$hits = (int) ( $row['hits'] ?? 0 );
			if ( $hits > $top_hits ) {
				$top_hits  = $hits;
				$top_label = (string) ( $row['label'] ?? '' );
			}
		}

		$from = self::format_day( $start );
		$to   = self::format_day( $end );

		if ( '' !== $top_label && $top_hits > 0 ) {
			return sprintf(
				/* translators: 1: start date, 2: end date, 3: crawler count, 4: request count, 5: top crawler label, 6: top crawler hits */
				_n(
					'Between %1$s and %2$s, %3$d AI crawler made %4$s requests; %5$s alone fetched %6$s pages.',
					'Between %1$s and %2$s, %3$d AI crawlers made %4$s requests; %5$s alone fetched %6$s pages.',
					$count,
					'handl-ai-connector-access-control'
				),
				$from,
				$to,
				$count,
				number_format_i18n( $total ),
				$top_label,
				number_format_i18n( $top_hits )
			);
		}

		return sprintf(
			/* translators: 1: start date, 2: end date, 3: crawler count, 4: request count */
			_n(
				'Between %1$s and %2$s, %3$d AI crawler made %4$s requests.',
				'Between %1$s and %2$s, %3$d AI crawlers made %4$s requests.',
				$count,
				'handl-ai-connector-access-control'
			),
			$from,
			$to,
			$count,
			number_format_i18n( $total )
		);
	}

	public static function format_day( int $ts ): string {
		if ( $ts <= 0 ) {
			return '—';
		}
		if ( function_exists( 'wp_date' ) ) {
			return (string) wp_date( 'M j, Y', $ts );
		}

		return gmdate( 'M j, Y', $ts );
	}

	/**
	 * @return array{ready:bool,bots:list<array{id:string,label:string,hits:int,first_seen:int,last_seen:int}>,span_days:int}|null
	 */
	public static function botwatch_compare(): ?array {
		$ledger = self::botwatch_ledger();
		if ( null === $ledger ) {
			return null;
		}
		$bots = isset( $ledger['bots'] ) && is_array( $ledger['bots'] ) ? $ledger['bots'] : array();
		if ( array() === $bots ) {
			return null;
		}

		$min = 0;
		$max = 0;
		$rows = array();
		foreach ( $bots as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$first = max( 0, (int) ( $row['first_seen'] ?? 0 ) );
			$last  = max( 0, (int) ( $row['last_seen'] ?? 0 ) );
			if ( $first <= 0 ) {
				continue;
			}
			if ( 0 === $min || $first < $min ) {
				$min = $first;
			}
			if ( $last > $max ) {
				$max = $last;
			}
			$rows[] = array(
				'id'         => sanitize_key( (string) ( $row['id'] ?? '' ) ),
				'label'      => sanitize_text_field( (string) ( $row['label'] ?? '' ) ),
				'hits'       => max( 0, (int) ( $row['hits'] ?? 0 ) ),
				'first_seen' => $first,
				'last_seen'  => $last,
			);
		}
		if ( 0 === $min || array() === $rows ) {
			return null;
		}
		if ( 0 === $max ) {
			$max = self::now();
		}
		$span = max( 0, $max - $min );
		if ( $span < self::BOTWATCH_COMPARE_SECONDS ) {
			return array(
				'ready'     => false,
				'bots'      => $rows,
				'span_days' => (int) floor( $span / DAY_IN_SECONDS ),
			);
		}

		return array(
			'ready'     => true,
			'bots'      => $rows,
			'span_days' => (int) floor( $span / DAY_IN_SECONDS ),
		);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private static function botwatch_ledger(): ?array {
		if ( null !== self::$test_botwatch_ledger ) {
			return self::$test_botwatch_ledger;
		}
		if ( ! class_exists( Botwatch::class, false ) || ! method_exists( Botwatch::class, 'get_ledger' ) ) {
			return null;
		}

		return Botwatch::get_ledger();
	}

	public static function handle_upload(): void {
		if ( ! class_exists( Caps::class, false ) || ! Caps::user_can_manage() ) {
			self::die_forbidden();

			return;
		}
		if ( function_exists( 'check_admin_referer' ) ) {
			check_admin_referer( self::ACTION_UPLOAD );
		}

		$reject = self::rejected_upload_code();
		if ( null !== $reject ) {
			self::redirect_with( 'error', $reject );

			return;
		}

		$path = self::resolve_upload_path();
		if ( null === $path ) {
			self::redirect_with( 'error', 'upload_failed' );

			return;
		}

		$result = self::parse_file( $path );
		if ( empty( $result['ok'] ) || empty( $result['summary'] ) || ! is_array( $result['summary'] ) ) {
			$code = isset( $result['error'] ) ? (string) $result['error'] : 'garbage';
			self::redirect_with( 'error', $code );

			return;
		}

		self::save_summary( $result['summary'] );
		self::redirect_with( 'ok', 'parsed' );
	}

	public static function handle_delete(): void {
		if ( ! class_exists( Caps::class, false ) || ! Caps::user_can_manage() ) {
			self::die_forbidden();

			return;
		}
		if ( function_exists( 'check_admin_referer' ) ) {
			check_admin_referer( self::ACTION_DELETE );
		}
		self::delete_summary();
		self::redirect_with( 'ok', 'deleted' );
	}

	/**
	 * Size / missing-file rejection before the tmp path is read.
	 *
	 * @return string|null Error code, or null when the upload looks usable.
	 */
	private static function rejected_upload_code(): ?string {
		if ( null !== self::$test_upload_path && '' !== self::$test_upload_path ) {
			return null;
		}

		$limit = self::effective_upload_limit();

		if ( empty( $_FILES[ self::FILE_FIELD ] ) || ! is_array( $_FILES[ self::FILE_FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$posted = isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
			if ( $limit > 0 && $posted > $limit ) {
				return 'too_large';
			}

			return 'upload_failed';
		}

		$file = $_FILES[ self::FILE_FIELD ]; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$err  = isset( $file['error'] ) ? (int) $file['error'] : 0;
		if ( UPLOAD_ERR_INI_SIZE === $err || UPLOAD_ERR_FORM_SIZE === $err ) {
			return 'too_large';
		}
		if ( UPLOAD_ERR_OK !== $err ) {
			return 'upload_failed';
		}

		$size = isset( $file['size'] ) ? (int) $file['size'] : 0;
		if ( $limit > 0 && $size > $limit ) {
			return 'too_large';
		}

		return null;
	}

	/**
	 * @return string|null Absolute path to uploaded tmp file.
	 */
	private static function resolve_upload_path(): ?string {
		if ( null !== self::$test_upload_path && '' !== self::$test_upload_path ) {
			return self::$test_upload_path;
		}
		if ( empty( $_FILES[ self::FILE_FIELD ] ) || ! is_array( $_FILES[ self::FILE_FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return null;
		}
		$file = $_FILES[ self::FILE_FIELD ]; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! empty( $file['error'] ) ) {
			return null;
		}
		$tmp = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';
		if ( '' === $tmp ) {
			return null;
		}
		if ( function_exists( 'is_uploaded_file' ) && ! is_uploaded_file( $tmp ) ) {
			return null;
		}

		return $tmp;
	}

	private static function redirect_with( string $flag, string $code ): void {
		$url = admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&prehistory_' . $flag . '=' . rawurlencode( $code ) );
		if ( function_exists( 'wp_safe_redirect' ) ) {
			wp_safe_redirect( $url );
			exit;
		}
	}

	private static function die_forbidden(): void {
		if ( function_exists( 'wp_die' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage this report.', 'handl-ai-connector-access-control' ) );
		}
	}

	public static function render_page(): void {
		if ( ! class_exists( Caps::class, false ) || ! Caps::user_can_view() ) {
			return;
		}

		$can_manage = Caps::user_can_manage();
		$summary    = self::get_summary();
		$compare    = null !== $summary ? self::botwatch_compare() : null;

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Before AI Not', 'handl-ai-connector-access-control' ) . '</h1>';
		echo '<p class="description">' . esc_html__( 'Upload a server access log from before AI Not was installed. Only AI-crawler counts, dates, and paths are kept. IP addresses and query strings are discarded while the file is read.', 'handl-ai-connector-access-control' ) . '</p>';

		self::render_notices();

		if ( $can_manage ) {
			self::render_upload_form();
		} else {
			echo '<p>' . esc_html__( 'Ask an administrator to upload a log if you need this report.', 'handl-ai-connector-access-control' ) . '</p>';
		}

		if ( null === $summary ) {
			echo '<p>' . esc_html__( 'No before-install report yet.', 'handl-ai-connector-access-control' ) . '</p>';
			echo '</div>';

			return;
		}

		self::render_summary( $summary );
		if ( is_array( $compare ) && ! empty( $compare['ready'] ) ) {
			self::render_compare( $summary, $compare );
		}

		if ( $can_manage ) {
			self::render_delete_form();
		}

		echo '</div>';
	}

	private static function render_notices(): void {
		$error = isset( $_GET['prehistory_error'] ) ? sanitize_key( (string) wp_unslash( $_GET['prehistory_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$ok    = isset( $_GET['prehistory_ok'] ) ? sanitize_key( (string) wp_unslash( $_GET['prehistory_ok'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( '' !== $error ) {
			$limit_label = self::format_limit_label( self::effective_upload_limit() );
			$map         = array(
				'empty'         => __( 'That file was empty. Upload a combined-format access log and try again.', 'handl-ai-connector-access-control' ),
				'binary'        => __( 'That file does not look like a text access log. Upload a plain Apache or nginx combined log.', 'handl-ai-connector-access-control' ),
				'garbage'       => __( 'No combined-format lines were found. Upload an Apache or nginx access log and try again.', 'handl-ai-connector-access-control' ),
				'upload_failed' => __( 'The log could not be read. Choose the file again and retry.', 'handl-ai-connector-access-control' ),
				'too_large'     => sprintf(
					/* translators: %s: upload size limit, e.g. 8 MB */
					__( 'That file is larger than this site allows (%s). Upload a smaller file, or a gzipped log that fits under that limit.', 'handl-ai-connector-access-control' ),
					$limit_label
				),
			);
			$msg = $map[ $error ] ?? $map['garbage'];
			echo '<div class="notice notice-error"><p>' . esc_html( $msg ) . '</p></div>';
		}
		if ( 'parsed' === $ok ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Before-install report saved. Only counts, dates, and paths were kept.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( 'deleted' === $ok ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Before-install report removed.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
	}

	private static function render_upload_form(): void {
		$action = admin_url( 'admin-post.php' );
		echo '<form method="post" action="' . esc_url( $action ) . '" enctype="multipart/form-data" style="margin:1em 0;">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_UPLOAD ) . '" />';
		if ( function_exists( 'wp_nonce_field' ) ) {
			wp_nonce_field( self::ACTION_UPLOAD );
		}
		$limit_label = self::format_limit_label( self::effective_upload_limit() );
		echo '<p><label for="handl-aicac-prehistory-log">' . esc_html(
			sprintf(
				/* translators: %s: upload size limit, e.g. 8 MB */
				__( 'Access log (combined format, up to %s)', 'handl-ai-connector-access-control' ),
				$limit_label
			)
		) . '</label><br />';
		echo '<input type="file" id="handl-aicac-prehistory-log" name="' . esc_attr( self::FILE_FIELD ) . '" /></p>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Build report', 'handl-ai-connector-access-control' ) . '</button></p>';
		echo '</form>';
	}

	private static function render_delete_form(): void {
		$action = admin_url( 'admin-post.php' );
		echo '<form method="post" action="' . esc_url( $action ) . '" style="margin-top:1.5em;">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_DELETE ) . '" />';
		if ( function_exists( 'wp_nonce_field' ) ) {
			wp_nonce_field( self::ACTION_DELETE );
		}
		echo '<p><button type="submit" class="button">' . esc_html__( 'Delete saved report', 'handl-ai-connector-access-control' ) . '</button></p>';
		echo '</form>';
	}

	/**
	 * @param array<string,mixed> $summary Summary.
	 */
	private static function render_summary( array $summary ): void {
		echo '<h2>' . esc_html__( 'Saved report', 'handl-ai-connector-access-control' ) . '</h2>';
		if ( ! empty( $summary['headline'] ) ) {
			echo '<p><strong>' . esc_html( (string) $summary['headline'] ) . '</strong></p>';
		}
		if ( ! empty( $summary['truncated'] ) ) {
			$read_label = self::format_limit_label( self::max_bytes() );
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %s: bytes read cap, e.g. 50 MB */
					__( 'The uploaded file was larger than %s. Only the first %s was read.', 'handl-ai-connector-access-control' ),
					$read_label,
					$read_label
				)
			) . '</p>';
		}

		$crawlers = isset( $summary['crawlers'] ) && is_array( $summary['crawlers'] ) ? $summary['crawlers'] : array();
		if ( array() !== $crawlers ) {
			echo '<table class="widefat striped" style="max-width:720px;"><thead><tr>';
			echo '<th>' . esc_html__( 'Crawler', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th>' . esc_html__( 'Hits', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th>' . esc_html__( 'First seen', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th>' . esc_html__( 'Last seen', 'handl-ai-connector-access-control' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( $crawlers as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				echo '<tr>';
				echo '<td>' . esc_html( (string) ( $row['label'] ?? '' ) ) . '</td>';
				echo '<td>' . esc_html( number_format_i18n( (int) ( $row['hits'] ?? 0 ) ) ) . '</td>';
				echo '<td>' . esc_html( self::format_day( (int) ( $row['first_seen'] ?? 0 ) ) ) . '</td>';
				echo '<td>' . esc_html( self::format_day( (int) ( $row['last_seen'] ?? 0 ) ) ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}

		$top = isset( $summary['top_paths'] ) && is_array( $summary['top_paths'] ) ? $summary['top_paths'] : array();
		if ( array() !== $top ) {
			echo '<h3>' . esc_html__( 'Top requested paths', 'handl-ai-connector-access-control' ) . '</h3>';
			echo '<ol>';
			foreach ( $top as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				echo '<li><code>' . esc_html( (string) ( $row['path'] ?? '' ) ) . '</code> — ';
				echo esc_html( number_format_i18n( (int) ( $row['hits'] ?? 0 ) ) );
				echo '</li>';
			}
			echo '</ol>';
		}
	}

	/**
	 * @param array<string,mixed>                                                                 $summary Before summary.
	 * @param array{ready:bool,bots:list<array{id:string,label:string,hits:int,first_seen:int,last_seen:int}>,span_days:int} $compare Botwatch pack.
	 */
	private static function render_compare( array $summary, array $compare ): void {
		echo '<h2>' . esc_html__( 'Before vs after AI Not', 'handl-ai-connector-access-control' ) . '</h2>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %d: days of Botwatch data */
				__( 'Botwatch has about %d days of crawler data since install. Side-by-side counts below.', 'handl-ai-connector-access-control' ),
				(int) ( $compare['span_days'] ?? 0 )
			)
		) . '</p>';

		$before = isset( $summary['crawlers'] ) && is_array( $summary['crawlers'] ) ? $summary['crawlers'] : array();
		$after  = array();
		foreach ( $compare['bots'] as $row ) {
			$id = (string) ( $row['id'] ?? '' );
			if ( '' !== $id ) {
				$after[ $id ] = $row;
			}
		}
		$ids = array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) );
		sort( $ids );

		echo '<table class="widefat striped" style="max-width:720px;"><thead><tr>';
		echo '<th>' . esc_html__( 'Crawler', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th>' . esc_html__( 'Before (log)', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th>' . esc_html__( 'After (Botwatch)', 'handl-ai-connector-access-control' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $ids as $id ) {
			$b = isset( $before[ $id ] ) && is_array( $before[ $id ] ) ? $before[ $id ] : null;
			$a = isset( $after[ $id ] ) && is_array( $after[ $id ] ) ? $after[ $id ] : null;
			$label = $b['label'] ?? ( $a['label'] ?? $id );
			echo '<tr>';
			echo '<td>' . esc_html( (string) $label ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( (int) ( $b['hits'] ?? 0 ) ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( (int) ( $a['hits'] ?? 0 ) ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}
}
