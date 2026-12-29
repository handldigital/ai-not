<?php
/**
 * AICAC-KEY-AMNESIA (#542).
 *
 * Salt change is simulated with $GLOBALS['handl_aicac_test_salts']['auth']
 * because the unit bootstrap stubs wp_salt() and never reads AUTH_KEY.
 *
 * @package HandL_AICAC
 */

declare(strict_types=1);

namespace HandL\AICAC\Tests\Unit;

use HandL\AICAC\Adminbar;
use HandL\AICAC\Dashboard_Widget;
use HandL\AICAC\Key_Custody;
use HandL\AICAC\Plugin;
use PHPUnit\Framework\TestCase;

final class KeyAmnesiaTest extends TestCase {

	private const PLAIN = 'sk-keyamnesiaabcdefghijklmnopqrstuvwxyz';

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['handl_aicac_test_options']          = array();
		$GLOBALS['handl_aicac_test_user_id']          = 12;
		$GLOBALS['handl_aicac_test_current_user_can'] = true;
		unset( $GLOBALS['handl_aicac_test_caps'], $GLOBALS['handl_aicac_test_salts'] );
		Key_Custody::reset_for_tests();
		update_option(
			Plugin::OPTION_KEY,
			array(
				'default'     => 'allow',
				'log_enabled' => true,
				'audit_only'  => false,
				'plugins'     => array(),
			)
		);
		update_option( Plugin::LOG_OPTION_KEY, array(), false );
		$_POST = array();
	}

	protected function tearDown(): void {
		$_POST = array();
		unset( $GLOBALS['handl_aicac_test_caps'], $GLOBALS['handl_aicac_test_salts'] );
		Key_Custody::reset_for_tests();
		$GLOBALS['handl_aicac_test_options'] = array();
		$GLOBALS['handl_aicac_test_user_id'] = 0;
		unset( $GLOBALS['handl_aicac_test_current_user_can'] );
		parent::tearDown();
	}

	public function test_salt_change_shows_notice_logs_once_and_keeps_rows(): void {
		Key_Custody::store_key( 'openai', self::PLAIN, 1_700_000_100 );
		$before = serialize( get_option( Key_Custody::VAULT_OPTION ) );
		$this->assertSame( 'ok', Key_Custody::check_state() );

		$this->rotate_auth_key();

		$html = Key_Custody::amnesia_notice_html();
		$this->assertStringContainsString( 'Security keys changed. Stored AI provider keys cannot be read.', $html );
		$this->assertStringContainsString( 'Enter them again on Key custody.', $html );
		$this->assertStringContainsString( 'page=' . Key_Custody::PAGE_SLUG, $html );
		$this->assertSame( '', Key_Custody::plaintext_for( 'openai' ) );
		$this->assertCount( 1, $this->amnesia_rows() );

		Key_Custody::amnesia_notice_html();
		Key_Custody::maybe_note_amnesia();
		$this->assertCount( 1, $this->amnesia_rows() );
		$this->assertSame( $before, serialize( get_option( Key_Custody::VAULT_OPTION ) ) );
		$this->assertArrayHasKey( 'openai', Key_Custody::get_vault() );
	}

	public function test_restored_salt_clears_notice_and_deletes_nothing(): void {
		Key_Custody::store_key( 'openai', self::PLAIN, 1_700_000_100 );
		$before = serialize( get_option( Key_Custody::VAULT_OPTION ) );
		$this->rotate_auth_key();
		$this->assertNotSame( '', Key_Custody::amnesia_notice_html() );

		unset( $GLOBALS['handl_aicac_test_salts'] );

		$this->assertSame( '', Key_Custody::amnesia_notice_html() );
		$this->assertSame( self::PLAIN, Key_Custody::plaintext_for( 'openai' ) );
		$this->assertSame( $before, serialize( get_option( Key_Custody::VAULT_OPTION ) ) );
		$this->assertSame( 'ok', Key_Custody::check_state() );
	}

	public function test_reentering_a_key_rewrites_the_check_and_clears_the_notice(): void {
		Key_Custody::store_key( 'openai', self::PLAIN, 1_700_000_100 );
		$this->rotate_auth_key();
		$this->assertNotSame( '', Key_Custody::amnesia_notice_html() );
		$failed = get_option( Key_Custody::CHECK_OPTION );

		$replacement = 'sk-reenteredkeyamnesiazzzzzzzzzzzz';
		$this->assertTrue( Key_Custody::store_key( 'openai', $replacement, 1_700_000_200 ) );

		$this->assertSame( '', Key_Custody::amnesia_notice_html() );
		$this->assertSame( 'ok', Key_Custody::check_state() );
		$this->assertSame( $replacement, Key_Custody::plaintext_for( 'openai' ) );
		$rewritten = get_option( Key_Custody::CHECK_OPTION );
		$this->assertNotSame( $failed['c'], $rewritten['c'] );
		$this->assertFalse( (bool) $rewritten['logged'] );
	}

	public function test_site_with_no_stored_keys_never_shows_the_notice(): void {
		$this->rotate_auth_key();
		$this->assertSame( '', Key_Custody::amnesia_notice_html() );
		$this->assertSame( array(), $this->amnesia_rows() );

		unset( $GLOBALS['handl_aicac_test_salts'] );
		Key_Custody::seal_check();
		$this->rotate_auth_key();
		$this->assertSame( 'failed', Key_Custody::check_state() );
		$this->assertSame( '', Key_Custody::amnesia_notice_html() );
		$this->assertSame( array(), $this->amnesia_rows() );
	}

	public function test_untouched_save_leaves_vault_byte_identical(): void {
		Key_Custody::store_key( 'openai', self::PLAIN, 1_700_000_100 );
		Key_Custody::save_settings( array( 'enabled' => true ) );
		$vault = serialize( get_option( Key_Custody::VAULT_OPTION ) );
		$check = serialize( get_option( Key_Custody::CHECK_OPTION ) );

		$_POST[ Key_Custody::POST_PRESENT ]                 = '1';
		$_POST[ Key_Custody::POST_ENABLED ]                 = '1';
		$_POST['handl_aicac_key_custody_key_openai']        = '';
		$_POST['handl_aicac_key_custody_key_anthropic']     = '   ';
		$_POST['handl_aicac_key_custody_key_google']        = '';
		$_POST['handl_aicac_key_custody_nonce']             = 'test';
		Key_Custody::maybe_handle_post();

		$this->assertSame( $vault, serialize( get_option( Key_Custody::VAULT_OPTION ) ) );
		$this->assertSame( $check, serialize( get_option( Key_Custody::CHECK_OPTION ) ) );
		$this->assertSame( self::PLAIN, Key_Custody::plaintext_for( 'openai' ) );
	}

	public function test_corrupt_entry_stays_on_the_empty_path_without_the_salt_notice(): void {
		Key_Custody::store_key( 'openai', self::PLAIN, 1_700_000_100 );
		$raw = get_option( Key_Custody::VAULT_OPTION );
		$this->assertIsArray( $raw );
		$cipher = base64_decode( (string) $raw['keys']['openai']['c'], true );
		$this->assertNotFalse( $cipher );
		$cipher[0] = "\0" === $cipher[0] ? "\1" : "\0";
		$raw['keys']['openai']['c'] = base64_encode( $cipher );
		update_option( Key_Custody::VAULT_OPTION, $raw, false );

		$this->assertSame( 'ok', Key_Custody::check_state() );
		$this->assertSame( '', Key_Custody::plaintext_for( 'openai' ) );
		$this->assertSame( '', Key_Custody::amnesia_notice_html() );
		$this->assertSame( array(), $this->amnesia_rows() );
		$this->assertArrayHasKey( 'openai', Key_Custody::get_vault() );
		$this->assertNotSame( '', Key_Custody::get_vault()['openai']['c'] );
	}

	public function test_notice_is_limited_to_manage_options(): void {
		Key_Custody::store_key( 'openai', self::PLAIN, 1_700_000_100 );
		$this->rotate_auth_key();
		$GLOBALS['handl_aicac_test_caps'] = array(
			'handl_aicac_view' => true,
		);

		$this->assertSame( '', Key_Custody::amnesia_notice_html() );
		$this->assertSame( array(), $this->amnesia_rows() );
	}

	public function test_amnesia_row_does_not_count_as_blocked_today(): void {
		Key_Custody::store_key( 'openai', self::PLAIN, 1_700_000_100 );
		$this->rotate_auth_key();
		$this->assertNotSame( '', Key_Custody::amnesia_notice_html() );

		$rows = $this->amnesia_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'key_amnesia', $rows[0]['decision'] ?? '' );
		$this->assertSame( 'key_custody', $rows[0]['channel'] ?? '' );
		$this->assertSame( 'system', $rows[0]['source'] ?? '' );
		$this->assertSame( '', $rows[0]['plugin'] ?? null );
		$this->assertSame( 'Security keys changed. Stored AI provider keys cannot be read.', $rows[0]['summary'] ?? '' );
		$this->assertArrayNotHasKey( 'denial_reason', $rows[0] );

		$log  = get_option( Plugin::LOG_OPTION_KEY, array() );
		$log  = is_array( $log ) ? $log : array();
		$now  = isset( $rows[0]['ts'] ) ? (int) $rows[0]['ts'] : 1_700_000_200;
		$snap = Adminbar::build_snapshot( array(), $log, array(), false, $now );
		$this->assertSame( 0, $snap['deny_count'] );

		$policy = array(
			'log_enabled' => true,
			'audit_only'  => false,
		);
		$widget = Dashboard_Widget::build_snapshot( $policy, $log, $now );
		$denies = (int) ( $widget['activity']['calls_by_decision']['deny'] ?? 0 );
		$this->assertSame( 0, $denies );
	}

	/**
	 * Stand-in for changing AUTH_KEY. secure_auth stays on the bootstrap stub.
	 */
	private function rotate_auth_key(): void {
		$GLOBALS['handl_aicac_test_salts'] = array(
			'auth' => 'rotated-AUTH_KEY',
		);
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	private function amnesia_rows(): array {
		$log = get_option( Plugin::LOG_OPTION_KEY, array() );
		if ( ! is_array( $log ) ) {
			return array();
		}
		$hits = array();
		foreach ( $log as $row ) {
			if ( is_array( $row ) && ( $row['decision'] ?? '' ) === 'key_amnesia' && ( $row['channel'] ?? '' ) === 'key_custody' ) {
				$hits[] = $row;
			}
		}

		return $hits;
	}
}
