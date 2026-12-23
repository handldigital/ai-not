<?php
// QA-only state switcher, mounted as mu-plugin in the throwaway Playground.
add_action( 'admin_init', function () {
	$s = isset( $_GET['qa'] ) ? sanitize_key( $_GET['qa'] ) : '';
	if ( '' === $s ) { return; }
	$p = (array) get_option( \HandL\AICAC\Plugin::OPTION_KEY, array() );
	$logging = function ( $on ) use ( $p ) { $p['log_enabled'] = $on; $p['audit_only'] = false; update_option( \HandL\AICAC\Plugin::OPTION_KEY, $p ); };
	if ( 'remove' === $s ) { \HandL\AICAC\Demo_Mode::remove(); }
	if ( 'real' === $s ) {
		\HandL\AICAC\Demo_Mode::remove();
		$logging( true );
		$rows = array();
		foreach ( array( 120, 90 ) as $ago ) { $rows[] = array( 'ts' => time() - $ago, 'decision' => 'deny', 'plugin' => 'akismet/akismet.php', 'provider' => 'openai', 'model' => 'gpt-4o-mini' ); }
		update_option( \HandL\AICAC\Plugin::LOG_OPTION_KEY, $rows, false );
	}
	if ( 'realoff' === $s ) { $logging( false ); }
	if ( 'finish' === $s ) { \HandL\AICAC\Onboarding::complete( \HandL\AICAC\Onboarding::get_state() ); }
	if ( 'demo' === $s ) { delete_option( \HandL\AICAC\Plugin::LOG_OPTION_KEY ); $logging( false ); \HandL\AICAC\Demo_Mode::seed(); }
	if ( 'demolog' === $s ) { $logging( true ); }
	if ( 'demomix' === $s ) {
		$rows = (array) get_option( \HandL\AICAC\Plugin::LOG_OPTION_KEY, array() );
		$rows[] = array( 'ts' => time() - 30, 'decision' => 'deny', 'plugin' => 'akismet/akismet.php', 'provider' => 'openai', 'model' => 'gpt-4o-mini' );
		update_option( \HandL\AICAC\Plugin::LOG_OPTION_KEY, $rows, false );
	}
	if ( 'dismiss' === $s ) {
		$o = \HandL\AICAC\Onboarding::get_state();
		$o['eligible'] = true;
		$o['status']   = 'dismissed';
		\HandL\AICAC\Onboarding::save_state( $o );
	}
	\HandL\AICAC\Dashboard_Widget::bust_cache();
}, 1 );
