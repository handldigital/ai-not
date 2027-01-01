<?php
/**
 * AICAC-UNDERPASS (#500): policy-gated provider failover.
 *
 * Opt-in, default off. When the usual provider is down (circuit breaker
 * open, or Weather degraded/major), one pre-approved backup receives the
 * same payload. The backup is screened again under its own rules. A failed
 * screen denies with the normal deny receipt. A healthy provider never
 * fails over.
 *
 * README-FREE. Own options only (handl_aicac_underpass*). Own admin screen
 * (Roommates pattern). Weather, circuit breaker, cost, and Policy are
 * class_exists-guarded read-only callers. No admin.php edits.
 *
 * @package HandL_AICAC
 */

namespace HandL\AICAC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Send a down-provider call to one approved backup, or deny it.
 */
final class Underpass {

	public const SETTINGS_OPTION = 'handl_aicac_underpass';

	public const COUNT_OPTION = 'handl_aicac_underpass_count';

	public const PAGE_SLUG = 'handl-aicac-underpass';

	public const ACTION_SAVE = 'handl_aicac_underpass_save';

	public const NONCE = 'handl_aicac_underpass_save';

	public const SCOPE_PLUGIN = 'plugin';

	public const SCOPE_FAMILY = 'family';

	public const SIGNAL_CIRCUIT = 'circuit';

	public const SIGNAL_WEATHER = 'weather';

	public const REASON_KEYSCAN = 'keyscan';

	public const TEXT_DOMAIN = 'handl-ai-connector-access-control';

	/** @var bool */
	private static $registered = false;

	/** @var array<string,mixed>|null */
	private static $test_snapshot = null;

	/** @var string|null */
	private static $test_plugin = null;

	/** @var int|null */
	private static $test_now = null;

	public static function init(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		// Priority 1, registered after Policy, so this runs after the primary
		// screen and before the circuit breaker (priority 2).
		add_filter( 'wp_ai_client_prevent_prompt', array( self::class, 'maybe_failover' ), 1, 2 );
		add_action( 'admin_menu', array( self::class, 'register_menu' ), 30 );
		add_action( 'admin_post_' . self::ACTION_SAVE, array( self::class, 'handle_save' ) );
		add_action( 'admin_footer', array( self::class, 'maybe_inject_activity' ), 40 );
	}

	public static function reset_for_tests(): void {
		self::$registered    = false;
		self::$test_snapshot = null;
		self::$test_plugin   = null;
		self::$test_now      = null;
		delete_option( self::SETTINGS_OPTION );
		delete_option( self::COUNT_OPTION );
	}

	/**
	 * @param array<string,mixed>|null $snapshot Snapshot override.
	 */
	public static function set_test_snapshot( ?array $snapshot ): void {
		self::$test_snapshot = $snapshot;
	}

	public static function set_test_plugin( ?string $plugin ): void {
		self::$test_plugin = $plugin;
	}

	public static function set_test_now( ?int $now ): void {
		self::$test_now = $now;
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
	 * @return array{enabled:bool,rules:list<array{scope:string,key:string,provider:string,model:string}>}
	 */
	public static function defaults(): array {
		return array(
			'enabled' => false,
			'rules'   => array(),
		);
	}

	/**
	 * @return array{enabled:bool,rules:list<array{scope:string,key:string,provider:string,model:string}>}
	 */
	public static function get_settings(): array {
		return self::sanitize_settings( get_option( self::SETTINGS_OPTION, array() ) );
	}

	public static function is_enabled(): bool {
		return ! empty( self::get_settings()['enabled'] );
	}

	/**
	 * @param mixed $raw Raw settings.
	 * @return array{enabled:bool,rules:list<array{scope:string,key:string,provider:string,model:string}>}
	 */
	public static function sanitize_settings( $raw ): array {
		$out = self::defaults();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		$out['enabled'] = ! empty( $raw['enabled'] );
		$src            = isset( $raw['rules'] ) && is_array( $raw['rules'] ) ? $raw['rules'] : array();
		$seen           = array();
		foreach ( $src as $row ) {
			if ( ! is_array( $row ) || count( $out['rules'] ) >= 20 ) {
				continue;
			}
			$scope = (string) ( $row['scope'] ?? self::SCOPE_PLUGIN );
			if ( self::SCOPE_FAMILY !== $scope ) {
				$scope = self::SCOPE_PLUGIN;
			}
			$key = self::sanitize_key_for_scope( $scope, (string) ( $row['key'] ?? '' ) );
			$provider = self::sanitize_id( (string) ( $row['provider'] ?? '' ) );
			$model    = self::sanitize_id( (string) ( $row['model'] ?? '' ) );
			if ( '' === $key || '' === $provider || '' === $model ) {
				continue;
			}
			$dedupe = $scope . "\n" . $key;
			if ( isset( $seen[ $dedupe ] ) ) {
				continue;
			}
			$seen[ $dedupe ] = true;
			$out['rules'][]  = array(
				'scope'    => $scope,
				'key'      => $key,
				'provider' => $provider,
				'model'    => $model,
			);
		}

		return $out;
	}

	/**
	 * Write settings. Unchanged input does not touch the stored option.
	 *
	 * @param array<string,mixed> $settings Settings.
	 */
	public static function save_settings( array $settings ): bool {
		$clean = self::sanitize_settings( $settings );
		$old   = get_option( self::SETTINGS_OPTION, null );
		if ( null !== $old && self::sanitize_settings( $old ) === $clean ) {
			return true;
		}
		if ( ! $clean['enabled'] && empty( $clean['rules'] ) ) {
			if ( null === $old || false === $old ) {
				return true;
			}
			delete_option( self::SETTINGS_OPTION );

			return true;
		}

		return update_option( self::SETTINGS_OPTION, $clean, false );
	}

	public static function failover_count(): int {
		return max( 0, (int) get_option( self::COUNT_OPTION, 0 ) );
	}

	/**
	 * @param mixed $prevent Already-prevented flag from an earlier screen.
	 * @param mixed $builder Prompt builder.
	 */
	public static function maybe_failover( $prevent, $builder ): bool {
		if ( $prevent ) {
			return true;
		}
		if ( ! self::is_enabled() ) {
			return false;
		}
		if ( self::audit_only() || self::break_glass_active() ) {
			return false;
		}

		$snapshot = self::snapshot_from( $builder );
		$provider = self::sanitize_id( (string) ( $snapshot['provider'] ?? '' ) );
		if ( '' === $provider || 'unknown' === $provider ) {
			return false;
		}
		if ( self::is_designated_backup( $provider ) ) {
			return false;
		}

		$signal = self::down_signal( $provider );
		if ( '' === $signal ) {
			return false;
		}

		$plugin = self::plugin_from( $snapshot );
		$family = isset( $snapshot['capability_family'] ) ? (string) $snapshot['capability_family'] : '';
		$route  = self::route_for( $plugin, $family );
		if ( null === $route ) {
			return false;
		}
		if ( $route['provider'] === $provider ) {
			return false;
		}
		if ( '' !== self::down_signal( $route['provider'] ) ) {
			return false;
		}
		if ( ! self::apply_route( $builder, $route['provider'], $route['model'] ) ) {
			return false;
		}

		$screen = self::screen_backup( $builder, $snapshot, $route['provider'], $plugin, $family );
		if ( ! empty( $screen['prevent'] ) ) {
			self::record_deny( $snapshot, $provider, $route, (string) ( $screen['reason'] ?? '' ), ! empty( $screen['drop_preview'] ) );

			return true;
		}

		self::record_failover( $snapshot, $provider, $route, $signal );

		return false;
	}

	/**
	 * Badge HTML for one activity row. Empty when the row is not a failover.
	 *
	 * @param array<string,mixed> $row Log row.
	 */
	public static function badge_html( array $row ): string {
		if ( empty( $row['underpass'] ) || ! empty( $row['underpass_denied'] ) ) {
			return '';
		}
		if ( 'allow' !== (string) ( $row['decision'] ?? '' ) ) {
			return '';
		}
		$provider = self::sanitize_id( (string) ( $row['provider'] ?? '' ) );
		$html     = '<span class="handl-aicac-badge handl-aicac-underpass">' . esc_html__( 'Sent to backup', self::TEXT_DOMAIN ) . '</span>';
		if ( '' !== $provider ) {
			$html .= ' <code>' . esc_html( $provider ) . '</code>';
		}

		return $html;
	}

	public static function register_menu(): void {
		if ( ! self::user_can_manage() ) {
			return;
		}
		if ( ! function_exists( 'add_submenu_page' ) || ! class_exists( Admin::class, false ) ) {
			return;
		}
		add_submenu_page(
			Admin::MENU_SLUG,
			__( 'Backup provider', self::TEXT_DOMAIN ),
			__( 'Backup provider', self::TEXT_DOMAIN ),
			class_exists( Caps::class, false ) ? Caps::MANAGE : 'manage_options',
			self::PAGE_SLUG,
			array( self::class, 'render_page' )
		);
	}

	public static function render_page(): void {
		if ( ! self::user_can_manage() ) {
			return;
		}
		$settings = self::get_settings();
		$rules    = $settings['rules'];
		$rules[]  = array(
			'scope'    => self::SCOPE_PLUGIN,
			'key'      => '',
			'provider' => '',
			'model'    => '',
		);

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Backup provider', self::TEXT_DOMAIN ) . '</h1>';
		echo '<p class="description">' . esc_html__( 'If the usual AI provider is down, send the call to one backup you already approved. The backup is checked against your rules again. Off unless you turn this on.', self::TEXT_DOMAIN ) . '</p>';
		echo '<p class="description">' . esc_html__( 'The backup gets the same request.', self::TEXT_DOMAIN ) . '</p>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %d: number of calls sent to a backup provider */
				__( 'Backup calls: %d', self::TEXT_DOMAIN ),
				self::failover_count()
			)
		) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_SAVE ) . '" />';
		echo '<input type="hidden" name="present" value="1" />';
		echo '<p><label><input type="checkbox" name="enabled" value="1" ' . checked( ! empty( $settings['enabled'] ), true, false ) . ' /> ';
		echo esc_html__( 'Use a backup when the usual provider is down', self::TEXT_DOMAIN );
		echo '</label></p>';

		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'Which calls', self::TEXT_DOMAIN ) . '</th>';
		echo '<th>' . esc_html__( 'Plugin file or AI type', self::TEXT_DOMAIN ) . '</th>';
		echo '<th>' . esc_html__( 'Backup provider', self::TEXT_DOMAIN ) . '</th>';
		echo '<th>' . esc_html__( 'Backup model', self::TEXT_DOMAIN ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rules as $i => $rule ) {
			$scope = (string) ( $rule['scope'] ?? self::SCOPE_PLUGIN );
			echo '<tr>';
			echo '<td><select name="scope[' . (int) $i . ']">';
			echo '<option value="' . esc_attr( self::SCOPE_PLUGIN ) . '" ' . selected( $scope, self::SCOPE_PLUGIN, false ) . '>' . esc_html__( 'One plugin', self::TEXT_DOMAIN ) . '</option>';
			echo '<option value="' . esc_attr( self::SCOPE_FAMILY ) . '" ' . selected( $scope, self::SCOPE_FAMILY, false ) . '>' . esc_html__( 'One AI type', self::TEXT_DOMAIN ) . '</option>';
			echo '</select></td>';
			echo '<td><input type="text" class="regular-text" name="key[' . (int) $i . ']" value="' . esc_attr( (string) ( $rule['key'] ?? '' ) ) . '" /></td>';
			echo '<td><input type="text" class="regular-text" name="provider[' . (int) $i . ']" value="' . esc_attr( (string) ( $rule['provider'] ?? '' ) ) . '" /></td>';
			echo '<td><input type="text" class="regular-text" name="model[' . (int) $i . ']" value="' . esc_attr( (string) ( $rule['model'] ?? '' ) ) . '" /></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		if ( empty( $settings['rules'] ) ) {
			echo '<p>' . esc_html__( 'No backup is set.', self::TEXT_DOMAIN ) . '</p>';
		}
		submit_button( __( 'Save', self::TEXT_DOMAIN ) );
		echo '</form></div>';
	}

	public static function handle_save(): void {
		if ( ! self::user_can_manage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', self::TEXT_DOMAIN ) );
		}
		check_admin_referer( self::NONCE );
		$scopes    = isset( $_POST['scope'] ) && is_array( $_POST['scope'] ) ? wp_unslash( $_POST['scope'] ) : array();
		$keys      = isset( $_POST['key'] ) && is_array( $_POST['key'] ) ? wp_unslash( $_POST['key'] ) : array();
		$providers = isset( $_POST['provider'] ) && is_array( $_POST['provider'] ) ? wp_unslash( $_POST['provider'] ) : array();
		$models    = isset( $_POST['model'] ) && is_array( $_POST['model'] ) ? wp_unslash( $_POST['model'] ) : array();
		$rules     = array();
		foreach ( $keys as $i => $key ) {
			$rules[] = array(
				'scope'    => isset( $scopes[ $i ] ) ? (string) $scopes[ $i ] : self::SCOPE_PLUGIN,
				'key'      => (string) $key,
				'provider' => isset( $providers[ $i ] ) ? (string) $providers[ $i ] : '',
				'model'    => isset( $models[ $i ] ) ? (string) $models[ $i ] : '',
			);
		}
		self::save_settings(
			array(
				'enabled' => ! empty( $_POST['enabled'] ),
				'rules'   => $rules,
			)
		);
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&updated=1' ) );
		exit;
	}

	/**
	 * Failover rows only. A direct call to the same backup is left out.
	 * Time uses the Activity column format so the injector can match one row.
	 *
	 * @return list<array{time:string,plugin:string,provider:string,html:string}>
	 */
	public static function badge_payload(): array {
		$key = class_exists( Plugin::class, false ) ? Plugin::LOG_OPTION_KEY : 'handl_aicac_recent_calls';
		$log = get_option( $key, array() );
		if ( ! is_array( $log ) ) {
			return array();
		}
		$payload = array();
		foreach ( $log as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$html = self::badge_html( $row );
			if ( '' === $html ) {
				continue;
			}
			$ts       = isset( $row['ts'] ) ? (int) $row['ts'] : 0;
			$plugin   = isset( $row['plugin'] ) ? (string) $row['plugin'] : '';
			$provider = self::sanitize_id( (string) ( $row['provider'] ?? '' ) );
			if ( $ts <= 0 || '' === $plugin || '' === $provider ) {
				continue;
			}
			$payload[] = array(
				'time'     => wp_date( 'Y-m-d H:i:s', $ts ),
				'plugin'   => $plugin,
				'provider' => $provider,
				'html'     => $html,
			);
		}

		return $payload;
	}

	public static function maybe_inject_activity(): void {
		if ( ! self::user_can_view() || ! self::is_activity_screen() ) {
			return;
		}
		$payload = self::badge_payload();
		if ( empty( $payload ) ) {
			return;
		}
		$json = wp_json_encode( $payload );
		if ( ! is_string( $json ) || '' === $json ) {
			return;
		}

		echo '<script id="handl-aicac-underpass-activity">(function(){';
		echo 'var rows=' . $json . ';'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON of escaped HTML.
		echo 'if(!rows||!rows.length)return;';
		echo 'var table=document.querySelector(".handl-aicac-log-table");if(!table)return;';
		echo 'var trs=table.querySelectorAll("tbody tr");';
		echo 'function txt(el){return (el&&el.textContent||"").replace(/\\s+/g," ").trim();}';
		echo 'for(var i=0;i<trs.length;i++){';
		echo 'var tr=trs[i];if(tr.querySelector(".handl-aicac-underpass"))continue;';
		echo 'var timeCell=tr.querySelector("td.column-time");';
		echo 'var cell=tr.querySelector("td.column-provider");';
		echo 'if(!timeCell||!cell)continue;';
		echo 'var time=txt(timeCell);';
		echo 'var provider=txt(cell.querySelector("code"));';
		echo 'var codes=tr.querySelectorAll("code");';
		echo 'for(var j=0;j<rows.length;j++){';
		echo 'var r=rows[j];';
		echo 'if(!r.time||!r.provider||!r.plugin)continue;';
		echo 'if(time!==r.time||provider!==r.provider)continue;';
		echo 'var hit=false;';
		echo 'for(var ci=0;ci<codes.length;ci++){if(txt(codes[ci])===r.plugin){hit=true;break;}}';
		echo 'if(!hit)continue;';
		echo 'cell.insertAdjacentHTML("beforeend", " "+r.html);rows.splice(j,1);break;';
		echo '}}';
		echo '})();</script>';
	}

	/**
	 * @param mixed $builder Prompt builder.
	 * @return array<string,mixed>
	 */
	private static function snapshot_from( $builder ): array {
		if ( is_array( self::$test_snapshot ) ) {
			return self::$test_snapshot;
		}
		$snap = array();
		if ( class_exists( Prompt_Snapshot::class, false ) ) {
			$from = Prompt_Snapshot::from_builder( $builder );
			if ( is_array( $from ) ) {
				$snap = $from;
			}
		}
		if ( '' === self::sanitize_id( (string) ( $snap['provider'] ?? '' ) ) ) {
			$provider = self::provider_from_builder( $builder );
			if ( '' !== $provider ) {
				$snap['provider'] = $provider;
			}
		}

		return $snap;
	}

	/**
	 * WordPress 7.2 keeps the provider on the parent builder's model resolver.
	 * Prompt_Snapshot cannot see that private parent property, so read it here.
	 *
	 * @param mixed $builder Prompt builder.
	 */
	private static function provider_from_builder( $builder ): string {
		if ( ! is_object( $builder ) ) {
			return '';
		}
		try {
			$ref = new \ReflectionClass( $builder );
			while ( $ref && ! $ref->hasProperty( 'builder' ) ) {
				$parent = $ref->getParentClass();
				$ref    = $parent instanceof \ReflectionClass ? $parent : null;
			}
			if ( ! $ref || ! $ref->hasProperty( 'builder' ) ) {
				return '';
			}
			$prop = $ref->getProperty( 'builder' );
			$prop->setAccessible( true );
			$sdk = $prop->getValue( $builder );
			if ( ! is_object( $sdk ) ) {
				return '';
			}
			$direct = self::read_string_prop( $sdk, 'providerIdOrClassName' );
			if ( '' !== $direct ) {
				return $direct;
			}
			$resolver = self::read_object_prop( $sdk, 'modelResolver' );
			if ( null === $resolver ) {
				return '';
			}

			return self::read_string_prop( $resolver, 'providerIdOrClassName' );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	private static function read_string_prop( object $object, string $name ): string {
		$ref = new \ReflectionClass( $object );
		if ( ! $ref->hasProperty( $name ) ) {
			return '';
		}
		$prop = $ref->getProperty( $name );
		$prop->setAccessible( true );
		$val = $prop->getValue( $object );

		return is_string( $val ) ? $val : '';
	}

	/**
	 * @return object|null
	 */
	private static function read_object_prop( object $object, string $name ) {
		$ref = new \ReflectionClass( $object );
		if ( ! $ref->hasProperty( $name ) ) {
			return null;
		}
		$prop = $ref->getProperty( $name );
		$prop->setAccessible( true );
		$val = $prop->getValue( $object );

		return is_object( $val ) ? $val : null;
	}

	/**
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	private static function plugin_from( array $snapshot ): string {
		if ( null !== self::$test_plugin ) {
			return self::$test_plugin;
		}
		if ( isset( $snapshot['plugin'] ) && is_string( $snapshot['plugin'] ) ) {
			return $snapshot['plugin'];
		}
		if ( class_exists( Attribution::class, false ) ) {
			$attrib = Attribution::resolve_from_backtrace();
			if ( is_string( $attrib['plugin'] ?? null ) ) {
				return (string) $attrib['plugin'];
			}
		}

		return '';
	}

	private static function audit_only(): bool {
		if ( ! class_exists( Policy::class, false ) ) {
			return false;
		}
		$policy = Policy::get_policy();

		return ! empty( $policy['audit_only'] );
	}

	private static function break_glass_active(): bool {
		return class_exists( Break_Glass::class, false ) && Break_Glass::is_active( self::now() );
	}

	/**
	 * Read-only. Does not advance an open breaker to half-open.
	 */
	private static function down_signal( string $provider ): string {
		$id = self::sanitize_id( $provider );
		if ( '' === $id ) {
			return '';
		}
		if ( class_exists( Circuit_Breaker::class, false ) && Circuit_Breaker::is_enabled() ) {
			$row = Circuit_Breaker::provider_row( $id );
			if ( Circuit_Breaker::STATE_OPEN === (string) ( $row['state'] ?? '' ) ) {
				return self::SIGNAL_CIRCUIT;
			}
		}
		if ( class_exists( Weather::class, false ) && Weather::is_enabled() ) {
			$state = Weather::get_state();
			$row   = isset( $state['providers'][ $id ] ) && is_array( $state['providers'][ $id ] ) ? $state['providers'][ $id ] : array();
			$indicator = (string) ( $row['indicator'] ?? Weather::INDICATOR_OK );
			if ( Weather::INDICATOR_DEGRADED === $indicator || Weather::INDICATOR_MAJOR === $indicator ) {
				return self::SIGNAL_WEATHER;
			}
		}

		return '';
	}

	private static function is_designated_backup( string $provider ): bool {
		$id = self::sanitize_id( $provider );
		foreach ( self::get_settings()['rules'] as $rule ) {
			if ( $rule['provider'] === $id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Plugin rule wins over an AI-type rule.
	 *
	 * @return array{provider:string,model:string}|null
	 */
	private static function route_for( string $plugin, string $family ): ?array {
		$plugin_route = null;
		$family_route = null;
		$family_id    = self::sanitize_id( $family );
		foreach ( self::get_settings()['rules'] as $rule ) {
			if ( self::SCOPE_PLUGIN === $rule['scope'] && '' !== $plugin && $rule['key'] === $plugin ) {
				$plugin_route = $rule;
			}
			if ( self::SCOPE_FAMILY === $rule['scope'] && '' !== $family_id && $rule['key'] === $family_id ) {
				$family_route = $rule;
			}
		}
		$rule = $plugin_route ?? $family_route;
		if ( null === $rule ) {
			return null;
		}

		return array(
			'provider' => $rule['provider'],
			'model'    => $rule['model'],
		);
	}

	/**
	 * @param mixed $builder Prompt builder.
	 */
	private static function apply_route( $builder, string $provider, string $model ): bool {
		if ( ! is_object( $builder ) ) {
			return false;
		}
		$applied = false;
		try {
			if ( is_callable( array( $builder, 'using_provider' ) ) ) {
				$builder->using_provider( $provider );
				$applied = true;
			} elseif ( is_callable( array( $builder, 'usingProvider' ) ) ) {
				$builder->usingProvider( $provider );
				$applied = true;
			}
			if ( is_callable( array( $builder, 'using_model_preference' ) ) ) {
				$builder->using_model_preference( array( $provider, $model ) );
				$applied = true;
			} elseif ( is_callable( array( $builder, 'usingModelPreference' ) ) ) {
				$builder->usingModelPreference( array( $provider, $model ) );
				$applied = true;
			}
		} catch ( \Throwable $e ) {
			return false;
		}

		return $applied;
	}

	/**
	 * Re-run the outbound screen under the backup provider.
	 *
	 * @param mixed               $builder  Prompt builder.
	 * @param array<string,mixed> $snapshot Primary snapshot.
	 * @return array{prevent:bool,reason:string,drop_preview:bool}
	 */
	private static function screen_backup( $builder, array $snapshot, string $backup, string $plugin, string $family ): array {
		$pass = array(
			'prevent'      => false,
			'reason'       => '',
			'drop_preview' => false,
		);
		$operation = isset( $snapshot['operation'] ) ? (string) $snapshot['operation'] : '';
		$armed_raw = $snapshot['armed_tools'] ?? $snapshot['armed_abilities'] ?? array();
		$armed     = is_array( $armed_raw ) ? array_values( array_map( 'strval', $armed_raw ) ) : array();
		$policy    = class_exists( Policy::class, false ) ? Policy::get_policy() : array();

		if ( class_exists( Policy::class, false ) ) {
			$eval = Policy::evaluate(
				$policy,
				'' !== $plugin ? $plugin : null,
				'' !== $operation ? $operation : null,
				$armed,
				'' !== $family ? $family : null,
				self::now()
			);
			if ( ! empty( $eval['prevent'] ) ) {
				return array(
					'prevent'      => true,
					'reason'       => (string) ( $eval['reason'] ?? 'policy' ),
					'drop_preview' => false,
				);
			}
		}

		$event = $snapshot;
		$event['provider'] = $backup;
		$event['plugin']   = $plugin;

		if ( class_exists( Residency::class, false ) ) {
			$res = Residency::apply_to_event( $event, $policy, $backup );
			if ( ! empty( $res['prevent'] ) ) {
				return array(
					'prevent'      => true,
					'reason'       => Residency::REASON,
					'drop_preview' => false,
				);
			}
		}

		if ( class_exists( Pii_Warn::class, false ) ) {
			$pii = Pii_Warn::apply_to_event( $event, is_array( $policy ) ? $policy : array(), $builder );
			if ( ! empty( $pii['prevent'] ) ) {
				return array(
					'prevent'      => true,
					'reason'       => 'pii',
					'drop_preview' => true,
				);
			}
		}

		$text = '';
		if ( class_exists( Pii_Warn::class, false ) && method_exists( Pii_Warn::class, 'payload_text_from_builder' ) ) {
			$text = (string) Pii_Warn::payload_text_from_builder( $builder );
		}
		if ( '' === $text && isset( $snapshot['prompt_preview'] ) && is_string( $snapshot['prompt_preview'] ) ) {
			$text = (string) $snapshot['prompt_preview'];
		}
		if ( class_exists( Keyscan::class, false ) && method_exists( Keyscan::class, 'scan_text' ) && '' !== $text ) {
			$found = Keyscan::scan_text( $text );
			if ( is_array( $found ) && ! empty( $found ) ) {
				return array(
					'prevent'      => true,
					'reason'       => self::REASON_KEYSCAN,
					'drop_preview' => true,
				);
			}
		}

		if ( class_exists( Tripwire::class, false ) && method_exists( Tripwire::class, 'apply_to_event' ) ) {
			$trip = Tripwire::apply_to_event( $event, is_array( $policy ) ? $policy : array(), $builder );
			if ( ! empty( $trip['prevent'] ) ) {
				return array(
					'prevent'      => true,
					'reason'       => Tripwire::REASON,
					'drop_preview' => true,
				);
			}
		}

		if ( class_exists( Taint::class, false ) && method_exists( Taint::class, 'apply_to_event' ) ) {
			$taint = Taint::apply_to_event( $event, is_array( $policy ) ? $policy : array(), $builder );
			if ( ! empty( $taint['prevent'] ) ) {
				return array(
					'prevent'      => true,
					'reason'       => Taint::REASON,
					'drop_preview' => true,
				);
			}
		}

		return $pass;
	}

	/**
	 * @param array<string,mixed>              $snapshot Primary snapshot.
	 * @param array{provider:string,model:string} $route Backup route.
	 */
	private static function record_deny( array $snapshot, string $primary, array $route, string $reason, bool $drop_preview ): void {
		$prior = self::take_latest_allow( $primary );
		$event = is_array( $prior ) ? $prior : $snapshot;
		if ( $drop_preview ) {
			unset( $event['prompt_preview'] );
		}
		$event['ts']                = self::now();
		$event['decision']          = 'deny';
		$event['would_decision']    = 'deny';
		$event['provider']          = $route['provider'];
		$event['model']             = $route['model'];
		$event['denial_reason']     = '' !== $reason ? $reason : 'policy';
		$event['underpass']         = true;
		$event['underpass_denied']  = true;
		$event['underpass_from']    = $primary;
		$event['underpass_provider'] = $route['provider'];
		$event['underpass_model']   = $route['model'];
		if ( class_exists( Deny_Receipt::class, false ) ) {
			Deny_Receipt::stamp( $event );
		}
		if ( class_exists( Policy::class, false ) ) {
			Policy::append_log_event( $event );
		}
	}

	/**
	 * @param array<string,mixed>              $snapshot Primary snapshot.
	 * @param array{provider:string,model:string} $route Backup route.
	 */
	private static function record_failover( array $snapshot, string $primary, array $route, string $signal ): void {
		$patch = array(
			'provider'           => $route['provider'],
			'model'              => $route['model'],
			'underpass'          => true,
			'underpass_from'     => $primary,
			'underpass_signal'   => $signal,
			'underpass_provider' => $route['provider'],
			'underpass_model'    => $route['model'],
		);
		if ( class_exists( Cost::class, false ) && class_exists( Policy::class, false ) ) {
			$rates = Cost::rates_from_policy( Policy::get_policy(), $route['provider'] );
			if ( is_array( $rates ) ) {
				$patch['underpass_rates'] = $rates;
			}
		}
		if ( ! self::patch_latest_allow( $primary, $patch ) && class_exists( Policy::class, false ) ) {
			$event = array_merge(
				$snapshot,
				$patch,
				array(
					'ts'             => self::now(),
					'decision'       => 'allow',
					'would_decision' => 'allow',
					'plugin'         => self::plugin_from( $snapshot ),
				)
			);
			Policy::append_log_event( $event );
		}
		$count = self::failover_count();
		update_option( self::COUNT_OPTION, $count + 1, false );
	}

	/**
	 * @param array<string,mixed> $patch Fields to merge onto the latest allow.
	 */
	private static function patch_latest_allow( string $primary, array $patch ): bool {
		$key = self::log_key();
		$log = get_option( $key, null );
		if ( ! is_array( $log ) || empty( $log ) ) {
			return false;
		}
		$i = count( $log ) - 1;
		$last = $log[ $i ];
		if ( ! self::allow_matches( $last, $primary ) ) {
			return false;
		}
		$log[ $i ] = array_merge( $last, $patch );
		update_option( $key, $log, false );

		return true;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private static function take_latest_allow( string $primary ): ?array {
		$key = self::log_key();
		$log = get_option( $key, null );
		if ( ! is_array( $log ) || empty( $log ) ) {
			return null;
		}
		$i    = count( $log ) - 1;
		$last = $log[ $i ];
		if ( ! self::allow_matches( $last, $primary ) ) {
			return null;
		}
		array_pop( $log );
		update_option( $key, $log, false );

		return $last;
	}

	/**
	 * @param mixed $row Log row.
	 */
	private static function allow_matches( $row, string $primary ): bool {
		if ( ! is_array( $row ) ) {
			return false;
		}
		if ( 'allow' !== (string) ( $row['decision'] ?? '' ) ) {
			return false;
		}
		$prov = self::sanitize_id( (string) ( $row['provider'] ?? '' ) );
		if ( '' !== $prov && $prov !== self::sanitize_id( $primary ) ) {
			return false;
		}
		$ts  = (int) ( $row['ts'] ?? 0 );
		$now = self::now();
		if ( $ts > 0 && abs( $now - $ts ) > 5 ) {
			return false;
		}

		return true;
	}

	private static function log_key(): string {
		return class_exists( Plugin::class, false ) ? Plugin::LOG_OPTION_KEY : 'handl_aicac_recent_calls';
	}

	private static function sanitize_id( string $raw ): string {
		if ( class_exists( Cost::class, false ) ) {
			return Cost::normalize_provider_id( $raw );
		}
		$raw = strtolower( trim( $raw ) );

		return preg_replace( '/[^a-z0-9_-]/', '', $raw ) ?? '';
	}

	private static function sanitize_key_for_scope( string $scope, string $raw ): string {
		$raw = trim( $raw );
		if ( self::SCOPE_FAMILY === $scope ) {
			return self::sanitize_id( $raw );
		}
		$clean = preg_replace( '/[^A-Za-z0-9_\\.\\/-]/', '', $raw ) ?? '';

		return $clean;
	}

	private static function user_can_manage(): bool {
		if ( class_exists( Caps::class, false ) && method_exists( Caps::class, 'user_can_manage' ) ) {
			return Caps::user_can_manage();
		}

		return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
	}

	private static function user_can_view(): bool {
		if ( class_exists( Caps::class, false ) && method_exists( Caps::class, 'user_can_view' ) ) {
			return Caps::user_can_view();
		}

		return self::user_can_manage();
	}

	private static function is_activity_screen(): bool {
		$page = isset( $_GET['page'] ) ? sanitize_key( (string) wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $page ) {
			return false;
		}
		if ( class_exists( Admin::class, false ) && method_exists( Admin::class, 'screen_slug' ) ) {
			return $page === Admin::screen_slug( 'activity' ) || 'handl-aicac-activity' === $page;
		}

		return false !== strpos( $page, 'activity' );
	}
}
