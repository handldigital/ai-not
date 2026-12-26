<?php
/**
 * AICAC-VAULT (#515): encrypt logged prompt excerpts at rest.
 *
 * Opt-in. When on, prompt_preview and Demo Mode's prompt are sealed on the way
 * into Plugin::LOG_OPTION_KEY and opened on the way out, via core option filters.
 * A dump without the site's salts yields ciphertext. Salt rotation renders a
 * kind-only placeholder. Never fatal. No admin.php edits. Readme-free.
 *
 * @package HandL_AICAC
 */

namespace HandL\AICAC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * At-rest seal for activity-log prompt text.
 */
final class Vault {

	public const OPTION_KEY = 'handl_aicac_vault';

	public const POST_PRESENT = 'handl_aicac_vault_present';

	public const POST_ENABLED = 'handl_aicac_vault_enabled';

	/**
	 * Kind-only placeholder. No prompt text.
	 */
	public const SEALED = 'Sealed';

	private const CHECK_CONTEXT = 'handl_aicac_vault_check_v1';

	private const KEY_CONTEXT = 'handl_aicac_vault_v1';

	private const ALG_SECRETBOX = 'secretbox';

	private const ALG_AES_GCM = 'aes-gcm';

	/** @var list<string> */
	private const FIELDS = array( 'prompt_preview', 'prompt' );

	/** @var bool */
	private static $registered = false;

	/** @var string|null Test-only salt material. Null uses wp_salt. */
	private static $test_material = null;

	/** @var string|null Test-only algorithm override. */
	private static $force_alg = null;

	public static function init(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		$log_key = class_exists( Plugin::class, false ) ? Plugin::LOG_OPTION_KEY : 'handl_aicac_recent_calls';
		add_filter( 'pre_update_option_' . $log_key, array( self::class, 'seal_on_write' ), 100, 2 );
		add_filter( 'pre_add_option_' . $log_key, array( self::class, 'seal_on_add' ), 100, 1 );
		add_filter( 'option_' . $log_key, array( self::class, 'open_on_read' ), 1, 1 );
		add_action( 'handl_aicac_protections_settings', array( self::class, 'render_settings' ) );

		$policy_key = class_exists( Plugin::class, false ) ? Plugin::OPTION_KEY : 'handl_aicac_policy';
		add_filter( 'pre_update_option_' . $policy_key, array( self::class, 'capture_on_policy_save' ), 10, 2 );
	}

	public static function reset_for_tests(): void {
		self::$registered   = false;
		self::$test_material = null;
		self::$force_alg     = null;
		delete_option( self::OPTION_KEY );
	}

	/**
	 * @param string|null $material Null restores wp_salt.
	 */
	public static function force_key_material_for_tests( ?string $material ): void {
		self::$test_material = $material;
	}

	/**
	 * @param string|null $alg secretbox, aes-gcm, or null for the real choice.
	 */
	public static function force_alg_for_tests( ?string $alg ): void {
		self::$force_alg = $alg;
	}

	/**
	 * Fingerprint of the current salts. Not the key.
	 * KEY-AMNESIA (#542) reuses this to detect a salt change.
	 */
	public static function check_value(): string {
		return hash( 'sha256', self::derived_key() . '|' . self::CHECK_CONTEXT );
	}

	public static function crypto_available(): bool {
		if ( self::sodium_available() ) {
			return true;
		}

		return self::openssl_available();
	}

	/**
	 * @return array{enabled:bool}
	 */
	public static function defaults(): array {
		return array( 'enabled' => false );
	}

	/**
	 * @return array{enabled:bool}
	 */
	public static function get_settings(): array {
		return self::sanitize_settings( get_option( self::OPTION_KEY, array() ) );
	}

	/**
	 * @param mixed $raw Raw settings.
	 * @return array{enabled:bool}
	 */
	public static function sanitize_settings( $raw ): array {
		$enabled = is_array( $raw ) && ! empty( $raw['enabled'] );

		return array( 'enabled' => $enabled );
	}

	/**
	 * No-op when the value did not change. Default deletes the option.
	 *
	 * @param array<string,mixed> $settings Settings.
	 */
	public static function save_settings( array $settings ): bool {
		$clean  = self::sanitize_settings( $settings );
		$before = self::get_settings();
		if ( $clean === $before ) {
			return false;
		}
		if ( $clean === self::defaults() ) {
			delete_option( self::OPTION_KEY );

			return true;
		}
		update_option( self::OPTION_KEY, $clean, false );

		return true;
	}

	public static function is_enabled(): bool {
		return ! empty( self::get_settings()['enabled'] );
	}

	/**
	 * Settings form already verified its nonce.
	 *
	 * @param mixed $value New policy value.
	 * @param mixed $old   Old policy value.
	 * @return mixed
	 */
	public static function capture_on_policy_save( $value, $old ) {
		unset( $old );
		if ( ! isset( $_POST[ self::POST_PRESENT ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Admin save already verified the form nonce.
			return $value;
		}
		$enabled = ! empty( $_POST[ self::POST_ENABLED ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::save_settings( array( 'enabled' => $enabled ) );

		return $value;
	}

	/**
	 * @param array<string,mixed> $policy Policy. Unused.
	 */
	public static function render_settings( $policy ): void {
		unset( $policy );
		$on = self::is_enabled();
		echo '<tr id="handl-aicac-vault">';
		echo '<th scope="row">' . esc_html__( 'Seal saved prompts', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<td>';
		echo '<input type="hidden" name="' . esc_attr( self::POST_PRESENT ) . '" value="1" />';
		echo '<label><input type="checkbox" name="' . esc_attr( self::POST_ENABLED ) . '" value="1"' . ( $on ? ' checked="checked"' : '' ) . ' /> ';
		echo esc_html__( 'Encrypt prompts saved in the activity log', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Changing the security keys on this site makes older sealed prompts unreadable. People change those keys after a hack, which is when you need this log.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * pre_update_option_handl_aicac_recent_calls.
	 *
	 * @param mixed $value New log.
	 * @param mixed $old   Stored log, still sealed.
	 * @return mixed
	 */
	/**
	 * First insert goes through add_option, which does not run pre_update_option.
	 *
	 * @param mixed $value New log.
	 * @return mixed
	 */
	public static function seal_on_add( $value ) {
		return self::seal_on_write( $value, array() );
	}

	public static function seal_on_write( $value, $old = null ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$old_rows = is_array( $old ) ? $old : array();
		$pool     = self::pool_old_rows( $old_rows );
		$enabled  = self::is_enabled();
		$out      = array();

		foreach ( $value as $key => $row ) {
			if ( ! is_array( $row ) ) {
				$out[ $key ] = $row;
				continue;
			}
			$previous = self::take_old_row( $pool, $row );
			foreach ( self::FIELDS as $field ) {
				if ( ! array_key_exists( $field, $row ) ) {
					continue;
				}
				$prior         = ( null !== $previous && array_key_exists( $field, $previous ) ) ? $previous[ $field ] : null;
				$row[ $field ] = self::field_for_write( $row[ $field ], $prior, $enabled );
			}
			$out[ $key ] = $row;
		}

		return $out;
	}

	/**
	 * option_handl_aicac_recent_calls. Always returns strings for sealed fields.
	 * Off means stop sealing new rows. Older rows still open while the salts match.
	 * "Sealed" is only for a decrypt failure, such as a salt change.
	 *
	 * @param mixed $value Stored log.
	 * @return mixed
	 */
	public static function open_on_read( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $key => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			foreach ( self::FIELDS as $field ) {
				if ( ! isset( $row[ $field ] ) || ! self::is_envelope( $row[ $field ] ) ) {
					continue;
				}
				$plain         = self::decrypt_envelope( $row[ $field ] );
				$row[ $field ] = ( null === $plain ) ? self::placeholder() : $plain;
			}
			$value[ $key ] = $row;
		}

		return $value;
	}

	/**
	 * @param mixed $value Field value.
	 */
	public static function is_envelope( $value ): bool {
		return is_array( $value )
			&& isset( $value['vault'], $value['n'], $value['c'] )
			&& 1 === (int) $value['vault']
			&& is_string( $value['n'] )
			&& is_string( $value['c'] );
	}

	public static function placeholder(): string {
		return __( 'Sealed', 'handl-ai-connector-access-control' );
	}

	/**
	 * @param mixed $new New field value.
	 * @param mixed $old Stored field value.
	 * @return mixed
	 */
	private static function field_for_write( $new, $old, bool $enabled ) {
		if ( self::is_envelope( $new ) ) {
			return $new;
		}

		$old_env = self::is_envelope( $old ) ? $old : null;
		if ( null !== $old_env && is_string( $new ) ) {
			$opened     = self::decrypt_envelope( $old_env );
			$round_trip = ( self::placeholder() === $new )
				|| ( null !== $opened && $new === $opened );
			if ( $round_trip ) {
				return $old_env;
			}
			if ( '' === $new ) {
				return '';
			}
		}

		if ( ! $enabled || ! is_string( $new ) || '' === $new ) {
			return $new;
		}

		$sealed = self::encrypt( $new );

		return null === $sealed ? $new : $sealed;
	}

	/**
	 * @param array<int|string,mixed> $rows Stored rows.
	 * @return array<string,list<array<string,mixed>>>
	 */
	private static function pool_old_rows( array $rows ): array {
		$pool = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$pool[ self::row_signature( $row ) ][] = $row;
		}

		return $pool;
	}

	/**
	 * @param array<string,list<array<string,mixed>>> $pool Pool, by reference.
	 * @param array<string,mixed>                     $row  New row.
	 * @return array<string,mixed>|null
	 */
	private static function take_old_row( array &$pool, array $row ): ?array {
		$sig = self::row_signature( $row );
		if ( empty( $pool[ $sig ] ) ) {
			return null;
		}

		$old = array_shift( $pool[ $sig ] );

		return is_array( $old ) ? $old : null;
	}

	/**
	 * @param array<string,mixed> $row Row.
	 */
	private static function row_signature( array $row ): string {
		$parts = array(
			isset( $row['log_key'] ) ? (string) $row['log_key'] : '',
			isset( $row['ts'] ) ? (string) $row['ts'] : '',
			isset( $row['plugin'] ) ? (string) $row['plugin'] : '',
			isset( $row['decision'] ) ? (string) $row['decision'] : '',
			isset( $row['provider'] ) ? (string) $row['provider'] : '',
			isset( $row['model'] ) ? (string) $row['model'] : '',
			! empty( $row['demo'] ) ? '1' : '0',
		);

		return implode( "\x1e", $parts );
	}

	/**
	 * @return array{vault:int,alg:string,k:string,n:string,c:string,t?:string}|null
	 */
	private static function encrypt( string $plaintext ): ?array {
		$alg = self::choose_alg();
		if ( null === $alg ) {
			return null;
		}
		try {
			if ( self::ALG_SECRETBOX === $alg ) {
				$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
				$cipher = sodium_crypto_secretbox( $plaintext, $nonce, self::derived_key() );
				$tag    = '';
			} else {
				$nonce  = random_bytes( 12 );
				$tag    = '';
				$cipher = openssl_encrypt( $plaintext, 'aes-256-gcm', self::derived_key(), OPENSSL_RAW_DATA, $nonce, $tag );
				if ( false === $cipher || ! is_string( $tag ) || '' === $tag ) {
					return null;
				}
			}
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			return null;
		}

		$envelope = array(
			'vault' => 1,
			'alg'   => $alg,
			'k'     => self::check_value(),
			'n'     => base64_encode( $nonce ),
			'c'     => base64_encode( $cipher ),
		);
		if ( self::ALG_AES_GCM === $alg ) {
			$envelope['t'] = base64_encode( $tag );
		}

		return $envelope;
	}

	/**
	 * @param array<string,mixed> $envelope Envelope.
	 */
	private static function decrypt_envelope( array $envelope ): ?string {
		if ( ! self::is_envelope( $envelope ) ) {
			return null;
		}
		if ( isset( $envelope['k'] ) && is_string( $envelope['k'] ) && '' !== $envelope['k'] && ! hash_equals( self::check_value(), $envelope['k'] ) ) {
			return null;
		}
		$alg    = isset( $envelope['alg'] ) ? (string) $envelope['alg'] : self::ALG_SECRETBOX;
		$nonce  = base64_decode( (string) $envelope['n'], true );
		$cipher = base64_decode( (string) $envelope['c'], true );
		if ( false === $nonce || false === $cipher ) {
			return null;
		}
		try {
			if ( self::ALG_AES_GCM === $alg ) {
				if ( ! self::openssl_available() || ! isset( $envelope['t'] ) || ! is_string( $envelope['t'] ) ) {
					return null;
				}
				$tag = base64_decode( $envelope['t'], true );
				if ( false === $tag ) {
					return null;
				}
				$plain = openssl_decrypt( $cipher, 'aes-256-gcm', self::derived_key(), OPENSSL_RAW_DATA, $nonce, $tag );
			} else {
				if ( ! self::sodium_available() || SODIUM_CRYPTO_SECRETBOX_NONCEBYTES !== strlen( $nonce ) ) {
					return null;
				}
				$plain = sodium_crypto_secretbox_open( $cipher, $nonce, self::derived_key() );
			}
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			return null;
		}
		if ( false === $plain || ! is_string( $plain ) ) {
			return null;
		}

		return $plain;
	}

	private static function choose_alg(): ?string {
		if ( null !== self::$force_alg ) {
			if ( self::ALG_AES_GCM === self::$force_alg && self::openssl_available() ) {
				return self::ALG_AES_GCM;
			}
			if ( self::ALG_SECRETBOX === self::$force_alg && self::sodium_available() ) {
				return self::ALG_SECRETBOX;
			}

			return null;
		}
		if ( self::sodium_available() ) {
			return self::ALG_SECRETBOX;
		}
		if ( self::openssl_available() ) {
			return self::ALG_AES_GCM;
		}

		return null;
	}

	private static function sodium_available(): bool {
		return function_exists( 'sodium_crypto_secretbox' )
			&& function_exists( 'sodium_crypto_secretbox_open' )
			&& defined( 'SODIUM_CRYPTO_SECRETBOX_KEYBYTES' )
			&& defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' );
	}

	private static function openssl_available(): bool {
		return function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_decrypt' );
	}

	private static function derived_key(): string {
		if ( null !== self::$test_material ) {
			$material = self::$test_material;
		} else {
			$auth     = function_exists( 'wp_salt' ) ? (string) wp_salt( 'auth' ) : 'handl-aicac-auth';
			$secure   = function_exists( 'wp_salt' ) ? (string) wp_salt( 'secure_auth' ) : 'handl-aicac-secure';
			$material = $auth . '|' . $secure;
		}
		$hash = hash( 'sha256', $material . '|' . self::KEY_CONTEXT, true );

		return substr( $hash, 0, 32 );
	}
}
