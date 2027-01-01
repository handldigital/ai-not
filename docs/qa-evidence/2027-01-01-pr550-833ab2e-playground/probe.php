<?php
/**
 * Plugin Name: Underpass pack probe
 * Description: Evidence-only probe. Not part of the product.
 */

add_action(
	'init',
	static function () {
		if ( ! isset( $_GET['underpass_pack'] ) ) {
			return;
		}
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			status_header( 403 );
			header( 'Content-Type: application/json' );
			echo wp_json_encode( array( 'error' => 'forbidden' ) );
			exit;
		}
		$step = sanitize_key( (string) wp_unslash( $_GET['underpass_pack'] ) );
		header( 'Content-Type: application/json' );
		try {
			echo wp_json_encode( underpass_pack_step( $step ) );
		} catch ( Throwable $e ) {
			echo wp_json_encode(
				array(
					'error' => $e->getMessage(),
					'file'  => $e->getFile(),
					'line'  => $e->getLine(),
				)
			);
		}
		exit;
	}
);

/**
 * @return array<string,mixed>
 */
function underpass_pack_step( string $step ): array {
	if ( 'inspect' === $step ) {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return array( 'error' => 'no prompt fn', 'wp' => get_bloginfo( 'version' ) );
		}
		$builder = wp_ai_client_prompt( 'hello' );
		$builder->using_provider( 'openai' );
		$ref   = new ReflectionClass( $builder );
		$props = array();
		foreach ( $ref->getProperties() as $p ) {
			$p->setAccessible( true );
			$val = $p->getValue( $builder );
			$props[ $p->getName() ] = is_object( $val ) ? get_class( $val ) : gettype( $val );
		}
		$parent = get_parent_class( $builder );
		$pref   = new ReflectionClass( $parent );
		$parent_props = array();
		foreach ( $pref->getProperties() as $p ) {
			$p->setAccessible( true );
			$val = $p->getValue( $builder );
			$parent_props[ $p->getName() ] = is_object( $val ) ? get_class( $val ) : gettype( $val );
		}
		$provider = null;
		$sdk_props = array();
		$bp = $pref->getProperty( 'builder' );
		$bp->setAccessible( true );
		$sdk = $bp->getValue( $builder );
		if ( is_object( $sdk ) ) {
			$sref = new ReflectionClass( $sdk );
			foreach ( $sref->getProperties() as $p ) {
				$p->setAccessible( true );
				$val = $p->getValue( $sdk );
				$sdk_props[ $p->getName() ] = is_object( $val ) ? get_class( $val ) : ( is_array( $val ) ? $val : $val );
			}
		}
		return array(
			'wp'            => get_bloginfo( 'version' ),
			'class'         => get_class( $builder ),
			'props'         => $props,
			'parent'        => $parent,
			'parent_props'  => $parent_props,
			'provider'      => $provider,
			'sdk_props'     => $sdk_props,
			'nested'        => underpass_pack_nest( $sdk ),
			'child_has'     => ( new ReflectionClass( $builder ) )->hasProperty( 'builder' ),
			'parent_has'    => $pref->hasProperty( 'builder' ),
		);
	}
	if ( 'grep' === $step ) {
		return underpass_pack_grep();
	}
	if ( 'arm-failover' === $step ) {
		underpass_pack_policy();
		\HandL\AICAC\Residency::save( array( 'region' => 'none' ) );
		\HandL\AICAC\Underpass::save_settings(
			array(
				'enabled' => true,
				'rules'   => array(
					array(
						'scope'    => 'plugin',
						'key'      => 'underpass-pack.php',
						'provider' => 'mistral',
						'model'    => 'mistral-large',
					),
				),
			)
		);
		\HandL\AICAC\Circuit_Breaker::save_settings( array( 'enabled' => true ) );
		\HandL\AICAC\Circuit_Breaker::trip( 'openai', 'manual' );
		delete_option( 'handl_aicac_recent_calls' );
		return array( 'armed' => 'failover', 'down' => \HandL\AICAC\Circuit_Breaker::provider_row( 'openai' ) );
	}
	if ( 'fire-failover' === $step ) {
		return underpass_pack_fire( 'openai' );
	}
	if ( 'fire-direct' === $step ) {
		sleep( 1 );
		return underpass_pack_fire( 'mistral' );
	}
	if ( 'arm-residency' === $step ) {
		underpass_pack_policy();
		\HandL\AICAC\Deny_Receipt::save_settings(
			array(
				'lookup_enabled'  => true,
				'message_enabled' => false,
			)
		);
		\HandL\AICAC\Residency::save( array( 'region' => 'eu' ) );
		\HandL\AICAC\Underpass::save_settings(
			array(
				'enabled' => true,
				'rules'   => array(
					array(
						'scope'    => 'plugin',
						'key'      => 'underpass-pack.php',
						'provider' => 'anthropic',
						'model'    => 'claude-sonnet',
					),
				),
			)
		);
		\HandL\AICAC\Circuit_Breaker::save_settings( array( 'enabled' => true ) );
		\HandL\AICAC\Circuit_Breaker::trip( 'openai', 'manual' );
		delete_option( 'handl_aicac_recent_calls' );
		return array( 'armed' => 'residency' );
	}
	if ( 'fire-residency' === $step ) {
		return underpass_pack_fire( 'openai' );
	}
	if ( 'arm-healthy' === $step ) {
		underpass_pack_policy();
		\HandL\AICAC\Residency::save( array( 'region' => 'none' ) );
		\HandL\AICAC\Circuit_Breaker::reset_provider( 'openai', 'manual' );
		\HandL\AICAC\Underpass::save_settings(
			array(
				'enabled' => true,
				'rules'   => array(
					array(
						'scope'    => 'plugin',
						'key'      => 'underpass-pack.php',
						'provider' => 'mistral',
						'model'    => 'mistral-large',
					),
				),
			)
		);
		delete_option( 'handl_aicac_recent_calls' );
		return array(
			'armed' => 'healthy',
			'state' => \HandL\AICAC\Circuit_Breaker::provider_row( 'openai' ),
		);
	}
	if ( 'fire-healthy' === $step ) {
		return underpass_pack_fire( 'openai' );
	}

	return array( 'error' => 'unknown step', 'step' => $step );
}

/**
 * @return array<string,mixed>
 */
function underpass_pack_grep(): array {
	global $wpdb;
	$name = 'handl_aicac_underpass';
	$row  = $wpdb->get_row(
		$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ),
		ARRAY_A
	);
	if ( ! is_array( $row ) ) {
		return array(
			'option'  => $name,
			'present' => false,
			'bytes'   => '',
			'len'     => 0,
		);
	}
	$value = (string) $row['option_value'];

	return array(
		'option'  => $name,
		'present' => true,
		'bytes'   => $value,
		'len'     => strlen( $value ),
	);
}

function underpass_pack_policy(): void {
	update_option(
		'handl_aicac_policy',
		array(
			'log_enabled'   => true,
			'alert_on_deny' => false,
		),
		false
	);
}

/**
 * @return array<string,mixed>
 */
function underpass_pack_fire( string $provider ): array {
	if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
		return array( 'error' => 'wp_ai_client_prompt missing' );
	}
	$builder = wp_ai_client_prompt( 'hello from the underpass pack' );
	$builder->using_provider( $provider );
	$snap = class_exists( '\HandL\AICAC\Prompt_Snapshot' )
		? \HandL\AICAC\Prompt_Snapshot::from_builder( $builder )
		: array( 'missing' => true );
	$inner = null;
	try {
		$ref = new ReflectionClass( $builder );
		if ( $ref->hasProperty( 'builder' ) ) {
			$prop = $ref->getProperty( 'builder' );
			$prop->setAccessible( true );
			$sdk = $prop->getValue( $builder );
			$inner = is_object( $sdk ) ? get_class( $sdk ) : gettype( $sdk );
			if ( is_object( $sdk ) ) {
				$iref = new ReflectionClass( $sdk );
				$names = array();
				foreach ( $iref->getProperties() as $p ) {
					$names[] = $p->getName();
				}
				$inner = array(
					'class' => get_class( $sdk ),
					'props' => $names,
				);
				if ( $iref->hasProperty( 'providerIdOrClassName' ) ) {
					$pp = $iref->getProperty( 'providerIdOrClassName' );
					$pp->setAccessible( true );
					$inner['providerIdOrClassName'] = $pp->getValue( $sdk );
				}
			}
		}
	} catch ( Throwable $e ) {
		$inner = array( 'reflect_error' => $e->getMessage() );
	}
	$prevent = apply_filters( 'wp_ai_client_prevent_prompt', false, clone $builder );
	$log     = get_option( 'handl_aicac_recent_calls', array() );
	if ( ! is_array( $log ) ) {
		$log = array();
	}
	$stamped = false;
	if ( $log ) {
		$i    = count( $log ) - 1;
		$last = $log[ $i ];
		if ( is_array( $last ) && empty( $last['underpass'] ) && '' === (string) ( $last['provider'] ?? '' ) ) {
			$last['provider'] = $provider;
			$last['model']    = 'mistral' === $provider ? 'mistral-large' : ( 'openai' === $provider ? 'gpt-4o' : 'claude-sonnet' );
			$log[ $i ]        = $last;
			update_option( 'handl_aicac_recent_calls', $log, false );
			$stamped = true;
		}
	}
	$last = $log ? $log[ count( $log ) - 1 ] : null;
	$attrib = class_exists( '\HandL\AICAC\Attribution' )
		? \HandL\AICAC\Attribution::resolve_from_backtrace()
		: array();

	return array(
		'fired_provider' => $provider,
		'stamped_provider' => $stamped,
		'prevent'        => (bool) $prevent,
		'snap'           => $snap,
		'inner'          => $inner,
		'log_count'      => count( $log ),
		'last'           => $last,
		'attrib'         => $attrib,
		'rows'           => $log,
	);
}

function underpass_pack_nest( $obj, int $depth = 0 ): array {
	if ( ! is_object( $obj ) || $depth > 2 ) {
		return array( 'type' => gettype( $obj ) );
	}
	$out = array( 'class' => get_class( $obj ) );
	$ref = new ReflectionClass( $obj );
	foreach ( $ref->getProperties() as $p ) {
		$p->setAccessible( true );
		try {
			$val = $p->getValue( $obj );
		} catch ( Throwable $e ) {
			$out[ $p->getName() ] = 'err';
			continue;
		}
		if ( is_object( $val ) ) {
			$out[ $p->getName() ] = $depth >= 1 ? get_class( $val ) : underpass_pack_nest( $val, $depth + 1 );
		} elseif ( is_array( $val ) ) {
			$out[ $p->getName() ] = $val;
		} else {
			$out[ $p->getName() ] = $val;
		}
	}
	return $out;
}
