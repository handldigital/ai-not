<?php
/**
 * AICAC-SIGNPOST (#521).
 *
 * @package HandL_AICAC
 */

declare(strict_types=1);

namespace HandL\AICAC\Tests\Unit;

use HandL\AICAC\Alert_Snooze;
use HandL\AICAC\Plugin;
use HandL\AICAC\Signpost;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../stubs/wp-admin-escape.php';

final class SignpostTest extends TestCase {

	private const PLUGIN = 'connector/plugin.php';

	private const NOW = 1791800000;

	private const OPENAI = 'https://api.openai.com/v1/chat/completions';

	private const ANTHROPIC = 'https://api.anthropic.com/v1/messages';

	private const GEMINI = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-pro:generateContent';

	private const PATH = '/pricing/secret-page';

	private const QUERY = 'utm=secret-query';

	private const REPLY_WORD = 'codename-reply-text';

	/** @var list<array{to:string,subject:string,message:string}> */
	private static array $mails = array();

	protected function setUp(): void {
		parent::setUp();
		self::$mails = array();
		$GLOBALS['handl_aicac_test_options']          = array();
		$GLOBALS['handl_aicac_test_current_user_can'] = true;
		$GLOBALS['handl_aicac_test_plugins']          = array(
			self::PLUGIN => array(
				'Name'    => 'Connector',
				'Version' => '1.0.0',
			),
		);
		$GLOBALS['handl_aicac_wp_mail'] = static function ( $to, $subject, $message ) {
			self::$mails[] = array(
				'to'      => (string) $to,
				'subject' => (string) $subject,
				'message' => (string) $message,
			);
			return true;
		};
		$_POST = array();
		Signpost::reset_for_tests();
		Signpost::set_test_now( self::NOW );
		Signpost::set_test_plugin( self::PLUGIN );
		delete_option( Plugin::OPTION_KEY );
		delete_option( Alert_Snooze::OPTION_KEY );
		update_option( 'admin_email', 'admin@example.com' );
	}

	protected function tearDown(): void {
		$_POST = array();
		$GLOBALS['handl_aicac_test_options'] = array();
		$GLOBALS['handl_aicac_test_plugins'] = array();
		unset( $GLOBALS['handl_aicac_wp_mail'] );
		delete_option( Plugin::OPTION_KEY );
		delete_option( Alert_Snooze::OPTION_KEY );
		Signpost::reset_for_tests();
		parent::tearDown();
	}

	/**
	 * @param mixed $body Response body.
	 * @return array<string,mixed>
	 */
	private function response( $body ): array {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
		);
	}

	/**
	 * @param mixed  $body Body.
	 * @param string $url  Request URL.
	 * @return mixed
	 */
	private function observe( $body, string $url ) {
		$resp = $this->response( $body );
		$copy = $resp;
		Signpost::on_http_api_debug( $resp, 'response', 'WpOrg\Requests\Requests', array( 'timeout' => 5 ), $url );
		$out = Signpost::on_http_response( $resp, array( 'timeout' => 5 ), $url );
		$this->assertSame( $copy, $out );
		$this->assertSame( $copy, $resp );

		return $out;
	}

	private function enable(): void {
		Signpost::save_settings( array( 'enabled' => true ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function census(): array {
		$stored = get_option( Signpost::CENSUS_OPTION, array() );
		$this->assertIsArray( $stored );

		return $stored;
	}

	public function test_plugin_bootstrap_wires_signpost_readme_free(): void {
		$plugin = (string) file_get_contents( HANDL_AICAC_DIR . '/includes/class-handl-aicac-plugin.php' );
		$this->assertStringContainsString( 'class-handl-aicac-signpost.php', $plugin );
		$this->assertStringContainsString( 'Signpost::init()', $plugin );
		$boot = (string) file_get_contents( HANDL_AICAC_DIR . '/tests/bootstrap.php' );
		$this->assertStringContainsString( 'class-handl-aicac-signpost.php', $boot );
		$readme = (string) file_get_contents( HANDL_AICAC_DIR . '/readme.txt' );
		$this->assertStringNotContainsString( 'signpost', strtolower( $readme ) );
		foreach ( array(
			'class-handl-aicac-admin.php',
			'class-handl-aicac-policy.php',
			'class-handl-aicac-drift.php',
			'class-handl-aicac-quarantine.php',
		) as $file ) {
			$src = (string) file_get_contents( HANDL_AICAC_DIR . '/includes/' . $file );
			$this->assertStringNotContainsString( 'Signpost', $src, $file );
		}
	}

	public function test_off_records_nothing_and_untouched_save_is_byte_identical(): void {
		$this->assertFalse( Signpost::is_enabled() );
		$census = array(
			self::PLUGIN => array(
				'baselined' => true,
				'hosts'     => array(
					'kept.example' => array(
						'first_seen' => self::NOW,
						'last_seen'  => self::NOW,
						'count'      => 2,
						'expected'   => true,
					),
				),
				'your_site' => array(
					'first_seen' => self::NOW,
					'last_seen'  => self::NOW,
					'count'      => 1,
				),
			),
		);
		update_option( Signpost::CENSUS_OPTION, $census, false );
		$before_census   = get_option( Signpost::CENSUS_OPTION );
		$before_settings = get_option( Signpost::SETTINGS_OPTION, null );
		$before_policy   = get_option( Plugin::OPTION_KEY, null );

		$resp = $this->response( $this->openai( 'See https://competitor.example' . self::PATH . '?' . self::QUERY ) );
		$out  = Signpost::on_http_response( $resp, array(), self::OPENAI );
		$this->assertSame( $resp, $out );
		$this->assertSame( array(), self::$mails );
		$this->assertSame( $before_census, get_option( Signpost::CENSUS_OPTION ) );

		$_POST = array(
			'action'                  => Signpost::ACTION_SAVE,
			Signpost::POST_PRESENT    => '1',
		);
		Signpost::handle_save();
		$this->assertSame( $before_settings, get_option( Signpost::SETTINGS_OPTION, null ) );
		$this->assertSame( $before_census, get_option( Signpost::CENSUS_OPTION ) );
		$this->assertSame( $before_policy, get_option( Plugin::OPTION_KEY, null ) );
		$this->assertFalse( get_option( Signpost::SETTINGS_OPTION, false ) );
	}

	public function test_no_links_records_nothing(): void {
		$this->enable();
		$this->observe( $this->openai( 'No websites in this reply.' ), self::OPENAI );
		$this->assertFalse( get_option( Signpost::CENSUS_OPTION, false ) );
		$this->assertSame( array(), self::$mails );
	}

	public function test_first_links_are_baseline_and_repeat_does_not_alert(): void {
		$this->enable();
		$body = $this->openai(
			'See https://competitor.example' . self::PATH . '?' . self::QUERY
			. ' and https://docs.example' . self::PATH . '/other ' . self::REPLY_WORD
		);
		$this->observe( $body, self::OPENAI );
		$this->assertSame( array(), self::$mails );

		$row = $this->census()[ self::PLUGIN ];
		$this->assertTrue( $row['baselined'] );
		$this->assertArrayHasKey( 'competitor.example', $row['hosts'] );
		$this->assertArrayHasKey( 'docs.example', $row['hosts'] );
		$this->assertSame( 1, $row['hosts']['competitor.example']['count'] );
		$this->assertTrue( $row['hosts']['competitor.example']['expected'] );
		$this->assertStoredHasNoLeak( $this->census() );

		$again = $this->openai(
			'Again https://docs.example/other-path?x=1 then https://competitor.example/plans?y=2 ' . self::REPLY_WORD
		);
		$this->observe( $again, self::OPENAI . '?n=2' );
		$this->assertSame( array(), self::$mails );
		$keys = array_keys( $this->census()[ self::PLUGIN ]['hosts'] );
		sort( $keys );
		$this->assertSame( array( 'competitor.example', 'docs.example' ), $keys );
		$this->assertSame( 2, $this->census()[ self::PLUGIN ]['hosts']['docs.example']['count'] );
		$this->assertStoredHasNoLeak( $this->census() );
	}

	public function test_new_hostname_alerts_once_with_plugin_and_hostname_only(): void {
		$this->enable();
		$this->observe( $this->openai( 'Baseline https://known.example/start' ), self::OPENAI );
		$this->assertSame( array(), self::$mails );

		$this->observe(
			$this->openai( 'New https://fresh.example' . self::PATH . '?' . self::QUERY . ' ' . self::REPLY_WORD ),
			self::OPENAI . '?n=2'
		);
		$this->assertCount( 1, self::$mails );
		$mail = self::$mails[0];
		$this->assertStringContainsString( 'Connector', $mail['subject'] );
		$this->assertStringContainsString( 'fresh.example', $mail['subject'] );
		$this->assertStringContainsString( 'Connector', $mail['message'] );
		$this->assertStringContainsString( 'fresh.example', $mail['message'] );
		$this->assertStringNotContainsString( self::PATH, $mail['subject'] . $mail['message'] );
		$this->assertStringNotContainsString( self::QUERY, $mail['subject'] . $mail['message'] );
		$this->assertStringNotContainsString( self::REPLY_WORD, $mail['subject'] . $mail['message'] );
		$this->assertStringNotContainsString( self::PLUGIN, $mail['subject'] . $mail['message'] );

		$row = $this->census()[ self::PLUGIN ]['hosts']['fresh.example'];
		$this->assertSame( 1, $row['count'] );
		$this->assertFalse( $row['expected'] );
		$this->assertStoredHasNoLeak( $this->census() );

		$this->observe( $this->openai( 'Again https://fresh.example/another' . self::PATH ), self::OPENAI . '?n=3' );
		$this->assertCount( 1, self::$mails );
		$this->assertSame( 2, $this->census()[ self::PLUGIN ]['hosts']['fresh.example']['count'] );
	}

	public function test_own_hostname_never_alerts(): void {
		$this->enable();
		$this->observe(
			$this->openai( 'Home https://example.test/page and https://www.example.test/other ' . self::REPLY_WORD ),
			self::OPENAI
		);
		$this->assertSame( array(), self::$mails );
		$row = $this->census()[ self::PLUGIN ];
		$this->assertSame( 1, $row['your_site']['count'] );
		$this->assertArrayNotHasKey( 'example.test', $row['hosts'] );
		$this->assertArrayNotHasKey( 'www.example.test', $row['hosts'] );
		$this->assertFalse( $row['baselined'] );

		$this->observe( $this->openai( 'Later https://example.test/again and https://outside.example/x' ), self::OPENAI . '?n=2' );
		$this->assertSame( array(), self::$mails, 'first external websites are the baseline' );
		$this->assertArrayHasKey( 'outside.example', $this->census()[ self::PLUGIN ]['hosts'] );
		$this->assertSame( 2, $this->census()[ self::PLUGIN ]['your_site']['count'] );
		$this->assertStoredHasNoLeak( $this->census() );
	}

	public function test_provider_shapes_are_read_and_streams_are_skipped(): void {
		$this->enable();
		$this->observe( $this->openai( 'OpenAI https://openai-link.example/a' ), self::OPENAI );
		Signpost::set_test_plugin( 'anthropic/plugin.php' );
		$this->observe( $this->anthropic( 'Anthropic https://anthropic-link.example/b' ), self::ANTHROPIC );
		Signpost::set_test_plugin( 'gemini/plugin.php' );
		$this->observe( $this->gemini( 'Gemini https://gemini-link.example/c' ), self::GEMINI );
		Signpost::set_test_plugin( self::PLUGIN );
		$stored = $this->census();
		$this->assertArrayHasKey( 'openai-link.example', $stored[ self::PLUGIN ]['hosts'] );
		$this->assertArrayHasKey( 'anthropic-link.example', $stored['anthropic/plugin.php']['hosts'] );
		$this->assertArrayHasKey( 'gemini-link.example', $stored['gemini/plugin.php']['hosts'] );
		$this->assertSame( array(), self::$mails );

		$before = get_option( Signpost::CENSUS_OPTION );
		$stream = "data: {\"choices\":[{\"delta\":{\"content\":\"https://streamed.example/secret\"}}]}\n\ndata: [DONE]\n";
		$this->observe( $stream, self::OPENAI . '?stream=1' );
		$this->observe( 'not-json https://broken.example/nope ' . self::REPLY_WORD, self::OPENAI . '?bad=1' );
		$this->observe( '{"choices":[{"delta":{"content":"https://chunk.example/x"}}]}', self::OPENAI . '?chunk=1' );
		$this->observe( '{"model":"https://model-field.example/x","choices":[{"message":{"content":"No link."}}]}', self::OPENAI . '?model=1' );
		$this->assertSame( $before, get_option( Signpost::CENSUS_OPTION ) );
		$this->assertSame( array(), self::$mails );
		$this->assertNull( Signpost::match_provider( 'https://example.com/not-a-provider' ) );
		$this->observe( $this->openai( 'https://ignored.example/no' ), 'https://example.com/not-a-provider' );
		$this->assertArrayNotHasKey( 'ignored.example', $this->census()[ self::PLUGIN ]['hosts'] );
	}

	public function test_snooze_suppresses_the_one_alert(): void {
		$this->enable();
		$this->observe( $this->openai( 'https://known.example/a' ), self::OPENAI );
		$this->assertTrue( Alert_Snooze::set( self::PLUGIN, '1h', self::NOW ) );
		$this->observe( $this->openai( 'https://snoozed.example/secret' ), self::OPENAI . '?n=2' );
		$this->assertSame( array(), self::$mails );
		$this->assertArrayHasKey( 'snoozed.example', $this->census()[ self::PLUGIN ]['hosts'] );
		$this->observe( $this->openai( 'https://snoozed.example/again' ), self::OPENAI . '?n=3' );
		$this->assertSame( array(), self::$mails );
	}

	public function test_mark_as_expected_and_screen_hide_path(): void {
		$this->enable();
		$this->observe( $this->openai( 'https://known.example/a' ), self::OPENAI );
		$this->observe( $this->openai( 'https://fresh.example' . self::PATH . '?' . self::QUERY ), self::OPENAI . '?n=2' );
		$this->assertFalse( $this->census()[ self::PLUGIN ]['hosts']['fresh.example']['expected'] );

		ob_start();
		Signpost::render_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'fresh.example', $html );
		$this->assertStringContainsString( 'Mark as expected', $html );
		$this->assertStringContainsString( 'Expected', $html );
		$this->assertStringNotContainsString( self::PATH, $html );
		$this->assertStringNotContainsString( self::QUERY, $html );
		$this->assertStringNotContainsString( self::REPLY_WORD, $html );

		$_POST = array(
			Signpost::POST_PLUGIN => self::PLUGIN,
			Signpost::POST_HOST   => 'fresh.example',
		);
		Signpost::handle_expect();
		$this->assertTrue( $this->census()[ self::PLUGIN ]['hosts']['fresh.example']['expected'] );
		$this->assertSame( 1, $this->census()[ self::PLUGIN ]['hosts']['fresh.example']['count'] );
		$this->assertStringNotContainsString( self::PATH, $html );
		$this->assertStringNotContainsString( self::QUERY, $html );
		$this->assertStringNotContainsString( self::REPLY_WORD, $html );
	}

	/**
	 * @param array<string,mixed> $stored Census option.
	 */
	private function assertStoredHasNoLeak( array $stored ): void {
		$json = (string) json_encode( $stored );
		$this->assertStringNotContainsString( self::PATH, $json );
		$this->assertStringNotContainsString( self::QUERY, $json );
		$this->assertStringNotContainsString( self::REPLY_WORD, $json );
		$this->assertStringNotContainsString( 'http://', $json );
		$this->assertStringNotContainsString( 'https://', $json );
	}

	private function openai( string $text ): string {
		return (string) json_encode(
			array(
				'choices' => array(
					array(
						'message' => array(
							'role'    => 'assistant',
							'content' => $text,
						),
					),
				),
			)
		);
	}

	private function anthropic( string $text ): string {
		return (string) json_encode(
			array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => $text,
					),
				),
			)
		);
	}

	private function gemini( string $text ): string {
		return (string) json_encode(
			array(
				'candidates' => array(
					array(
						'content' => array(
							'parts' => array(
								array( 'text' => $text ),
							),
						),
					),
				),
			)
		);
	}
}
