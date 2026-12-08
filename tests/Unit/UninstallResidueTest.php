<?php
/**
 * Unit tests for AICAC-CLEAN-EXIT (#528) residue sweep.
 *
 * @package HandL_AICAC
 */

declare(strict_types=1);

namespace HandL\AICAC\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class UninstallResidueTest extends TestCase {

	/** @var string */
	private string $uploads = '';

	protected function setUp(): void {
		parent::setUp();
		if ( ! defined( 'HANDL_AICAC_UNINSTALL_HELPERS' ) ) {
			define( 'HANDL_AICAC_UNINSTALL_HELPERS', true );
		}
		require_once HANDL_AICAC_DIR . '/uninstall.php';

		$GLOBALS['handl_aicac_test_options']    = array();
		$GLOBALS['handl_aicac_test_transients'] = array();
		$GLOBALS['handl_aicac_test_cron']       = array();
		$GLOBALS['handl_aicac_test_user_meta']  = array();
		$GLOBALS['handl_aicac_test_roles']      = array();

		$this->uploads = sys_get_temp_dir() . '/handl-aicac-uninstall-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->uploads . '/handl-aicac-siem', 0755, true );
		mkdir( $this->uploads . '/handl-aicac/legal-holds', 0755, true );
		mkdir( $this->uploads . '/neighbor-keep', 0755, true );
		file_put_contents( $this->uploads . '/handl-aicac-siem/activity.log', "siem\n" );
		file_put_contents( $this->uploads . '/handl-aicac/rollback-watermark.json', "{}\n" );
		file_put_contents( $this->uploads . '/neighbor-keep/stay.txt', "ok\n" );
		$GLOBALS['handl_aicac_test_uploads_basedir'] = $this->uploads;
	}

	protected function tearDown(): void {
		$GLOBALS['handl_aicac_test_options']    = array();
		$GLOBALS['handl_aicac_test_transients'] = array();
		$GLOBALS['handl_aicac_test_cron']       = array();
		unset(
			$GLOBALS['handl_aicac_test_user_meta'],
			$GLOBALS['handl_aicac_test_roles'],
			$GLOBALS['handl_aicac_test_uploads_basedir']
		);
		$this->rmtree( $this->uploads );
		parent::tearDown();
	}

	private function rmtree( string $dir ): void {
		if ( '' === $dir ) {
			return;
		}
		if ( is_link( $dir ) ) {
			unlink( $dir );
			return;
		}
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( scandir( $dir ) ?: array() as $f ) {
			if ( '.' === $f || '..' === $f ) {
				continue;
			}
			$path = $dir . '/' . $f;
			if ( is_link( $path ) ) {
				unlink( $path );
			} elseif ( is_dir( $path ) ) {
				$this->rmtree( $path );
			} else {
				unlink( $path );
			}
		}
		rmdir( $dir );
	}

	/**
	 * @return list<string>
	 */
	private function remaining_prefixed_user_meta_keys(): array {
		$out = array();
		foreach ( $GLOBALS['handl_aicac_test_user_meta'] ?? array() as $meta ) {
			if ( ! is_array( $meta ) ) {
				continue;
			}
			foreach ( array_keys( $meta ) as $key ) {
				if ( 0 === strpos( (string) $key, 'handl_aicac_' ) ) {
					$out[] = (string) $key;
				}
			}
		}
		sort( $out );
		return $out;
	}

	private function seed_residue(): void {
		update_user_meta( 3, 'handl_aicac_aup_ack', array( 'v' => 1 ) );
		update_user_meta( 3, 'handl_aicac_demo_banner_dismissed', '1' );
		update_user_meta( 3, 'handl_aicac_tamper_gap_dismissed', 'x' );
		update_user_meta( 3, 'handl_aicac_user_quota_limit', 5 );
		update_user_meta( 3, 'handl_aicac_user_quota_usage', 2 );
		update_user_meta( 3, 'handl_aicac_welcome_back_last_seen', 100 );
		update_user_meta( 3, 'handl_aicac_whats_new_dismissed', '1.7.0' );
		update_user_meta( 3, 'nickname', 'keep-me' );
		update_user_meta( 9, 'handl_aicac_access_request_notice', array( 'ok' => true ) );

		$admin = (object) array(
			'name'         => 'Administrator',
			'capabilities' => array(
				'manage_options'          => true,
				'handl_aicac_view'        => true,
				'view_site_health_checks' => true,
			),
		);
		$editor = (object) array(
			'name'         => 'Editor',
			'capabilities' => array(
				'handl_aicac_view'        => true,
				'view_site_health_checks' => true,
			),
		);
		$author = (object) array(
			'name'         => 'Author',
			'capabilities' => array(
				'view_site_health_checks' => true,
			),
		);
		$GLOBALS['handl_aicac_test_roles'] = array(
			'administrator' => $admin,
			'editor'        => $editor,
			'author'        => $author,
		);
	}

	public function test_keep_policy_leaves_user_meta_caps_and_files(): void {
		$this->seed_residue();
		update_option( 'handl_aicac_uninstall_policy', 'keep', false );

		\handl_aicac_run_uninstall();

		$this->assertSame(
			array(
				'handl_aicac_access_request_notice',
				'handl_aicac_aup_ack',
				'handl_aicac_demo_banner_dismissed',
				'handl_aicac_tamper_gap_dismissed',
				'handl_aicac_user_quota_limit',
				'handl_aicac_user_quota_usage',
				'handl_aicac_welcome_back_last_seen',
				'handl_aicac_whats_new_dismissed',
			),
			$this->remaining_prefixed_user_meta_keys()
		);
		$this->assertTrue( ! empty( $GLOBALS['handl_aicac_test_roles']['editor']->capabilities['handl_aicac_view'] ) );
		$this->assertTrue( is_dir( $this->uploads . '/handl-aicac-siem' ) );
		$this->assertTrue( is_dir( $this->uploads . '/handl-aicac' ) );
		$this->assertSame( "ok\n", (string) file_get_contents( $this->uploads . '/neighbor-keep/stay.txt' ) );
	}

	public function test_purge_clears_prefixed_user_meta_and_leaves_foreign_meta(): void {
		$this->seed_residue();
		update_option( 'handl_aicac_uninstall_policy', 'purge', false );

		\handl_aicac_run_uninstall();

		$this->assertSame( array(), $this->remaining_prefixed_user_meta_keys() );
		$this->assertSame( 'keep-me', get_user_meta( 3, 'nickname', true ) );
	}

	public function test_purge_removes_view_cap_but_leaves_site_health_without_grant_record(): void {
		$this->seed_residue();
		update_option( 'handl_aicac_uninstall_policy', 'purge', false );

		\handl_aicac_run_uninstall();

		$admin  = $GLOBALS['handl_aicac_test_roles']['administrator'];
		$editor = $GLOBALS['handl_aicac_test_roles']['editor'];
		$author = $GLOBALS['handl_aicac_test_roles']['author'];

		$this->assertTrue( empty( $admin->capabilities['handl_aicac_view'] ) );
		$this->assertTrue( empty( $editor->capabilities['handl_aicac_view'] ) );
		$this->assertTrue( ! empty( $admin->capabilities['view_site_health_checks'] ), 'admin kept Site Health — no grant record' );
		$this->assertTrue( ! empty( $editor->capabilities['view_site_health_checks'] ), 'editor kept Site Health — Caps never recorded the grant' );
		$this->assertTrue( ! empty( $author->capabilities['view_site_health_checks'] ), 'pre-existing Site Health untouched' );
		$this->assertTrue( ! empty( $admin->capabilities['manage_options'] ) );
	}

	public function test_purge_removes_site_health_only_when_grant_record_lists_role(): void {
		$this->seed_residue();
		update_option( 'handl_aicac_uninstall_policy', 'purge', false );
		update_option( \handl_aicac_uninstall_site_health_grants_option_key(), array( 'editor' ), false );

		\handl_aicac_run_uninstall();

		$editor = $GLOBALS['handl_aicac_test_roles']['editor'];
		$author = $GLOBALS['handl_aicac_test_roles']['author'];
		$this->assertTrue( empty( $editor->capabilities['view_site_health_checks'] ) );
		$this->assertTrue( ! empty( $author->capabilities['view_site_health_checks'] ) );
	}

	public function test_purge_removes_siem_and_empty_handl_aicac_leaves_neighbor(): void {
		$this->seed_residue();
		update_option( 'handl_aicac_uninstall_policy', 'purge', false );

		\handl_aicac_run_uninstall();

		$this->assertFalse( is_dir( $this->uploads . '/handl-aicac-siem' ) );
		$this->assertFalse( is_dir( $this->uploads . '/handl-aicac' ) );
		$this->assertTrue( is_file( $this->uploads . '/neighbor-keep/stay.txt' ) );
		$this->assertSame( "ok\n", (string) file_get_contents( $this->uploads . '/neighbor-keep/stay.txt' ) );
	}

	public function test_purge_unlinks_siem_symlink_without_deleting_target(): void {
		$outside = $this->uploads . '/outside-siem-target';
		mkdir( $outside, 0755, true );
		file_put_contents( $outside . '/must-survive.txt', "keep\n" );
		$link = $this->uploads . '/handl-aicac-siem/outside-link';
		$this->assertTrue( symlink( $outside, $link ), 'symlink into SIEM folder' );

		update_option( 'handl_aicac_uninstall_policy', 'purge', false );
		\handl_aicac_run_uninstall();

		$this->assertFalse( is_dir( $this->uploads . '/handl-aicac-siem' ) );
		$this->assertFalse( is_link( $link ) );
		$this->assertTrue( is_dir( $outside ) );
		$this->assertTrue( is_file( $outside . '/must-survive.txt' ) );
		$this->assertSame( "keep\n", (string) file_get_contents( $outside . '/must-survive.txt' ) );
	}

	public function test_purge_unlinks_siem_root_symlink_without_emptying_target(): void {
		$siem = $this->uploads . '/handl-aicac-siem';
		$this->rmtree( $siem );

		$volume = $this->uploads . '/siem-volume-target';
		mkdir( $volume, 0755, true );
		file_put_contents( $volume . '/activity.log', "remote\n" );
		$this->assertTrue( symlink( $volume, $siem ), 'SIEM folder is itself a symlink' );
		$this->assertTrue( is_link( $siem ) );
		$this->assertTrue( is_dir( $siem ) );

		update_option( 'handl_aicac_uninstall_policy', 'purge', false );
		\handl_aicac_run_uninstall();

		$this->assertFalse( is_link( $siem ) );
		$this->assertFalse( file_exists( $siem ) );
		$this->assertTrue( is_dir( $volume ) );
		$this->assertTrue( is_file( $volume . '/activity.log' ) );
		$this->assertSame( "remote\n", (string) file_get_contents( $volume . '/activity.log' ) );
	}

	public function test_purge_leaves_nonempty_handl_aicac_folder(): void {
		file_put_contents( $this->uploads . '/handl-aicac/custom-keep.txt', "mine\n" );
		update_option( 'handl_aicac_uninstall_policy', 'purge', false );

		\handl_aicac_run_uninstall();

		$this->assertTrue( is_dir( $this->uploads . '/handl-aicac' ) );
		$this->assertSame( "mine\n", (string) file_get_contents( $this->uploads . '/handl-aicac/custom-keep.txt' ) );
		$this->assertFalse( is_dir( $this->uploads . '/handl-aicac-siem' ) );
	}

	public function test_guard_rejects_user_meta_keys_without_prefix(): void {
		$violations = $this->scan_user_meta_prefix_violations();
		$this->assertSame(
			array(),
			$violations,
			"User meta keys without handl_aicac_ prefix (uninstall would not remove them):\n" . implode( "\n", $violations )
		);
	}

	public function test_guard_rejects_untracked_role_capabilities(): void {
		$allow = array(
			'handl_aicac_view'          => true,
			'view_site_health_checks'   => true,
			'view_site_health_tests'    => true, // legacy typo Caps strips on apply.
		);
		$violations = $this->scan_role_cap_violations( $allow );
		$this->assertSame(
			array(),
			$violations,
			"Role caps uninstall would not remove (and that are not allowlisted):\n" . implode( "\n", $violations )
		);
	}

	/**
	 * @return list<string>
	 */
	private function scan_user_meta_prefix_violations(): array {
		$dir   = HANDL_AICAC_DIR . '/includes';
		$files = glob( $dir . '/class-handl-aicac-*.php' );
		if ( ! is_array( $files ) ) {
			return array( 'includes scan failed' );
		}

		$violations = array();
		foreach ( $files as $path ) {
			$src = (string) file_get_contents( $path );
			if ( false === strpos( $src, 'update_user_meta' ) && false === strpos( $src, 'add_user_meta' ) ) {
				continue;
			}

			$consts = array();
			if ( preg_match_all( '/const\s+([A-Z0-9_]+)\s*=\s*\'([^\']+)\'/', $src, $m, PREG_SET_ORDER ) ) {
				foreach ( $m as $row ) {
					$consts[ $row[1] ] = $row[2];
				}
			}

			if ( preg_match_all( '/\b(?:update_user_meta|add_user_meta)\s*\(\s*[^,]+,\s*\'([^\']+)\'/', $src, $lit, PREG_SET_ORDER ) ) {
				foreach ( $lit as $row ) {
					$key = $row[1];
					if ( 0 !== strpos( $key, 'handl_aicac_' ) ) {
						$violations[] = basename( $path ) . ': literal user meta `' . $key . '`';
					}
				}
			}

			if ( preg_match_all( '/\b(?:update_user_meta|add_user_meta)\s*\(\s*[^,]+,\s*self::([A-Z0-9_]+)/', $src, $refs, PREG_SET_ORDER ) ) {
				foreach ( $refs as $row ) {
					$name = $row[1];
					if ( ! isset( $consts[ $name ] ) ) {
						$violations[] = basename( $path ) . ': unresolved self::' . $name . ' user meta const';
						continue;
					}
					$key = $consts[ $name ];
					if ( 0 !== strpos( $key, 'handl_aicac_' ) ) {
						$violations[] = basename( $path ) . ': self::' . $name . ' => `' . $key . '`';
					}
				}
			}
		}

		sort( $violations );
		return $violations;
	}

	/**
	 * @param array<string,bool> $allow
	 * @return list<string>
	 */
	private function scan_role_cap_violations( array $allow ): array {
		$dir   = HANDL_AICAC_DIR . '/includes';
		$files = glob( $dir . '/class-handl-aicac-*.php' );
		if ( ! is_array( $files ) ) {
			return array( 'includes scan failed' );
		}

		$violations = array();
		foreach ( $files as $path ) {
			$src = (string) file_get_contents( $path );
			if ( false === strpos( $src, 'add_cap' ) && false === strpos( $src, 'role_add_cap' ) ) {
				continue;
			}

			$consts = array();
			if ( preg_match_all( '/const\s+([A-Z0-9_]+)\s*=\s*\'([^\']+)\'/', $src, $m, PREG_SET_ORDER ) ) {
				foreach ( $m as $row ) {
					$consts[ $row[1] ] = $row[2];
				}
			}

			if ( preg_match_all( '/\b(?:add_cap|role_add_cap)\s*\(\s*(?:\$[a-zA-Z_][\w]*\s*,\s*)?\'([^\']+)\'/', $src, $lit, PREG_SET_ORDER ) ) {
				foreach ( $lit as $row ) {
					$cap = $row[1];
					if ( empty( $allow[ $cap ] ) ) {
						$violations[] = basename( $path ) . ': literal cap `' . $cap . '`';
					}
				}
			}

			if ( preg_match_all( '/\b(?:add_cap|role_add_cap)\s*\(\s*(?:\$[a-zA-Z_][\w]*\s*,\s*)?self::([A-Z0-9_]+)/', $src, $refs, PREG_SET_ORDER ) ) {
				foreach ( $refs as $row ) {
					$name = $row[1];
					if ( ! isset( $consts[ $name ] ) ) {
						continue;
					}
					$cap = $consts[ $name ];
					if ( empty( $allow[ $cap ] ) ) {
						$violations[] = basename( $path ) . ': self::' . $name . ' => `' . $cap . '`';
					}
				}
			}
		}

		sort( $violations );
		return array_values( array_unique( $violations ) );
	}
}
