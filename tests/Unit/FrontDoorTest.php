<?php
/**
 * AICAC-FRONT-DOOR (#532): Plugins-row link and one-shot activation redirect.
 *
 * @package HandL_AICAC
 */

declare(strict_types=1);

namespace HandL\AICAC\Tests\Unit;

use HandL\AICAC\Front_Door;
use HandL\AICAC\Onboarding;
use HandL\AICAC\Plugin;
use PHPUnit\Framework\TestCase;

final class FrontDoorTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->reset_request();
		Front_Door::reset_for_tests();
		$GLOBALS['handl_aicac_test_user_id'] = 7;
		$GLOBALS['handl_aicac_test_current_user_can'] = true;
		$GLOBALS['handl_aicac_test_is_admin'] = true;
		delete_option( Onboarding::OPTION_KEY );
		delete_option( Plugin::OPTION_KEY );
	}

	protected function tearDown(): void {
		$this->reset_request();
		Front_Door::reset_for_tests();
		delete_option( Onboarding::OPTION_KEY );
		delete_option( Plugin::OPTION_KEY );
		parent::tearDown();
	}

	public function test_plugins_row_link_opens_wizard_until_setup_is_finished(): void {
		$this->seed_onboard( Onboarding::STATUS_ACTIVE, true );

		$links = Front_Door::filter_action_links( array( 'deactivate' => '<a href="https://example.test/deactivate">Deactivate</a>' ) );

		$this->assertArrayHasKey( Front_Door::LINK_KEY, $links );
		$this->assertStringContainsString( '>Settings<', $links[ Front_Door::LINK_KEY ] );
		$this->assertStringContainsString( 'handl_aicac_onboard=1', $links[ Front_Door::LINK_KEY ] );
		$this->assertStringContainsString( 'page=handl-aicac', $links[ Front_Door::LINK_KEY ] );
		$this->assertSame( Front_Door::LINK_KEY, array_key_first( $links ) );
	}

	public function test_dismissed_setup_still_opens_the_wizard(): void {
		$this->seed_onboard( Onboarding::STATUS_DISMISSED, true );

		$this->assertStringContainsString( 'handl_aicac_onboard=1', Front_Door::destination_url() );
	}

	public function test_ineligible_upgrade_opens_dashboard_not_the_wizard(): void {
		$this->seed_onboard( Onboarding::STATUS_INELIGIBLE, false );

		$url = Front_Door::destination_url();

		$this->assertStringContainsString( 'page=handl-aicac', $url );
		$this->assertStringNotContainsString( 'handl_aicac_onboard', $url );
	}

	public function test_plugins_row_link_opens_dashboard_after_setup(): void {
		$this->seed_onboard( Onboarding::STATUS_COMPLETE, true );

		$links = Front_Door::filter_action_links( array() );
		$url = Front_Door::destination_url();

		$this->assertStringContainsString( 'page=handl-aicac', $links[ Front_Door::LINK_KEY ] );
		$this->assertStringNotContainsString( 'handl_aicac_onboard', $url );
		$this->assertStringNotContainsString( 'handl_aicac_onboard', $links[ Front_Door::LINK_KEY ] );
	}

	public function test_link_hidden_when_person_cannot_open_the_screen(): void {
		$GLOBALS['handl_aicac_test_current_user_can'] = false;
		$this->seed_onboard( Onboarding::STATUS_ACTIVE, true );

		$links = Front_Door::filter_action_links( array( 'deactivate' => 'x' ) );

		$this->assertArrayNotHasKey( Front_Door::LINK_KEY, $links );
	}

	public function test_single_admin_activation_redirects_once_to_the_wizard(): void {
		$this->seed_onboard( Onboarding::STATUS_ACTIVE, true );

		Front_Door::on_activate();
		$this->assertTrue( $this->flag_present() );

		Front_Door::maybe_redirect();

		$this->assertStringContainsString( 'handl_aicac_onboard=1', Front_Door::last_redirect() );
		$this->assertFalse( $this->flag_present() );

		Front_Door::maybe_redirect();
		$this->assertStringContainsString( 'handl_aicac_onboard=1', Front_Door::last_redirect() );
		$this->assertFalse( $this->flag_present() );
	}

	public function test_reload_does_not_redirect_again(): void {
		$this->seed_onboard( Onboarding::STATUS_ACTIVE, true );
		Front_Door::on_activate();
		Front_Door::maybe_redirect();
		$first = Front_Door::last_redirect();

		Front_Door::reset_for_tests();
		$GLOBALS['handl_aicac_test_is_admin'] = true;
		Front_Door::maybe_redirect();

		$this->assertSame( '', Front_Door::last_redirect() );
		$this->assertNotSame( '', $first );
	}

	public function test_reactivate_on_configured_site_lands_on_dashboard_and_policy_is_unchanged(): void {
		$policy = array(
			'mode'  => 'enforce',
			'rules' => array( 'seo/seo.php' => 'allow' ),
		);
		update_option( Plugin::OPTION_KEY, $policy, false );
		$this->seed_onboard( Onboarding::STATUS_COMPLETE, true );
		$before = get_option( Plugin::OPTION_KEY );

		Front_Door::on_activate();
		Front_Door::maybe_redirect();

		$this->assertSame( $before, get_option( Plugin::OPTION_KEY ) );
		$this->assertStringContainsString( 'page=handl-aicac', Front_Door::last_redirect() );
		$this->assertStringNotContainsString( 'handl_aicac_onboard', Front_Door::last_redirect() );
	}

	public function test_bulk_activation_does_not_arm_or_redirect(): void {
		$_REQUEST['action'] = 'activate-selected';
		$_POST['checked'] = array( 'handl/plugin.php', 'other/other.php' );

		Front_Door::on_activate();

		$this->assertFalse( $this->flag_present() );
		$this->assertSame( '', Front_Door::last_redirect() );
	}

	public function test_bulk_followup_clears_a_flag_without_redirecting(): void {
		$this->arm();
		$_GET['activate-multi'] = 'true';

		Front_Door::maybe_redirect();

		$this->assertSame( '', Front_Door::last_redirect() );
		$this->assertFalse( $this->flag_present() );
	}

	public function test_network_activation_leaves_no_flag(): void {
		$GLOBALS['handl_aicac_test_is_network_admin'] = true;

		Front_Door::on_activate();

		$this->assertFalse( $this->flag_present() );
	}

	public function test_wp_cli_activation_leaves_no_flag(): void {
		$GLOBALS['handl_aicac_test_wp_cli'] = true;

		Front_Door::on_activate();

		$this->assertFalse( $this->flag_present() );
		Front_Door::maybe_redirect();
		$this->assertSame( '', Front_Door::last_redirect() );
	}

	public function test_ajax_activate_plugin_arms_and_the_next_admin_page_redirects_once(): void {
		$this->seed_onboard( Onboarding::STATUS_ACTIVE, true );
		$GLOBALS['handl_aicac_test_doing_ajax'] = true;
		$_REQUEST['action'] = 'activate-plugin';

		Front_Door::on_activate();
		Front_Door::maybe_redirect();

		$this->assertTrue( $this->flag_present() );
		$this->assertSame( '', Front_Door::last_redirect() );

		unset( $GLOBALS['handl_aicac_test_doing_ajax'] );
		$GLOBALS['handl_aicac_test_is_admin'] = true;
		Front_Door::maybe_redirect();

		$this->assertStringContainsString( 'handl_aicac_onboard=1', Front_Door::last_redirect() );
		$this->assertFalse( $this->flag_present() );

		$first = Front_Door::last_redirect();
		Front_Door::maybe_redirect();
		$this->assertSame( $first, Front_Door::last_redirect() );
		$this->assertFalse( $this->flag_present() );
	}

	public function test_other_ajax_action_leaves_no_flag(): void {
		$GLOBALS['handl_aicac_test_doing_ajax'] = true;
		$_REQUEST['action'] = 'heartbeat';

		Front_Door::on_activate();

		$this->assertFalse( $this->flag_present() );
		$this->assertSame( '', Front_Door::last_redirect() );
	}

	public function test_flag_older_than_an_hour_is_cleared_without_a_redirect(): void {
		$now = 1_700_000_000;
		$GLOBALS['handl_aicac_test_now'] = $now;
		update_option(
			Front_Door::OPTION_KEY,
			array(
				'user' => 7,
				'at'   => $now - Front_Door::TTL - 1,
			),
			false
		);

		Front_Door::maybe_redirect();

		$this->assertSame( '', Front_Door::last_redirect() );
		$this->assertFalse( $this->flag_present() );
	}

	public function test_rest_activation_leaves_no_flag(): void {
		$GLOBALS['handl_aicac_test_rest_request'] = true;

		Front_Door::on_activate();

		$this->assertFalse( $this->flag_present() );
	}

	public function test_cron_activation_leaves_no_flag(): void {
		$GLOBALS['handl_aicac_test_doing_cron'] = true;

		Front_Door::on_activate();

		$this->assertFalse( $this->flag_present() );
	}

	public function test_no_redirect_when_person_cannot_open_the_screen(): void {
		$this->seed_onboard( Onboarding::STATUS_ACTIVE, true );
		$this->arm();
		$GLOBALS['handl_aicac_test_current_user_can'] = false;

		Front_Door::maybe_redirect();

		$this->assertSame( '', Front_Door::last_redirect() );
		$this->assertFalse( $this->flag_present() );
	}

	public function test_ajax_followup_does_not_consume_the_flag(): void {
		$this->arm();
		$GLOBALS['handl_aicac_test_doing_ajax'] = true;

		Front_Door::maybe_redirect();

		$this->assertTrue( $this->flag_present() );
		$this->assertSame( '', Front_Door::last_redirect() );
	}

	public function test_other_admin_does_not_take_the_redirect(): void {
		$this->arm();
		$GLOBALS['handl_aicac_test_user_id'] = 9;

		Front_Door::maybe_redirect();

		$this->assertSame( '', Front_Door::last_redirect() );
		$this->assertTrue( $this->flag_present() );
	}

	public function test_init_registers_the_plugins_row_hook(): void {
		$GLOBALS['handl_aicac_test_added_filters'] = array();
		$GLOBALS['handl_aicac_test_added_actions'] = array();
		Front_Door::reset_for_tests();

		Front_Door::init();

		$hook = 'plugin_action_links_' . Front_Door::plugin_basename();
		$this->assertContains( 'admin_init', $GLOBALS['handl_aicac_test_added_actions'] );
		$this->assertContains( $hook, $GLOBALS['handl_aicac_test_added_filters'] );
	}

	public function test_label_is_the_existing_settings_string(): void {
		$this->assertSame( 'Settings', Front_Door::LINK_LABEL );
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-handl-aicac-front-door.php' );
		$this->assertStringContainsString( "esc_html__( 'Settings', 'handl-ai-connector-access-control' )", $source );
		$this->assertStringNotContainsString( 'esc_html__( self::LINK_LABEL', $source );
	}

	public function test_wiring_is_one_line_each_and_readme_free(): void {
		$root = dirname( __DIR__, 2 );
		$main = (string) file_get_contents( $root . '/handl-ai-connector-access-control.php' );
		$plugin = (string) file_get_contents( $root . '/includes/class-handl-aicac-plugin.php' );
		$bootstrap = (string) file_get_contents( $root . '/tests/bootstrap.php' );
		$readme = (string) file_get_contents( $root . '/readme.txt' );

		$this->assertSame( 1, substr_count( $main, 'Front_Door::on_activate()' ) );
		$this->assertSame( 1, substr_count( $plugin, 'class-handl-aicac-front-door.php' ) );
		$this->assertSame( 1, substr_count( $bootstrap, 'class-handl-aicac-front-door.php' ) );
		$this->assertStringNotContainsString( 'front-door', strtolower( $readme ) );
		$this->assertStringNotContainsString( 'Front_Door', $readme );
	}

	private function seed_onboard( string $status, bool $eligible ): void {
		update_option(
			Onboarding::OPTION_KEY,
			array(
				'status'   => $status,
				'eligible' => $eligible,
				'step'     => 1,
			),
			false
		);
	}

	private function arm(): void {
		update_option(
			Front_Door::OPTION_KEY,
			array(
				'user' => 7,
				'at'   => isset( $GLOBALS['handl_aicac_test_now'] ) ? (int) $GLOBALS['handl_aicac_test_now'] : time(),
			),
			false
		);
	}

	private function flag_present(): bool {
		return is_array( get_option( Front_Door::OPTION_KEY, null ) );
	}

	private function reset_request(): void {
		unset(
			$_GET['activate-multi'],
			$_GET['action'],
			$_REQUEST['action'],
			$_REQUEST['action2'],
			$_REQUEST['networkwide'],
			$_POST['checked'],
			$GLOBALS['handl_aicac_test_wp_cli'],
			$GLOBALS['handl_aicac_test_doing_ajax'],
			$GLOBALS['handl_aicac_test_rest_request'],
			$GLOBALS['handl_aicac_test_doing_cron'],
			$GLOBALS['handl_aicac_test_is_network_admin'],
			$GLOBALS['handl_aicac_test_is_admin'],
			$GLOBALS['handl_aicac_test_user_id'],
			$GLOBALS['handl_aicac_test_current_user_can'],
			$GLOBALS['handl_aicac_test_now']
		);
	}
}
