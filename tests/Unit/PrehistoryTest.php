<?php
/**
 * AICAC-PREHISTORY (#510).
 *
 * @package HandL_AICAC
 */

declare(strict_types=1);

namespace HandL\AICAC\Tests\Unit;

use HandL\AICAC\Botwatch;
use HandL\AICAC\Prehistory;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../stubs/wp-admin-escape.php';

final class PrehistoryTest extends TestCase {

	private const NOW = 1733337600; // 2024-12-04 16:00:00 UTC-ish fixture.

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['handl_aicac_test_options']          = array();
		$GLOBALS['handl_aicac_test_current_user_can'] = true;
		$_GET  = array();
		$_POST = array();
		Prehistory::reset_for_tests();
		Prehistory::set_test_now( self::NOW );
		Botwatch::reset_for_tests();
	}

	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		Prehistory::reset_for_tests();
		Botwatch::reset_for_tests();
		$GLOBALS['handl_aicac_test_options'] = array();
		parent::tearDown();
	}

	public function test_plugin_bootstrap_wires_prehistory_readme_free(): void {
		$plugin = (string) file_get_contents( HANDL_AICAC_DIR . '/includes/class-handl-aicac-plugin.php' );
		$this->assertStringContainsString( 'class-handl-aicac-prehistory.php', $plugin );
		$this->assertStringContainsString( 'Prehistory::init()', $plugin );
		$this->assertGreaterThan(
			(int) strrpos( $plugin, 'Quarantine::init()' ),
			(int) strrpos( $plugin, 'Prehistory::init()' )
		);

		$boot = (string) file_get_contents( HANDL_AICAC_DIR . '/tests/bootstrap.php' );
		$this->assertStringContainsString( 'class-handl-aicac-prehistory.php', $boot );

		$readme = (string) file_get_contents( HANDL_AICAC_DIR . '/readme.txt' );
		$this->assertStringNotContainsString( 'prehistory', strtolower( $readme ) );

		$admin = (string) file_get_contents( HANDL_AICAC_DIR . '/includes/class-handl-aicac-admin.php' );
		$this->assertStringNotContainsString( 'Prehistory', $admin );

		$botwatch = (string) file_get_contents( HANDL_AICAC_DIR . '/includes/class-handl-aicac-botwatch.php' );
		$this->assertStringNotContainsString( 'Prehistory', $botwatch );
	}

	public function test_fixture_combined_log_counts_paths_and_ignores_non_crawlers(): void {
		$log = $this->fixture_log();
		$result = Prehistory::parse_content( $log );
		$this->assertTrue( $result['ok'] );
		$summary = $result['summary'];
		$this->assertSame( 5, (int) $summary['lines_matched'] );
		$this->assertArrayHasKey( 'gptbot', $summary['crawlers'] );
		$this->assertArrayHasKey( 'claudebot', $summary['crawlers'] );
		$this->assertSame( 3, (int) $summary['crawlers']['gptbot']['hits'] );
		$this->assertSame( 2, (int) $summary['crawlers']['claudebot']['hits'] );
		$this->assertSame( 2, count( $summary['crawlers'] ) );

		$paths = array_column( $summary['top_paths'], 'hits', 'path' );
		$this->assertSame( 2, (int) $paths['/blog/hello'] );
		$this->assertSame( 2, (int) $paths['/wp-content/uploads/doc.pdf'] );
		$this->assertArrayNotHasKey( '/secret?token=abc', $paths );
		$this->assertSame( 1, (int) $paths['/secret'] );

		$this->assertStringContainsString( 'GPTBot', $summary['headline'] );
		$this->assertStringContainsString( 'Between', $summary['headline'] );
		$this->assertStringNotContainsString( '203.0.113', $summary['headline'] );
		$this->assertStringNotContainsString( 'token=abc', wp_json_encode( $summary ) );
		$this->assertStringNotContainsString( 'Mozilla/5.0 (compatible; GPTBot', wp_json_encode( $summary ) );
	}

	public function test_fifty_mb_cap_marks_truncated(): void {
		$this->assertSame( 52428800, Prehistory::MAX_BYTES );

		$dir  = sys_get_temp_dir() . '/aicac-prehistory-' . uniqid( '', true );
		$path = $dir . '/big.log';
		mkdir( $dir );
		$line = '203.0.113.10 - - [03/Mar/2024:10:00:00 +0000] "GET /page HTTP/1.1" 200 100 "-" "Mozilla/5.0 (compatible; GPTBot/1.0)"' . "\n";
		$cap  = 400;
		Prehistory::set_test_max_bytes( $cap );
		$fh = fopen( $path, 'wb' );
		$this->assertNotFalse( $fh );
		$written = 0;
		while ( $written <= $cap ) {
			$n = fwrite( $fh, $line );
			$this->assertNotFalse( $n );
			$written += (int) $n;
		}
		fclose( $fh );
		$this->assertGreaterThan( $cap, filesize( $path ) );

		$result = Prehistory::parse_file( $path );
		@unlink( $path );
		@rmdir( $dir );

		$this->assertTrue( $result['ok'] );
		$this->assertTrue( $result['summary']['truncated'] );
		$this->assertLessThanOrEqual( $cap, (int) $result['summary']['bytes_read'] );
		$this->assertGreaterThan( 0, (int) $result['summary']['lines_matched'] );
	}

	public function test_no_raw_log_ip_or_query_in_option_or_html(): void {
		$result = Prehistory::parse_content( $this->fixture_log() );
		$this->assertTrue( $result['ok'] );
		Prehistory::save_summary( $result['summary'] );

		$stored = get_option( Prehistory::OPTION );
		$blob   = wp_json_encode( $stored );
		$this->assertStringNotContainsString( '203.0.113', $blob );
		$this->assertStringNotContainsString( 'token=abc', $blob );
		$this->assertStringNotContainsString( 'Chrome/120.0', $blob );

		ob_start();
		Prehistory::render_page();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( '203.0.113', $html );
		$this->assertStringNotContainsString( 'token=abc', $html );
		$this->assertStringContainsString( '/secret', $html );
		$this->assertStringContainsString( 'GPTBot', $html );

		$activity = get_option( 'handl_aicac_activity_log', null );
		$this->assertFalse( (bool) $activity );
	}

	public function test_summary_persists_and_delete_removes(): void {
		$result = Prehistory::parse_content( $this->fixture_log() );
		Prehistory::save_summary( $result['summary'] );
		$this->assertNotNull( Prehistory::get_summary() );
		$this->assertArrayHasKey( Prehistory::OPTION, $GLOBALS['handl_aicac_test_options'] );

		Prehistory::delete_summary();
		$this->assertNull( Prehistory::get_summary() );
		$this->assertArrayNotHasKey( Prehistory::OPTION, $GLOBALS['handl_aicac_test_options'] );
	}

	public function test_empty_and_garbage_uploads_return_helpers(): void {
		$empty = Prehistory::parse_content( '' );
		$this->assertFalse( $empty['ok'] );
		$this->assertSame( 'empty', $empty['error'] );

		$garbage = Prehistory::parse_content( "not a log\n????\n" );
		$this->assertFalse( $garbage['ok'] );
		$this->assertSame( 'garbage', $garbage['error'] );

		$binary = Prehistory::parse_content( "hello\0world" );
		$this->assertFalse( $binary['ok'] );
		$this->assertSame( 'binary', $binary['error'] );
	}

	public function test_botwatch_compare_ready_after_seven_days(): void {
		$result = Prehistory::parse_content( $this->fixture_log() );
		Prehistory::save_summary( $result['summary'] );

		$short = Prehistory::botwatch_compare();
		// No ledger → null.
		$this->assertNull( $short );

		Prehistory::set_test_botwatch_ledger(
			array(
				'bots' => array(
					'gptbot' => array(
						'id'         => 'gptbot',
						'label'      => 'GPTBot',
						'hits'       => 40,
						'first_seen' => self::NOW - ( 3 * DAY_IN_SECONDS ),
						'last_seen'  => self::NOW,
					),
				),
			)
		);
		$not_ready = Prehistory::botwatch_compare();
		$this->assertIsArray( $not_ready );
		$this->assertFalse( $not_ready['ready'] );

		Prehistory::set_test_botwatch_ledger(
			array(
				'bots' => array(
					'gptbot' => array(
						'id'         => 'gptbot',
						'label'      => 'GPTBot',
						'hits'       => 40,
						'first_seen' => self::NOW - ( 10 * DAY_IN_SECONDS ),
						'last_seen'  => self::NOW,
					),
				),
			)
		);
		$ready = Prehistory::botwatch_compare();
		$this->assertTrue( $ready['ready'] );

		ob_start();
		Prehistory::render_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Before vs after', $html );
	}

	private function fixture_log(): string {
		$lines = array(
			'203.0.113.10 - - [03/Mar/2024:10:00:00 +0000] "GET /blog/hello HTTP/1.1" 200 1234 "-" "Mozilla/5.0 (compatible; GPTBot/1.0)"',
			'203.0.113.11 - - [03/Mar/2024:11:00:00 +0000] "GET /blog/hello HTTP/1.1" 200 1234 "-" "Mozilla/5.0 (compatible; GPTBot/1.0)"',
			'203.0.113.12 - - [04/Mar/2024:09:00:00 +0000] "GET /wp-content/uploads/doc.pdf HTTP/1.1" 200 999 "-" "ClaudeBot/1.0"',
			'203.0.113.13 - - [05/Mar/2024:12:00:00 +0000] "GET /secret?token=abc HTTP/1.1" 200 50 "-" "Mozilla/5.0 (compatible; GPTBot/1.0)"',
			'203.0.113.14 - - [05/Mar/2024:13:00:00 +0000] "GET /wp-content/uploads/doc.pdf HTTP/1.1" 200 999 "-" "ClaudeBot/1.0"',
			'203.0.113.15 - - [05/Mar/2024:14:00:00 +0000] "GET /about HTTP/1.1" 200 800 "-" "Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0"',
			'203.0.113.16 - - [01/Nov/2024:08:00:00 +0000] "GET /feed HTTP/1.1" 200 100 "-" "Googlebot/2.1"',
		);

		return implode( "\n", $lines ) . "\n";
	}
}
