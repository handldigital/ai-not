<?php
/**
 * AICAC-VAULT (#515).
 *
 * @package HandL_AICAC
 */

declare(strict_types=1);

namespace HandL\AICAC\Tests\Unit;

use HandL\AICAC\Audit_Export;
use HandL\AICAC\Plugin;
use HandL\AICAC\Vault;
use PHPUnit\Framework\TestCase;

final class VaultTest extends TestCase {

	private const SECRET = 'vault-sentinel-prompt-do-not-store-raw-9f3c';

	private const DEMO = 'vault-sentinel-demo-prompt-do-not-store-raw-9f3c';

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['handl_aicac_test_options']        = array();
		$GLOBALS['handl_aicac_test_added_filters']  = array();
		$GLOBALS['handl_aicac_test_added_actions']  = array();
		$_POST                                      = array();
		Vault::reset_for_tests();
	}

	protected function tearDown(): void {
		$_POST = array();
		Vault::reset_for_tests();
		$GLOBALS['handl_aicac_test_options'] = array();
		parent::tearDown();
	}

	public function test_init_registers_log_filters_and_settings_hook(): void {
		Vault::init();
		$filters = $GLOBALS['handl_aicac_test_added_filters'];
		$actions = $GLOBALS['handl_aicac_test_added_actions'];

		$this->assertContains( 'pre_update_option_' . Plugin::LOG_OPTION_KEY, $filters );
		$this->assertContains( 'pre_add_option_' . Plugin::LOG_OPTION_KEY, $filters );
		$this->assertContains( 'option_' . Plugin::LOG_OPTION_KEY, $filters );
		$this->assertContains( 'pre_update_option_' . Plugin::OPTION_KEY, $filters );
		$this->assertContains( 'handl_aicac_protections_settings', $actions );
	}

	public function test_toggle_on_seals_prompt_fields_in_the_raw_option(): void {
		$this->assertTrue( Vault::crypto_available() );
		Vault::save_settings( array( 'enabled' => true ) );

		$sealed = Vault::seal_on_write( array( $this->row( self::SECRET, self::DEMO ) ), array() );
		$raw    = serialize( $sealed );

		$this->assertStringNotContainsString( self::SECRET, $raw );
		$this->assertStringNotContainsString( self::DEMO, $raw );
		$this->assertTrue( Vault::is_envelope( $sealed[0]['prompt_preview'] ) );
		$this->assertTrue( Vault::is_envelope( $sealed[0]['prompt'] ) );
		$this->assertSame( 'deny', $sealed[0]['decision'] );
		$this->assertSame( 3, $sealed[0]['input_tokens'] );
	}

	public function test_first_insert_is_sealed(): void {
		Vault::save_settings( array( 'enabled' => true ) );
		$sealed = Vault::seal_on_add( array( $this->row( self::SECRET, self::DEMO ) ) );

		$this->assertStringNotContainsString( self::SECRET, serialize( $sealed ) );
		$this->assertTrue( Vault::is_envelope( $sealed[0]['prompt_preview'] ) );
		$this->assertSame( self::SECRET, Vault::open_on_read( $sealed )[0]['prompt_preview'] );
	}

	public function test_admins_still_see_prompt_text_when_toggle_is_on(): void {
		Vault::save_settings( array( 'enabled' => true ) );
		$sealed = Vault::seal_on_write( array( $this->row( self::SECRET, self::DEMO ) ), array() );
		$opened = Vault::open_on_read( $sealed );

		$this->assertSame( self::SECRET, $opened[0]['prompt_preview'] );
		$this->assertSame( self::DEMO, $opened[0]['prompt'] );
		$this->assertSame( 'deny', $opened[0]['decision'] );
	}

	public function test_salt_change_renders_placeholder_and_keeps_metadata(): void {
		Vault::save_settings( array( 'enabled' => true ) );
		$sealed = Vault::seal_on_write( array( $this->row( self::SECRET, self::DEMO ) ), array() );

		Vault::force_key_material_for_tests( 'rotated-after-hack' );
		$opened = Vault::open_on_read( $sealed );

		$this->assertSame( Vault::SEALED, $opened[0]['prompt_preview'] );
		$this->assertSame( Vault::SEALED, $opened[0]['prompt'] );
		$this->assertSame( 'deny', $opened[0]['decision'] );
		$this->assertSame( 'acme/plugin.php', $opened[0]['plugin'] );
		$this->assertSame( 3, $opened[0]['input_tokens'] );
		$this->assertStringNotContainsString( self::SECRET, serialize( $opened ) );
	}

	public function test_toggle_off_reads_old_rows_and_stores_new_rows_plaintext(): void {
		Vault::save_settings( array( 'enabled' => true ) );
		$sealed = Vault::seal_on_write( array( $this->row( self::SECRET, self::DEMO ) ), array() );
		Vault::save_settings( array( 'enabled' => false ) );

		$opened = Vault::open_on_read( $sealed );
		$this->assertSame( self::SECRET, $opened[0]['prompt_preview'] );
		$this->assertSame( self::DEMO, $opened[0]['prompt'] );

		$fresh       = $this->row( 'brand new plaintext prompt', 'brand new demo prompt' );
		$fresh['ts'] = 99;
		$written     = Vault::seal_on_write( array( $opened[0], $fresh ), $sealed );

		$this->assertTrue( Vault::is_envelope( $written[0]['prompt_preview'] ) );
		$this->assertSame( $sealed[0]['prompt_preview'], $written[0]['prompt_preview'] );
		$this->assertSame( 'brand new plaintext prompt', $written[1]['prompt_preview'] );
		$this->assertSame( 'brand new demo prompt', $written[1]['prompt'] );
		$this->assertStringNotContainsString( self::SECRET, serialize( $written[0] ) );

		Vault::force_key_material_for_tests( 'rotated-after-hack' );
		$locked = Vault::open_on_read( $sealed );
		$this->assertSame( Vault::SEALED, $locked[0]['prompt_preview'] );
		$this->assertSame( Vault::SEALED, $locked[0]['prompt'] );
		$this->assertSame( 'deny', $locked[0]['decision'] );
	}

	public function test_export_does_not_fatal_on_a_sealed_row(): void {
		Vault::save_settings( array( 'enabled' => true ) );
		$sealed = Vault::seal_on_write( array( $this->row( self::SECRET, self::DEMO ) ), array() );
		Vault::force_key_material_for_tests( 'rotated-after-hack' );
		$opened = Vault::open_on_read( $sealed );

		$cells = Audit_Export::format_row( $opened[0], array(), array() );

		$this->assertIsArray( $cells );
		$this->assertContains( Vault::SEALED, $cells );
		$this->assertNotContains( self::SECRET, $cells );
	}

	public function test_rewrite_reuses_envelopes_so_ciphertext_does_not_churn(): void {
		Vault::save_settings( array( 'enabled' => true ) );
		$sealed = Vault::seal_on_write( array( $this->row( self::SECRET, self::DEMO ) ), array() );
		$opened = Vault::open_on_read( $sealed );
		$again  = Vault::seal_on_write( $opened, $sealed );

		$this->assertSame( serialize( $sealed ), serialize( $again ) );
	}

	public function test_privacy_clear_drops_a_sealed_field(): void {
		Vault::save_settings( array( 'enabled' => true ) );
		$sealed = Vault::seal_on_write( array( $this->row( self::SECRET, self::DEMO ) ), array() );
		$opened = Vault::open_on_read( $sealed );
		$opened[0]['prompt_preview'] = '';
		$written = Vault::seal_on_write( $opened, $sealed );

		$this->assertSame( '', $written[0]['prompt_preview'] );
		$this->assertTrue( Vault::is_envelope( $written[0]['prompt'] ) );
	}

	public function test_untouched_save_leaves_both_options_byte_identical(): void {
		Vault::save_settings( array( 'enabled' => true ) );
		$log = Vault::seal_on_write( array( $this->row( self::SECRET, self::DEMO ) ), array() );
		update_option( Plugin::LOG_OPTION_KEY, $log, false );
		$before_vault = serialize( get_option( Vault::OPTION_KEY ) );
		$before_log   = serialize( get_option( Plugin::LOG_OPTION_KEY ) );

		$_POST[ Vault::POST_PRESENT ] = '1';
		$_POST[ Vault::POST_ENABLED ] = '1';
		$policy = array( 'log_enabled' => true );
		$out    = Vault::capture_on_policy_save( $policy, $policy );

		$this->assertSame( $policy, $out );
		$this->assertSame( $before_vault, serialize( get_option( Vault::OPTION_KEY ) ) );
		$this->assertSame( $before_log, serialize( get_option( Plugin::LOG_OPTION_KEY ) ) );
	}

	public function test_noop_save_leaves_the_default_absent(): void {
		$this->assertFalse( get_option( Vault::OPTION_KEY, false ) );
		Vault::save_settings( array( 'enabled' => false ) );
		$this->assertFalse( get_option( Vault::OPTION_KEY, false ) );
		Vault::save_settings( Vault::get_settings() );
		$this->assertFalse( get_option( Vault::OPTION_KEY, false ) );
	}

	public function test_toggle_description_warns_that_salt_changes_seal_old_records(): void {
		ob_start();
		Vault::render_settings( array() );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Seal saved prompts', $html );
		$this->assertStringContainsString( 'Encrypt prompts saved in the activity log', $html );
		$this->assertStringContainsString( 'Changing the security keys on this site makes older sealed prompts unreadable.', $html );
		$this->assertStringContainsString( 'after a hack', $html );
		$this->assertStringContainsString( 'name="' . Vault::POST_PRESENT . '"', $html );
		$this->assertStringNotContainsString( 'admin.php', $html );
	}

	public function test_aes_gcm_fallback_roundtrip_hides_plaintext(): void {
		Vault::force_alg_for_tests( 'aes-gcm' );
		Vault::save_settings( array( 'enabled' => true ) );

		$sealed = Vault::seal_on_write( array( $this->row( self::SECRET, '' ) ), array() );

		$this->assertSame( 'aes-gcm', $sealed[0]['prompt_preview']['alg'] );
		$this->assertStringNotContainsString( self::SECRET, serialize( $sealed ) );
		$this->assertSame( self::SECRET, Vault::open_on_read( $sealed )[0]['prompt_preview'] );
		$this->assertSame( '', $sealed[0]['prompt'] );
	}

	public function test_check_value_changes_when_salts_change_and_is_not_the_key(): void {
		$first = Vault::check_value();
		Vault::force_key_material_for_tests( 'other-salts' );
		$second = Vault::check_value();

		$this->assertNotSame( $first, $second );
		$this->assertSame( 64, strlen( $first ) );
		$this->assertDoesNotMatchRegularExpression( '/[^a-f0-9]/', $first );
	}

	public function test_disabled_write_does_not_seal_a_new_row(): void {
		$written = Vault::seal_on_write( array( $this->row( self::SECRET, self::DEMO ) ), array() );

		$this->assertSame( self::SECRET, $written[0]['prompt_preview'] );
		$this->assertSame( self::DEMO, $written[0]['prompt'] );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function row( string $preview, string $demo ): array {
		return array(
			'ts'             => 10,
			'plugin'         => 'acme/plugin.php',
			'decision'       => 'deny',
			'provider'       => 'openai',
			'model'          => 'gpt-4o-mini',
			'input_tokens'   => 3,
			'output_tokens'  => 0,
			'prompt_preview' => $preview,
			'prompt'         => $demo,
		);
	}
}
