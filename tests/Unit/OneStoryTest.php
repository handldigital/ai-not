<?php
/**
 * Unit tests for sample-data and setup labels (AICAC-ONE-STORY / #540).
 *
 * @package HandL_AICAC
 */

declare(strict_types=1);

namespace HandL\AICAC\Tests\Unit;

use HandL\AICAC\Adminbar;
use HandL\AICAC\Caps;
use HandL\AICAC\Dashboard_Widget;
use HandL\AICAC\Demo_Mode;
use HandL\AICAC\Onboarding;
use HandL\AICAC\Plugin;
use PHPUnit\Framework\TestCase;

final class OneStoryTest extends TestCase {

	private const NOW = 1_700_050_000;

	private const OFF_LINE = 'Activity logging is off. Turn it on to see 24-hour totals.';

	private const SAMPLE_LINE = 'Sample rows are a preview and are not counted. Logging is off for real calls.';

	protected function setUp(): void {
		$GLOBALS['handl_aicac_test_options']    = array();
		$GLOBALS['handl_aicac_test_transients'] = array();
		$GLOBALS['handl_aicac_test_caps']       = array(
			Caps::MANAGE => true,
			Caps::VIEW   => true,
		);
	}

	protected function tearDown(): void {
		unset(
			$GLOBALS['handl_aicac_test_options'],
			$GLOBALS['handl_aicac_test_transients'],
			$GLOBALS['handl_aicac_test_caps']
		);
	}

	private function badge( array $log ): string {
		return Adminbar::build_snapshot( array(), $log, array(), false, self::NOW )['badge'];
	}

	private function widget( array $policy ): string {
		ob_start();
		Dashboard_Widget::render_html( Dashboard_Widget::get_snapshot( $policy, self::NOW ), $policy );

		return (string) ob_get_clean();
	}

	private function real_deny(): array {
		return array(
			'ts'       => self::NOW - 10,
			'decision' => 'deny',
			'plugin'   => 'acme/acme.php',
		);
	}

	public function test_badge_with_sample_rows_says_they_are_not_counted(): void {
		$sample = Demo_Mode::sample_rows( self::NOW );
		$this->assertSame( 'AI Access · 0 blocked today (sample data not counted)', $this->badge( $sample ) );

		$sample[] = $this->real_deny();
		$this->assertSame( 'AI Access · 1 blocked today (sample data not counted)', $this->badge( $sample ) );
	}

	public function test_real_data_keeps_current_badge_and_widget_text(): void {
		$this->assertSame( 'AI Access · 1 blocked today', $this->badge( array( $this->real_deny() ) ) );

		update_option( Plugin::LOG_OPTION_KEY, array( $this->real_deny() ) );
		$html = $this->widget( array() );
		$this->assertStringContainsString( self::OFF_LINE, $html );
		$this->assertStringNotContainsString( 'Sample rows', $html );
		$this->assertStringNotContainsString( 'setup not finished', $html );
		$this->assertStringContainsString( 'Enforce</span></p>', $html );
	}

	public function test_snapshot_flags_sample_rows_with_logging_on_and_off(): void {
		$sample = Demo_Mode::sample_rows( self::NOW );
		foreach ( array( array(), array( 'log_enabled' => true ) ) as $policy ) {
			$this->assertTrue( Dashboard_Widget::build_snapshot( $policy, $sample, self::NOW )['sample'] );
			$this->assertFalse( Dashboard_Widget::build_snapshot( $policy, array( $this->real_deny() ), self::NOW )['sample'] );
		}
	}

	public function test_widget_with_logging_on_excludes_sample_rows(): void {
		$policy = array( 'log_enabled' => true );
		Demo_Mode::seed( self::NOW );
		$html = $this->widget( $policy );
		$this->assertStringContainsString( 'No AI activity in the last 24 hours (sample data not counted).', $html );
		$this->assertStringNotContainsString( 'Top plugins', $html );

		$log   = get_option( Plugin::LOG_OPTION_KEY, array() );
		$log[] = $this->real_deny();
		update_option( Plugin::LOG_OPTION_KEY, $log );
		Dashboard_Widget::bust_cache();

		$html = $this->widget( $policy );
		$this->assertStringContainsString( '1 AI Client call</li>', $html );
		$this->assertStringContainsString( '1 blocked call (sample data not counted)</li>', $html );
		$this->assertSame( 'AI Access · 1 blocked today (sample data not counted)', $this->badge( $log ) );
	}

	public function test_widget_labels_clear_on_next_load_after_removing_sample_data(): void {
		Demo_Mode::seed( self::NOW );
		$html = $this->widget( array() );
		$this->assertStringContainsString( self::SAMPLE_LINE, $html );
		$this->assertStringNotContainsString( self::OFF_LINE, $html );
		$this->assertStringContainsString( 'Open Activity', $html );

		Demo_Mode::remove();
		$html = $this->widget( array() );
		$this->assertStringContainsString( self::OFF_LINE, $html );
		$this->assertStringNotContainsString( self::SAMPLE_LINE, $html );
		$this->assertStringNotContainsString( 'sample data', $this->badge( array() ) );
	}

	public function test_setup_unfinished_only_for_eligible_incomplete_installs(): void {
		$state = static function ( string $status, bool $eligible = true ): array {
			return array(
				'status'   => $status,
				'eligible' => $eligible,
			);
		};
		$this->assertTrue( Dashboard_Widget::is_setup_unfinished( $state( Onboarding::STATUS_ACTIVE ) ) );
		$this->assertFalse( Dashboard_Widget::is_setup_unfinished( $state( Onboarding::STATUS_DISMISSED ) ) );
		$this->assertFalse( Dashboard_Widget::is_setup_unfinished( $state( Onboarding::STATUS_COMPLETE ) ) );
		$this->assertFalse( Dashboard_Widget::is_setup_unfinished( $state( Onboarding::STATUS_INELIGIBLE, false ) ) );
		$this->assertFalse( Dashboard_Widget::is_setup_unfinished( null ) );
	}

	public function test_widget_links_unfinished_setup_and_does_not_write_the_option(): void {
		$this->assertStringNotContainsString( 'setup not finished', $this->widget( array() ) );
		$this->assertNull( get_option( Onboarding::OPTION_KEY, null ) );

		update_option(
			Onboarding::OPTION_KEY,
			array(
				'status'   => Onboarding::STATUS_ACTIVE,
				'eligible' => true,
			)
		);
		$html = $this->widget( array() );
		$this->assertStringContainsString( 'handl_aicac_onboard=1', $html );
		$this->assertStringContainsString( 'setup not finished</a>', $html );

		$GLOBALS['handl_aicac_test_caps'][ Caps::MANAGE ] = false;
		$html = $this->widget( array() );
		$this->assertStringContainsString( ' · setup not finished</p>', $html );
		$this->assertStringNotContainsString( 'handl_aicac_onboard=1', $html );
	}
}
