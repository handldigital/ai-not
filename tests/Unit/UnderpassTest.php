<?php
/**
 * AICAC-UNDERPASS (#500).
 *
 * @package HandL_AICAC
 */

declare(strict_types=1);

namespace HandL\AICAC\Tests\Unit;

use HandL\AICAC\Circuit_Breaker;
use HandL\AICAC\Cost;
use HandL\AICAC\Deny_Receipt;
use HandL\AICAC\Plugin;
use HandL\AICAC\Policy;
use HandL\AICAC\Residency;
use HandL\AICAC\Underpass;
use HandL\AICAC\Weather;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../stubs/wp-admin-escape.php';

final class UnderpassPromptStub {

	/** @var list<string> */
	public array $providers = array();

	/** @var list<array<int,string>> */
	public array $models = array();

	public function using_provider( string $provider ): void {
		$this->providers[] = $provider;
	}

	public function using_model_preference( array $preference ): void {
		$this->models[] = $preference;
	}
}

final class UnderpassResolverStub {
	public string $providerIdOrClassName;

	public function __construct( string $provider ) {
		$this->providerIdOrClassName = $provider;
	}
}

final class UnderpassSdkStub {
	public object $modelResolver;

	public function __construct( string $provider ) {
		$this->modelResolver = new UnderpassResolverStub( $provider );
	}
}

class UnderpassParentBuilder {
	private object $builder;

	public function __construct( string $provider ) {
		$this->builder = new UnderpassSdkStub( $provider );
	}

	public function using_provider( string $provider ): void {
		unset( $provider );
	}

	public function using_model_preference( array $preference ): void {
		unset( $preference );
	}
}

final class UnderpassChildBuilder extends UnderpassParentBuilder {
}

final class UnderpassTest extends TestCase {

	private const PLUGIN = 'connector/plugin.php';

	private const NOW = 1791800000;

	private const KEY = 'sk-abcdefghijklmnopqrstuv';

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['handl_aicac_test_options']          = array();
		$GLOBALS['handl_aicac_test_current_user_can'] = true;
		$GLOBALS['handl_aicac_test_filters']          = array();
		Underpass::reset_for_tests();
		Circuit_Breaker::reset_for_tests();
		Weather::reset_for_tests();
		Underpass::set_test_now( self::NOW );
		Underpass::set_test_plugin( self::PLUGIN );
		delete_option( Plugin::OPTION_KEY );
		delete_option( Plugin::LOG_OPTION_KEY );
		delete_option( Residency::OPTION_KEY );
		delete_option( 'handl_aicac_break_glass' );
		update_option(
			Plugin::OPTION_KEY,
			array(
				'log_enabled'             => true,
				'est_usd_provider_rates'  => array(
					'openai'    => array(
						'input_per_m'  => 1.0,
						'output_per_m' => 2.0,
					),
					'mistral'   => array(
						'input_per_m'  => 3.5,
						'output_per_m' => 7.0,
					),
					'anthropic' => array(
						'input_per_m'  => 4.0,
						'output_per_m' => 8.0,
					),
				),
			)
		);
	}

	protected function tearDown(): void {
		$GLOBALS['handl_aicac_test_options'] = array();
		Underpass::reset_for_tests();
		Circuit_Breaker::reset_for_tests();
		Weather::reset_for_tests();
		delete_option( Plugin::OPTION_KEY );
		delete_option( Plugin::LOG_OPTION_KEY );
		delete_option( Residency::OPTION_KEY );
		parent::tearDown();
	}

	public function test_plugin_bootstrap_is_append_only_and_readme_free(): void {
		$plugin = (string) file_get_contents( HANDL_AICAC_DIR . '/includes/class-handl-aicac-plugin.php' );
		$this->assertStringContainsString( 'class-handl-aicac-underpass.php', $plugin );
		$this->assertStringContainsString( 'Underpass::init()', $plugin );
		$this->assertGreaterThan(
			(int) strrpos( $plugin, 'class-handl-aicac-quarantine.php' ),
			(int) strrpos( $plugin, 'class-handl-aicac-underpass.php' )
		);
		$this->assertGreaterThan(
			(int) strrpos( $plugin, 'Quarantine::init()' ),
			(int) strrpos( $plugin, 'Underpass::init()' )
		);
		$boot = (string) file_get_contents( HANDL_AICAC_DIR . '/tests/bootstrap.php' );
		$this->assertStringContainsString( 'class-handl-aicac-underpass.php', $boot );
		$readme = (string) file_get_contents( HANDL_AICAC_DIR . '/readme.txt' );
		$this->assertStringNotContainsString( 'underpass', strtolower( $readme ) );
		$admin = (string) file_get_contents( HANDL_AICAC_DIR . '/includes/class-handl-aicac-admin.php' );
		$this->assertStringNotContainsString( 'Underpass', $admin );
		$class = (string) file_get_contents( HANDL_AICAC_DIR . '/includes/class-handl-aicac-underpass.php' );
		$this->assertStringContainsString( "add_filter( 'wp_ai_client_prevent_prompt', array( self::class, 'maybe_failover' ), 1, 2 )", $class );
		$this->assertStringContainsString( 'Sent to backup', $class );
		$this->assertStringContainsString( 'Backup provider', $class );
		$this->assertStringContainsString( 'Use a backup when the usual provider is down', $class );
	}

	public function test_off_by_default_does_not_touch_the_log_or_the_builder(): void {
		$this->seed_allow( 'openai', 'hello' );
		$before = get_option( Plugin::LOG_OPTION_KEY );
		$builder = new UnderpassPromptStub();

		$this->assertFalse( Underpass::is_enabled() );
		$this->assertFalse( Underpass::maybe_failover( false, $builder ) );
		$this->assertSame( array(), $builder->providers );
		$this->assertSame( $before, get_option( Plugin::LOG_OPTION_KEY ) );
		$this->assertSame( 0, Underpass::failover_count() );
	}

	public function test_already_prevented_stays_prevented(): void {
		$this->enable( array( $this->plugin_rule( 'mistral', 'mistral-large' ) ) );
		$this->open_circuit( 'openai' );
		$builder = new UnderpassPromptStub();

		$this->assertTrue( Underpass::maybe_failover( true, $builder ) );
		$this->assertSame( array(), $builder->providers );
		$this->assertSame( 0, Underpass::failover_count() );
	}

	public function test_healthy_provider_never_fails_over(): void {
		$this->enable( array( $this->plugin_rule( 'mistral', 'mistral-large' ) ) );
		Circuit_Breaker::save_settings( array( 'enabled' => true ) );
		$this->seed_allow( 'openai', 'hello' );
		$builder = new UnderpassPromptStub();

		$this->assertFalse( Underpass::maybe_failover( false, $builder ) );
		$this->assertSame( array(), $builder->providers );
		$this->assertSame( 'openai', $this->last_log()['provider'] );
		$this->assertArrayNotHasKey( 'underpass', $this->last_log() );
	}

	public function test_half_open_is_not_down(): void {
		$this->enable( array( $this->plugin_rule( 'mistral', 'mistral-large' ) ) );
		Circuit_Breaker::save_settings( array( 'enabled' => true ) );
		Circuit_Breaker::save_state_map(
			array(
				'openai' => array(
					'state'  => Circuit_Breaker::STATE_HALF_OPEN,
					'manual' => true,
				),
			)
		);
		$builder = new UnderpassPromptStub();

		$this->assertFalse( Underpass::maybe_failover( false, $builder ) );
		$this->assertSame( array(), $builder->providers );
	}

	public function test_circuit_open_serves_backup_and_keeps_mistral_rates(): void {
		Residency::save( array( 'region' => Residency::REGION_EU ) );
		$this->enable( array( $this->plugin_rule( 'mistral', 'mistral-large' ) ) );
		$this->open_circuit( 'openai' );
		$this->seed_allow( 'openai', 'hello' );
		$this->snapshot( 'hello' );
		$builder = new UnderpassPromptStub();

		$this->assertFalse( Underpass::maybe_failover( false, $builder ) );
		$this->assertSame( array( 'mistral' ), $builder->providers );
		$this->assertSame( array( array( 'mistral', 'mistral-large' ) ), $builder->models );

		$row = $this->last_log();
		$this->assertSame( 'allow', $row['decision'] );
		$this->assertSame( 'mistral', $row['provider'] );
		$this->assertSame( 'mistral-large', $row['model'] );
		$this->assertTrue( $row['underpass'] );
		$this->assertSame( 'openai', $row['underpass_from'] );
		$this->assertSame( Underpass::SIGNAL_CIRCUIT, $row['underpass_signal'] );
		$expected = Cost::rates_from_policy( Policy::get_policy(), 'mistral' );
		$openai   = Cost::rates_from_policy( Policy::get_policy(), 'openai' );
		$this->assertSame( $expected, $row['underpass_rates'] );
		$this->assertNotSame( $openai, $row['underpass_rates'] );
		$this->assertSame( 3.5, $row['underpass_rates']['input_per_m'] );
		$badge = Underpass::badge_html( $row );
		$this->assertStringContainsString( 'Sent to backup', $badge );
		$this->assertStringContainsString( 'mistral', $badge );
		$this->assertSame( 1, Underpass::failover_count() );
	}

	public function test_weather_major_is_a_down_signal_and_disabled_weather_is_not(): void {
		$this->enable( array( $this->plugin_rule( 'mistral', 'mistral-large' ) ) );
		Weather::put_state(
			array(
				'enabled'   => false,
				'providers' => array(
					'openai' => array(
						'indicator' => Weather::INDICATOR_MAJOR,
					),
				),
			)
		);
		$builder = new UnderpassPromptStub();
		$this->assertFalse( Underpass::maybe_failover( false, $builder ) );
		$this->assertSame( array(), $builder->providers );

		Weather::put_state(
			array(
				'enabled'   => true,
				'providers' => array(
					'openai' => array(
						'indicator' => Weather::INDICATOR_DEGRADED,
					),
				),
			)
		);
		$this->seed_allow( 'openai', 'hello' );
		$this->snapshot( 'hello' );
		$builder = new UnderpassPromptStub();
		$this->assertFalse( Underpass::maybe_failover( false, $builder ) );
		$this->assertSame( Underpass::SIGNAL_WEATHER, $this->last_log()['underpass_signal'] );
		$this->assertSame( 'mistral', $this->last_log()['provider'] );
	}

	public function test_backup_that_is_down_is_not_used(): void {
		$this->enable( array( $this->plugin_rule( 'mistral', 'mistral-large' ) ) );
		$this->open_circuit( 'openai' );
		$this->open_circuit( 'mistral' );
		$this->seed_allow( 'openai', 'hello' );
		$builder = new UnderpassPromptStub();

		$this->assertFalse( Underpass::maybe_failover( false, $builder ) );
		$this->assertSame( array(), $builder->providers );
		$this->assertSame( 'openai', $this->last_log()['provider'] );
		$this->assertSame( 'allow', $this->last_log()['decision'] );
		$this->assertSame( 0, Underpass::failover_count() );
	}

	public function test_eu_residency_denies_us_backup_with_a_receipt(): void {
		Residency::save( array( 'region' => Residency::REGION_EU ) );
		$this->enable( array( $this->plugin_rule( 'anthropic', 'claude-sonnet' ) ) );
		$this->open_circuit( 'openai' );
		$this->seed_allow( 'openai', 'hello' );
		$this->snapshot( 'hello' );
		$builder = new UnderpassPromptStub();

		$this->assertTrue( Underpass::maybe_failover( false, $builder ) );
		$this->assertSame( array( 'anthropic' ), $builder->providers );
		$row = $this->last_log();
		$this->assertSame( 'deny', $row['decision'] );
		$this->assertSame( 'residency', $row['denial_reason'] );
		$this->assertSame( 'anthropic', $row['provider'] );
		$this->assertNotSame( '', (string) ( $row[ Deny_Receipt::ROW_KEY ] ?? '' ) );
		$this->assertSame( 0, Underpass::failover_count() );
		$this->assertSame( '', Underpass::badge_html( $row ) );
	}

	public function test_policy_deny_on_the_backup_screen_denies(): void {
		$this->enable( array( $this->plugin_rule( 'mistral', 'mistral-large' ) ) );
		$this->open_circuit( 'openai' );
		Policy::set_plugin_rule( self::PLUGIN, 'deny' );
		$this->seed_allow( 'openai', 'hello' );
		$this->snapshot( 'hello' );

		$this->assertTrue( Underpass::maybe_failover( false, new UnderpassPromptStub() ) );
		$row = $this->last_log();
		$this->assertSame( 'deny', $row['decision'] );
		$this->assertSame( 'plugin', $row['denial_reason'] );
		$this->assertNotSame( '', (string) ( $row[ Deny_Receipt::ROW_KEY ] ?? '' ) );
		$this->assertSame( 0, Underpass::failover_count() );
	}

	public function test_keyscan_denies_and_does_not_store_the_raw_key(): void {
		$this->enable( array( $this->plugin_rule( 'mistral', 'mistral-large' ) ) );
		$this->open_circuit( 'openai' );
		$this->seed_allow( 'openai', 'prefix ' . self::KEY . ' suffix' );
		$this->snapshot( 'prefix ' . self::KEY . ' suffix' );

		$this->assertTrue( Underpass::maybe_failover( false, new UnderpassPromptStub() ) );
		$stored = wp_json_encode( get_option( Plugin::LOG_OPTION_KEY ) );
		$this->assertIsString( $stored );
		$this->assertStringNotContainsString( self::KEY, $stored );
		$row = $this->last_log();
		$this->assertSame( 'deny', $row['decision'] );
		$this->assertSame( Underpass::REASON_KEYSCAN, $row['denial_reason'] );
		$this->assertArrayNotHasKey( 'prompt_preview', $row );
		$this->assertSame( 0, Underpass::failover_count() );
	}

	public function test_plugin_rule_wins_over_family_rule(): void {
		$this->enable(
			array(
				$this->family_rule( 'text', 'anthropic', 'claude-sonnet' ),
				$this->plugin_rule( 'mistral', 'mistral-large' ),
			)
		);
		$this->open_circuit( 'openai' );
		$this->seed_allow( 'openai', 'hello' );
		$this->snapshot( 'hello' );

		$this->assertFalse( Underpass::maybe_failover( false, new UnderpassPromptStub() ) );
		$this->assertSame( 'mistral', $this->last_log()['provider'] );
	}

	public function test_family_rule_used_when_no_plugin_rule(): void {
		$this->enable( array( $this->family_rule( 'text', 'mistral', 'mistral-large' ) ) );
		$this->open_circuit( 'openai' );
		$this->seed_allow( 'openai', 'hello' );
		$this->snapshot( 'hello' );

		$this->assertFalse( Underpass::maybe_failover( false, new UnderpassPromptStub() ) );
		$this->assertSame( 'mistral', $this->last_log()['provider'] );
	}

	public function test_second_save_does_not_rewrite_the_option_or_policy(): void {
		$policy_before = get_option( Plugin::OPTION_KEY );
		$settings      = array(
			'enabled' => true,
			'rules'   => array( $this->plugin_rule( 'mistral', 'mistral-large' ) ),
		);
		$this->assertTrue( Underpass::save_settings( $settings ) );
		$stored         = get_option( Underpass::SETTINGS_OPTION );
		$stored['junk'] = 'keep-me';
		update_option( Underpass::SETTINGS_OPTION, $stored );

		$this->assertTrue( Underpass::save_settings( $settings ) );
		$after = get_option( Underpass::SETTINGS_OPTION );
		$this->assertSame( 'keep-me', $after['junk'] );
		$this->assertSame( $policy_before, get_option( Plugin::OPTION_KEY ) );
	}

	public function test_unknown_provider_never_fails_over(): void {
		$this->enable( array( $this->plugin_rule( 'mistral', 'mistral-large' ) ) );
		$this->open_circuit( 'openai' );
		Underpass::set_test_snapshot(
			array(
				'provider'          => 'unknown',
				'model'             => 'gpt-4o',
				'operation'         => 'generate_text',
				'capability_family' => 'text',
				'plugin'            => self::PLUGIN,
				'prompt_preview'    => 'hello',
			)
		);
		$builder = new UnderpassPromptStub();

		$this->assertFalse( Underpass::maybe_failover( false, $builder ) );
		$this->assertSame( array(), $builder->providers );
	}

	public function test_wordpress_72_parent_provider_still_fails_over(): void {
		$this->enable( array( $this->plugin_rule( 'mistral', 'mistral-large' ) ) );
		$this->open_circuit( 'openai' );
		$this->seed_allow( 'openai', 'hello' );
		Underpass::set_test_snapshot( null );
		$builder = new UnderpassChildBuilder( 'openai' );

		$this->assertFalse( ( new \ReflectionClass( $builder ) )->hasProperty( 'builder' ) );
		$this->assertFalse( Underpass::maybe_failover( false, $builder ) );
		$this->assertSame( 'mistral', $this->last_log()['provider'] );
		$this->assertTrue( $this->last_log()['underpass'] );
	}

	public function test_badge_payload_skips_a_direct_call_to_the_same_backup(): void {
		$direct_ts = self::NOW;
		$fail_ts   = self::NOW + 60;
		update_option(
			Plugin::LOG_OPTION_KEY,
			array(
				array(
					'ts'        => $direct_ts,
					'decision'  => 'allow',
					'provider'  => 'mistral',
					'plugin'    => self::PLUGIN,
					'operation' => 'generate_text',
				),
				array(
					'ts'             => $fail_ts,
					'decision'       => 'allow',
					'provider'       => 'mistral',
					'plugin'         => self::PLUGIN,
					'operation'      => 'generate_text',
					'underpass'      => true,
					'underpass_from' => 'openai',
				),
			)
		);

		$payload = Underpass::badge_payload();
		$this->assertCount( 1, $payload );
		$this->assertSame( wp_date( 'Y-m-d H:i:s', $fail_ts ), $payload[0]['time'] );
		$this->assertNotSame( wp_date( 'Y-m-d H:i:s', $direct_ts ), $payload[0]['time'] );
		$this->assertSame( self::PLUGIN, $payload[0]['plugin'] );
		$this->assertSame( 'mistral', $payload[0]['provider'] );
		$this->assertStringContainsString( 'Sent to backup', $payload[0]['html'] );

		$_GET['page'] = 'handl-aicac-activity';
		ob_start();
		Underpass::maybe_inject_activity();
		$html = (string) ob_get_clean();
		unset( $_GET['page'] );

		$this->assertStringContainsString( wp_date( 'Y-m-d H:i:s', $fail_ts ), $html );
		$this->assertStringNotContainsString( wp_date( 'Y-m-d H:i:s', $direct_ts ), $html );
		$this->assertStringNotContainsString( 'indexOf', $html );
		$this->assertStringContainsString( 'time!==r.time', $html );
		$this->assertStringContainsString( 'provider!==r.provider', $html );
		$this->assertStringContainsString( '===r.plugin', $html );
	}

	/**
	 * @param list<array{scope:string,key:string,provider:string,model:string}> $rules Rules.
	 */
	private function enable( array $rules ): void {
		Underpass::save_settings(
			array(
				'enabled' => true,
				'rules'   => $rules,
			)
		);
	}

	/**
	 * @return array{scope:string,key:string,provider:string,model:string}
	 */
	private function plugin_rule( string $provider, string $model ): array {
		return array(
			'scope'    => Underpass::SCOPE_PLUGIN,
			'key'      => self::PLUGIN,
			'provider' => $provider,
			'model'    => $model,
		);
	}

	/**
	 * @return array{scope:string,key:string,provider:string,model:string}
	 */
	private function family_rule( string $family, string $provider, string $model ): array {
		return array(
			'scope'    => Underpass::SCOPE_FAMILY,
			'key'      => $family,
			'provider' => $provider,
			'model'    => $model,
		);
	}

	private function open_circuit( string $provider ): void {
		Circuit_Breaker::save_settings( array( 'enabled' => true ) );
		$map             = Circuit_Breaker::get_state_map();
		$map[ $provider ] = array(
			'state'     => Circuit_Breaker::STATE_OPEN,
			'manual'    => true,
			'opened_ts' => self::NOW,
		);
		Circuit_Breaker::save_state_map( $map );
	}

	private function seed_allow( string $provider, string $preview ): void {
		update_option(
			Plugin::LOG_OPTION_KEY,
			array(
				array(
					'ts'             => Underpass::now(),
					'decision'       => 'allow',
					'provider'       => $provider,
					'model'          => 'gpt-4o',
					'plugin'         => self::PLUGIN,
					'operation'      => 'generate_text',
					'prompt_preview' => $preview,
				),
			)
		);
	}

	private function snapshot( string $preview ): void {
		Underpass::set_test_snapshot(
			array(
				'provider'          => 'openai',
				'model'             => 'gpt-4o',
				'operation'         => 'generate_text',
				'capability_family' => 'text',
				'plugin'            => self::PLUGIN,
				'prompt_preview'    => $preview,
			)
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function last_log(): array {
		$log = get_option( Plugin::LOG_OPTION_KEY, array() );
		$this->assertIsArray( $log );
		$this->assertNotEmpty( $log );
		$last = $log[ count( $log ) - 1 ];
		$this->assertIsArray( $last );

		return $last;
	}
}
