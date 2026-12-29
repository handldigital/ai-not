<?php
/**
 * Admin UI.
 *
 * @package HandL_AICAC
 */

namespace HandL\AICAC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Admin {
	private const LOG_FILTER_UNKNOWN = Audit_Export::FILTER_UNKNOWN;

	/** Legacy Settings → HandL AI Access slug. Hidden; GET redirects to the new menu. */
	public const LEGACY_PAGE_SLUG = 'handl-ai-connector-access-control';

	/** Top-level menu / Dashboard submenu slug. */
	public const MENU_SLUG = 'handl-aicac';

	/**
	 * Focused-screen keys → admin.php page slugs.
	 *
	 * @var array<string, string>
	 */
	public const SCREEN_SLUGS = array(
		'dashboard'    => 'handl-aicac',
		'rules'        => 'handl-aicac-rules',
		'protections'  => 'handl-aicac-protections',
		'activity'     => 'handl-aicac-activity',
		'insights'     => 'handl-aicac-insights',
		'policy-tools' => 'handl-aicac-policy-tools',
		'alerts'       => 'handl-aicac-alerts',
	);

	/**
	 * Named form controls per Rules matrix plugin row on the rules save form.
	 *
	 * Counted against the row renderer: rule, expire_preset, expire_date,
	 * rule_note, five operation-family selects, model_force provider + model,
	 * plugin_budgets amount + mode. Bulk/snooze/renew controls use other forms.
	 */
	public const RULES_MATRIX_FIELDS_PER_ROW = 13;

	/**
	 * Non-row inputs on the Rules save form (nonce, referer, tab/filters, pager
	 * args, action slot, expected sentinel, submit). Cushion above the literal
	 * ~11 so a future chrome field does not re-enable a dead 100 option on
	 * default PHP max_input_vars=1000.
	 */
	public const RULES_MATRIX_FIXED_INPUT_VARS = 17;

	/** Default Activity log rows per page (read-only table; not max_input_vars gated). */
	public const ACTIVITY_DEFAULT_PER_PAGE = 50;

	/**
	 * @var array{decision:string,operation:string,provider:string,model:string,plugin:string,source:string}
	 */
	private array $log_filters = array(
		'decision'  => '',
		'operation' => '',
		'provider'  => '',
		'model'     => '',
		'plugin'    => '',
		'source'    => '',
	);

	/** Set when Activity save rejects an invalid webhook URL (AC6). */
	private bool $webhook_url_rejected = false;

	/**
	 * AICAC-BULK result for Rules-tab inline notices.
	 *
	 * @var null|array{status:string,updated?:int}
	 */
	private ?array $bulk_result = null;

	/** Set when a Rules save is refused because the POST was truncated. */
	private bool $rules_save_truncated = false;

	/**
	 * AICAC-SIM dry-run result for Rules-tab panel (never persists policy).
	 *
	 * @var null|array<string,mixed>
	 */
	private ?array $sim_result = null;

	private static ?Admin $instance = null;

	public static function instance(): Admin {
		if ( null === self::$instance ) {
			self::$instance = new Admin();
		}
		return self::$instance;
	}

	public static function normalize_screen( string $screen ): string {
		$screen = sanitize_key( $screen );
		if ( 'log' === $screen || 'profile' === $screen ) {
			return 'activity';
		}
		if ( 'whats-new' === $screen ) {
			return 'dashboard';
		}
		if ( isset( self::SCREEN_SLUGS[ $screen ] ) ) {
			return $screen;
		}
		return 'dashboard';
	}

	public static function screen_slug( string $screen ): string {
		return self::SCREEN_SLUGS[ self::normalize_screen( $screen ) ];
	}

	public static function screen_from_page_slug( string $page ): string {
		$page = sanitize_key( $page );
		if ( self::LEGACY_PAGE_SLUG === $page ) {
			return 'dashboard';
		}
		foreach ( self::SCREEN_SLUGS as $screen => $slug ) {
			if ( $slug === $page ) {
				return $screen;
			}
		}
		return 'dashboard';
	}

	/**
	 * Admin URL for a focused screen.
	 *
	 * @param array<string, scalar> $args
	 */
	public static function screen_url( string $screen, array $args = array() ): string {
		$requested = sanitize_key( $screen );
		if ( isset( $args['handl_aicac_tab'] ) ) {
			$from_tab = sanitize_key( (string) $args['handl_aicac_tab'] );
			if ( '' !== $from_tab && ( '' === $requested || 'dashboard' === $requested ) ) {
				$requested = $from_tab;
			}
		}
		if ( '' === $requested ) {
			$requested = 'dashboard';
		}
		$keep_tab = ( 'profile' === $requested || 'whats-new' === $requested );
		unset( $args['page'], $args['handl_aicac_tab'] );
		if ( $keep_tab ) {
			$args['handl_aicac_tab'] = $requested;
		}
		$query = array_merge(
			array( 'page' => self::screen_slug( $requested ) ),
			$args
		);
		return add_query_arg( $query, admin_url( 'admin.php' ) );
	}

	/**
	 * Convert a legacy page+tab query array into a new-menu URL.
	 *
	 * @param array<string, scalar> $args
	 */
	public static function redirect_url( array $args ): string {
		$screen = 'dashboard';
		if ( isset( $args['handl_aicac_tab'] ) && is_scalar( $args['handl_aicac_tab'] ) ) {
			$screen = (string) $args['handl_aicac_tab'];
		}
		return self::screen_url( $screen, $args );
	}

	/**
	 * Map a legacy options-general.php GET payload to the new admin.php URL.
	 *
	 * @param array<string, mixed> $get
	 */
	public static function legacy_redirect_url( array $get ): string {
		$tab = 'dashboard';
		if ( isset( $get['handl_aicac_tab'] ) && is_scalar( $get['handl_aicac_tab'] ) ) {
			$tab = sanitize_key( (string) $get['handl_aicac_tab'] );
		}
		unset( $get['page'], $get['handl_aicac_tab'] );
		$args = array();
		foreach ( $get as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$args[ (string) $key ] = $value;
			}
		}
		if ( 'profile' === $tab || 'whats-new' === $tab ) {
			$args['handl_aicac_tab'] = $tab;
		}
		return self::screen_url( $tab, $args );
	}

	public function init(): void {
		if ( ! is_admin() ) {
			return;
		}

		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_print_footer_scripts', array( $this, 'print_menu_keyboard_script' ) );
		add_action( 'admin_init', array( $this, 'maybe_handle_file_downloads' ) );
		add_action( 'admin_init', array( $this, 'maybe_redirect_legacy_settings_url' ) );
		add_action( 'admin_init', array( Caps::class, 'ensure_registered' ) );
		add_action( 'handl_aicac_protections_settings', array( $this, 'render_residency_settings_rows' ) );
	}

	/**
	 * Shared capability gate (single current_user_can for authz inventory).
	 */
	private function user_can_manage_options(): bool {
		return Caps::user_can_manage();
	}

	/**
	 * Open plugin screens (manage or auditor view).
	 */
	private function user_can_view_screens(): bool {
		return Caps::user_can_view();
	}

	public function enqueue_assets( string $hook_suffix ): void {
		if ( ! self::is_plugin_admin_hook( $hook_suffix ) ) {
			return;
		}

		wp_enqueue_style(
			'handl-aicac-admin',
			HANDL_AICAC_URL . 'assets/admin.css',
			array(),
			HANDL_AICAC_VERSION
		);

		// AICAC-PREMIUM-POLISH (#248): submit spinner + disclosure safety net.
		wp_enqueue_script(
			'handl-aicac-admin',
			HANDL_AICAC_URL . 'assets/admin.js',
			array(),
			HANDL_AICAC_VERSION,
			true
		);

		if ( Caps::is_read_only() ) {
			wp_enqueue_script(
				'handl-aicac-read-only',
				HANDL_AICAC_URL . 'assets/admin-read-only.js',
				array(),
				HANDL_AICAC_VERSION,
				true
			);
			wp_add_inline_script(
				'handl-aicac-read-only',
				'window.handlAicacReadOnly=' . wp_json_encode(
					array(
						'exportActions' => Caps::READ_EXPORT_ACTIONS,
					)
				) . ';',
				'before'
			);
		}

		// AICAC-FIND (#198): type-ahead jump across registered settings.
		if ( class_exists( Settings_Search::class ) ) {
			$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen id.
			Settings_Search::enqueue( self::screen_from_page_slug( $page ) );
		}
	}

	/**
	 * Whether admin_enqueue_scripts should load plugin assets for this screen.
	 *
	 * WP prefixes custom top-level submenu hooks with sanitize_title( menu title ),
	 * e.g. ai-access-control_page_handl-aicac-rules — not handl-aicac_page_*.
	 */
	public static function is_plugin_admin_hook( string $hook_suffix ): bool {
		if (
			'settings_page_handl-ai-connector-access-control' === $hook_suffix
			|| 'admin_page_handl-ai-connector-access-control' === $hook_suffix
		) {
			return true;
		}
		if ( 0 === strpos( $hook_suffix, 'toplevel_page_handl-aicac' ) ) {
			return true;
		}
		// Title-sanitized parent prefix + our screen slug, or legacy handl-aicac_page_*.
		if ( false !== strpos( $hook_suffix, '_page_handl-aicac' ) ) {
			return true;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen id.
		if ( '' === $page ) {
			return false;
		}
		return self::MENU_SLUG === $page
			|| self::LEGACY_PAGE_SLUG === $page
			|| in_array( $page, self::SCREEN_SLUGS, true );
	}

	/**
	 * Enter on an AI Access Control submenu item follows that item's href.
	 *
	 * WP core leaves submenu <li> / off-screen flyout nodes in the tab order
	 * without activating their child <a>; native Enter then no-ops and the
	 * current Dashboard URL is unchanged.
	 */
	public function print_menu_keyboard_script(): void {
		echo '<script id="handl-aicac-menu-keyboard">';
		echo '(function(){';
		echo 'var root=document.getElementById("toplevel_page_handl-aicac");';
		echo 'if(!root){return;}';
		echo 'root.addEventListener("keydown",function(event){';
		echo 'if(event.key!=="Enter"||event.metaKey||event.ctrlKey||event.altKey||event.shiftKey){return;}';
		echo 'var t=event.target;';
		echo 'if(!t||!root.contains(t)){return;}';
		echo 'if(t.closest&&t.closest("input,textarea,select,button")){return;}';
		echo 'var link=t.closest?t.closest(".wp-submenu a"):null;';
		echo 'if(!link){var item=t.closest?t.closest(".wp-submenu li"):null;';
		echo 'if(item&&!item.classList.contains("wp-submenu-head")){link=item.querySelector("a");}}';
		echo 'if(!link||!link.href){return;}';
		echo 'event.preventDefault();';
		echo 'window.location.assign(link.href);';
		echo '},true);';
		echo '})();';
		echo '</script>' . "\n";
	}

	public function register_menu(): void {
		$cap      = Caps::VIEW;
		$callback = array( $this, 'render_page' );
		$title    = __( 'AI Access Control', 'handl-ai-connector-access-control' );

		add_menu_page(
			$title,
			$title,
			$cap,
			self::MENU_SLUG,
			$callback,
			'dashicons-shield-alt',
			80
		);

		$screens = array(
			'dashboard'    => __( 'Dashboard', 'handl-ai-connector-access-control' ),
			'rules'        => __( 'Rules', 'handl-ai-connector-access-control' ),
			'protections'  => __( 'Protections', 'handl-ai-connector-access-control' ),
			'activity'     => __( 'Activity', 'handl-ai-connector-access-control' ),
			'insights'     => __( 'Insights', 'handl-ai-connector-access-control' ),
			'policy-tools' => __( 'Policy Tools', 'handl-ai-connector-access-control' ),
			'alerts'       => __( 'Alerts & Settings', 'handl-ai-connector-access-control' ),
		);
		foreach ( $screens as $screen => $label ) {
			add_submenu_page(
				self::MENU_SLUG,
				$label,
				$label,
				$cap,
				self::SCREEN_SLUGS[ $screen ],
				$callback
			);
		}

		add_options_page(
			__( 'HandL AI Access', 'handl-ai-connector-access-control' ),
			__( 'HandL AI Access', 'handl-ai-connector-access-control' ),
			$cap,
			self::LEGACY_PAGE_SLUG,
			array( $this, 'render_legacy_page' )
		);
		remove_submenu_page( 'options-general.php', self::LEGACY_PAGE_SLUG );
	}

	public function render_legacy_page(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( 'POST' !== $method ) {
			$this->redirect_legacy_get();
			return;
		}
		$this->render_page();
	}

	public function maybe_redirect_legacy_settings_url(): void {
		if ( ! is_admin() ) {
			return;
		}
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( self::LEGACY_PAGE_SLUG !== $page ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( 'GET' !== $method ) {
			return;
		}
		if ( ! $this->user_can_view_screens() ) {
			return;
		}
		$this->redirect_legacy_get();
	}

	private function redirect_legacy_get(): void {
		wp_safe_redirect( self::legacy_redirect_url( $_GET ) );
		exit;
	}

	/**
	 * Stream export downloads on admin_init — before any admin HTML output.
	 *
	 * Handling these inside render_page() leaves the buffered admin chrome in the
	 * response body, so browsers save an HTML document with a .csv/.json filename.
	 */
	public function maybe_handle_file_downloads(): void {
		if ( ! isset( $_POST['handl_aicac_action'] ) ) {
			return;
		}

		$posted_action = sanitize_key( wp_unslash( (string) $_POST['handl_aicac_action'] ) );
		if ( 'export_log' !== $posted_action && 'export_rules' !== $posted_action && 'export_audit_report' !== $posted_action && 'export_prune_candidates' !== $posted_action && 'pack_export_backup' !== $posted_action && 'download_latest_backup' !== $posted_action ) {
			return;
		}

		$back = Halt::admin_page_url( self::MENU_SLUG );
		if ( ! $this->user_can_view_screens() ) {
			Halt::permission_denied(
				__( 'You do not have permission to access this page.', 'handl-ai-connector-access-control' ),
				$back
			);

			return;
		}

		if ( ! $this->user_can_manage_options() && ! Caps::is_read_export_action( $posted_action ) ) {
			Halt::permission_denied(
				__( 'You do not have permission to change AI Access Control settings.', 'handl-ai-connector-access-control' ),
				$back
			);

			return;
		}

		if ( 'export_log' === $posted_action ) {
			check_admin_referer( 'handl_aicac_export_log', 'handl_aicac_nonce' );
			$this->log_filters = $this->parse_log_filters();
			$this->handle_export_log();
		}

		if ( 'export_rules' === $posted_action ) {
			check_admin_referer( 'handl_aicac_export_rules', 'handl_aicac_nonce' );
			$this->handle_export_rules();
		}

		if ( 'export_prune_candidates' === $posted_action ) {
			check_admin_referer( 'handl_aicac_export_prune_candidates', 'handl_aicac_nonce' );
			$this->handle_export_prune_candidates();
		}

		if ( 'pack_export_backup' === $posted_action ) {
			check_admin_referer( 'handl_aicac_pack_export_backup', 'handl_aicac_nonce' );
			$this->handle_pack_export_backup();
		}

		if ( 'export_audit_report' === $posted_action ) {
			check_admin_referer( 'handl_aicac_export_audit_report', 'handl_aicac_nonce' );
			$this->handle_export_audit_report();
		}

		if ( 'download_latest_backup' === $posted_action ) {
			check_admin_referer( 'handl_aicac_download_latest_backup', 'handl_aicac_nonce' );
			$this->handle_download_latest_backup();
		}
	}

	/**
	 * AICAC-22 defense-in-depth: re-verify capability + CSRF inside private mutators.
	 *
	 * render_page already gates manage_options and checks the action nonce before
	 * dispatch. This aborts again if a future call site invokes a mutator without
	 * those checks (public refactor, REST/AJAX, admin-post).
	 *
	 * @param string $nonce_action Same action string as the dispatch check_admin_referer.
	 */
	private function require_admin_mutation( string $nonce_action ): void {
		if ( ! Caps::user_can_manage() ) {
			Halt::permission_denied(
				__( 'You do not have permission to access this page.', 'handl-ai-connector-access-control' ),
				Halt::admin_page_url( self::MENU_SLUG )
			);

			return;
		}
		check_admin_referer( $nonce_action, 'handl_aicac_nonce' );
	}

	/* ------------------------------------------------------------------
	 * AICAC-PREMIUM-POLISH (#248): shared screen shell.
	 *
	 * These helpers only emit wrapper markup. They never open or close a
	 * <form>, never move an input between forms, and never change a name,
	 * nonce, or action. Screens keep their existing form boundaries.
	 * ------------------------------------------------------------------ */

	/**
	 * Screen name, approved one-line purpose, and content-width mode.
	 *
	 * Rules and Activity use the available width; everything else is capped
	 * at 1200px. Wide tables scroll inside their own framed region.
	 *
	 * @return array{title:string,purpose:string,width:string}|null
	 */
	private static function screen_meta( string $tab ): ?array {
		$meta = array(
			'dashboard'    => array(
				'title'   => __( 'Dashboard', 'handl-ai-connector-access-control' ),
				'purpose' => __( 'See current AI access, recent activity, and anything that needs attention.', 'handl-ai-connector-access-control' ),
				'width'   => 'narrow',
			),
			'rules'        => array(
				'title'   => __( 'Rules', 'handl-ai-connector-access-control' ),
				'purpose' => __( 'Choose which plugins can use AI and add limits when needed.', 'handl-ai-connector-access-control' ),
				'width'   => 'wide',
			),
			'protections'  => array(
				'title'   => __( 'Protections', 'handl-ai-connector-access-control' ),
				'purpose' => __( 'Set site-wide safeguards for AI use.', 'handl-ai-connector-access-control' ),
				'width'   => 'narrow',
			),
			'activity'     => array(
				'title'   => __( 'Activity', 'handl-ai-connector-access-control' ),
				'purpose' => __( 'Review AI calls and the rules applied to them.', 'handl-ai-connector-access-control' ),
				'width'   => 'wide',
			),
			'insights'     => array(
				'title'   => __( 'Insights', 'handl-ai-connector-access-control' ),
				'purpose' => __( 'See patterns in AI use and estimated spend.', 'handl-ai-connector-access-control' ),
				'width'   => 'narrow',
			),
			'policy-tools' => array(
				'title'   => __( 'Policy Tools', 'handl-ai-connector-access-control' ),
				'purpose' => __( 'Test, back up, and restore policy settings.', 'handl-ai-connector-access-control' ),
				'width'   => 'narrow',
			),
			'alerts'       => array(
				'title'   => __( 'Alerts & Settings', 'handl-ai-connector-access-control' ),
				'purpose' => __( 'Control activity logging, alerts, reports, and data retention.', 'handl-ai-connector-access-control' ),
				'width'   => 'narrow',
			),
		);

		return $meta[ $tab ] ?? null;
	}

	/**
	 * Compact screen header: name plus its approved one-line purpose.
	 */
	private function render_screen_header( string $tab ): void {
		$meta = self::screen_meta( $tab );
		if ( null === $meta ) {
			return;
		}
		echo '<div class="handl-aicac-screen-header">';
		echo '<div class="handl-aicac-screen-header__text">';
		echo '<h2 class="handl-aicac-screen-title">' . esc_html( $meta['title'] ) . '</h2>';
		echo '<p class="handl-aicac-screen-purpose">' . esc_html( $meta['purpose'] ) . '</p>';
		echo '</div>';
		if ( class_exists( Settings_Search::class ) ) {
			Settings_Search::render_box();
		}
		echo '</div>';
	}

	/**
	 * Open a primary section card. Primary sections always start visible.
	 */
	private function section_open( string $title, string $desc = '', string $id = '', string $extra_class = '' ): void {
		$class = 'handl-aicac-section';
		if ( '' !== $extra_class ) {
			$class .= ' ' . $extra_class;
		}
		echo '<section class="' . esc_attr( $class ) . '"';
		if ( '' !== $id ) {
			echo ' id="' . esc_attr( $id ) . '"';
		}
		echo '>';
		if ( '' !== $title ) {
			echo '<div class="handl-aicac-section__header">';
			echo '<h2 class="handl-aicac-section__title">' . esc_html( $title ) . '</h2>';
			if ( '' !== $desc ) {
				echo '<p class="handl-aicac-section__desc">' . esc_html( $desc ) . '</p>';
			}
			echo '</div>';
		}
		echo '<div class="handl-aicac-section__body">';
	}

	private function section_close(): void {
		echo '</div></section>';
	}

	/**
	 * Open a secondary section as a native disclosure.
	 *
	 * $open must be true whenever the section carries a validation error,
	 * confirmation, preview, or action result — an error is never hidden
	 * behind a closed disclosure.
	 */
	private function disclosure_open( string $title, bool $open = false, string $id = '', string $summary_note = '' ): void {
		echo '<details class="handl-aicac-disclosure"';
		if ( '' !== $id ) {
			echo ' id="' . esc_attr( $id ) . '"';
		}
		echo $open ? ' open' : '';
		echo '>';
		echo '<summary>';
		echo '<span class="handl-aicac-disclosure__title">' . esc_html( $title ) . '</span>';
		if ( '' !== $summary_note ) {
			echo '<span class="handl-aicac-disclosure__summary-note">' . esc_html( $summary_note ) . '</span>';
		}
		echo '</summary>';
		echo '<div class="handl-aicac-disclosure__body">';
	}

	private function disclosure_close(): void {
		echo '</div></details>';
	}

	/**
	 * Frame a wide table so it scrolls inside its own region instead of
	 * forcing horizontal scroll on the whole page.
	 */
	private function table_frame_open(): void {
		echo '<div class="handl-aicac-table-frame"><div class="handl-aicac-table-frame__scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Scrollable table', 'handl-ai-connector-access-control' ) . '">';
	}

	private function table_frame_close(): void {
		echo '</div></div>';
	}

	/**
	 * Sticky bottom save bar inside the content area.
	 *
	 * The spacer keeps the bar clear of the final row, the pager, and the
	 * WordPress footer when the page is scrolled to the end.
	 */
	private function render_sticky_save_bar( string $label, string $note = '', string $form_id = '', bool $emit_action = false ): void {
		echo '<div class="handl-aicac-sticky-save-spacer" aria-hidden="true"></div>';
		echo '<div class="handl-aicac-sticky-save">';
		echo '<button type="submit"';
		if ( $emit_action ) {
			echo ' name="handl_aicac_action" value="save"';
		}
		echo ' class="button button-primary"';
		if ( '' !== $form_id ) {
			echo ' form="' . esc_attr( $form_id ) . '"';
		}
		echo ' data-aicac-action="save">';
		echo esc_html( $label );
		echo '</button>';
		if ( '' !== $note ) {
			echo '<p class="handl-aicac-sticky-save__note">' . esc_html( $note ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Shared empty state: one sentence, optional single recovery action.
	 */
	private function render_empty_state( string $message, string $action_label = '', string $action_url = '' ): void {
		echo '<p class="handl-aicac-empty">' . esc_html( $message );
		if ( '' !== $action_label && '' !== $action_url ) {
			echo '<a class="handl-aicac-empty__action" href="' . esc_url( $action_url ) . '">' . esc_html( $action_label ) . '</a>';
		}
		echo '</p>';
	}

	public function render_page(): void {
		if ( ! $this->user_can_view_screens() ) {
			Halt::permission_denied(
				__( 'You do not have permission to access this page.', 'handl-ai-connector-access-control' ),
				Halt::admin_page_url( self::MENU_SLUG )
			);

			return;
		}

		// F5: Dashboard is default (board Q2). "log" aliases Activity for old bookmarks.
		$page = isset( $_REQUEST['page'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['page'] ) ) : self::MENU_SLUG;
		$tab  = self::screen_from_page_slug( $page );
		if ( isset( $_REQUEST['handl_aicac_tab'] ) ) {
			$req_tab = sanitize_key( wp_unslash( (string) $_REQUEST['handl_aicac_tab'] ) );
			if ( 'profile' === $req_tab || 'whats-new' === $req_tab ) {
				$tab = $req_tab;
			} elseif ( self::LEGACY_PAGE_SLUG === $page ) {
				if ( 'log' === $req_tab ) {
					$tab = 'activity';
				} elseif ( in_array( $req_tab, array( 'dashboard', 'rules', 'activity', 'insights', 'protections', 'policy-tools', 'alerts' ), true ) ) {
					$tab = $req_tab;
				}
			}
		}
		if ( ! in_array( $tab, array( 'dashboard', 'rules', 'protections', 'activity', 'insights', 'policy-tools', 'alerts', 'profile', 'whats-new' ), true ) ) {
			$tab = 'dashboard';
		}

		$plugin_status_filter = 'all';
		if ( isset( $_REQUEST['handl_aicac_status'] ) ) {
			$plugin_status_filter = sanitize_text_field( wp_unslash( (string) $_REQUEST['handl_aicac_status'] ) );
		}
		if ( 'active' !== $plugin_status_filter && 'inactive' !== $plugin_status_filter ) {
			$plugin_status_filter = 'all';
		}

		$plugin_access_filter = 'all';
		if ( isset( $_REQUEST['handl_aicac_access'] ) ) {
			$plugin_access_filter = sanitize_text_field( wp_unslash( (string) $_REQUEST['handl_aicac_access'] ) );
		}
		if ( 'effective-allow' !== $plugin_access_filter && 'effective-deny' !== $plugin_access_filter && 'default-only' !== $plugin_access_filter && 'pending-review' !== $plugin_access_filter ) {
			$plugin_access_filter = 'all';
		}

		$plugin_rules_search = '';
		if ( isset( $_REQUEST['handl_aicac_s'] ) ) {
			$plugin_rules_search = self::sanitize_rules_search( wp_unslash( (string) $_REQUEST['handl_aicac_s'] ) );
		}

		$rules_per_page_allowed = self::rules_allowed_per_page();
		$plugin_rules_per_page  = Pager::DEFAULT_PER_PAGE;
		if ( isset( $_REQUEST[ Pager::PER_PAGE_ARG ] ) ) {
			$plugin_rules_per_page = Pager::sanitize_per_page(
				wp_unslash( (string) $_REQUEST[ Pager::PER_PAGE_ARG ] ),
				$rules_per_page_allowed
			);
		} else {
			$plugin_rules_per_page = Pager::sanitize_per_page(
				Pager::DEFAULT_PER_PAGE,
				$rules_per_page_allowed
			);
		}

		$plugin_rules_page_raw = 1;
		if ( isset( $_REQUEST[ Pager::PAGE_ARG ] ) ) {
			$plugin_rules_page_raw = wp_unslash( (string) $_REQUEST[ Pager::PAGE_ARG ] );
		}

		$this->log_filters = $this->parse_log_filters();

		if ( isset( $_POST['handl_aicac_action'] ) ) {
			$posted_action = sanitize_key( wp_unslash( (string) $_POST['handl_aicac_action'] ) );
			if ( ! $this->user_can_manage_options() && ! Caps::is_read_export_action( $posted_action ) ) {
				Halt::permission_denied(
					__( 'You do not have permission to change AI Access Control settings.', 'handl-ai-connector-access-control' ),
					Halt::admin_page_url( self::MENU_SLUG )
				);

				return;
			}
			if ( 'save_auditor_roles' === $posted_action ) {
				check_admin_referer( 'handl_aicac_save_auditor_roles', 'handl_aicac_nonce' );
				$this->handle_save_auditor_roles();
			}
			if ( 'quick_rule' === $posted_action ) {
				check_admin_referer( 'handl_aicac_quick_rule', 'handl_aicac_nonce' );
				$this->handle_quick_rule_redirect( $this->log_filters );
			}
			if ( 'send_denial_digest' === $posted_action ) {
				check_admin_referer( 'handl_aicac_send_digest', 'handl_aicac_nonce' );
				Alerts::instance()->send_digest();
				$redirect = self::redirect_url( array(
						'page'                    => 'handl-ai-connector-access-control',
						'handl_aicac_tab'         => 'activity',
						'handl_aicac_digest_sent' => '1',
					) );
				wp_safe_redirect( $redirect );
				exit;
			}
			if ( 'send_test_webhook' === $posted_action ) {
				check_admin_referer( 'handl_aicac_send_test_webhook', 'handl_aicac_nonce' );
				$result     = Alerts::send_test_webhook_detailed( Policy::get_policy() );
				$ok         = ! empty( $result['ok'] );
				$return_tab = 'activity';
				if ( isset( $_POST['handl_aicac_tab'] ) ) {
					$candidate = sanitize_key( wp_unslash( (string) $_POST['handl_aicac_tab'] ) );
					if ( in_array( $candidate, array( 'activity', 'dashboard' ), true ) ) {
						$return_tab = $candidate;
					}
				}
				$args = array(
					'page'                       => 'handl-ai-connector-access-control',
					'handl_aicac_tab'            => $return_tab,
					'handl_aicac_webhook_tested' => $ok ? '1' : '0',
				);
				if ( null !== $result['http_status'] ) {
					$args['handl_aicac_webhook_http'] = (string) (int) $result['http_status'];
				}
				if ( ! empty( $result['retries'] ) ) {
					$args['handl_aicac_webhook_retries'] = (string) (int) $result['retries'];
				}
				$redirect = self::redirect_url( $args );
				wp_safe_redirect( $redirect );
				exit;
			}
			if ( 'send_test_email' === $posted_action ) {
				check_admin_referer( 'handl_aicac_send_test_email', 'handl_aicac_nonce' );
				$channel = Alerts::sanitize_test_email_channel(
					isset( $_POST['handl_aicac_test_email_channel'] )
						? wp_unslash( (string) $_POST['handl_aicac_test_email_channel'] )
						: 'denial_alert'
				);
				if ( '' === $channel ) {
					$channel = 'denial_alert';
				}
				$result = Alerts::send_test_email( Policy::get_policy(), $channel );
				$return_tab = 'activity';
				if ( isset( $_POST['handl_aicac_tab'] ) ) {
					$candidate = sanitize_key( wp_unslash( (string) $_POST['handl_aicac_tab'] ) );
					if ( in_array( $candidate, array( 'activity', 'dashboard' ), true ) ) {
						$return_tab = $candidate;
					}
				}
				$redirect = self::redirect_url( array(
						'page'                      => 'handl-ai-connector-access-control',
						'handl_aicac_tab'           => $return_tab,
						'handl_aicac_test_email'    => (string) $result['status'],
						'handl_aicac_test_email_to' => Alerts::encode_email_query_arg( (string) $result['to'] ),
					) );
				wp_safe_redirect( $redirect );
				exit;
			}
			if ( 'undo_quick_rule' === $posted_action ) {
				check_admin_referer( 'handl_aicac_undo_quick_rule', 'handl_aicac_nonce' );
				$this->handle_undo_quick_rule();
			}
			if ( 'skip_prune_export' === $posted_action ) {
				check_admin_referer( 'handl_aicac_skip_prune_export', 'handl_aicac_nonce' );
				$this->handle_skip_prune_export();
			}
			// export_log / export_rules / export_prune_candidates: handled on admin_init (maybe_handle_file_downloads).
			if ( 'import_rules_preview' === $posted_action ) {
				check_admin_referer( 'handl_aicac_import_rules', 'handl_aicac_nonce' );
				$this->handle_import_rules_preview();
			}
			if ( 'import_rules_confirm' === $posted_action ) {
				check_admin_referer( 'handl_aicac_import_rules_confirm', 'handl_aicac_nonce' );
				$this->handle_import_rules_confirm();
			}
			if ( 'compare_rules_preview' === $posted_action ) {
				check_admin_referer( 'handl_aicac_compare_rules', 'handl_aicac_nonce' );
				$this->handle_compare_rules_preview();
			}
			if ( 'compare_latest_backup' === $posted_action ) {
				check_admin_referer( 'handl_aicac_compare_latest_backup', 'handl_aicac_nonce' );
				$this->handle_compare_latest_backup();
			}
			if ( 'policy_backup_save' === $posted_action ) {
				check_admin_referer( 'handl_aicac_policy_backup_save', 'handl_aicac_nonce' );
				$this->handle_policy_backup_save();
			}
			if ( 'keyscan_run' === $posted_action ) {
				check_admin_referer( 'handl_aicac_keyscan_run', 'handl_aicac_nonce' );
				$this->handle_keyscan_run();
			}
			if ( 'scan_all' === $posted_action ) {
				check_admin_referer( 'handl_aicac_scan_all', 'handl_aicac_nonce' );
				$this->handle_scan_all();
			}
			if ( 'freeze_start' === $posted_action ) {
				check_admin_referer( 'handl_aicac_freeze_start', 'handl_aicac_nonce' );
				$this->handle_freeze_start();
			}
			if ( 'freeze_end' === $posted_action ) {
				check_admin_referer( 'handl_aicac_freeze_end', 'handl_aicac_nonce' );
				$this->handle_freeze_end();
			}
			if ( 'freeze_extend' === $posted_action ) {
				check_admin_referer( 'handl_aicac_freeze_extend', 'handl_aicac_nonce' );
				$this->handle_freeze_extend();
			}
			if ( 'preset_preview' === $posted_action ) {
				check_admin_referer( 'handl_aicac_preset_preview', 'handl_aicac_nonce' );
				$this->handle_preset_preview();
			}
			if ( 'preset_apply_confirm' === $posted_action ) {
				check_admin_referer( 'handl_aicac_preset_apply_confirm', 'handl_aicac_nonce' );
				$this->handle_preset_apply_confirm();
			}
			if ( 'pack_preview' === $posted_action ) {
				check_admin_referer( 'handl_aicac_pack_preview', 'handl_aicac_nonce' );
				$this->handle_pack_preview();
			}
			if ( 'pack_apply_confirm' === $posted_action ) {
				check_admin_referer( 'handl_aicac_pack_apply_confirm', 'handl_aicac_nonce' );
				$this->handle_pack_apply_confirm();
			}
			if ( 'policy_restore_preview' === $posted_action ) {
				check_admin_referer( 'handl_aicac_policy_restore_preview', 'handl_aicac_nonce' );
				$this->handle_policy_restore_preview();
			}
			if ( 'policy_restore_confirm' === $posted_action ) {
				check_admin_referer( 'handl_aicac_policy_restore_confirm', 'handl_aicac_nonce' );
				$this->handle_policy_restore_confirm();
			}
			if ( 'bulk_plugin_rules' === $posted_action ) {
				check_admin_referer( 'handl_aicac_save_policy', 'handl_aicac_nonce' );
				$this->handle_bulk_plugin_rules();
			}
			if ( 'renew_temp_allow' === $posted_action ) {
				check_admin_referer( 'handl_aicac_renew_temp_allow', 'handl_aicac_nonce' );
				$this->handle_renew_temp_allow();
			}
			if ( 'confirm_review_due' === $posted_action ) {
				check_admin_referer( 'handl_aicac_confirm_review_due', 'handl_aicac_nonce' );
				$this->handle_confirm_review_due();
			}
			if ( 'snooze_review_due' === $posted_action ) {
				check_admin_referer( 'handl_aicac_snooze_review_due', 'handl_aicac_nonce' );
				$this->handle_snooze_review_due();
			}
			if ( 'save_review_due_window' === $posted_action ) {
				check_admin_referer( 'handl_aicac_save_review_due_window', 'handl_aicac_nonce' );
				$this->handle_save_review_due_window();
			}
			if ( 'snooze_alerts' === $posted_action ) {
				check_admin_referer( 'handl_aicac_snooze_alerts', 'handl_aicac_nonce' );
				$this->handle_snooze_alerts();
			}
			if ( 'cancel_alert_snooze' === $posted_action ) {
				check_admin_referer( 'handl_aicac_cancel_alert_snooze', 'handl_aicac_nonce' );
				$this->handle_cancel_alert_snooze();
			}
			if ( 'simulate_policy' === $posted_action ) {
				check_admin_referer( 'handl_aicac_save_policy', 'handl_aicac_nonce' );
				$this->handle_simulate_policy();
			}
			if ( 'policy_check_add' === $posted_action ) {
				check_admin_referer( 'handl_aicac_policy_check_add', 'handl_aicac_nonce' );
				$this->handle_policy_check_add();
			}
			if ( 'policy_check_delete' === $posted_action ) {
				check_admin_referer( 'handl_aicac_policy_check_delete', 'handl_aicac_nonce' );
				$this->handle_policy_check_delete();
			}
			if ( 'policy_checks_save_confirm' === $posted_action ) {
				check_admin_referer( 'handl_aicac_policy_checks_save_confirm', 'handl_aicac_nonce' );
				$this->handle_policy_checks_save_confirm();
			}
			if ( 'onboard_dismiss' === $posted_action ) {
				check_admin_referer( 'handl_aicac_onboard', 'handl_aicac_nonce' );
				$this->handle_onboard_dismiss();
			}
			if ( 'onboard_step' === $posted_action ) {
				check_admin_referer( 'handl_aicac_onboard', 'handl_aicac_nonce' );
				$this->handle_onboard_step();
			}
			if ( 'onboard_test_email' === $posted_action ) {
				check_admin_referer( 'handl_aicac_onboard', 'handl_aicac_nonce' );
				$this->handle_onboard_test_email();
			}
			if ( 'onboard_reopen' === $posted_action ) {
				check_admin_referer( 'handl_aicac_onboard', 'handl_aicac_nonce' );
				$this->handle_onboard_reopen();
			}
			if ( 'checklist_dismiss' === $posted_action ) {
				check_admin_referer( 'handl_aicac_checklist', 'handl_aicac_nonce' );
				$this->handle_checklist_dismiss();
			}
		}

		$saved       = false;
		$quick_saved = isset( $_GET['handl_aicac_quick_saved'] ) && '1' === (string) $_GET['handl_aicac_quick_saved'];
		$digest_sent = isset( $_GET['handl_aicac_digest_sent'] ) && '1' === (string) $_GET['handl_aicac_digest_sent'];
		$webhook_tested = isset( $_GET['handl_aicac_webhook_tested'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['handl_aicac_webhook_tested'] ) ) : '';
		$webhook_http   = isset( $_GET['handl_aicac_webhook_http'] ) ? absint( wp_unslash( (string) $_GET['handl_aicac_webhook_http'] ) ) : 0;
		$webhook_retries = isset( $_GET['handl_aicac_webhook_retries'] ) ? absint( wp_unslash( (string) $_GET['handl_aicac_webhook_retries'] ) ) : 0;
		$test_email_status = isset( $_GET['handl_aicac_test_email'] ) ? sanitize_key( wp_unslash( (string) $_GET['handl_aicac_test_email'] ) ) : '';
		$test_email_to     = isset( $_GET['handl_aicac_test_email_to'] )
			? Alerts::sanitize_email( wp_unslash( (string) $_GET['handl_aicac_test_email_to'] ) )
			: '';
		$blocked_ok  = isset( $_GET['handl_aicac_blocked'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['handl_aicac_blocked'] ) ) : '';
		$undo_rule   = isset( $_GET['handl_aicac_undo_rule'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['handl_aicac_undo_rule'] ) ) : '';
		$undone      = isset( $_GET['handl_aicac_undone'] ) && '1' === (string) $_GET['handl_aicac_undone'];
		$imported_ok = isset( $_GET['handl_aicac_imported'] ) && '1' === (string) $_GET['handl_aicac_imported'];
		$import_err  = isset( $_GET['handl_aicac_import_error'] ) ? sanitize_key( wp_unslash( (string) $_GET['handl_aicac_import_error'] ) ) : '';
		$import_ignored_q = isset( $_GET['handl_aicac_import_ignored'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['handl_aicac_import_ignored'] ) ) : '';
		$show_import_preview = isset( $_GET['handl_aicac_import_preview'] ) && '1' === (string) $_GET['handl_aicac_import_preview'];
		$show_compare_preview = isset( $_GET['handl_aicac_compare_preview'] ) && '1' === (string) $_GET['handl_aicac_compare_preview'];
		$compare_err = isset( $_GET['handl_aicac_compare_error'] ) ? sanitize_key( wp_unslash( (string) $_GET['handl_aicac_compare_error'] ) ) : '';
		$renewed_ok = isset( $_GET['handl_aicac_renewed'] ) && '1' === (string) $_GET['handl_aicac_renewed'];
		$review_confirmed_n = isset( $_GET['handl_aicac_review_confirmed'] ) ? max( 0, (int) $_GET['handl_aicac_review_confirmed'] ) : 0;
		$review_snoozed_n   = isset( $_GET['handl_aicac_review_snoozed'] ) ? max( 0, (int) $_GET['handl_aicac_review_snoozed'] ) : 0;
		$review_window_ok    = isset( $_GET['handl_aicac_review_window'] ) && '1' === (string) $_GET['handl_aicac_review_window'];
		$snoozed_ok = isset( $_GET['handl_aicac_snoozed'] ) && '1' === (string) $_GET['handl_aicac_snoozed'];
		$snooze_cancelled_ok = isset( $_GET['handl_aicac_snooze_cancelled'] ) && '1' === (string) $_GET['handl_aicac_snooze_cancelled'];
		$show_preset_preview = isset( $_GET['handl_aicac_preset_preview'] ) && '1' === (string) $_GET['handl_aicac_preset_preview'];
		$preset_status       = isset( $_GET['handl_aicac_preset'] ) ? sanitize_key( wp_unslash( (string) $_GET['handl_aicac_preset'] ) ) : '';
		$preset_id_q         = isset( $_GET['handl_aicac_preset_id'] ) ? sanitize_key( wp_unslash( (string) $_GET['handl_aicac_preset_id'] ) ) : '';
		$show_pack_preview   = isset( $_GET['handl_aicac_pack_preview'] ) && '1' === (string) $_GET['handl_aicac_pack_preview'];
		$pack_status         = isset( $_GET['handl_aicac_pack'] ) ? sanitize_key( wp_unslash( (string) $_GET['handl_aicac_pack'] ) ) : '';
		$pack_id_q           = isset( $_GET['handl_aicac_pack_id'] ) ? sanitize_key( wp_unslash( (string) $_GET['handl_aicac_pack_id'] ) ) : '';
		$pack_backup_needed  = isset( $_GET['handl_aicac_pack_need_backup'] ) && '1' === (string) $_GET['handl_aicac_pack_need_backup'];
		$show_restore_preview = isset( $_GET['handl_aicac_restore_preview'] ) && '1' === (string) $_GET['handl_aicac_restore_preview'];
		$restore_status       = isset( $_GET['handl_aicac_restore'] ) ? sanitize_key( wp_unslash( (string) $_GET['handl_aicac_restore'] ) ) : '';
		$show_checks_confirm  = isset( $_GET['handl_aicac_checks_confirm'] ) && '1' === (string) $_GET['handl_aicac_checks_confirm'];
		$checks_need_override = isset( $_GET['handl_aicac_checks_need_override'] ) && '1' === (string) $_GET['handl_aicac_checks_need_override'];
		$checks_saved_ok      = isset( $_GET['handl_aicac_checks_saved'] ) && '1' === (string) $_GET['handl_aicac_checks_saved'];
		$policy_backup_saved  = isset( $_GET['handl_aicac_policy_backup_saved'] ) && '1' === (string) $_GET['handl_aicac_policy_backup_saved'];
		$prune_export_skipped = isset( $_GET['handl_aicac_prune_export_skipped'] ) && '1' === (string) $_GET['handl_aicac_prune_export_skipped'];
		$auditor_roles_saved  = isset( $_GET['handl_aicac_auditor_saved'] ) && '1' === (string) $_GET['handl_aicac_auditor_saved'];


		if ( isset( $_POST['handl_aicac_action'] ) && 'save' === $_POST['handl_aicac_action'] ) {
			check_admin_referer( 'handl_aicac_save_policy', 'handl_aicac_nonce' );
			if ( 'alerts' === $tab ) {
				$this->handle_save_log();
				$saved = true;
			} elseif ( 'protections' === $tab ) {
				$saved = $this->handle_save_protections();
			} elseif ( 'rules' === $tab ) {
				$saved = $this->handle_save_rules();
			}
		}
		if ( ! $saved && isset( $_GET['settings-updated'] ) && 'true' === (string) $_GET['settings-updated'] ) {
			$saved = true;
		}

		$policy = Policy::get_policy();

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$plugins = get_plugins();
		$active  = array_flip( (array) get_option( 'active_plugins', array() ) );

		// Read path applies TTL + entry-count retention and persists when rows drop.
		$log = Policy::get_retained_log();

		$icon_src = add_query_arg( 'ver', HANDL_AICAC_VERSION, HANDL_AICAC_URL . 'assets/icon-128x128.png' );

		$screen_meta  = self::screen_meta( $tab );
		$screen_width = null !== $screen_meta ? (string) $screen_meta['width'] : 'narrow';

		echo '<div class="wrap handl-aicac-screen handl-aicac-screen--' . esc_attr( $screen_width ) . ' handl-aicac-screen--' . esc_attr( $tab ) . ( Caps::is_read_only() ? ' handl-aicac-read-only' : '' ) . '">';
		echo '<h1 style="display:flex;align-items:center;gap:12px;">';
		echo '<img src="' . esc_url( $icon_src ) . '" alt="" width="40" height="40" style="border-radius:8px;" loading="lazy" decoding="async" />';
		echo esc_html__( 'HandL AI Access', 'handl-ai-connector-access-control' );
		echo '</h1>';
		if ( Caps::is_read_only() ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'You have read-only access. You can view and export data, but only an administrator can save changes.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		$this->render_screen_header( $tab );

		echo '<div id="handl-aicac-notices" role="status" aria-live="polite">';
		if ( $auditor_roles_saved ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Access roles updated.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( $checks_saved_ok ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Policy check list updated.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( $checks_need_override ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'This change would make one or more policy checks fail. Review the list below and select “Save anyway” if you still want to apply it.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( $this->rules_save_truncated ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Rules were not saved because the page was too large for your server to process. Nothing was changed. Choose a smaller page size or increase the PHP max_input_vars setting.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		Save_Guard::maybe_render_conflict_notice();
		if ( $saved ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( $policy_backup_saved ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Weekly rules backup setting saved.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( $prune_export_skipped ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Old activity entries were removed. Daily cleanup will continue automatically.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( $renewed_ok ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Temporary allow renewed for 7 more days.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( $review_confirmed_n > 0 ) {
			echo '<div class="notice notice-success is-dismissible"><p>';
			echo esc_html(
				sprintf(
					/* translators: %d: number of rules confirmed */
					_n(
						'Marked %d rule as still correct. Allow and Deny were not changed.',
						'Marked %d rules as still correct. Allow and Deny were not changed.',
						$review_confirmed_n,
						'handl-ai-connector-access-control'
					),
					$review_confirmed_n
				)
			);
			echo '</p></div>';
		}
		if ( $review_snoozed_n > 0 ) {
			echo '<div class="notice notice-success is-dismissible"><p>';
			echo esc_html(
				sprintf(
					/* translators: %d: number of rules postponed */
					_n(
						'Review postponed for %d rule. Due again in 7 days. Allow and Deny were not changed.',
						'Review postponed for %d rules. Due again in 7 days. Allow and Deny were not changed.',
						$review_snoozed_n,
						'handl-ai-connector-access-control'
					),
					$review_snoozed_n
				)
			);
			echo '</p></div>';
		}
		if ( $review_window_ok ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Review window saved.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( $snoozed_ok ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Alert emails and webhooks are muted for this plugin. Rules still apply, and activity is still logged.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( $snooze_cancelled_ok ) {
			$suppressed_n = isset( $_GET['handl_aicac_snooze_suppressed'] ) ? max( 0, (int) $_GET['handl_aicac_snooze_suppressed'] ) : 0;
			echo '<div class="notice notice-success is-dismissible"><p>';
			if ( $suppressed_n > 0 ) {
				echo esc_html(
					sprintf(
						/* translators: %d: number of alerts that would have been sent while muted */
						_n(
							'Alert mute canceled. %d alert would have been sent while alerts were muted.',
							'Alert mute canceled. %d alerts would have been sent while alerts were muted.',
							$suppressed_n,
							'handl-ai-connector-access-control'
						),
						$suppressed_n
					)
				);
			} else {
				echo esc_html__( 'Alert mute canceled. Alert emails and webhooks for this plugin can be sent again.', 'handl-ai-connector-access-control' );
			}
			echo '</p></div>';
		}
		if ( $this->webhook_url_rejected ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Webhook URL not saved. Enter a valid http:// or https:// URL, or leave it blank to disable webhooks.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( is_array( $this->bulk_result ) ) {
			$status = (string) ( $this->bulk_result['status'] ?? '' );
			if ( 'empty' === $status ) {
				echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'No plugins selected. No rules were changed.', 'handl-ai-connector-access-control' ) . '</p></div>';
			} elseif ( 'invalid' === $status ) {
				echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Choose Set to Allow or Set to Deny, then Apply.', 'handl-ai-connector-access-control' ) . '</p></div>';
			} elseif ( 'ok' === $status ) {
				$n = (int) ( $this->bulk_result['updated'] ?? 0 );
				echo '<div class="notice notice-success is-dismissible"><p>';
				echo esc_html(
					sprintf(
						/* translators: %d: number of plugins updated */
						_n(
							'Updated AI access for %d selected plugin.',
							'Updated AI access for %d selected plugins.',
							$n,
							'handl-ai-connector-access-control'
						),
						$n
					)
				);
				echo '</p></div>';
			}
		}
		if ( $quick_saved ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Plugin rule updated.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( $digest_sent ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Tried to send the blocked-call summary. Queued alerts are cleared only after a successful send.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( '1' === $webhook_tested ) {
			echo '<div class="notice notice-success is-dismissible"><p>';
			if ( $webhook_http > 0 ) {
				echo esc_html(
					sprintf(
						/* translators: %d: HTTP status code */
						__( 'Test webhook sent successfully (HTTP %d).', 'handl-ai-connector-access-control' ),
						$webhook_http
					)
				);
			} else {
				echo esc_html__( 'Test webhook sent successfully (HTTP 2xx).', 'handl-ai-connector-access-control' );
			}
			echo '</p></div>';
		} elseif ( '0' === $webhook_tested ) {
			echo '<div class="notice notice-error is-dismissible"><p>';
			if ( $webhook_http > 0 ) {
				$msg = sprintf(
					/* translators: %d: HTTP status code */
					__( 'Test webhook failed (HTTP %d). Check the URL and try again.', 'handl-ai-connector-access-control' ),
					$webhook_http
				);
			} else {
				$msg = __( 'Test webhook failed. Check the URL and try again.', 'handl-ai-connector-access-control' );
			}
			if ( $webhook_retries > 0 ) {
				$msg .= ' ' . __( 'HandL retried once automatically.', 'handl-ai-connector-access-control' );
			}
			$msg .= ' ' . __( 'The test does not count toward rate limits.', 'handl-ai-connector-access-control' );
			echo esc_html( $msg );
			echo '</p></div>';
		}
		if ( 'sent' === $test_email_status ) {
			echo '<div class="notice notice-success is-dismissible"><p>';
			if ( '' !== $test_email_to ) {
				echo esc_html(
					sprintf(
						/* translators: %s: recipient email address */
						__( 'Test email sent to %s. WordPress accepted the message for sending, but inbox delivery is not guaranteed.', 'handl-ai-connector-access-control' ),
						$test_email_to
					)
				);
			} else {
				echo esc_html__( 'Test email sent to the configured recipient. WordPress accepted the message for sending, but inbox delivery is not guaranteed.', 'handl-ai-connector-access-control' );
			}
			echo '</p></div>';
		} elseif ( 'failed' === $test_email_status ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'WordPress could not send the test email. Check your site’s email or SMTP settings.', 'handl-ai-connector-access-control' ) . '</p></div>';
		} elseif ( 'rate_limited' === $test_email_status ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Please wait one minute before sending another test email.', 'handl-ai-connector-access-control' ) . '</p></div>';
		} elseif ( 'no_recipient' === $test_email_status || 'invalid_channel' === $test_email_status ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Test email could not be sent because no valid recipient is available. Set a recipient for denial alerts or add a valid site admin email.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( $undone ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Plugin rule restored.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( $imported_ok ) {
			echo '<div class="notice notice-success is-dismissible"><p>';
			echo esc_html__( 'Rules imported. Your previous rule settings were replaced with the uploaded file.', 'handl-ai-connector-access-control' );
			echo ' <a href="' . esc_url(
				self::redirect_url( array(
						'page'            => 'handl-ai-connector-access-control',
						'handl_aicac_tab' => 'rules',
					) )
			) . '">' . esc_html__( 'Back to Rules', 'handl-ai-connector-access-control' ) . '</a>';
			echo '</p></div>';
			if ( '' !== $import_ignored_q ) {
				$ignored_list = array_filter( array_map( 'trim', explode( ',', $import_ignored_q ) ) );
				if ( ! empty( $ignored_list ) ) {
					echo '<div class="notice notice-warning is-dismissible"><p>';
					echo esc_html__( 'Ignored unsupported fields from a newer export:', 'handl-ai-connector-access-control' );
					echo ' <code>' . esc_html( implode( ', ', $ignored_list ) ) . '</code>';
					echo '</p></div>';
				}
			}
		}
		if ( '' !== $import_err ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $this->import_error_message( $import_err ) ) . '</p></div>';
		}
		if ( '' !== $compare_err ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $this->compare_error_message( $compare_err ) ) . '</p></div>';
		}
		if ( 'applied' === $preset_status ) {
			$preset_label = $preset_id_q;
			$preset_def   = '' !== $preset_id_q ? Presets::get( $preset_id_q ) : null;
			if ( is_array( $preset_def ) ) {
				$preset_label = (string) $preset_def['label'];
			}
			echo '<div class="notice notice-success is-dismissible"><p>';
			echo esc_html(
				sprintf(
					/* translators: %s: preset name */
					__( 'Applied preset: %s.', 'handl-ai-connector-access-control' ),
					$preset_label
				)
			);
			echo '</p></div>';
		} elseif ( 'noop' === $preset_status ) {
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'That preset is already active. No settings were changed.', 'handl-ai-connector-access-control' ) . '</p></div>';
		} elseif ( 'error' === $preset_status ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Could not apply that preset. Your current settings were not changed.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( 'applied' === $pack_status ) {
			$pack_label = $pack_id_q;
			$pack_def   = '' !== $pack_id_q ? Policy_Packs::get( $pack_id_q ) : null;
			if ( is_array( $pack_def ) ) {
				$pack_label = (string) $pack_def['label'];
			}
			echo '<div class="notice notice-success is-dismissible"><p>';
			echo esc_html(
				sprintf(
					/* translators: %s: policy pack name */
					__( 'Applied starter pack: %s.', 'handl-ai-connector-access-control' ),
					$pack_label
				)
			);
			echo '</p></div>';
		} elseif ( 'noop' === $pack_status ) {
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'That starter pack is already active. No settings were changed.', 'handl-ai-connector-access-control' ) . '</p></div>';
		} elseif ( 'error' === $pack_status ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Could not apply that starter pack. Your current settings were not changed.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		if ( '' !== $blocked_ok ) {
			$blocked_label = isset( $plugins[ $blocked_ok ]['Name'] ) ? (string) $plugins[ $blocked_ok ]['Name'] : $blocked_ok;
			echo '<div class="notice notice-success is-dismissible"><p>';
			echo esc_html(
				sprintf(
					/* translators: %s: plugin display name */
					__( 'Blocked %s. New AI Client calls from this plugin will be blocked.', 'handl-ai-connector-access-control' ),
					$blocked_label
				)
			);
			// Board Q3: single-click block + undo notice (no confirm dialog).
			echo ' ';
			echo '<form method="post" class="handl-aicac-inline-undo" style="display:inline;">';
			wp_nonce_field( 'handl_aicac_undo_quick_rule', 'handl_aicac_nonce' );
			echo '<input type="hidden" name="handl_aicac_action" value="undo_quick_rule" />';
			echo '<input type="hidden" name="handl_aicac_quick_plugin" value="' . esc_attr( $blocked_ok ) . '" />';
			echo '<input type="hidden" name="handl_aicac_undo_rule" value="' . esc_attr( $undo_rule ) . '" />';
			submit_button( __( 'Undo', 'handl-ai-connector-access-control' ), 'link', 'submit', false );
			echo '</form>';
			echo '</p></div>';
		}
		echo '</div>';
		echo '<script>';
		echo '(function(){var box=document.getElementById("handl-aicac-notices");if(!box)return;var n=box.querySelector(".notice");if(!n)return;if(!n.hasAttribute("tabindex"))n.setAttribute("tabindex","-1");n.focus();})();';
		echo '</script>';

		// Honesty banner: core skips our filter when AI is disabled site-wide.
		if ( function_exists( 'wp_supports_ai' ) && ! wp_supports_ai() ) {
			$why = defined( 'WP_AI_SUPPORT' ) && ! WP_AI_SUPPORT
				? __( 'WP_AI_SUPPORT is set to false.', 'handl-ai-connector-access-control' )
				: __( 'wp_supports_ai returned false.', 'handl-ai-connector-access-control' );
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'AI is turned off for the whole site.', 'handl-ai-connector-access-control' ) . '</strong> ';
			echo esc_html( $why ) . ' ';
			echo esc_html__( 'WordPress stops these prompts before HandL AI Access can inspect them. The activity log may be empty or incomplete, but the plugin is working as expected.', 'handl-ai-connector-access-control' );
			echo '</p></div>';
		}

		// Distinct empty-window honesty when TTL pruned everything (not the same as wp_supports_ai).
		$max_age_days = Policy::sanitize_log_max_age_days( $policy['log_max_age_days'] ?? null );
		if ( null !== $max_age_days && 0 === count( $log ) && ( ! empty( $policy['log_enabled'] ) || ! empty( $policy['audit_only'] ) ) ) {
			echo '<div class="notice notice-info"><p><strong>' . esc_html__( 'No activity is stored for the current time window.', 'handl-ai-connector-access-control' ) . '</strong> ';
			echo esc_html(
				sprintf(
					/* translators: %d: maximum log age in days */
					__( 'Your %d-day time limit removed older log rows. This is different from site-wide AI being disabled, which prevents calls from being logged.', 'handl-ai-connector-access-control' ),
					$max_age_days
				)
			);
			echo '</p></div>';
		}

		if ( ! empty( $policy['audit_only'] ) ) {
			$audit_notice = esc_html__( 'Learn mode is on. Calls are logged but never blocked. Plugin rules show what would happen. Turn off Learn mode on the Activity tab when you are ready to enforce your rules.', 'handl-ai-connector-access-control' );
			if ( 'activity' !== $tab ) {
				$audit_notice .= ' <a href="' . esc_url( self::screen_url( 'activity' ) ) . '">' . esc_html__( 'Open Activity', 'handl-ai-connector-access-control' ) . '</a>';
			}
			echo '<div class="notice notice-info"><p>' . wp_kses_post( $audit_notice ) . '</p></div>';
		} else		if ( ! empty( $policy['kill_switch'] ) && ! Freeze::is_active() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Emergency stop is on. All AI Client calls are blocked except listed plugins.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}
		$freeze_notice = Freeze::notice_text();
		if ( null !== $freeze_notice ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html( $freeze_notice ) . '</strong></p>';
			echo '<form method="post" style="display:inline-block;margin:0.5em 0.75em 0.5em 0;">';
			wp_nonce_field( 'handl_aicac_freeze_end', 'handl_aicac_nonce' );
			echo '<input type="hidden" name="handl_aicac_action" value="freeze_end" />';
			echo '<input type="hidden" name="handl_aicac_tab" value="' . esc_attr( $tab ) . '" />';
			submit_button( __( 'Restore now', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false );
			echo '</form>';
			echo '<form method="post" style="display:inline-block;margin:0.5em 0;vertical-align:top;">';
			wp_nonce_field( 'handl_aicac_freeze_extend', 'handl_aicac_nonce' );
			echo '<input type="hidden" name="handl_aicac_action" value="freeze_extend" />';
			echo '<input type="hidden" name="handl_aicac_tab" value="' . esc_attr( $tab ) . '" />';
			echo '<label for="handl-aicac-freeze-extend-minutes">' . esc_html__( 'New duration', 'handl-ai-connector-access-control' ) . '</label> ';
			echo '<select name="handl_aicac_freeze_minutes" id="handl-aicac-freeze-extend-minutes">';
			$this->render_freeze_minute_options( 60 );
			echo '</select> ';
			submit_button( __( 'Reset timer', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false );
			echo '<p class="description" style="margin:0.35em 0 0;">' . esc_html__( 'The new duration starts now and replaces the time remaining.', 'handl-ai-connector-access-control' ) . '</p>';
			echo '</form>';
			echo '</div>';
		}
		$qh_banner = Quiet_Hours::active_banner_text( $policy );
		if ( null !== $qh_banner ) {
			echo '<div class="notice notice-info"><p>' . esc_html( $qh_banner ) . '</p></div>';
		}

		// AICAC-FORECAST: mid-month projection vs configured spend thresholds.
		if ( 'dashboard' === $tab ) {
			foreach ( Spend_Forecast::active_warnings( $log, $policy ) as $warn ) {
				echo '<div class="notice notice-warning"><p>' . esc_html( Spend_Forecast::notice_text( $warn ) ) . '</p></div>';
			}
		}

		if ( 'dashboard' === $tab ) {
			$this->render_dashboard_tab( $log, $policy, $plugins );
			echo '</div>';
			return;
		}

		if ( 'profile' === $tab ) {
			$this->render_plugin_profile_tab( $log, $policy, $plugins, $active );
			echo '</div>';
			return;
		}

		if ( 'whats-new' === $tab ) {
			Whats_New::dismiss_for_user( get_current_user_id() );
			Whats_New::render_panel();
			echo '</div>';
			return;
		}

		if ( 'activity' === $tab ) {
			$this->render_log_tab( $log, $policy, $plugins );
			echo '</div>';
			return;
		}

		if ( 'insights' === $tab ) {
			$this->render_insights_tab( $log, $policy, $plugins );
			echo '</div>';
			return;
		}

		if ( 'protections' === $tab ) {
			$this->render_protections_screen( $policy, $plugins, $log );
			echo '</div>';
			return;
		}

		if ( 'policy-tools' === $tab ) {
			$this->render_policy_tools_screen( $policy, $plugins, $log, $show_pack_preview, $pack_backup_needed, $show_preset_preview, $show_restore_preview, $restore_status, $show_checks_confirm, $show_import_preview, $show_compare_preview );
			echo '</div>';
			return;
		}

		if ( 'alerts' === $tab ) {
			$this->render_alerts_screen( $policy, $log );
			echo '</div>';
			return;
		}

		// --- Rules tab ---
		echo '<div class="handl-aicac-tab-panel">';

		$rules_form_id = 'handl-aicac-rules-save';
		$bulk_form_id  = 'handl-aicac-bulk-rules';
		$default_rule  = ( ( $policy['default'] ?? 'allow' ) === 'deny' ) ? 'deny' : 'allow';

		$visible_plugins = $this->collect_visible_rule_plugins(
			$plugins,
			$active,
			$policy,
			$plugin_status_filter,
			$plugin_access_filter,
			$plugin_rules_search,
			$default_rule
		);
		$rules_total     = count( $visible_plugins );
		$rules_per_page  = $plugin_rules_per_page;
		$rules_pages     = Pager::total_pages( $rules_total, $rules_per_page );
		$rules_page      = Pager::sanitize_page( $plugin_rules_page_raw, $rules_pages );
		$page_plugins    = Pager::slice( $visible_plugins, $rules_page, $rules_per_page );
		$rules_expected  = count( $page_plugins );
		$rules_base_url  = self::screen_url( 'rules' );
		$rules_query     = $this->rules_list_query_args(
			$plugin_status_filter,
			$plugin_access_filter,
			$plugin_rules_search,
			$rules_per_page
		);

		// Bulk shell first — must not nest inside the rules form.
		echo '<form method="post" id="' . esc_attr( $bulk_form_id ) . '" class="handl-aicac-rules-save-form">';
		wp_nonce_field( 'handl_aicac_save_policy', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="bulk_plugin_rules" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="rules" />';
		echo '<input type="hidden" name="handl_aicac_status" value="' . esc_attr( $plugin_status_filter ) . '" />';
		echo '<input type="hidden" name="handl_aicac_access" value="' . esc_attr( $plugin_access_filter ) . '" />';
		echo '<input type="hidden" name="handl_aicac_s" value="' . esc_attr( $plugin_rules_search ) . '" />';
		echo '<input type="hidden" name="' . esc_attr( Pager::PAGE_ARG ) . '" value="' . esc_attr( (string) $rules_page ) . '" />';
		echo '<input type="hidden" name="' . esc_attr( Pager::PER_PAGE_ARG ) . '" value="' . esc_attr( (string) $rules_per_page ) . '" />';
		echo '</form>';

		// Renew shell — associated via form= on Renew buttons (no nested forms).
		echo '<form method="post" id="handl-aicac-renew-form" class="handl-aicac-rules-save-form">';
		wp_nonce_field( 'handl_aicac_renew_temp_allow', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="renew_temp_allow" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="rules" />';
		echo '</form>';

		// AICAC-SNOOZE shells — form= on row buttons (no nested forms).
		echo '<form method="post" id="handl-aicac-snooze-form" class="handl-aicac-rules-save-form">';
		wp_nonce_field( 'handl_aicac_snooze_alerts', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="snooze_alerts" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="rules" />';
		echo '</form>';
		echo '<form method="post" id="handl-aicac-cancel-snooze-form" class="handl-aicac-rules-save-form">';
		wp_nonce_field( 'handl_aicac_cancel_alert_snooze', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="cancel_alert_snooze" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="rules" />';
		echo '</form>';

		echo '<form method="post" id="handl-aicac-review-confirm" class="handl-aicac-rules-save-form">';
		wp_nonce_field( 'handl_aicac_confirm_review_due', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="confirm_review_due" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="rules" />';
		echo '</form>';
		echo '<form method="post" id="handl-aicac-review-snooze" class="handl-aicac-rules-save-form">';
		wp_nonce_field( 'handl_aicac_snooze_review_due', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="snooze_review_due" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="rules" />';
		echo '</form>';
		echo '<form method="post" id="handl-aicac-review-window" class="handl-aicac-rules-save-form">';
		wp_nonce_field( 'handl_aicac_save_review_due_window', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="save_review_due_window" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="rules" />';
		echo '</form>';

		$this->render_review_due_section( $policy, $plugins );

		// Visible Rules form — do NOT use handl-aicac-rules-save-form (that class is
		// display:none for empty shells that only exist for form= association).
		echo '<form method="post" id="' . esc_attr( $rules_form_id ) . '">';
		wp_nonce_field( 'handl_aicac_save_policy', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_tab" value="rules" />';
		echo '<input type="hidden" name="handl_aicac_status" value="' . esc_attr( $plugin_status_filter ) . '" />';
		echo '<input type="hidden" name="handl_aicac_access" value="' . esc_attr( $plugin_access_filter ) . '" />';
		echo '<input type="hidden" name="handl_aicac_s" value="' . esc_attr( $plugin_rules_search ) . '" />';
		echo '<input type="hidden" name="' . esc_attr( Pager::PAGE_ARG ) . '" value="' . esc_attr( (string) $rules_page ) . '" />';
		echo '<input type="hidden" name="' . esc_attr( Pager::PER_PAGE_ARG ) . '" value="' . esc_attr( (string) $rules_per_page ) . '" />';
		// Early action slot: Save is after the matrix and can be truncated by
		// max_input_vars. Click/submit handlers copy data-aicac-action here first.
		echo '<input type="hidden" name="handl_aicac_action" id="handl-aicac-action" value="" />';
		// Early sentinel: must arrive even when the matrix is truncated.
		echo '<input type="hidden" name="handl_aicac_rules_expected" id="handl-aicac-rules-expected" value="' . esc_attr( (string) $rules_expected ) . '" />';
		// AICAC-SAVE-CONFLICT (#217): opaque revision token for detect-and-refuse.
		Save_Guard::render_token_field();
		echo '<script>';
		echo '(function(){var form=document.getElementById(' . wp_json_encode( $rules_form_id ) . ');';
		echo 'var action=document.getElementById("handl-aicac-action");if(!form||!action)return;';
		echo 'form.addEventListener("click",function(e){var b=e.target.closest("[data-aicac-action]");if(b){action.value=b.getAttribute("data-aicac-action");}});';
		echo 'form.addEventListener("submit",function(e){var b=e.submitter;if(b&&b.getAttribute("data-aicac-action")){action.value=b.getAttribute("data-aicac-action");}});';
		echo '})();';
		echo '</script>';
		// First submit owned by this form (clip, not display:none) so Enter saves
		// instead of hitting Run test. tabindex=-1 keeps it out of the tab order
		// and off the SR "two Save changes" announcement. Do not aria-hide it.
		echo '<button type="submit" name="handl_aicac_action" value="save" class="screen-reader-text" tabindex="-1" form="' . esc_attr( $rules_form_id ) . '" data-aicac-action="save">';
		echo esc_html__( 'Save changes', 'handl-ai-connector-access-control' );
		echo '</button>';

		$family_labels = Operations::family_labels();
		$force_map     = Model_Force::force_map( $policy );
		$unforced_n    = Model_Force::count_unforced_unattributed( $log );
		$graduate      = Graduate::proposal_from_request();

		if ( is_array( $graduate ) ) {
			$grad_label = $graduate['plugin'];
			if ( isset( $plugins[ $graduate['plugin'] ]['Name'] ) ) {
				$grad_label = (string) $plugins[ $graduate['plugin'] ]['Name'];
			}
			$grad_coverage = Graduate::coverage_for( $policy, $graduate );
			if ( null !== $grad_coverage ) {
				echo '<div class="notice notice-warning"><p>';
				echo esc_html( Graduate::coverage_label( $grad_coverage, $plugins ) );
				echo ' ';
				echo esc_html__( 'No second rule was created.', 'handl-ai-connector-access-control' );
				echo '</p></div>';
			} else {
				echo '<div class="notice notice-info"><p><strong>';
				echo esc_html__( 'Create a rule from observed activity', 'handl-ai-connector-access-control' );
				echo '</strong> ';
				echo esc_html(
					sprintf(
						/* translators: %s: plugin display name */
						__( 'Review the highlighted row for %s. Choose Allow or Deny, adjust the AI type, provider, or model if needed, then select Save changes.', 'handl-ai-connector-access-control' ),
						$grad_label
					)
				);
				echo ' ';
				echo esc_html__( 'Optional: add a Rule note explaining why this rule exists.', 'handl-ai-connector-access-control' );
				$bits = array();
				if ( '' !== $graduate['family'] ) {
					$bits[] = sprintf(
						/* translators: %s: AI type label */
						__( 'AI type: %s', 'handl-ai-connector-access-control' ),
						$family_labels[ $graduate['family'] ] ?? $graduate['family']
					);
				}
				if ( '' !== $graduate['provider'] || '' !== $graduate['model'] ) {
					$bits[] = sprintf(
						/* translators: %s: provider/model path */
						__( 'Provider/model: %s', 'handl-ai-connector-access-control' ),
						trim( $graduate['provider'] . '/' . $graduate['model'], '/' )
					);
				}
				if ( ! empty( $bits ) ) {
					echo ' <span class="description">' . esc_html( implode( ' · ', $bits ) ) . '</span>';
				}
				echo '</p></div>';
			}
		}

		echo '<h2>' . esc_html__( 'Plugin rules', 'handl-ai-connector-access-control' ) . '</h2>';
echo '<p class="description">' . esc_html__( 'Plugin rules set the main access level. AI type columns can refine an allowed plugin, such as allowing text but blocking images. A plugin-level Deny blocks every AI type. An estimated budget is a monthly ceiling based on your saved rate table. It is an estimate, not a bill. Leave the amount blank for no ceiling. Set an hourly or daily limit on AI Client calls for each plugin. Hourly limits reset at the start of each hour; daily limits reset at midnight, using the site timezone. Blank or 0 means no limit. Observe mode does not block calls. Model routing is experimental, uses best-effort plugin detection, and does not guarantee spend. Leave both route fields blank to disable it.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<p class="description handl-aicac-beyond-ca-rules">' . esc_html( Differentiator_Messaging::rules_note() ) . '</p>';
		if ( $unforced_n > 0 && ! empty( $force_map ) ) {
			echo '<div class="notice notice-warning inline"><p>';
			echo esc_html(
				sprintf(
					/* translators: %d: count of unattributed unforced calls in retained log */
					_n(
						'%d saved call could not be linked to a plugin and ran without model routing.',
						'%d saved calls could not be linked to a plugin and ran without model routing.',
						$unforced_n,
						'handl-ai-connector-access-control'
					),
					$unforced_n
				)
			);
			echo ' ' . esc_html__( 'Model routes follow the detected plugin. Calls with no detected plugin may run without a route, so model routing is not a spend guarantee.', 'handl-ai-connector-access-control' );
			echo '</p></div>';
		}
		// #248: one sticky control row — filters and search left, count and pager right.
		echo '<div class="handl-aicac-sticky-filters">';
		$this->render_plugin_rules_filters(
			$plugin_status_filter,
			$plugin_access_filter,
			$plugin_rules_search,
			$rules_per_page,
			$rules_base_url,
			$rules_query
		);

		echo '<div class="tablenav top handl-aicac-bulk-nav">';
		echo '<div class="alignleft actions bulkactions">';
		echo '<label for="handl-aicac-bulk-action" class="screen-reader-text">' . esc_html__( 'Select bulk action', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<select name="handl_aicac_bulk_action" id="handl-aicac-bulk-action" form="' . esc_attr( $bulk_form_id ) . '">';
		echo '<option value="-1">' . esc_html__( 'Bulk actions', 'handl-ai-connector-access-control' ) . '</option>';
		echo '<option value="allow">' . esc_html__( 'Set to Allow', 'handl-ai-connector-access-control' ) . '</option>';
		echo '<option value="deny">' . esc_html__( 'Set to Deny', 'handl-ai-connector-access-control' ) . '</option>';
		echo '</select> ';
		echo '<input type="submit" class="button action" form="' . esc_attr( $bulk_form_id ) . '" value="' . esc_attr__( 'Apply', 'handl-ai-connector-access-control' ) . '" />';
		echo '</div>';
		Pager::render_tablenav_pages(
			array(
				'base_url'   => $rules_base_url,
				'total'      => $rules_total,
				'page'       => $rules_page,
				'per_page'   => $rules_per_page,
				'query_args' => $rules_query,
				'which'      => 'top',
			)
		);
		echo '<br class="clear" />';
		echo '</div>';
		echo '</div>'; // .handl-aicac-sticky-filters

		// #248: the matrix is one framed region. Operation and file columns
		// scroll inside it rather than forcing horizontal page scroll.
		$this->table_frame_open();
		echo '<table class="widefat striped handl-aicac-rules-matrix">';
		echo '<thead><tr>';
		echo '<th scope="col" id="cb" class="manage-column column-cb check-column handl-aicac-col-anchor handl-aicac-col-cb"><label class="screen-reader-text" for="handl-aicac-bulk-select-all">' . esc_html__( 'Select all', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<input id="handl-aicac-bulk-select-all" type="checkbox" /></th>';
		echo '<th scope="col" class="handl-aicac-col-anchor handl-aicac-col-plugin">' . esc_html__( 'Plugin', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col" class="handl-aicac-col-anchor handl-aicac-col-status">' . esc_html__( 'Status', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col" class="handl-aicac-col-anchor handl-aicac-col-access">' . esc_html__( 'AI access', 'handl-ai-connector-access-control' ) . '</th>';
		foreach ( $family_labels as $family_id => $family_label ) {
			echo '<th scope="col" class="handl-aicac-col-family">' . esc_html( $family_label ) . '</th>';
		}
		echo '<th scope="col">' . esc_html__( 'Plugin file', 'handl-ai-connector-access-control' ) . '</th>';
		echo '</tr></thead>';
		// Routing, budget, and call caps moved into the per-row Advanced
		// controls disclosure, so the header is four columns shorter.
		$rules_colspan = 5 + count( $family_labels );
		echo '<tbody>';

		$operations = is_array( $policy['operations'] ?? null ) ? (array) $policy['operations'] : array();
		$plugin_budgets = Budget::sanitize_plugin_budgets( $policy['plugin_budgets'] ?? array() );
		$plugin_budget_modes = Budget::sanitize_plugin_budget_modes( $policy['plugin_budget_modes'] ?? array() );
		$plugin_rate_caps_hour = Rate_Cap::sanitize_plugin_caps( $policy['plugin_rate_caps_hour'] ?? array() );
		$plugin_rate_caps_day  = Rate_Cap::sanitize_plugin_caps( $policy['plugin_rate_caps_day'] ?? array() );

		if ( 0 === $rules_expected ) {
			$rules_clear_url = Pager::url(
				$rules_base_url,
				array(),
				array(
					Pager::PAGE_ARG     => 1,
					Pager::PER_PAGE_ARG => $rules_per_page,
				)
			);
			echo '<tr><td colspan="' . esc_attr( (string) $rules_colspan ) . '" class="handl-aicac-empty-cell">';
			echo esc_html__( 'No plugins match your search or filters.', 'handl-ai-connector-access-control' );
			echo ' <a class="handl-aicac-empty__action" href="' . esc_url( $rules_clear_url ) . '">' . esc_html__( 'Clear filters', 'handl-ai-connector-access-control' ) . '</a>';
			echo '</td></tr>';
		}

		foreach ( $page_plugins as $basename => $data ) {
			$name    = isset( $data['Name'] ) ? (string) $data['Name'] : $basename;
			$rule    = $policy['plugins'][ $basename ] ?? '';
			$enabled = isset( $active[ $basename ] );
			$default_rule = ( ( $policy['default'] ?? 'allow' ) === 'deny' ) ? 'deny' : 'allow';

			$plugin_ops = isset( $operations[ $basename ] ) && is_array( $operations[ $basename ] )
				? $operations[ $basename ]
				: array();

			$force_row = $force_map[ $basename ] ?? array( 'provider' => '', 'model' => '' );
			$force_p   = (string) ( $force_row['provider'] ?? '' );
			$force_m   = (string) ( $force_row['model'] ?? '' );
			// AICAC-GRADUATE: prefill empty model-route fields from the observed call.
			if ( is_array( $graduate ) && $basename === $graduate['plugin'] ) {
				if ( '' === $force_p && '' !== $graduate['provider'] ) {
					$force_p = $graduate['provider'];
				}
				if ( '' === $force_m && '' !== $graduate['model'] ) {
					$force_m = $graduate['model'];
				}
			}

			echo '<tr id="handl-aicac-rule-' . esc_attr( md5( $basename ) ) . '">';
			echo '<th scope="row" class="check-column handl-aicac-col-anchor handl-aicac-col-cb">';
			echo '<label class="screen-reader-text" for="handl-aicac-bulk-cb-' . esc_attr( md5( $basename ) ) . '">';
			echo esc_html(
				sprintf(
					/* translators: %s: plugin name */
					__( 'Select %s', 'handl-ai-connector-access-control' ),
					$name
				)
			);
			echo '</label>';
			echo '<input type="checkbox" class="handl-aicac-bulk-cb" id="handl-aicac-bulk-cb-' . esc_attr( md5( $basename ) ) . '" name="handl_aicac_bulk_plugins[]" value="' . esc_attr( $basename ) . '" form="' . esc_attr( $bulk_form_id ) . '" />';
			echo '</th>';
			echo '<td class="handl-aicac-col-anchor handl-aicac-col-plugin"><strong>' . esc_html( $name ) . '</strong>';
			if ( New_Plugin::is_pending( $policy, $basename ) ) {
				echo ' <span class="handl-aicac-needs-review" style="display:inline-block;margin-left:6px;padding:1px 6px;border-radius:3px;background:#f0b849;color:#1d2327;font-size:11px;font-weight:600;">';
				echo esc_html__( 'Needs review', 'handl-ai-connector-access-control' );
				echo '</span>';
			}
			if ( '' !== $force_p && '' !== $force_m && $unforced_n > 0 ) {
				echo '<br /><span class="description handl-aicac-unforced-hint" style="font-size:11px;">';
				echo esc_html(
					sprintf(
						/* translators: %d: unattributed unforced call count */
						_n(
							'%d call ran without model routing because no plugin was detected',
							'%d calls ran without model routing because no plugin was detected',
							$unforced_n,
							'handl-ai-connector-access-control'
						),
						$unforced_n
					)
				);
				echo '</span>';
			}
			echo '</td>';
			echo '<td class="handl-aicac-col-anchor handl-aicac-col-status">' . ( $enabled ? '<span class="dashicons dashicons-yes"></span> ' . esc_html__( 'Active', 'handl-ai-connector-access-control' ) : esc_html__( 'Inactive', 'handl-ai-connector-access-control' ) ) . '</td>';
			echo '<td class="handl-aicac-col-anchor handl-aicac-col-access">';
			echo '<select name="handl_aicac_rule[' . esc_attr( $basename ) . ']" form="' . esc_attr( $rules_form_id ) . '">';
			$this->render_option( '', (string) $rule, __( 'Default', 'handl-ai-connector-access-control' ) );
			$this->render_option( 'allow', (string) $rule, __( 'Allow', 'handl-ai-connector-access-control' ) );
			$this->render_option( 'deny', (string) $rule, __( 'Deny', 'handl-ai-connector-access-control' ) );
			echo '</select>';
			// #248: keep the primary AI access select compact. Everything that
			// refines the rule lives in one keyboard-operable disclosure. Closed
			// <details> still submits its fields, so form ownership is unchanged.
			echo '<details class="handl-aicac-row-advanced">';
			echo '<summary>' . esc_html__( 'Advanced controls', 'handl-ai-connector-access-control' ) . '<span class="screen-reader-text"> ' . esc_html( $name ) . '</span></summary>';
			echo '<div class="handl-aicac-row-advanced__body">';
			// AICAC-TEMP-ALLOW: optional expiry on Allow rules only.
			$expire_preset = Temp_Allow::preset_for_stored( $policy, (string) $basename );
			$expire_ts     = Temp_Allow::expires_at( $policy, (string) $basename );
			$expire_label  = Temp_Allow::remaining_label( $policy, (string) $basename );
			$expire_date   = ( null !== $expire_ts ) ? gmdate( 'Y-m-d', $expire_ts ) : '';
			echo '<div class="handl-aicac-temp-allow" style="margin-top:6px;">';
			echo '<label class="screen-reader-text" for="handl-aicac-expire-preset-' . esc_attr( md5( $basename ) ) . '">';
			echo esc_html(
				sprintf(
					/* translators: %s: plugin name */
					__( 'Temporary allow for %s', 'handl-ai-connector-access-control' ),
					$name
				)
			);
			echo '</label>';
			echo '<select class="handl-aicac-expire-preset" id="handl-aicac-expire-preset-' . esc_attr( md5( $basename ) ) . '" name="handl_aicac_expire_preset[' . esc_attr( $basename ) . ']" form="' . esc_attr( $rules_form_id ) . '">';
			$this->render_option( '', $expire_preset, __( 'No expiry', 'handl-ai-connector-access-control' ) );
			$this->render_option( '24h', $expire_preset, __( 'Expires in 24 hours', 'handl-ai-connector-access-control' ) );
			$this->render_option( '7d', $expire_preset, __( 'Expires in 7 days', 'handl-ai-connector-access-control' ) );
			$this->render_option( '30d', $expire_preset, __( 'Expires in 30 days', 'handl-ai-connector-access-control' ) );
			$this->render_option( 'custom', $expire_preset, __( 'Expires on date…', 'handl-ai-connector-access-control' ) );
			echo '</select> ';
			echo '<input type="date" class="handl-aicac-expire-date" name="handl_aicac_expire_date[' . esc_attr( $basename ) . ']" form="' . esc_attr( $rules_form_id ) . '" value="' . esc_attr( $expire_date ) . '" style="' . ( 'custom' === $expire_preset ? '' : 'display:none;' ) . '" aria-label="' . esc_attr(
				sprintf(
					/* translators: %s: plugin name */
					__( '%s expiry date', 'handl-ai-connector-access-control' ),
					$name
				)
			) . '" />';
			if ( '' !== $expire_label ) {
				echo '<p class="description" style="margin:4px 0 0;">' . esc_html( $expire_label ) . '</p>';
			}
			if ( Temp_Allow::is_expired( $policy, (string) $basename ) ) {
				echo '<p style="margin:4px 0 0;">';
				echo '<button type="submit" class="button button-small" form="handl-aicac-renew-form" name="handl_aicac_renew_plugin" value="' . esc_attr( $basename ) . '">';
				echo esc_html__( 'Renew 7 days', 'handl-ai-connector-access-control' );
				echo '</button>';
				echo '</p>';
			}
			echo '</div>';
			// AICAC-NOTE (#125): optional why-note for this rule.
			$rule_note = Rule_Notes::get( $policy, (string) $basename );
			echo '<div class="handl-aicac-rule-note" style="margin-top:8px;max-width:18em;">';
			echo '<label for="handl-aicac-rule-note-' . esc_attr( md5( $basename ) ) . '" class="description" style="display:block;margin-bottom:2px;">';
			echo esc_html__( 'Rule note (optional)', 'handl-ai-connector-access-control' );
			echo '</label>';
			echo '<textarea class="large-text" rows="2" style="width:100%;max-width:18em;" id="handl-aicac-rule-note-' . esc_attr( md5( $basename ) ) . '" name="handl_aicac_rule_note[' . esc_attr( $basename ) . ']" form="' . esc_attr( $rules_form_id ) . '" maxlength="' . esc_attr( (string) Rule_Notes::MAX_LENGTH ) . '" placeholder="' . esc_attr__( 'Why does this rule exist?', 'handl-ai-connector-access-control' ) . '">';
			echo esc_textarea( $rule_note );
			echo '</textarea>';
			echo '<p class="description" style="margin:4px 0 0;">' . esc_html__( 'Stored locally and included in rules exports, Activity CSV exports, and printable evidence. Do not enter secrets.', 'handl-ai-connector-access-control' ) . '</p>';
			if ( '' !== $rule_note ) {
				$trunc = Rule_Notes::truncate_for_display( $rule_note );
				$aria  = sprintf(
					/* translators: %s: full Rule note text */
					__( 'Rule note: %s', 'handl-ai-connector-access-control' ),
					$rule_note
				);
				echo '<p class="description handl-aicac-rule-note-preview" style="margin:4px 0 0;" title="' . esc_attr( $rule_note ) . '" aria-label="' . esc_attr( $aria ) . '">';
				echo esc_html( $trunc );
				echo '</p>';
			}
			echo '</div>';
			// AICAC-SNOOZE: mute alerts for this plugin without changing rules.
			$this->render_plugin_snooze_controls( (string) $basename, $name, 'rules' );

			echo '<div class="handl-aicac-row-advanced__group">';
			echo '<span class="handl-aicac-row-advanced__label">' . esc_html__( 'Provider route (experimental)', 'handl-ai-connector-access-control' ) . '</span>';
			echo '<input type="text" class="regular-text code" style="max-width:9em;" name="handl_aicac_model_force[' . esc_attr( $basename ) . '][provider]" form="' . esc_attr( $rules_form_id ) . '" value="' . esc_attr( $force_p ) . '" placeholder="openai" autocomplete="off" aria-label="' . esc_attr( sprintf(
				/* translators: %s: plugin name */
				__( '%s provider route', 'handl-ai-connector-access-control' ),
				$name
			) ) . '" />';
			echo '</div>';

			echo '<div class="handl-aicac-row-advanced__group">';
			echo '<span class="handl-aicac-row-advanced__label">' . esc_html__( 'Model route (experimental)', 'handl-ai-connector-access-control' ) . '</span>';
			echo '<input type="text" class="regular-text code" style="max-width:11em;" name="handl_aicac_model_force[' . esc_attr( $basename ) . '][model]" form="' . esc_attr( $rules_form_id ) . '" value="' . esc_attr( $force_m ) . '" placeholder="gpt-4o-mini" autocomplete="off" aria-label="' . esc_attr( sprintf(
				/* translators: %s: plugin name */
				__( '%s model route', 'handl-ai-connector-access-control' ),
				$name
			) ) . '" />';
			echo '</div>';

			echo '<div class="handl-aicac-row-advanced__group handl-aicac-col-budget">';
			echo '<span class="handl-aicac-row-advanced__label">' . esc_html__( 'Estimated budget', 'handl-ai-connector-access-control' ) . '</span>';
			$this->render_plugin_budget_cell( (string) $basename, $name, $policy, $plugin_budgets, $plugin_budget_modes, $rules_form_id );
			echo '</div>';

			echo '<div class="handl-aicac-row-advanced__group handl-aicac-col-rate-cap">';
			echo '<span class="handl-aicac-row-advanced__label">' . esc_html__( 'Call caps', 'handl-ai-connector-access-control' ) . '</span>';
			$this->render_plugin_rate_cap_cell( (string) $basename, $name, $plugin_rate_caps_hour, $plugin_rate_caps_day, $rules_form_id );
			echo '</div>';

			echo '</div>'; // .handl-aicac-row-advanced__body
			echo '</details>';
			echo '</td>';
			foreach ( $family_labels as $family_id => $family_label ) {
				$family_rule = isset( $plugin_ops[ $family_id ] ) ? (string) $plugin_ops[ $family_id ] : '';
				$family_td_class = 'handl-aicac-col-family';
				if ( is_array( $graduate ) && $basename === $graduate['plugin'] && '' !== $graduate['family'] && $family_id === $graduate['family'] ) {
					$family_td_class .= ' handl-aicac-graduate-family';
				}
				echo '<td class="' . esc_attr( $family_td_class ) . '">';
				echo '<select name="handl_aicac_operation[' . esc_attr( $basename ) . '][' . esc_attr( $family_id ) . ']" form="' . esc_attr( $rules_form_id ) . '" aria-label="' . esc_attr( sprintf(
					/* translators: 1: plugin name, 2: capability family */
					__( '%1$s: %2$s', 'handl-ai-connector-access-control' ),
					$name,
					$family_label
				) ) . '">';
				$this->render_option( '', $family_rule, __( 'Follow plugin rule', 'handl-ai-connector-access-control' ) );
				$this->render_option( 'allow', $family_rule, __( 'Allow', 'handl-ai-connector-access-control' ) );
				$this->render_option( 'deny', $family_rule, __( 'Deny', 'handl-ai-connector-access-control' ) );
				echo '</select>';
				echo '</td>';
			}
			echo '<td><code>' . esc_html( $basename ) . '</code></td>';
			echo '</tr>';
		}

		echo '</tbody>';
		echo '</table>';
		$this->table_frame_close();

		echo '<div class="tablenav bottom handl-aicac-bulk-nav">';
		Pager::render_tablenav_pages(
			array(
				'base_url'   => $rules_base_url,
				'total'      => $rules_total,
				'page'       => $rules_page,
				'per_page'   => $rules_per_page,
				'query_args' => $rules_query,
				'which'      => 'bottom',
			)
		);
		echo '<br class="clear" />';
		echo '</div>';

		echo '<script>';
		echo '(function(){var all=document.getElementById("handl-aicac-bulk-select-all");if(!all)return;';
		echo 'all.addEventListener("change",function(){document.querySelectorAll(".handl-aicac-rules-matrix tbody input.handl-aicac-bulk-cb").forEach(function(cb){cb.checked=all.checked;});});';
		echo '})();';
		echo '(function(){document.querySelectorAll(".handl-aicac-expire-preset").forEach(function(sel){';
		echo 'sel.addEventListener("change",function(){var wrap=sel.closest(".handl-aicac-temp-allow");if(!wrap)return;var d=wrap.querySelector(".handl-aicac-expire-date");if(!d)return;d.style.display=(sel.value==="custom")?"":"none";});';
		echo '});})();';
		$focus_plugin = isset( $_REQUEST['handl_aicac_focus_plugin'] )
			? Plugin_Profile::sanitize_plugin( wp_unslash( (string) $_REQUEST['handl_aicac_focus_plugin'] ) )
			: '';
		if ( '' !== $focus_plugin ) {
			$focus_id = 'handl-aicac-rule-' . md5( $focus_plugin );
			echo '(function(){var r=document.getElementById(' . wp_json_encode( $focus_id ) . ');if(!r)return;';
			echo 'r.style.outline="2px solid #2271b1";r.style.outlineOffset="2px";';
			echo 'if(r.scrollIntoView){r.scrollIntoView({block:"center"});}';
			echo '})();';
		}
		echo '</script>';

		// #248: sticky bottom save bar. The spacer keeps it clear of the last
		// row, the pager, and the WordPress footer once the page is at the end.
		echo '<div class="handl-aicac-sticky-save-spacer" aria-hidden="true"></div>';
		echo '<div class="handl-aicac-sticky-save">';
		// Keep form= even when Save is inside the Rules form by containment —
		// that association is what the source test can see.
		echo '<button type="submit" name="handl_aicac_action" value="save" class="button button-primary" form="' . esc_attr( $rules_form_id ) . '" data-aicac-action="save">';
		echo esc_html__( 'Save changes', 'handl-ai-connector-access-control' );
		echo '</button>';
		echo '<p class="handl-aicac-sticky-save__note">' . esc_html__( 'Changes apply to the plugins shown on this page', 'handl-ai-connector-access-control' ) . '</p>';
		echo '</div>';

		echo '</form>';

		echo '</div>'; // .handl-aicac-tab-panel
		echo '</div>'; // .wrap
	}

	/**
	 * Protections screen: site-wide gates, blocked tools, quiet hours, model routing.
	 *
	 * @param array<string,mixed>               $policy
	 * @param array<string,array<string,mixed>> $plugins
	 * @param array<int,mixed>                  $log
	 */
	private function render_protections_screen( array $policy, array $plugins, array $log ): void {
		$form_id = 'handl-aicac-protections-save';

		echo '<div class="handl-aicac-tab-panel">';
		echo '<form method="post" id="' . esc_attr( $form_id ) . '">';
		wp_nonce_field( 'handl_aicac_save_policy', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_tab" value="protections" />';
		echo '<input type="hidden" name="handl_aicac_action" value="save" />';
		echo '<input type="hidden" name="handl_aicac_settings_present" value="1" />';

		// #248: three sections inside the one existing Protections form.
		$this->section_open( __( 'Policy defaults', 'handl-ai-connector-access-control' ) );
		echo '<table class="form-table" role="presentation">';
		echo '<tr>';
		echo '<th scope="row"><label for="handl-aicac-default">' . esc_html__( 'Default policy', 'handl-ai-connector-access-control' ) . '</label></th>';
		echo '<td>';
		echo '<select name="handl_aicac_default" id="handl-aicac-default">';
		$this->render_option( 'allow', $policy['default'] ?? 'allow', __( 'Allow', 'handl-ai-connector-access-control' ) );
		$this->render_option( 'deny', $policy['default'] ?? 'allow', __( 'Deny', 'handl-ai-connector-access-control' ) );
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Used when we cannot identify the calling plugin or the plugin has no rule.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<th scope="row"><label for="handl-aicac-unknown-operation">' . esc_html__( 'Unknown AI operations', 'handl-ai-connector-access-control' ) . '</label></th>';
		echo '<td>';
		$unknown = $policy['unknown_operation'] ?? 'inherit';
		echo '<select name="handl_aicac_unknown_operation" id="handl-aicac-unknown-operation">';
		$this->render_option( 'inherit', (string) $unknown, __( 'Follow plugin rule', 'handl-ai-connector-access-control' ) );
		$this->render_option( 'allow', (string) $unknown, __( 'Allow', 'handl-ai-connector-access-control' ) );
		$this->render_option( 'deny', (string) $unknown, __( 'Deny', 'handl-ai-connector-access-control' ) );
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Choose what happens when an AI Client operation does not fit Text, Image, Speech, Text to speech, or Video. This includes music, embeddings, and generic methods. Support checks follow the same rule as the matching generation method.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '</td>';
		echo '</tr>';
		echo '</table>';
		$this->section_close();

		$this->section_open( __( 'Site-wide safeguards', 'handl-ai-connector-access-control' ) );
		echo '<table class="form-table" role="presentation">';
		$this->render_kill_switch_settings_rows( $policy, $form_id, $plugins );
		$this->render_shadow_block_settings_rows( $policy, $form_id, $plugins );
		$this->render_role_gate_settings_rows( $policy, $form_id );
		$this->render_new_plugin_settings_rows( $policy, $form_id );
		$this->render_quiet_hours_settings_rows( $policy );
		do_action( 'handl_aicac_protections_settings', $policy );
		echo '</table>';
		$this->section_close();

		$this->disclosure_open( __( 'Advanced controls', 'handl-ai-connector-access-control' ), false, 'handl-aicac-protections-advanced' );
		$this->render_ability_arming_settings( $policy, $form_id );
		$this->render_model_force_settings( $policy, $form_id, $log );
		$this->disclosure_close();

		echo '<p class="submit">';
		submit_button( __( 'Save changes', 'handl-ai-connector-access-control' ), 'primary', 'submit', false );
		echo '</p>';
		echo '</form>';

		$this->render_freeze_controls( 'protections' );
		if ( class_exists( Seatbelt::class, false ) ) {
			Seatbelt::render_panel( 'protections' );
		}

		Access_Request::render_inbox_section( $plugins );

		echo '</div>';
	}

	/**
	 * Policy Tools: simulator, packs, presets, transfer, backup, restore, history, checks.
	 *
	 * @param array<string,mixed>               $policy
	 * @param array<string,array<string,mixed>> $plugins
	 * @param array<int,mixed>                  $log
	 */
	private function render_policy_tools_screen(
		array $policy,
		array $plugins,
		array $log,
		bool $show_pack_preview,
		bool $pack_backup_needed,
		bool $show_preset_preview,
		bool $show_restore_preview,
		string $restore_status,
		bool $show_checks_confirm,
		bool $show_import_preview,
		bool $show_compare_preview
	): void {
		$sim_form_id = 'handl-aicac-simulate';

		echo '<div class="handl-aicac-tab-panel">';
		echo '<form method="post" id="' . esc_attr( $sim_form_id ) . '">';
		wp_nonce_field( 'handl_aicac_save_policy', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
		$this->render_policy_simulator_panel( $policy, $plugins, $log, $sim_form_id );
		echo '</form>';

		$scan_open = class_exists( Preflight_Scan::class ) && Preflight_Scan::has_last_run();
		$this->disclosure_open( __( 'Scan installed plugins and themes', 'handl-ai-connector-access-control' ), $scan_open, 'handl-aicac-tools-scan-all' );
		if ( class_exists( Preflight_Scan::class ) ) {
			Preflight_Scan::render_policy_tools_section();
		}
		$this->disclosure_close();

		// #248: the remaining tools are secondary disclosures. Each one opens
		// automatically while it is showing a preview, confirmation, or result
		// so an action state is never hidden behind a closed summary.
		$show_switch_preview = isset( $_GET['handl_aicac_switch_preview'] ) && '1' === (string) $_GET['handl_aicac_switch_preview']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$template_open       = $show_pack_preview || $pack_backup_needed || $show_preset_preview || $show_switch_preview;
		$this->disclosure_open( __( 'Start from a template', 'handl-ai-connector-access-control' ), $template_open, 'handl-aicac-tools-template' );
		$this->render_policy_packs_section( $policy, $show_pack_preview, $pack_backup_needed );
		$this->render_presets_section( $policy, $show_preset_preview );
		if ( class_exists( Switch_Import::class, false ) ) {
			Switch_Import::render_policy_tools_section( $policy, $show_switch_preview );
		}
		$this->disclosure_close();

		$backup_open = $show_restore_preview || '' !== $restore_status || $show_import_preview || $show_compare_preview;
		$this->disclosure_open( __( 'Backup and recovery', 'handl-ai-connector-access-control' ), $backup_open, 'handl-aicac-tools-backup' );
		$this->render_rules_transfer_section( $policy, $show_import_preview, $show_compare_preview );
		$this->render_policy_restore_section( $policy, $show_restore_preview, $restore_status );
		$this->render_policy_change_history_section();
		$this->disclosure_close();

		$this->disclosure_open( __( 'Policy checks', 'handl-ai-connector-access-control' ), $show_checks_confirm, 'handl-aicac-tools-checks' );
		$this->render_policy_checks_section( $plugins, $show_checks_confirm );
		$this->disclosure_close();
		echo '</div>';
	}

	/**
	 * Alerts & Settings: logging, alerts, retention, test actions.
	 *
	 * @param array<string,mixed> $policy
	 * @param array<int,mixed>    $log
	 */
	private function render_alerts_screen( array $policy, array $log ): void {
		echo '<div class="handl-aicac-tab-panel">';

		echo '<form method="post" id="handl-aicac-test-email-denial" style="display:none;" hidden>';
		wp_nonce_field( 'handl_aicac_send_test_email', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="send_test_email" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="alerts" />';
		echo '<input type="hidden" name="handl_aicac_test_email_channel" value="denial_alert" />';
		echo '</form>';
		echo '<form method="post" id="handl-aicac-test-email-weekly" style="display:none;" hidden>';
		wp_nonce_field( 'handl_aicac_send_test_email', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="send_test_email" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="alerts" />';
		echo '<input type="hidden" name="handl_aicac_test_email_channel" value="weekly_report" />';
		echo '</form>';
		echo '<form method="post" id="handl-aicac-test-email-monthly" style="display:none;" hidden>';
		wp_nonce_field( 'handl_aicac_send_test_email', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="send_test_email" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="alerts" />';
		echo '<input type="hidden" name="handl_aicac_test_email_channel" value="monthly_report" />';
		echo '</form>';
		echo '<form method="post" id="handl-aicac-test-email-digest" style="display:none;" hidden>';
		wp_nonce_field( 'handl_aicac_send_test_email', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="send_test_email" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="alerts" />';
		echo '<input type="hidden" name="handl_aicac_test_email_channel" value="governance_digest" />';
		echo '</form>';
		echo '<form method="post" id="handl-aicac-test-webhook" style="display:none;" hidden>';
		wp_nonce_field( 'handl_aicac_send_test_webhook', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="send_test_webhook" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="alerts" />';
		echo '</form>';
		// #248: shell for the queued-summary action so its button can sit in
		// the Alert delivery section without nesting a form in the settings form.
		echo '<form method="post" id="handl-aicac-send-digest" style="display:none;" hidden>';
		wp_nonce_field( 'handl_aicac_send_digest', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="send_denial_digest" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="alerts" />';
		echo '</form>';

		echo '<form method="post" id="handl-aicac-alerts-save" style="margin-bottom:1.5em;">';
		wp_nonce_field( 'handl_aicac_save_policy', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="save" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="alerts" />';
		$this->render_logging_settings( $policy, $log );
		$this->render_sticky_save_bar( __( 'Save alert and activity settings', 'handl-ai-connector-access-control' ) );
		echo '</form>';

		$this->render_auditor_role_matrix();

		echo '</div>';
	}

	/**
	 * Settings matrix: which roles hold view vs manage (AICAC-AUDITOR-ROLE).
	 */
	private function render_auditor_role_matrix(): void {
		$matrix = Caps::role_access_matrix();
		if ( empty( $matrix ) ) {
			return;
		}

		echo '<div class="handl-aicac-auditor-matrix" style="margin-top:2em;max-width:36em;">';
		echo '<h2>' . esc_html__( 'Role access', 'handl-ai-connector-access-control' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Choose which roles can view AI Access Control. View-only users can open Rules, Activity, Insights, and Site Health details, but cannot save changes.', 'handl-ai-connector-access-control' ) . '</p>';

		$can_edit = $this->user_can_manage_options();
		if ( $can_edit ) {
			echo '<form method="post">';
			wp_nonce_field( 'handl_aicac_save_auditor_roles', 'handl_aicac_nonce' );
			echo '<input type="hidden" name="handl_aicac_action" value="save_auditor_roles" />';
			echo '<input type="hidden" name="handl_aicac_tab" value="alerts" />';
		}

		echo '<table class="widefat striped"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Role', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Can view', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Can manage', 'handl-ai-connector-access-control' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $matrix as $row ) {
			echo '<tr>';
			echo '<th scope="row">' . esc_html( (string) $row['name'] ) . '</th>';
			echo '<td>';
			if ( $can_edit && empty( $row['manage'] ) ) {
				echo '<label><input type="checkbox" name="handl_aicac_view_roles[]" value="' . esc_attr( (string) $row['key'] ) . '"' . checked( ! empty( $row['view'] ), true, false ) . ' /> ';
				echo esc_html__( 'Allow view-only access', 'handl-ai-connector-access-control' ) . '</label>';
			} else {
				echo ! empty( $row['view'] ) ? esc_html__( 'Yes', 'handl-ai-connector-access-control' ) : esc_html__( 'No', 'handl-ai-connector-access-control' );
			}
			echo '</td><td>';
			echo ! empty( $row['manage'] ) ? esc_html__( 'Yes', 'handl-ai-connector-access-control' ) : esc_html__( 'No', 'handl-ai-connector-access-control' );
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		if ( $can_edit ) {
			submit_button( __( 'Save access roles', 'handl-ai-connector-access-control' ) );
			echo '</form>';
		}
		echo '</div>';

		if ( class_exists( Share::class ) ) {
			Share::render_settings();
		}
	}

	/**
	 * Persist auditor view role checkboxes.
	 */
	private function handle_save_auditor_roles(): void {
		$this->require_admin_mutation( 'handl_aicac_save_auditor_roles' );
		$raw = isset( $_POST['handl_aicac_view_roles'] ) ? wp_unslash( $_POST['handl_aicac_view_roles'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$keys = array();
		if ( is_array( $raw ) ) {
			foreach ( $raw as $key ) {
				$keys[] = sanitize_key( (string) $key );
			}
		}
		Caps::apply_view_roles( $keys );
		$redirect = self::redirect_url(
			array(
				'page'                      => 'handl-ai-connector-access-control',
				'handl_aicac_tab'           => 'alerts',
				'handl_aicac_auditor_saved' => '1',
			)
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Whether a plugin row is shown on the current Rules filter.
	 * Count and render must use the same predicate so the expected-row sentinel matches.
	 *
	 * @param array<string,mixed> $policy
	 */
	private function plugin_rule_row_is_visible( string $rule, bool $enabled, string $status_filter, string $access_filter, string $default, array $policy = array(), string $basename = '' ): bool {
		if ( 'active' === $status_filter && ! $enabled ) {
			return false;
		}
		if ( 'inactive' === $status_filter && $enabled ) {
			return false;
		}

		$explicit  = ( 'allow' === $rule || 'deny' === $rule ) ? $rule : '';
		$effective = '' !== $explicit ? $explicit : ( 'deny' === $default ? 'deny' : 'allow' );

		if ( 'pending-review' === $access_filter ) {
			return class_exists( New_Plugin::class ) && New_Plugin::is_pending( $policy, $basename );
		}
		if ( 'default-only' === $access_filter && '' !== $explicit ) {
			return false;
		}
		if ( 'effective-allow' === $access_filter && 'allow' !== $effective ) {
			return false;
		}
		if ( 'effective-deny' === $access_filter && 'deny' !== $effective ) {
			return false;
		}

		return true;
	}

	/**
	 * Trim + length-cap Rules search (plugin name or basename).
	 *
	 * @param mixed $raw
	 */
	public static function sanitize_rules_search( $raw ): string {
		$s = sanitize_text_field( (string) $raw );
		if ( strlen( $s ) > 100 ) {
			$s = substr( $s, 0, 100 );
		}
		return $s;
	}

	/**
	 * Per-page sizes the Rules selector may offer under the current PHP budget.
	 *
	 * @return list<int>
	 */
	public static function rules_allowed_per_page( ?int $max_input_vars = null ): array {
		if ( null === $max_input_vars ) {
			$raw = ini_get( 'max_input_vars' );
			$max_input_vars = ( is_numeric( $raw ) && (int) $raw > 0 ) ? (int) $raw : 1000;
		}
		return Pager::sizes_within_input_budget(
			$max_input_vars,
			self::RULES_MATRIX_FIXED_INPUT_VARS,
			self::RULES_MATRIX_FIELDS_PER_ROW
		);
	}

	/**
	 * Per-page sizes offered on the Activity log table.
	 *
	 * @return list<int>
	 */
	public static function activity_allowed_per_page(): array {
		return Pager::ALLOWED_PER_PAGE;
	}

	/**
	 * Case-insensitive match on display name or plugin basename.
	 */
	public static function plugin_matches_rules_search( string $name, string $basename, string $search ): bool {
		$search = self::sanitize_rules_search( $search );
		if ( '' === $search ) {
			return true;
		}
		$needle = function_exists( 'mb_strtolower' ) ? mb_strtolower( $search ) : strtolower( $search );
		$hay_name = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name ) : strtolower( $name );
		$hay_base = function_exists( 'mb_strtolower' ) ? mb_strtolower( $basename ) : strtolower( $basename );
		return false !== strpos( $hay_name, $needle ) || false !== strpos( $hay_base, $needle );
	}

	/**
	 * Visible Rules rows after status/access/search filters (before paging).
	 *
	 * @param array<string,array<string,mixed>> $plugins
	 * @param array<string,int|string>          $active
	 * @param array<string,mixed>               $policy
	 * @return array<string,array<string,mixed>>
	 */
	private function collect_visible_rule_plugins(
		array $plugins,
		array $active,
		array $policy,
		string $status_filter,
		string $access_filter,
		string $search,
		string $default_rule
	): array {
		$out = array();
		foreach ( $plugins as $basename => $data ) {
			$rule    = $policy['plugins'][ $basename ] ?? '';
			$enabled = isset( $active[ $basename ] );
			if ( ! $this->plugin_rule_row_is_visible( (string) $rule, $enabled, $status_filter, $access_filter, $default_rule, $policy, (string) $basename ) ) {
				continue;
			}
			$name = isset( $data['Name'] ) ? (string) $data['Name'] : (string) $basename;
			if ( ! self::plugin_matches_rules_search( $name, (string) $basename, $search ) ) {
				continue;
			}
			$out[ (string) $basename ] = $data;
		}
		return $out;
	}

	/**
	 * Query args preserved across Rules filter/pager links (page omitted — callers set it).
	 *
	 * @return array<string, scalar>
	 */
	private function rules_list_query_args(
		string $status_filter,
		string $access_filter,
		string $search,
		int $per_page
	): array {
		$args = array(
			'handl_aicac_status' => $status_filter,
			'handl_aicac_access' => $access_filter,
		);
		if ( '' !== $search ) {
			$args['handl_aicac_s'] = $search;
		}
		if ( Pager::DEFAULT_PER_PAGE !== $per_page ) {
			$args[ Pager::PER_PAGE_ARG ] = $per_page;
		}
		return $args;
	}

	/**
	 * Filtered Activity rows, newest first (before paging).
	 *
	 * @param array<int,mixed> $log
	 * @param array{decision:string,operation:string,provider:string,model:string,plugin:string,source:string} $filters
	 * @return list<array<string,mixed>>
	 */
	private function collect_filtered_log_rows( array $log, array $filters ): array {
		$rows = array();
		foreach ( array_reverse( $log ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( ! $this->log_row_matches_filters( $row, $filters ) ) {
				continue;
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Query args preserved across Activity filter/pager links (page omitted).
	 *
	 * @param array{decision:string,operation:string,provider:string,model:string,plugin:string,source:string} $filters
	 * @return array<string, scalar>
	 */
	private function activity_list_query_args( array $filters, int $per_page ): array {
		$args = $this->log_filters_to_query_args( $filters );
		if ( self::ACTIVITY_DEFAULT_PER_PAGE !== $per_page ) {
			$args[ Pager::PER_PAGE_ARG ] = $per_page;
		}
		return $args;
	}

	/**
	 * @param array<string, scalar> $rules_query
	 */
	private function render_plugin_rules_filters(
		string $plugin_status_filter,
		string $plugin_access_filter,
		string $plugin_rules_search,
		int $rules_per_page,
		string $base_url,
		array $rules_query
	): void {
		$status_views = array(
			'all'      => __( 'All', 'handl-ai-connector-access-control' ),
			'active'   => __( 'Active', 'handl-ai-connector-access-control' ),
			'inactive' => __( 'Inactive', 'handl-ai-connector-access-control' ),
		);

		echo '<div class="handl-aicac-table-filters handl-aicac-rules-filters">';
		echo '<ul class="subsubsub">';
		$view_index = 0;
		foreach ( $status_views as $status_key => $status_label ) {
			if ( $view_index > 0 ) {
				echo ' | ';
			}
			++$view_index;

			$view_args = $rules_query;
			$view_args['handl_aicac_status'] = $status_key;
			$view_url = Pager::url(
				$base_url,
				$view_args,
				array(
					Pager::PAGE_ARG     => 1,
					Pager::PER_PAGE_ARG => $rules_per_page,
				)
			);

			$is_current = $plugin_status_filter === $status_key;
			printf(
				'<li><a href="%1$s"%2$s>%3$s</a></li>',
				esc_url( $view_url ),
				$is_current ? ' class="current" aria-current="page"' : '',
				esc_html( $status_label )
			);
		}
		echo '</ul>';

		// No <form> here: this panel is rendered inside the Rules POST form. A nested
		// GET form would auto-close the outer form in browsers, leaving Run test with
		// button.form === null (AICAC-SIM QA fail on #93).
		$access_options = array(
			'all'             => __( 'All rules', 'handl-ai-connector-access-control' ),
			'effective-allow' => __( 'Explicit Allow', 'handl-ai-connector-access-control' ),
			'effective-deny'  => __( 'Explicit Deny', 'handl-ai-connector-access-control' ),
			'default-only'    => __( 'Uses default', 'handl-ai-connector-access-control' ),
			'pending-review'  => __( 'Pending review', 'handl-ai-connector-access-control' ),
		);
		echo '<div class="tablenav top">';
		echo '<div class="alignleft actions">';
		echo '<label for="handl-aicac-access-filter" class="screen-reader-text">' . esc_html__( 'Filter by AI access', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<select id="handl-aicac-access-filter" onchange="if (this.selectedOptions.length) { window.location = this.selectedOptions[0].getAttribute(\'data-url\'); }">';
		foreach ( $access_options as $access_key => $access_label ) {
			$access_args = $rules_query;
			$access_args['handl_aicac_access'] = $access_key;
			$access_url = Pager::url(
				$base_url,
				$access_args,
				array(
					Pager::PAGE_ARG     => 1,
					Pager::PER_PAGE_ARG => $rules_per_page,
				)
			);
			printf(
				'<option value="%1$s" data-url="%2$s"%3$s>%4$s</option>',
				esc_attr( $access_key ),
				esc_url( $access_url ),
				selected( $plugin_access_filter, $access_key, false ),
				esc_html( $access_label )
			);
		}
		echo '</select>';

		Pager::render_per_page_select(
			$base_url,
			$rules_per_page,
			$rules_query,
			'handl-aicac-rules-per-page',
			self::rules_allowed_per_page()
		);

		$search_base = Pager::url(
			$base_url,
			array(
				'handl_aicac_status' => $plugin_status_filter,
				'handl_aicac_access' => $plugin_access_filter,
			),
			array(
				Pager::PAGE_ARG     => 1,
				Pager::PER_PAGE_ARG => $rules_per_page,
			)
		);
		echo '<label for="handl-aicac-rules-search" class="screen-reader-text">' . esc_html__( 'Search plugins', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<input type="search" id="handl-aicac-rules-search" class="handl-aicac-rules-search" value="' . esc_attr( $plugin_rules_search ) . '" placeholder="' . esc_attr__( 'Search plugins…', 'handl-ai-connector-access-control' ) . '" />';
		echo '<button type="button" class="button" id="handl-aicac-rules-search-go">' . esc_html__( 'Search', 'handl-ai-connector-access-control' ) . '</button>';
		if ( '' !== $plugin_rules_search ) {
			$clear_url = Pager::url(
				$base_url,
				array(
					'handl_aicac_status' => $plugin_status_filter,
					'handl_aicac_access' => $plugin_access_filter,
				),
				array(
					Pager::PAGE_ARG     => 1,
					Pager::PER_PAGE_ARG => $rules_per_page,
				)
			);
			echo ' <a class="button" href="' . esc_url( $clear_url ) . '">' . esc_html__( 'Clear', 'handl-ai-connector-access-control' ) . '</a>';
		}
		echo '<script>';
		echo '(function(){var input=document.getElementById("handl-aicac-rules-search");var go=document.getElementById("handl-aicac-rules-search-go");';
		echo 'if(!input||!go)return;var base=' . wp_json_encode( $search_base ) . ';';
		echo 'function run(){var q=(input.value||"").trim();var url=base;if(q){url+=(url.indexOf("?")>=0?"&":"?")+"handl_aicac_s="+encodeURIComponent(q);}window.location=url;}';
		echo 'go.addEventListener("click",run);input.addEventListener("keydown",function(e){if(e.key==="Enter"){e.preventDefault();run();}});';
		echo '})();';
		echo '</script>';

		echo '</div>';
		echo '<br class="clear" />';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * @param 'dashboard'|'rules'|'activity'|'insights'|'profile' $active_tab
	 * @param array{decision:string,operation:string,provider:string,model:string,plugin:string,source:string} $log_filters
	 */
	private function render_tabs( string $active_tab, string $plugin_status_filter, string $plugin_access_filter, array $log_filters ): void {
		$base_args = array(
			'page' => 'handl-ai-connector-access-control',
		);

		$dashboard_url = add_query_arg(
			array_merge( $base_args, array( 'handl_aicac_tab' => 'dashboard' ) ),
			admin_url( 'options-general.php' )
		);

		$rules_url = add_query_arg(
			array_merge(
				$base_args,
				array(
					'handl_aicac_tab'    => 'rules',
					'handl_aicac_status' => $plugin_status_filter,
					'handl_aicac_access' => $plugin_access_filter,
				)
			),
			admin_url( 'options-general.php' )
		);

		$activity_url = add_query_arg(
			array_merge( $base_args, array( 'handl_aicac_tab' => 'activity' ), $this->log_filters_to_query_args( $log_filters ) ),
			admin_url( 'options-general.php' )
		);

		$insights_url = add_query_arg(
			array_merge( $base_args, array( 'handl_aicac_tab' => 'insights' ) ),
			admin_url( 'options-general.php' )
		);

		echo '<nav class="nav-tab-wrapper wp-clearfix" aria-label="' . esc_attr__( 'Settings sections', 'handl-ai-connector-access-control' ) . '">';
		printf(
			'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
			esc_url( $dashboard_url ),
			'dashboard' === $active_tab ? ' nav-tab-active' : '',
			esc_html__( 'Dashboard', 'handl-ai-connector-access-control' )
		);
		printf(
			'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
			esc_url( $rules_url ),
			'rules' === $active_tab ? ' nav-tab-active' : '',
			esc_html__( 'Rules', 'handl-ai-connector-access-control' )
		);
		printf(
			'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
			esc_url( $activity_url ),
			( 'activity' === $active_tab || 'profile' === $active_tab ) ? ' nav-tab-active' : '',
			esc_html__( 'Activity', 'handl-ai-connector-access-control' )
		);
		printf(
			'<a href="%1$s" class="nav-tab%2$s handl-aicac-nav-tab--insights">%3$s</a>',
			esc_url( $insights_url ),
			'insights' === $active_tab ? ' nav-tab-active' : '',
			esc_html__( 'Insights', 'handl-ai-connector-access-control' )
		);
		echo '</nav>';
	}

	/**
	 * AICAC-11: Dashboard callout naming HandL differentiators vs Connector Approvals.
	 */
	private function render_beyond_connector_approvals_callout(): void {
		echo '<div class="handl-aicac-beyond-ca" role="note">';
		echo '<p class="handl-aicac-beyond-ca__title"><strong>' . esc_html( Differentiator_Messaging::headline() ) . '</strong></p>';
		echo '<p class="handl-aicac-beyond-ca__body">' . esc_html( Differentiator_Messaging::body() ) . '</p>';
		// #248: the long page subtitle moved off the top of every screen and
		// lives with the rest of the scope explanation.
		echo '<p class="handl-aicac-beyond-ca__scope">' . esc_html__( 'See which AI activity these rules control, what may be driving estimated spend, and block a plugin with one click. The default is Allow.', 'handl-ai-connector-access-control' );
		echo ' ' . esc_html( Differentiator_Messaging::page_subtitle_addition() ) . '</p>';
		echo '<p class="handl-aicac-beyond-ca__coexist description">' . esc_html( Differentiator_Messaging::coexistence() ) . '</p>';
		echo '</div>';
	}

	/**
	 * AICAC-ONBOARD: Dashboard wizard, re-open link, and review reminder.
	 *
	 * @param array<string,mixed> $policy
	 */
	private function render_onboarding_dashboard_section( array $policy ): void {
		$state = Onboarding::ensure_initialized();
		$force = isset( $_GET['handl_aicac_onboard'] ) && '1' === (string) $_GET['handl_aicac_onboard'];

		if ( Onboarding::should_show_review_notice( $state ) ) {
			$activity_url = self::screen_url( 'activity' );
			$rules_url    = self::screen_url( 'rules' );
			echo '<div class="notice notice-info handl-aicac-onboard-review"><p>';
			echo esc_html__( 'Your watch period has ended. Review Activity to see which plugins used AI, then use Rules to allow or block them.', 'handl-ai-connector-access-control' );
			echo ' <a href="' . esc_url( $activity_url ) . '">' . esc_html__( 'Open Activity', 'handl-ai-connector-access-control' ) . '</a>';
			echo ' · <a href="' . esc_url( $rules_url ) . '">' . esc_html__( 'Open Rules', 'handl-ai-connector-access-control' ) . '</a>';
			echo '</p></div>';
		}

		if ( Onboarding::should_render_wizard( $state, $force ) ) {
			$this->render_onboarding_wizard( $policy, $state );
			return;
		}

		if ( Onboarding::should_show_reentry( $state ) ) {
			echo '<div class="handl-aicac-onboard-reentry" style="margin:0 0 1em;">';
			echo '<form method="post" style="display:inline;">';
			wp_nonce_field( 'handl_aicac_onboard', 'handl_aicac_nonce' );
			echo '<input type="hidden" name="handl_aicac_action" value="onboard_reopen" />';
			echo '<input type="hidden" name="handl_aicac_tab" value="dashboard" />';
			submit_button(
				__( 'Run setup again', 'handl-ai-connector-access-control' ),
				'secondary',
				'submit',
				false
			);
			echo '</form>';
			echo '</div>';
		}

		// Soft link only — presets live on Rules; no hard dependency on onboarding.
		$presets_url = self::screen_url( 'policy-tools' ) . '#handl-aicac-presets';
		echo '<p class="description handl-aicac-preset-link" style="margin:0 0 1em;">';
		echo '<a href="' . esc_url( $presets_url ) . '">' . esc_html__( 'Or start from a policy preset', 'handl-ai-connector-access-control' ) . '</a>';
		echo '</p>';
	}

	/**
	 * AICAC-CHECKLIST (#190): dismissible post-wizard getting-started panel.
	 *
	 * @param array<string,mixed> $policy
	 * @param array<int,mixed>    $log
	 */
	private function render_getting_started_checklist( array $policy, array $log ): void {
		$force = isset( $_GET['handl_aicac_onboard'] ) && '1' === (string) $_GET['handl_aicac_onboard'];
		if ( ! Checklist::should_render( $policy, $log, null, $force ) ) {
			return;
		}
		$report = Checklist::compute( $policy, $log );

		echo '<div class="postbox handl-aicac-tile handl-aicac-tile--checklist">';
		echo '<div class="postbox-header"><h2 class="hndle">' . esc_html__( 'Getting started', 'handl-ai-connector-access-control' ) . '</h2></div>';
		echo '<div class="inside">';
		echo '<p class="description">' . esc_html__( 'Items are marked done automatically as you finish them. The list hides when everything is done and returns if a completed item changes. If you hide it yourself, it stays hidden.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<ul class="handl-aicac-checklist">';
		foreach ( $report['items'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$applicable = ! empty( $item['applicable'] );
			$done       = ! empty( $item['done'] );
			$label      = isset( $item['label'] ) ? (string) $item['label'] : '';
			$detail     = isset( $item['detail'] ) ? (string) $item['detail'] : '';
			$url        = Checklist::item_url( $item );
			if ( ! $applicable ) {
				$status = __( 'Not applicable', 'handl-ai-connector-access-control' );
				$class  = 'is-na';
			} elseif ( $done ) {
				$status = __( 'Done', 'handl-ai-connector-access-control' );
				$class  = 'is-done';
			} else {
				$status = __( 'Needs setup', 'handl-ai-connector-access-control' );
				$class  = 'is-todo';
			}
			echo '<li class="' . esc_attr( $class ) . '">';
			echo '<strong>' . esc_html( $status ) . ':</strong> ';
			echo esc_html( $label );
			if ( '' !== $detail ) {
				echo ' — <span class="description" style="display:inline;">' . esc_html( $detail ) . '</span>';
			}
			if ( $applicable && ! $done && '' !== $url ) {
				echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Open this setting', 'handl-ai-connector-access-control' ) . '</a>';
			}
			echo '</li>';
		}
		echo '</ul>';
		echo '<form method="post">';
		wp_nonce_field( 'handl_aicac_checklist', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="checklist_dismiss" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="dashboard" />';
		submit_button(
			__( 'Hide this list', 'handl-ai-connector-access-control' ),
			'secondary',
			'submit',
			false
		);
		echo '</form>';
		echo '</div></div>';
	}

	/**
	 * @param array<string,mixed> $policy
	 * @param array<string,mixed> $state
	 */
	private function render_onboarding_wizard( array $policy, array $state ): void {
		$step = Onboarding::sanitize_step( $state['step'] ?? 1 );
		echo '<div class="handl-aicac-onboard card" style="max-width:46em;padding:1em 1.25em;margin:0 0 1.5em;">';
		echo '<h2 style="margin-top:0;">' . esc_html__( 'Quick setup', 'handl-ai-connector-access-control' ) . '</h2>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %d: current step number 1–4 */
				__( 'Step %d of 4: set up monitoring, alerts, and scan plugins and themes.', 'handl-ai-connector-access-control' ),
				$step
			)
		) . '</p>';

		echo '<form method="post" style="margin:0 0 0.75em;">';
		wp_nonce_field( 'handl_aicac_onboard', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="onboard_dismiss" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="dashboard" />';
		submit_button( __( 'Skip setup', 'handl-ai-connector-access-control' ), 'link', 'submit', false );
		echo '</form>';

		if ( 1 === $step ) {
			$this->render_onboarding_step_mode( $policy, $state );
		} elseif ( 2 === $step ) {
			$this->render_onboarding_step_alerts( $policy );
		} elseif ( 3 === $step ) {
			$this->render_onboarding_step_review( $state );
		} else {
			Onboarding::render_scan_step( $state );
		}

		echo '</div>';
	}

	/**
	 * @param array<string,mixed> $policy
	 * @param array<string,mixed> $state
	 */
	private function render_onboarding_step_mode( array $policy, array $state ): void {
		$network_locked = Onboarding::is_network_enforced();
		$mode           = Onboarding::sanitize_mode( $state['mode'] ?? Onboarding::MODE_OBSERVE );
		if ( '' === (string) ( $state['mode'] ?? '' ) ) {
			$mode = Onboarding::MODE_OBSERVE;
		}
		$days = Onboarding::sanitize_observe_days( $state['observe_days'] ?? Onboarding::DEFAULT_OBSERVE_DAYS );

		echo '<h3>' . esc_html__( '1. How do you want to start?', 'handl-ai-connector-access-control' ) . '</h3>';

		if ( $network_locked ) {
			echo '<p class="notice notice-warning inline" style="padding:8px 12px;">' . esc_html__( 'Your network admin controls the site-wide AI mode. You can still set alerts and a review reminder.', 'handl-ai-connector-access-control' ) . '</p>';
			echo '<form method="post">';
			wp_nonce_field( 'handl_aicac_onboard', 'handl_aicac_nonce' );
			echo '<input type="hidden" name="handl_aicac_action" value="onboard_step" />';
			echo '<input type="hidden" name="handl_aicac_tab" value="dashboard" />';
			echo '<input type="hidden" name="handl_aicac_onboard_step" value="1" />';
			echo '<input type="hidden" name="handl_aicac_onboard_mode" value="' . esc_attr( Onboarding::MODE_OBSERVE ) . '" />';
			submit_button( __( 'Continue', 'handl-ai-connector-access-control' ), 'primary', 'submit', false );
			echo '</form>';
			return;
		}

		echo '<form method="post">';
		wp_nonce_field( 'handl_aicac_onboard', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="onboard_step" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="dashboard" />';
		echo '<input type="hidden" name="handl_aicac_onboard_step" value="1" />';

		echo '<fieldset style="border:0;margin:0;padding:0;">';
		echo '<legend class="screen-reader-text">' . esc_html__( 'Starting mode', 'handl-ai-connector-access-control' ) . '</legend>';

		echo '<p><label><input type="radio" name="handl_aicac_onboard_mode" value="' . esc_attr( Onboarding::MODE_OBSERVE ) . '" ' . checked( $mode, Onboarding::MODE_OBSERVE, false ) . ' /> ';
		echo '<strong>' . esc_html__( 'Watch first (recommended)', 'handl-ai-connector-access-control' ) . '</strong></label><br />';
		echo '<span class="description" style="margin-left:1.75em;">' . esc_html__( 'Log AI activity without blocking it. Start here while you learn which plugins need access.', 'handl-ai-connector-access-control' ) . '</span></p>';

		echo '<p><label><input type="radio" name="handl_aicac_onboard_mode" value="' . esc_attr( Onboarding::MODE_ENFORCE ) . '" ' . checked( $mode, Onboarding::MODE_ENFORCE, false ) . ' /> ';
		echo '<strong>' . esc_html__( 'Enforce now', 'handl-ai-connector-access-control' ) . '</strong></label><br />';
		echo '<span class="description" style="margin-left:1.75em;">' . esc_html__( 'Apply your Rules immediately. Choose this only if your policy is already set.', 'handl-ai-connector-access-control' ) . '</span></p>';
		echo '</fieldset>';

		echo '<p><label for="handl-aicac-onboard-days">' . esc_html__( 'Watch window (days)', 'handl-ai-connector-access-control' ) . '</label><br />';
		echo '<input type="number" class="small-text" id="handl-aicac-onboard-days" name="handl_aicac_onboard_observe_days" min="' . esc_attr( (string) Onboarding::MIN_OBSERVE_DAYS ) . '" max="' . esc_attr( (string) Onboarding::MAX_OBSERVE_DAYS ) . '" step="1" value="' . esc_attr( (string) $days ) . '" /> ';
		echo '<span class="description">' . esc_html__( 'Watch first keeps 7–14 days of activity. Older entries are deleted.', 'handl-ai-connector-access-control' ) . '</span></p>';

		unset( $policy );
		submit_button( __( 'Continue', 'handl-ai-connector-access-control' ), 'primary', 'submit', false );
		echo '</form>';
	}

	/**
	 * @param array<string,mixed> $policy
	 */
	private function render_onboarding_step_alerts( array $policy ): void {
		$email = isset( $policy['alert_email'] ) ? (string) $policy['alert_email'] : '';
		if ( '' === $email ) {
			$email = (string) get_option( 'admin_email' );
		}
		$deny_on = ! empty( $policy['alert_on_deny'] );

		echo '<h3>' . esc_html__( '2. Where should we send alerts?', 'handl-ai-connector-access-control' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Choose where to send blocked-call alerts. You can also send a test email.', 'handl-ai-connector-access-control' ) . '</p>';

		echo '<form method="post">';
		wp_nonce_field( 'handl_aicac_onboard', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_tab" value="dashboard" />';
		echo '<input type="hidden" name="handl_aicac_onboard_step" value="2" />';

		echo '<p><label for="handl-aicac-onboard-email">' . esc_html__( 'Alert email', 'handl-ai-connector-access-control' ) . '</label><br />';
		echo '<input type="email" class="regular-text" id="handl-aicac-onboard-email" name="handl_aicac_onboard_alert_email" value="' . esc_attr( $email ) . '" /></p>';

		echo '<p><label><input type="checkbox" name="handl_aicac_onboard_alert_on_deny" value="1" ' . checked( $deny_on, true, false ) . ' /> ';
		echo esc_html__( 'Email me when a call is blocked', 'handl-ai-connector-access-control' ) . '</label></p>';

		// AICAC-LEADS: opt-in only, unchecked by default (WP.org guideline 7).
		echo '<p><label><input type="checkbox" name="handl_aicac_onboard_leads_consent" value="1" /> ';
		echo esc_html__( 'I agree to send my alert email address and site URL to HandL Digital so it can email me product news and related offers. Optional. You can unsubscribe at any time by emailing support@handldigital.com.', 'handl-ai-connector-access-control' ) . '</label></p>';

		echo '<p>';
		echo '<button type="submit" name="handl_aicac_action" value="onboard_step" class="button button-primary">' . esc_html__( 'Continue', 'handl-ai-connector-access-control' ) . '</button>';
		echo ' ';
		echo '<button type="submit" name="handl_aicac_action" value="onboard_test_email" class="button">' . esc_html__( 'Send test email', 'handl-ai-connector-access-control' ) . '</button>';
		echo '</p>';
		echo '</form>';
	}

	/**
	 * @param array<string,mixed> $state
	 */
	private function render_onboarding_step_review( array $state ): void {
		$days = Onboarding::sanitize_observe_days( $state['observe_days'] ?? Onboarding::DEFAULT_OBSERVE_DAYS );
		echo '<h3>' . esc_html__( '3. Set a review reminder', 'handl-ai-connector-access-control' ) . '</h3>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %d: observe window in days */
				__( 'After %d days, show a Dashboard reminder to review Activity and update Rules.', 'handl-ai-connector-access-control' ),
				$days
			)
		) . '</p>';

		echo '<form method="post">';
		wp_nonce_field( 'handl_aicac_onboard', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="onboard_step" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="dashboard" />';
		echo '<input type="hidden" name="handl_aicac_onboard_step" value="3" />';

		echo '<p><label><input type="checkbox" name="handl_aicac_onboard_set_reminder" value="1" checked="checked" /> ';
		echo esc_html__( 'Remind me when the watch window ends', 'handl-ai-connector-access-control' ) . '</label></p>';

		submit_button( __( 'Continue', 'handl-ai-connector-access-control' ), 'primary', 'submit', false );
		echo '</form>';
	}

	/**
	 * Step 2: validate/save the entered alert address, send a denial-alert test, stay on step 2.
	 */
	private function handle_onboard_test_email(): void {
		$this->require_admin_mutation( 'handl_aicac_onboard' );
		$state = Onboarding::ensure_initialized();
		if ( empty( $state['eligible'] ) ) {
			$this->redirect_onboard_dashboard();
		}

		$email  = isset( $_POST['handl_aicac_onboard_alert_email'] )
			? wp_unslash( (string) $_POST['handl_aicac_onboard_alert_email'] )
			: '';
		$enable = isset( $_POST['handl_aicac_onboard_alert_on_deny'] );
		$policy = Onboarding::apply_alerts_to_policy( Policy::get_policy(), $email, $enable );
		Policy::save_policy( $policy );

		// Keep the wizard on alerts; do not advance the step.
		$state['step']   = 2;
		$state['status'] = Onboarding::STATUS_ACTIVE;
		Onboarding::save_state( $state );

		$result = Alerts::send_test_email( $policy, 'denial_alert' );
		$this->redirect_onboard_dashboard(
			array(
				'handl_aicac_test_email'    => (string) $result['status'],
				'handl_aicac_test_email_to' => Alerts::encode_email_query_arg( (string) $result['to'] ),
			)
		);
	}

	private function handle_onboard_dismiss(): void {
		$this->require_admin_mutation( 'handl_aicac_onboard' );
		$state           = Onboarding::ensure_initialized();
		$state['status'] = Onboarding::STATUS_DISMISSED;
		Onboarding::save_state( $state );
		$this->redirect_onboard_dashboard();
	}

	private function handle_onboard_reopen(): void {
		$this->require_admin_mutation( 'handl_aicac_onboard' );
		$state = Onboarding::ensure_initialized();
		if ( empty( $state['eligible'] ) ) {
			$this->redirect_onboard_dashboard();
		}
		$state['status'] = Onboarding::STATUS_ACTIVE;
		$state['step']   = 1;
		Onboarding::save_state( $state );
		$this->redirect_onboard_dashboard( array( 'handl_aicac_onboard' => '1' ) );
	}

	private function handle_checklist_dismiss(): void {
		$this->require_admin_mutation( 'handl_aicac_checklist' );
		Checklist::dismiss();
		$this->redirect_onboard_dashboard();
	}

	private function handle_onboard_step(): void {
		$this->require_admin_mutation( 'handl_aicac_onboard' );
		$state = Onboarding::ensure_initialized();
		if ( empty( $state['eligible'] ) ) {
			$this->redirect_onboard_dashboard();
		}

		$step = Onboarding::sanitize_step(
			isset( $_POST['handl_aicac_onboard_step'] )
				? wp_unslash( (string) $_POST['handl_aicac_onboard_step'] )
				: 1
		);

		if ( 1 === $step ) {
			$mode = Onboarding::sanitize_mode(
				isset( $_POST['handl_aicac_onboard_mode'] )
					? wp_unslash( (string) $_POST['handl_aicac_onboard_mode'] )
					: Onboarding::MODE_OBSERVE
			);
			$days = Onboarding::sanitize_observe_days(
				isset( $_POST['handl_aicac_onboard_observe_days'] )
					? wp_unslash( (string) $_POST['handl_aicac_onboard_observe_days'] )
					: Onboarding::DEFAULT_OBSERVE_DAYS
			);

			if ( ! Onboarding::is_network_enforced() ) {
				$policy = Onboarding::apply_mode_to_policy( Policy::get_policy(), $mode, $days );
				Policy::save_policy( $policy );
			}

			$state['mode']         = $mode;
			$state['observe_days'] = $days;
			$state['step']         = 2;
			$state['status']       = Onboarding::STATUS_ACTIVE;
			Onboarding::save_state( $state );
			$this->redirect_onboard_dashboard();
		}

		if ( 2 === $step ) {
			$email = isset( $_POST['handl_aicac_onboard_alert_email'] )
				? wp_unslash( (string) $_POST['handl_aicac_onboard_alert_email'] )
				: '';
			$enable = isset( $_POST['handl_aicac_onboard_alert_on_deny'] );
			// Unchecked by default — only true when the opt-in box is submitted checked.
			$leads_consent = isset( $_POST['handl_aicac_onboard_leads_consent'] );
			$policy        = Onboarding::apply_alerts_to_policy( Policy::get_policy(), $email, $enable );
			Policy::save_policy( $policy );
			$state['leads_consent'] = $leads_consent;
			$state['step']          = 3;
			$state['status']        = Onboarding::STATUS_ACTIVE;
			Onboarding::save_state( $state );
			$this->redirect_onboard_dashboard();
		}

		if ( 3 === $step ) {
			$set_reminder = isset( $_POST['handl_aicac_onboard_set_reminder'] );
			$days         = Onboarding::sanitize_observe_days( $state['observe_days'] ?? Onboarding::DEFAULT_OBSERVE_DAYS );
			$state['review_due_ts'] = $set_reminder ? Onboarding::review_due_timestamp( $days ) : 0;
			$state['step']          = Onboarding::STEP_SCAN;
			$state['scan_status']   = Onboarding::SCAN_NONE;
			$state['status']        = Onboarding::STATUS_ACTIVE;
			Onboarding::save_state( $state );
			$this->redirect_onboard_dashboard();
		}

		$intent = isset( $_POST['handl_aicac_onboard_scan_intent'] )
			? sanitize_key( (string) wp_unslash( (string) $_POST['handl_aicac_onboard_scan_intent'] ) )
			: 'scan';
		if ( 'skip' === $intent ) {
			$state['scan_status'] = Onboarding::SCAN_SKIPPED;
			Onboarding::complete( $state );
			$this->redirect_onboard_dashboard( array( 'handl_aicac_onboard_done' => '1' ) );
		}
		if ( 'finish' === $intent ) {
			Onboarding::complete( $state );
			$this->redirect_onboard_dashboard( array( 'handl_aicac_onboard_done' => '1' ) );
		}

		$current = Onboarding::sanitize_scan_status( $state['scan_status'] ?? Onboarding::SCAN_NONE );
		if ( Onboarding::SCAN_RUNNING !== $current ) {
			$state['scan_status'] = Onboarding::SCAN_RUNNING;
			$state['step']        = Onboarding::STEP_SCAN;
			$state['status']      = Onboarding::STATUS_ACTIVE;
			Onboarding::save_state( $state );
			$this->redirect_onboard_dashboard();
		}

		$out = Onboarding::run_site_scan();
		$state['scan_status'] = ! empty( $out['ok'] ) ? Onboarding::SCAN_RAN : Onboarding::SCAN_ERROR;
		$state['step']        = Onboarding::STEP_SCAN;
		$state['status']      = Onboarding::STATUS_ACTIVE;
		Onboarding::save_state( $state );
		$this->redirect_onboard_dashboard();
	}

	/**
	 * @param array<string,string> $extra
	 */
	private function redirect_onboard_dashboard( array $extra = array() ): void {
		$args = array_merge(
			array(
				'page'            => 'handl-ai-connector-access-control',
				'handl_aicac_tab' => 'dashboard',
			),
			$extra
		);
		wp_safe_redirect( self::redirect_url( $args ) );
		exit;
	}

	/**
	 * AICAC-PROFILE: read-only per-plugin drill-down (usage, incidents, effective rules).
	 *
	 * @param array<int,mixed>                  $log
	 * @param array<string,mixed>               $policy
	 * @param array<string,array<string,mixed>> $plugins
	 * @param array<string,bool>                $active
	 */
	private function render_plugin_profile_tab( array $log, array $policy, array $plugins, array $active ): void {
		$raw_plugin = isset( $_REQUEST['handl_aicac_plugin'] )
			? wp_unslash( (string) $_REQUEST['handl_aicac_plugin'] )
			: '';
		$plugin     = Plugin_Profile::sanitize_plugin( $raw_plugin );

		echo '<div class="handl-aicac-tab-panel handl-aicac-plugin-profile">';
		echo '<p><a href="' . esc_url( self::screen_url( 'activity' ) ) . '">&larr; ';
		echo esc_html__( 'Back to Activity', 'handl-ai-connector-access-control' );
		echo '</a></p>';

		if ( '' === $plugin ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'This plugin link is not valid. Open a plugin from Activity.', 'handl-ai-connector-access-control' ) . '</p></div>';
			echo '</div>';
			return;
		}

		$profile = Plugin_Profile::build( $plugin, $log, $policy, $plugins, $active );
		$eff     = $profile['effective'];
		$usage   = $profile['usage'];
		$inc     = $profile['incidents'];
		$rate    = isset( $profile['rate_cap'] ) && is_array( $profile['rate_cap'] ) ? $profile['rate_cap'] : array();

		echo '<h2>' . esc_html( (string) $profile['label'] ) . '</h2>';
		echo '<p class="description"><code>' . esc_html( $plugin ) . '</code>';
		if ( ! $profile['installed'] ) {
			echo ' — ' . esc_html__( 'Not installed. Saved activity for this plugin is still available below.', 'handl-ai-connector-access-control' );
		} elseif ( ! $profile['active'] ) {
			echo ' — ' . esc_html__( 'Installed but inactive.', 'handl-ai-connector-access-control' );
		} else {
			echo ' — ' . esc_html__( 'Active', 'handl-ai-connector-access-control' );
		}
		echo '</p>';

		echo '<p>';
		echo esc_html__( 'First seen:', 'handl-ai-connector-access-control' ) . ' ';
		echo esc_html( $profile['first_ts'] ? wp_date( 'Y-m-d H:i:s', (int) $profile['first_ts'] ) : '—' );
		echo ' · ' . esc_html__( 'Last seen:', 'handl-ai-connector-access-control' ) . ' ';
		echo esc_html( $profile['last_ts'] ? wp_date( 'Y-m-d H:i:s', (int) $profile['last_ts'] ) : '—' );
		echo '</p>';

		if ( ! $profile['logging_enabled'] ) {
			echo '<div class="notice notice-warning inline"><p>';
			echo esc_html__( 'Activity logging and Learn mode are off. This page shows current rules, but it cannot show call history, estimated spend, or incidents until you turn on one of them.', 'handl-ai-connector-access-control' );
			echo '</p></div>';
		} elseif ( null !== $profile['retention_days'] ) {
			echo '<p class="description">';
			echo esc_html(
				sprintf(
					/* translators: %d: retention days */
					__( 'This page shows activity saved within the last %d days. Older activity was deleted based on your activity time limit.', 'handl-ai-connector-access-control' ),
					(int) $profile['retention_days']
				)
			);
			echo '</p>';
		}

		// --- Rules ---
		echo '<h3>' . esc_html__( 'Rules for this plugin', 'handl-ai-connector-access-control' ) . '</h3>';
		if ( ! empty( $eff['kill_switch'] ) ) {
			if ( ! empty( $eff['kill_switch_exception'] ) ) {
				echo '<p>' . esc_html__( 'Emergency stop is on, but this plugin is on the exception list. Its plugin and AI type rules still apply.', 'handl-ai-connector-access-control' ) . '</p>';
			} else {
				echo '<p><strong>' . esc_html__( 'Emergency stop is on. This plugin is not on the exception list, so its AI Client calls are blocked.', 'handl-ai-connector-access-control' ) . '</strong></p>';
			}
		}

		$plugin_chip = isset( $eff['plugin_verdict']['chip'] ) ? (string) $eff['plugin_verdict']['chip'] : '';
		$configured_plugin = isset( $eff['plugin_rule'] ) ? (string) $eff['plugin_rule'] : 'default';
		echo '<p><strong>' . esc_html__( 'Plugin rule result:', 'handl-ai-connector-access-control' ) . '</strong> ';
		echo esc_html( $plugin_chip );
		echo ' <span class="description">(';
		echo esc_html(
			sprintf(
				/* translators: %s: configured rule default|allow|deny */
				__( 'saved setting: %s', 'handl-ai-connector-access-control' ),
				$configured_plugin
			)
		);
		echo ')</span></p>';

		$profile_note = Rule_Notes::get( $policy, $plugin );
		if ( '' !== $profile_note ) {
			echo '<p><strong>' . esc_html__( 'Rule note:', 'handl-ai-connector-access-control' ) . '</strong> ';
			echo esc_html( $profile_note );
			echo '</p>';
		}

		echo '<table class="widefat striped" style="max-width:48em;"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'AI type', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Saved setting', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Result', 'handl-ai-connector-access-control' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( (array) ( $eff['families'] ?? array() ) as $fam ) {
			if ( ! is_array( $fam ) ) {
				continue;
			}
			$cfg = isset( $fam['configured'] ) ? (string) $fam['configured'] : 'inherit';
			$cfg_label = 'inherit' === $cfg
				? __( 'Follow plugin rule', 'handl-ai-connector-access-control' )
				: ( 'deny' === $cfg ? __( 'Deny', 'handl-ai-connector-access-control' ) : __( 'Allow', 'handl-ai-connector-access-control' ) );
			$chip = isset( $fam['verdict']['chip'] ) ? (string) $fam['verdict']['chip'] : '';
			echo '<tr>';
			echo '<td>' . esc_html( (string) ( $fam['label'] ?? '' ) ) . '</td>';
			echo '<td>' . esc_html( $cfg_label ) . '</td>';
			echo '<td>' . esc_html( $chip ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		// --- Usage ---
		echo '<h3>' . esc_html__( 'Usage', 'handl-ai-connector-access-control' ) . '</h3>';
		if ( $profile['logging_enabled'] ) {
			echo '<p>';
			echo esc_html(
				sprintf(
					/* translators: 1: call count, 2: estimated USD */
					__( '%1$s AI Client calls · Estimated spend: $%2$s', 'handl-ai-connector-access-control' ),
					number_format_i18n( (int) $usage['calls'] ),
					number_format_i18n( (float) $usage['estimated_usd'], 2 )
				)
			);
			echo '</p>';
			if ( ! empty( $rate ) && ( null !== ( $rate['hour_limit'] ?? null ) || null !== ( $rate['day_limit'] ?? null ) ) ) {
				echo '<p>';
				echo esc_html__( 'Call caps:', 'handl-ai-connector-access-control' ) . ' ';
				$hour_l = $rate['hour_limit'] ?? null;
				$day_l  = $rate['day_limit'] ?? null;
				echo esc_html(
					sprintf(
						/* translators: 1: hour count, 2: hour limit or unlimited, 3: day count, 4: day limit or unlimited */
						__( 'This hour %1$s / %2$s · Today %3$s / %4$s', 'handl-ai-connector-access-control' ),
						number_format_i18n( (int) ( $rate['hour_count'] ?? 0 ) ),
						null === $hour_l ? __( 'unlimited', 'handl-ai-connector-access-control' ) : number_format_i18n( (int) $hour_l ),
						number_format_i18n( (int) ( $rate['day_count'] ?? 0 ) ),
						null === $day_l ? __( 'unlimited', 'handl-ai-connector-access-control' ) : number_format_i18n( (int) $day_l )
					)
				);
				if ( ! empty( $rate['warn_count'] ) || ! empty( $rate['capped_count'] ) ) {
					echo ' · ';
					echo esc_html(
						sprintf(
							/* translators: 1: soft-warn count, 2: hard-cap denial count */
							__( 'Saved Activity: %1$s warnings · %2$s calls blocked by a cap', 'handl-ai-connector-access-control' ),
							number_format_i18n( (int) ( $rate['warn_count'] ?? 0 ) ),
							number_format_i18n( (int) ( $rate['capped_count'] ?? 0 ) )
						)
					);
				}
				echo '</p>';
			}
			if ( ! empty( $usage['by_day'] ) ) {
				echo '<h4>' . esc_html__( 'By day', 'handl-ai-connector-access-control' ) . '</h4>';
				echo '<table class="widefat striped" style="max-width:36em;"><thead><tr>';
				echo '<th scope="col">' . esc_html__( 'Day', 'handl-ai-connector-access-control' ) . '</th>';
				echo '<th scope="col" class="column-num">' . esc_html__( 'Calls', 'handl-ai-connector-access-control' ) . '</th>';
				echo '<th scope="col" class="column-num">' . esc_html__( 'Estimated spend', 'handl-ai-connector-access-control' ) . '</th>';
				echo '</tr></thead><tbody>';
				foreach ( (array) $usage['by_day'] as $day_row ) {
					if ( ! is_array( $day_row ) ) {
						continue;
					}
					echo '<tr>';
					echo '<td>' . esc_html( (string) ( $day_row['day'] ?? '' ) ) . '</td>';
					echo '<td class="column-num">' . esc_html( number_format_i18n( (int) ( $day_row['calls'] ?? 0 ) ) ) . '</td>';
					echo '<td class="column-num">$' . esc_html( number_format_i18n( (float) ( $day_row['usd'] ?? 0 ), 2 ) ) . '</td>';
					echo '</tr>';
				}
				echo '</tbody></table>';
			}
			if ( ! empty( $usage['by_operation'] ) ) {
				echo '<h4>' . esc_html__( 'By operation', 'handl-ai-connector-access-control' ) . '</h4>';
				$this->render_profile_bucket_table( (array) $usage['by_operation'] );
			}
			if ( ! empty( $usage['by_model'] ) ) {
				echo '<h4>' . esc_html__( 'By model', 'handl-ai-connector-access-control' ) . '</h4>';
				$this->render_profile_bucket_table( (array) $usage['by_model'] );
			}
			if ( 0 === (int) $usage['calls'] && 0 === (int) $profile['row_count'] ) {
				echo '<p class="description">' . esc_html__( 'No activity is saved for this plugin within the current time limit.', 'handl-ai-connector-access-control' ) . '</p>';
			}
		}

		// --- Incidents ---
		echo '<h3>' . esc_html__( 'Incidents', 'handl-ai-connector-access-control' ) . '</h3>';
		if ( $profile['logging_enabled'] ) {
			echo '<p>';
			echo esc_html(
				sprintf(
					/* translators: 1: denial count, 2: shadow call count, 3: spend alert count */
					__( 'Blocked calls: %1$s · Direct connections outside the AI Client: %2$s · Estimated spend alerts: %3$s', 'handl-ai-connector-access-control' ),
					number_format_i18n( (int) $inc['denial_count'] ),
					number_format_i18n( (int) $inc['shadow_call_count'] ),
					number_format_i18n( (int) $inc['spend_alert_count'] )
				)
			);
			echo '</p>';
			if ( ! empty( $inc['denials'] ) ) {
				echo '<h4>' . esc_html__( 'Recent blocked calls', 'handl-ai-connector-access-control' ) . '</h4>';
				echo '<ul>';
				foreach ( (array) $inc['denials'] as $d ) {
					if ( ! is_array( $d ) ) {
						continue;
					}
					$ts = isset( $d['ts'] ) ? (int) $d['ts'] : 0;
					echo '<li><code>' . esc_html( $ts ? wp_date( 'Y-m-d H:i:s', $ts ) : '—' ) . '</code> ';
					echo esc_html( (string) ( $d['operation'] ?: '—' ) );
					if ( ! empty( $d['denial_reason'] ) ) {
						echo ' — ' . esc_html( $this->format_denial_reason_label( (string) $d['denial_reason'] ) );
					}
					echo '</li>';
				}
				echo '</ul>';
			}
			if ( ! empty( $inc['shadow'] ) ) {
				echo '<h4>' . esc_html__( 'Direct connections outside the AI Client', 'handl-ai-connector-access-control' ) . '</h4>';
				echo '<ul>';
				foreach ( (array) $inc['shadow'] as $s ) {
					if ( ! is_array( $s ) ) {
						continue;
					}
					$ts = isset( $s['ts'] ) ? (int) $s['ts'] : 0;
					echo '<li><code>' . esc_html( $ts ? wp_date( 'Y-m-d H:i:s', $ts ) : '—' ) . '</code> ';
					echo esc_html( (string) ( $s['host'] ?: '—' ) );
					$count = isset( $s['count'] ) ? (int) $s['count'] : 1;
					if ( $count > 1 ) {
						echo ' · ' . esc_html(
							sprintf(
								/* translators: %d: call count */
								_n( '%d call', '%d calls', $count, 'handl-ai-connector-access-control' ),
								$count
							)
						);
					}
					echo '</li>';
				}
				echo '</ul>';
			}
			if ( ! empty( $inc['spend_alerts'] ) ) {
				echo '<h4>' . esc_html__( 'Estimated spend alerts', 'handl-ai-connector-access-control' ) . '</h4>';
				echo '<ul>';
				foreach ( (array) $inc['spend_alerts'] as $a ) {
					if ( ! is_array( $a ) ) {
						continue;
					}
					$ts = isset( $a['ts'] ) ? (int) $a['ts'] : 0;
					echo '<li><code>' . esc_html( $ts ? wp_date( 'Y-m-d H:i:s', $ts ) : '—' ) . '</code> ';
					echo esc_html(
						sprintf(
							/* translators: 1: threshold USD, 2: estimate USD */
							__( 'Alert threshold: $%1$s · Estimated spend: $%2$s', 'handl-ai-connector-access-control' ),
							number_format_i18n( (float) ( $a['threshold'] ?? 0 ), 2 ),
							number_format_i18n( (float) ( $a['est_usd'] ?? 0 ), 2 )
						)
					);
					echo '</li>';
				}
				echo '</ul>';
			}
		}

		// --- Actions (links / existing export surface only) ---
		// Activity uses a GET form (not <a class="button">): on the profile screen the
		// Activity nav-tab is already marked active, and an identical-looking href can
		// no-op in some browsers/automation. Submit always leaves profile → filtered Activity.
		echo '<h3>' . esc_html__( 'Actions', 'handl-ai-connector-access-control' ) . '</h3>';
		echo '<p class="handl-aicac-profile-actions">';
		echo '<a class="button button-secondary" href="' . esc_url( (string) $profile['actions']['rules_url'] ) . '">' . esc_html__( 'Edit rules for this plugin', 'handl-ai-connector-access-control' ) . '</a> ';

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" style="display:inline;">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SCREEN_SLUGS['activity'] ) . '" />';
		echo '<input type="hidden" name="handl_aicac_log_plugin" value="' . esc_attr( $plugin ) . '" />';
		echo '<button type="submit" class="button button-secondary">' . esc_html__( 'View this plugin in Activity', 'handl-ai-connector-access-control' ) . '</button>';
		echo '</form> ';

		echo '<form method="post" style="display:inline;">';
		wp_nonce_field( 'handl_aicac_export_log', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="export_log" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="activity" />';
		echo '<input type="hidden" name="handl_aicac_log_plugin" value="' . esc_attr( $plugin ) . '" />';
		echo '<button type="submit" class="button">' . esc_html__( 'Download this plugin’s activity as CSV', 'handl-ai-connector-access-control' ) . '</button>';
		echo '</form>';
		echo '</p>';
		echo '<p class="description">' . esc_html__( 'The CSV uses the same Activity export. Rules can only be changed on the Rules tab.', 'handl-ai-connector-access-control' ) . '</p>';

		echo '</div>';
	}

	/**
	 * @param list<array{key?:string,calls?:int,usd?:float}> $rows
	 */
	private function render_profile_bucket_table( array $rows ): void {
		echo '<table class="widefat striped" style="max-width:40em;"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Name', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col" class="column-num">' . esc_html__( 'Calls', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col" class="column-num">' . esc_html__( 'Estimated spend', 'handl-ai-connector-access-control' ) . '</th>';
		echo '</tr></thead><tbody>';
		$shown = 0;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || $shown >= 15 ) {
				break;
			}
			++$shown;
			$key = isset( $row['key'] ) ? (string) $row['key'] : '';
			if ( Analytics::UNKNOWN_KEY === $key ) {
				$key = __( 'Unknown', 'handl-ai-connector-access-control' );
			}
			echo '<tr>';
			echo '<td><code>' . esc_html( $key ) . '</code></td>';
			echo '<td class="column-num">' . esc_html( number_format_i18n( (int) ( $row['calls'] ?? 0 ) ) ) . '</td>';
			echo '<td class="column-num">$' . esc_html( number_format_i18n( (float) ( $row['usd'] ?? 0 ), 2 ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * F5 Dashboard — answers: Am I safe? What's spending? Block that one.
	 *
	 * @param array<int,mixed> $log
	 * @param array<string,mixed> $policy
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_dashboard_tab( array $log, array $policy, array $plugins ): void {
		$coverage = $this->compute_coverage_buckets( $log, $policy );
		$pin      = Model_Force::pin_hold_stats( $log );
		$unforced = Model_Force::count_unforced_unattributed( $log );
		$has_pins = Model_Force::has_any_force_rules( $policy );

		// Spend over retained log (AI Client rows with tokens only; direct_http has none).
		$est_total   = 0.0;
		$est_any     = false;
		$deny_n      = 0;
		$plugin_spend = array();
		foreach ( $log as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$is_direct = isset( $row['channel'] ) && 'direct_http' === (string) $row['channel'];
			if ( ! $is_direct && 'deny' === (string) ( $row['decision'] ?? '' ) ) {
				++$deny_n;
			}
			if ( $is_direct ) {
				continue;
			}
			$in  = array_key_exists( 'input_tokens', $row ) ? (int) $row['input_tokens'] : null;
			$out = array_key_exists( 'output_tokens', $row ) ? (int) $row['output_tokens'] : null;
			$rates = Cost::rates_from_policy( $policy, isset( $row['provider'] ) ? (string) $row['provider'] : null );
			$usd   = Cost::estimate_usd( $in, $out, $rates );
			if ( null === $usd ) {
				continue;
			}
			$est_any    = true;
			$est_total += $usd;
			$p          = isset( $row['plugin'] ) ? (string) $row['plugin'] : '';
			if ( '' === $p ) {
				$p = '__unknown__';
			}
			if ( ! isset( $plugin_spend[ $p ] ) ) {
				$plugin_spend[ $p ] = array( 'usd' => 0.0, 'calls' => 0 );
			}
			$plugin_spend[ $p ]['usd']   += $usd;
			$plugin_spend[ $p ]['calls'] += 1;
		}
		uasort(
			$plugin_spend,
			static function ( $a, $b ) {
				return $b['usd'] <=> $a['usd'];
			}
		);

		// Top attributed offenders for block-that-one (AI Client only; calls by plugin).
		$offenders = array();
		foreach ( $log as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( isset( $row['channel'] ) && 'direct_http' === (string) $row['channel'] ) {
				continue;
			}
			$p = isset( $row['plugin'] ) ? (string) $row['plugin'] : '';
			if ( '' === $p ) {
				continue;
			}
			if ( ! isset( $offenders[ $p ] ) ) {
				$offenders[ $p ] = 0;
			}
			++$offenders[ $p ];
		}
		arsort( $offenders );

		// Shadow top callers (observe only — not governable here).
		$shadow_top = array();
		foreach ( $log as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( ! isset( $row['channel'] ) || 'direct_http' !== (string) $row['channel'] ) {
				continue;
			}
			$p = isset( $row['plugin'] ) ? (string) $row['plugin'] : '';
			$c = isset( $row['count'] ) ? max( 1, (int) $row['count'] ) : 1;
			$key = '' !== $p ? $p : ( '__host__:' . (string) ( $row['host'] ?? '' ) );
			if ( ! isset( $shadow_top[ $key ] ) ) {
				$shadow_top[ $key ] = array(
					'calls'  => 0,
					'plugin' => $p,
					'host'   => (string) ( $row['host'] ?? '' ),
				);
			}
			$shadow_top[ $key ]['calls'] += $c;
		}
		uasort(
			$shadow_top,
			static function ( $a, $b ) {
				return $b['calls'] <=> $a['calls'];
			}
		);

		echo '<div class="handl-aicac-tab-panel handl-aicac-dashboard">';

		// AICAC-ONBOARD: first-run wizard + review reminder (Dashboard only).
		$this->render_onboarding_dashboard_section( $policy );
		// AICAC-PANIC-FREEZE (#267): one-click deny-all with countdown restore.
		$this->render_freeze_controls( 'dashboard' );
		// AICAC-SEATBELT (#487): opt-in auto deny-all during WordPress updates.
		if ( class_exists( Seatbelt::class, false ) ) {
			Seatbelt::render_panel( 'dashboard' );
		}
		// AICAC-CHECKLIST (#190): post-wizard getting-started panel.
		$this->render_getting_started_checklist( $policy, $log );

		// --- Coverage tile (Δ1 + Δ5) ---
		echo '<div class="postbox handl-aicac-tile handl-aicac-tile--coverage">';
		echo '<div class="postbox-header"><h2 class="hndle">' . esc_html__( 'AI coverage', 'handl-ai-connector-access-control' ) . '</h2></div>';
		echo '<div class="inside">';
		if ( $coverage['D'] > 0 ) {
			// Q4 defaulted headline — one string, changeable at haktan F5 review.
			echo '<p class="handl-aicac-coverage-headline"><strong>';
			echo esc_html__( 'Some known AI activity is outside the AI Client and cannot be controlled by these rules', 'handl-ai-connector-access-control' );
			echo '</strong></p>';
		} elseif ( $coverage['M'] > 0 ) {
			echo '<p class="handl-aicac-coverage-headline"><strong>';
			echo esc_html__( 'All known AI activity in this log is using the AI Client', 'handl-ai-connector-access-control' );
			echo '</strong></p>';
		} else {
			echo '<p class="handl-aicac-coverage-headline"><strong>';
			echo esc_html__( 'No AI activity in the log yet', 'handl-ai-connector-access-control' );
			echo '</strong></p>';
		}

		echo '<p class="description handl-aicac-coverage-window">';
		echo esc_html(
			sprintf(
				/* translators: 1: log_limit (row slots), 2: human span or em dash */
				__( 'Last %1$s log entries, covering %2$s', 'handl-ai-connector-access-control' ),
				number_format_i18n( $coverage['log_limit'] ),
				$coverage['span_label']
			)
		);
		echo '</p>';

		echo '<p class="handl-aicac-coverage-buckets">';
		echo '<strong>' . esc_html__( 'Known AI activity:', 'handl-ai-connector-access-control' ) . '</strong> ';
		echo esc_html(
			sprintf(
				/* translators: %s: formatted call count M */
				__( '%s calls', 'handl-ai-connector-access-control' ),
				number_format_i18n( $coverage['M'] )
			)
		);
		echo '<br />';
		echo esc_html(
			sprintf(
				/* translators: 1: N through AI Client, 2: A attributed, 3: U unattributed */
				__( 'Through the AI Client: %1$s (identified: %2$s; unknown: %3$s)', 'handl-ai-connector-access-control' ),
				number_format_i18n( $coverage['N'] ),
				number_format_i18n( $coverage['A'] ),
				number_format_i18n( $coverage['U'] )
			)
		);
		echo '<br />';
		echo esc_html(
			sprintf(
				/* translators: %s: D outside AI Client call count */
				__( 'Outside the AI Client: %s (observed, not controlled)', 'handl-ai-connector-access-control' ),
				number_format_i18n( $coverage['D'] )
			)
		);
		echo '</p>';
		// Calls (M) can exceed log_limit entries when direct_http rows collapse multiple HTTP calls.
		echo '<p class="description">' . esc_html__( 'One log entry can represent many calls from the same plugin.', 'handl-ai-connector-access-control' ) . '</p>';

		if ( $coverage['saturated'] ) {
			echo '<div class="notice notice-warning inline"><p>';
			echo esc_html(
				sprintf(
					/* translators: %d: log_limit (row slots) */
					__( 'The log reached its %d-entry limit, so older entries were removed. Increase the limit under Activity settings to keep more history.', 'handl-ai-connector-access-control' ),
					$coverage['log_limit']
				)
			);
			echo '</p></div>';
		}

		echo '<p class="description">';
		echo esc_html__( 'Not counted: calls stopped before this plugin runs, direct cURL requests, and external workers that do not use WordPress HTTP or the AI Client.', 'handl-ai-connector-access-control' );
		echo '</p>';
		echo '</div></div>';

		// #248: one compact Needs attention section. Each line already escapes
		// its own output; buffering only tells us whether anything is pending.
		// Alert-delivery failures shown in the Alert delivery tile must block
		// the healthy all-clear — same consecutive-failure threshold.
		ob_start();
		// AICAC-NEWPLUGIN: plugins awaiting first AI access decision.
		$this->render_new_plugin_dashboard_line( $policy, $plugins );
		// AICAC-REVIEW-DUE: stale / orphaned explicit rules.
		$this->render_review_due_dashboard_line( $policy, $plugins );
		// AICAC-RULE-TEST: open failures after an override.
		$this->render_policy_checks_dashboard_line( $plugins );
		// AICAC-DRIFT: recent provider/model change alerts.
		$this->render_drift_dashboard_line( $plugins );
		// AICAC-BUDGET-C: over estimated-budget banner.
		$this->render_budget_dashboard_banner( $policy, $plugins );
		$this->render_rate_cap_dashboard_banner( $policy );
		// AICAC-ALERT-HEALTH: actionable delivery failures (tile parity).
		$this->render_alert_delivery_dashboard_line( $policy );
		$attention = (string) ob_get_clean();

		$this->section_open( __( 'Needs attention', 'handl-ai-connector-access-control' ), '', 'handl-aicac-needs-attention' );
		if ( '' === trim( $attention ) ) {
			echo '<p class="handl-aicac-needs-attention__healthy">' . esc_html__( 'Nothing needs your attention. AI access controls are operating normally.', 'handl-ai-connector-access-control' ) . '</p>';
		} else {
			echo $attention; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buffered from renderers that escape their own output.
		}
		$this->section_close();

		// Secondary tiles: 2-col on wide viewports (CSS); coverage stays full-width above.
		echo '<div class="handl-aicac-dashboard-grid">';

		// --- Safety / control ---
		echo '<div class="postbox handl-aicac-tile handl-aicac-tile--safety">';
		echo '<div class="postbox-header"><h2 class="hndle">' . esc_html__( 'Safety and control', 'handl-ai-connector-access-control' ) . '</h2></div>';
		echo '<div class="inside">';
		$default = ( $policy['default'] ?? 'allow' ) === 'deny' ? __( 'Deny', 'handl-ai-connector-access-control' ) : __( 'Allow', 'handl-ai-connector-access-control' );
		$learn   = ! empty( $policy['audit_only'] )
			? __( 'Learn mode on (observing only; no blocking or model routing)', 'handl-ai-connector-access-control' )
			: __( 'Learn mode off (rules enforced)', 'handl-ai-connector-access-control' );
		echo '<p><strong>' . esc_html__( 'Default:', 'handl-ai-connector-access-control' ) . '</strong> ' . esc_html( $default );
		echo ' · <strong>' . esc_html( $learn ) . '</strong></p>';
		if ( ! empty( $policy['kill_switch'] ) ) {
			echo '<p class="handl-aicac-danger"><strong>' . esc_html__( 'Emergency stop is on.', 'handl-ai-connector-access-control' ) . '</strong></p>';
		}
		$qh_line = Quiet_Hours::active_banner_text( $policy );
		if ( null !== $qh_line ) {
			echo '<p><strong>' . esc_html( $qh_line ) . '</strong></p>';
		} else {
			$qh_windows = Quiet_Hours::sanitize_windows( $policy['quiet_hours'] ?? array() );
			if ( ! empty( $qh_windows ) ) {
				echo '<p class="description">' . esc_html__( 'Quiet hours are set, but none are active now.', 'handl-ai-connector-access-control' ) . '</p>';
			}
		}
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %d: deny count in retained log */
				_n( '%d blocked call in this log window.', '%d blocked calls in this log window.', $deny_n, 'handl-ai-connector-access-control' ),
				$deny_n
			)
		) . '</p>';
		echo '</div></div>';

		// --- Alert delivery health (AICAC-ALERT-HEALTH) ---
		$email_to     = Alerts::resolve_email( $policy );
		$webhook_url  = Alerts::resolve_webhook( $policy );
		$show_email   = '' !== $email_to;
		$show_webhook = '' !== $webhook_url;
		if ( $show_email || $show_webhook ) {
			$health = Alert_Health::get_state();
			echo '<div class="postbox handl-aicac-tile handl-aicac-tile--alert-health">';
			echo '<div class="postbox-header"><h2 class="hndle">' . esc_html__( 'Alert delivery', 'handl-ai-connector-access-control' ) . '</h2></div>';
			echo '<div class="inside">';
			echo '<p class="description">' . esc_html__( 'Shows whether recent email sends were accepted and whether webhook requests succeeded. Send a test using your saved settings.', 'handl-ai-connector-access-control' ) . '</p>';
			if ( $show_email ) {
				$email_row = $health[ Alert_Health::CHANNEL_EMAIL ];
				$line      = Alert_Health::format_status_line( Alert_Health::CHANNEL_EMAIL, $email_row );
				$failing   = (int) $email_row['consecutive_failures'] >= Alert_Health::FAILURE_THRESHOLD;
				echo $failing ? '<p class="handl-aicac-danger">' : '<p>';
				echo esc_html( $line );
				echo '</p>';
				echo '<form method="post" style="margin:0 0 1em;">';
				wp_nonce_field( 'handl_aicac_send_test_email', 'handl_aicac_nonce' );
				echo '<input type="hidden" name="handl_aicac_action" value="send_test_email" />';
				echo '<input type="hidden" name="handl_aicac_test_email_channel" value="denial_alert" />';
				echo '<input type="hidden" name="handl_aicac_tab" value="dashboard" />';
				submit_button( __( 'Send test email', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false );
				echo '</form>';
			}
			if ( $show_webhook ) {
				$hook_row = $health[ Alert_Health::CHANNEL_WEBHOOK ];
				$line     = Alert_Health::format_status_line( Alert_Health::CHANNEL_WEBHOOK, $hook_row );
				$failing  = (int) $hook_row['consecutive_failures'] >= Alert_Health::FAILURE_THRESHOLD;
				echo $failing ? '<p class="handl-aicac-danger">' : '<p>';
				echo esc_html( $line );
				echo '</p>';
				echo '<form method="post" style="margin:0;">';
				wp_nonce_field( 'handl_aicac_send_test_webhook', 'handl_aicac_nonce' );
				echo '<input type="hidden" name="handl_aicac_action" value="send_test_webhook" />';
				echo '<input type="hidden" name="handl_aicac_tab" value="dashboard" />';
				submit_button( __( 'Send test webhook', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false );
				echo '</form>';
			}
			echo '</div></div>';
		}

		// --- Spend ---
		$receipt = Cost_Receipt::compute( $log, $policy, $plugins );
		echo '<div class="postbox handl-aicac-tile handl-aicac-tile--spend">';
		echo '<div class="postbox-header"><h2 class="hndle">' . esc_html__( 'Estimated spend', 'handl-ai-connector-access-control' ) . '</h2></div>';
		echo '<div class="inside">';
		$receipt_total   = (float) ( $receipt['totals']['current'] ?? 0 );
		$receipt_plugins = (int) ( $receipt['totals']['current_plugins'] ?? 0 );
		$receipt_top     = $receipt['top_current'] ?? null;
		if ( $receipt_plugins > 0 || $receipt_total > 0 ) {
			echo '<p class="handl-aicac-spend-receipt"><strong>';
			echo esc_html(
				sprintf(
					/* translators: 1: estimated USD this month, 2: plugin count with known rates */
					__( 'Estimated AI spend this month: ~%1$s across %2$s plugins', 'handl-ai-connector-access-control' ),
					Cost::format_usd( $receipt_total ),
					number_format_i18n( max( 1, $receipt_plugins ) )
				)
			);
			echo '</strong>';
			if ( is_array( $receipt_top ) && isset( $receipt_top['label'], $receipt_top['usd'] ) ) {
				echo ' <span class="description">';
				echo esc_html(
					sprintf(
						/* translators: 1: plugin name, 2: estimated USD */
						__( 'Top spender: %1$s (~%2$s est.).', 'handl-ai-connector-access-control' ),
						(string) $receipt_top['label'],
						Cost::format_usd( (float) $receipt_top['usd'] )
					)
				);
				echo '</span>';
			}
			echo '</p>';
			echo '<p class="description">' . esc_html__( 'Based on saved Activity. Calls without token counts or rates are excluded.', 'handl-ai-connector-access-control' ) . '</p>';
		}
		if ( $est_any ) {
			echo '<p class="handl-aicac-spend-total"><strong>$' . esc_html( number_format_i18n( $est_total, 2 ) ) . '</strong> ';
			$rate_label = Cost::using_default_rates( $policy )
				? __( 'estimate across the saved log using default rates', 'handl-ai-connector-access-control' )
				: __( 'estimate across the saved log using custom rates', 'handl-ai-connector-access-control' );
			echo '<span class="description">' . esc_html( $rate_label ) . '</span></p>';

			$forecast = Spend_Forecast::compute( $log, $policy );
			if ( null !== $forecast ) {
				echo '<p class="handl-aicac-spend-forecast"><strong>';
				echo esc_html(
					sprintf(
						/* translators: %s: projected month-end USD amount */
						__( 'Estimated month-end: $%s', 'handl-ai-connector-access-control' ),
						number_format_i18n( (float) $forecast['projected_site'], 2 )
					)
				);
				echo '</strong> <span class="description">';
				echo esc_html(
					sprintf(
						/* translators: 1: days elapsed this month, 2: days in month, 3: month-to-date USD */
						__( 'Based on $%3$s so far across %1$d of %2$d days. Estimate only, not a bill.', 'handl-ai-connector-access-control' ),
						(int) $forecast['days_elapsed'],
						(int) $forecast['days_in_month'],
						number_format_i18n( (float) $forecast['mtd_site'], 2 )
					)
				);
				echo '</span></p>';
			}

			echo '<table class="widefat striped handl-aicac-tile-table"><thead><tr>';
			echo '<th scope="col">' . esc_html__( 'Plugin', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col" class="column-num">' . esc_html__( 'Estimated $', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col" class="column-num">' . esc_html__( 'Calls', 'handl-ai-connector-access-control' ) . '</th>';
			echo '</tr></thead><tbody>';
			$i = 0;
			foreach ( $plugin_spend as $p => $row ) {
				if ( $i >= 8 ) {
					break;
				}
				++$i;
				$label = '__unknown__' === $p
					? __( 'unknown', 'handl-ai-connector-access-control' )
					: ( isset( $plugins[ $p ]['Name'] ) ? (string) $plugins[ $p ]['Name'] : $p );
				$profile_url = ( '__unknown__' !== $p ) ? Plugin_Profile::profile_url( (string) $p ) : '';
				echo '<tr><td>';
				if ( '' !== $profile_url ) {
					echo '<a href="' . esc_url( $profile_url ) . '">' . esc_html( $label ) . '</a>';
				} else {
					echo esc_html( $label );
				}
				echo '</td>';
				echo '<td class="column-num">$' . esc_html( number_format_i18n( $row['usd'], 2 ) ) . '</td>';
				echo '<td class="column-num">' . esc_html( number_format_i18n( $row['calls'] ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		} elseif ( $receipt_plugins < 1 && $receipt_total <= 0 ) {
			echo '<p class="description">' . esc_html__( 'No estimates yet. Token counts are required.', 'handl-ai-connector-access-control' ) . '</p>';
		}
		echo '</div></div>';

		// --- Pin-hold (Δ2): quiet when no force rules ---
		if ( $has_pins ) {
			echo '<div class="postbox handl-aicac-tile handl-aicac-tile--pins">';
			echo '<div class="postbox-header"><h2 class="hndle">' . esc_html__( 'Did model routes work?', 'handl-ai-connector-access-control' ) . '</h2></div>';
			echo '<div class="inside">';
			echo '<p><strong>';
			echo esc_html(
				sprintf(
					/* translators: 1: X held, 2: Y attempted */
					__( 'Model routes matched %1$s of %2$s attempts', 'handl-ai-connector-access-control' ),
					number_format_i18n( $pin['held'] ),
					number_format_i18n( $pin['attempted'] )
				)
			);
			echo '</strong></p>';
			if ( $unforced > 0 ) {
				echo '<p>';
				echo esc_html(
					sprintf(
						/* translators: %d: unattributed never-evaluated count */
						_n(
							'%d call had no detected plugin, so its model route was not checked.',
							'%d calls had no detected plugin, so their model routes were not checked.',
							$unforced,
							'handl-ai-connector-access-control'
						),
						$unforced
					)
				);
				echo '</p>';
			}
			if ( ! empty( $pin['by_skip'] ) ) {
				echo '<ul class="ul-disc">';
				foreach ( $pin['by_skip'] as $reason => $n ) {
					echo '<li><code>' . esc_html( $reason ) . '</code>: ' . esc_html( number_format_i18n( $n ) ) . '</li>';
				}
				echo '</ul>';
			}
			echo '</div></div>';
		}

		// --- Block that one ---
		echo '<div class="postbox handl-aicac-tile handl-aicac-tile--block">';
		echo '<div class="postbox-header"><h2 class="hndle">' . esc_html__( 'Block a plugin', 'handl-ai-connector-access-control' ) . '</h2></div>';
		echo '<div class="inside">';
		echo '<p class="description">' . esc_html__( 'These are the top AI Client callers that the plugin could identify in this log. Block one with a click. You can undo the change from the success notice.', 'handl-ai-connector-access-control' ) . '</p>';
		if ( empty( $offenders ) ) {
			echo '<p class="description">' . esc_html__( 'No identified AI Client callers in this log yet.', 'handl-ai-connector-access-control' ) . '</p>';
		} else {
			echo '<table class="widefat striped handl-aicac-tile-table"><thead><tr>';
			echo '<th scope="col">' . esc_html__( 'Plugin', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col" class="column-num">' . esc_html__( 'Calls', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Rule', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Actions', 'handl-ai-connector-access-control' ) . '</th>';
			echo '</tr></thead><tbody>';
			$i = 0;
			foreach ( $offenders as $p => $calls ) {
				if ( $i >= 10 ) {
					break;
				}
				++$i;
				$label    = isset( $plugins[ $p ]['Name'] ) ? (string) $plugins[ $p ]['Name'] : $p;
				$explicit = isset( $policy['plugins'][ $p ] ) ? (string) $policy['plugins'][ $p ] : '';
				echo '<tr>';
				echo '<td><strong>' . esc_html( $label ) . '</strong><br /><code>' . esc_html( $p ) . '</code></td>';
				echo '<td class="column-num">' . esc_html( number_format_i18n( $calls ) ) . '</td>';
				echo '<td>' . esc_html( $this->format_explicit_rule_label( $explicit ) ) . '</td>';
				echo '<td class="handl-aicac-quick-actions">';
				// Single-click deny (board Q3); return to dashboard with undo notice.
				echo '<form method="post" class="handl-aicac-quick-rule-form">';
				wp_nonce_field( 'handl_aicac_quick_rule', 'handl_aicac_nonce' );
				echo '<input type="hidden" name="handl_aicac_action" value="quick_rule" />';
				echo '<input type="hidden" name="handl_aicac_quick_plugin" value="' . esc_attr( $p ) . '" />';
				echo '<input type="hidden" name="handl_aicac_quick_rule" value="deny" />';
				echo '<input type="hidden" name="handl_aicac_return_tab" value="dashboard" />';
				submit_button( __( 'Block', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false, array( 'class' => 'button button-small button-link-delete' ) );
				echo '</form>';
				$this->render_graduate_plugin_action( $p, $policy, $plugins );
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}

		// Shadow rows: explicit not-governable state (F5 item 5 / standing rule).
		if ( ! empty( $shadow_top ) ) {
			echo '<h3 style="margin-top:1.25em;">' . esc_html__( 'Outside AI Client (observe only)', 'handl-ai-connector-access-control' ) . '</h3>';
			echo '<p class="description">' . esc_html__( 'These calls bypass the AI Client, so Allow and Deny rules cannot control them.', 'handl-ai-connector-access-control' ) . '</p>';
			echo '<table class="widefat striped handl-aicac-tile-table"><thead><tr>';
			echo '<th scope="col">' . esc_html__( 'Caller', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col" class="column-num">' . esc_html__( 'Calls', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Actions', 'handl-ai-connector-access-control' ) . '</th>';
			echo '</tr></thead><tbody>';
			$i = 0;
			foreach ( $shadow_top as $row ) {
				if ( $i >= 8 ) {
					break;
				}
				++$i;
				$p     = (string) ( $row['plugin'] ?? '' );
				$label = '' !== $p && isset( $plugins[ $p ]['Name'] )
					? (string) $plugins[ $p ]['Name']
					: ( '' !== $p ? $p : (string) ( $row['host'] ?? __( 'unknown', 'handl-ai-connector-access-control' ) ) );
				echo '<tr>';
				echo '<td><strong>' . esc_html( $label ) . '</strong>';
				if ( '' !== (string) ( $row['host'] ?? '' ) ) {
					echo '<br /><code>' . esc_html( (string) $row['host'] ) . '</code>';
				}
				echo '</td>';
				echo '<td class="column-num">' . esc_html( number_format_i18n( (int) $row['calls'] ) ) . '</td>';
				echo '<td><span class="description handl-aicac-not-governable">';
				echo esc_html__( 'observed, not controlled by these rules', 'handl-ai-connector-access-control' );
				echo '</span></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div></div>';

		echo '</div>'; // .handl-aicac-dashboard-grid

		// #248: read-only diagnostics and long supporting lists stay collapsed.
		$this->disclosure_open( __( 'More diagnostics', 'handl-ai-connector-access-control' ), false, 'handl-aicac-more-diagnostics' );
		// AICAC-SNOOZE: active per-plugin alert mutes (one row per mute).
		$this->render_alert_snooze_dashboard_line( $plugins );
		// AICAC-KEYSCAN: embedded AI API keys in active plugins (masked only).
		$this->render_keyscan_dashboard_tile();
		// AICAC-SCORE (#189): advisory configuration completeness (not AI-channel coverage).
		$this->render_governance_coverage_card( $log, $policy, $plugins );
		// AICAC-11: name differentiators vs WordPress AI Connector Approvals.
		$this->render_beyond_connector_approvals_callout();
		$this->disclosure_close();

		echo '</div>'; // .handl-aicac-dashboard
	}

	/**
	 * Coverage buckets — delegates to Analytics so Dashboard and weekly email share one implementation.
	 *
	 * @param array<int,mixed>    $log
	 * @param array<string,mixed> $policy
	 * @return array{A:int,U:int,N:int,D:int,M:int,log_limit:int,saturated:bool,span_label:string,min_ts:int,max_ts:int}
	 */
	private function compute_coverage_buckets( array $log, array $policy ): array {
		return Analytics::coverage_from_log( $log, $policy );
	}

	/**
	 * @param array<int,mixed> $log
	 * @param array<string,mixed> $policy
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_insights_tab( array $log, array $policy, array $plugins ): void {
		$log_limit_policy = (int) ( $policy['log_limit'] ?? 200 );
		$stored_count     = count( $log );
		$aggregated       = Analytics::aggregate_from_log( $log, $plugins );
		$summary          = $aggregated['summary'];

		$dimension = 'plugin';
		if ( isset( $_REQUEST['handl_aicac_insights_dim'] ) ) {
			$dimension = sanitize_key( wp_unslash( (string) $_REQUEST['handl_aicac_insights_dim'] ) );
		}
		if ( ! isset( $aggregated['dimensions'][ $dimension ] ) ) {
			$dimension = 'plugin';
		}

		$metric = 'calls';
		if ( isset( $_REQUEST['handl_aicac_insights_metric'] ) ) {
			$metric = sanitize_key( wp_unslash( (string) $_REQUEST['handl_aicac_insights_metric'] ) );
		}
		if ( 'tokens' !== $metric ) {
			$metric = 'calls';
		}

		$rows = $aggregated['dimensions'][ $dimension ];
		$base_url = self::redirect_url( array(
				'page'            => 'handl-ai-connector-access-control',
				'handl_aicac_tab' => 'insights',
			) );

		echo '<div class="handl-aicac-tab-panel handl-aicac-insights-wrap">';

		echo '<div class="handl-aicac-insights-hero">';
		echo '<div class="handl-aicac-insights-hero__copy">';
		echo '<h2 class="handl-aicac-insights-title">' . esc_html__( 'Usage insights', 'handl-ai-connector-access-control' ) . '</h2>';
		echo '<p class="handl-aicac-insights-lead">';
		echo esc_html__( 'Totals and peaks from the saved log, grouped by plugin, provider, model, or operation.', 'handl-ai-connector-access-control' );
		echo '</p>';
		if ( 0 === $stored_count ) {
			echo '<p class="handl-aicac-insights-empty-note">';
			echo esc_html__( 'Not enough activity yet. Insights will appear after AI calls are recorded.', 'handl-ai-connector-access-control' );
			echo ' <a href="' . esc_url( self::screen_url( 'activity' ) ) . '">';
			echo esc_html__( 'Open Activity', 'handl-ai-connector-access-control' );
			echo '</a></p>';
		} else {
			printf(
				'<p class="handl-aicac-insights-meta">%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: stored entry count, 2: retention limit (entries), 3: retention mode phrase */
						__( 'Using %1$d of %2$d saved entries (%3$s).', 'handl-ai-connector-access-control' ),
						$stored_count,
						$log_limit_policy,
						$this->retention_mode_phrase( $policy )
					)
				)
			);
			// F6: one-line count only — not a second coverage %. Charts below are AI Client rows.
			// Sum of `count` on collapsed clusters (chatty-host collapse); missing count = 1.
			$direct_http_count = 0;
			foreach ( $log as $log_row ) {
				if ( is_array( $log_row ) && isset( $log_row['channel'] ) && 'direct_http' === (string) $log_row['channel'] ) {
					$cluster = isset( $log_row['count'] ) ? (int) $log_row['count'] : 1;
					$direct_http_count += $cluster > 0 ? $cluster : 1;
				}
			}
			if ( $direct_http_count > 0 ) {
				printf(
					'<p class="handl-aicac-insights-meta handl-aicac-insights-shadow">%s</p>',
					esc_html(
						sprintf(
							/* translators: %d: sum of direct_http row counts (HTTP calls) outside the AI Client */
							_n(
								'%d AI HTTP call was observed outside the AI Client and is not controlled by these rules.',
								'%d AI HTTP calls were observed outside the AI Client and are not controlled by these rules.',
								$direct_http_count,
								'handl-ai-connector-access-control'
							),
							$direct_http_count
						)
					)
				);
			}
		}
		echo '</div>';
		echo '</div>';

		if ( $stored_count > 0 ) {
			echo '<div class="handl-aicac-insights-summary" role="group" aria-label="' . esc_attr__( 'Overall totals', 'handl-ai-connector-access-control' ) . '">';
			$this->render_insights_stat_card(
				__( 'Total calls', 'handl-ai-connector-access-control' ),
				number_format_i18n( $summary['calls'] ),
				''
			);
			$this->render_insights_stat_card(
				__( 'Calls with token data', 'handl-ai-connector-access-control' ),
				number_format_i18n( $summary['calls_with_tokens'] ),
				$summary['calls'] > 0
					? sprintf(
						/* translators: %s: percentage */
						__( '%s%% of calls', 'handl-ai-connector-access-control' ),
						number_format_i18n( (int) round( 100 * $summary['calls_with_tokens'] / max( 1, $summary['calls'] ) ) )
					)
					: ''
			);
			$this->render_insights_stat_card(
				__( 'Total tokens (input + output)', 'handl-ai-connector-access-control' ),
				$this->format_insights_token_total( $summary['sum_input'], $summary['sum_output'] ),
				$summary['sum_total'] > 0
					? sprintf(
						/* translators: %s: formatted total token count */
						__( 'Reported total: %s', 'handl-ai-connector-access-control' ),
						number_format_i18n( $summary['sum_total'] )
					)
					: __( 'Filled after model responds', 'handl-ai-connector-access-control' )
			);
			$this->render_insights_stat_card(
				__( 'Largest single call', 'handl-ai-connector-access-control' ),
				$summary['max_total'] > 0 ? number_format_i18n( $summary['max_total'] ) : '—',
				$summary['max_total'] > 0
					? sprintf(
						/* translators: 1: input tokens, 2: output tokens */
						__( '%1$s input, %2$s output', 'handl-ai-connector-access-control' ),
						number_format_i18n( $summary['max_input'] ),
						number_format_i18n( $summary['max_output'] )
					)
					: ''
			);
			echo '</div>';
		}

		// AICAC-WHY-INSIGHTS (#322): why blocks happen, not only what was blocked.
		$this->render_insights_top_block_reasons( $log );

		$forecast = Spend_Forecast::compute( $log, $policy );
		$daily_trends = Daily_Trends::compute( $log, $policy, $plugins );

		$dimensions = array(
			'plugin'    => __( 'Plugins', 'handl-ai-connector-access-control' ),
			'provider'  => __( 'Providers', 'handl-ai-connector-access-control' ),
			'model'     => __( 'Models', 'handl-ai-connector-access-control' ),
			'operation' => __( 'Operations', 'handl-ai-connector-access-control' ),
		);

		$this->render_insights_toolbar( $dimensions, $dimension, $metric, $base_url );

		if ( empty( $rows ) ) {
			$this->render_empty_state( __( 'Not enough activity yet. Insights will appear after AI calls are recorded.', 'handl-ai-connector-access-control' ) );
		} else {
			$chart_max = 0;
			foreach ( $rows as $row ) {
				$chart_max = max( $chart_max, $this->insights_row_metric_value( $row, $metric ) );
			}

			echo '<div class="handl-aicac-insights-panel">';
			echo '<table class="widefat handl-aicac-insights-table">';
			echo '<thead><tr>';
			echo '<th scope="col" class="column-rank">' . esc_html__( '#', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col" class="column-label">' . esc_html( $dimensions[ $dimension ] ) . '</th>';
			echo '<th scope="col" class="column-chart">' . esc_html__( 'Share', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col" class="column-num">' . esc_html__( 'Calls', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col" class="column-num">' . esc_html__( 'Total tokens', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col" class="column-num">' . esc_html__( 'Largest call', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col" class="column-num">' . esc_html__( 'Largest input', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col" class="column-num">' . esc_html__( 'Largest output', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col" class="column-time">' . esc_html__( 'Last seen', 'handl-ai-connector-access-control' ) . '</th>';
			echo '</tr></thead><tbody>';

			$rank = 0;
			foreach ( $rows as $row ) {
				++$rank;
				$this->render_insights_table_row( $row, $rank, $dimension, $metric, $chart_max, $daily_trends );
			}

			echo '</tbody></table>';
			echo '</div>';
		}

		// #248: long month-end tables and trend charts are secondary
		// disclosures. They open when they hold useful data.
		if ( null !== $forecast && ! empty( $forecast['plugins'] ) ) {
			$this->disclosure_open( __( 'Estimated month-end by plugin', 'handl-ai-connector-access-control' ), true, 'handl-aicac-insights-forecast' );
			echo '<div class="handl-aicac-insights-forecast">';
			echo '<p class="description">' . esc_html__( 'Projected from this month’s estimated spend so far. Estimate only, not a bill.', 'handl-ai-connector-access-control' ) . '</p>';
			echo '<table class="widefat striped"><thead><tr>';
			echo '<th scope="col">' . esc_html__( 'Plugin', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col" class="column-num">' . esc_html__( 'Estimated so far this month', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col" class="column-num">' . esc_html__( 'Estimated month-end', 'handl-ai-connector-access-control' ) . '</th>';
			echo '</tr></thead><tbody>';
			$i = 0;
			foreach ( $forecast['plugins'] as $basename => $row ) {
				if ( $i >= 12 ) {
					break;
				}
				++$i;
				$label = Analytics::UNKNOWN_KEY === $basename
					? __( '(unknown plugin)', 'handl-ai-connector-access-control' )
					: ( isset( $plugins[ $basename ]['Name'] ) ? (string) $plugins[ $basename ]['Name'] : (string) $basename );
				echo '<tr><td>' . esc_html( $label ) . '</td>';
				echo '<td class="column-num">$' . esc_html( number_format_i18n( (float) $row['mtd'], 2 ) ) . '</td>';
				echo '<td class="column-num">$' . esc_html( number_format_i18n( (float) $row['projected'], 2 ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
			$this->disclosure_close();
		}

		$this->render_insights_daily_trends( $daily_trends );
		$this->render_insights_trends( $log, $policy, $plugins );
		$this->render_insights_provider_map( $log, $policy, $plugins );
		$this->render_insights_cost_receipt( $log, $policy, $plugins );

		echo '</div>';
	}

	/**
	 * AICAC-WHY-INSIGHTS (#322): Top block reasons card on Insights.
	 *
	 * @param array<int,mixed> $log
	 */
	private function render_insights_top_block_reasons( array $log ): void {
		$rows  = Why::aggregate_deny_reasons( $log );
		$total = 0;
		foreach ( $rows as $row ) {
			$total += (int) $row['count'];
		}

		echo '<div class="handl-aicac-insights-top-reasons" style="margin:1.5em 0;">';
		echo '<h3>' . esc_html__( 'Top block reasons', 'handl-ai-connector-access-control' ) . '</h3>';
		echo '<p class="description">';
		echo esc_html__( 'Why calls were blocked in the saved log. Counts use the same explanations as the Activity filter.', 'handl-ai-connector-access-control' );
		echo '</p>';

		if ( empty( $rows ) || $total < 1 ) {
			$this->render_empty_state( __( 'No blocked calls in the saved log yet.', 'handl-ai-connector-access-control' ) );
			echo '</div>';
			return;
		}

		echo '<table class="widefat striped handl-aicac-insights-top-reasons-table">';
		echo '<thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Reason', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col" class="column-num">' . esc_html__( 'Blocked', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col" class="column-num">' . esc_html__( 'Share', 'handl-ai-connector-access-control' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$bucket = (string) $row['bucket'];
			$label  = (string) $row['label'];
			$count  = (int) $row['count'];
			$pct    = (int) round( 100 * $count / max( 1, $total ) );
			$url    = Why::activity_url_for_source( $bucket );

			echo '<tr><td>';
			echo '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
			echo '</td>';
			echo '<td class="column-num">' . esc_html( number_format_i18n( $count ) ) . '</td>';
			echo '<td class="column-num">';
			echo esc_html(
				sprintf(
					/* translators: %s: percentage of blocked calls */
					__( '%s%%', 'handl-ai-connector-access-control' ),
					number_format_i18n( $pct )
				)
			);
			echo '</td></tr>';
		}

		echo '</tbody></table>';
		echo '</div>';
	}

	/**
	 * One dimension/metric toolbar above the primary ranking panel.
	 *
	 * @param array<string,string> $dimensions
	 */
	private function render_insights_toolbar( array $dimensions, string $dimension, string $metric, string $base_url ): void {
		echo '<div class="handl-aicac-insights-toolbar">';
		echo '<nav class="handl-aicac-insights-pills" aria-label="' . esc_attr__( 'Group by', 'handl-ai-connector-access-control' ) . '">';
		foreach ( $dimensions as $dim_key => $dim_label ) {
			$pill_url = add_query_arg(
				array(
					'handl_aicac_insights_dim'    => $dim_key,
					'handl_aicac_insights_metric' => $metric,
				),
				$base_url
			);
			printf(
				'<a href="%1$s" class="handl-aicac-insights-pill%2$s">%3$s</a>',
				esc_url( $pill_url ),
				$dimension === $dim_key ? ' is-active' : '',
				esc_html( $dim_label )
			);
		}
		echo '</nav>';

		echo '<nav class="handl-aicac-insights-metric-toggle" aria-label="' . esc_attr__( 'Measure', 'handl-ai-connector-access-control' ) . '">';
		foreach ( array(
			'calls'  => __( 'Calls', 'handl-ai-connector-access-control' ),
			'tokens' => __( 'Total tokens', 'handl-ai-connector-access-control' ),
		) as $metric_key => $metric_label ) {
			$metric_url = add_query_arg(
				array(
					'handl_aicac_insights_dim'    => $dimension,
					'handl_aicac_insights_metric' => $metric_key,
				),
				$base_url
			);
			printf(
				'<a href="%1$s" class="handl-aicac-insights-metric%2$s">%3$s</a>',
				esc_url( $metric_url ),
				$metric === $metric_key ? ' is-active' : '',
				esc_html( $metric_label )
			);
		}
		echo '</nav>';
		echo '</div>';
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function insights_row_metric_value( array $row, string $metric ): int {
		if ( 'tokens' === $metric ) {
			return (int) ( $row['sum_total'] ?? 0 );
		}

		return (int) ( $row['calls'] ?? 0 );
	}

	private function format_insights_token_total( int $input, int $output ): string {
		if ( 0 === $input && 0 === $output ) {
			return '—';
		}

		return number_format_i18n( $input + $output );
	}

	/**
	 * AICAC-TREND (#184): 30-day daily sparklines (calls, estimated spend, blocked calls).
	 *
	 * @param array{
	 *   days: list<array{key:string,label:string,start_ts:int,end_ts:int}>,
	 *   window_days: int,
	 *   full_window: bool,
	 *   window_label: string,
	 *   site: array{days: list<array{key:string,calls:int,spend:float,blocks:int}>},
	 *   plugins: array<string,array{label:string,days: list<array{key:string,calls:int,spend:float,blocks:int}>}>,
	 *   has_activity: bool
	 * }|null $daily
	 */
	private function render_insights_daily_trends( ?array $daily ): void {
		// #248: secondary disclosure — open only when it holds useful data.
		$has_data = null !== $daily && ! empty( $daily['has_activity'] );
		$this->disclosure_open( __( 'Daily trends', 'handl-ai-connector-access-control' ), $has_data, 'handl-aicac-insights-daily' );
		echo '<div class="handl-aicac-insights-daily">';

		if ( null === $daily ) {
			echo '<p class="description">' . esc_html__( 'Daily trends need at least two days of saved Activity. Keep Activity logging on and retain at least two days.', 'handl-ai-connector-access-control' ) . '</p>';
			echo '</div>';
			$this->disclosure_close();
			return;
		}

		echo '<p class="description">' . esc_html( (string) $daily['window_label'] ) . ' ';
		echo esc_html__( 'Estimated spend is not a bill. Charts use only the Activity log already saved on this site.', 'handl-ai-connector-access-control' );
		echo '</p>';

		if ( empty( $daily['has_activity'] ) ) {
			echo '<p class="description">' . esc_html__( 'No recorded calls in this window, so the trend lines stay at zero.', 'handl-ai-connector-access-control' ) . '</p>';
		}

		$days = $daily['site']['days'];
		$charts = array(
			array(
				'label'  => __( 'Calls per day', 'handl-ai-connector-access-control' ),
				'metric' => 'calls',
			),
			array(
				'label'  => __( 'Estimated spend per day', 'handl-ai-connector-access-control' ),
				'metric' => 'spend',
			),
			array(
				'label'  => __( 'Blocked calls per day', 'handl-ai-connector-access-control' ),
				'metric' => 'blocks',
			),
		);

		echo '<div class="handl-aicac-daily-charts" style="display:flex;flex-wrap:wrap;gap:1.25em;">';
		foreach ( $charts as $chart ) {
			$metric = (string) $chart['metric'];
			$label  = (string) $chart['label'];
			$aria   = Daily_Trends::sparkline_aria_label( $days, $metric, $label );
			$svg    = Daily_Trends::sparkline_svg( $days, $metric, 180, 36, $aria );
			echo '<div class="handl-aicac-daily-chart" style="min-width:12em;">';
			echo '<p style="margin:0 0 0.35em;"><strong>' . esc_html( $label ) . '</strong></p>';
			if ( '' === $svg ) {
				echo '<p class="description">' . esc_html__( 'Not enough days to draw a line.', 'handl-ai-connector-access-control' ) . '</p>';
			} else {
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sparkline_svg escapes attribute values.
				echo $svg;
			}
			echo '</div>';
		}
		echo '</div>';
		echo '</div>';
		$this->disclosure_close();
	}

	/**
	 * AICAC-TRENDS: weekly call/spend history (site + per plugin). Hidden when
	 * fewer than two weeks of retained activity exist.
	 *
	 * @param array<int,mixed>                  $log
	 * @param array<string,mixed>               $policy
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_insights_trends( array $log, array $policy, array $plugins ): void {
		$trends = Usage_Trends::compute( $log, $policy, $plugins );
		if ( null === $trends ) {
			return;
		}

		$this->disclosure_open( __( 'Weekly trends', 'handl-ai-connector-access-control' ), true, 'handl-aicac-insights-weekly' );
		echo '<div class="handl-aicac-insights-trends">';
		echo '<p class="description">' . esc_html__( 'Calls and estimated spend by week from the saved log for the last 8 weeks. Weeks without saved data are labeled “No data kept” instead of zero. Estimate only, not a bill.', 'handl-ai-connector-access-control' ) . '</p>';

		echo '<table class="widefat striped handl-aicac-trends-table">';
		echo '<thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Scope', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Calls trend', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Calls vs last week', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Estimated spend trend', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Estimated spend vs last week', 'handl-ai-connector-access-control' ) . '</th>';
		echo '</tr></thead><tbody>';

		$this->render_insights_trend_row(
			__( 'Entire site', 'handl-ai-connector-access-control' ),
			$trends['site']['weeks'],
			$trends['site']['calls_delta_pct'],
			$trends['site']['spend_delta_pct']
		);

		$shown = 0;
		foreach ( $trends['plugins'] as $row ) {
			if ( $shown >= 12 ) {
				break;
			}
			++$shown;
			$this->render_insights_trend_row(
				(string) $row['label'],
				$row['weeks'],
				$row['calls_delta_pct'],
				$row['spend_delta_pct']
			);
		}

		echo '</tbody></table>';

		echo '<p class="description handl-aicac-trends-legend">';
		echo esc_html__( 'Weekly details (oldest to newest):', 'handl-ai-connector-access-control' );
		echo ' ';
		$parts = array();
		foreach ( $trends['site']['weeks'] as $i => $w ) {
			$label = isset( $trends['weeks'][ $i ]['label'] ) ? (string) $trends['weeks'][ $i ]['label'] : (string) $w['key'];
			if ( 'gap' === ( $w['status'] ?? '' ) ) {
				$parts[] = sprintf(
					/* translators: %s: week start label */
					__( '%s: No data kept', 'handl-ai-connector-access-control' ),
					$label
				);
			} else {
				$parts[] = sprintf(
					/* translators: 1: week start label, 2: call count, 3: dollar amount */
					__( '%1$s: %2$s calls, $%3$s estimated spend', 'handl-ai-connector-access-control' ),
					$label,
					number_format_i18n( (int) ( $w['calls'] ?? 0 ) ),
					number_format_i18n( (float) ( $w['spend'] ?? 0 ), 2 )
				);
			}
		}
		echo esc_html( implode( '; ', $parts ) );
		echo '</p>';
		echo '</div>';
		$this->disclosure_close();
	}

	/**
	 * AICAC-PROVIDER-MAP (#158): plugin → provider → model traffic + spend share.
	 *
	 * @param array<int,mixed>                  $log
	 * @param array<string,mixed>               $policy
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_insights_provider_map( array $log, array $policy, array $plugins ): void {
		$map = Provider_Map::compute( $log, $policy, $plugins );
		if ( null === $map ) {
			return;
		}

		echo '<div class="handl-aicac-insights-provider-map" style="margin:1.5em 0;">';
		echo '<h3>' . esc_html__( 'Who talks to whom', 'handl-ai-connector-access-control' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'See which plugins used each AI provider and model in your saved log. Spend percentages include only providers with saved rates. Providers without one show Spend unknown. Estimates are not bills.', 'handl-ai-connector-access-control' ) . '</p>';

		if ( ! empty( $map['window']['gap_label'] ) ) {
			echo '<p class="description handl-aicac-provider-map-gap">' . esc_html( (string) $map['window']['gap_label'] ) . '</p>';
		}

		echo '<table class="widefat striped handl-aicac-provider-map-table">';
		echo '<thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Plugin', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Provider', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Model', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col" class="column-num">' . esc_html__( 'Calls', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col" class="column-num">' . esc_html__( 'Estimated spend (share)', 'handl-ai-connector-access-control' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $map['plugins'] as $plugin_row ) {
			$plugin_label = (string) $plugin_row['label'];
			$plugin_key   = (string) $plugin_row['plugin'];
			$profile_url  = ( Analytics::UNKNOWN_KEY !== $plugin_key ) ? Plugin_Profile::profile_url( $plugin_key ) : '';

			foreach ( $plugin_row['providers'] as $provider_row ) {
				$provider_id  = (string) $provider_row['provider'];
				$provider_url = Provider_Map::activity_url_for_provider( $provider_id );
				$models       = $provider_row['models'];
				if ( empty( $models ) ) {
					continue;
				}
				$first = true;
				foreach ( $models as $model_row ) {
					echo '<tr>';
					echo '<td>';
					if ( $first ) {
						if ( '' !== $profile_url ) {
							echo '<a href="' . esc_url( $profile_url ) . '">' . esc_html( $plugin_label ) . '</a>';
						} else {
							echo esc_html( $plugin_label );
						}
					} else {
						echo '<span class="screen-reader-text">' . esc_html( $plugin_label ) . '</span>';
					}
					echo '</td>';
					echo '<td>';
					if ( $first ) {
						echo '<a href="' . esc_url( $provider_url ) . '">' . esc_html( (string) $provider_row['label'] ) . '</a>';
					} else {
						echo '<span class="screen-reader-text">' . esc_html( (string) $provider_row['label'] ) . '</span>';
					}
					echo '</td>';
					echo '<td>' . esc_html( (string) $model_row['label'] ) . '</td>';
					echo '<td class="column-num">' . esc_html( number_format_i18n( (int) $model_row['calls'] ) ) . '</td>';
					echo '<td class="column-num">' . esc_html(
						Provider_Map::format_spend_cell(
							(string) $model_row['spend_status'],
							isset( $model_row['known_spend'] ) ? ( null === $model_row['known_spend'] ? null : (float) $model_row['known_spend'] ) : null,
							isset( $model_row['spend_share_pct'] ) ? ( null === $model_row['spend_share_pct'] ? null : (float) $model_row['spend_share_pct'] ) : null
						)
					) . '</td>';
					echo '</tr>';
					$first = false;
				}
			}
		}

		echo '</tbody></table>';

		$totals = $map['totals'];
		echo '<p class="description handl-aicac-provider-map-footnote">';
		echo esc_html(
			sprintf(
				/* translators: 1: call count, 2: dollar amount of known spend */
				__( 'Totals in this window: %1$s calls. Known estimated spend: %2$s.', 'handl-ai-connector-access-control' ),
				number_format_i18n( (int) $totals['calls'] ),
				Cost::format_usd( (float) $totals['known_spend'] )
			)
		);
		if ( (int) $totals['unknown_spend_providers'] > 0 || (int) $totals['unknown_spend_calls'] > 0 ) {
			echo ' ';
			echo esc_html__( 'Spend percentages exclude providers without saved rates. Those rows show Spend unknown.', 'handl-ai-connector-access-control' );
		}
		echo '</p>';
		echo '</div>';
	}

	/**
	 * AICAC-COST-RECEIPT (#263): per-plugin estimated cost for current + last calendar month.
	 *
	 * @param array<int,mixed>                  $log
	 * @param array<string,mixed>               $policy
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_insights_cost_receipt( array $log, array $policy, array $plugins ): void {
		$receipt = Cost_Receipt::compute( $log, $policy, $plugins );
		echo '<div class="handl-aicac-insights-cost-receipt" style="margin:1.5em 0;">';
		echo '<h3>' . esc_html__( 'Estimated cost receipt', 'handl-ai-connector-access-control' ) . '</h3>';
		echo '<p class="description" title="' . esc_attr__( 'Estimate from logged tokens and the bundled price table (or your overrides). Not a bill.', 'handl-ai-connector-access-control' ) . '">';
		echo esc_html__( 'Monthly estimates from saved Activity. Uses model rates when available, otherwise provider rates. Calls without a rate are excluded. A plugin shows n/a when none of its calls can be priced. Not a bill.', 'handl-ai-connector-access-control' );
		echo '</p>';

		if ( empty( $receipt['plugins'] ) ) {
			echo '<p class="description">' . esc_html__( 'No token-bearing AI Client calls in the current or previous calendar month yet.', 'handl-ai-connector-access-control' ) . '</p>';
			echo '</div>';
			return;
		}

		echo '<table class="widefat striped handl-aicac-cost-receipt-table">';
		echo '<thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Plugin', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col" class="column-num" title="' . esc_attr__( 'Estimated cost for the current calendar month. Estimate only, not a bill.', 'handl-ai-connector-access-control' ) . '">';
		echo esc_html__( 'Cost (est.) this month', 'handl-ai-connector-access-control' );
		echo '</th>';
		echo '<th scope="col" class="column-num" title="' . esc_attr__( 'Estimated cost for the previous calendar month. Estimate only, not a bill.', 'handl-ai-connector-access-control' ) . '">';
		echo esc_html__( 'Cost (est.) last month', 'handl-ai-connector-access-control' );
		echo '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $receipt['plugins'] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			echo '<tr><td>' . esc_html( (string) ( $row['label'] ?? '' ) ) . '</td>';
			echo '<td class="column-num">' . esc_html( $this->format_cost_receipt_cell( $row['current'] ?? null, (int) ( $row['current_calls'] ?? 0 ), (int) ( $row['current_na_calls'] ?? 0 ) ) ) . '</td>';
			echo '<td class="column-num">' . esc_html( $this->format_cost_receipt_cell( $row['previous'] ?? null, (int) ( $row['previous_calls'] ?? 0 ), (int) ( $row['previous_na_calls'] ?? 0 ) ) ) . '</td></tr>';
		}

		$totals = $receipt['totals'];
		echo '</tbody><tfoot><tr>';
		echo '<th scope="row">' . esc_html__( 'Known total (est.)', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<td class="column-num"><strong>' . esc_html( Cost::format_usd( (float) $totals['current'] ) ) . '</strong></td>';
		echo '<td class="column-num"><strong>' . esc_html( Cost::format_usd( (float) $totals['previous'] ) ) . '</strong></td>';
		echo '</tr></tfoot></table>';

		$na = (int) $totals['current_na_calls'] + (int) $totals['previous_na_calls'];
		echo '<p class="description handl-aicac-cost-receipt-footnote">';
		echo esc_html__( 'Amounts are estimates from logged tokens and the bundled price table (or your rate overrides). They are not a bill.', 'handl-ai-connector-access-control' );
		if ( $na > 0 ) {
			echo ' ';
			echo esc_html(
				sprintf(
					/* translators: %s: count of calls without a known rate */
					_n(
						'%s call with tokens had no rate and was excluded from totals.',
						'%s calls with tokens had no rate and were excluded from totals.',
						$na,
						'handl-ai-connector-access-control'
					),
					number_format_i18n( $na )
				)
			);
		}
		echo '</p>';
		echo '</div>';
	}

	/**
	 * @param float|null $usd
	 */
	private function format_cost_receipt_cell( $usd, int $calls, int $na_calls ): string {
		unset( $na_calls );
		if ( $calls < 1 ) {
			return '—';
		}
		if ( null === $usd ) {
			return __( 'n/a', 'handl-ai-connector-access-control' );
		}

		return Cost::format_usd( (float) $usd );
	}

	/**
	 * @param list<array{status:string,calls:int|null,spend:float|null}> $weeks
	 */
	private function render_insights_trend_row( string $label, array $weeks, ?float $calls_delta, ?float $spend_delta ): void {
		$calls_svg = Usage_Trends::sparkline_svg( $weeks, 'calls' );
		$spend_svg = Usage_Trends::sparkline_svg( $weeks, 'spend' );
		$empty     = esc_html__( 'Not enough data', 'handl-ai-connector-access-control' );

		echo '<tr>';
		echo '<td>' . esc_html( $label ) . '</td>';
		echo '<td class="handl-aicac-trends-spark">';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sparkline_svg escapes attribute values; empty path is escaped above.
		echo '' !== $calls_svg ? $calls_svg : $empty;
		echo '</td>';
		echo '<td>' . esc_html( Usage_Trends::format_delta_label( $calls_delta ) ) . '</td>';
		echo '<td class="handl-aicac-trends-spark">';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sparkline_svg escapes attribute values; empty path is escaped above.
		echo '' !== $spend_svg ? $spend_svg : $empty;
		echo '</td>';
		echo '<td>' . esc_html( Usage_Trends::format_delta_label( $spend_delta ) ) . '</td>';
		echo '</tr>';
	}

	private function render_insights_stat_card( string $label, string $value, string $hint ): void {
		echo '<div class="handl-aicac-insights-stat">';
		echo '<span class="handl-aicac-insights-stat__label">' . esc_html( $label ) . '</span>';
		echo '<span class="handl-aicac-insights-stat__value">' . esc_html( $value ) . '</span>';
		if ( '' !== $hint ) {
			echo '<span class="handl-aicac-insights-stat__hint">' . esc_html( $hint ) . '</span>';
		}
		echo '</div>';
	}

	/**
	 * @param array<string,mixed> $row
	 * @param array{
	 *   plugins?: array<string,array{label:string,days: list<array{key:string,calls:int,spend:float,blocks:int}>}>
	 * }|null $daily_trends
	 */
	private function render_insights_table_row( array $row, int $rank, string $dimension, string $metric, int $chart_max, ?array $daily_trends = null ): void {
		$key         = (string) ( $row['key'] ?? '' );
		$label       = (string) ( $row['label'] ?? $key );
		$calls       = (int) ( $row['calls'] ?? 0 );
		$sum_total   = (int) ( $row['sum_total'] ?? 0 );
		$max_total   = (int) ( $row['max_total'] ?? 0 );
		$max_input   = (int) ( $row['max_input'] ?? 0 );
		$max_output  = (int) ( $row['max_output'] ?? 0 );
		$last_ts     = (int) ( $row['last_ts'] ?? 0 );
		$bar_value   = $this->insights_row_metric_value( $row, $metric );
		$bar_percent = $chart_max > 0 ? (int) round( 100 * $bar_value / $chart_max ) : 0;
		if ( $bar_percent > 0 && $bar_value > 0 && $bar_percent < 4 ) {
			$bar_percent = 4;
		}

		$is_peak_row = 1 === $rank;

		echo '<tr' . ( $is_peak_row ? ' class="handl-aicac-insights-row--leader"' : '' ) . '>';
		echo '<td class="column-rank">';
		if ( $is_peak_row ) {
			echo '<span class="handl-aicac-insights-rank-badge" aria-label="' . esc_attr__( 'Highest value in this view', 'handl-ai-connector-access-control' ) . '"><span aria-hidden="true">★</span></span> ';
		}
		echo esc_html( (string) $rank );
		echo '</td>';
		echo '<td class="column-label">';
		echo '<strong>' . esc_html( $label ) . '</strong>';
		if ( Analytics::UNKNOWN_KEY !== $key && $key !== $label ) {
			echo '<br /><code class="handl-aicac-insights-key">' . esc_html( $key ) . '</code>';
		}
		if ( 'plugin' === $dimension && null !== $daily_trends && isset( $daily_trends['plugins'][ $key ] ) ) {
			$mini = $daily_trends['plugins'][ $key ];
			$days = isset( $mini['days'] ) && is_array( $mini['days'] ) ? $mini['days'] : array();
			$calls_label  = __( 'Calls', 'handl-ai-connector-access-control' );
			$spend_label  = __( 'Estimated spend', 'handl-ai-connector-access-control' );
			$blocks_label = __( 'Blocked calls', 'handl-ai-connector-access-control' );
			$calls_svg    = Daily_Trends::sparkline_svg(
				$days,
				'calls',
				100,
				24,
				Daily_Trends::sparkline_aria_label( $days, 'calls', $calls_label )
			);
			$spend_svg = Daily_Trends::sparkline_svg(
				$days,
				'spend',
				100,
				24,
				Daily_Trends::sparkline_aria_label( $days, 'spend', $spend_label )
			);
			$blocks_svg = Daily_Trends::sparkline_svg(
				$days,
				'blocks',
				100,
				24,
				Daily_Trends::sparkline_aria_label( $days, 'blocks', $blocks_label )
			);
			echo '<details class="handl-aicac-insights-mini-trend" style="margin-top:0.4em;">';
			echo '<summary>' . esc_html__( 'Daily trends', 'handl-ai-connector-access-control' ) . '</summary>';
			echo '<p class="description" style="margin:0.4em 0 0.2em;">' . esc_html__( 'Calls, estimated spend, and blocked calls by day from saved Activity.', 'handl-ai-connector-access-control' ) . '</p>';
			echo '<div style="display:flex;flex-wrap:wrap;gap:0.75em;align-items:center;">';
			foreach (
				array(
					array( 'svg' => $calls_svg, 'label' => $calls_label ),
					array( 'svg' => $spend_svg, 'label' => $spend_label ),
					array( 'svg' => $blocks_svg, 'label' => $blocks_label ),
				) as $mini_chart
			) {
				echo '<span><span class="description">' . esc_html( (string) $mini_chart['label'] ) . '</span><br />';
				if ( '' === (string) $mini_chart['svg'] ) {
					echo esc_html__( 'Not enough saved days', 'handl-ai-connector-access-control' );
				} else {
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sparkline_svg escapes attribute values.
					echo $mini_chart['svg'];
				}
				echo '</span>';
			}
			echo '</div></details>';
		}
		echo '</td>';
		echo '<td class="column-chart">';
		echo '<div class="handl-aicac-insights-bar" role="img" aria-label="' . esc_attr(
			sprintf(
				/* translators: %d: percentage of chart maximum */
				__( '%d%% of the chart maximum', 'handl-ai-connector-access-control' ),
				$bar_percent
			)
		) . '">';
		printf(
			'<span class="handl-aicac-insights-bar__fill" style="width:%d%%;"></span>',
			(int) $bar_percent
		);
		echo '<span class="handl-aicac-insights-bar__value">' . esc_html( number_format_i18n( $bar_value ) ) . '</span>';
		echo '</div>';
		echo '</td>';
		echo '<td class="column-num">' . esc_html( number_format_i18n( $calls ) ) . '</td>';
		echo '<td class="column-num">' . esc_html( $sum_total > 0 ? number_format_i18n( $sum_total ) : '—' ) . '</td>';
		echo '<td class="column-num handl-aicac-insights-peak">' . esc_html( $max_total > 0 ? number_format_i18n( $max_total ) : '—' ) . '</td>';
		echo '<td class="column-num">' . esc_html( $max_input > 0 ? number_format_i18n( $max_input ) : '—' ) . '</td>';
		echo '<td class="column-num">' . esc_html( $max_output > 0 ? number_format_i18n( $max_output ) : '—' ) . '</td>';
		echo '<td class="column-time">' . esc_html( $last_ts ? wp_date( 'Y-m-d H:i', $last_ts ) : '—' ) . '</td>';
		echo '</tr>';
	}

	/**
	 * @param array<int,mixed> $log
	 * @param array<string,mixed> $policy
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_log_tab( array $log, array $policy, array $plugins ): void {
		$log_limit_policy = (int) ( $policy['log_limit'] ?? 200 );
		$stored_count     = count( $log );
		$log_filters      = $this->log_filters;
		$filter_options   = $this->collect_log_filter_options( $log, $plugins );

		echo '<div id="handl-aicac-log-wrap" class="handl-aicac-tab-panel handl-aicac-log-wrap">';

		// AICAC-SNOOZE shells for Activity (same pattern as Rules — no nested forms).
		echo '<form method="post" id="handl-aicac-snooze-form" class="handl-aicac-rules-save-form">';
		wp_nonce_field( 'handl_aicac_snooze_alerts', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="snooze_alerts" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="activity" />';
		echo '</form>';
		echo '<form method="post" id="handl-aicac-cancel-snooze-form" class="handl-aicac-rules-save-form">';
		wp_nonce_field( 'handl_aicac_cancel_alert_snooze', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="cancel_alert_snooze" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="activity" />';
		echo '</form>';

		// When Activity is filtered to one plugin, surface snooze actions for that plugin.
		$filter_plugin = Plugin_Profile::sanitize_plugin( (string) ( $log_filters['plugin'] ?? '' ) );
		if ( '' !== $filter_plugin ) {
			$filter_label = isset( $plugins[ $filter_plugin ]['Name'] )
				? (string) $plugins[ $filter_plugin ]['Name']
				: $filter_plugin;
			echo '<div class="notice notice-info inline" style="margin:0 0 1em;padding:8px 12px;">';
			echo '<p style="margin:0 0 6px;"><strong>' . esc_html(
				sprintf(
					/* translators: %s: plugin name */
					__( 'Alert mute for %s', 'handl-ai-connector-access-control' ),
					$filter_label
				)
			) . '</strong></p>';
			$this->render_plugin_snooze_controls( $filter_plugin, $filter_label, 'activity' );
			echo '</div>';
		}

		// Suggested rules sits above Recent calls, in Learn mode only.
		if ( ! empty( $policy['audit_only'] ) ) {
			$this->render_suggested_rules( $log, $policy, $plugins, $log_filters );
		}

		$this->section_open( __( 'Recent calls', 'handl-ai-connector-access-control' ), '', 'handl-aicac-recent-calls' );

		$activity_per_page_allowed = self::activity_allowed_per_page();
		$activity_per_page         = Pager::sanitize_per_page(
			isset( $_REQUEST[ Pager::PER_PAGE_ARG ] )
				? wp_unslash( (string) $_REQUEST[ Pager::PER_PAGE_ARG ] )
				: self::ACTIVITY_DEFAULT_PER_PAGE,
			$activity_per_page_allowed
		);
		$activity_page_raw = 1;
		if ( isset( $_REQUEST[ Pager::PAGE_ARG ] ) ) {
			$activity_page_raw = wp_unslash( (string) $_REQUEST[ Pager::PAGE_ARG ] );
		}

		$matching_rows   = $this->collect_filtered_log_rows( $log, $log_filters );
		$matching_count  = count( $matching_rows );
		$activity_pages  = Pager::total_pages( $matching_count, $activity_per_page );
		$activity_page   = Pager::sanitize_page( $activity_page_raw, $activity_pages );
		$rows_to_show    = Pager::slice( $matching_rows, $activity_page, $activity_per_page );
		$activity_base   = self::screen_url( 'activity' );
		$activity_query  = $this->activity_list_query_args( $log_filters, $activity_per_page );

		echo '<div class="handl-aicac-activity-toolbar">';
		$this->render_log_filters(
			$log_filters,
			$filter_options,
			$plugins,
			$activity_per_page,
			$activity_base,
			$activity_query
		);

		echo '<form method="post">';
		wp_nonce_field( 'handl_aicac_export_audit_report', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="export_audit_report" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="activity" />';
		echo '<label for="handl-aicac-report-window" class="screen-reader-text">' . esc_html__( 'Report window', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<select name="handl_aicac_report_window" id="handl-aicac-report-window">';
		foreach ( array(
			'7d'  => __( 'Last 7 days', 'handl-ai-connector-access-control' ),
			'1d'  => __( 'Last 24 hours', 'handl-ai-connector-access-control' ),
			'30d' => __( 'Last 30 days', 'handl-ai-connector-access-control' ),
			'all' => __( 'All saved activity', 'handl-ai-connector-access-control' ),
		) as $win => $win_label ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $win ),
				'7d' === $win ? ' selected="selected"' : '',
				esc_html( $win_label )
			);
		}
		echo '</select> ';
		submit_button(
			__( 'Open audit report', 'handl-ai-connector-access-control' ),
			'secondary',
			'submit',
			false
		);
		echo ' <span class="description">' . esc_html__( 'Opens a printable report in your browser. Use Print → Save as PDF. Nothing is uploaded.', 'handl-ai-connector-access-control' ) . '</span>';
		echo '</form>';

		echo '<form method="post">';
		wp_nonce_field( 'handl_aicac_export_log', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="export_log" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="activity" />';
		$this->render_log_filter_hiddens( $log_filters );
		submit_button(
			__( 'Download CSV', 'handl-ai-connector-access-control' ),
			'secondary',
			'submit',
			false
		);
		echo ' <span class="description">' . esc_html__( 'Downloads all saved activity matching your current filters, not just the rows shown here.', 'handl-ai-connector-access-control' ) . '</span>';
		echo '</form>';
		echo '</div>'; // .handl-aicac-activity-toolbar

		$retention_phrase = $this->retention_mode_phrase( $policy );

		echo '<div class="tablenav top handl-aicac-activity-nav">';
		echo '<div class="alignleft actions">';
		Pager::render_per_page_select(
			$activity_base,
			$activity_per_page,
			$activity_query,
			'handl-aicac-activity-per-page',
			$activity_per_page_allowed
		);
		echo '</div>';
		Pager::render_tablenav_pages(
			array(
				'base_url'   => $activity_base,
				'total'      => $matching_count,
				'page'       => $activity_page,
				'per_page'   => $activity_per_page,
				'query_args' => $activity_query,
				'which'      => 'top',
			)
		);
		echo '<br class="clear" />';
		echo '</div>';

		echo '<p class="handl-aicac-log-meta">';
		if ( $this->log_filters_active( $log_filters ) ) {
			printf(
				/* translators: 1: entries shown, 2: matching-entry count, 3: stored entry count, 4: retention limit, 5: retention mode phrase */
				esc_html__( 'Showing %1$d of %2$d matching entries, newest first. The log currently keeps %3$d of %4$d entries (%5$s).', 'handl-ai-connector-access-control' ),
				count( $rows_to_show ),
				$matching_count,
				(int) $stored_count,
				(int) $log_limit_policy,
				$retention_phrase
			);
		} else {
			printf(
				/* translators: 1: entries shown, 2: total visible entries, 3: stored entry count, 4: retention limit, 5: retention mode phrase */
				esc_html__( 'Showing %1$d of %2$d entries, newest first. The log currently keeps %3$d of %4$d entries (%5$s).', 'handl-ai-connector-access-control' ),
				count( $rows_to_show ),
				$matching_count,
				(int) $stored_count,
				(int) $log_limit_policy,
				$retention_phrase
			);
		}
		echo '</p>';
		// #248: the log scrolls inside its own frame, never the whole page.
		$this->table_frame_open();
		echo '<table class="widefat striped handl-aicac-log-table">';
		echo '<thead><tr>';
		echo '<th scope="col" class="column-time">' . esc_html__( 'Time', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Decision', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col" class="column-operation">' . esc_html__( 'Operation / AI type', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col" class="column-provider">' . esc_html__( 'Provider', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col" class="column-model">' . esc_html__( 'Model', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col" class="column-tokens">' . esc_html__( 'Input tokens', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col" class="column-tokens">' . esc_html__( 'Output tokens', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col" class="column-tokens">' . esc_html__( 'Estimated $', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Plugin', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Prompt', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'User', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Request URL', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col" class="column-actions">' . esc_html__( 'Actions', 'handl-ai-connector-access-control' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $rows_to_show as $row ) {
			$this->render_log_row( $row, $plugins, $policy, $log_filters );
		}

		if ( 0 === count( $rows_to_show ) ) {
			$filters_on = $this->log_filters_active( $log_filters );
			echo '<tr><td colspan="13" class="handl-aicac-empty-cell">';
			if ( $filters_on ) {
				echo esc_html__( 'No AI activity matches these filters.', 'handl-ai-connector-access-control' );
				echo ' <a class="handl-aicac-empty__action" href="' . esc_url( $activity_base ) . '">' . esc_html__( 'Clear filters', 'handl-ai-connector-access-control' ) . '</a>';
			} else {
				echo esc_html__( 'No AI activity recorded yet. Calls will appear here after a plugin uses the WordPress AI Client.', 'handl-ai-connector-access-control' );
			}
			echo '</td></tr>';
		}

		echo '</tbody></table>';
		$this->table_frame_close();

		echo '<div class="tablenav bottom handl-aicac-activity-nav">';
		Pager::render_tablenav_pages(
			array(
				'base_url'   => $activity_base,
				'total'      => $matching_count,
				'page'       => $activity_page,
				'per_page'   => $activity_per_page,
				'query_args' => $activity_query,
				'which'      => 'bottom',
			)
		);
		echo '<br class="clear" />';
		echo '</div>';
		$this->section_close();

		$this->render_webhook_delivery_log();
		echo '</div>';
	}

	/**
	 * @return array{decision:string,operation:string,provider:string,model:string,plugin:string,source:string}
	 */
	private function parse_log_filters(): array {
		$filters = array(
			'decision'  => '',
			'operation' => '',
			'provider'  => '',
			'model'     => '',
			'plugin'    => '',
			'source'    => '',
		);

		if ( isset( $_REQUEST['handl_aicac_log_decision'] ) ) {
			$decision = sanitize_key( wp_unslash( (string) $_REQUEST['handl_aicac_log_decision'] ) );
			if ( 'allow' === $decision || 'deny' === $decision || 'observe' === $decision ) {
				$filters['decision'] = $decision;
			}
		}

		$text_fields = array(
			'operation' => 'handl_aicac_log_operation',
			'provider'  => 'handl_aicac_log_provider',
			'model'     => 'handl_aicac_log_model',
			'plugin'    => 'handl_aicac_log_plugin',
		);

		foreach ( $text_fields as $key => $request_key ) {
			if ( ! isset( $_REQUEST[ $request_key ] ) ) {
				continue;
			}
			$value = sanitize_text_field( wp_unslash( (string) $_REQUEST[ $request_key ] ) );
			if ( '' === $value ) {
				continue;
			}
			if ( self::LOG_FILTER_UNKNOWN === $value ) {
				$filters[ $key ] = self::LOG_FILTER_UNKNOWN;
				continue;
			}
			$filters[ $key ] = $value;
		}

		if ( isset( $_REQUEST['handl_aicac_log_source'] ) ) {
			$source = sanitize_key( wp_unslash( (string) $_REQUEST['handl_aicac_log_source'] ) );
			$filters['source'] = Why::sanitize_filter( $source );
		}

		return $filters;
	}

	/**
	 * @param array{decision:string,operation:string,provider:string,model:string,plugin:string,source:string} $filters
	 * @return array<string,string>
	 */
	private function log_filters_to_query_args( array $filters ): array {
		$args = array();
		foreach ( $filters as $key => $value ) {
			if ( '' === $value ) {
				continue;
			}
			$args[ 'handl_aicac_log_' . $key ] = $value;
		}
		return $args;
	}

	/**
	 * @param array{decision:string,operation:string,provider:string,model:string,plugin:string,source:string} $filters
	 */
	private function log_filters_active( array $filters ): bool {
		foreach ( $filters as $value ) {
			if ( '' !== $value ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<int,mixed> $log
	 * @param array<string,array<string,mixed>> $plugins
	 * @return array{decision:array<string,string>,operation:array<string,string>,provider:array<string,string>,model:array<string,string>,plugin:array<string,string>}
	 */
	private function collect_log_filter_options( array $log, array $plugins ): array {
		$options = array(
			'decision'  => array(),
			'operation' => array(),
			'provider'  => array(),
			'model'     => array(),
			'plugin'    => array(),
		);

		$has_unknown = array(
			'operation' => false,
			'provider'  => false,
			'model'     => false,
			'plugin'    => false,
		);

		foreach ( $log as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$decision = $this->get_log_row_field( $row, 'decision' );
			if ( 'allow' === $decision || 'deny' === $decision || 'observe' === $decision ) {
				$options['decision'][ $decision ] = $decision;
			}

			foreach ( array( 'operation', 'provider' ) as $field ) {
				$value = $this->get_log_row_field( $row, $field );
				if ( '' === $value ) {
					$has_unknown[ $field ] = true;
					continue;
				}
				$options[ $field ][ $value ] = $value;
			}

			$model = $this->get_log_row_model( $row );
			if ( '' === $model ) {
				$has_unknown['model'] = true;
			} else {
				$options['model'][ $model ] = $model;
			}

			$plugin = $this->get_log_row_field( $row, 'plugin' );
			if ( '' === $plugin ) {
				$has_unknown['plugin'] = true;
				continue;
			}
			$label = $plugin;
			if ( isset( $plugins[ $plugin ]['Name'] ) ) {
				$label = (string) $plugins[ $plugin ]['Name'];
			}
			$options['plugin'][ $plugin ] = $label;
		}

		foreach ( array( 'operation', 'provider', 'model', 'plugin' ) as $field ) {
			if ( $has_unknown[ $field ] ) {
				$options[ $field ][ self::LOG_FILTER_UNKNOWN ] = __( '(unknown)', 'handl-ai-connector-access-control' );
			}
			natcasesort( $options[ $field ] );
			if ( isset( $options[ $field ][ self::LOG_FILTER_UNKNOWN ] ) ) {
				$unknown_label = $options[ $field ][ self::LOG_FILTER_UNKNOWN ];
				unset( $options[ $field ][ self::LOG_FILTER_UNKNOWN ] );
				$options[ $field ] = array( self::LOG_FILTER_UNKNOWN => $unknown_label ) + $options[ $field ];
			}
		}

		return $options;
	}

	/**
	 * @param array{decision:string,operation:string,provider:string,model:string,plugin:string,source:string} $filters
	 * @param array{decision:array<string,string>,operation:array<string,string>,provider:array<string,string>,model:array<string,string>,plugin:array<string,string>} $filter_options
	 * @param array<string,array<string,mixed>> $plugins
	 * @param array<string, scalar> $activity_query
	 */
	private function render_log_filters(
		array $filters,
		array $filter_options,
		array $plugins,
		int $activity_per_page,
		string $base_url,
		array $activity_query
	): void {
		unset( $plugins );

		$decision_views = array(
			''         => __( 'All', 'handl-ai-connector-access-control' ),
			'allow'    => __( 'Allow', 'handl-ai-connector-access-control' ),
			'deny'     => __( 'Deny', 'handl-ai-connector-access-control' ),
			'observe'  => __( 'Outside AI Client', 'handl-ai-connector-access-control' ),
		);

		$other_filters = $filters;
		$other_filters['decision'] = '';

		echo '<div class="handl-aicac-table-filters handl-aicac-log-filters">';
		echo '<ul class="subsubsub">';
		$view_index = 0;
		foreach ( $decision_views as $decision_key => $decision_label ) {
			if ( $view_index > 0 ) {
				echo ' | ';
			}
			++$view_index;

			$view_filters             = $other_filters;
			$view_filters['decision'] = $decision_key;
			$view_url                 = Pager::url(
				$base_url,
				$this->activity_list_query_args( $view_filters, $activity_per_page ),
				array(
					Pager::PAGE_ARG     => 1,
					Pager::PER_PAGE_ARG => $activity_per_page,
				)
			);

			$is_current = $filters['decision'] === $decision_key;
			printf(
				'<li><a href="%1$s"%2$s>%3$s</a></li>',
				esc_url( $view_url ),
				$is_current ? ' class="current" aria-current="page"' : '',
				esc_html( $decision_label )
			);
		}
		echo '</ul>';

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SCREEN_SLUGS['activity'] ) . '" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="activity" />';
		if ( self::ACTIVITY_DEFAULT_PER_PAGE !== $activity_per_page ) {
			echo '<input type="hidden" name="' . esc_attr( Pager::PER_PAGE_ARG ) . '" value="' . esc_attr( (string) $activity_per_page ) . '" />';
		}
		if ( '' !== $filters['decision'] ) {
			echo '<input type="hidden" name="handl_aicac_log_decision" value="' . esc_attr( $filters['decision'] ) . '" />';
		}
		echo '<div class="tablenav top">';
		echo '<div class="alignleft actions">';
		$this->render_log_filter_select(
			'handl-aicac-log-operation-filter',
			'handl_aicac_log_operation',
			__( 'All operations', 'handl-ai-connector-access-control' ),
			__( 'Filter by operation', 'handl-ai-connector-access-control' ),
			$filters['operation'],
			$filter_options['operation']
		);
		$this->render_log_filter_select(
			'handl-aicac-log-provider-filter',
			'handl_aicac_log_provider',
			__( 'All providers', 'handl-ai-connector-access-control' ),
			__( 'Filter by provider', 'handl-ai-connector-access-control' ),
			$filters['provider'],
			$filter_options['provider']
		);
		$this->render_log_filter_select(
			'handl-aicac-log-model-filter',
			'handl_aicac_log_model',
			__( 'All models', 'handl-ai-connector-access-control' ),
			__( 'Filter by model', 'handl-ai-connector-access-control' ),
			$filters['model'],
			$filter_options['model']
		);
		$this->render_log_filter_select(
			'handl-aicac-log-plugin-filter',
			'handl_aicac_log_plugin',
			__( 'All plugins', 'handl-ai-connector-access-control' ),
			__( 'Filter by plugin', 'handl-ai-connector-access-control' ),
			$filters['plugin'],
			$filter_options['plugin']
		);
		$this->render_log_filter_select(
			'handl-aicac-log-source-filter',
			'handl_aicac_log_source',
			__( 'All explanations', 'handl-ai-connector-access-control' ),
			__( 'Filter by decision source', 'handl-ai-connector-access-control' ),
			isset( $filters['source'] ) ? (string) $filters['source'] : '',
			Why::filter_choices()
		);
		submit_button( __( 'Filter', 'handl-ai-connector-access-control' ), '', 'filter_action', false );
		if ( $this->log_filters_active( $filters ) ) {
			$clear_url = Pager::url(
				$base_url,
				array(),
				array(
					Pager::PAGE_ARG     => 1,
					Pager::PER_PAGE_ARG => $activity_per_page,
				)
			);
			echo ' <a class="button" href="' . esc_url( $clear_url ) . '">' . esc_html__( 'Clear filters', 'handl-ai-connector-access-control' ) . '</a>';
		}
		echo '</div>';
		echo '<br class="clear" />';
		echo '</div>';
		echo '</form>';
		echo '</div>';
	}

	/**
	 * @param array<string,string> $options
	 */
	private function render_log_filter_select(
		string $id,
		string $name,
		string $all_label,
		string $screen_reader_label,
		string $current,
		array $options
	): void {
		echo '<label for="' . esc_attr( $id ) . '" class="screen-reader-text">' . esc_html( $screen_reader_label ) . '</label>';
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
		$this->render_option( '', $current, $all_label );
		foreach ( $options as $value => $label ) {
			$this->render_option( (string) $value, $current, (string) $label );
		}
		echo '</select> ';
	}

	/**
	 * @param array{decision:string,operation:string,provider:string,model:string,plugin:string,source:string} $filters
	 */
	private function render_log_filter_hiddens( array $filters ): void {
		foreach ( $this->log_filters_to_query_args( $filters ) as $key => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '" />';
		}
	}

	/**
	 * @param array<string,mixed> $row
	 * @param array{decision:string,operation:string,provider:string,model:string,plugin:string,source:string} $filters
	 */
	private function log_row_matches_filters( array $row, array $filters ): bool {
		return Audit_Export::row_matches_filters( $row, $filters );
	}

	/**
	 * Human phrase for retention mode used in Insights / Activity meta lines.
	 *
	 * @param array<string,mixed> $policy
	 */
	private function retention_mode_phrase( array $policy ): string {
		$max_age = Policy::sanitize_log_max_age_days( $policy['log_max_age_days'] ?? null );
		if ( null === $max_age ) {
			return __( 'entry limit; no time limit', 'handl-ai-connector-access-control' );
		}

		return sprintf(
			/* translators: %d: maximum log age in days */
			__( 'entry limit plus %d-day time limit; stricter limit wins', 'handl-ai-connector-access-control' ),
			$max_age
		);
	}

	/**
	 * AICAC-STORAGE: read-only footprint + retention estimator under the TTL field.
	 *
	 * @param array<int,mixed>    $log
	 * @param array<string,mixed> $policy
	 * @param int|null            $current_max_age
	 */
	private function render_log_storage_hints( array $log, array $policy, ?int $current_max_age ): void {
		$footprint = Log_Storage::footprint( $log );
		$row_count = (int) $footprint['row_count'];
		$bytes     = (int) $footprint['approx_bytes'];

		echo '<div class="handl-aicac-log-storage" style="margin-top:12px;max-width:40em;">';
		echo '<p class="description" style="margin:0 0 6px;">';
		echo esc_html(
			sprintf(
				/* translators: 1: entry count, 2: approximate size (e.g. 48 KB) */
				__( 'Current activity log: %1$s entries using about %2$s on this site.', 'handl-ai-connector-access-control' ),
				number_format_i18n( $row_count ),
				Log_Storage::format_bytes( $bytes )
			)
		);
		echo '</p>';

		if ( null !== $footprint['oldest_age_days'] ) {
			$age_days = (float) $footprint['oldest_age_days'];
			$age_label = $age_days < 1
				? __( 'less than a day', 'handl-ai-connector-access-control' )
				: sprintf(
					/* translators: %s: number of days (may include one decimal) */
					_n( '%s day', '%s days', (int) max( 1, round( $age_days ) ), 'handl-ai-connector-access-control' ),
					number_format_i18n( $age_days >= 10 ? (int) round( $age_days ) : round( $age_days, 1 ) )
				);
			echo '<p class="description" style="margin:0 0 6px;">';
			echo esc_html(
				sprintf(
					/* translators: %s: human age of oldest retained entry */
					__( 'Oldest saved entry: %s ago.', 'handl-ai-connector-access-control' ),
					$age_label
				)
			);
			echo '</p>';
		}

		if ( null !== $footprint['rows_per_week'] && (int) $footprint['weeks_spanned'] > 0 ) {
			$weeks_spanned = (int) $footprint['weeks_spanned'];
			echo '<p class="description" style="margin:0 0 6px;">';
			echo esc_html(
				sprintf(
					/* translators: 1: average rows per week, 2: weeks counted */
					_n(
						'About %1$s entries per week, based on %2$d week with activity in the saved log.',
						'About %1$s entries per week, based on %2$d weeks with activity in the saved log.',
						$weeks_spanned,
						'handl-ai-connector-access-control'
					),
					number_format_i18n( (int) round( (float) $footprint['rows_per_week'] ) ),
					$weeks_spanned
				)
			);
			echo '</p>';
		}

		if ( $row_count > 0 ) {
			echo '<p class="description" style="margin:8px 0 4px;"><strong>' . esc_html__( 'What shorter time limits would remove', 'handl-ai-connector-access-control' ) . '</strong></p>';
			echo '<ul class="description" style="margin:0 0 8px 1.25em;list-style:disc;">';
			foreach ( Log_Storage::ESTIMATE_DAY_OPTIONS as $days ) {
				$est = Log_Storage::estimate_if_retention_days( $log, (int) $days );
				if ( $est['rows_purged'] < 1 ) {
					echo '<li>' . esc_html(
						sprintf(
							/* translators: %d: retention days */
							__( 'A %d-day limit would not remove any entries right now.', 'handl-ai-connector-access-control' ),
							(int) $days
						)
					) . '</li>';
					continue;
				}
				echo '<li>' . esc_html(
					sprintf(
						/* translators: 1: retention days, 2: rows that would be removed, 3: approximate bytes saved */
						__( 'A %1$d-day limit would remove about %2$s older entries and reduce storage by about %3$s.', 'handl-ai-connector-access-control' ),
						(int) $days,
						number_format_i18n( (int) $est['rows_purged'] ),
						Log_Storage::format_bytes( (int) $est['approx_bytes_saved'] )
					)
				) . '</li>';
			}
			echo '</ul>';
		}

		$suggested = Log_Storage::suggested_retention_days( $log, $policy );
		$warning   = null;
		if ( null !== $suggested ) {
			$warning = Log_Storage::insights_purge_warning( $log, $policy, (int) $suggested );
		} elseif ( null !== $current_max_age ) {
			$warning = Log_Storage::insights_purge_warning( $log, $policy, (int) $current_max_age );
		}

		// Live warning when the chosen period would create Insights gaps.
		echo '<p class="description handl-aicac-log-storage-warn" id="handl-aicac-log-storage-warn" style="margin:8px 0 0;' . ( null === $warning ? 'display:none;' : '' ) . '">';
		echo '<strong>' . esc_html__( 'Before you save:', 'handl-ai-connector-access-control' ) . '</strong> ';
		echo esc_html__( 'This time limit would remove entries used for weekly trends in Insights. Some weeks would show “No data kept.” Save only if that is acceptable.', 'handl-ai-connector-access-control' );
		echo '</p>';

		if ( null !== $suggested ) {
			// Map Insights window (56 days) onto the nearest discrete keep period that covers it.
			$suggested_choice = 365;
			foreach ( Log_Retention::PERIOD_DAYS as $days ) {
				if ( (int) $days >= (int) $suggested ) {
					$suggested_choice = (int) $days;
					break;
				}
			}
			echo '<p style="margin:10px 0 0;">';
			echo '<button type="button" class="button button-secondary" id="handl-aicac-apply-suggested-retention" data-days="' . esc_attr( (string) $suggested_choice ) . '">';
			echo esc_html(
				sprintf(
					/* translators: %d: suggested retention days */
					__( 'Use suggested %d-day limit', 'handl-ai-connector-access-control' ),
					$suggested_choice
				)
			);
			echo '</button>';
			echo ' <span class="description">' . esc_html__( 'Keeps the full eight-week Insights window. Fills the field only; select Save alert and activity settings to apply it.', 'handl-ai-connector-access-control' ) . '</span>';
			echo '</p>';
		}

		// Largest day-value that still triggers an Insights purge warning (0 = never).
		// Binary search: at most ~6 compute pairs instead of scanning 1..56.
		$warn_max_days = 0;
		$lo            = 1;
		$hi            = Log_Storage::SUGGESTED_RETENTION_DAYS;
		while ( $lo <= $hi ) {
			$mid = (int) ( ( $lo + $hi ) / 2 );
			if ( null !== Log_Storage::insights_purge_warning( $log, $policy, $mid ) ) {
				$warn_max_days = $mid;
				$lo            = $mid + 1;
			} else {
				$hi = $mid - 1;
			}
		}

		echo '<script>';
		echo '(function(){';
		echo 'var input=document.getElementById("handl-aicac-log-max-age-days");';
		echo 'var warn=document.getElementById("handl-aicac-log-storage-warn");';
		echo 'var btn=document.getElementById("handl-aicac-apply-suggested-retention");';
		echo 'var warnMax=' . (int) $warn_max_days . ';';
		echo 'function syncWarn(){if(!input||!warn)return;var v=parseInt(input.value,10);warn.style.display=(!isNaN(v)&&warnMax>0&&v>0&&v<=warnMax)?"block":"none";}';
		echo 'if(input){input.addEventListener("input",syncWarn);input.addEventListener("change",syncWarn);}';
		echo 'if(btn&&input){btn.addEventListener("click",function(e){e.preventDefault();input.value=btn.getAttribute("data-days")||"";input.dispatchEvent(new Event("input",{bubbles:true}));input.focus();});}';
		echo 'syncWarn();';
		echo '})();';
		echo '</script>';

		echo '</div>';
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function get_log_row_field( array $row, string $field ): string {
		return Audit_Export::row_field( $row, $field );
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function get_log_row_model( array $row ): string {
		return Audit_Export::row_model( $row );
	}

	/**
	 * AICAC-WEBHOOK-TEST (#175): last 20 webhook attempts on Activity.
	 */
	private function render_webhook_delivery_log(): void {
		$rows = Webhook_Delivery_Log::get_rows();

		$this->disclosure_open( __( 'Webhook delivery log', 'handl-ai-connector-access-control' ), false, 'handl-aicac-webhook-log' );
		echo '<p class="description" style="max-width:52em;">' . esc_html__( 'Shows the last 20 webhook delivery attempts from this site. HandL retries once after a server error or timeout. If the retry also fails, HandL emails the blocked-call alert recipient, or the site admin if none is saved. Failure emails are limited to one every 15 minutes.', 'handl-ai-connector-access-control' ) . '</p>';

		if ( array() === $rows ) {
			$this->render_empty_state( __( 'No webhook deliveries recorded yet.', 'handl-ai-connector-access-control' ) );
			$this->disclosure_close();
			return;
		}

		echo '<table class="widefat striped" style="max-width:52em;margin:0.5em 0 1.5em;">';
		echo '<thead><tr>';
		echo '<th scope="col">' . esc_html__( 'When', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Event', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'HTTP', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Retries', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Result', 'handl-ai-connector-access-control' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$ts = (int) $row['ts'];
			if ( $ts > 0 && function_exists( 'wp_date' ) ) {
				$when = (string) wp_date( 'Y-m-d H:i', $ts );
			} elseif ( $ts > 0 ) {
				$when = gmdate( 'Y-m-d H:i', $ts ) . ' UTC';
			} else {
				$when = '—';
			}

			$http = $row['http_status'];
			$http_label = null === $http ? '—' : (string) (int) $http;

			$result = ! empty( $row['ok'] )
				? __( 'Delivered', 'handl-ai-connector-access-control' )
				: (
					'' !== (string) $row['error']
						? (string) $row['error']
						: __( 'Failed', 'handl-ai-connector-access-control' )
				);

			echo '<tr>';
			echo '<td>' . esc_html( $when ) . '</td>';
			echo '<td>' . esc_html( Webhook_Delivery_Log::event_label( (string) $row['event'] ) ) . '</td>';
			echo '<td>' . esc_html( $http_label ) . '</td>';
			echo '<td>' . esc_html( (string) (int) $row['retries'] ) . '</td>';
			echo '<td>' . esc_html( $result ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		$this->disclosure_close();
	}

	/**
	 * @param array<string,mixed> $policy
	 * @param array<int,mixed>    $log    Retained activity log for footprint hints.
	 */
	private function render_logging_settings( array $policy, array $log = array() ): void {
		$audit_only  = ! empty( $policy['audit_only'] );
		$log_enabled = ! empty( $policy['log_enabled'] );
		$log_limit   = (int) ( $policy['log_limit'] ?? 200 );
		$max_age     = Policy::sanitize_log_max_age_days( $policy['log_max_age_days'] ?? null );

		// #248: four visual sections inside the one existing settings form.
		$this->section_open( __( 'Activity logging', 'handl-ai-connector-access-control' ) );
		echo '<p class="description" style="max-width:52em;margin-bottom:1em;">';
		echo esc_html__( 'Use this tab to see AI Client and direct AI HTTP activity. Learn mode logs every call without blocking it. Manage enforcement on the Rules tab.', 'handl-ai-connector-access-control' );
		echo '</p>';

		echo '<table class="form-table" role="presentation">';
		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Learn mode', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<td>';
		echo '<label><input type="checkbox" name="handl_aicac_audit_only" value="1" ' . checked( $audit_only, true, false ) . ' /> ';
		echo esc_html__( 'Log every call without blocking it (recommended while you identify plugins)', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'See which plugins use the AI Client and what your rules would do. Set Allow or Deny here or on the Rules tab, then turn off Learn mode to enforce the rules.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '</td>';
		echo '</tr>';

		if ( ! $audit_only ) {
			echo '<tr>';
			echo '<th scope="row">' . esc_html__( 'Log calls', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<td>';
			echo '<label><input type="checkbox" name="handl_aicac_log_enabled" value="1" ' . checked( $log_enabled, true, false ) . ' /> ';
			echo esc_html__( 'Log calls while enforcing rules', 'handl-ai-connector-access-control' ) . '</label>';
			echo '<p class="description">' . esc_html__( 'Keep an activity trail while rules are enforced. The log is stored in your WordPress database. Optional emails and webhooks are controlled separately below.', 'handl-ai-connector-access-control' ) . '</p>';
			echo '</td>';
			echo '</tr>';
		} else {
			echo '<tr class="handl-aicac-log-implied">';
			echo '<th scope="row">' . esc_html__( 'Log calls', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<td><p class="description" style="margin:0;">' . esc_html__( 'On automatically while learn mode is active.', 'handl-ai-connector-access-control' ) . '</p></td>';
			echo '</tr>';
		}

		echo '<tr>';
		echo '<th scope="row"><label for="handl-aicac-log-limit">' . esc_html__( 'Keep this many log entries', 'handl-ai-connector-access-control' ) . '</label></th>';
		echo '<td>';
		echo '<input type="number" id="handl-aicac-log-limit" name="handl_aicac_log_limit" value="' . esc_attr( (string) $log_limit ) . '" min="20" max="1000" step="1" class="small-text" />';
		echo ' <span class="description">' . esc_html__( 'Choose 20 to 1,000. Oldest entries are removed when the limit is reached.', 'handl-ai-connector-access-control' ) . '</span>';
		echo '</td>';
		echo '</tr>';

		echo '<tr>';
		echo '<th scope="row"><label for="handl-aicac-log-max-age-days">' . esc_html__( 'How long to keep activity', 'handl-ai-connector-access-control' ) . '</label></th>';
		echo '<td>';
		$choices = Log_Retention::period_choices( $max_age );
		$selected = null === $max_age ? '' : (string) $max_age;
		echo '<select id="handl-aicac-log-max-age-days" name="handl_aicac_log_max_age_days">';
		foreach ( $choices as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '" ' . selected( $selected, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Keep activity forever (default), or choose when older entries should be removed. The plugin checks once a day and removes entries past that period in batches. The entry limit also applies; whichever limit is reached first takes effect.', 'handl-ai-connector-access-control' ) . '</p>';
		$this->render_log_storage_hints( $log, $policy, $max_age );
		$this->render_log_retention_export_gate( $policy );
		echo '</td>';
		echo '</tr>';
		echo '</table>';
		$this->section_close();

		$this->section_open( __( 'Alert delivery', 'handl-ai-connector-access-control' ) );
		echo '<table class="form-table" role="presentation">';

		// F3: denial alerts + AICAC-SHADOW-ALERT shadow-AI observe emails.
		$alert_on      = ! empty( $policy['alert_on_deny'] );
		$alert_shadow  = ! empty( $policy['alert_on_shadow'] );
		$alert_mode    = Alerts::sanitize_mode( $policy['alert_mode'] ?? 'immediate' );
		$alert_email   = Alerts::sanitize_email( $policy['alert_email'] ?? '' );
		$alert_hook    = Alerts::sanitize_webhook_url( $policy['alert_webhook_url'] ?? '' );
		$pending       = count( Alerts::pending_digest_rows() );

		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Blocked-call email alerts', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<td>';
		echo '<label><input type="checkbox" name="handl_aicac_alert_on_deny" value="1" ' . checked( $alert_on, true, false ) . ' /> ';
		echo esc_html__( 'Email me when a prompt is blocked. Alerts are sent only while rules are enforced, not in Learn mode.', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Emails identify HandL AI Access as the sender, so you can distinguish a blocked call from a plugin error.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<p style="margin-top:8px;"><label for="handl-aicac-alert-email">' . esc_html__( 'Recipient email', 'handl-ai-connector-access-control' ) . '</label><br />';
		echo '<input type="email" class="regular-text" id="handl-aicac-alert-email" name="handl_aicac_alert_email" value="' . esc_attr( $alert_email ) . '" placeholder="' . esc_attr( (string) get_option( 'admin_email' ) ) . '" />';
		echo ' ';
		submit_button(
			__( 'Send test email', 'handl-ai-connector-access-control' ),
			'secondary',
			'submit',
			false,
			array(
				'form'  => 'handl-aicac-test-email-denial',
				'id'    => 'handl-aicac-send-test-denial-email',
			)
		);
		echo '<br /><span class="description">' . esc_html__( 'Leave empty to use the site admin email. Test emails use the saved address, so save changes before testing.', 'handl-ai-connector-access-control' ) . '</span></p>';
		echo '<p style="margin-top:8px;"><label for="handl-aicac-alert-webhook">' . esc_html__( 'Webhook URL', 'handl-ai-connector-access-control' ) . '</label><br />';
		echo '<input type="url" class="regular-text" id="handl-aicac-alert-webhook" name="handl_aicac_alert_webhook_url" value="' . esc_attr( $alert_hook ) . '" placeholder="https://" pattern="https?://.*" inputmode="url" autocomplete="off" />';
		echo ' ';
		submit_button(
			__( 'Send test webhook', 'handl-ai-connector-access-control' ),
			'secondary',
			'submit',
			false,
			array(
				'form' => 'handl-aicac-test-webhook',
				'id'   => 'handl-aicac-send-test-webhook',
			)
		);
		echo '<br /><span class="description">' . esc_html__( 'Optional. Send the same blocked-call alert as JSON to an http:// or https:// webhook, such as Slack or Teams. It follows the email schedule and rate limit. It includes request paths, but not prompt text or user identity. Direct AI connection alerts are email-only and are not sent to this webhook. Leave blank to disable the webhook. Save changes before testing. The test posts a sample payload marked as a test and does not count toward rate limits.', 'handl-ai-connector-access-control' ) . '</span></p>';
		echo '<p style="margin-top:8px;">';
		echo '<label><input type="radio" name="handl_aicac_alert_mode" value="immediate" ' . checked( $alert_mode, 'immediate', false ) . ' /> ';
		echo esc_html__( 'Send immediately (maximum 20 per hour; extra alerts retry later)', 'handl-ai-connector-access-control' ) . '</label><br />';
		echo '<label><input type="radio" name="handl_aicac_alert_mode" value="digest" ' . checked( $alert_mode, 'digest', false ) . ' /> ';
		echo esc_html__( 'Send an hourly summary', 'handl-ai-connector-access-control' ) . '</label>';
		echo '</p>';
		if ( $pending > 0 ) {
			echo '<p class="description"><strong>' . esc_html(
				sprintf(
					/* translators: %d: queued alert count */
					__( 'Queued for the next summary: %d', 'handl-ai-connector-access-control' ),
					$pending
				)
			) . '</strong></p>';
			// #248: the queued-summary action sits with its own channel via
			// form=, instead of a detached form at the bottom of the screen.
			if ( $alert_on || $alert_shadow ) {
				echo '<p style="margin-top:8px;">';
				submit_button(
					sprintf(
						/* translators: %d: queued alert count */
						__( 'Send alert summary now (%d queued)', 'handl-ai-connector-access-control' ),
						$pending
					),
					'secondary',
					'submit',
					false,
					array(
						'form' => 'handl-aicac-send-digest',
						'id'   => 'handl-aicac-send-digest-now',
					)
				);
				echo '</p>';
			}
		}
		echo '</td>';
		echo '</tr>';

		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Direct AI connection alerts', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<td>';
		echo '<label><input type="checkbox" name="handl_aicac_alert_on_shadow" value="1" ' . checked( $alert_shadow, true, false ) . ' /> ';
		echo esc_html__( 'Send an email when a plugin connects directly to an AI provider outside the AI Client', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Off by default. Requires logging or learn mode. Sends one alert for each plugin and AI provider domain while that activity remains in the log. These alerts do not block requests. Uses the same email address and delivery schedule as blocked-request alerts.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '</td>';
		echo '</tr>';

		// AICAC-DRIFT: provider/model change alerts (default: new provider only).
		$drift_mode = Drift::sanitize_mode( $policy['drift_alert_mode'] ?? Drift::MODE_PROVIDER );
		echo '<tr>';
		echo '<th scope="row"><label for="handl-aicac-drift-alert-mode">' . esc_html__( 'Provider or model change alerts', 'handl-ai-connector-access-control' ) . '</label></th>';
		echo '<td>';
		echo '<select id="handl-aicac-drift-alert-mode" name="handl_aicac_drift_alert_mode">';
		echo '<option value="provider" ' . selected( $drift_mode, Drift::MODE_PROVIDER, false ) . '>' . esc_html__( 'New providers only (default)', 'handl-ai-connector-access-control' ) . '</option>';
		echo '<option value="model" ' . selected( $drift_mode, Drift::MODE_MODEL, false ) . '>' . esc_html__( 'New providers or models', 'handl-ai-connector-access-control' ) . '</option>';
		echo '<option value="off" ' . selected( $drift_mode, Drift::MODE_OFF, false ) . '>' . esc_html__( 'Off', 'handl-ai-connector-access-control' ) . '</option>';
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Sends one alert the first time a plugin uses a new provider. Choose “New providers or models” to alert on either change. The plugin’s first recorded call creates a baseline and does not send an alert. Alerts use the blocked-call email address and optional webhook. This does not change Allow or Deny rules.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '</td>';
		echo '</tr>';

		echo '</table>';
		$this->section_close();

		$this->disclosure_open( __( 'Scheduled reports', 'handl-ai-connector-access-control' ), false, 'handl-aicac-alerts-reports' );
		echo '<table class="form-table" role="presentation">';

		// F7: weekly aggregate report email (Dashboard mailed).
		// Checked-but-inactive when no explicit preference: always render checked; delivery is
		// gated by logging/learn (is_active). Provenance field records what the operator saw.
		$weekly_on = ! empty( $policy['weekly_report_enabled'] );
		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Weekly activity summary', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<td>';
		// Hidden provenance: "what the UI presented as the untouched state" (board re-tip).
		echo '<input type="hidden" name="handl_aicac_weekly_report_rendered" value="' . ( $weekly_on ? '1' : '0' ) . '" />';
		echo '<label><input type="checkbox" name="handl_aicac_weekly_report_enabled" value="1" ' . checked( $weekly_on, true, false ) . ' /> ';
		echo esc_html__( 'Email a weekly summary of AI coverage, blocked calls, estimated spend, and model-routing activity', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Selected by default. It sends only while logging or Learn mode is on. Clear the checkbox and save to turn it off.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Uses the blocked-call alert recipient, or the site admin email. Includes totals and plugin names only. It does not include prompt text, user names, or request paths. The email shows the date range it covers.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<p style="margin-top:8px;">';
		submit_button(
			__( 'Send test email', 'handl-ai-connector-access-control' ),
			'secondary',
			'submit',
			false,
			array(
				'form' => 'handl-aicac-test-email-weekly',
				'id'   => 'handl-aicac-send-test-weekly-email',
			)
		);
		echo ' <span class="description">' . esc_html__( 'Sends a labeled test weekly report to the saved recipient, or the site admin email. Limited to one test email per minute.', 'handl-ai-connector-access-control' ) . '</span>';
		echo '</p>';
		echo '</td>';
		echo '</tr>';

		// AICAC-DIGEST (#120): weekly governance digest (off by default; 7-day Activity window).
		$digest_on     = ! empty( $policy['governance_digest_enabled'] );
		$digest_always = ! empty( $policy['governance_digest_always_send'] );
		echo '<tr id="handl-aicac-governance-digest">';
		echo '<th scope="row">' . esc_html__( 'Weekly governance digest', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<td>';
		echo '<label><input type="checkbox" name="handl_aicac_governance_digest_enabled" value="1" ' . checked( $digest_on, true, false ) . ' /> ';
		echo esc_html__( 'Email a weekly governance digest (calls, estimated spend vs the previous 7 days, blocks, direct connections, usage spikes)', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Off by default. Uses the last 7 days of saved Activity — the same window as the Activity summary. Sends at most once per week to the blocked-call alert email. Clear the checkbox and save to turn it off.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<p style="margin-top:8px;"><label><input type="checkbox" name="handl_aicac_governance_digest_always_send" value="1" ' . checked( $digest_always, true, false ) . ' /> ';
		echo esc_html__( 'Also send when no AI activity was recorded in the last 7 days', 'handl-ai-connector-access-control' ) . '</label></p>';
		echo '<p style="margin-top:8px;">';
		submit_button(
			__( 'Send test email', 'handl-ai-connector-access-control' ),
			'secondary',
			'submit',
			false,
			array(
				'form' => 'handl-aicac-test-email-digest',
				'id'   => 'handl-aicac-send-test-digest-email',
			)
		);
		echo ' <span class="description">' . esc_html__( 'Sends a labeled test digest to the blocked-call alert email, or the site admin email if none is saved. Limited to one test email per minute.', 'handl-ai-connector-access-control' ) . '</span>';
		echo '</p>';
		echo '</td>';
		echo '</tr>';

		// AICAC-REPORT-SCHED: monthly printable audit report email (off by default).
		$monthly_on = ! empty( $policy['monthly_report_enabled'] );
		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Monthly audit report', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<td>';
		echo '<label><input type="checkbox" name="handl_aicac_monthly_report_enabled" value="1" ' . checked( $monthly_on, true, false ) . ' /> ';
		echo esc_html__( 'Email the printable audit report once a month', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Off by default. Sends starting on the first of each month while Activity logging or Learn mode is on. It goes to the saved alert email, or the site administrator email if none is saved. The email includes a short summary and a printable HTML report. If no activity was retained, it sends a note without an attachment.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<p style="margin-top:8px;">';
		submit_button(
			__( 'Send test email', 'handl-ai-connector-access-control' ),
			'secondary',
			'submit',
			false,
			array(
				'form' => 'handl-aicac-test-email-monthly',
				'id'   => 'handl-aicac-send-test-monthly-email',
			)
		);
		echo ' <span class="description">' . esc_html__( 'Sends a labeled test to the saved alert email, or the site administrator email if none is saved. Limited to one test per minute.', 'handl-ai-connector-access-control' ) . '</span>';
		echo '</p>';
		echo '</td>';
		echo '</tr>';

		echo '</table>';
		$this->disclosure_close();

		$this->disclosure_open( __( 'Estimated spend', 'handl-ai-connector-access-control' ), false, 'handl-aicac-alerts-spend' );
		echo '<table class="form-table" role="presentation">';

		// F3 / AICAC-24: estimated $ rates (observability only).
		$rates          = Cost::fallback_rates_from_policy( $policy );
		$provider_rates = Cost::sanitize_provider_rates( $policy['est_usd_provider_rates'] ?? array() );
		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Estimated spend rates', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<td>';
		echo '<p class="description" style="margin-top:0;">' . esc_html__( 'Enter approximate USD prices per 1 million tokens to calculate the Estimated $ column. These values are for estimates only, not billing or enforcement.', 'handl-ai-connector-access-control' ) . '</p>';
		$this->render_rates_feed_status();
		echo '<p><strong>' . esc_html__( 'Default rates', 'handl-ai-connector-access-control' ) . '</strong></p>';
		echo '<label for="handl-aicac-est-in">' . esc_html__( 'Input tokens ($ per 1M)', 'handl-ai-connector-access-control' ) . '</label> ';
		echo '<input type="number" step="0.01" min="0" max="10000" class="small-text" id="handl-aicac-est-in" name="handl_aicac_est_usd_input_per_m" value="' . esc_attr( (string) $rates['input_per_m'] ) . '" /> ';
		echo '<label for="handl-aicac-est-out" style="margin-left:12px;">' . esc_html__( 'Output tokens ($ per 1M)', 'handl-ai-connector-access-control' ) . '</label> ';
		echo '<input type="number" step="0.01" min="0" max="10000" class="small-text" id="handl-aicac-est-out" name="handl_aicac_est_usd_output_per_m" value="' . esc_attr( (string) $rates['output_per_m'] ) . '" />';
		echo '<p class="description">' . esc_html__( 'Used when the provider is missing or unknown, or has no custom rates below.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<p style="margin-top:12px;"><strong>' . esc_html__( 'Rates by provider (optional)', 'handl-ai-connector-access-control' ) . '</strong></p>';
		echo '<p class="description">' . esc_html__( 'Leave both fields blank to use the bundled estimate for that provider (shown as placeholder). Estimates only, not billing.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<table class="widefat striped" style="max-width:36em;"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Provider', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Input $ per 1M tokens', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Output $ per 1M tokens', 'handl-ai-connector-access-control' ) . '</th>';
		echo '</tr></thead><tbody>';
		$bundled_providers = Cost_Receipt::bundled_table()['providers'];
		foreach ( Cost::KNOWN_PROVIDERS as $provider_id ) {
			$row_in  = isset( $provider_rates[ $provider_id ] ) ? (string) $provider_rates[ $provider_id ]['input_per_m'] : '';
			$row_out = isset( $provider_rates[ $provider_id ] ) ? (string) $provider_rates[ $provider_id ]['output_per_m'] : '';
			$ph_in   = isset( $bundled_providers[ $provider_id ] ) ? (string) $bundled_providers[ $provider_id ]['input_per_m'] : '';
			$ph_out  = isset( $bundled_providers[ $provider_id ] ) ? (string) $bundled_providers[ $provider_id ]['output_per_m'] : '';
			$in_id   = 'handl-aicac-est-prov-' . $provider_id . '-in';
			$out_id  = 'handl-aicac-est-prov-' . $provider_id . '-out';
			echo '<tr>';
			echo '<td><code>' . esc_html( $provider_id ) . '</code></td>';
			echo '<td><label class="screen-reader-text" for="' . esc_attr( $in_id ) . '">' . esc_html(
				sprintf(
					/* translators: %s: provider id */
					__( '%s input $ per 1M tokens', 'handl-ai-connector-access-control' ),
					$provider_id
				)
			) . '</label>';
			echo '<input type="number" step="0.01" min="0" max="10000" class="small-text" id="' . esc_attr( $in_id ) . '" name="handl_aicac_est_usd_provider[' . esc_attr( $provider_id ) . '][input]" value="' . esc_attr( $row_in ) . '" placeholder="' . esc_attr( $ph_in ) . '" /></td>';
			echo '<td><label class="screen-reader-text" for="' . esc_attr( $out_id ) . '">' . esc_html(
				sprintf(
					/* translators: %s: provider id */
					__( '%s output $ per 1M tokens', 'handl-ai-connector-access-control' ),
					$provider_id
				)
			) . '</label>';
			echo '<input type="number" step="0.01" min="0" max="10000" class="small-text" id="' . esc_attr( $out_id ) . '" name="handl_aicac_est_usd_provider[' . esc_attr( $provider_id ) . '][output]" value="' . esc_attr( $row_out ) . '" placeholder="' . esc_attr( $ph_out ) . '" /></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		// AICAC-COST-RECEIPT (#263): optional per-model overrides (bundled placeholders).
		$model_rates     = Cost_Receipt::sanitize_model_rates( $policy['est_usd_model_rates'] ?? array() );
		$bundled_models  = Cost_Receipt::bundled_table()['models'];
		echo '<p style="margin-top:12px;"><strong>' . esc_html__( 'Rates by model (optional)', 'handl-ai-connector-access-control' ) . '</strong></p>';
		echo '<p class="description">' . esc_html__( 'Set both rates to override a model estimate. Leave both fields blank to use the bundled rates. Applies to monthly estimates in Insights, Dashboard, and the digest.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<table class="widefat striped" style="max-width:40em;"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Model', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Input $ per 1M tokens', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Output $ per 1M tokens', 'handl-ai-connector-access-control' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $bundled_models as $model_id => $bundled_pair ) {
			$row_in  = isset( $model_rates[ $model_id ] ) ? (string) $model_rates[ $model_id ]['input_per_m'] : '';
			$row_out = isset( $model_rates[ $model_id ] ) ? (string) $model_rates[ $model_id ]['output_per_m'] : '';
			$in_id   = 'handl-aicac-est-model-' . sanitize_html_class( (string) $model_id ) . '-in';
			$out_id  = 'handl-aicac-est-model-' . sanitize_html_class( (string) $model_id ) . '-out';
			echo '<tr>';
			echo '<td><code>' . esc_html( (string) $model_id ) . '</code></td>';
			echo '<td><input type="number" step="0.01" min="0" max="10000" class="small-text" id="' . esc_attr( $in_id ) . '" name="handl_aicac_est_usd_model[' . esc_attr( (string) $model_id ) . '][input]" value="' . esc_attr( $row_in ) . '" placeholder="' . esc_attr( (string) $bundled_pair['input_per_m'] ) . '" /></td>';
			echo '<td><input type="number" step="0.01" min="0" max="10000" class="small-text" id="' . esc_attr( $out_id ) . '" name="handl_aicac_est_usd_model[' . esc_attr( (string) $model_id ) . '][output]" value="' . esc_attr( $row_out ) . '" placeholder="' . esc_attr( (string) $bundled_pair['output_per_m'] ) . '" /></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '</td>';
		echo '</tr>';

		// S-103: estimated-spend threshold alerts (opt-in, empty = off).
		$site_threshold    = Spend_Threshold::sanitize_threshold( $policy['spend_threshold_site'] ?? null );
		$plugin_thresholds = Spend_Threshold::sanitize_plugin_thresholds( $policy['spend_threshold_plugins'] ?? array() );
		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Estimated spend alerts', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<td>';
		echo '<p class="description" style="margin-top:0;">' . esc_html__( 'Sends an email when estimated spend in the saved activity log crosses a threshold. After the estimate drops below that threshold, another crossing can trigger a new alert. Each threshold can alert at most once every 24 hours. Leave a field blank to turn that alert off. Uses the same email address as blocked-call alerts. Amounts are estimates, not billing, and alerts do not block calls.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<p><label for="handl-aicac-spend-threshold-site">' . esc_html__( 'Site-wide threshold (USD)', 'handl-ai-connector-access-control' ) . '</label><br />';
		echo '<input type="number" step="0.01" min="0" max="1000000" class="small-text" id="handl-aicac-spend-threshold-site" name="handl_aicac_spend_threshold_site" value="' . esc_attr( null === $site_threshold ? '' : (string) $site_threshold ) . '" placeholder="' . esc_attr__( 'Off', 'handl-ai-connector-access-control' ) . '" /></p>';

		echo '<p style="margin-top:12px;"><strong>' . esc_html__( 'Plugin thresholds (optional)', 'handl-ai-connector-access-control' ) . '</strong></p>';
		echo '<p class="description">' . esc_html__( 'Leave a field blank to turn that plugin’s alert off. Each plugin sends a separate email when its estimate crosses the threshold.', 'handl-ai-connector-access-control' ) . '</p>';
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins_for_threshold = get_plugins();
		echo '<div class="handl-aicac-spend-threshold-plugins" style="max-height:220px;overflow:auto;border:1px solid #c3c4c7;padding:8px;max-width:36em;background:#fff;">';
		if ( empty( $plugins_for_threshold ) ) {
			echo '<p class="description">' . esc_html__( 'No installed plugins found.', 'handl-ai-connector-access-control' ) . '</p>';
		} else {
			echo '<table class="widefat striped" style="margin:0;"><thead><tr>';
			echo '<th scope="col">' . esc_html__( 'Plugin', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Threshold (USD)', 'handl-ai-connector-access-control' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( $plugins_for_threshold as $basename => $meta ) {
				$name  = isset( $meta['Name'] ) ? (string) $meta['Name'] : (string) $basename;
				$val   = isset( $plugin_thresholds[ $basename ] ) ? (string) $plugin_thresholds[ $basename ] : '';
				$field = 'handl-aicac-spend-th-' . md5( (string) $basename );
				echo '<tr>';
				echo '<td><label for="' . esc_attr( $field ) . '">' . esc_html( $name ) . '</label><br /><code style="font-size:11px;">' . esc_html( (string) $basename ) . '</code></td>';
				echo '<td><input type="number" step="0.01" min="0" max="1000000" class="small-text" id="' . esc_attr( $field ) . '" name="handl_aicac_spend_threshold_plugins[' . esc_attr( (string) $basename ) . ']" value="' . esc_attr( $val ) . '" placeholder="' . esc_attr__( 'Off', 'handl-ai-connector-access-control' ) . '" /></td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
		echo '</td>';
		echo '</tr>';

		// AICAC-ANOMALY: usage spike alerts (opt-in, default off).
		$anomaly_on       = ! empty( $policy['anomaly_alert_enabled'] );
		$anomaly_mult     = Anomaly::sanitize_multiplier( $policy['anomaly_multiplier'] ?? Anomaly::DEFAULT_MULTIPLIER );
		$anomaly_floor_c  = Anomaly::sanitize_floor_calls( $policy['anomaly_floor_calls'] ?? Anomaly::DEFAULT_FLOOR_CALLS );
		$anomaly_floor_s  = Anomaly::sanitize_floor_spend( $policy['anomaly_floor_spend'] ?? Anomaly::DEFAULT_FLOOR_SPEND );
		$anomaly_notice   = Anomaly::degradation_notice( $policy );
		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Usage spike alerts', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<td>';
		echo '<label><input type="checkbox" name="handl_aicac_anomaly_alert_enabled" value="1" ' . checked( $anomaly_on, true, false ) . ' /> ';
		echo esc_html__( 'Email me when a plugin’s AI usage spikes', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Off by default. Compares each plugin’s AI Client calls and estimated spend today with its daily average over the previous 7 days. Uses the blocked-call alert email address and optional webhook. Alerts do not block calls.', 'handl-ai-connector-access-control' ) . '</p>';
		if ( '' !== $anomaly_notice ) {
			echo '<p class="description notice notice-warning inline" style="padding:8px;"><strong>' . esc_html( $anomaly_notice ) . '</strong></p>';
		}
		echo '<p><label for="handl-aicac-anomaly-multiplier">' . esc_html__( 'Alert multiplier', 'handl-ai-connector-access-control' ) . '</label><br />';
		echo '<input type="number" step="0.1" min="1.5" max="50" class="small-text" id="handl-aicac-anomaly-multiplier" name="handl_aicac_anomaly_multiplier" value="' . esc_attr( (string) $anomaly_mult ) . '" /> ';
		echo '<span class="description">' . esc_html__( 'Default: 3. An alert can fire when today’s usage reaches three times the recent daily average.', 'handl-ai-connector-access-control' ) . '</span></p>';
		echo '<p><label for="handl-aicac-anomaly-floor-calls">' . esc_html__( 'Minimum calls before an alert', 'handl-ai-connector-access-control' ) . '</label><br />';
		echo '<input type="number" step="1" min="1" max="100000" class="small-text" id="handl-aicac-anomaly-floor-calls" name="handl_aicac_anomaly_floor_calls" value="' . esc_attr( (string) $anomaly_floor_c ) . '" /> ';
		echo '<span class="description">' . esc_html__( 'Default: 20. Call-volume alerts do not fire until a plugin reaches this many calls today.', 'handl-ai-connector-access-control' ) . '</span></p>';
		echo '<p><label for="handl-aicac-anomaly-floor-spend">' . esc_html__( 'Minimum estimated spend before an alert (USD)', 'handl-ai-connector-access-control' ) . '</label><br />';
		echo '<input type="number" step="0.01" min="0.01" max="1000000" class="small-text" id="handl-aicac-anomaly-floor-spend" name="handl_aicac_anomaly_floor_spend" value="' . esc_attr( (string) $anomaly_floor_s ) . '" /> ';
		echo '<span class="description">' . esc_html__( 'Default: $1.00. Spend alerts do not fire until a plugin reaches this estimated amount today.', 'handl-ai-connector-access-control' ) . '</span></p>';
		echo '</td>';
		echo '</tr>';

		echo '</table>';
		$this->disclosure_close();
	}

	private function handle_save_rules(): bool {
		$this->require_admin_mutation( 'handl_aicac_save_policy' );

		// AICAC-SAVE-CONFLICT (#217): refuse stale pages before any write.
		if ( ! Save_Guard::check_posted_token() ) {
			return false;
		}

		$expected     = filter_input( INPUT_POST, 'handl_aicac_rules_expected', FILTER_VALIDATE_INT );
		$posted_rules = filter_input( INPUT_POST, 'handl_aicac_rule', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		if ( ! Policy::posted_rules_match_expected( $posted_rules, $expected ) ) {
			$this->rules_save_truncated = true;
			return false;
		}

		// Raw option, not get_policy(): the read path injects defaults and
		// bool-casts that would otherwise persist as unrelated key changes.
		$stored = get_option( Plugin::OPTION_KEY );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$policy = $this->build_rules_policy_from_post( $stored, true );
		$policy = Policy::omit_unsolicited_defaults( $policy, $stored );
		$report = Policy_Checks::evaluate_all( $policy );
		$fails  = $report['failures'];
		if ( ! empty( $fails ) ) {
			set_transient(
				Policy_Checks::preview_transient_key( get_current_user_id() ),
				array(
					'policy'   => $policy,
					'failures' => $fails,
					'source'   => 'manual',
				),
				Policy_Checks::PREVIEW_TTL
			);
			wp_safe_redirect(
				self::redirect_url( array(
						'handl_aicac_tab'            => 'policy-tools',
						'handl_aicac_checks_confirm' => '1',
					) )
			);
			exit;
		}

		Policy::save_policy( $policy );
		Policy_Checks::after_policy_saved( $policy, null );
		return true;
	}

	/**
	 * Protections screen save — site-wide gates only, no plugin matrix.
	 */
	private function handle_save_protections(): bool {
		$this->require_admin_mutation( 'handl_aicac_save_policy' );

		$stored = get_option( Plugin::OPTION_KEY );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$policy = $stored;

		$posted_default = filter_input( INPUT_POST, 'handl_aicac_default', FILTER_UNSAFE_RAW );
		if ( null !== $posted_default && false !== $posted_default ) {
			$policy['default'] = ( 'deny' === sanitize_text_field( (string) $posted_default ) ) ? 'deny' : 'allow';
		}

		$posted_unknown = filter_input( INPUT_POST, 'handl_aicac_unknown_operation', FILTER_UNSAFE_RAW );
		if ( null !== $posted_unknown && false !== $posted_unknown ) {
			$policy['unknown_operation'] = Policy::sanitize_unknown_operation( $posted_unknown );
		}

		$posted_tools = filter_input( INPUT_POST, 'handl_aicac_denied_tools', FILTER_UNSAFE_RAW );
		if ( null === $posted_tools || false === $posted_tools || '' === $posted_tools ) {
			$posted_tools = filter_input( INPUT_POST, 'handl_aicac_denied_abilities', FILTER_UNSAFE_RAW );
		}
		if ( null !== $posted_tools && false !== $posted_tools ) {
			$policy['denied_tools'] = Policy::sanitize_denied_tools( (string) $posted_tools );
		}

		$this->apply_kill_switch_settings_from_post( $policy, true );
		$this->apply_shadow_block_settings_from_post( $policy, true );
		$this->apply_role_gate_settings_from_post( $policy, true );
		$this->apply_new_plugin_settings_from_post( $policy, true );
		$this->apply_model_force_settings_from_post( $policy, true );
		$this->apply_quiet_hours_settings_from_post( $policy );
		Residency::save_from_post();

		$policy = Policy::omit_unsolicited_defaults( $policy, $stored );
		$report = Policy_Checks::evaluate_all( $policy );
		$fails  = $report['failures'];
		if ( ! empty( $fails ) ) {
			set_transient(
				Policy_Checks::preview_transient_key( get_current_user_id() ),
				array(
					'policy'   => $policy,
					'failures' => $fails,
					'source'   => 'manual',
				),
				Policy_Checks::PREVIEW_TTL
			);
			wp_safe_redirect( self::screen_url( 'policy-tools', array( 'handl_aicac_checks_confirm' => '1' ) ) );
			exit;
		}

		Policy::save_policy( $policy );
		Policy_Checks::after_policy_saved( $policy, null );
		return true;
	}

	/**
	 * AICAC-TEMP-ALLOW: one-click renew of an expired temporary allow (+7 days).
	 */
	private function handle_renew_temp_allow(): void {
		$this->require_admin_mutation( 'handl_aicac_renew_temp_allow' );

		$plugin = isset( $_POST['handl_aicac_renew_plugin'] )
			? sanitize_text_field( wp_unslash( (string) $_POST['handl_aicac_renew_plugin'] ) )
			: '';
		if ( '' === $plugin ) {
			return;
		}

		$updated = Temp_Allow::renew_allow_on_policy( Policy::get_policy(), $plugin );
		if ( false === $updated ) {
			return;
		}
		Policy::save_policy( $updated );

		$redirect = self::redirect_url( array(
				'page'                => 'handl-ai-connector-access-control',
				'handl_aicac_tab'     => 'rules',
				'handl_aicac_renewed' => '1',
			) );
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * AICAC-REVIEW-DUE: stamp last_reviewed. Does not change allow/deny.
	 */
	private function handle_confirm_review_due(): void {
		$this->require_admin_mutation( 'handl_aicac_confirm_review_due' );

		$stored = get_option( Plugin::OPTION_KEY );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$names = array();
		if ( isset( $_POST['handl_aicac_confirm_all_due'] ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			$installed = function_exists( 'get_plugins' ) ? get_plugins() : array();
			$names     = Review_Due::due_basenames( $stored, is_array( $installed ) ? $installed : array() );
		} else {
			$single = isset( $_POST['handl_aicac_confirm_plugin'] )
				? Plugin_Profile::sanitize_plugin( wp_unslash( (string) $_POST['handl_aicac_confirm_plugin'] ) )
				: '';
			$posted = filter_input( INPUT_POST, 'handl_aicac_review_plugins', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
			if ( '' !== $single ) {
				$names[] = $single;
			} elseif ( is_array( $posted ) ) {
				foreach ( $posted as $basename ) {
					$clean = Plugin_Profile::sanitize_plugin( (string) $basename );
					if ( '' !== $clean ) {
						$names[] = $clean;
					}
				}
			}
		}
		if ( empty( $names ) ) {
			return;
		}

		$n = Review_Due::confirm( $stored, $names );
		if ( $n < 1 ) {
			return;
		}

		wp_safe_redirect(
			self::redirect_url(
				array(
					'page'                         => 'handl-ai-connector-access-control',
					'handl_aicac_tab'              => 'rules',
					'handl_aicac_review_confirmed' => (string) $n,
				)
			)
		);
		exit;
	}

	/**
	 * AICAC-REVIEW-QUEUE: postpone selected due rules. Does not change allow/deny.
	 */
	private function handle_snooze_review_due(): void {
		$this->require_admin_mutation( 'handl_aicac_snooze_review_due' );

		$posted = filter_input( INPUT_POST, 'handl_aicac_review_plugins', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		$names  = array();
		if ( is_array( $posted ) ) {
			foreach ( $posted as $basename ) {
				$clean = Plugin_Profile::sanitize_plugin( (string) $basename );
				if ( '' !== $clean ) {
					$names[] = $clean;
				}
			}
		}
		if ( empty( $names ) ) {
			return;
		}

		$stored = get_option( Plugin::OPTION_KEY );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$n = Review_Due::snooze( $stored, $names, Review_Due::SNOOZE_DAYS );
		if ( $n < 1 ) {
			return;
		}

		wp_safe_redirect(
			self::redirect_url(
				array(
					'page'                       => 'handl-ai-connector-access-control',
					'handl_aicac_tab'            => 'rules',
					'handl_aicac_review_snoozed' => (string) $n,
				)
			)
		);
		exit;
	}

	/**
	 * AICAC-REVIEW-DUE: 30/90/180/off window.
	 */
	private function handle_save_review_due_window(): void {
		$this->require_admin_mutation( 'handl_aicac_save_review_due_window' );

		$stored = get_option( Plugin::OPTION_KEY );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$stored['review_due_days'] = Review_Due::sanitize_days(
			filter_input( INPUT_POST, 'handl_aicac_review_due_days', FILTER_UNSAFE_RAW )
		);
		Policy::save_policy( $stored );

		wp_safe_redirect(
			self::redirect_url(
				array(
					'page'                      => 'handl-ai-connector-access-control',
					'handl_aicac_tab'           => 'rules',
					'handl_aicac_review_window' => '1',
				)
			)
		);
		exit;
	}

	/**
	 * AICAC-SNOOZE: start a per-plugin alert mute.
	 */
	private function handle_snooze_alerts(): void {
		$this->require_admin_mutation( 'handl_aicac_snooze_alerts' );

		$plugin = '';
		$preset = '';
		// Preferred: one button value "basename|preset" (no nested forms).
		if ( isset( $_POST['handl_aicac_snooze_spec'] ) ) {
			$spec = sanitize_text_field( wp_unslash( (string) $_POST['handl_aicac_snooze_spec'] ) );
			$parts = explode( '|', $spec, 2 );
			if ( 2 === count( $parts ) ) {
				$plugin = Plugin_Profile::sanitize_plugin( $parts[0] );
				$preset = Alert_Snooze::sanitize_preset( $parts[1] );
			}
		}
		if ( '' === $plugin && isset( $_POST['handl_aicac_snooze_plugin'] ) ) {
			$plugin = Plugin_Profile::sanitize_plugin( wp_unslash( (string) $_POST['handl_aicac_snooze_plugin'] ) );
		}
		if ( '' === $preset && isset( $_POST['handl_aicac_snooze_preset'] ) ) {
			$preset = Alert_Snooze::sanitize_preset( wp_unslash( (string) $_POST['handl_aicac_snooze_preset'] ) );
		}
		$tab = isset( $_POST['handl_aicac_tab'] ) ? sanitize_key( wp_unslash( (string) $_POST['handl_aicac_tab'] ) ) : 'rules';
		if ( ! in_array( $tab, array( 'dashboard', 'rules', 'activity' ), true ) ) {
			$tab = 'rules';
		}
		if ( '' === $plugin || '' === $preset ) {
			return;
		}
		if ( ! Alert_Snooze::set( $plugin, $preset ) ) {
			return;
		}

		$args = array(
			'page'               => 'handl-ai-connector-access-control',
			'handl_aicac_tab'    => $tab,
			'handl_aicac_snoozed' => '1',
		);
		if ( 'activity' === $tab && '' !== $plugin ) {
			$args['handl_aicac_plugin'] = $plugin;
		}
		wp_safe_redirect( self::redirect_url( $args ) );
		exit;
	}

	/**
	 * AICAC-SNOOZE: cancel a per-plugin alert mute.
	 */
	private function handle_cancel_alert_snooze(): void {
		$this->require_admin_mutation( 'handl_aicac_cancel_alert_snooze' );

		$plugin = isset( $_POST['handl_aicac_snooze_plugin'] )
			? Plugin_Profile::sanitize_plugin( wp_unslash( (string) $_POST['handl_aicac_snooze_plugin'] ) )
			: '';
		$tab = isset( $_POST['handl_aicac_tab'] ) ? sanitize_key( wp_unslash( (string) $_POST['handl_aicac_tab'] ) ) : 'rules';
		if ( ! in_array( $tab, array( 'dashboard', 'rules', 'activity' ), true ) ) {
			$tab = 'rules';
		}
		if ( '' === $plugin ) {
			return;
		}
		$result = Alert_Snooze::cancel( $plugin );

		$args = array(
			'page'                         => 'handl-ai-connector-access-control',
			'handl_aicac_tab'              => $tab,
			'handl_aicac_snooze_cancelled' => '1',
			'handl_aicac_snooze_suppressed'=> (string) (int) ( $result['suppressed'] ?? 0 ),
		);
		if ( 'activity' === $tab && '' !== $plugin ) {
			$args['handl_aicac_plugin'] = $plugin;
		}
		wp_safe_redirect( self::redirect_url( $args ) );
		exit;
	}

	/**
	 * Build a policy array from Rules-tab POST fields.
	 *
	 * @param array<string,mixed> $base          Saved policy used as the starting point.
	 * @param bool                $merge_missing When true (save + simulator), keep base
	 *                                           plugin / operation / force rules for keys
	 *                                           absent from POST so a partial or filtered
	 *                                           POST does not wipe stored rules. Empty
	 *                                           posted selects still mean "Default".
	 * @return array<string,mixed>
	 */
	private function build_rules_policy_from_post( array $base, bool $merge_missing = false ): array {
		$policy = $base;

		$posted_default = filter_input( INPUT_POST, 'handl_aicac_default', FILTER_UNSAFE_RAW );
		if ( null !== $posted_default && false !== $posted_default ) {
			$policy['default'] = ( 'deny' === sanitize_text_field( (string) $posted_default ) ) ? 'deny' : 'allow';
		}

		$posted_unknown = filter_input( INPUT_POST, 'handl_aicac_unknown_operation', FILTER_UNSAFE_RAW );
		if ( null !== $posted_unknown && false !== $posted_unknown ) {
			$policy['unknown_operation'] = Policy::sanitize_unknown_operation( $posted_unknown );
		}

		$posted_rules = filter_input( INPUT_POST, 'handl_aicac_rule', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		if ( $merge_missing ) {
			$base_rules = isset( $base['plugins'] ) && is_array( $base['plugins'] ) ? $base['plugins'] : array();
			$policy['plugins'] = Policy::merge_posted_plugin_rules( $base_rules, $posted_rules );
		} else {
			$rules = array();
			if ( is_array( $posted_rules ) ) {
				foreach ( $posted_rules as $basename => $rule ) {
					$basename = sanitize_text_field( (string) $basename );
					$rule     = sanitize_text_field( (string) $rule );
					if ( '' === $basename ) {
						continue;
					}
					if ( 'allow' === $rule || 'deny' === $rule ) {
						$rules[ $basename ] = $rule;
					}
				}
			}
			$policy['plugins'] = $rules;
		}
		$rules = $policy['plugins'];

		// AICAC-TEMP-ALLOW: optional expiry presets for Allow rules.
		$expires        = $merge_missing && isset( $base['plugin_expires'] ) && is_array( $base['plugin_expires'] )
			? Temp_Allow::sanitize_plugin_expires( $base['plugin_expires'] )
			: array();
		$posted_presets = filter_input( INPUT_POST, 'handl_aicac_expire_preset', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		$posted_dates   = filter_input( INPUT_POST, 'handl_aicac_expire_date', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		if ( ! is_array( $posted_presets ) ) {
			$posted_presets = array();
		}
		if ( ! is_array( $posted_dates ) ) {
			$posted_dates = array();
		}
		if ( ! $merge_missing ) {
			$expires = array();
		}
		$now = time();
		foreach ( $rules as $basename => $rule ) {
			if ( 'allow' !== (string) $rule ) {
				unset( $expires[ $basename ] );
				continue;
			}
			if ( ! array_key_exists( $basename, $posted_presets ) ) {
				if ( ! $merge_missing ) {
					unset( $expires[ $basename ] );
				}
				continue;
			}
			$ts = Temp_Allow::resolve_posted_expiry(
				$posted_presets[ $basename ] ?? '',
				$posted_dates[ $basename ] ?? '',
				$now
			);
			if ( null === $ts ) {
				unset( $expires[ $basename ] );
			} else {
				$expires[ $basename ] = $ts;
			}
		}
		if ( array() !== $expires || array_key_exists( 'plugin_expires', $base ) ) {
			$policy['plugin_expires'] = $expires;
		} else {
			unset( $policy['plugin_expires'] );
		}

		// AICAC-NOTE (#125): optional why notes per explicit rule.
		$notes         = $merge_missing && isset( $base['plugin_notes'] ) && is_array( $base['plugin_notes'] )
			? Rule_Notes::sanitize_plugin_notes( $base['plugin_notes'] )
			: array();
		$posted_notes  = filter_input( INPUT_POST, 'handl_aicac_rule_note', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		if ( ! is_array( $posted_notes ) ) {
			$posted_notes = array();
		}
		if ( ! $merge_missing ) {
			$notes = array();
		}
		foreach ( $rules as $basename => $rule ) {
			if ( 'allow' !== (string) $rule && 'deny' !== (string) $rule ) {
				unset( $notes[ $basename ] );
				continue;
			}
			if ( ! array_key_exists( $basename, $posted_notes ) ) {
				if ( ! $merge_missing ) {
					unset( $notes[ $basename ] );
				}
				continue;
			}
			$clean = Rule_Notes::sanitize_note( $posted_notes[ $basename ] ?? '' );
			if ( '' === $clean ) {
				unset( $notes[ $basename ] );
			} else {
				$notes[ $basename ] = $clean;
			}
		}
		// Drop notes for plugins no longer explicit.
		foreach ( array_keys( $notes ) as $basename ) {
			if ( ! isset( $rules[ $basename ] ) ) {
				unset( $notes[ $basename ] );
			}
		}
		if ( array() !== $notes || array_key_exists( 'plugin_notes', $base ) ) {
			$policy['plugin_notes'] = $notes;
		} else {
			unset( $policy['plugin_notes'] );
		}

		$posted_ops = filter_input( INPUT_POST, 'handl_aicac_operation', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		if ( is_array( $posted_ops ) ) {
			$sanitized_ops = Policy::sanitize_operations( $posted_ops );
			if ( $merge_missing ) {
				$base_ops = isset( $base['operations'] ) && is_array( $base['operations'] ) ? $base['operations'] : array();
				$policy['operations'] = array_replace_recursive( $base_ops, $sanitized_ops );
			} else {
				$policy['operations'] = $sanitized_ops;
			}
		} elseif ( ! $merge_missing ) {
			$policy['operations'] = array();
		}

		// Accept new field name; also read legacy POST key during transition.
		$posted_tools = filter_input( INPUT_POST, 'handl_aicac_denied_tools', FILTER_UNSAFE_RAW );
		if ( null === $posted_tools || false === $posted_tools || '' === $posted_tools ) {
			$posted_tools = filter_input( INPUT_POST, 'handl_aicac_denied_abilities', FILTER_UNSAFE_RAW );
		}
		if ( null !== $posted_tools && false !== $posted_tools ) {
			$policy['denied_tools'] = Policy::sanitize_denied_tools( (string) $posted_tools );
		}

		$this->apply_kill_switch_settings_from_post( $policy, $merge_missing );
		$this->apply_shadow_block_settings_from_post( $policy, $merge_missing );
		$this->apply_role_gate_settings_from_post( $policy, $merge_missing );
		$this->apply_new_plugin_settings_from_post( $policy, $merge_missing );
		$this->apply_model_force_settings_from_post( $policy, $merge_missing );
		$this->apply_plugin_budget_settings_from_post( $policy, $base );
		$this->apply_plugin_rate_cap_settings_from_post( $policy, $base );

		// AICAC-NEWPLUGIN: explicit Allow/Deny on save completes review.
		$policy = New_Plugin::clear_reviewed_from_plugins_map( $policy );

		return $policy;
	}

	/**
	 * AICAC-SIM: dry-run draft Rules-tab settings against Policy::evaluate (no save, no outbound).
	 */
	private function handle_simulate_policy(): void {
		$this->require_admin_mutation( 'handl_aicac_save_policy' );

		$saved = Policy::get_policy();
		$draft = $this->build_rules_policy_from_post( $saved, true );

		$mode = isset( $_POST['handl_aicac_sim_mode'] )
			? sanitize_key( wp_unslash( (string) $_POST['handl_aicac_sim_mode'] ) )
			: 'hypothetical';
		if ( 'replay' !== $mode ) {
			$mode = 'hypothetical';
		}

		$result = array(
			'mode'  => $mode,
			'draft' => true,
		);

		if ( 'hypothetical' === $mode ) {
			$plugin = isset( $_POST['handl_aicac_sim_plugin'] )
				? sanitize_text_field( wp_unslash( (string) $_POST['handl_aicac_sim_plugin'] ) )
				: '';
			$operation = isset( $_POST['handl_aicac_sim_operation'] )
				? sanitize_text_field( wp_unslash( (string) $_POST['handl_aicac_sim_operation'] ) )
				: '';
			$armed_raw = isset( $_POST['handl_aicac_sim_tools'] )
				? wp_unslash( (string) $_POST['handl_aicac_sim_tools'] )
				: '';
			$armed_raw = str_replace( array( ',', ';' ), "\n", $armed_raw );
			$armed     = Policy::sanitize_denied_tools( $armed_raw );

			$family = '' !== $operation ? Operations::family_from_operation( $operation ) : null;
			$eval   = Policy_Simulator::evaluate_call(
				$draft,
				'' !== $plugin ? $plugin : null,
				'' !== $operation ? $operation : null,
				$armed,
				$family
			);
			$verdict = Policy_Simulator::verdict_from_eval( $eval );

			$result['plugin']    = $plugin;
			$result['operation'] = $operation;
			$result['family']    = is_string( $family ) ? $family : '';
			$result['eval']      = $eval;
			$result['verdict']   = $verdict;
		} else {
			$limit = Policy_Simulator::sanitize_replay_limit(
				isset( $_POST['handl_aicac_sim_limit'] )
					? wp_unslash( (string) $_POST['handl_aicac_sim_limit'] )
					: Policy_Simulator::DEFAULT_REPLAY_LIMIT
			);
			$log = Policy::get_retained_log();
			$diff = Policy_Simulator::replay_diff(
				$saved,
				$draft,
				$log,
				$limit,
				array(
					'log_enabled'      => ! empty( $saved['log_enabled'] ),
					'audit_only'       => ! empty( $saved['audit_only'] ),
					'log_max_age_days' => $saved['log_max_age_days'] ?? null,
					'log_limit'        => $saved['log_limit'] ?? null,
				)
			);
			$result['limit'] = $limit;
			$result['diff']  = $diff;
		}

		$this->sim_result = $result;
		Checklist::mark_simulator_tried();
	}

	/**
	 * Rules-tab "Test this policy" panel (AICAC-SIM).
	 *
	 * @param array<string,mixed>      $policy
	 * @param array<string,array|mixed> $plugins
	 * @param array<int,mixed>         $log
	 */
	private function render_policy_simulator_panel( array $policy, array $plugins, array $log, string $form_id ): void {
		$mode = is_array( $this->sim_result ) ? (string) ( $this->sim_result['mode'] ?? 'hypothetical' ) : 'hypothetical';
		if ( 'replay' !== $mode ) {
			$mode = 'hypothetical';
		}

		$sel_plugin = is_array( $this->sim_result ) ? (string) ( $this->sim_result['plugin'] ?? '' ) : '';
		$sel_op     = is_array( $this->sim_result ) ? (string) ( $this->sim_result['operation'] ?? '' ) : 'generate_text';
		$sel_limit  = is_array( $this->sim_result ) && isset( $this->sim_result['limit'] )
			? (int) $this->sim_result['limit']
			: Policy_Simulator::DEFAULT_REPLAY_LIMIT;

		$ops = array(
			'generate_text'                     => __( 'Text generation (generate_text)', 'handl-ai-connector-access-control' ),
			'generate_image'                    => __( 'Image generation (generate_image)', 'handl-ai-connector-access-control' ),
			'generate_speech'                   => __( 'Speech generation (generate_speech)', 'handl-ai-connector-access-control' ),
			'convert_text_to_speech'            => __( 'Text to speech (convert_text_to_speech)', 'handl-ai-connector-access-control' ),
			'generate_video'                    => __( 'Video generation (generate_video)', 'handl-ai-connector-access-control' ),
			'is_supported_for_music_generation' => __( 'Other or unknown operation (for example, music)', 'handl-ai-connector-access-control' ),
		);

		echo '<div class="handl-aicac-sim-panel" id="handl-aicac-sim-panel" data-rules-form="' . esc_attr( $form_id ) . '">';
		echo '<h2>' . esc_html__( 'Test this policy', 'handl-ai-connector-access-control' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Preview how the rules on this screen would handle AI Client calls before you save. No AI call is sent, and the test uses the same decision process as live traffic.', 'handl-ai-connector-access-control' ) . '</p>';

		// Panel is rendered inside the rules <form> ($form_id); controls are native
		// descendants (no form=) so Run test includes handl_aicac_action=simulate_policy
		// under both native clicks and shared Chrome automation.

		echo '<fieldset class="handl-aicac-sim-mode">';
		echo '<legend class="screen-reader-text">' . esc_html__( 'Test mode', 'handl-ai-connector-access-control' ) . '</legend>';
		echo '<label><input type="radio" name="handl_aicac_sim_mode" value="hypothetical" ' . checked( $mode, 'hypothetical', false ) . ' /> ';
		echo esc_html__( 'Test a sample call', 'handl-ai-connector-access-control' ) . '</label> ';
		echo '<label><input type="radio" name="handl_aicac_sim_mode" value="replay" ' . checked( $mode, 'replay', false ) . ' /> ';
		echo esc_html__( 'Replay saved activity', 'handl-ai-connector-access-control' ) . '</label>';
		echo '</fieldset>';

		echo '<table class="form-table handl-aicac-sim-fields" role="presentation">';
		echo '<tr class="handl-aicac-sim-hyp">';
		echo '<th scope="row"><label for="handl-aicac-sim-plugin">' . esc_html__( 'Plugin', 'handl-ai-connector-access-control' ) . '</label></th>';
		echo '<td><select name="handl_aicac_sim_plugin" id="handl-aicac-sim-plugin">';
		echo '<option value="">' . esc_html__( 'Unknown or no plugin', 'handl-ai-connector-access-control' ) . '</option>';
		foreach ( $plugins as $basename => $meta ) {
			$basename = (string) $basename;
			$label    = is_array( $meta ) && isset( $meta['Name'] ) ? (string) $meta['Name'] : $basename;
			echo '<option value="' . esc_attr( $basename ) . '" ' . selected( $sel_plugin, $basename, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';

		echo '<tr class="handl-aicac-sim-hyp">';
		echo '<th scope="row"><label for="handl-aicac-sim-operation">' . esc_html__( 'Operation', 'handl-ai-connector-access-control' ) . '</label></th>';
		echo '<td><select name="handl_aicac_sim_operation" id="handl-aicac-sim-operation">';
		foreach ( $ops as $op_id => $op_label ) {
			echo '<option value="' . esc_attr( $op_id ) . '" ' . selected( $sel_op, $op_id, false ) . '>' . esc_html( $op_label ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'AI type rules use the operation family, such as Text or Image.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '</td></tr>';

		echo '<tr class="handl-aicac-sim-hyp">';
		echo '<th scope="row"><label for="handl-aicac-sim-tools">' . esc_html__( 'Tools offered to the AI (optional)', 'handl-ai-connector-access-control' ) . '</label></th>';
		echo '<td><input type="text" class="regular-text code" name="handl_aicac_sim_tools" id="handl-aicac-sim-tools" value="" placeholder="namespace/tool" />';
		echo '<p class="description">' . esc_html__( 'Enter tool names separated by commas or new lines. Use this to test rules that block specific tools.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '</td></tr>';

		echo '<tr class="handl-aicac-sim-replay">';
		echo '<th scope="row"><label for="handl-aicac-sim-limit">' . esc_html__( 'Calls to replay', 'handl-ai-connector-access-control' ) . '</label></th>';
		echo '<td><input type="number" class="small-text" min="1" max="1000" name="handl_aicac_sim_limit" id="handl-aicac-sim-limit" value="' . esc_attr( (string) $sel_limit ) . '" />';
		echo '<p class="description">' . esc_html__( 'Replays the newest saved AI Client calls. Direct connections outside the AI Client are skipped because these rules do not control them.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '</td></tr>';
		echo '</table>';

		echo '<p>';
		echo '<button type="submit" class="button button-secondary" name="handl_aicac_action" value="simulate_policy" id="handl-aicac-sim-run" data-aicac-action="simulate_policy">';
		echo esc_html__( 'Run test', 'handl-ai-connector-access-control' );
		echo '</button>';
		echo ' <span class="description">' . esc_html__( 'Your rules will not be saved.', 'handl-ai-connector-access-control' ) . '</span>';
		echo '</p>';

		if ( is_array( $this->sim_result ) ) {
			$this->render_policy_simulator_result( $this->sim_result, $plugins );
		}

		echo '</div>';
	}

	/**
	 * @param array<string,mixed>       $result
	 * @param array<string,array|mixed> $plugins
	 */
	private function render_policy_simulator_result( array $result, array $plugins ): void {
		$mode = (string) ( $result['mode'] ?? '' );
		echo '<div class="handl-aicac-sim-result notice notice-info inline" role="status">';

		if ( 'hypothetical' === $mode ) {
			$verdict = is_array( $result['verdict'] ?? null ) ? $result['verdict'] : array();
			$chip    = (string) ( $verdict['chip'] ?? '' );
			$allowed = ! empty( $verdict['allowed'] );
			$class   = $allowed ? 'handl-aicac-badge--allow' : 'handl-aicac-badge--deny';
			echo '<p><strong>' . esc_html__( 'Sample call result', 'handl-ai-connector-access-control' ) . ':</strong> ';
			echo '<span class="handl-aicac-badge ' . esc_attr( $class ) . '">' . esc_html( $chip ) . '</span></p>';
			$plugin = (string) ( $result['plugin'] ?? '' );
			$op     = (string) ( $result['operation'] ?? '' );
			$pname  = $plugin;
			if ( $plugin && isset( $plugins[ $plugin ]['Name'] ) ) {
				$pname = (string) $plugins[ $plugin ]['Name'];
			}
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: 1: plugin label, 2: operation name */
					__( 'Plugin: %1$s · Operation: %2$s', 'handl-ai-connector-access-control' ),
					'' !== $pname ? $pname : __( 'Unknown', 'handl-ai-connector-access-control' ),
					'' !== $op ? $op : __( 'None', 'handl-ai-connector-access-control' )
				)
			) . '</p>';
			echo '</div>';
			return;
		}

		$diff = is_array( $result['diff'] ?? null ) ? $result['diff'] : array();
		if ( ! empty( $diff['empty'] ) ) {
			$why = (string) ( $diff['empty_reason'] ?? '' );
			echo '<p>' . esc_html( $why !== '' ? $why : __( 'No saved activity to replay.', 'handl-ai-connector-access-control' ) ) . '</p>';
			echo '</div>';
			return;
		}

		$blocked_n = (int) ( $diff['now_blocked_count'] ?? 0 );
		$allowed_n = (int) ( $diff['now_allowed_count'] ?? 0 );
		$scanned   = (int) ( $diff['scanned'] ?? 0 );
		$unchanged = (int) ( $diff['unchanged'] ?? 0 );

		echo '<p><strong>' . esc_html__( 'Replay summary', 'handl-ai-connector-access-control' ) . '</strong></p>';
		echo '<ul>';
		echo '<li>' . esc_html(
			sprintf(
				/* translators: %d: call count */
				__( 'Allowed before, blocked now: %d', 'handl-ai-connector-access-control' ),
				$blocked_n
			)
		) . '</li>';
		echo '<li>' . esc_html(
			sprintf(
				/* translators: %d: call count */
				__( 'Blocked before, allowed now: %d', 'handl-ai-connector-access-control' ),
				$allowed_n
			)
		) . '</li>';
		echo '<li>' . esc_html(
			sprintf(
				/* translators: 1: scanned count, 2: unchanged count */
				__( 'Saved calls compared: %1$d. Unchanged: %2$d.', 'handl-ai-connector-access-control' ),
				$scanned,
				$unchanged
			)
		) . '</li>';
		echo '</ul>';

		$blocked_rows = is_array( $diff['now_blocked'] ?? null ) ? $diff['now_blocked'] : array();
		$allowed_rows = is_array( $diff['now_allowed'] ?? null ) ? $diff['now_allowed'] : array();
		if ( ! empty( $blocked_rows ) ) {
			echo '<p><strong>' . esc_html__( 'Allowed before, blocked now', 'handl-ai-connector-access-control' ) . '</strong></p>';
			$this->render_sim_delta_list( $blocked_rows, $plugins );
		}
		if ( ! empty( $allowed_rows ) ) {
			echo '<p><strong>' . esc_html__( 'Blocked before, allowed now', 'handl-ai-connector-access-control' ) . '</strong></p>';
			$this->render_sim_delta_list( $allowed_rows, $plugins );
		}

		echo '</div>';
	}

	/**
	 * @param list<array{plugin?:string,operation?:string,reason?:string}> $rows
	 * @param array<string,array|mixed>                                    $plugins
	 */
	private function render_sim_delta_list( array $rows, array $plugins ): void {
		echo '<ul class="handl-aicac-sim-delta-list">';
		foreach ( $rows as $row ) {
			$plugin = (string) ( $row['plugin'] ?? '' );
			$op     = (string) ( $row['operation'] ?? '' );
			$reason = (string) ( $row['reason'] ?? '' );
			$label  = $plugin;
			if ( $plugin && isset( $plugins[ $plugin ]['Name'] ) ) {
				$label = (string) $plugins[ $plugin ]['Name'];
			}
			if ( '' === $label ) {
				$label = __( 'Unknown plugin', 'handl-ai-connector-access-control' );
			}
			$line = $label;
			if ( '' !== $op ) {
				$line .= ' · ' . $op;
			}
			if ( '' !== $reason ) {
				$line .= ' — ' . Policy_Simulator::reason_label( $reason );
			}
			echo '<li><code>' . esc_html( $line ) . '</code></li>';
		}
		echo '</ul>';
	}

	/**
	 * AICAC-BULK: set allow/deny for checked plugin rows only.
	 *
	 * Reuses handl_aicac_save_policy nonce + manage_options page gate.
	 * Does not rewrite capability-family or model-force maps.
	 */
	private function handle_bulk_plugin_rules(): void {
		$this->require_admin_mutation( 'handl_aicac_save_policy' );

		$posted_action = filter_input( INPUT_POST, 'handl_aicac_bulk_action', FILTER_UNSAFE_RAW );
		$rule          = sanitize_text_field( (string) $posted_action );
		if ( 'allow' !== $rule && 'deny' !== $rule ) {
			$this->bulk_result = array( 'status' => 'invalid' );
			return;
		}

		$posted = filter_input( INPUT_POST, 'handl_aicac_bulk_plugins', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		$selected = is_array( $posted ) ? $posted : array();
		if ( empty( $selected ) ) {
			$this->bulk_result = array( 'status' => 'empty' );
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$installed = function_exists( 'get_plugins' ) ? get_plugins() : array();
		if ( ! is_array( $installed ) ) {
			$installed = array();
		}

		$policy = Policy::get_policy();
		$result = Policy::apply_bulk_plugin_rules( $policy, $selected, $rule, $installed );
		if ( false === $result ) {
			$this->bulk_result = array( 'status' => 'invalid' );
			return;
		}

		if ( 0 === (int) $result['updated'] ) {
			// All selections invalid/removed — treat as no-op notice, no save.
			$this->bulk_result = array( 'status' => 'empty' );
			return;
		}

		Policy::save_policy( $result['policy'] );
		$this->bulk_result = array(
			'status'  => 'ok',
			'updated' => (int) $result['updated'],
		);
	}

	/**
	 * @param array<string,mixed> $policy
	 */
	private function apply_model_force_settings_from_post( array &$policy, bool $merge_missing = false ): void {
		$this->require_admin_mutation( 'handl_aicac_save_policy' );

		$posted_map = filter_input( INPUT_POST, 'handl_aicac_model_force', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		if ( $merge_missing ) {
			$base_map = isset( $policy['model_force_plugins'] ) && is_array( $policy['model_force_plugins'] )
				? $policy['model_force_plugins']
				: array();
			$policy['model_force_plugins'] = Policy::merge_posted_model_force( $base_map, $posted_map );
		} else {
			$policy['model_force_plugins'] = Model_Force::sanitize_force_map( is_array( $posted_map ) ? $posted_map : array() );
		}

		$posted_ua = filter_input( INPUT_POST, 'handl_aicac_model_force_unattributed', FILTER_UNSAFE_RAW );
		if ( ! $merge_missing || ( null !== $posted_ua && false !== $posted_ua ) ) {
			$policy['model_force_unattributed']          = Model_Force::sanitize_unattributed_mode( $posted_ua );
			$policy['model_force_unattributed_provider'] = Model_Force::sanitize_id( filter_input( INPUT_POST, 'handl_aicac_model_force_unattributed_provider', FILTER_UNSAFE_RAW ) );
			$policy['model_force_unattributed_model']    = Model_Force::sanitize_id( filter_input( INPUT_POST, 'handl_aicac_model_force_unattributed_model', FILTER_UNSAFE_RAW ) );
		}

		// Legacy site-wide fields must not reappear.
		unset( $policy['model_force_enabled'], $policy['model_force_provider'], $policy['model_force_model'] );
	}

	/**
	 * EXPERIMENTAL per-plugin model force / downgrade (F4).
	 *
	 * Labeled experimental in words (not fine print). Relies on unsupported
	 * clone-sharing; final-route verification fail-closes on mismatch.
	 * Pins follow the detected caller (best-effort) — not a spend guarantee.
	 *
	 * @param array<string,mixed> $policy
	 * @param array<int,mixed>    $log
	 */
	private function render_model_force_settings( array $policy, string $form_id, array $log = array() ): void {
		$ua_mode  = Model_Force::sanitize_unattributed_mode( $policy['model_force_unattributed'] ?? 'none' );
		$ua_prov  = (string) ( $policy['model_force_unattributed_provider'] ?? '' );
		$ua_model = (string) ( $policy['model_force_unattributed_model'] ?? '' );
		$compat   = Model_Force::clone_compat_status();
		$health   = Model_Force::get_health();
		$force_n  = count( Model_Force::force_map( $policy ) );
		$unforced = Model_Force::count_unforced_unattributed( $log );

		echo '<h2>' . esc_html__( 'Model routing by plugin (experimental)', 'handl-ai-connector-access-control' ) . '</h2>';
		echo '<div class="notice notice-warning inline"><p>';
		echo '<strong>' . esc_html__( 'Experimental. Do not rely on this as a production control.', 'handl-ai-connector-access-control' ) . '</strong> ';
		echo esc_html__( 'Choose a provider and model in a plugin row to route allowed AI Client calls. Leave both fields blank for no routing. Plugin detection is best-effort and may be wrong or unavailable for cron, REST, shared libraries, and must-use plugins. A wrong match can apply the wrong route. This feature is experimental and not a spend guarantee.', 'handl-ai-connector-access-control' );
		echo '</p></div>';

		if ( $force_n > 0 || 'force' === $ua_mode ) {
			echo '<div class="notice notice-info inline"><p>';
			echo esc_html(
				sprintf(
					/* translators: %d: number of plugins with a force row */
					_n( '%d plugin has model routing configured.', '%d plugins have model routing configured.', $force_n, 'handl-ai-connector-access-control' ),
					$force_n
				)
			);
			if ( $unforced > 0 ) {
				echo ' <strong>' . esc_html(
					sprintf(
						/* translators: %d: unattributed unforced count */
						_n(
							'%d saved call ran without model routing because no plugin was detected.',
							'%d saved calls ran without model routing because no plugin was detected.',
							$unforced,
							'handl-ai-connector-access-control'
						),
						$unforced
					)
				) . '</strong>';
			} else {
				echo ' ' . esc_html__( 'No saved calls have run without model routing because no plugin was detected.', 'handl-ai-connector-access-control' );
			}
			echo '</p></div>';
		}

		echo '<table class="form-table" role="presentation">';
		echo '<tr>';
		echo '<th scope="row"><label for="handl-aicac-model-force-unattributed">' . esc_html__( 'Calls with no detected plugin', 'handl-ai-connector-access-control' ) . '</label></th>';
		echo '<td>';
		echo '<select name="handl_aicac_model_force_unattributed" id="handl-aicac-model-force-unattributed" form="' . esc_attr( $form_id ) . '">';
		$this->render_option( 'none', $ua_mode, __( 'Do not route (recommended)', 'handl-ai-connector-access-control' ) );
		$this->render_option( 'force', $ua_mode, __( 'Route to the provider and model below', 'handl-ai-connector-access-control' ) );
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Choose what happens when no plugin can be identified. The default is not to route these calls. The optional provider and model apply only to unidentified calls, not as a site-wide default.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<p style="margin-top:8px;">';
		echo '<label for="handl-aicac-model-force-ua-provider">' . esc_html__( 'Provider', 'handl-ai-connector-access-control' ) . '</label> ';
		echo '<input type="text" class="regular-text code" id="handl-aicac-model-force-ua-provider" name="handl_aicac_model_force_unattributed_provider" form="' . esc_attr( $form_id ) . '" value="' . esc_attr( $ua_prov ) . '" placeholder="openai" autocomplete="off" /> ';
		echo '<label for="handl-aicac-model-force-ua-model">' . esc_html__( 'Model', 'handl-ai-connector-access-control' ) . '</label> ';
		echo '<input type="text" class="regular-text code" id="handl-aicac-model-force-ua-model" name="handl_aicac_model_force_unattributed_model" form="' . esc_attr( $form_id ) . '" value="' . esc_attr( $ua_model ) . '" placeholder="gpt-4o-mini" autocomplete="off" />';
		echo '</p>';
		echo '<p class="description">' . esc_html__( 'Required only when routing unidentified calls. If either field is missing, no model route is applied.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '</td>';
		echo '</tr>';

		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Model-routing health', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<td>';
		if ( $compat['compatible'] ) {
			echo '<p style="margin:0;"><span class="dashicons dashicons-yes-alt" style="color:#00a32a;"></span> ';
			echo esc_html__( 'Compatibility check passed. This quick check does not prove that model routing will work. The final route is checked again before the provider call.', 'handl-ai-connector-access-control' );
			echo '</p>';
		} else {
			echo '<p style="margin:0;"><span class="dashicons dashicons-warning" style="color:#d63638;"></span> ';
			echo esc_html(
				sprintf(
					/* translators: %s: reason code */
					__( 'Compatibility check failed: %s. Model routing will not be applied.', 'handl-ai-connector-access-control' ),
					$compat['reason']
				)
			);
			echo '</p>';
		}
		$status = isset( $health['status'] ) ? (string) $health['status'] : '';
		if ( '' !== $status ) {
			echo '<p class="description" style="margin-top:6px;">';
			echo esc_html(
				sprintf(
					/* translators: %s: health status code */
					__( 'Last routing status: %s', 'handl-ai-connector-access-control' ),
					$status
				)
			);
			echo '</p>';
		}
		echo '</td>';
		echo '</tr>';
		echo '</table>';
	}

	/**
	 * Caller-intent tool deny-at-arming (F2). Distinct from MCP visibility.
	 *
	 * Matches any armed tool name — WordPress abilities (wpab__) and custom
	 * FunctionDeclarations. The registered-abilities checklist is a helper subset.
	 *
	 * @param array<string,mixed> $policy
	 */
	private function render_ability_arming_settings( array $policy, string $form_id ): void {
		$denied      = Policy::get_denied_tools( $policy );
		$denied_text = implode( "\n", $denied );
		$registered  = $this->list_registered_ability_names();

		echo '<h2>' . esc_html__( 'Blocked AI tools', 'handl-ai-connector-access-control' ) . '</h2>';
		echo '<div class="notice notice-info inline handl-aicac-ability-axis-notice"><p>';
		echo esc_html__( 'Choose which tools plugins may offer to an AI model. If a prompt includes a blocked WordPress ability or custom tool, the entire prompt is blocked before the model runs. This does not hide or unregister the tool elsewhere on your site. Matching is not case-sensitive.', 'handl-ai-connector-access-control' );
		echo '</p></div>';

		echo '<table class="form-table" role="presentation">';
		echo '<tr>';
		echo '<th scope="row"><label for="handl-aicac-denied-tools">' . esc_html__( 'Blocked tools', 'handl-ai-connector-access-control' ) . '</label></th>';
		echo '<td>';
		echo '<textarea name="handl_aicac_denied_tools" id="handl-aicac-denied-tools" form="' . esc_attr( $form_id ) . '" rows="6" cols="50" class="large-text code" placeholder="namespace/tool-name">' . esc_textarea( $denied_text ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'Enter one tool name per line, such as mainwp/add-site-v1. If a prompt offers any listed tool, the prompt is blocked before the model runs. Leave this empty to allow all tools. You may list custom tool names too.', 'handl-ai-connector-access-control' ) . '</p>';

		// Flag deny-list entries that match nothing currently registered (helper only).
		if ( ! empty( $denied ) ) {
			$inert = array();
			foreach ( $denied as $entry ) {
				if ( ! Policy::deny_entry_matches_registered( $entry, $registered ) ) {
					$inert[] = $entry;
				}
			}
			if ( ! empty( $inert ) ) {
				echo '<div class="notice notice-warning inline handl-aicac-inert-tools"><p>';
				echo esc_html__( 'Not registered now. The rule will apply if this ability or custom tool is added later:', 'handl-ai-connector-access-control' );
				echo ' <code>' . esc_html( implode( ', ', $inert ) ) . '</code>';
				echo '</p></div>';
			}
		}

		if ( ! empty( $registered ) ) {
			echo '<p class="description"><strong>' . esc_html__( 'Registered WordPress abilities you can add:', 'handl-ai-connector-access-control' ) . '</strong></p>';
			echo '<ul class="handl-aicac-registered-abilities">';
			foreach ( $registered as $name ) {
				// Case-insensitive check so checkbox reflects normalized matching.
				$checked = Policy::deny_entry_matches_registered( $name, $denied ) ? ' checked="checked"' : '';
				echo '<li><label>';
				echo '<input type="checkbox" class="handl-aicac-tool-quick-add" data-tool="' . esc_attr( $name ) . '"' . $checked . ' /> ';
				echo '<code>' . esc_html( $name ) . '</code>';
				echo '</label></li>';
			}
			echo '</ul>';
			echo '<p class="description">' . esc_html__( 'Use the checkboxes to add or remove names from the list above, then save your changes. This is not a complete list of tools you can block.', 'handl-ai-connector-access-control' ) . '</p>';
			echo '<script>';
			echo '(function(){var ta=document.getElementById("handl-aicac-denied-tools");if(!ta)return;';
			echo 'function lines(){return ta.value.split(/\\r\\n|\\r|\\n/).map(function(s){return s.trim();}).filter(Boolean);}';
			echo 'function write(arr){ta.value=arr.join("\\n");}';
			echo 'function idx(cur,n){var nl=n.toLowerCase();for(var i=0;i<cur.length;i++){if(cur[i].toLowerCase()===nl)return i;}return -1;}';
			echo 'document.querySelectorAll(".handl-aicac-tool-quick-add").forEach(function(cb){cb.addEventListener("change",function(){var n=cb.getAttribute("data-tool");var cur=lines();var i=idx(cur,n);if(cb.checked&&i<0)cur.push(n);if(!cb.checked&&i>=0)cur.splice(i,1);write(cur);});});';
			echo '})();';
			echo '</script>';
		} else {
			echo '<p class="description">' . esc_html__( 'No WordPress abilities are registered right now. You can still enter ability or custom tool names above to block them if they are added later.', 'handl-ai-connector-access-control' ) . '</p>';
		}

		echo '</td>';
		echo '</tr>';
		echo '</table>';
	}

	/**
	 * @return list<string>
	 */
	private function list_registered_ability_names(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}

		try {
			$abilities = wp_get_abilities();
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			return array();
		}

		if ( ! is_array( $abilities ) ) {
			return array();
		}

		$names = array();
		foreach ( $abilities as $ability ) {
			if ( is_object( $ability ) && method_exists( $ability, 'get_name' ) ) {
				$name = (string) $ability->get_name();
			} elseif ( is_string( $ability ) ) {
				$name = $ability;
			} else {
				continue;
			}
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}

		$names = array_values( array_unique( $names ) );
		sort( $names, SORT_STRING );
		return $names;
	}

	/**
	 * True when the Settings panel posted its sentinel. Unchecked checkboxes
	 * do not appear in POST; the sentinel is how we tell "off" from "absent".
	 */
	private function rules_settings_panel_posted(): bool {
		$posted = filter_input( INPUT_POST, 'handl_aicac_settings_present', FILTER_UNSAFE_RAW );
		return null !== $posted && false !== $posted && '' !== (string) $posted;
	}

	/**
	 * @param array<string,mixed> $policy
	 * @param bool                $merge_missing When true, leave stored kill-switch
	 *                                           keys alone unless the Settings panel
	 *                                           was in the submitted view.
	 */
	private function apply_kill_switch_settings_from_post( array &$policy, bool $merge_missing = false ): void {
		$this->require_admin_mutation( 'handl_aicac_save_policy' );

		if ( $merge_missing && ! $this->rules_settings_panel_posted() ) {
			return;
		}

		$posted_kill = filter_input( INPUT_POST, 'handl_aicac_kill_switch', FILTER_UNSAFE_RAW );
		$policy['kill_switch'] = ! empty( $posted_kill );

		$exceptions = array();
		$posted_exceptions = filter_input( INPUT_POST, 'handl_aicac_kill_exceptions', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		if ( is_array( $posted_exceptions ) ) {
			foreach ( $posted_exceptions as $basename ) {
				$basename = sanitize_text_field( (string) $basename );
				if ( '' !== $basename ) {
					$exceptions[] = $basename;
				}
			}
		}
		$policy['kill_switch_exceptions'] = array_values( array_unique( $exceptions ) );
	}

	/**
	 * AICAC-23: opt-in block of direct AI provider HTTP (Rules tab).
	 *
	 * @param array<string,mixed> $policy
	 * @param bool                $merge_missing When true, leave stored shadow-block
	 *                                           keys alone unless the Settings panel
	 *                                           was in the submitted view.
	 */
	private function apply_shadow_block_settings_from_post( array &$policy, bool $merge_missing = false ): void {
		$this->require_admin_mutation( 'handl_aicac_save_policy' );

		if ( $merge_missing && ! $this->rules_settings_panel_posted() ) {
			return;
		}

		$posted = filter_input( INPUT_POST, 'handl_aicac_shadow_block_enabled', FILTER_UNSAFE_RAW );
		$policy['shadow_block_enabled'] = ! empty( $posted );

		$exceptions = array();
		$posted_exceptions = filter_input( INPUT_POST, 'handl_aicac_shadow_block_exceptions', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		if ( is_array( $posted_exceptions ) ) {
			foreach ( $posted_exceptions as $basename ) {
				$basename = sanitize_text_field( (string) $basename );
				if ( '' !== $basename ) {
					$exceptions[] = $basename;
				}
			}
		}
		$policy['shadow_block_exceptions'] = array_values( array_unique( $exceptions ) );
	}

	/**
	 * @param array<string,mixed> $policy
	 * @param bool                $merge_missing When true, leave stored role-gate
	 *                                           keys alone unless the Settings panel
	 *                                           was in the submitted view.
	 */
	private function apply_role_gate_settings_from_post( array &$policy, bool $merge_missing = false ): void {
		$this->require_admin_mutation( 'handl_aicac_save_policy' );

		if ( $merge_missing && ! $this->rules_settings_panel_posted() ) {
			return;
		}

		$stored_gate    = ! empty( $policy['role_gate_enabled'] );
		$posted_enabled = filter_input( INPUT_POST, 'handl_aicac_role_gate_enabled', FILTER_UNSAFE_RAW );
		$gate_on        = ! empty( $posted_enabled );
		$policy['role_gate_enabled'] = $gate_on;

		$roles        = array();
		$posted_roles = filter_input( INPUT_POST, 'handl_aicac_allowed_roles', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		if ( is_array( $posted_roles ) ) {
			foreach ( $posted_roles as $role ) {
				$role = sanitize_key( (string) $role );
				if ( '' !== $role ) {
					$roles[] = $role;
				}
			}
		}
		$roles = Policy::sanitize_allowed_roles( $roles );

		$rendered_raw = filter_input( INPUT_POST, 'handl_aicac_allowed_roles_rendered', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		$rendered     = Policy::sanitize_allowed_roles( is_array( $rendered_raw ) ? $rendered_raw : array() );

		// Posted checklist matches what the page showed and the gate did not
		// flip — keep the stored value. All-checked is how "no restriction"
		// renders; writing that list would freeze today's roles.
		if ( Policy::posted_roles_match_rendered( $roles, $rendered ) && $gate_on === $stored_gate ) {
			return;
		}

		$policy['allowed_roles'] = Policy::canonicalize_unrestricted_roles(
			$roles,
			Policy::available_roles_for_gate(),
			$gate_on
		);
	}

	/**
	 * @param array<string,mixed> $policy
	 */
	private function apply_log_settings_from_post( array &$policy ): void {
		$this->require_admin_mutation( 'handl_aicac_save_policy' );

		$posted_audit = filter_input( INPUT_POST, 'handl_aicac_audit_only', FILTER_UNSAFE_RAW );
		$policy['audit_only'] = ! empty( $posted_audit );

		if ( $policy['audit_only'] ) {
			$policy['log_enabled'] = true;
		} else {
			$posted_log_enabled = filter_input( INPUT_POST, 'handl_aicac_log_enabled', FILTER_UNSAFE_RAW );
			$policy['log_enabled'] = ! empty( $posted_log_enabled );
		}

		$posted_log_limit = filter_input( INPUT_POST, 'handl_aicac_log_limit', FILTER_VALIDATE_INT );
		if ( false !== $posted_log_limit && null !== $posted_log_limit ) {
			$policy['log_limit'] = (int) $posted_log_limit;
		}

		// Empty field = TTL off. Invalid values also coerce to off via sanitize.
		$posted_max_age = filter_input( INPUT_POST, 'handl_aicac_log_max_age_days', FILTER_UNSAFE_RAW );
		if ( null === $posted_max_age || false === $posted_max_age || '' === trim( (string) $posted_max_age ) ) {
			$policy['log_max_age_days'] = null;
		} else {
			$policy['log_max_age_days'] = Policy::sanitize_log_max_age_days( $posted_max_age );
		}

		$posted_alert = filter_input( INPUT_POST, 'handl_aicac_alert_on_deny', FILTER_UNSAFE_RAW );
		$policy['alert_on_deny'] = ! empty( $posted_alert );
		$posted_shadow = filter_input( INPUT_POST, 'handl_aicac_alert_on_shadow', FILTER_UNSAFE_RAW );
		$policy['alert_on_shadow'] = ! empty( $posted_shadow );
		$policy['alert_mode']    = Alerts::sanitize_mode( filter_input( INPUT_POST, 'handl_aicac_alert_mode', FILTER_UNSAFE_RAW ) );
		$policy['alert_email']   = Alerts::sanitize_email( filter_input( INPUT_POST, 'handl_aicac_alert_email', FILTER_UNSAFE_RAW ) );

		$webhook_check = Alerts::validate_webhook_url_input(
			filter_input( INPUT_POST, 'handl_aicac_alert_webhook_url', FILTER_UNSAFE_RAW )
		);
		if ( $webhook_check['ok'] ) {
			$policy['alert_webhook_url'] = $webhook_check['url'];
		} else {
			// AC6: reject invalid values inline — do not store; keep prior sanitized URL.
			$this->webhook_url_rejected  = true;
			$policy['alert_webhook_url'] = Alerts::sanitize_webhook_url( $policy['alert_webhook_url'] ?? '' );
		}

		// F7: persist weekly preference only on divergence from the rendered state.
		// Provenance = what the checkbox showed; unchecked checkbox posts absence.
		$posted_weekly    = ! empty( filter_input( INPUT_POST, 'handl_aicac_weekly_report_enabled', FILTER_UNSAFE_RAW ) );
		$rendered_weekly  = ! empty( filter_input( INPUT_POST, 'handl_aicac_weekly_report_rendered', FILTER_UNSAFE_RAW ) );
		$raw_opt          = get_option( Plugin::OPTION_KEY );
		$had_weekly_key   = is_array( $raw_opt ) && array_key_exists( 'weekly_report_enabled', $raw_opt );

		if ( $posted_weekly !== $rendered_weekly ) {
			// Operator diverged from what was shown → store explicit choice.
			$policy['weekly_report_enabled']  = $posted_weekly;
			$policy['_weekly_report_write']   = 'set';
		} elseif ( $had_weekly_key ) {
			// No divergence; keep the already-stored explicit choice.
			$policy['weekly_report_enabled']  = ! empty( $raw_opt['weekly_report_enabled'] );
			$policy['_weekly_report_write']   = 'set';
		} else {
			// No divergence and never stored → leave key absent (staged default re-derives).
			// In-memory true so maybe_schedule sees preference selected after logging turns on.
			$policy['weekly_report_enabled']  = true;
			$policy['_weekly_report_write']   = 'omit';
		}

		// AICAC-REPORT-SCHED: monthly audit email (off by default; anomaly-style checkbox).
		$policy['monthly_report_enabled'] = ! empty( filter_input( INPUT_POST, 'handl_aicac_monthly_report_enabled', FILTER_UNSAFE_RAW ) );

		// AICAC-DIGEST: weekly governance digest (off by default).
		$policy['governance_digest_enabled']     = ! empty( filter_input( INPUT_POST, 'handl_aicac_governance_digest_enabled', FILTER_UNSAFE_RAW ) );
		$policy['governance_digest_always_send'] = ! empty( filter_input( INPUT_POST, 'handl_aicac_governance_digest_always_send', FILTER_UNSAFE_RAW ) );

		$policy['est_usd_input_per_m']  = Cost::sanitize_rate(
			filter_input( INPUT_POST, 'handl_aicac_est_usd_input_per_m', FILTER_UNSAFE_RAW ),
			Cost::DEFAULT_INPUT_PER_M
		);
		$policy['est_usd_output_per_m'] = Cost::sanitize_rate(
			filter_input( INPUT_POST, 'handl_aicac_est_usd_output_per_m', FILTER_UNSAFE_RAW ),
			Cost::DEFAULT_OUTPUT_PER_M
		);
		$posted_provider_rates = filter_input( INPUT_POST, 'handl_aicac_est_usd_provider', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		$policy['est_usd_provider_rates'] = Cost::sanitize_provider_rates( is_array( $posted_provider_rates ) ? $posted_provider_rates : array() );
		$posted_model_rates = filter_input( INPUT_POST, 'handl_aicac_est_usd_model', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		$policy['est_usd_model_rates'] = Cost_Receipt::sanitize_model_rates( is_array( $posted_model_rates ) ? $posted_model_rates : array() );

		// S-103: estimated-spend thresholds (empty = off).
		$policy['spend_threshold_site'] = Spend_Threshold::sanitize_threshold(
			filter_input( INPUT_POST, 'handl_aicac_spend_threshold_site', FILTER_UNSAFE_RAW )
		);
		$posted_plugin_th = filter_input( INPUT_POST, 'handl_aicac_spend_threshold_plugins', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		$policy['spend_threshold_plugins'] = Spend_Threshold::sanitize_plugin_thresholds(
			is_array( $posted_plugin_th ) ? $posted_plugin_th : array()
		);

		// AICAC-ANOMALY: usage spike alerts (default off).
		$policy['anomaly_alert_enabled'] = ! empty( filter_input( INPUT_POST, 'handl_aicac_anomaly_alert_enabled', FILTER_UNSAFE_RAW ) );
		$policy['anomaly_multiplier']    = Anomaly::sanitize_multiplier(
			filter_input( INPUT_POST, 'handl_aicac_anomaly_multiplier', FILTER_UNSAFE_RAW )
		);
		$policy['anomaly_floor_calls'] = Anomaly::sanitize_floor_calls(
			filter_input( INPUT_POST, 'handl_aicac_anomaly_floor_calls', FILTER_UNSAFE_RAW )
		);
		$policy['anomaly_floor_spend'] = Anomaly::sanitize_floor_spend(
			filter_input( INPUT_POST, 'handl_aicac_anomaly_floor_spend', FILTER_UNSAFE_RAW )
		);
		$policy['drift_alert_mode'] = Drift::sanitize_mode(
			filter_input( INPUT_POST, 'handl_aicac_drift_alert_mode', FILTER_UNSAFE_RAW )
		);
	}

	/**
	 * @param array{decision:string,operation:string,provider:string,model:string,plugin:string,source:string} $log_filters
	 */
	private function handle_quick_rule_redirect( array $log_filters ): void {
		$this->require_admin_mutation( 'handl_aicac_quick_rule' );

		$plugin = filter_input( INPUT_POST, 'handl_aicac_quick_plugin', FILTER_UNSAFE_RAW );
		$rule   = filter_input( INPUT_POST, 'handl_aicac_quick_rule', FILTER_UNSAFE_RAW );
		$return = filter_input( INPUT_POST, 'handl_aicac_return_tab', FILTER_UNSAFE_RAW );

		$plugin = sanitize_text_field( (string) $plugin );
		$rule   = sanitize_text_field( (string) $rule );
		$return = sanitize_key( (string) $return );
		if ( ! in_array( $return, array( 'dashboard', 'activity', 'rules' ), true ) ) {
			$return = 'activity';
		}

		// set_plugin_rule() also accepts '' (clear) for undo — this caller must not.
		// Widening the shared validator for undo must not relax Allow/Deny posts into
		// silent rule-deletes (Lisa F5 should-fix).
		if ( 'allow' !== $rule && 'deny' !== $rule ) {
			return;
		}

		// Capture previous explicit rule for undo (empty string = Default).
		$policy   = Policy::get_policy();
		$prev     = '';
		if ( isset( $policy['plugins'][ $plugin ] ) && is_string( $policy['plugins'][ $plugin ] ) ) {
			$prev = (string) $policy['plugins'][ $plugin ];
			if ( 'allow' !== $prev && 'deny' !== $prev ) {
				$prev = '';
			}
		}

		if ( Policy::set_plugin_rule( $plugin, $rule ) ) {
			$args = array(
				'page'            => 'handl-ai-connector-access-control',
				'handl_aicac_tab' => $return,
			);
			if ( 'dashboard' === $return && 'deny' === $rule ) {
				$args['handl_aicac_blocked']   = $plugin;
				$args['handl_aicac_undo_rule'] = $prev;
			} else {
				$args['handl_aicac_quick_saved'] = '1';
				$args                           = array_merge( $args, $this->log_filters_to_query_args( $log_filters ) );
			}
			wp_safe_redirect( self::redirect_url( $args ) );
			exit;
		}
	}

	/**
	 * Restore a previous plugin rule after dashboard single-click block (board Q3 undo).
	 */
	private function handle_undo_quick_rule(): void {
		$this->require_admin_mutation( 'handl_aicac_undo_quick_rule' );

		$plugin = sanitize_text_field( (string) filter_input( INPUT_POST, 'handl_aicac_quick_plugin', FILTER_UNSAFE_RAW ) );
		$prev   = sanitize_text_field( (string) filter_input( INPUT_POST, 'handl_aicac_undo_rule', FILTER_UNSAFE_RAW ) );
		if ( 'allow' !== $prev && 'deny' !== $prev ) {
			$prev = '';
		}
		if ( '' !== $plugin && Policy::set_plugin_rule( $plugin, $prev ) ) {
			wp_safe_redirect(
				self::redirect_url( array(
						'page'               => 'handl-ai-connector-access-control',
						'handl_aicac_tab'    => 'dashboard',
						'handl_aicac_undone' => '1',
					) )
			);
			exit;
		}
	}

	/**
	 * @param array<string,mixed> $policy
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_kill_switch_settings_rows( array $policy, string $form_id, array $plugins ): void {
		$kill_switch = ! empty( $policy['kill_switch'] );
		$exceptions  = Policy::get_kill_switch_exceptions( $policy );
		// Dimmed + state note when kill is off; list stays fully operable (no pointer-events
		// block, no disabled checkboxes) so staging exceptions before enabling kill still POSTs.
		$ex_class = 'handl-aicac-kill-exceptions' . ( $kill_switch ? '' : ' is-muted' );
		// S-104: advisory only — kill on with an empty Exceptions list.
		$show_zero_warn = $kill_switch && array() === $exceptions;
		if ( $show_zero_warn ) {
			$ex_described_by = 'handl-aicac-kill-exceptions-zero-warn';
		} elseif ( ! $kill_switch ) {
			$ex_described_by = 'handl-aicac-kill-exceptions-state';
		} else {
			$ex_described_by = '';
		}

		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Emergency stop', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<td>';
		echo '<label><input type="checkbox" name="handl_aicac_kill_switch" value="1" form="' . esc_attr( $form_id ) . '" ' . checked( $kill_switch, true, false ) . ' id="handl-aicac-kill-switch" /> ';
		echo esc_html__( 'Block all AI Client calls', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Blocks every AI Client call except listed exceptions. Calls from unknown plugins are blocked too.', 'handl-ai-connector-access-control' ) . '</p>';

		echo '<div class="' . esc_attr( $ex_class ) . '" id="handl-aicac-kill-exceptions-wrap">';
		echo '<p class="handl-aicac-kill-exceptions__heading" id="handl-aicac-kill-exceptions-heading"><strong>' . esc_html__( 'Exceptions', 'handl-ai-connector-access-control' ) . '</strong></p>';
		// Load-bearing: "exception" ≠ unconditionally allowed.
		echo '<p class="description">' . esc_html__( 'Exceptions still follow their normal plugin and AI type rules.', 'handl-ai-connector-access-control' ) . '</p>';
		// Visible only while kill is off; same listener toggles hidden with is-muted.
		echo '<p class="description handl-aicac-kill-exceptions__state" id="handl-aicac-kill-exceptions-state"' . ( $kill_switch ? ' hidden' : '' ) . '>' . esc_html__( 'Exceptions apply only while the Emergency stop is on.', 'handl-ai-connector-access-control' ) . '</p>';
		// S-104: distinct inline warning when kill is on and no exceptions are selected (server + JS).
		echo '<p class="description notice notice-warning inline handl-aicac-kill-exceptions__zero-warn" id="handl-aicac-kill-exceptions-zero-warn" aria-live="polite"' . ( $show_zero_warn ? '' : ' hidden' ) . '>';
		echo esc_html__( 'No exceptions selected. Emergency stop will block all AI Client calls from every installed plugin.', 'handl-ai-connector-access-control' );
		echo '</p>';
		// #16: announce state / zero-exceptions warning on group focus (sibling of aria-labelledby).
		echo '<div class="handl-aicac-kill-exceptions__list" role="group" aria-labelledby="handl-aicac-kill-exceptions-heading"';
		if ( '' !== $ex_described_by ) {
			echo ' aria-describedby="' . esc_attr( $ex_described_by ) . '"';
		}
		echo '>';
		$i = 0;
		foreach ( $plugins as $basename => $data ) {
			++$i;
			$name = isset( $data['Name'] ) ? (string) $data['Name'] : $basename;
			$id   = 'handl-aicac-kill-ex-' . (string) $i;
			$on   = in_array( $basename, $exceptions, true );
			echo '<label class="handl-aicac-kill-exceptions__item" for="' . esc_attr( $id ) . '">';
			echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="handl_aicac_kill_exceptions[]" value="' . esc_attr( $basename ) . '" form="' . esc_attr( $form_id ) . '" ' . checked( $on, true, false ) . ' />';
			echo '<span class="handl-aicac-kill-exceptions__text">';
			echo '<span class="handl-aicac-kill-exceptions__name">' . esc_html( $name ) . '</span>';
			echo '<code class="handl-aicac-kill-exceptions__slug">' . esc_html( $basename ) . '</code>';
			echo '</span>';
			echo '</label>';
		}
		echo '</div>';
		echo '</div>';
		// Live mute, state-note, and zero-exceptions warning (does not change policy until form submit).
		echo '<script>';
		echo '(function(){var k=document.getElementById("handl-aicac-kill-switch"),w=document.getElementById("handl-aicac-kill-exceptions-wrap"),n=document.getElementById("handl-aicac-kill-exceptions-state"),z=document.getElementById("handl-aicac-kill-exceptions-zero-warn"),g=w&&w.querySelector(".handl-aicac-kill-exceptions__list"),xs=w?w.querySelectorAll(\'input[name="handl_aicac_kill_exceptions[]"]\'):[];';
		echo 'if(!k||!w)return;function anyEx(){for(var i=0;i<xs.length;i++){if(xs[i].checked)return true;}return false;}';
		echo 'function s(){var on=k.checked,zero=on&&!anyEx();w.classList.toggle("is-muted",!on);if(n)n.hidden=on;if(z)z.hidden=!zero;if(g){if(zero){g.setAttribute("aria-describedby","handl-aicac-kill-exceptions-zero-warn");}else if(!on){g.setAttribute("aria-describedby","handl-aicac-kill-exceptions-state");}else{g.removeAttribute("aria-describedby");}}}';
		echo 'k.addEventListener("change",s);for(var i=0;i<xs.length;i++){xs[i].addEventListener("change",s);}s();})();';
		echo '</script>';
		echo '</td>';
		echo '</tr>';
	}

	/**
	 * AICAC-23: opt-in block of direct AI provider HTTP outside the AI Client.
	 *
	 * @param array<string,mixed>               $policy
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_shadow_block_settings_rows( array $policy, string $form_id, array $plugins ): void {
		$enabled    = ! empty( $policy['shadow_block_enabled'] );
		$exceptions = Shadow_AI::get_block_exceptions( $policy );
		$ex_class   = 'handl-aicac-shadow-block-exceptions' . ( $enabled ? '' : ' is-muted' );

		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Direct AI connections', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<td>';
		echo '<label><input type="checkbox" name="handl_aicac_shadow_block_enabled" value="1" form="' . esc_attr( $form_id ) . '" ' . checked( $enabled, true, false ) . ' id="handl-aicac-shadow-block-enabled" /> ';
		echo esc_html__( 'Block direct calls to known AI providers', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Off by default. Blocks WordPress HTTP requests to known AI provider hosts, except for the plugins allowed below. Calls made through the WordPress AI Client are not affected. Turn on Learn mode or activity logging first to see which direct connections would be blocked.', 'handl-ai-connector-access-control' ) . '</p>';

		echo '<div class="' . esc_attr( $ex_class ) . '" id="handl-aicac-shadow-block-exceptions-wrap">';
		echo '<p class="handl-aicac-shadow-block-exceptions__heading" id="handl-aicac-shadow-block-exceptions-heading"><strong>' . esc_html__( 'Allow selected plugins to connect directly', 'handl-ai-connector-access-control' ) . '</strong></p>';
		echo '<p class="description handl-aicac-shadow-block-exceptions__state" id="handl-aicac-shadow-block-exceptions-state"' . ( $enabled ? ' hidden' : '' ) . '>' . esc_html__( 'Exceptions apply only when blocking is on. Allowed direct connections are logged when Learn mode or activity logging is on.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<div class="handl-aicac-kill-exceptions__list" role="group" aria-labelledby="handl-aicac-shadow-block-exceptions-heading">';
		$i = 0;
		foreach ( $plugins as $basename => $data ) {
			++$i;
			$name = isset( $data['Name'] ) ? (string) $data['Name'] : $basename;
			$id   = 'handl-aicac-shadow-ex-' . (string) $i;
			$on   = in_array( $basename, $exceptions, true );
			echo '<label class="handl-aicac-kill-exceptions__item" for="' . esc_attr( $id ) . '">';
			echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="handl_aicac_shadow_block_exceptions[]" value="' . esc_attr( $basename ) . '" form="' . esc_attr( $form_id ) . '" ' . checked( $on, true, false ) . ' />';
			echo '<span class="handl-aicac-kill-exceptions__text">';
			echo '<span class="handl-aicac-kill-exceptions__name">' . esc_html( $name ) . '</span>';
			echo '<code class="handl-aicac-kill-exceptions__slug">' . esc_html( $basename ) . '</code>';
			echo '</span>';
			echo '</label>';
		}
		echo '</div>';
		echo '</div>';
		echo '<script>';
		echo '(function(){var k=document.getElementById("handl-aicac-shadow-block-enabled"),w=document.getElementById("handl-aicac-shadow-block-exceptions-wrap"),n=document.getElementById("handl-aicac-shadow-block-exceptions-state");';
		echo 'if(!k||!w)return;function s(){var on=k.checked;w.classList.toggle("is-muted",!on);if(n)n.hidden=on;}k.addEventListener("change",s);s();})();';
		echo '</script>';
		echo '</td>';
		echo '</tr>';
	}

	/**
	 * Optional per-role gate: which WP roles may initiate AI Client operations.
	 *
	 * @param array<string,mixed> $policy
	 */
	
	/**
	 * AICAC-NEWPLUGIN: Rules settings — new plugins require review.
	 *
	 * @param array<string,mixed> $policy
	 */
	private function render_new_plugin_settings_rows( array $policy, string $form_id ): void {
		$enabled = ! empty( $policy['new_plugin_review_enabled'] );
		$interim = New_Plugin::interim_mode( $policy );

		echo '<tr><th scope="row">' . esc_html__( 'New plugins', 'handl-ai-connector-access-control' ) . '</th><td>';
		echo '<label><input type="checkbox" name="handl_aicac_new_plugin_review_enabled" value="1" form="' . esc_attr( $form_id ) . '" ' . checked( $enabled, true, false ) . ' /> ';
		echo esc_html__( 'New plugins require review', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'When on, newly activated plugins are blocked or logged until you choose Allow or Deny. Plugins already active when you turn this on are left alone.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<p><label for="handl-aicac-new-plugin-interim">' . esc_html__( 'Before you review', 'handl-ai-connector-access-control' ) . '</label> ';
		echo '<select name="handl_aicac_new_plugin_interim" id="handl-aicac-new-plugin-interim" form="' . esc_attr( $form_id ) . '">';
		$this->render_option( 'deny', $interim, __( 'Block AI calls', 'handl-ai-connector-access-control' ) );
		$this->render_option( 'observe', $interim, __( 'Allow and log AI calls', 'handl-ai-connector-access-control' ) );
		echo '</select></p>';
		echo '</td></tr>';
	}

	/**
	 * @param array<string,mixed> $policy
	 * @param bool                $merge_missing When true, leave stored new-plugin
	 *                                           keys alone unless the Settings panel
	 *                                           was in the submitted view.
	 */
	private function apply_new_plugin_settings_from_post( array &$policy, bool $merge_missing = false ): void {
		$this->require_admin_mutation( 'handl_aicac_save_policy' );

		if ( $merge_missing && ! $this->rules_settings_panel_posted() ) {
			return;
		}

		$previous = Policy::get_policy();
		$posted   = filter_input( INPUT_POST, 'handl_aicac_new_plugin_review_enabled', FILTER_UNSAFE_RAW );
		$policy['new_plugin_review_enabled'] = ! empty( $posted );
		$policy['new_plugin_interim']        = New_Plugin::sanitize_interim(
			filter_input( INPUT_POST, 'handl_aicac_new_plugin_interim', FILTER_UNSAFE_RAW )
		);
		// Preserve known/pending maps; transition may grandfather on first enable.
		$policy['new_plugin_known']   = $previous['new_plugin_known'] ?? array();
		$policy['new_plugin_pending'] = $previous['new_plugin_pending'] ?? array();
		$policy                       = New_Plugin::apply_settings_transition( $policy, $previous );
	}

	/**
	 * AICAC-SNOOZE: row controls for Rules / Activity.
	 *
	 * @param 'rules'|'activity'|'dashboard' $context
	 */
	private function render_plugin_snooze_controls( string $basename, string $name, string $context = 'rules' ): void {
		$basename = Plugin_Profile::sanitize_plugin( $basename );
		if ( '' === $basename ) {
			return;
		}
		$until = Alert_Snooze::until( $basename );
		echo '<div class="handl-aicac-alert-snooze" style="margin-top:8px;">';
		if ( null !== $until ) {
			$label = Alert_Snooze::remaining_label( $basename );
			if ( '' === $label ) {
				$label = sprintf(
					/* translators: %s: local end time */
					__( 'Alerts muted until %s', 'handl-ai-connector-access-control' ),
					Alert_Snooze::until_time_label( $until )
				);
			}
			echo '<p class="description" style="margin:0 0 4px;">' . esc_html( $label ) . '</p>';
			// form= shell — no nested form inside the Rules matrix form.
			echo '<button type="submit" class="button button-small" form="handl-aicac-cancel-snooze-form" name="handl_aicac_snooze_plugin" value="' . esc_attr( $basename ) . '">';
			echo esc_html__( 'Cancel mute', 'handl-ai-connector-access-control' );
			echo '</button>';
			if ( 'rules' !== $context ) {
				// Activity / other: shell tab is rules; include tab in a parallel shell update is N/A —
				// cancel always returns to rules unless we add a second cancel shell. Accept rules return.
			}
		} else {
			echo '<p class="description" style="margin:0 0 4px;">' . esc_html__( 'Mute alert emails and webhooks. Rules still apply:', 'handl-ai-connector-access-control' ) . '</p>';
			// One button per duration so plugin+preset stay paired without nested forms.
			$presets = array(
				'1h'  => __( '1 hour', 'handl-ai-connector-access-control' ),
				'8h'  => __( '8 hours', 'handl-ai-connector-access-control' ),
				'24h' => __( '24 hours', 'handl-ai-connector-access-control' ),
				'7d'  => __( '7 days', 'handl-ai-connector-access-control' ),
			);
			foreach ( $presets as $key => $label ) {
				$spec = $basename . '|' . $key;
				echo '<button type="submit" class="button button-small" style="margin:0 4px 4px 0;" form="handl-aicac-snooze-form" name="handl_aicac_snooze_spec" value="' . esc_attr( $spec ) . '" title="' . esc_attr(
					sprintf(
						/* translators: 1: plugin name, 2: duration label */
						__( 'Mute alerts for %1$s for %2$s', 'handl-ai-connector-access-control' ),
						$name,
						$label
					)
				) . '">';
				echo esc_html( $label );
				echo '</button>';
			}
		}
		echo '</div>';
	}

	/**
	 * Dashboard: recent provider/model change alerts (AICAC-DRIFT).
	 *
	 * @param array<string,array<string,mixed>> $plugins
	 */
	/**
	 * AICAC-SCORE (#189): advisory governance coverage card (configuration completeness).
	 *
	 * Distinct from the AI coverage tile (AI Client vs outside). Never uses
	 * "security" or "safety" claims.
	 *
	 * @param array<int,mixed>                  $log
	 * @param array<string,mixed>               $policy
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_governance_coverage_card( array $log, array $policy, array $plugins ): void {
		$report = Governance_Coverage::compute( $policy, $log, $plugins );
		$score  = (int) $report['score'];
		$max    = (int) $report['max'];

		echo '<div class="postbox handl-aicac-tile handl-aicac-tile--governance-coverage">';
		echo '<div class="postbox-header"><h2 class="hndle">' . esc_html__( 'Governance setup', 'handl-ai-connector-access-control' ) . '</h2></div>';
		echo '<div class="inside">';
		echo '<p class="handl-aicac-governance-coverage-score"><strong>';
		echo esc_html(
			sprintf(
				/* translators: 1: score 0-100, 2: max (100) */
				__( 'Setup score: %1$d / %2$d', 'handl-ai-connector-access-control' ),
				$score,
				$max
			)
		);
		echo '</strong></p>';
		echo '<p class="description">' . esc_html__( 'A weighted checklist based on five settings and saved Activity. It measures setup completeness only, not security, safety, or how much AI activity is covered.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<ul class="handl-aicac-governance-coverage-list">';
		foreach ( $report['checks'] as $check ) {
			if ( ! is_array( $check ) ) {
				continue;
			}
			$applicable = ! empty( $check['applicable'] );
			$done       = ! empty( $check['done'] );
			$label      = isset( $check['label'] ) ? (string) $check['label'] : '';
			$detail     = isset( $check['detail'] ) ? (string) $check['detail'] : '';
			$url        = Governance_Coverage::fix_url( $check );
			if ( ! $applicable ) {
				$status = __( 'Not applicable', 'handl-ai-connector-access-control' );
				$class  = 'is-na';
			} elseif ( $done ) {
				$status = __( 'Complete', 'handl-ai-connector-access-control' );
				$class  = 'is-done';
			} else {
				$status = __( 'Needs setup', 'handl-ai-connector-access-control' );
				$class  = 'is-todo';
			}
			echo '<li class="' . esc_attr( $class ) . '">';
			echo '<strong>' . esc_html( $status ) . ':</strong> ';
			echo esc_html( $label );
			if ( '' !== $detail ) {
				echo ' — <span class="description" style="display:inline;">' . esc_html( $detail ) . '</span>';
			}
			if ( $applicable && ! $done && '' !== $url ) {
				echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Review setting', 'handl-ai-connector-access-control' ) . '</a>';
			}
			echo '</li>';
		}
		echo '</ul>';
		echo '</div></div>';
	}

	private function render_drift_dashboard_line( array $plugins ): void {
		$recent = Drift::get_recent();
		if ( empty( $recent ) ) {
			return;
		}

		echo '<div class="notice notice-info inline handl-aicac-drift-recent" style="margin:12px 0;padding:8px 12px;">';
		echo '<p style="margin:0 0 6px;"><strong>' . esc_html__( 'Recent provider or model changes', 'handl-ai-connector-access-control' ) . '</strong></p>';
		echo '<ul style="margin:0;padding-left:1.2em;">';
		$shown = 0;
		foreach ( $recent as $row ) {
			if ( $shown >= 5 ) {
				break;
			}
			++$shown;
			$basename = isset( $row['plugin'] ) ? (string) $row['plugin'] : '';
			$label    = ( '' !== $basename && isset( $plugins[ $basename ]['Name'] ) )
				? (string) $plugins[ $basename ]['Name']
				: ( '' !== $basename ? $basename : __( 'Unknown plugin', 'handl-ai-connector-access-control' ) );
			$pair = Drift::format_pair_label(
				isset( $row['provider'] ) ? (string) $row['provider'] : '',
				isset( $row['model'] ) ? (string) $row['model'] : ''
			);
			$ts = isset( $row['ts'] ) ? (int) $row['ts'] : 0;
			$when = $ts > 0 ? wp_date( 'Y-m-d H:i', $ts ) : '';
			$line = sprintf(
				/* translators: 1: plugin name, 2: provider/model label */
				__( '%1$s started using %2$s', 'handl-ai-connector-access-control' ),
				$label,
				$pair
			);
			if ( '' !== $when ) {
				$line .= ' — ' . $when;
			}
			$mult = isset( $row['cost_multiple'] ) && is_numeric( $row['cost_multiple'] )
				? (float) $row['cost_multiple']
				: null;
			if ( null !== $mult && $mult > 1.0 ) {
				$line .= ' · ' . sprintf(
					/* translators: %s: estimated cost multiple */
					__( 'about %sx estimated cost vs previous provider', 'handl-ai-connector-access-control' ),
					Drift::format_multiple( $mult )
				);
			}
			echo '<li style="margin:0 0 4px;">' . esc_html( $line ) . '</li>';
		}
		echo '</ul>';
		echo '<p class="description" style="margin:6px 0 0;">' . esc_html__( 'One alert per new pair. These rows do not change allow or deny rules.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '</div>';
	}

	/**
	 * AICAC-BUDGET-C: Dashboard banner when any plugin is over its estimated budget.
	 *
	 * @param array<string,mixed>               $policy
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_budget_dashboard_banner( array $policy, array $plugins ): void {
		$list = Budget::over_budget_list( $policy );
		if ( empty( $list ) ) {
			return;
		}

		$count = count( $list );
		echo '<div class="notice notice-warning inline handl-aicac-budget-banner" style="margin:12px 0;padding:8px 12px;">';
		echo '<p style="margin:0 0 6px;"><strong>';
		echo esc_html(
			sprintf(
				/* translators: %d: number of plugins over estimated budget */
				_n(
					'Estimated budget reached for %d plugin',
					'Estimated budget reached for %d plugins',
					$count,
					'handl-ai-connector-access-control'
				),
				$count
			)
		);
		echo '</strong></p>';
		echo '<ul style="margin:0;padding-left:1.2em;">';
		$shown = 0;
		foreach ( $list as $row ) {
			if ( $shown >= 8 ) {
				break;
			}
			++$shown;
			$basename = (string) ( $row['plugin'] ?? '' );
			$label    = ( '' !== $basename && isset( $plugins[ $basename ]['Name'] ) )
				? (string) $plugins[ $basename ]['Name']
				: ( '' !== $basename ? $basename : __( 'Unknown plugin', 'handl-ai-connector-access-control' ) );
			$mode = (string) ( $row['mode'] ?? Budget::MODE_DENY );
			$mode_label = Budget::MODE_OBSERVE === $mode
				? __( 'Observe-only mode', 'handl-ai-connector-access-control' )
				: __( 'Blocking new calls', 'handl-ai-connector-access-control' );
			$line = sprintf(
				/* translators: 1: plugin name, 2: estimated spend, 3: estimated budget, 4: mode label */
				__( '%1$s — estimated $%2$s of $%3$s this month (%4$s)', 'handl-ai-connector-access-control' ),
				$label,
				Budget::format_amount( (float) ( $row['spend'] ?? 0 ) ),
				Budget::format_amount( (float) ( $row['budget'] ?? 0 ) ),
				$mode_label
			);
			echo '<li style="margin:0 0 4px;">' . esc_html( $line ) . '</li>';
		}
		if ( $count > $shown ) {
			echo '<li style="margin:0 0 4px;">' . esc_html(
				sprintf(
					/* translators: %d: additional plugins not listed */
					__( '…and %d more', 'handl-ai-connector-access-control' ),
					$count - $shown
				)
			) . '</li>';
		}
		echo '</ul>';
		$rules_url = self::screen_url( 'rules' );
		echo '<p style="margin:8px 0 0;"><a href="' . esc_url( $rules_url ) . '">' . esc_html__( 'Review estimated budgets on the Rules tab', 'handl-ai-connector-access-control' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * AICAC-BUDGET-C: amount + mode + progress for one rules-matrix row.
	 *
	 * @param array<string,mixed>  $policy
	 * @param array<string,float>  $plugin_budgets
	 * @param array<string,string> $plugin_budget_modes
	 */
	private function render_plugin_budget_cell(
		string $basename,
		string $name,
		array $policy,
		array $plugin_budgets,
		array $plugin_budget_modes,
		string $rules_form_id
	): void {
		$amount = isset( $plugin_budgets[ $basename ] ) ? (string) $plugin_budgets[ $basename ] : '';
		$mode   = isset( $plugin_budget_modes[ $basename ] )
			? Budget::sanitize_mode( $plugin_budget_modes[ $basename ] )
			: Budget::MODE_DENY;
		$status = Budget::status( $policy, $basename );
		$fill   = Budget::progress_fill_percent( $status );
		$over   = ! $status['unlimited'] && Budget::is_over_budget( $policy, $basename );
		$hash   = md5( $basename );

		echo '<label class="screen-reader-text" for="handl-aicac-budget-' . esc_attr( $hash ) . '">';
		echo esc_html(
			sprintf(
				/* translators: %s: plugin name */
				__( 'Estimated monthly budget (USD) for %s', 'handl-ai-connector-access-control' ),
				$name
			)
		);
		echo '</label>';
		echo '<input type="number" step="0.01" min="0" max="1000000" class="small-text handl-aicac-budget-amount" id="handl-aicac-budget-' . esc_attr( $hash ) . '" name="handl_aicac_plugin_budgets[' . esc_attr( $basename ) . ']" form="' . esc_attr( $rules_form_id ) . '" value="' . esc_attr( $amount ) . '" placeholder="' . esc_attr__( 'None', 'handl-ai-connector-access-control' ) . '" />';
		echo '<label class="screen-reader-text" for="handl-aicac-budget-mode-' . esc_attr( $hash ) . '">';
		echo esc_html(
			sprintf(
				/* translators: %s: plugin name */
				__( 'When estimated budget is reached for %s', 'handl-ai-connector-access-control' ),
				$name
			)
		);
		echo '</label>';
		echo '<select class="handl-aicac-budget-mode" id="handl-aicac-budget-mode-' . esc_attr( $hash ) . '" name="handl_aicac_plugin_budget_modes[' . esc_attr( $basename ) . ']" form="' . esc_attr( $rules_form_id ) . '">';
		$this->render_option( Budget::MODE_DENY, $mode, __( 'Block when reached', 'handl-ai-connector-access-control' ) );
		$this->render_option( Budget::MODE_OBSERVE, $mode, __( 'Observe-only when reached', 'handl-ai-connector-access-control' ) );
		echo '</select>';

		if ( $status['unlimited'] ) {
			if ( (float) $status['spend'] > 0 ) {
				echo '<p class="description handl-aicac-budget-progress-label" style="margin:4px 0 0;">';
				echo esc_html(
					sprintf(
						/* translators: %s: estimated spend USD */
						__( 'Estimated $%s this month · no budget', 'handl-ai-connector-access-control' ),
						Budget::format_amount( (float) $status['spend'] )
					)
				);
				echo '</p>';
			} else {
				echo '<p class="description handl-aicac-budget-progress-label" style="margin:4px 0 0;">' . esc_html__( 'No estimated budget', 'handl-ai-connector-access-control' ) . '</p>';
			}
			return;
		}

		$bar_class = 'handl-aicac-budget-bar';
		if ( $over ) {
			$bar_class .= ' handl-aicac-budget-bar--over';
		} elseif ( $fill >= 80 ) {
			$bar_class .= ' handl-aicac-budget-bar--warn';
		}
		$progress_label = sprintf(
			/* translators: 1: estimated spend, 2: estimated budget, 3: percent used */
			__( 'Estimated $%1$s of $%2$s this month (%3$s%%)', 'handl-ai-connector-access-control' ),
			Budget::format_amount( (float) $status['spend'] ),
			Budget::format_amount( (float) $status['budget'] ),
			number_format_i18n( (float) ( $status['percent_used'] ?? 0 ), 0 )
		);
		$progress_id = 'handl-aicac-budget-progress-' . $hash;
		echo '<div class="' . esc_attr( $bar_class ) . '" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . esc_attr( (string) $fill ) . '" aria-labelledby="' . esc_attr( $progress_id ) . '" aria-valuetext="' . esc_attr( $progress_label ) . '">';
		echo '<span class="handl-aicac-budget-bar__fill" style="width:' . esc_attr( (string) $fill ) . '%;"></span>';
		echo '</div>';
		echo '<p class="description handl-aicac-budget-progress-label" id="' . esc_attr( $progress_id ) . '" style="margin:4px 0 0;">';
		echo esc_html( $progress_label );
		echo '</p>';
		if ( $over ) {
			echo '<p class="description handl-aicac-budget-over-note" style="margin:2px 0 0;color:#b32d2e;">';
			if ( Budget::MODE_OBSERVE === $mode ) {
				echo esc_html__( 'Estimated budget reached — Observe-only mode', 'handl-ai-connector-access-control' );
			} else {
				echo esc_html__( 'Estimated budget reached — new calls blocked', 'handl-ai-connector-access-control' );
			}
			echo '</p>';
		}
	}

	/**
	 * AICAC-BUDGET-C: merge posted budget amounts/modes into policy (keep unposted plugins).
	 *
	 * @param array<string,mixed> $policy
	 * @param array<string,mixed> $base
	 */
	private function apply_plugin_budget_settings_from_post( array &$policy, array $base ): void {
		$budgets = Budget::sanitize_plugin_budgets( $base['plugin_budgets'] ?? array() );
		$modes   = Budget::sanitize_plugin_budget_modes( $base['plugin_budget_modes'] ?? array() );

		$posted_budgets = filter_input( INPUT_POST, 'handl_aicac_plugin_budgets', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		$posted_modes   = filter_input( INPUT_POST, 'handl_aicac_plugin_budget_modes', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		if ( ! is_array( $posted_budgets ) ) {
			$posted_budgets = array();
		}
		if ( ! is_array( $posted_modes ) ) {
			$posted_modes = array();
		}

		foreach ( $posted_budgets as $basename => $raw_amount ) {
			$basename = Plugin_Profile::sanitize_plugin( (string) $basename );
			if ( '' === $basename ) {
				continue;
			}
			$amount = Budget::sanitize_budget_amount( $raw_amount );
			if ( null === $amount ) {
				unset( $budgets[ $basename ], $modes[ $basename ] );
				continue;
			}
			$budgets[ $basename ] = $amount;
			if ( array_key_exists( $basename, $posted_modes ) ) {
				$modes[ $basename ] = Budget::sanitize_mode( $posted_modes[ $basename ] );
			} elseif ( ! isset( $modes[ $basename ] ) ) {
				$modes[ $basename ] = Budget::MODE_DENY;
			}
		}

		// Drop modes for plugins without a budget.
		foreach ( array_keys( $modes ) as $basename ) {
			if ( ! isset( $budgets[ $basename ] ) ) {
				unset( $modes[ $basename ] );
			}
		}

		if ( array() !== $budgets || array_key_exists( 'plugin_budgets', $base ) ) {
			$policy['plugin_budgets'] = $budgets;
		} else {
			unset( $policy['plugin_budgets'] );
		}
		if ( array() !== $modes || array_key_exists( 'plugin_budget_modes', $base ) ) {
			$policy['plugin_budget_modes'] = $modes;
		} else {
			unset( $policy['plugin_budget_modes'] );
		}
	}

	/**
	 * AICAC-RATE-CAP (#275): hour/day call-cap inputs for one rules-matrix row.
	 *
	 * @param array<string,int> $hour_caps
	 * @param array<string,int> $day_caps
	 */
	private function render_plugin_rate_cap_cell(
		string $basename,
		string $name,
		array $hour_caps,
		array $day_caps,
		string $rules_form_id
	): void {
		$hour = isset( $hour_caps[ $basename ] ) ? (string) $hour_caps[ $basename ] : '';
		$day  = isset( $day_caps[ $basename ] ) ? (string) $day_caps[ $basename ] : '';
		$hash = md5( $basename );

		echo '<label class="screen-reader-text" for="handl-aicac-rate-hour-' . esc_attr( $hash ) . '">';
		echo esc_html(
			sprintf(
				/* translators: %s: plugin name */
				__( 'Calls per hour cap for %s', 'handl-ai-connector-access-control' ),
				$name
			)
		);
		echo '</label>';
		echo '<input type="number" step="1" min="0" max="1000000" class="small-text" id="handl-aicac-rate-hour-' . esc_attr( $hash ) . '" name="handl_aicac_plugin_rate_caps_hour[' . esc_attr( $basename ) . ']" form="' . esc_attr( $rules_form_id ) . '" value="' . esc_attr( $hour ) . '" placeholder="' . esc_attr__( 'Hour', 'handl-ai-connector-access-control' ) . '" />';
		echo ' ';
		echo '<label class="screen-reader-text" for="handl-aicac-rate-day-' . esc_attr( $hash ) . '">';
		echo esc_html(
			sprintf(
				/* translators: %s: plugin name */
				__( 'Calls per day cap for %s', 'handl-ai-connector-access-control' ),
				$name
			)
		);
		echo '</label>';
		echo '<input type="number" step="1" min="0" max="1000000" class="small-text" id="handl-aicac-rate-day-' . esc_attr( $hash ) . '" name="handl_aicac_plugin_rate_caps_day[' . esc_attr( $basename ) . ']" form="' . esc_attr( $rules_form_id ) . '" value="' . esc_attr( $day ) . '" placeholder="' . esc_attr__( 'Day', 'handl-ai-connector-access-control' ) . '" />';
		echo '<p class="description" style="margin:4px 0 0;">' . esc_html__( 'Blank or 0 means no limit. Observe mode records activity without blocking calls.', 'handl-ai-connector-access-control' ) . '</p>';
	}

	/**
	 * AICAC-RATE-CAP (#275): merge posted hour/day caps into policy (keep unposted plugins).
	 *
	 * @param array<string,mixed> $policy
	 * @param array<string,mixed> $base
	 */
	private function apply_plugin_rate_cap_settings_from_post( array &$policy, array $base ): void {
		$hours = Rate_Cap::sanitize_plugin_caps( $base['plugin_rate_caps_hour'] ?? array() );
		$days  = Rate_Cap::sanitize_plugin_caps( $base['plugin_rate_caps_day'] ?? array() );

		$posted_hours = filter_input( INPUT_POST, 'handl_aicac_plugin_rate_caps_hour', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		$posted_days  = filter_input( INPUT_POST, 'handl_aicac_plugin_rate_caps_day', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		if ( ! is_array( $posted_hours ) ) {
			$posted_hours = array();
		}
		if ( ! is_array( $posted_days ) ) {
			$posted_days = array();
		}

		foreach ( $posted_hours as $basename => $raw ) {
			$basename = Plugin_Profile::sanitize_plugin( (string) $basename );
			if ( '' === $basename ) {
				continue;
			}
			$cap = Rate_Cap::sanitize_cap( $raw );
			if ( null === $cap ) {
				unset( $hours[ $basename ] );
			} else {
				$hours[ $basename ] = $cap;
			}
		}
		foreach ( $posted_days as $basename => $raw ) {
			$basename = Plugin_Profile::sanitize_plugin( (string) $basename );
			if ( '' === $basename ) {
				continue;
			}
			$cap = Rate_Cap::sanitize_cap( $raw );
			if ( null === $cap ) {
				unset( $days[ $basename ] );
			} else {
				$days[ $basename ] = $cap;
			}
		}

		if ( array() !== $hours || array_key_exists( 'plugin_rate_caps_hour', $base ) ) {
			$policy['plugin_rate_caps_hour'] = $hours;
		} else {
			unset( $policy['plugin_rate_caps_hour'] );
		}
		if ( array() !== $days || array_key_exists( 'plugin_rate_caps_day', $base ) ) {
			$policy['plugin_rate_caps_day'] = $days;
		} else {
			unset( $policy['plugin_rate_caps_day'] );
		}
	}

	/**
	 * AICAC-RATE-CAP (#275): dashboard notice when plugins are near or over call caps.
	 *
	 * @param array<string,mixed> $policy
	 */
	private function render_rate_cap_dashboard_banner( array $policy ): void {
		$list = Rate_Cap::active_pressure_list( $policy );
		if ( empty( $list ) ) {
			return;
		}

		$capped = 0;
		$warn   = 0;
		foreach ( $list as $row ) {
			if ( 'capped' === ( $row['state'] ?? '' ) ) {
				++$capped;
			} else {
				++$warn;
			}
		}

		echo '<div class="notice notice-warning inline handl-aicac-rate-cap-banner" style="margin:12px 0;padding:8px 12px;">';
		$observe = ! empty( $policy['audit_only'] );
		if ( $capped > 0 ) {
			echo '<p style="margin:0 0 6px;"><strong>';
			if ( $observe ) {
				echo esc_html(
					sprintf(
						/* translators: %d: number of plugins */
						_n(
							'Call cap reached for %d plugin. Observe mode is on, so calls continue.',
							'Call caps reached for %d plugins. Observe mode is on, so calls continue.',
							$capped,
							'handl-ai-connector-access-control'
						),
						$capped
					)
				);
			} else {
				echo esc_html(
					sprintf(
						/* translators: %d: number of plugins */
						_n(
							'Call cap reached for %d plugin. Further AI Client calls from that plugin are blocked.',
							'Call caps reached for %d plugins. Further AI Client calls from those plugins are blocked.',
							$capped,
							'handl-ai-connector-access-control'
						),
						$capped
					)
				);
			}
			echo '</strong></p>';
		} elseif ( $warn > 0 ) {
			echo '<p style="margin:0 0 6px;"><strong>';
			echo esc_html(
				sprintf(
					/* translators: %d: number of plugins */
					_n(
						'%d plugin has used at least 80%% of a call cap.',
						'%d plugins have used at least 80%% of a call cap.',
						$warn,
						'handl-ai-connector-access-control'
					),
					$warn
				)
			);
			echo '</strong></p>';
		}
		$rules_url = self::screen_url( 'rules' );
		echo '<p style="margin:8px 0 0;"><a href="' . esc_url( $rules_url ) . '">' . esc_html__( 'Review call caps on the Rules tab', 'handl-ai-connector-access-control' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Dashboard: active alert mutes with cancel.
	 *
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_alert_snooze_dashboard_line( array $plugins ): void {
		$active = Alert_Snooze::active_list();
		if ( empty( $active ) ) {
			return;
		}

		echo '<div class="notice notice-info inline handl-aicac-alert-snoozes" style="margin:12px 0;padding:8px 12px;">';
		echo '<p style="margin:0 0 6px;"><strong>' . esc_html__( 'Alerts muted', 'handl-ai-connector-access-control' ) . '</strong></p>';
		echo '<ul style="margin:0;padding-left:1.2em;">';
		foreach ( $active as $row ) {
			$basename = (string) $row['plugin'];
			$label    = isset( $plugins[ $basename ]['Name'] ) ? (string) $plugins[ $basename ]['Name'] : $basename;
			$until    = Alert_Snooze::until_time_label( (int) $row['until'] );
			echo '<li style="margin:0 0 6px;">';
			echo esc_html(
				sprintf(
					/* translators: 1: plugin name, 2: local end time */
					__( '%1$s until %2$s', 'handl-ai-connector-access-control' ),
					$label,
					$until
				)
			);
			echo ' ';
			echo '<form method="post" style="display:inline;">';
			wp_nonce_field( 'handl_aicac_cancel_alert_snooze', 'handl_aicac_nonce' );
			echo '<input type="hidden" name="handl_aicac_action" value="cancel_alert_snooze" />';
			echo '<input type="hidden" name="handl_aicac_tab" value="dashboard" />';
			echo '<input type="hidden" name="handl_aicac_snooze_plugin" value="' . esc_attr( $basename ) . '" />';
			submit_button( __( 'Cancel mute', 'handl-ai-connector-access-control' ), 'secondary small', 'submit', false );
			echo '</form>';
			echo '</li>';
		}
		echo '</ul>';
		echo '<p class="description" style="margin:6px 0 0;">' . esc_html__( 'Muted plugins still follow your rules and still write to the activity log. Alert emails and webhooks are not sent during the mute.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Dashboard Needs attention: alert email/webhook delivery failures.
	 *
	 * Mirrors the danger state on the Alert delivery tile so the healthy
	 * all-clear is never shown while that tile reports consecutive failures.
	 *
	 * @param array<string,mixed> $policy
	 */
	private function render_alert_delivery_dashboard_line( array $policy ): void {
		$email_to     = Alerts::resolve_email( $policy );
		$webhook_url  = Alerts::resolve_webhook( $policy );
		$show_email   = '' !== $email_to;
		$show_webhook = '' !== $webhook_url;
		if ( ! $show_email && ! $show_webhook ) {
			return;
		}

		$health  = Alert_Health::get_state();
		$failing = array();
		if ( $show_email ) {
			$row = $health[ Alert_Health::CHANNEL_EMAIL ];
			if ( (int) $row['consecutive_failures'] >= Alert_Health::FAILURE_THRESHOLD ) {
				$failing[] = array(
					'channel' => Alert_Health::CHANNEL_EMAIL,
					'row'     => $row,
				);
			}
		}
		if ( $show_webhook ) {
			$row = $health[ Alert_Health::CHANNEL_WEBHOOK ];
			if ( (int) $row['consecutive_failures'] >= Alert_Health::FAILURE_THRESHOLD ) {
				$failing[] = array(
					'channel' => Alert_Health::CHANNEL_WEBHOOK,
					'row'     => $row,
				);
			}
		}
		if ( empty( $failing ) ) {
			return;
		}

		$labels = array();
		foreach ( $failing as $item ) {
			$labels[] = Alert_Health::channel_label( (string) $item['channel'] );
		}

		echo '<div class="notice notice-error inline handl-aicac-alert-delivery-failing" style="margin:12px 0;padding:8px 12px;">';
		echo '<p style="margin:0 0 6px;"><strong>' . esc_html__( 'Alert sending is failing repeatedly', 'handl-ai-connector-access-control' ) . '</strong></p>';
		echo '<p class="description" style="margin:0 0 6px;">';
		echo esc_html(
			sprintf(
				/* translators: %s: comma-separated channel labels */
				__( 'Alert sending failed at least 3 times in a row for: %s. Check your email or webhook settings, then send a test from the Dashboard.', 'handl-ai-connector-access-control' ),
				implode( ', ', $labels )
			)
		);
		echo '</p><ul class="handl-aicac-needs-attention__list">';
		foreach ( $failing as $item ) {
			echo '<li>' . esc_html( Alert_Health::format_status_line( (string) $item['channel'], $item['row'] ) ) . '</li>';
		}
		echo '</ul>';
		$alerts_url = self::screen_url( 'alerts' ) . '#handl-aicac-alert-email';
		echo '<p style="margin:8px 0 0;"><a href="' . esc_url( $alerts_url ) . '">' . esc_html__( 'Alerts & Settings', 'handl-ai-connector-access-control' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Dashboard line: plugins awaiting review with Rules prefill links.
	 *
	 * @param array<string,mixed>               $policy
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_new_plugin_dashboard_line( array $policy, array $plugins ): void {
		$pending = New_Plugin::pending_plugins( $policy );
		if ( empty( $pending ) ) {
			return;
		}

		$count = count( $pending );
		echo '<div class="notice notice-warning inline handl-aicac-new-plugin-pending" style="margin:12px 0;padding:8px 12px;">';
		echo '<p style="margin:0 0 6px;"><strong>';
		echo esc_html(
			sprintf(
				/* translators: %d: number of plugins awaiting AI policy review */
				_n(
					'%d plugin awaiting AI access review',
					'%d plugins awaiting AI access review',
					$count,
					'handl-ai-connector-access-control'
				),
				$count
			)
		);
		echo '</strong></p><ul class="handl-aicac-needs-attention__list">';
		// #248: at most five names here. The count plus Review all in Rules
		// covers the rest, so the full list is not repeated on the Dashboard.
		$shown = 0;
		foreach ( $pending as $basename ) {
			if ( $shown >= 5 ) {
				break;
			}
			++$shown;
			$label = isset( $plugins[ $basename ]['Name'] ) ? (string) $plugins[ $basename ]['Name'] : $basename;
			$url   = New_Plugin::review_rules_url( $basename );
			echo '<li><a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></li>';
		}
		echo '</ul>';
		if ( $count > $shown ) {
			echo '<p class="handl-aicac-needs-attention__more">';
			echo esc_html(
				sprintf(
					/* translators: %d: number of plugins not listed above */
					_n(
						'%d more plugin is waiting.',
						'%d more plugins are waiting.',
						$count - $shown,
						'handl-ai-connector-access-control'
					),
					$count - $shown
				)
			);
			echo '</p>';
		}
		echo '<p style="margin:8px 0 0;"><a href="' . esc_url( New_Plugin::review_all_url() ) . '">' . esc_html__( 'Review all in Rules', 'handl-ai-connector-access-control' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Dashboard line: stale or orphaned explicit rules.
	 *
	 * @param array<string,mixed>               $policy
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_review_due_dashboard_line( array $policy, array $plugins ): void {
		$snap  = Review_Due::snapshot( $policy, $plugins );
		$count = Review_Due::inbox_count( $snap );
		if ( $count <= 0 ) {
			return;
		}

		$url = self::screen_url( 'rules' );
		echo '<div class="notice notice-warning inline handl-aicac-review-due" style="margin:12px 0;padding:8px 12px;">';
		echo '<p style="margin:0;"><a href="' . esc_url( $url ) . '">';
		echo esc_html(
			sprintf(
				/* translators: %d: number of rules due for review */
				_n(
					'%d rule needs review',
					'%d rules need review',
					$count,
					'handl-ai-connector-access-control'
				),
				$count
			)
		);
		echo '</a></p></div>';
	}

	/**
	 * Rules-tab inbox: stale and orphaned explicit rules.
	 *
	 * Sibling of the Rules form (no nesting). Buttons use form=.
	 *
	 * @param array<string,mixed>               $policy
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_review_due_section( array $policy, array $plugins ): void {
		$snap = Review_Due::snapshot( $policy, $plugins );
		$days = (int) $snap['days'];

		echo '<div class="handl-aicac-review-due-box" style="margin:0 0 1.5em;padding:12px 14px;border:1px solid #c3c4c7;background:#fff;">';
		echo '<h2 style="margin:0 0 8px;">' . esc_html__( 'Rules due for review', 'handl-ai-connector-access-control' ) . '</h2>';
		echo '<p class="description" style="margin:0 0 10px;">' . esc_html__( 'Confirm that each rule is still correct. This does not change Allow or Deny.', 'handl-ai-connector-access-control' ) . '</p>';

		echo '<p style="margin:0 0 12px;">';
		echo '<label for="handl-aicac-review-due-days">' . esc_html__( 'Review window', 'handl-ai-connector-access-control' ) . '</label> ';
		echo '<select id="handl-aicac-review-due-days" name="handl_aicac_review_due_days" form="handl-aicac-review-window">';
		$options = array(
			90  => __( '90 days', 'handl-ai-connector-access-control' ),
			30  => __( '30 days', 'handl-ai-connector-access-control' ),
			180 => __( '180 days', 'handl-ai-connector-access-control' ),
			0   => __( 'Off', 'handl-ai-connector-access-control' ),
		);
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $days, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> ';
		echo '<button type="submit" class="button" form="handl-aicac-review-window">' . esc_html__( 'Save window', 'handl-ai-connector-access-control' ) . '</button>';
		echo '</p>';

		if ( empty( $snap['rows'] ) ) {
			echo '<p class="description" style="margin:0;">' . esc_html__( 'Nothing needs review.', 'handl-ai-connector-access-control' ) . '</p>';
			echo '</div>';
			return;
		}

		echo '<table class="widefat striped" style="margin:0 0 10px;">';
		echo '<thead><tr>';
		echo '<td class="check-column"><label class="screen-reader-text" for="handl-aicac-review-select-all">' . esc_html__( 'Select all', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<input id="handl-aicac-review-select-all" type="checkbox" /></td>';
		echo '<th>' . esc_html__( 'Plugin', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th>' . esc_html__( 'Access', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th>' . esc_html__( 'Last reviewed', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th></th>';
		echo '</tr></thead><tbody>';
		foreach ( $snap['rows'] as $row ) {
			$basename = (string) $row['basename'];
			$label    = isset( $plugins[ $basename ]['Name'] ) ? (string) $plugins[ $basename ]['Name'] : $basename;
			$rule     = (string) $row['rule'];
			$rule_lbl = 'deny' === $rule ? __( 'Deny', 'handl-ai-connector-access-control' ) : __( 'Allow', 'handl-ai-connector-access-control' );
			$ts       = (int) $row['last_reviewed'];
			$when     = $ts > 0
				? ( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d', $ts ) : gmdate( 'Y-m-d', $ts ) )
				: __( 'Never reviewed', 'handl-ai-connector-access-control' );
			$status   = ! empty( $row['orphaned'] )
				? __( 'Plugin is not installed', 'handl-ai-connector-access-control' )
				: __( 'Due', 'handl-ai-connector-access-control' );

			echo '<tr>';
			echo '<th class="check-column"><input type="checkbox" class="handl-aicac-review-cb" name="handl_aicac_review_plugins[]" value="' . esc_attr( $basename ) . '" form="handl-aicac-review-confirm" /></th>';
			echo '<td>' . esc_html( $label ) . '<br /><code>' . esc_html( $basename ) . '</code></td>';
			echo '<td>' . esc_html( $rule_lbl ) . '</td>';
			echo '<td>' . esc_html( $when ) . '</td>';
			echo '<td>' . esc_html( $status ) . '</td>';
			echo '<td><button type="submit" class="button button-small" name="handl_aicac_confirm_plugin" value="' . esc_attr( $basename ) . '" form="handl-aicac-review-confirm">' . esc_html__( 'Still correct', 'handl-ai-connector-access-control' ) . '</button></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '<p style="margin:0;">';
		echo '<button type="submit" class="button" form="handl-aicac-review-confirm">' . esc_html__( 'Confirm selected', 'handl-ai-connector-access-control' ) . '</button> ';
		echo '<button type="submit" class="button" name="handl_aicac_confirm_all_due" value="1" form="handl-aicac-review-confirm">' . esc_html__( 'Confirm all due', 'handl-ai-connector-access-control' ) . '</button> ';
		echo '<button type="submit" class="button" form="handl-aicac-review-snooze">' . esc_html__( 'Remind me in 7 days', 'handl-ai-connector-access-control' ) . '</button>';
		echo '</p>';
		echo '<script>';
		echo '(function(){var all=document.getElementById("handl-aicac-review-select-all");if(!all)return;';
		echo 'all.addEventListener("change",function(){document.querySelectorAll("input.handl-aicac-review-cb").forEach(function(cb){cb.checked=all.checked;});});';
		echo '})();';
		echo '(function(){var snooze=document.getElementById("handl-aicac-review-snooze");if(!snooze)return;';
		echo 'snooze.addEventListener("submit",function(){snooze.querySelectorAll(\'input[name="handl_aicac_review_plugins[]"]\').forEach(function(n){n.remove();});';
		echo 'document.querySelectorAll("input.handl-aicac-review-cb:checked").forEach(function(cb){var h=document.createElement("input");h.type="hidden";h.name="handl_aicac_review_plugins[]";h.value=cb.value;snooze.appendChild(h);});});';
		echo '})();';
		echo '</script>';
		echo '</div>';
	}


	private function render_role_gate_settings_rows( array $policy, string $form_id ): void {
		$enabled  = ! empty( $policy['role_gate_enabled'] );
		$available = Policy::available_roles_for_gate();
		$allowed  = Policy::sanitize_allowed_roles( $policy['allowed_roles'] ?? array() );
		// Gate ON: mirror stored list exactly (empty = none checked). Gate OFF + empty: all checked default.
		$checked  = Policy::role_gate_checked_roles( $enabled, $allowed, $available );
		$list_class = 'handl-aicac-role-gate-list' . ( $enabled ? '' : ' is-muted' );

		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Limit by role', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<td>';
		echo '<label><input type="checkbox" name="handl_aicac_role_gate_enabled" value="1" form="' . esc_attr( $form_id ) . '" ' . checked( $enabled, true, false ) . ' id="handl-aicac-role-gate-enabled" /> ';
		echo esc_html__( 'Only selected WordPress roles may start AI Client calls', 'handl-ai-connector-access-control' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Off by default, so every role is allowed. When enabled, users with an unselected role are blocked. Blocks appear in the log and alerts as “role not allowed.” Cron, WP-CLI, and requests without a signed-in user are not limited.', 'handl-ai-connector-access-control' ) . '</p>';

		echo '<div class="' . esc_attr( $list_class ) . '" id="handl-aicac-role-gate-wrap" style="margin-top:10px;max-width:28em;">';
		echo '<p class="handl-aicac-role-gate__heading" id="handl-aicac-role-gate-heading"><strong>' . esc_html__( 'Allowed roles', 'handl-ai-connector-access-control' ) . '</strong></p>';
		echo '<p class="description handl-aicac-role-gate__state" id="handl-aicac-role-gate-state"' . ( $enabled ? ' hidden' : '' ) . '>' . esc_html__( 'This list applies only while Limit by role is on.', 'handl-ai-connector-access-control' ) . '</p>';
		if ( $enabled && empty( $allowed ) ) {
			echo '<p class="description" style="color:#b32d2e;"><strong>' . esc_html__( 'No roles selected. Every signed-in user will be blocked.', 'handl-ai-connector-access-control' ) . '</strong></p>';
		}
		if ( empty( $available ) ) {
			echo '<p class="description">' . esc_html__( 'No WordPress roles are available on this site.', 'handl-ai-connector-access-control' ) . '</p>';
		} else {
			foreach ( $checked as $slug ) {
				echo '<input type="hidden" name="handl_aicac_allowed_roles_rendered[]" value="' . esc_attr( (string) $slug ) . '" form="' . esc_attr( $form_id ) . '" />';
			}
			echo '<div class="handl-aicac-role-gate__list" role="group" aria-labelledby="handl-aicac-role-gate-heading" aria-describedby="handl-aicac-role-gate-state">';
			$i = 0;
			foreach ( $available as $slug => $label ) {
				++$i;
				$id  = 'handl-aicac-role-' . (string) $i;
				$on  = in_array( $slug, $checked, true );
				echo '<label class="handl-aicac-role-gate__item" for="' . esc_attr( $id ) . '" style="display:block;margin:2px 0;">';
				echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="handl_aicac_allowed_roles[]" value="' . esc_attr( $slug ) . '" form="' . esc_attr( $form_id ) . '" ' . checked( $on, true, false ) . ' /> ';
				echo '<span>' . esc_html( $label ) . '</span> <code style="font-size:11px;">' . esc_html( $slug ) . '</code>';
				echo '</label>';
			}
			echo '</div>';
		}
		echo '</div>';
		echo '<script>';
		echo '(function(){var k=document.getElementById("handl-aicac-role-gate-enabled"),w=document.getElementById("handl-aicac-role-gate-wrap"),n=document.getElementById("handl-aicac-role-gate-state");';
		echo 'if(!k||!w)return;function s(){w.classList.toggle("is-muted",!k.checked);if(n)n.hidden=k.checked;}k.addEventListener("change",s);s();})();';
		echo '</script>';
		echo '</td>';
		echo '</tr>';
	}

	private function render_suggested_rules( array $log, array $policy, array $plugins, array $log_filters ): void {
		$suggested = Policy::suggested_rules_from_log( $log, $policy, $plugins );

		// #248: secondary disclosure, collapsed when there is nothing to act on.
		$this->disclosure_open( __( 'Suggested rules', 'handl-ai-connector-access-control' ), ! empty( $suggested ), 'handl-aicac-suggested-rules' );
		echo '<p class="description handl-aicac-log-meta" style="margin-top:0;">';
		echo esc_html__( 'Plugins found while Learn mode was on. “Would block at plugin level” reflects only the Emergency stop and plugin rule. AI type rules are evaluated separately.', 'handl-ai-connector-access-control' );
		echo '</p>';

		if ( empty( $suggested ) ) {
			echo '<p>' . esc_html__( 'No identified plugin calls in the log yet.', 'handl-ai-connector-access-control' ) . '</p>';
			$this->disclosure_close();
			return;
		}

		$this->table_frame_open();

		echo '<table class="widefat striped handl-aicac-suggested-rules">';
		echo '<thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Plugin', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Calls', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Last seen', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Rule', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Would block at plugin level', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Actions', 'handl-ai-connector-access-control' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( array_slice( $suggested, 0, 30 ) as $row ) {
			echo '<tr>';
			echo '<td><strong>' . esc_html( $row['label'] ) . '</strong><br /><code>' . esc_html( $row['plugin'] ) . '</code></td>';
			echo '<td>' . esc_html( number_format_i18n( (int) $row['calls'] ) ) . '</td>';
			echo '<td>' . esc_html( ! empty( $row['last_ts'] ) ? wp_date( 'Y-m-d H:i:s', (int) $row['last_ts'] ) : '—' ) . '</td>';
			echo '<td>' . esc_html( $this->format_explicit_rule_label( (string) $row['explicit'] ) ) . '</td>';
			echo '<td>' . $this->render_decision_badge( (string) $row['effective'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td class="handl-aicac-quick-actions">';
			$this->render_quick_rule_buttons( (string) $row['plugin'], $log_filters );
			$this->render_graduate_plugin_action( (string) $row['plugin'], $policy, $plugins );
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		$this->table_frame_close();
		$this->disclosure_close();
	}

	private function format_explicit_rule_label( string $explicit ): string {
		if ( 'allow' === $explicit ) {
			return __( 'Allow', 'handl-ai-connector-access-control' );
		}
		if ( 'deny' === $explicit ) {
			return __( 'Deny', 'handl-ai-connector-access-control' );
		}
		return __( 'Default', 'handl-ai-connector-access-control' );
	}

	/**
	 * @param array{decision:string,operation:string,provider:string,model:string,plugin:string,source:string} $log_filters
	 */
	private function render_quick_rule_buttons( string $plugin_basename, array $log_filters ): void {
		if ( '' === $plugin_basename ) {
			return;
		}

		foreach ( array( 'allow', 'deny' ) as $rule ) {
			echo '<form method="post" class="handl-aicac-quick-rule-form">';
			wp_nonce_field( 'handl_aicac_quick_rule', 'handl_aicac_nonce' );
			echo '<input type="hidden" name="handl_aicac_action" value="quick_rule" />';
			echo '<input type="hidden" name="handl_aicac_quick_plugin" value="' . esc_attr( $plugin_basename ) . '" />';
			echo '<input type="hidden" name="handl_aicac_quick_rule" value="' . esc_attr( $rule ) . '" />';
			$this->render_log_filter_hiddens( $log_filters );
			$label = 'allow' === $rule
				? __( 'Allow', 'handl-ai-connector-access-control' )
				: __( 'Deny', 'handl-ai-connector-access-control' );
			$attrs = array( 'class' => 'button button-small' );
			if ( 'deny' === $rule ) {
				$attrs['class'] .= ' button-link-delete';
			}
			submit_button( $label, 'secondary', 'submit', false, $attrs );
			echo '</form>';
		}
	}

	private function handle_save_log(): void {
		$this->require_admin_mutation( 'handl_aicac_save_policy' );

		$previous = Policy::get_policy();
		$policy   = $previous;

		$this->apply_log_settings_from_post( $policy );

		Policy::save_policy( $policy );
		Log_Retention::after_settings_saved( $previous, $policy );

		// Entry-count prune always; time-based prune waits for export-before-prune when pending.
		if ( ! Log_Retention::should_defer_ttl_prune() ) {
			Policy::prune_stored_log();
		} else {
			// Apply entry-count cap only while export is pending.
			$cap_policy = Policy::get_policy();
			$cap_policy['log_max_age_days'] = null;
			$log = get_option( Plugin::LOG_OPTION_KEY );
			$log = is_array( $log ) ? $log : array();
			$kept = Policy::apply_log_retention( $log, $cap_policy, time() );
			if ( count( $kept ) !== count( $log ) || $kept != $log ) { // phpcs:ignore WordPress.PHP.StrictComparisons.LooseComparison
				update_option( Plugin::LOG_OPTION_KEY, $kept, false );
			}
		}
	}

	/**
	 * AICAC-RETENTION: CSV export gate before the first automatic prune.
	 *
	 * @param array<string,mixed> $policy
	 */
	private function render_log_retention_export_gate( array $policy ): void {
		if ( ! Log_Retention::is_export_pending() ) {
			$meta = Log_Retention::meta();
			if ( $meta['last_prune_ts'] > 0 ) {
				$when = function_exists( 'wp_date' )
					? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $meta['last_prune_ts'] )
					: gmdate( 'Y-m-d H:i', (int) $meta['last_prune_ts'] );
				echo '<p class="description" style="margin-top:8px;">';
				echo esc_html(
					sprintf(
						/* translators: %s: localized date/time of last prune */
						__( 'Last automatic cleanup: %s.', 'handl-ai-connector-access-control' ),
						$when
					)
				);
				echo '</p>';
			}
			return;
		}

		$days = Policy::sanitize_log_max_age_days( $policy['log_max_age_days'] ?? null );
		$log  = get_option( Plugin::LOG_OPTION_KEY );
		$log  = is_array( $log ) ? $log : array();
		$n    = null !== $days ? count( Log_Retention::rows_past_retention( $log, $days ) ) : 0;

		echo '<div class="notice notice-warning inline" style="margin-top:10px;"><p>';
		echo esc_html(
			sprintf(
				/* translators: %d: number of activity rows older than the retention period */
				_n(
					'%d activity entry is older than your selected keep period. Download it as a CSV before cleanup continues, or delete it without downloading.',
					'%d activity entries are older than your selected keep period. Download them as a CSV before cleanup continues, or delete them without downloading.',
					$n,
					'handl-ai-connector-access-control'
				),
				$n
			)
		);
		echo '</p><p>';
		echo '<form method="post" style="display:inline-block;margin:0 8px 0 0;">';
		wp_nonce_field( 'handl_aicac_export_prune_candidates', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="export_prune_candidates" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="activity" />';
		submit_button( __( 'Download rows to be removed (CSV)', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false );
		echo '</form>';
		echo '<form method="post" style="display:inline-block;margin:0;">';
		wp_nonce_field( 'handl_aicac_skip_prune_export', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="skip_prune_export" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="activity" />';
		submit_button( __( 'Delete without downloading', 'handl-ai-connector-access-control' ), 'link', 'submit', false );
		echo '</form>';
		echo '</p></div>';
	}

	private function render_option( string $value, string $current, string $label ): void {
		echo '<option value="' . esc_attr( $value ) . '" ' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
	}

	/**
	 * @param array<string,mixed> $row
	 * @param array<string,array<string,mixed>> $plugins
	 * @param array<string,mixed> $policy
	 * @param array{decision:string,operation:string,provider:string,model:string,plugin:string,source:string} $log_filters
	 */
	private function render_log_row( array $row, array $plugins, array $policy, array $log_filters ): void {
		$ts        = isset( $row['ts'] ) ? (int) $row['ts'] : 0;
		$decision  = isset( $row['decision'] ) ? (string) $row['decision'] : '';
		$operation = isset( $row['operation'] ) ? (string) $row['operation'] : '';
		$provider  = isset( $row['provider'] ) ? (string) $row['provider'] : '';
		$plugin    = isset( $row['plugin'] ) ? (string) $row['plugin'] : '';
		$file      = isset( $row['file'] ) ? (string) $row['file'] : '';
		$user_id   = isset( $row['user_id'] ) ? (int) $row['user_id'] : 0;
		$uri       = isset( $row['uri'] ) ? (string) $row['uri'] : '';
		$prompt        = isset( $row['prompt_preview'] ) ? (string) $row['prompt_preview'] : '';
		$input_tokens  = array_key_exists( 'input_tokens', $row ) ? (int) $row['input_tokens'] : null;
		$output_tokens = array_key_exists( 'output_tokens', $row ) ? (int) $row['output_tokens'] : null;
		$thought_tokens = array_key_exists( 'thought_tokens', $row ) ? (int) $row['thought_tokens'] : null;
		$is_direct_http = isset( $row['channel'] ) && 'direct_http' === (string) $row['channel'];
		$host           = isset( $row['host'] ) ? (string) $row['host'] : '';
		if ( $is_direct_http && '' === $provider && ! empty( $row['shadow_provider'] ) ) {
			$provider = (string) $row['shadow_provider'];
		}

		$model          = $this->get_log_row_model( $row );
		$model_inferred = ! empty( $row['model_inferred'] );

		$plugin_label = $plugin;
		if ( $plugin && isset( $plugins[ $plugin ]['Name'] ) ) {
			$plugin_label = (string) $plugins[ $plugin ]['Name'];
		}

		echo '<tr>';
		echo '<td class="column-time">' . esc_html( $ts ? wp_date( 'Y-m-d H:i:s', $ts ) : '—' ) . '</td>';
		echo '<td>';
		if ( class_exists( Key_Custody::class, false ) && Key_Custody::is_amnesia_log_row( $row ) ) {
			$amnesia_line = isset( $row['denial_reason'] ) ? (string) $row['denial_reason'] : '';
			if ( '' !== $amnesia_line ) {
				echo '<span class="description handl-aicac-denial-reason">' . esc_html( $amnesia_line ) . '</span>';
			}
		} else {
			echo $this->render_decision_badge( $decision ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( class_exists( Why::class, false ) ) {
				echo Why::render_expander( $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		}
		$storm_count = Retry_Storm::storm_count_from_row( $row );
		if ( $storm_count > 0 ) {
			echo ' <span class="handl-aicac-badge handl-aicac-badge--storm">';
			echo esc_html(
				sprintf(
					/* translators: %d: collapsed retry-storm deny count stored on this Activity row */
					_n(
						'%d blocked attempt',
						'%d blocked attempts',
						$storm_count,
						'handl-ai-connector-access-control'
					),
					$storm_count
				)
			);
			echo '</span>';
		}
		if ( $is_direct_http ) {
			echo '<br /><span class="description handl-aicac-shadow-label" style="font-size:11px;">';
			if ( 'deny' === $decision ) {
				echo esc_html__( 'outside AI Client; blocked', 'handl-ai-connector-access-control' );
			} elseif ( 'allow' === $decision && ! empty( $row['shadow_exception'] ) ) {
				echo esc_html__( 'outside AI Client; allowed by exception', 'handl-ai-connector-access-control' );
			} else {
				echo esc_html__( 'outside AI Client; observed, not blocked', 'handl-ai-connector-access-control' );
			}
			echo '</span>';
			$cluster_count = isset( $row['count'] ) ? (int) $row['count'] : 1;
			if ( $cluster_count > 1 ) {
				echo '<br /><span class="description handl-aicac-shadow-count" style="font-size:11px;">';
				// count = HTTP calls (not page loads). Span from first_ts..ts when collapsed.
				$first_ts = isset( $row['first_ts'] ) ? (int) $row['first_ts'] : 0;
				$last_ts  = $ts > 0 ? $ts : ( isset( $row['ts'] ) ? (int) $row['ts'] : 0 );
				if ( $first_ts > 0 && $last_ts > 0 && $last_ts !== $first_ts ) {
					echo esc_html(
						sprintf(
							/* translators: 1: call count, 2: first time, 3: last time */
							_n(
								'observed %1$d call between %2$s and %3$s',
								'observed %1$d calls between %2$s and %3$s',
								$cluster_count,
								'handl-ai-connector-access-control'
							),
							$cluster_count,
							wp_date( 'Y-m-d H:i:s', $first_ts ),
							wp_date( 'Y-m-d H:i:s', $last_ts )
						)
					);
				} else {
					echo esc_html(
						sprintf(
							/* translators: %d: number of HTTP calls in this cluster */
							_n(
								'observed %d call',
								'observed %d calls',
								$cluster_count,
								'handl-ai-connector-access-control'
							),
							$cluster_count
						)
					);
				}
				echo '</span>';
			}
		}
		// Learn-mode "would" is AI Client only — direct_http is observe-only (no would-enforce).
		if ( ! $is_direct_http && ! empty( $policy['audit_only'] ) ) {
			$would = isset( $row['would_decision'] ) ? (string) $row['would_decision'] : '';
			if ( '' === $would && $plugin ) {
				$would = Policy::effective_decision_label( $policy, $plugin );
			}
			if ( '' !== $would && $would !== $decision ) {
				echo '<br /><span class="description" style="font-size:11px;">';
				echo esc_html__( 'would', 'handl-ai-connector-access-control' ) . ' ';
				echo wp_kses_post( $this->render_decision_badge( $would ) );
				echo '</span>';
			}
		}
		if ( ! $is_direct_http && ! empty( $row['budget_over'] ) && 'allow' === $decision ) {
			echo '<br /><span class="description handl-aicac-budget-observe" style="font-size:11px;">';
			echo esc_html__( 'Estimated budget reached — this call would have been blocked', 'handl-ai-connector-access-control' );
			echo '</span>';
		}
		$reason = isset( $row['denial_reason'] ) ? (string) $row['denial_reason'] : '';
		if ( '' !== $reason && ( 'deny' === $decision || ( ! empty( $policy['audit_only'] ) && 'deny' === ( $row['would_decision'] ?? '' ) ) ) ) {
			$reason_label = $this->format_denial_reason_label( $reason );
			if ( 'residency' === $reason && ! empty( $row['residency_rule'] ) ) {
				$reason_label .= ' (' . (string) $row['residency_rule'] . ')';
			}
			echo '<br /><span class="description handl-aicac-denial-reason">' . esc_html( $reason_label ) . '</span>';
		}
		if ( 'allow' === $decision && ! empty( $row['residency_unknown'] ) ) {
			echo '<br /><span class="description">' . esc_html__( 'Provider region unknown', 'handl-ai-connector-access-control' ) . '</span>';
		}
		$qh_name = isset( $row['quiet_hours_window'] ) ? (string) $row['quiet_hours_window'] : '';
		if ( '' !== $qh_name ) {
			$qh_mode = isset( $row['quiet_hours_mode'] ) ? (string) $row['quiet_hours_mode'] : '';
			$qh_line = sprintf(
				/* translators: %s: quiet hours window name */
				__( 'Quiet hours: %s', 'handl-ai-connector-access-control' ),
				$qh_name
			);
			if ( Quiet_Hours::MODE_OBSERVE === $qh_mode ) {
				$qh_line .= ' (' . __( 'logging only', 'handl-ai-connector-access-control' ) . ')';
			}
			echo '<br /><span class="description handl-aicac-quiet-hours" style="font-size:11px;">' . esc_html( $qh_line ) . '</span>';
		}
		if ( ! empty( $row['drift_first_seen'] ) ) {
			echo '<br /><span class="description handl-aicac-drift-first-seen" style="font-size:11px;">' . esc_html__( 'first seen', 'handl-ai-connector-access-control' ) . '</span>';
		}
		$user_role = isset( $row['user_role'] ) ? (string) $row['user_role'] : '';
		if ( '' !== $user_role ) {
			echo '<br /><span class="description handl-aicac-user-role" style="font-size:11px;">' . esc_html__( 'Role:', 'handl-ai-connector-access-control' ) . ' <code>' . esc_html( $user_role ) . '</code></span>';
		}
		$matched = array();
		if ( isset( $row['matched_tools'] ) && is_array( $row['matched_tools'] ) ) {
			$matched = $row['matched_tools'];
		} elseif ( isset( $row['matched_abilities'] ) && is_array( $row['matched_abilities'] ) ) {
			$matched = $row['matched_abilities'];
		}
		if ( ! empty( $matched ) ) {
			echo '<br /><span class="description handl-aicac-matched-tools"><code>' . esc_html( implode( ', ', array_map( 'strval', $matched ) ) ) . '</code></span>';
		}
		$armed = array();
		if ( isset( $row['armed_tools'] ) && is_array( $row['armed_tools'] ) ) {
			$armed = $row['armed_tools'];
		} elseif ( isset( $row['armed_abilities'] ) && is_array( $row['armed_abilities'] ) ) {
			$armed = $row['armed_abilities'];
		}
		if ( ! empty( $armed ) && empty( $matched ) ) {
			echo '<br /><span class="description handl-aicac-armed-tools">' . esc_html__( 'tools offered:', 'handl-ai-connector-access-control' ) . ' <code>' . esc_html( implode( ', ', array_map( 'strval', $armed ) ) ) . '</code></span>';
		}
		echo '</td>';
		$family = isset( $row['capability_family'] ) ? (string) $row['capability_family'] : '';
		if ( '' === $family && '' !== $operation && ! $is_direct_http ) {
			$family = Operations::family_from_operation( $operation );
		}
		$family_labels = Operations::family_labels();
		$family_label  = $family_labels[ $family ] ?? ( Operations::FAMILY_UNKNOWN === $family ? __( 'Unknown', 'handl-ai-connector-access-control' ) : $family );
		echo '<td class="column-operation"><code>' . esc_html( $operation ?: '—' ) . '</code>';
		if ( $is_direct_http && '' !== $host ) {
			echo '<br /><span class="description handl-aicac-shadow-host" style="font-size:11px;"><code>' . esc_html( $host ) . '</code></span>';
		} elseif ( '' !== $family ) {
			echo '<br /><span class="description handl-aicac-family-label">' . esc_html( $family_label ) . '</span>';
		}
		echo '</td>';
		echo '<td class="column-provider"><code>' . esc_html( $provider ?: '—' ) . '</code>';
		if ( $is_direct_http ) {
			echo '<br /><span class="description" style="font-size:11px;">' . esc_html__( 'direct HTTP', 'handl-ai-connector-access-control' ) . '</span>';
		}
		if ( ! empty( $row['pin_matched'] ) ) {
			$pp = isset( $row['pin_provider'] ) ? (string) $row['pin_provider'] : '';
			$pm = isset( $row['pin_model'] ) ? (string) $row['pin_model'] : '';
			echo '<br /><span class="description handl-aicac-pin-matched" style="font-size:11px;">';
			echo esc_html__( 'model route matched', 'handl-ai-connector-access-control' );
			if ( '' !== $pp || '' !== $pm ) {
				echo ' → <code>' . esc_html( $pp . ( '' !== $pp && '' !== $pm ? '/' : '' ) . $pm ) . '</code>';
			}
			echo '</span>';
		}
		if ( ! empty( $row['model_forced'] ) ) {
			$fp = isset( $row['forced_provider'] ) ? (string) $row['forced_provider'] : '';
			$fm = isset( $row['forced_model'] ) ? (string) $row['forced_model'] : '';
			echo '<br /><span class="description handl-aicac-forced-label" style="font-size:11px;">' . esc_html__( 'model routed', 'handl-ai-connector-access-control' );
			if ( '' !== $fp || '' !== $fm ) {
				echo ' → <code>' . esc_html( trim( $fp . '/' . $fm, '/' ) ) . '</code>';
			}
			$src = isset( $row['forced_source'] ) ? (string) $row['forced_source'] : '';
			if ( 'unattributed' === $src ) {
				echo ' <em>' . esc_html__( '(rule for unknown plugins)', 'handl-ai-connector-access-control' ) . '</em>';
			}
			echo '</span>';
		} elseif ( ! empty( $row['model_force_unforced'] ) || ( isset( $row['model_force_skipped'] ) && 'unattributed' === (string) $row['model_force_skipped'] ) ) {
			echo '<br /><span class="description handl-aicac-unforced-label" style="font-size:11px;">' . esc_html__( 'not routed (plugin unknown)', 'handl-ai-connector-access-control' ) . '</span>';
		}
		// Observability honesty: inferred provider/model must not look like builder-set facts.
		if ( $model_inferred && $provider ) {
			echo '<br /><span class="description handl-aicac-inferred-label" style="font-size:11px;">' . esc_html__( 'inferred', 'handl-ai-connector-access-control' ) . '</span>';
		}
		echo '</td>';
		echo '<td class="column-model"><code>' . esc_html( $model ?: '—' ) . '</code>';
		if ( $model_inferred && $model ) {
			echo '<br /><span class="description handl-aicac-inferred-label" style="font-size:11px;">' . esc_html__( 'inferred', 'handl-ai-connector-access-control' ) . '</span>';
		}
		echo '</td>';
		echo '<td class="column-tokens">' . $this->render_token_count( $input_tokens ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<td class="column-tokens">' . $this->render_token_count( $output_tokens, $thought_tokens ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<td class="column-tokens">' . $this->render_est_cost_cell( $input_tokens, $output_tokens, $policy, $provider ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<td>';
		if ( $plugin ) {
			$profile_url = Plugin_Profile::profile_url( $plugin );
			if ( '' !== $profile_url ) {
				echo '<strong><a href="' . esc_url( $profile_url ) . '">' . esc_html( $plugin_label ) . '</a></strong>';
			} else {
				echo '<strong>' . esc_html( $plugin_label ) . '</strong>';
			}
			echo '<br /><code>' . esc_html( $plugin ) . '</code>';
			if ( $file ) {
				echo '<br /><span class="description" style="font-size:11px;">' . esc_html( wp_basename( $file ) ) . '</span>';
			}
			$why = Rule_Notes::from_activity_row( $row );
			if ( '' !== $why ) {
				$trunc = Rule_Notes::truncate_for_display( $why );
				$aria  = sprintf(
					/* translators: %s: full Rule note text */
					__( 'Rule note: %s', 'handl-ai-connector-access-control' ),
					$why
				);
				echo '<br /><span class="description handl-aicac-rule-why" style="font-size:11px;" title="' . esc_attr( $why ) . '" aria-label="' . esc_attr( $aria ) . '">';
				echo esc_html__( 'Rule note:', 'handl-ai-connector-access-control' ) . ' ' . esc_html( $trunc );
				echo '</span>';
			}
		} elseif ( class_exists( Key_Custody::class, false ) && Key_Custody::is_amnesia_log_row( $row ) ) {
			echo '<span class="handl-aicac-muted">—</span>';
		} else {
			echo '<span class="handl-aicac-muted">' . esc_html__( 'unknown', 'handl-ai-connector-access-control' ) . '</span>';
		}
		echo '</td>';
		echo '<td>' . $this->render_prompt_cell( $prompt, $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</td>';
		echo '<td>';
		if ( $user_id > 0 ) {
			$user      = get_userdata( $user_id );
			$edit_link = get_edit_user_link( $user_id );
			if ( $user && is_string( $edit_link ) && '' !== $edit_link ) {
				echo '<a href="' . esc_url( $edit_link ) . '">' . esc_html( $user->display_name ) . '</a>';
			} elseif ( $user ) {
				echo esc_html( $user->display_name );
			} else {
				echo esc_html( sprintf( '#%d', $user_id ) );
			}
			// M4 keeps first user_id on collapse; same "first of N" honesty as path (F6 known limit).
			$user_cluster = $is_direct_http && isset( $row['count'] ) ? (int) $row['count'] : 1;
			if ( $is_direct_http && $user_cluster > 1 ) {
				echo '<br /><span class="description" style="font-size:11px;">';
				echo esc_html(
					sprintf(
						/* translators: %d: total HTTP calls in this cluster */
						_n( 'first of %d', 'first of %d', $user_cluster, 'handl-ai-connector-access-control' ),
						$user_cluster
					)
				);
				echo '</span>';
			}
		} else {
			echo '<span class="handl-aicac-muted">—</span>';
		}
		echo '</td>';
		echo '<td><code>' . esc_html( $uri ?: '—' ) . '</code>';
		// M4 keeps the first path on collapse; label it when the cluster has multiple calls.
		if ( $is_direct_http && '' !== $uri ) {
			$uri_cluster = isset( $row['count'] ) ? (int) $row['count'] : 1;
			if ( $uri_cluster > 1 ) {
				echo '<br /><span class="description" style="font-size:11px;">';
				echo esc_html(
					sprintf(
						/* translators: %d: total HTTP calls in this cluster */
						_n( 'first of %d', 'first of %d', $uri_cluster, 'handl-ai-connector-access-control' ),
						$uri_cluster
					)
				);
				echo '</span>';
			}
		}
		echo '</td>';
		echo '<td class="column-actions handl-aicac-quick-actions">';
		// direct_http is not governed by plugin Allow/Deny rules (AI Client only).
		// Opt-in Direct AI connections block is separate (Rules → Direct AI connections).
		if ( $is_direct_http ) {
			echo '<span class="description handl-aicac-not-governable" style="font-size:11px;">';
			if ( 'deny' === $decision ) {
				echo esc_html__( 'outside AI Client; blocked', 'handl-ai-connector-access-control' );
			} elseif ( 'allow' === $decision && ! empty( $row['shadow_exception'] ) ) {
				echo esc_html__( 'outside AI Client; allowed by exception', 'handl-ai-connector-access-control' );
			} else {
				echo esc_html__( 'outside AI Client; observed, not blocked', 'handl-ai-connector-access-control' );
			}
			echo '</span>';
		} elseif ( $plugin ) {
			$this->render_quick_rule_buttons( $plugin, $log_filters );
			$this->render_graduate_action( $row, $policy, $plugins );
		} else {
			echo '<span class="handl-aicac-muted">—</span>';
		}
		echo '</td>';
		echo '</tr>';
	}

	/**
	 * AICAC-GRADUATE: Create rule from this call (or already-covered status).
	 *
	 * @param array<string,mixed>               $row
	 * @param array<string,mixed>               $policy
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_graduate_action( array $row, array $policy, array $plugins ): void {
		$proposal = Graduate::proposal_from_log_row( $row );
		if ( null === $proposal ) {
			return;
		}

		$coverage = Graduate::coverage_for( $policy, $proposal );
		echo '<div class="handl-aicac-graduate-action" style="margin-top:4px;">';
		if ( null !== $coverage ) {
			echo '<span class="description" style="font-size:11px;">';
			echo esc_html( Graduate::coverage_label( $coverage, $plugins ) );
			echo '</span>';
		} else {
			echo '<a class="button button-small" href="' . esc_url( Graduate::rules_url( $proposal ) ) . '">';
			echo esc_html__( 'Create rule from this call', 'handl-ai-connector-access-control' );
			echo '</a>';
		}
		echo '</div>';
	}

	/**
	 * Plugin-level graduate link (Dashboard / Suggested rules).
	 *
	 * @param array<string,mixed>               $policy
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_graduate_plugin_action( string $plugin_basename, array $policy, array $plugins ): void {
		$proposal = Graduate::proposal_from_plugin( $plugin_basename );
		if ( null === $proposal ) {
			return;
		}

		$coverage = Graduate::coverage_for( $policy, $proposal );
		echo '<div class="handl-aicac-graduate-action" style="margin-top:4px;">';
		if ( null !== $coverage ) {
			echo '<span class="description" style="font-size:11px;">';
			echo esc_html( Graduate::coverage_label( $coverage, $plugins ) );
			echo '</span>';
		} else {
			echo '<a class="button button-small" href="' . esc_url( Graduate::rules_url( $proposal ) ) . '">';
			echo esc_html__( 'Create rule for this plugin', 'handl-ai-connector-access-control' );
			echo '</a>';
		}
		echo '</div>';
	}

	private function render_token_count( ?int $count, ?int $thought_tokens = null ): string {
		if ( null === $count ) {
			return '<span class="handl-aicac-muted">—</span>';
		}

		$html = '<span class="handl-aicac-token-count">' . esc_html( number_format_i18n( $count ) ) . '</span>';

		if ( null !== $thought_tokens && $thought_tokens > 0 ) {
			$html .= '<br /><span class="description" style="font-size:11px;">' . esc_html(
				sprintf(
					/* translators: %s: formatted thought token count */
					__( 'Reasoning: %s', 'handl-ai-connector-access-control' ),
					number_format_i18n( $thought_tokens )
				)
			) . '</span>';
		}

		return $html;
	}

	/**
	 * AICAC-RATES-FEED (#334): signed rate-table version/date under Estimated spend.
	 */
	private function render_rates_feed_status(): void {
		if ( ! class_exists( Rates_Feed::class, false ) ) {
			return;
		}
		if ( class_exists( Threat_Feed::class, false ) && Threat_Feed::is_fetch_disabled() ) {
			echo '<p class="description handl-aicac-rates-feed-status">' . esc_html__( 'Signed cost rate table: feed is off. Estimates use your saved rates or the bundled placeholders.', 'handl-ai-connector-access-control' ) . '</p>';
			return;
		}
		$stored = Rates_Feed::stored_rates();
		if ( '' === $stored['version'] && empty( $stored['providers'] ) ) {
			echo '<p class="description handl-aicac-rates-feed-status">' . esc_html__( 'Signed cost rate table: none stored yet. Estimates use your saved rates or the bundled placeholders.', 'handl-ai-connector-access-control' ) . '</p>';
			return;
		}
		$when = $stored['updated_at'] > 0
			? gmdate( 'Y-m-d H:i', $stored['updated_at'] ) . ' UTC'
			: __( 'unknown time', 'handl-ai-connector-access-control' );
		echo '<p class="description handl-aicac-rates-feed-status">' . esc_html(
			sprintf(
				/* translators: 1: rate table version, 2: UTC timestamp */
				__( 'Signed cost rate table: version %1$s (updated %2$s). Your overrides above still win. Estimates only — not billing.', 'handl-ai-connector-access-control' ),
				'' !== $stored['version'] ? $stored['version'] : __( '(none)', 'handl-ai-connector-access-control' ),
				$when
			)
		) . '</p>';
	}

	/**
	 * Estimated USD cell — observability only; never enforcement.
	 *
	 * @param array<string,mixed> $policy
	 * @param string              $provider Log-row provider id (may be empty).
	 */
	private function render_est_cost_cell( ?int $input_tokens, ?int $output_tokens, array $policy, string $provider = '' ): string {
		if ( null === $input_tokens && null === $output_tokens ) {
			return '<span class="handl-aicac-muted">—</span>';
		}

		$usd = Cost::estimate_usd( $input_tokens, $output_tokens, Cost::rates_from_policy( $policy, $provider ) );
		if ( null === $usd ) {
			return '<span class="handl-aicac-muted">—</span>';
		}

		$using_defaults = Cost::using_default_rates( $policy );
		$title          = $using_defaults
			? __( 'Estimate based on tokens and built-in placeholder rates. Not a bill. Set your own rates under Estimated spend rates.', 'handl-ai-connector-access-control' )
			: __( 'Estimate based on tokens and your saved rates. Not a bill.', 'handl-ai-connector-access-control' );
		$label          = $using_defaults
			? __( 'estimate using default rates', 'handl-ai-connector-access-control' )
			: __( 'estimate using custom rates', 'handl-ai-connector-access-control' );

		return '<span class="handl-aicac-est-cost" title="' . esc_attr( $title ) . '">'
			. esc_html( Cost::format_usd( $usd ) )
			. '<br /><span class="description" style="font-size:11px;">' . esc_html( $label ) . '</span>'
			. '</span>';
	}

	/**
	 * AICAC-HOURS: quiet hours / maintenance windows on Activity settings (not Rules).
	 *
	 * @param array<string,mixed> $policy
	 */
	private function render_quiet_hours_settings_rows( array $policy ): void {
		$windows = Quiet_Hours::sanitize_windows( $policy['quiet_hours'] ?? array() );
		$labels  = Quiet_Hours::day_labels();
		$tz      = Quiet_Hours::timezone();
		$tz_name = $tz->getName();

		echo '<tr>';
		echo '<th scope="row">' . esc_html__( 'Quiet hours', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<td>';
		echo '<p class="description" style="max-width:46em;margin-top:0;">' . esc_html__( 'Set up to three weekly schedules. Each schedule can block AI Client calls or record them in Activity without adding a block. Times use this site’s timezone. Emergency stop takes priority, and your normal access rules still apply.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: timezone name, e.g. America/Chicago */
				__( 'Site timezone: %s', 'handl-ai-connector-access-control' ),
				$tz_name
			)
		) . '</p>';

		for ( $i = 0; $i < Quiet_Hours::MAX_WINDOWS; $i++ ) {
			$win   = $windows[ $i ] ?? array(
				'id'    => '',
				'name'  => '',
				'days'  => array(),
				'start' => '',
				'end'   => '',
				'mode'  => Quiet_Hours::MODE_DENY,
			);
			$name  = (string) ( $win['name'] ?? '' );
			$start = (string) ( $win['start'] ?? '' );
			$end   = (string) ( $win['end'] ?? '' );
			$mode  = Quiet_Hours::sanitize_mode( $win['mode'] ?? Quiet_Hours::MODE_DENY );
			$days  = Quiet_Hours::sanitize_days( $win['days'] ?? array() );
			$id    = (string) ( $win['id'] ?? '' );

			echo '<fieldset style="margin:0 0 1em;padding:10px 12px;border:1px solid #c3c4c7;max-width:46em;">';
			echo '<legend>' . esc_html(
				sprintf(
					/* translators: %d: window slot number starting at 1 */
					__( 'Window %d', 'handl-ai-connector-access-control' ),
					$i + 1
				)
			) . '</legend>';
			if ( '' !== $id ) {
				echo '<input type="hidden" name="handl_aicac_qh[' . (int) $i . '][id]" value="' . esc_attr( $id ) . '" />';
			}
			echo '<p style="margin:0 0 8px;"><label for="handl-aicac-qh-name-' . (int) $i . '">' . esc_html__( 'Name', 'handl-ai-connector-access-control' ) . '</label><br />';
			echo '<input type="text" class="regular-text" id="handl-aicac-qh-name-' . (int) $i . '" name="handl_aicac_qh[' . (int) $i . '][name]" value="' . esc_attr( $name ) . '" placeholder="' . esc_attr__( 'e.g. Overnight', 'handl-ai-connector-access-control' ) . '" /></p>';

			echo '<p style="margin:0 0 8px;"><span class="description">' . esc_html__( 'Days', 'handl-ai-connector-access-control' ) . '</span><br />';
			foreach ( $labels as $dow => $lab ) {
				$checked = in_array( (int) $dow, $days, true );
				echo '<label style="margin-right:10px;"><input type="checkbox" name="handl_aicac_qh[' . (int) $i . '][days][]" value="' . (int) $dow . '" ' . checked( $checked, true, false ) . ' /> ' . esc_html( $lab ) . '</label>';
			}
			echo '</p>';

			echo '<p style="margin:0 0 8px;">';
			echo '<label for="handl-aicac-qh-start-' . (int) $i . '">' . esc_html__( 'Start', 'handl-ai-connector-access-control' ) . '</label> ';
			echo '<input type="time" id="handl-aicac-qh-start-' . (int) $i . '" name="handl_aicac_qh[' . (int) $i . '][start]" value="' . esc_attr( $start ) . '" /> ';
			echo '<label for="handl-aicac-qh-end-' . (int) $i . '" style="margin-left:12px;">' . esc_html__( 'End', 'handl-ai-connector-access-control' ) . '</label> ';
			echo '<input type="time" id="handl-aicac-qh-end-' . (int) $i . '" name="handl_aicac_qh[' . (int) $i . '][end]" value="' . esc_attr( $end ) . '" />';
			echo ' <span class="description">' . esc_html__( 'Choose the day when the window starts. If the end time is earlier than the start time, the window continues into the next morning. Matching start and end times makes it active all day.', 'handl-ai-connector-access-control' ) . '</span>';
			echo '</p>';

			echo '<p style="margin:0;">';
			echo '<label for="handl-aicac-qh-mode-' . (int) $i . '">' . esc_html__( 'During this window', 'handl-ai-connector-access-control' ) . '</label><br />';
			echo '<select id="handl-aicac-qh-mode-' . (int) $i . '" name="handl_aicac_qh[' . (int) $i . '][mode]">';
			printf(
				'<option value="deny"%s>%s</option>',
				selected( $mode, Quiet_Hours::MODE_DENY, false ),
				esc_html__( 'Block all AI Client calls', 'handl-ai-connector-access-control' )
			);
			printf(
				'<option value="observe"%s>%s</option>',
				selected( $mode, Quiet_Hours::MODE_OBSERVE, false ),
				esc_html__( 'Log activity without adding a block', 'handl-ai-connector-access-control' )
			);
			echo '</select>';
			echo '</p>';
			echo '<p class="description" style="margin:8px 0 0;">' . esc_html__( 'Enter a name, at least one day, a start time, and an end time to save this window. Clear the name to remove it.', 'handl-ai-connector-access-control' ) . '</p>';
			echo '</fieldset>';
		}

		echo '</td>';
		echo '</tr>';
	}

	/**
	 * @param array<string,mixed> $policy
	 */
	private function apply_quiet_hours_settings_from_post( array &$policy ): void {
		$this->require_admin_mutation( 'handl_aicac_save_policy' );

		$posted = filter_input( INPUT_POST, 'handl_aicac_qh', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		if ( ! is_array( $posted ) ) {
			// Activity save always posts the quiet-hours fields; missing array = clear.
			$policy['quiet_hours'] = array();
			return;
		}
		$policy['quiet_hours'] = Quiet_Hours::sanitize_windows( $posted );
	}

	/**
	 * AICAC-RESIDENCY (#229): approved region set on Protections (own option).
	 *
	 * @param array<string,mixed> $policy Unused; hook signature matches do_action.
	 */
	public function render_residency_settings_rows( $policy = array() ): void {
		unset( $policy );
		$settings = Residency::get();
		$region   = $settings['region'];
		$strict   = ! empty( $settings['strict_unknown'] );
		$map_text = Residency::format_map_text( $settings['map'] );

		echo '<tr>';
		echo '<th scope="row"><label for="handl-aicac-residency-region">' . esc_html__( 'Provider region filter', 'handl-ai-connector-access-control' ) . '</label></th>';
		echo '<td>';
		echo '<p class="description" style="max-width:46em;margin-top:0;">' . esc_html__( 'Checks AI Client calls against a saved provider region list. This does not verify where data is processed or stored.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<select name="handl_aicac_residency_region" id="handl-aicac-residency-region">';
		$this->render_option( Residency::REGION_NONE, $region, __( 'No restriction', 'handl-ai-connector-access-control' ) );
		$this->render_option( Residency::REGION_EU, $region, __( 'Listed for the European Union', 'handl-ai-connector-access-control' ) );
		$this->render_option( Residency::REGION_US, $region, __( 'Listed for the United States', 'handl-ai-connector-access-control' ) );
		echo '</select>';
		echo '<p style="margin:10px 0 0;">';
		echo '<label><input type="checkbox" name="handl_aicac_residency_strict_unknown" value="1" ' . checked( $strict, true, false ) . ' /> ';
		echo esc_html__( 'Block providers with no listed region', 'handl-ai-connector-access-control' ) . '</label>';
		echo '</p>';
		echo '<p class="description">' . esc_html__( 'Applies when a region is selected. Unchecked: this filter lets providers with no listed region through and marks them in Activity. Checked: this filter blocks them.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<p style="margin:12px 0 4px;"><label for="handl-aicac-residency-map"><strong>' . esc_html__( 'Provider region overrides', 'handl-ai-connector-access-control' ) . '</strong></label></p>';
		echo '<textarea name="handl_aicac_residency_map" id="handl-aicac-residency-map" rows="6" cols="40" class="large-text code" placeholder="openai=us&#10;mistral=eu">';
		echo esc_textarea( $map_text );
		echo '</textarea>';
		echo '<p class="description">' . esc_html__( 'Optional overrides. One provider per line, for example openai=us or mistral=eu,us. Leave the region empty to remove a built-in provider from the list. Developers can also use the handl_aicac_residency_provider_map filter.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '</td>';
		echo '</tr>';
	}

	/**
	 * Human label for denial_reason codes (loud denials — admin blames this plugin).
	 */
	private function format_denial_reason_label( string $reason ): string {
		$map = array(
			'kill_switch'         => __( 'Blocked by HandL: emergency stop', 'handl-ai-connector-access-control' ),
			'update_in_progress'  => __( 'Blocked by HandL: WordPress update in progress', 'handl-ai-connector-access-control' ),
			'quiet_hours'         => __( 'Blocked by HandL: scheduled quiet hours', 'handl-ai-connector-access-control' ),
			'role'                => __( 'Blocked by HandL: role not allowed', 'handl-ai-connector-access-control' ),
			'plugin'              => __( 'Blocked by HandL: plugin rule', 'handl-ai-connector-access-control' ),
			'budget'              => __( 'Blocked by HandL: estimated budget reached', 'handl-ai-connector-access-control' ),
			'capability_family'   => __( 'Blocked by HandL: AI type rule', 'handl-ai-connector-access-control' ),
			'unknown_operation'   => __( 'Blocked by HandL: unknown operation rule', 'handl-ai-connector-access-control' ),
			'tool_armed'          => __( 'Blocked by HandL: prompt offered a blocked tool', 'handl-ai-connector-access-control' ),
			// Legacy reason code from pre-rename log rows.
			'ability_armed'       => __( 'Blocked by HandL: prompt offered a blocked tool', 'handl-ai-connector-access-control' ),
			'residency'           => __( 'Blocked by HandL: provider region filter', 'handl-ai-connector-access-control' ),
			'rate_cap'            => __( 'Blocked by HandL: call cap reached', 'handl-ai-connector-access-control' ),
		);
		return $map[ $reason ] ?? sprintf(
			/* translators: %s: internal denial reason code */
			__( 'Blocked by HandL: %s', 'handl-ai-connector-access-control' ),
			$reason
		);
	}

	private function render_decision_badge( string $decision ): string {
		if ( 'allow' === $decision ) {
			return '<span class="handl-aicac-badge handl-aicac-badge--allow">' . esc_html__( 'allow', 'handl-ai-connector-access-control' ) . '</span>';
		}
		if ( 'deny' === $decision ) {
			return '<span class="handl-aicac-badge handl-aicac-badge--deny">' . esc_html__( 'deny', 'handl-ai-connector-access-control' ) . '</span>';
		}
		if ( 'observe' === $decision ) {
			return '<span class="handl-aicac-badge handl-aicac-badge--observe">' . esc_html__( 'observe', 'handl-ai-connector-access-control' ) . '</span>';
		}
		if ( 'rate_warn' === $decision ) {
			return '<span class="handl-aicac-badge handl-aicac-badge--observe">' . esc_html__( 'call-cap warning', 'handl-ai-connector-access-control' ) . '</span>';
		}
		if ( 'drift_alert' === $decision ) {
			return '<span class="handl-aicac-badge handl-aicac-badge--observe">' . esc_html__( 'provider or model change', 'handl-ai-connector-access-control' ) . '</span>';
		}
		return '<span class="handl-aicac-muted">' . esc_html( $decision ?: '—' ) . '</span>';
	}

	/**
	 * @param array<string,mixed> $row
	 */
	private function render_prompt_cell( string $prompt, array $row ): string {
		if ( '' === $prompt ) {
			return '<span class="handl-aicac-muted">—</span>';
		}

		$config_note = '';
		if ( ! empty( $row['config'] ) && is_array( $row['config'] ) ) {
			$parts = array();
			foreach ( $row['config'] as $key => $value ) {
				if ( 'systemInstruction' === $key ) {
					continue;
				}
				$parts[] = $key . '=' . ( is_scalar( $value ) ? (string) $value : wp_json_encode( $value ) );
			}
			if ( ! empty( $parts ) ) {
				$config_note = '<p class="description" style="margin:4px 0 0;font-size:11px;">' . esc_html( implode( ', ', $parts ) ) . '</p>';
			}
		}

		$html  = '<details class="handl-aicac-prompt-details">';
		$html .= '<summary>' . esc_html__( 'View preview', 'handl-ai-connector-access-control' ) . '</summary>';
		$html .= '<pre>' . esc_html( $prompt ) . '</pre>';
		$html .= $config_note;
		$html .= '</details>';

		return $html;
	}

	/**
	 * Starter policy packs (AICAC-TEMPLATES / #173).
	 *
	 * @param array<string,mixed> $policy
	 */
	private function render_policy_packs_section( array $policy, bool $show_preview, bool $need_backup = false ): void {
		echo '<div id="handl-aicac-packs" class="handl-aicac-packs" style="margin:0 0 1.5em;">';
		echo '<h2>' . esc_html__( 'Starter policy packs', 'handl-ai-connector-access-control' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Choose Strict, Balanced, or Observe-first. Preview every change, then download a JSON backup before applying the pack. Existing per-plugin rules stay in place when they conflict with a pack.', 'handl-ai-connector-access-control' ) . '</p>';

		$defs = Policy_Packs::definitions();
		echo '<div class="handl-aicac-pack-cards" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(14em,1fr));gap:12px;max-width:56em;">';
		foreach ( $defs as $def ) {
			$id     = (string) $def['id'];
			$active = Policy_Packs::is_active( $id, $policy );
			echo '<div class="handl-aicac-pack-card" style="border:1px solid #c3c4c7;padding:12px;background:#fff;">';
			echo '<p style="margin:0 0 6px;"><strong>' . esc_html( (string) $def['label'] ) . '</strong>';
			if ( $active ) {
				echo ' <span class="description">(' . esc_html__( 'Active', 'handl-ai-connector-access-control' ) . ')</span>';
			}
			echo '</p>';
			echo '<p class="description" style="margin:0 0 10px;">' . esc_html( (string) $def['description'] ) . '</p>';
			echo '<form method="post" style="margin:0;">';
			wp_nonce_field( 'handl_aicac_pack_preview', 'handl_aicac_nonce' );
			echo '<input type="hidden" name="handl_aicac_action" value="pack_preview" />';
			echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
			echo '<input type="hidden" name="handl_aicac_pack_id" value="' . esc_attr( $id ) . '" />';
			submit_button(
				$active ? __( 'Review (already active)', 'handl-ai-connector-access-control' ) : __( 'Preview changes', 'handl-ai-connector-access-control' ),
				'secondary',
				'submit',
				false
			);
			echo '</form>';
			echo '</div>';
		}
		echo '</div>';

		if ( ! $show_preview ) {
			echo '</div>';
			return;
		}

		$user_id = get_current_user_id();
		$pending = get_transient( Policy_Packs::preview_transient_key( $user_id ) );
		if ( ! is_array( $pending ) || empty( $pending['pack_id'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Pack preview expired or was not found. Choose a pack again.', 'handl-ai-connector-access-control' ) . '</p></div>';
			echo '</div>';
			return;
		}

		$pack_id = sanitize_key( (string) $pending['pack_id'] );
		$def     = Policy_Packs::get( $pack_id );
		$preview = Policy_Packs::preview( $pack_id, $policy );
		$backup_ok = ! empty( $pending['backup_downloaded'] );

		echo '<div class="handl-aicac-pack-preview" style="border:1px solid #c3c4c7;padding:12px 16px;background:#fff;max-width:52em;margin-top:1em;">';
		echo '<h3 class="handl-aicac-autofocus" tabindex="-1">' . esc_html__( 'Starter pack preview', 'handl-ai-connector-access-control' ) . '</h3>';
		if ( is_array( $def ) ) {
			echo '<p><strong>' . esc_html( (string) $def['label'] ) . '</strong> — ' . esc_html( (string) $def['description'] ) . '</p>';
		}

		if ( ! empty( $preview['active'] ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'That starter pack is already active. Applying it again will not change any settings.', 'handl-ai-connector-access-control' ) . '</p></div>';
			echo '<form method="post">';
			wp_nonce_field( 'handl_aicac_pack_apply_confirm', 'handl_aicac_nonce' );
			echo '<input type="hidden" name="handl_aicac_action" value="pack_apply_confirm" />';
			echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
			submit_button( __( 'Dismiss', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false );
			echo '</form>';
			echo '</div></div>';
			return;
		}

		if ( empty( $preview['ok'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Could not build a preview for that pack.', 'handl-ai-connector-access-control' ) . '</p></div>';
			echo '</div></div>';
			return;
		}

		$rows = isset( $preview['rows'] ) && is_array( $preview['rows'] ) ? $preview['rows'] : array();
		$this->render_confirm_diff_table(
			$rows,
			__( 'After applying', 'handl-ai-connector-access-control' ),
			__( 'No settings would change.', 'handl-ai-connector-access-control' )
		);

		$conflicts = isset( $preview['conflicts'] ) && is_array( $preview['conflicts'] ) ? $preview['conflicts'] : array();
		if ( ! empty( $conflicts ) ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Your existing rules stay in place where they conflict.', 'handl-ai-connector-access-control' ) . '</strong></p><ul style="margin:0.5em 0 0 1.25em;">';
			foreach ( $conflicts as $conflict ) {
				if ( ! is_array( $conflict ) ) {
					continue;
				}
				echo '<li>' . esc_html(
					sprintf(
						/* translators: 1: rule key, 2: current value, 3: pack value */
						__( '%1$s: keeping %2$s. This pack would use %3$s.', 'handl-ai-connector-access-control' ),
						(string) ( $conflict['key'] ?? '' ),
						(string) ( $conflict['current'] ?? '' ),
						(string) ( $conflict['pack'] ?? '' )
					)
				) . '</li>';
			}
			echo '</ul></div>';
		}

		if ( $need_backup && ! $backup_ok ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Download a JSON backup of your current rules before applying this pack.', 'handl-ai-connector-access-control' ) . '</p></div>';
		} elseif ( $backup_ok ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Backup downloaded. You can apply this pack.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}

		echo '<form method="post" style="display:inline-block;margin:0 8px 8px 0;">';
		wp_nonce_field( 'handl_aicac_pack_export_backup', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="pack_export_backup" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
		submit_button( __( 'Download backup (JSON)', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false );
		echo '</form>';

		$pack_target  = Policy_Packs::build_target( $pack_id, $policy );
		$plugins      = function_exists( 'get_plugins' ) ? get_plugins() : array();
		$plugins      = is_array( $plugins ) ? $plugins : array();
		$check_report = is_array( $pack_target ) ? Policy_Checks::evaluate_all( $pack_target ) : array( 'failures' => array() );
		$this->render_policy_checks_failure_block( $check_report['failures'], $plugins );

		echo '<form method="post" style="display:inline-block;margin:0 0 8px;">';
		wp_nonce_field( 'handl_aicac_pack_apply_confirm', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="pack_apply_confirm" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
		if ( ! empty( $check_report['failures'] ) ) {
			echo '<p><label><input type="checkbox" name="handl_aicac_checks_override" value="1" /> ';
			echo esc_html__( 'Save anyway, even though policy checks will fail', 'handl-ai-connector-access-control' );
			echo '</label></p>';
		}
		submit_button(
			$backup_ok ? __( 'Apply starter pack', 'handl-ai-connector-access-control' ) : __( 'Apply after backup', 'handl-ai-connector-access-control' ),
			'primary',
			'submit',
			false
		);
		echo '</form>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * One-click policy presets (AICAC-PRESET / #106).
	 *
	 * @param array<string,mixed> $policy
	 */
	private function render_presets_section( array $policy, bool $show_preview ): void {
		echo '<div id="handl-aicac-presets" class="handl-aicac-presets" style="margin:0 0 1.5em;">';
		echo '<h2>' . esc_html__( 'Policy presets', 'handl-ai-connector-access-control' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Start from a curated template. You will see every setting that would change before anything is saved. Your custom plugin rules are not cleared unless a preset says it will change them.', 'handl-ai-connector-access-control' ) . '</p>';

		$defs = Presets::definitions();
		echo '<div class="handl-aicac-preset-cards" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(14em,1fr));gap:12px;max-width:56em;">';
		foreach ( $defs as $def ) {
			$id    = (string) $def['id'];
			$active = Presets::is_active( $id, $policy );
			echo '<div class="handl-aicac-preset-card" style="border:1px solid #c3c4c7;padding:12px;background:#fff;">';
			echo '<p style="margin:0 0 6px;"><strong>' . esc_html( (string) $def['label'] ) . '</strong>';
			if ( $active ) {
				echo ' <span class="description">(' . esc_html__( 'Active', 'handl-ai-connector-access-control' ) . ')</span>';
			}
			echo '</p>';
			echo '<p class="description" style="margin:0 0 10px;">' . esc_html( (string) $def['description'] ) . '</p>';
			echo '<form method="post" style="margin:0;">';
			wp_nonce_field( 'handl_aicac_preset_preview', 'handl_aicac_nonce' );
			echo '<input type="hidden" name="handl_aicac_action" value="preset_preview" />';
			echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
			echo '<input type="hidden" name="handl_aicac_preset_id" value="' . esc_attr( $id ) . '" />';
			submit_button(
				$active ? __( 'Review (already active)', 'handl-ai-connector-access-control' ) : __( 'Preview changes', 'handl-ai-connector-access-control' ),
				'secondary',
				'submit',
				false
			);
			echo '</form>';
			echo '</div>';
		}
		echo '</div>';

		if ( ! $show_preview ) {
			echo '</div>';
			return;
		}

		$user_id = get_current_user_id();
		$pending = get_transient( Presets::preview_transient_key( $user_id ) );
		if ( ! is_array( $pending ) || empty( $pending['preset_id'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Preset preview expired or was not found. Choose a preset again.', 'handl-ai-connector-access-control' ) . '</p></div>';
			echo '</div>';
			return;
		}

		$preset_id = sanitize_key( (string) $pending['preset_id'] );
		$def       = Presets::get( $preset_id );
		$diff      = Presets::diff( $preset_id, $policy );

		echo '<div class="handl-aicac-preset-preview" style="border:1px solid #c3c4c7;padding:12px 16px;background:#fff;max-width:52em;margin-top:1em;">';
		echo '<h3 class="handl-aicac-autofocus" tabindex="-1">' . esc_html__( 'Preset preview', 'handl-ai-connector-access-control' ) . '</h3>';
		if ( is_array( $def ) ) {
			echo '<p><strong>' . esc_html( (string) $def['label'] ) . '</strong> — ' . esc_html( (string) $def['description'] ) . '</p>';
		}

		if ( ! empty( $diff['active'] ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'That preset is already active. Applying it again will not change any settings.', 'handl-ai-connector-access-control' ) . '</p></div>';
			echo '<form method="post">';
			wp_nonce_field( 'handl_aicac_preset_apply_confirm', 'handl_aicac_nonce' );
			echo '<input type="hidden" name="handl_aicac_action" value="preset_apply_confirm" />';
			echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
			submit_button( __( 'Dismiss', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false );
			echo '</form>';
			echo '</div></div>';
			return;
		}

		if ( empty( $diff['ok'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Could not build a preview for that preset.', 'handl-ai-connector-access-control' ) . '</p></div>';
			echo '</div></div>';
			return;
		}

		if ( ! empty( $diff['overwrites'] ) ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'This preset will overwrite custom rules.', 'handl-ai-connector-access-control' ) . '</strong> ';
			echo esc_html__( 'Rows marked overwrite replace existing plugin or AI-type rules.', 'handl-ai-connector-access-control' );
			echo '</p></div>';
		}

		$rows = isset( $diff['rows'] ) && is_array( $diff['rows'] ) ? $diff['rows'] : array();
		if ( empty( $rows ) ) {
			echo '<p class="description">' . esc_html__( 'No settings would change.', 'handl-ai-connector-access-control' ) . '</p>';
		} else {
			echo '<table class="widefat striped" style="margin:0.5em 0 1em;">';
			echo '<thead><tr>';
			echo '<th scope="col">' . esc_html__( 'Setting', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Current', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'New', 'handl-ai-connector-access-control' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				echo '<tr>';
				echo '<td>' . esc_html( (string) ( $row['label'] ?? '' ) );
				if ( ! empty( $row['overwrite'] ) ) {
					echo ' <span class="description">(' . esc_html__( 'overwrite', 'handl-ai-connector-access-control' ) . ')</span>';
				}
				echo '</td>';
				echo '<td>' . esc_html( (string) ( $row['current'] ?? '' ) ) . '</td>';
				echo '<td>' . esc_html( (string) ( $row['new'] ?? '' ) ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}

		$preset_target = Presets::build_target( $preset_id, $policy );
		$check_report  = is_array( $preset_target ) ? Policy_Checks::evaluate_all( $preset_target ) : array( 'failures' => array() );
		$this->render_policy_checks_failure_block( $check_report['failures'], $plugins );

		echo '<form method="post">';
		wp_nonce_field( 'handl_aicac_preset_apply_confirm', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="preset_apply_confirm" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
		if ( ! empty( $check_report['failures'] ) ) {
			echo '<p><label><input type="checkbox" name="handl_aicac_checks_override" value="1" /> ';
			echo esc_html__( 'Save anyway, even though policy checks will fail', 'handl-ai-connector-access-control' );
			echo '</label></p>';
		}
		echo '<p style="margin-top:12px;max-width:36em;">';
		echo '<label for="handl-aicac-preset-note"><strong>' . esc_html__( 'Rule note (optional)', 'handl-ai-connector-access-control' ) . '</strong></label><br />';
		echo '<textarea class="large-text" rows="2" id="handl-aicac-preset-note" name="handl_aicac_preset_note" maxlength="' . esc_attr( (string) Rule_Notes::MAX_LENGTH ) . '" placeholder="' . esc_attr__( 'Why are you applying this preset?', 'handl-ai-connector-access-control' ) . '"></textarea>';
		echo '<span class="description">' . esc_html__( 'Saved as the Rule note for each plugin rule changed by this preset.', 'handl-ai-connector-access-control' ) . '</span>';
		echo '</p>';
		submit_button( __( 'Apply preset', 'handl-ai-connector-access-control' ), 'primary', 'submit', false );
		echo '</form>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Rules-tab export / import / compare (AICAC-102 + AICAC-DIFF / #146).
	 *
	 * @param array<string,mixed> $policy
	 */
	private function render_rules_transfer_section( array $policy, bool $show_preview, bool $show_compare = false ): void {
		echo '<hr />';
		echo '<h2>' . esc_html__( 'Export or import rules', 'handl-ai-connector-access-control' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Download your current rules as a JSON file, or upload a previous export. Importing replaces all current access-control settings. The activity log is not included.', 'handl-ai-connector-access-control' ) . '</p>';

		echo '<form method="post" style="margin-bottom:1em;">';
		wp_nonce_field( 'handl_aicac_export_rules', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="export_rules" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
		submit_button( __( 'Download rules (JSON)', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false );
		echo '</form>';

		$this->render_policy_backup_section( $policy );

		echo '<form method="post" enctype="multipart/form-data" style="margin-bottom:1em;">';
		wp_nonce_field( 'handl_aicac_import_rules', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="import_rules_preview" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
		echo '<p>';
		echo '<label for="handl-aicac-import-file"><strong>' . esc_html__( 'Import rules (JSON)', 'handl-ai-connector-access-control' ) . '</strong></label><br />';
		echo '<input type="file" id="handl-aicac-import-file" name="handl_aicac_import_file" accept="application/json,.json" required />';
		echo '</p>';
		echo '<p class="description">' . esc_html__( 'Choose a JSON file up to 1 MB. You can preview added, changed, and removed rules before anything changes.', 'handl-ai-connector-access-control' ) . '</p>';
		submit_button( __( 'Upload and preview', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false );
		echo '</form>';

		echo '<form method="post" enctype="multipart/form-data" style="margin-bottom:1em;">';
		wp_nonce_field( 'handl_aicac_compare_rules', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="compare_rules_preview" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
		echo '<p>';
		echo '<label for="handl-aicac-compare-file"><strong>' . esc_html__( 'Compare with current', 'handl-ai-connector-access-control' ) . '</strong></label><br />';
		echo '<input type="file" id="handl-aicac-compare-file" name="handl_aicac_compare_file" accept="application/json,.json" required />';
		echo '</p>';
		echo '<p class="description">' . esc_html__( 'Upload a previous export to see what differs from your current rules. Nothing is changed. Use Import if you want to replace them.', 'handl-ai-connector-access-control' ) . '</p>';
		submit_button( __( 'Compare', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false );
		echo '</form>';

		$latest = Policy_Backup::get_latest();
		if ( null !== $latest ) {
			echo '<form method="post" style="margin-bottom:1em;">';
			wp_nonce_field( 'handl_aicac_compare_latest_backup', 'handl_aicac_nonce' );
			echo '<input type="hidden" name="handl_aicac_action" value="compare_latest_backup" />';
			echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
			submit_button( __( 'Compare with latest weekly backup', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false );
			echo '</form>';
		}

		if ( $show_compare ) {
			$this->render_compare_preview( $policy );
		}

		if ( ! $show_preview ) {
			return;
		}

		$user_id = get_current_user_id();
		$pending = get_transient( Policy_Transfer::preview_transient_key( $user_id ) );
		if ( ! is_array( $pending ) || ! isset( $pending['policy'] ) || ! is_array( $pending['policy'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Import preview expired or was not found. Upload the file again.', 'handl-ai-connector-access-control' ) . '</p></div>';
			return;
		}

		$incoming = $pending['policy'];
		$ignored  = isset( $pending['ignored'] ) && is_array( $pending['ignored'] ) ? $pending['ignored'] : array();
		$diff     = Policy_Transfer::diff_policies( $policy, $incoming );
		$lines    = Policy_Transfer::format_diff_lines( $diff );

		echo '<div class="handl-aicac-import-preview" style="border:1px solid #c3c4c7;padding:12px 16px;background:#fff;max-width:52em;">';
		echo '<h3 class="handl-aicac-autofocus" tabindex="-1">' . esc_html__( 'Import preview', 'handl-ai-connector-access-control' ) . '</h3>';
		echo '<p><strong>' . esc_html__( 'Mode: replace all rules', 'handl-ai-connector-access-control' ) . '</strong> — ';
		echo esc_html__( 'Confirming this import replaces all current rules with the uploaded settings. The same safety checks used when saving Rules will run first.', 'handl-ai-connector-access-control' );
		echo '</p>';

		if ( ! empty( $ignored ) ) {
			echo '<div class="notice notice-warning inline"><p>';
			echo esc_html__( 'These fields from a newer export will be ignored:', 'handl-ai-connector-access-control' );
			echo ' <code>' . esc_html( implode( ', ', array_map( 'strval', $ignored ) ) ) . '</code>';
			echo '</p></div>';
		}

		echo '<ul style="margin-left:1.2em;list-style:disc;">';
		foreach ( $lines as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul>';

		$empty_ruleset = empty( $incoming['plugins'] )
			&& empty( $incoming['operations'] )
			&& empty( $incoming['denied_tools'] )
			&& empty( $incoming['denied_abilities'] )
			&& empty( $incoming['model_force_plugins'] )
			&& empty( $incoming['kill_switch'] );
		if ( $empty_ruleset ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'This file contains no saved plugin rules, AI type settings, blocked tools, model routes, or Emergency stop settings. Importing it is a valid way to reset these settings.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}

		$import_target = Policy_Transfer::policy_for_save( $incoming );
		$check_report  = Policy_Checks::evaluate_all( $import_target );
		$this->render_policy_checks_failure_block( $check_report['failures'], function_exists( 'get_plugins' ) ? get_plugins() : array() );

		echo '<form method="post">';
		wp_nonce_field( 'handl_aicac_import_rules_confirm', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="import_rules_confirm" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
		if ( ! empty( $check_report['failures'] ) ) {
			echo '<p><label><input type="checkbox" name="handl_aicac_checks_override" value="1" /> ';
			echo esc_html__( 'Save anyway, even though policy checks will fail', 'handl-ai-connector-access-control' );
			echo '</label></p>';
		}
		submit_button( __( 'Confirm and replace rules', 'handl-ai-connector-access-control' ), 'primary', 'submit', false );
		echo '</form>';
		echo '</div>';
	}

	/**
	 * Read-only compare preview (AICAC-DIFF). Reuses restore confirm-diff table.
	 *
	 * @param array<string,mixed> $policy
	 */
	private function render_compare_preview( array $policy ): void {
		$user_id = get_current_user_id();
		$pending = get_transient( Policy_Transfer::compare_transient_key( $user_id ) );
		if ( ! is_array( $pending ) || ! isset( $pending['policy'] ) || ! is_array( $pending['policy'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Compare preview expired or was not found. Upload the file again.', 'handl-ai-connector-access-control' ) . '</p></div>';
			return;
		}

		$incoming = $pending['policy'];
		$ignored  = isset( $pending['ignored'] ) && is_array( $pending['ignored'] ) ? $pending['ignored'] : array();
		$compare  = Policy_Transfer::compare_diff( $policy, $incoming, $ignored );
		$rows     = $compare['rows'];
		$not_comp = $compare['not_comparable'];

		echo '<div class="handl-aicac-compare-preview" style="border:1px solid #c3c4c7;padding:12px 16px;background:#fff;max-width:52em;margin-bottom:1em;">';
		echo '<h3 class="handl-aicac-autofocus" tabindex="-1">' . esc_html__( 'Compare with uploaded backup', 'handl-ai-connector-access-control' ) . '</h3>';
		echo '<p>' . esc_html__( 'This comparison does not change your rules. Use Import if you want to replace them with the uploaded file.', 'handl-ai-connector-access-control' ) . '</p>';

		if ( ! empty( $not_comp ) ) {
			echo '<div class="notice notice-info inline"><p>';
			echo esc_html__( 'These settings could not be compared because this version of HandL does not recognize them:', 'handl-ai-connector-access-control' );
			echo ' <code>' . esc_html( implode( ', ', array_map( 'strval', $not_comp ) ) ) . '</code>';
			echo '</p></div>';
		}

		$this->render_confirm_diff_table(
			$rows,
			__( 'In backup', 'handl-ai-connector-access-control' ),
			__( 'Current rules match this backup for the settings this plugin can compare.', 'handl-ai-connector-access-control' )
		);
		echo '</div>';
	}

	/**
	 * AICAC-SCHED-EXPORT (#179): weekly email backup of rules JSON.
	 *
	 * @param array<string,mixed> $policy
	 */
	private function render_policy_backup_section( array $policy ): void {
		$enabled = ! empty( $policy['policy_backup_email_enabled'] );
		$latest  = Policy_Backup::get_latest();

		echo '<div class="handl-aicac-policy-backup" style="margin:0 0 1.5em;max-width:52em;">';
		echo '<h3>' . esc_html__( 'Weekly rules backup email', 'handl-ai-connector-access-control' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Off by default. When enabled, HandL emails a JSON rules backup once a week to the blocked-call alert address. If none is set, it uses the site admin email. Only the latest backup is stored on this site for downloading or comparing.', 'handl-ai-connector-access-control' ) . '</p>';

		echo '<form method="post" style="margin-bottom:0.75em;">';
		wp_nonce_field( 'handl_aicac_policy_backup_save', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="policy_backup_save" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
		echo '<label><input type="checkbox" name="handl_aicac_policy_backup_email_enabled" value="1" ' . checked( $enabled, true, false ) . ' /> ';
		echo esc_html__( 'Email a weekly rules backup (JSON)', 'handl-ai-connector-access-control' ) . '</label>';
		echo ' ';
		submit_button( __( 'Save backup setting', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false );
		echo '</form>';

		if ( null !== $latest ) {
			$when = function_exists( 'wp_date' )
				? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $latest['ts'] )
				: gmdate( 'Y-m-d H:i', (int) $latest['ts'] );
			echo '<p><strong>' . esc_html__( 'Latest backup on this site:', 'handl-ai-connector-access-control' ) . '</strong> ';
			echo esc_html( $when );
			echo '</p>';
			echo '<form method="post" style="display:inline-block;margin:0 8px 0 0;">';
			wp_nonce_field( 'handl_aicac_download_latest_backup', 'handl_aicac_nonce' );
			echo '<input type="hidden" name="handl_aicac_action" value="download_latest_backup" />';
			echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
			submit_button( __( 'Download latest backup', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false );
			echo '</form>';
		} else {
			echo '<p class="description">' . esc_html__( 'No weekly backup has been stored on this site yet.', 'handl-ai-connector-access-control' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Shared Setting / Current / New confirm-diff table (presets + restore + compare).
	 *
	 * @param list<array{key?:string,label?:string,current?:string,new?:string}> $rows
	 */
	private function render_confirm_diff_table( array $rows, string $new_column_label, string $empty_message ): void {
		if ( empty( $rows ) ) {
			echo '<p class="description">' . esc_html( $empty_message ) . '</p>';
			return;
		}

		echo '<table class="widefat striped" style="margin:0.5em 0 1em;">';
		echo '<thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Setting', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Current', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html( $new_column_label ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			echo '<tr>';
			echo '<td>' . esc_html( (string) ( $row['label'] ?? '' ) ) . '</td>';
			echo '<td>' . esc_html( (string) ( $row['current'] ?? '' ) ) . '</td>';
			echo '<td>' . esc_html( (string) ( $row['new'] ?? '' ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Stream current policy as a JSON download (AC1).
	 */
	private function handle_export_rules(): void {
		$this->require_admin_mutation( 'handl_aicac_export_rules' );
		$this->stream_rules_json_download();
	}

	/**
	 * Shared JSON rules download body (export_rules + pack_export_backup).
	 */
	private function stream_rules_json_download(): void {
		$policy  = Policy::get_policy();
		$export  = Policy_Transfer::build_export(
			$policy,
			defined( 'HANDL_AICAC_VERSION' ) ? (string) HANDL_AICAC_VERSION : '',
			gmdate( 'c' )
		);
		$payload = Policy_Transfer::encode_export( $export );
		$filename = 'handl-aicac-rules-' . gmdate( 'Ymd-His' ) . '.json';

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . (string) strlen( $payload ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw JSON download body.
		echo $payload;
		exit;
	}

	/**
	 * AICAC-SCHED-EXPORT (#179): stream the latest stored weekly backup JSON.
	 */
	private function handle_download_latest_backup(): void {
		$this->require_admin_mutation( 'handl_aicac_download_latest_backup' );

		$latest = Policy_Backup::get_latest();
		if ( null === $latest ) {
			wp_safe_redirect(
				self::redirect_url( array(
						'page'            => 'handl-ai-connector-access-control',
						'handl_aicac_tab' => 'policy-tools',
					) )
			);
			exit;
		}

		$payload  = (string) $latest['json'];
		$filename = (string) $latest['filename'];
		if ( '' === $filename ) {
			$filename = 'handl-aicac-rules-' . gmdate( 'Ymd-His', (int) $latest['ts'] ) . '.json';
		}

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . (string) strlen( $payload ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw JSON download body.
		echo $payload;
		exit;
	}

	/**
	 * AICAC-SCHED-EXPORT (#179): save weekly backup email toggle (Rules tab).
	 */
	private function handle_policy_backup_save(): void {
		$this->require_admin_mutation( 'handl_aicac_policy_backup_save' );

		$policy = Policy::get_policy();
		$policy['policy_backup_email_enabled'] = ! empty(
			filter_input( INPUT_POST, 'handl_aicac_policy_backup_email_enabled', FILTER_UNSAFE_RAW )
		);
		Policy::save_policy( $policy );

		wp_safe_redirect(
			self::redirect_url( array(
					'page'                              => 'handl-ai-connector-access-control',
					'handl_aicac_tab'                   => 'rules',
					'handl_aicac_policy_backup_saved'   => '1',
				) )
		);
		exit;
	}

	/**
	 * Stream the currently filtered retained audit log as CSV (AICAC-26).
	 *
	 * Capability + nonce are enforced by maybe_handle_file_downloads() on admin_init
	 * (before admin HTML is buffered). Exports every matching retained row
	 * (≤ log_limit / 1000), not the 50-row UI page.
	 */
	private function handle_export_log(): void {
		$policy  = Policy::get_policy();
		$log     = get_option( Plugin::LOG_OPTION_KEY );
		$log     = is_array( $log ) ? $log : array();
		$plugins = function_exists( 'get_plugins' ) ? get_plugins() : array();
		if ( ! is_array( $plugins ) ) {
			$plugins = array();
		}

		$user_labels = array();
		foreach ( $log as $row ) {
			if ( ! is_array( $row ) || empty( $row['user_id'] ) ) {
				continue;
			}
			$uid = (int) $row['user_id'];
			if ( $uid < 1 || isset( $user_labels[ $uid ] ) ) {
				continue;
			}
			$user = get_userdata( $uid );
			$user_labels[ $uid ] = ( $user && isset( $user->display_name ) )
				? (string) $user->display_name
				: '';
		}

		$payload  = Audit_Export::build_csv( $log, $this->log_filters, $plugins, $policy, $user_labels );
		$filename = 'handl-aicac-audit-' . gmdate( 'Ymd-His' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . (string) strlen( $payload ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw CSV download body.
		echo $payload;
		exit;
	}

	/**
	 * AICAC-RETENTION: CSV of rows about to be removed, then clear export gate.
	 */
	private function handle_export_prune_candidates(): void {
		$this->require_admin_mutation( 'handl_aicac_export_prune_candidates' );

		$policy = Policy::get_policy();
		$days   = Policy::sanitize_log_max_age_days( $policy['log_max_age_days'] ?? null );
		$log    = get_option( Plugin::LOG_OPTION_KEY );
		$log    = is_array( $log ) ? $log : array();
		$rows   = null !== $days ? Log_Retention::rows_past_retention( $log, $days ) : array();

		$plugins = function_exists( 'get_plugins' ) ? get_plugins() : array();
		if ( ! is_array( $plugins ) ) {
			$plugins = array();
		}

		$user_labels = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['user_id'] ) ) {
				continue;
			}
			$uid = (int) $row['user_id'];
			if ( $uid < 1 || isset( $user_labels[ $uid ] ) ) {
				continue;
			}
			$user = get_userdata( $uid );
			$user_labels[ $uid ] = ( $user && isset( $user->display_name ) )
				? (string) $user->display_name
				: '';
		}

		$empty_filters = array(
			'decision'  => '',
			'operation' => '',
			'provider'  => '',
			'model'     => '',
			'plugin'    => '',
			'source'    => '',
		);
		$payload  = Audit_Export::build_csv( $rows, $empty_filters, $plugins, $policy, $user_labels );
		$filename = 'handl-aicac-prune-candidates-' . gmdate( 'Ymd-His' ) . '.csv';

		Log_Retention::mark_export_completed();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . (string) strlen( $payload ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw CSV download body.
		echo $payload;
		exit;
	}

	/**
	 * AICAC-RETENTION: skip CSV and allow automatic prune.
	 */
	private function handle_skip_prune_export(): void {
		$this->require_admin_mutation( 'handl_aicac_skip_prune_export' );
		Log_Retention::skip_export();
		Log_Retention::run_prune_batch( Policy::get_policy(), time() );
		wp_safe_redirect(
			self::redirect_url( array(
					'page'            => 'handl-ai-connector-access-control',
					'handl_aicac_tab' => 'activity',
					'handl_aicac_prune_export_skipped' => '1',
				) )
		);
		exit;
	}

/**
	 * Stream a printable audit evidence report (AICAC-EVIDENCE / #118).
	 *
	 * Capability + nonce enforced by maybe_handle_file_downloads() on admin_init.
	 */
	private function handle_export_audit_report(): void {
		$window = isset( $_POST['handl_aicac_report_window'] )
			? Rest::sanitize_window( wp_unslash( (string) $_POST['handl_aicac_report_window'] ) )
			: Rest::DEFAULT_WINDOW;

		$policy  = Policy::get_policy();
		$log     = Policy::get_retained_log();
		$plugins = function_exists( 'get_plugins' ) ? get_plugins() : array();
		if ( ! is_array( $plugins ) ) {
			$plugins = array();
		}

		$data    = Audit_Evidence::build_report_data( $policy, $log, $window, time(), $plugins );
		$payload = Audit_Evidence::build_html( $data );
		$filename = 'handl-aicac-audit-report-' . gmdate( 'Ymd-His' ) . '.html';

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Content-Disposition: inline; filename="' . $filename . '"' );
		header( 'Content-Length: ' . (string) strlen( $payload ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped HTML document body.
		echo $payload;
		exit;
	}

	/**
	 * AICAC-UNDO: restore previous policy (confirm-before-restore).
	 *
	 * @param array<string,mixed> $policy
	 */
	private function render_policy_restore_section( array $policy, bool $show_preview, string $status ): void {
		$latest = Policy_Snapshots::latest();

		echo '<div id="handl-aicac-policy-restore" class="handl-aicac-policy-restore" style="margin:0 0 1.5em;">';
		echo '<h2>' . esc_html__( 'Restore previous policy', 'handl-ai-connector-access-control' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'The last 5 versions of your rules and settings are saved on this site before each change. Use a restore point if a preset or policy change causes a problem. Nothing leaves this site.', 'handl-ai-connector-access-control' ) . '</p>';

		if ( 'restored' === $status ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Previous policy restored.', 'handl-ai-connector-access-control' ) . '</p></div>';
		} elseif ( 'error' === $status ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Could not restore the previous policy. Review the latest restore point and try again.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}

		if ( null === $latest ) {
			echo '<p class="description">' . esc_html__( 'No restore point yet. Save your rules or settings once to create one.', 'handl-ai-connector-access-control' ) . '</p>';
			echo '</div>';
			return;
		}

		$when = function_exists( 'wp_date' )
			? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $latest['ts'] )
			: gmdate( 'Y-m-d H:i', (int) $latest['ts'] );
		$summary = (string) ( $latest['summary'] ?? Policy_Snapshots::summary_line( $latest['policy'] ) );

		echo '<p><strong>' . esc_html__( 'Latest restore point', 'handl-ai-connector-access-control' ) . ':</strong> ';
		echo esc_html( $when );
		echo '. ' . esc_html( $summary );
		echo '</p>';

		if ( ! $show_preview ) {
			echo '<form method="post" style="margin:0;">';
			wp_nonce_field( 'handl_aicac_policy_restore_preview', 'handl_aicac_nonce' );
			echo '<input type="hidden" name="handl_aicac_action" value="policy_restore_preview" />';
			echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
			submit_button( __( 'Review restore', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false );
			echo '</form>';
			echo '</div>';
			return;
		}

		$user_id = get_current_user_id();
		$pending = get_transient( Policy_Snapshots::preview_transient_key( $user_id ) );
		if ( ! is_array( $pending ) || empty( $pending['ts'] ) || (int) $pending['ts'] !== (int) $latest['ts'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Restore preview expired or was not found. Review again.', 'handl-ai-connector-access-control' ) . '</p></div>';
			echo '</div>';
			return;
		}

		$rows = Policy_Snapshots::diff_rows( $policy, $latest['policy'] );

		echo '<div class="handl-aicac-restore-preview" style="border:1px solid #c3c4c7;padding:12px 16px;background:#fff;max-width:52em;margin-top:0.5em;">';
		echo '<h3 class="handl-aicac-autofocus" tabindex="-1">' . esc_html__( 'Restore preview', 'handl-ai-connector-access-control' ) . '</h3>';
		echo '<p>' . esc_html__( 'The rules and settings below will change. Restoring also saves the current policy, so you can reverse this restore.', 'handl-ai-connector-access-control' ) . '</p>';

		$this->render_confirm_diff_table(
			$rows,
			__( 'After restore', 'handl-ai-connector-access-control' ),
			__( 'The current policy already matches this restore point. Restoring it will not change your rules or settings.', 'handl-ai-connector-access-control' )
		);

		$restore_target = is_array( $latest['policy'] ?? null ) ? $latest['policy'] : array();
		$check_report   = Policy_Checks::evaluate_all( $restore_target );
		$this->render_policy_checks_failure_block( $check_report['failures'], function_exists( 'get_plugins' ) ? get_plugins() : array() );

		echo '<form method="post">';
		wp_nonce_field( 'handl_aicac_policy_restore_confirm', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="policy_restore_confirm" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
		if ( ! empty( $check_report['failures'] ) ) {
			echo '<p><label><input type="checkbox" name="handl_aicac_checks_override" value="1" /> ';
			echo esc_html__( 'Save anyway, even though policy checks will fail', 'handl-ai-connector-access-control' );
			echo '</label></p>';
		}
		submit_button( __( 'Restore previous policy', 'handl-ai-connector-access-control' ), 'primary', 'submit', false );
		echo '</form>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * AICAC-HISTORY (#107): read-only who/when/what policy change trail.
	 */
	private function render_policy_change_history_section(): void {
		$entries   = Policy_Snapshots::history();
		$latest    = Policy_Snapshots::latest();
		$latest_ts = is_array( $latest ) ? (int) ( $latest['ts'] ?? 0 ) : 0;

		echo '<div id="handl-aicac-change-history" class="handl-aicac-change-history" style="margin:0 0 1.5em;">';
		echo '<h2>' . esc_html__( 'Change history', 'handl-ai-connector-access-control' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'A local record of who changed rules or settings, when they changed them, and a summary of each change. Recent changes are kept even when Activity logging is off and are not cleared by the Activity keep period. Emergency stop changes are always recorded.', 'handl-ai-connector-access-control' ) . '</p>';

		if ( empty( $entries ) ) {
			$this->render_empty_state( __( 'No policy changes recorded yet.', 'handl-ai-connector-access-control' ) );
			echo '</div>';
			return;
		}

		echo '<table class="widefat striped" style="max-width:56em;">';
		echo '<thead><tr>';
		echo '<th scope="col">' . esc_html__( 'When', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Who', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'What changed', 'handl-ai-connector-access-control' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Restore', 'handl-ai-connector-access-control' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$ts   = (int) ( $entry['ts'] ?? 0 );
			$when = $ts > 0
				? ( function_exists( 'wp_date' )
					? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts )
					: gmdate( 'Y-m-d H:i', $ts ) )
				: '';
			$who     = Policy_Snapshots::actor_display( is_array( $entry['actor'] ?? null ) ? $entry['actor'] : array() );
			$changes = isset( $entry['changes'] ) && is_array( $entry['changes'] ) ? $entry['changes'] : array();

			echo '<tr>';
			echo '<td>' . esc_html( (string) $when ) . '</td>';
			echo '<td>' . esc_html( $who ) . '</td>';
			echo '<td>';
			if ( empty( $changes ) ) {
				echo esc_html( (string) ( $entry['summary'] ?? '' ) );
			} else {
				echo '<ul style="margin:0;padding-left:1.2em;">';
				foreach ( $changes as $line ) {
					echo '<li>' . esc_html( (string) $line ) . '</li>';
				}
				echo '</ul>';
			}
			echo '</td>';
			echo '<td>';
			// Existing restore path only reverts the latest full snapshot.
			if ( $ts > 0 && $ts === $latest_ts && Policy_Snapshots::has_full_snapshot_for_ts( $ts ) ) {
				echo '<a href="#handl-aicac-policy-restore">' . esc_html__( 'Review restore', 'handl-ai-connector-access-control' ) . '</a>';
			} elseif ( $ts > 0 && Policy_Snapshots::has_full_snapshot_for_ts( $ts ) ) {
				echo '<span class="description">' . esc_html__( 'Full snapshot kept', 'handl-ai-connector-access-control' ) . '</span>';
			} else {
				echo '<span class="description">' . esc_html__( 'Change summary only', 'handl-ai-connector-access-control' ) . '</span>';
			}
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '</div>';
	}

	/**
	 * Stash restore intent for confirmation screen (no policy write).
	 */
	private function handle_policy_restore_preview(): void {
		$this->require_admin_mutation( 'handl_aicac_policy_restore_preview' );

		$redirect_base = array(
			'handl_aicac_tab' => 'policy-tools',
		);

		$latest = Policy_Snapshots::latest();
		if ( null === $latest ) {
			wp_safe_redirect(
				add_query_arg(
					array_merge( $redirect_base, array( 'handl_aicac_restore' => 'error' ) ),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		set_transient(
			Policy_Snapshots::preview_transient_key( get_current_user_id() ),
			array( 'ts' => (int) $latest['ts'] ),
			Policy_Snapshots::PREVIEW_TTL
		);

		wp_safe_redirect(
			add_query_arg(
				array_merge( $redirect_base, array( 'handl_aicac_restore_preview' => '1' ) ),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Apply pending restore via Policy::save_policy (snapshots first).
	 */
	private function handle_policy_restore_confirm(): void {
		$this->require_admin_mutation( 'handl_aicac_policy_restore_confirm' );

		$redirect_base = array(
			'handl_aicac_tab' => 'policy-tools',
		);

		$key     = Policy_Snapshots::preview_transient_key( get_current_user_id() );
		$pending = get_transient( $key );
		delete_transient( $key );

		$latest = Policy_Snapshots::latest();
		if ( ! is_array( $pending ) || null === $latest || (int) ( $pending['ts'] ?? 0 ) !== (int) $latest['ts'] ) {
			wp_safe_redirect(
				add_query_arg(
					array_merge( $redirect_base, array( 'handl_aicac_restore' => 'error' ) ),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		$latest_policy = is_array( $latest['policy'] ?? null ) ? $latest['policy'] : array();
		$report        = Policy_Checks::evaluate_all( $latest_policy );
		if ( ! empty( $report['failures'] ) && empty( $_POST['handl_aicac_checks_override'] ) ) {
			set_transient(
				Policy_Snapshots::preview_transient_key( get_current_user_id() ),
				array( 'ts' => (int) $latest['ts'] ),
				Policy_Snapshots::PREVIEW_TTL
			);
			wp_safe_redirect(
				add_query_arg(
					array_merge(
						$redirect_base,
						array(
							'handl_aicac_restore_preview'       => '1',
							'handl_aicac_checks_need_override' => '1',
						)
					),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		$result = Policy_Snapshots::restore_latest();
		$status = ! empty( $result['ok'] ) ? 'restored' : 'error';
		if ( 'restored' === $status ) {
			$live = Policy::get_policy();
			$rep  = Policy_Checks::evaluate_all( $live );
			if ( ! empty( $rep['failures'] ) ) {
				Policy_Checks::record_override_audit( $rep['failures'], 'restore' );
				Policy_Checks::after_policy_saved( $live, $rep['failures'] );
			} else {
				Policy_Checks::after_policy_saved( $live, null );
			}
		}

		wp_safe_redirect(
			add_query_arg(
				array_merge( $redirect_base, array( 'handl_aicac_restore' => $status ) ),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * AICAC-KEYSCAN: Dashboard tile — masked findings + on-demand scan.
	 */
	private function render_keyscan_dashboard_tile(): void {
		$status   = isset( $_GET['handl_aicac_keyscan'] ) ? sanitize_key( wp_unslash( (string) $_GET['handl_aicac_keyscan'] ) ) : '';
		$findings = Keyscan::active_findings();
		$state    = Keyscan::get_state();
		$last     = (int) ( $state['last_scan'] ?? 0 );
		$partial  = ! empty( $state['cursor'] );
		$completed = ! empty( $state['completed_once'] );

		echo '<div id="handl-aicac-keyscan" class="postbox handl-aicac-tile handl-aicac-tile--keyscan">';
		echo '<div class="postbox-header"><h2 class="hndle">' . esc_html__( 'Possible embedded AI API keys', 'handl-ai-connector-access-control' ) . '</h2></div>';
		echo '<div class="inside">';
		echo '<p class="description">' . esc_html__( 'Checks active plugin files and saved settings for possible AI API keys. The scan is read-only, stores only the last 4 characters, and never sends findings off-site.', 'handl-ai-connector-access-control' ) . '</p>';

		if ( 'ok' === $status ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Scan finished. Possible keys are masked below.', 'handl-ai-connector-access-control' ) . '</p></div>';
		} elseif ( 'partial' === $status || $partial ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'The scan is not finished. Continue scanning to check the remaining plugin files.', 'handl-ai-connector-access-control' ) . '</p></div>';
		}

		if ( $last > 0 ) {
			$when = function_exists( 'wp_date' )
				? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last )
				: gmdate( 'Y-m-d H:i', $last );
			echo '<p><strong>' . esc_html__( 'Last scan', 'handl-ai-connector-access-control' ) . ':</strong> ' . esc_html( $when ) . '</p>';
		}

		if ( empty( $findings ) ) {
			if ( ! $completed ) {
				echo '<p class="description">' . esc_html__( 'No scan has run yet. Scan active plugins for possible AI API keys.', 'handl-ai-connector-access-control' ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'No possible AI API keys were found in active plugins.', 'handl-ai-connector-access-control' ) . '</p>';
			}
		} else {
			echo '<table class="widefat striped" style="margin:0.5em 0 1em;">';
			echo '<thead><tr>';
			echo '<th scope="col">' . esc_html__( 'Plugin', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Location', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Provider', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Possible key (masked)', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'First seen', 'handl-ai-connector-access-control' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( $findings as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$plugin = (string) ( $row['plugin'] ?? '' );
				$label  = $plugin;
				if ( function_exists( 'get_plugins' ) ) {
					$all = get_plugins();
					if ( isset( $all[ $plugin ]['Name'] ) ) {
						$label = (string) $all[ $plugin ]['Name'];
					}
				}
				$source   = (string) ( $row['source'] ?? '' );
				$location = (string) ( $row['location'] ?? '' );
				$where    = ( 'option' === $source )
					? sprintf(
						/* translators: %s: option name */
						__( 'Saved setting: %s', 'handl-ai-connector-access-control' ),
						$location
					)
					: sprintf(
						/* translators: %s: relative file path */
						__( 'File: %s', 'handl-ai-connector-access-control' ),
						$location
					);
				$mask = (string) ( $row['mask'] ?? ( '••••' . (string) ( $row['suffix'] ?? '' ) ) );
				$fs   = isset( $row['first_seen'] ) ? (int) $row['first_seen'] : 0;
				$fs_l = $fs > 0
					? ( function_exists( 'wp_date' ) ? wp_date( get_option( 'date_format' ), $fs ) : gmdate( 'Y-m-d', $fs ) )
					: __( 'Not recorded', 'handl-ai-connector-access-control' );

				echo '<tr>';
				echo '<td>' . esc_html( $label ) . '</td>';
				echo '<td><code>' . esc_html( $where ) . '</code></td>';
				echo '<td>' . esc_html( Keyscan::provider_label( (string) ( $row['provider'] ?? '' ) ) ) . '</td>';
				echo '<td><code>' . esc_html( $mask ) . '</code></td>';
				echo '<td>' . esc_html( $fs_l ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}

		$btn = $partial
			? __( 'Continue scan', 'handl-ai-connector-access-control' )
			: __( 'Scan for possible keys', 'handl-ai-connector-access-control' );

		echo '<form method="post" style="margin:0;">';
		wp_nonce_field( 'handl_aicac_keyscan_run', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="keyscan_run" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="dashboard" />';
		submit_button( $btn, 'secondary', 'submit', false );
		echo '</form>';
		echo '</div></div>';
	}

	/**
	 * AICAC-SCAN-ALL (#305): on-demand preflight of every installed plugin and theme.
	 */
	private function handle_scan_all(): void {
		$this->require_admin_mutation( 'handl_aicac_scan_all' );
		Preflight_Scan::scan_all();
		wp_safe_redirect(
			self::redirect_url(
				array(
					'page'                 => 'handl-ai-connector-access-control',
					'handl_aicac_tab'      => 'policy-tools',
					'handl_aicac_scan_all' => '1',
				)
			)
		);
		exit;
	}

	/**
	 * On-demand keyscan chunk (manage_options + nonce).
	 */
	private function handle_keyscan_run(): void {
		$this->require_admin_mutation( 'handl_aicac_keyscan_run' );

		$state  = Keyscan::get_state();
		$reset  = empty( $state['cursor'] );
		$result = Keyscan::run_scan_chunk( $reset );
		$status = ! empty( $result['done'] ) ? 'ok' : 'partial';

		wp_safe_redirect(
			self::redirect_url( array(
					'page'               => 'handl-ai-connector-access-control',
					'handl_aicac_tab'    => 'dashboard',
					'handl_aicac_keyscan' => $status,
				) )
		);
		exit;
	}

	/**
	 * AICAC-PANIC-FREEZE (#267): start deny-all freeze.
	 */
	private function handle_freeze_start(): void {
		$this->require_admin_mutation( 'handl_aicac_freeze_start' );
		$tab     = isset( $_POST['handl_aicac_tab'] ) ? sanitize_key( wp_unslash( (string) $_POST['handl_aicac_tab'] ) ) : 'dashboard';
		$minutes = isset( $_POST['handl_aicac_freeze_minutes'] ) ? (int) $_POST['handl_aicac_freeze_minutes'] : 0;
		$result  = Freeze::start( $minutes );
		$status  = ! empty( $result['ok'] ) ? 'started' : (string) ( $result['error'] ?? 'error' );
		wp_safe_redirect(
			self::redirect_url(
				array(
					'page'            => 'handl-ai-connector-access-control',
					'handl_aicac_tab' => $tab,
					'handl_aicac_freeze' => $status,
				)
			)
		);
		exit;
	}

	/**
	 * AICAC-PANIC-FREEZE (#267): restore prior policy now.
	 */
	private function handle_freeze_end(): void {
		$this->require_admin_mutation( 'handl_aicac_freeze_end' );
		$tab    = isset( $_POST['handl_aicac_tab'] ) ? sanitize_key( wp_unslash( (string) $_POST['handl_aicac_tab'] ) ) : 'dashboard';
		$result = Freeze::end();
		$status = ! empty( $result['ok'] ) ? 'ended' : 'not_active';
		wp_safe_redirect(
			self::redirect_url(
				array(
					'page'            => 'handl-ai-connector-access-control',
					'handl_aicac_tab' => $tab,
					'handl_aicac_freeze' => $status,
				)
			)
		);
		exit;
	}

	/**
	 * AICAC-PANIC-FREEZE (#267): fresh-click extend (no silent auto-extend).
	 */
	private function handle_freeze_extend(): void {
		$this->require_admin_mutation( 'handl_aicac_freeze_extend' );
		$tab     = isset( $_POST['handl_aicac_tab'] ) ? sanitize_key( wp_unslash( (string) $_POST['handl_aicac_tab'] ) ) : 'dashboard';
		$minutes = isset( $_POST['handl_aicac_freeze_minutes'] ) ? (int) $_POST['handl_aicac_freeze_minutes'] : 0;
		$result  = Freeze::extend( $minutes );
		$status  = ! empty( $result['ok'] ) ? 'extended' : (string) ( $result['error'] ?? 'error' );
		wp_safe_redirect(
			self::redirect_url(
				array(
					'page'            => 'handl-ai-connector-access-control',
					'handl_aicac_tab' => $tab,
					'handl_aicac_freeze' => $status,
				)
			)
		);
		exit;
	}

	/**
	 * AICAC-PANIC-FREEZE (#267): Dashboard / Protections start controls.
	 */
	private function render_freeze_controls( string $tab ): void {
		if ( ! self::user_can_manage_options() ) {
			return;
		}
		if ( Freeze::is_active() ) {
			return;
		}

		echo '<div class="handl-aicac-freeze-panel" style="border:1px solid #b32d2e;padding:12px 16px;background:#fcf0f1;max-width:40em;margin:0 0 1.25em;">';
		echo '<h2 style="margin-top:0;">' . esc_html__( 'Panic freeze', 'handl-ai-connector-access-control' ) . '</h2>';
		echo '<p>' . esc_html__( 'Stop all AI Client calls now. Your current policy is saved and restored when the timer ends or you choose Restore now.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<form method="post">';
		wp_nonce_field( 'handl_aicac_freeze_start', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="freeze_start" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="' . esc_attr( $tab ) . '" />';
		echo '<label for="handl-aicac-freeze-start-minutes">' . esc_html__( 'Duration', 'handl-ai-connector-access-control' ) . '</label> ';
		echo '<select name="handl_aicac_freeze_minutes" id="handl-aicac-freeze-start-minutes">';
		$this->render_freeze_minute_options( 60 );
		echo '</select> ';
		submit_button( __( 'Freeze AI now', 'handl-ai-connector-access-control' ), 'delete', 'submit', false );
		echo '</form>';
		echo '</div>';
	}

	/**
	 * @param int $selected Minutes selected by default.
	 */
	private function render_freeze_minute_options( int $selected ): void {
		$labels = array(
			15  => __( '15 minutes', 'handl-ai-connector-access-control' ),
			60  => __( '1 hour', 'handl-ai-connector-access-control' ),
			240 => __( '4 hours', 'handl-ai-connector-access-control' ),
		);
		foreach ( Freeze::allowed_minutes() as $mins ) {
			$label = $labels[ $mins ] ?? sprintf(
				/* translators: %d: minutes */
				__( '%d minutes', 'handl-ai-connector-access-control' ),
				$mins
			);
			$this->render_option( (string) $mins, (string) $selected, $label );
		}
	}

	/**
	 * Stash preset id for confirmation screen (no policy write).
	 */
	private function handle_preset_preview(): void {
		$this->require_admin_mutation( 'handl_aicac_preset_preview' );

		$redirect_base = array(
			'handl_aicac_tab' => 'policy-tools',
		);

		$preset_id = isset( $_POST['handl_aicac_preset_id'] )
			? sanitize_key( wp_unslash( (string) $_POST['handl_aicac_preset_id'] ) )
			: '';
		if ( null === Presets::get( $preset_id ) ) {
			wp_safe_redirect(
				add_query_arg(
					array_merge( $redirect_base, array( 'handl_aicac_preset' => 'error' ) ),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		set_transient(
			Presets::preview_transient_key( get_current_user_id() ),
			array( 'preset_id' => $preset_id ),
			Presets::PREVIEW_TTL
		);

		wp_safe_redirect(
			add_query_arg(
				array_merge( $redirect_base, array( 'handl_aicac_preset_preview' => '1' ) ),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

/**
	 * Apply pending preset (or no-op when already active) via Policy::save_policy.
	 */
	private function handle_preset_apply_confirm(): void {
		$this->require_admin_mutation( 'handl_aicac_preset_apply_confirm' );

		$redirect_base = array(
			'handl_aicac_tab' => 'policy-tools',
		);

		$key     = Presets::preview_transient_key( get_current_user_id() );
		$pending = get_transient( $key );
		delete_transient( $key );

		if ( ! is_array( $pending ) || empty( $pending['preset_id'] ) ) {
			wp_safe_redirect(
				add_query_arg(
					array_merge( $redirect_base, array( 'handl_aicac_preset' => 'error' ) ),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		$preset_id = sanitize_key( (string) $pending['preset_id'] );
		$current   = Policy::get_policy();
		$target    = Presets::build_target( $preset_id, $current );
		if ( null !== $target && ! Presets::is_active( $preset_id, $current ) ) {
			$report = Policy_Checks::evaluate_all( $target );
			$fails  = $report['failures'];
			if ( ! empty( $fails ) && empty( $_POST['handl_aicac_checks_override'] ) ) {
				set_transient(
					Presets::preview_transient_key( get_current_user_id() ),
					array( 'preset_id' => $preset_id ),
					Presets::PREVIEW_TTL
				);
				wp_safe_redirect(
					add_query_arg(
						array_merge(
							$redirect_base,
							array(
								'handl_aicac_preset_preview'       => '1',
								'handl_aicac_checks_need_override' => '1',
							)
						),
						admin_url( 'options-general.php' )
					)
				);
				exit;
			}
		}

		$preset_note = isset( $_POST['handl_aicac_preset_note'] )
			? Rule_Notes::sanitize_note( wp_unslash( (string) $_POST['handl_aicac_preset_note'] ) )
			: '';

		$result = Presets::apply( $preset_id, $current );
		$status = ! empty( $result['ok'] ) ? (string) ( $result['status'] ?? 'applied' ) : 'error';
		if ( 'applied' === $status ) {
			$live = Policy::get_policy();
			if ( '' !== $preset_note ) {
				$before_plugins = is_array( $current['plugins'] ?? null ) ? (array) $current['plugins'] : array();
				$after_plugins  = is_array( $live['plugins'] ?? null ) ? (array) $live['plugins'] : array();
				foreach ( $after_plugins as $basename => $rule ) {
					$basename = (string) $basename;
					$rule     = (string) $rule;
					if ( 'allow' !== $rule && 'deny' !== $rule ) {
						continue;
					}
					$prev = isset( $before_plugins[ $basename ] ) ? (string) $before_plugins[ $basename ] : '';
					if ( $prev === $rule ) {
						continue;
					}
					$live = Rule_Notes::set_for_plugin( $live, $basename, $preset_note );
				}
				Policy::save_policy( $live );
				$live = Policy::get_policy();
			}
			$rep  = Policy_Checks::evaluate_all( $live );
			if ( ! empty( $rep['failures'] ) ) {
				Policy_Checks::record_override_audit( $rep['failures'], 'preset' );
				Policy_Checks::after_policy_saved( $live, $rep['failures'] );
			} else {
				Policy_Checks::after_policy_saved( $live, null );
			}
		}

		wp_safe_redirect(
			add_query_arg(
				array_merge(
					$redirect_base,
					array(
						'handl_aicac_preset'    => $status,
						'handl_aicac_preset_id' => $preset_id,
					)
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Stash pack id for confirmation screen (no policy write).
	 */
	private function handle_pack_preview(): void {
		$this->require_admin_mutation( 'handl_aicac_pack_preview' );

		$redirect_base = array(
			'handl_aicac_tab' => 'policy-tools',
		);

		$pack_id = isset( $_POST['handl_aicac_pack_id'] )
			? sanitize_key( wp_unslash( (string) $_POST['handl_aicac_pack_id'] ) )
			: '';
		if ( null === Policy_Packs::get( $pack_id ) ) {
			wp_safe_redirect(
				add_query_arg(
					array_merge( $redirect_base, array( 'handl_aicac_pack' => 'error' ) ),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		set_transient(
			Policy_Packs::preview_transient_key( get_current_user_id() ),
			array(
				'pack_id'            => $pack_id,
				'backup_downloaded'  => false,
			),
			Policy_Packs::PREVIEW_TTL
		);

		wp_safe_redirect(
			add_query_arg(
				array_merge( $redirect_base, array( 'handl_aicac_pack_preview' => '1' ) ),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Stream JSON backup and mark the pending pack preview as backed up.
	 */
	private function handle_pack_export_backup(): void {
		$this->require_admin_mutation( 'handl_aicac_pack_export_backup' );

		$key     = Policy_Packs::preview_transient_key( get_current_user_id() );
		$pending = get_transient( $key );
		if ( is_array( $pending ) && ! empty( $pending['pack_id'] ) ) {
			$pending['backup_downloaded'] = true;
			set_transient( $key, $pending, Policy_Packs::PREVIEW_TTL );
		}

		// Reuse the same export payload as Rules → Download rules (JSON).
		$this->stream_rules_json_download();
	}

	/**
	 * Apply pending starter pack after JSON backup (or no-op when already active).
	 */
	private function handle_pack_apply_confirm(): void {
		$this->require_admin_mutation( 'handl_aicac_pack_apply_confirm' );

		$redirect_base = array(
			'handl_aicac_tab' => 'policy-tools',
		);

		$key     = Policy_Packs::preview_transient_key( get_current_user_id() );
		$pending = get_transient( $key );

		if ( ! is_array( $pending ) || empty( $pending['pack_id'] ) ) {
			delete_transient( $key );
			wp_safe_redirect(
				add_query_arg(
					array_merge( $redirect_base, array( 'handl_aicac_pack' => 'error' ) ),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		$pack_id = sanitize_key( (string) $pending['pack_id'] );
		$current = Policy::get_policy();

		// Dismiss path when already active (same as presets).
		if ( Policy_Packs::is_active( $pack_id, $current ) ) {
			delete_transient( $key );
			wp_safe_redirect(
				add_query_arg(
					array_merge(
						$redirect_base,
						array(
							'handl_aicac_pack'    => 'noop',
							'handl_aicac_pack_id' => $pack_id,
						)
					),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		if ( empty( $pending['backup_downloaded'] ) ) {
			// Keep preview; force backup first.
			wp_safe_redirect(
				add_query_arg(
					array_merge(
						$redirect_base,
						array(
							'handl_aicac_pack_preview'     => '1',
							'handl_aicac_pack_need_backup' => '1',
						)
					),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		$target = Policy_Packs::build_target( $pack_id, $current );
		if ( null !== $target ) {
			$report = Policy_Checks::evaluate_all( $target );
			$fails  = $report['failures'];
			if ( ! empty( $fails ) && empty( $_POST['handl_aicac_checks_override'] ) ) {
				wp_safe_redirect(
					add_query_arg(
						array_merge(
							$redirect_base,
							array(
								'handl_aicac_pack_preview'          => '1',
								'handl_aicac_checks_need_override'  => '1',
							)
						),
						admin_url( 'options-general.php' )
					)
				);
				exit;
			}
		}

		delete_transient( $key );
		$result = Policy_Packs::apply( $pack_id, $current );
		$status = ! empty( $result['ok'] ) ? (string) ( $result['status'] ?? 'applied' ) : 'error';
		if ( 'applied' === $status ) {
			$live = Policy::get_policy();
			$rep  = Policy_Checks::evaluate_all( $live );
			if ( ! empty( $rep['failures'] ) ) {
				Policy_Checks::record_override_audit( $rep['failures'], 'pack' );
				Policy_Checks::after_policy_saved( $live, $rep['failures'] );
			} else {
				Policy_Checks::after_policy_saved( $live, null );
			}
		}

		wp_safe_redirect(
			add_query_arg(
				array_merge(
					$redirect_base,
					array(
						'handl_aicac_pack'    => $status,
						'handl_aicac_pack_id' => $pack_id,
					)
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Validate upload and stash preview; no policy write (AC2/AC4).
	 */
	private function handle_import_rules_preview(): void {
		$this->require_admin_mutation( 'handl_aicac_import_rules' );

		$redirect_base = array(
			'handl_aicac_tab' => 'policy-tools',
		);

		$read = $this->read_uploaded_rules_json( 'handl_aicac_import_file' );
		if ( empty( $read['ok'] ) ) {
			$code = isset( $read['error'] ) ? (string) $read['error'] : 'upload_failed';
			wp_safe_redirect(
				add_query_arg(
					array_merge( $redirect_base, array( 'handl_aicac_import_error' => $code ) ),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		$parsed = Policy_Transfer::parse_import( (string) $read['raw'] );
		if ( empty( $parsed['ok'] ) ) {
			$code = isset( $parsed['error'] ) ? (string) $parsed['error'] : 'invalid_json';
			wp_safe_redirect(
				add_query_arg(
					array_merge( $redirect_base, array( 'handl_aicac_import_error' => $code ) ),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		$user_id = get_current_user_id();
		set_transient(
			Policy_Transfer::preview_transient_key( $user_id ),
			array(
				'policy'         => $parsed['policy'],
				'ignored'        => $parsed['ignored'],
				'plugin_version' => $parsed['plugin_version'],
				'exported_at'    => $parsed['exported_at'],
			),
			Policy_Transfer::PREVIEW_TTL
		);

		wp_safe_redirect(
			add_query_arg(
				array_merge( $redirect_base, array( 'handl_aicac_import_preview' => '1' ) ),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Confirm pending import: full replace via Policy::save_policy (AC3).
	 */
	private function handle_import_rules_confirm(): void {
		$this->require_admin_mutation( 'handl_aicac_import_rules_confirm' );

		$redirect_base = array(
			'handl_aicac_tab' => 'policy-tools',
		);

		$user_id = get_current_user_id();
		$key     = Policy_Transfer::preview_transient_key( $user_id );
		$pending = get_transient( $key );
		if ( ! is_array( $pending ) || ! isset( $pending['policy'] ) || ! is_array( $pending['policy'] ) ) {
			wp_safe_redirect(
				add_query_arg(
					array_merge( $redirect_base, array( 'handl_aicac_import_error' => 'preview_expired' ) ),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		$for_save = Policy_Transfer::policy_for_save( $pending['policy'] );
		$report   = Policy_Checks::evaluate_all( $for_save );
		if ( ! empty( $report['failures'] ) && empty( $_POST['handl_aicac_checks_override'] ) ) {
			wp_safe_redirect(
				add_query_arg(
					array_merge(
						$redirect_base,
						array(
							'handl_aicac_import_preview'        => '1',
							'handl_aicac_checks_need_override' => '1',
						)
					),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		Policy::save_policy( $for_save );
		delete_transient( $key );
		$live = Policy::get_policy();
		$rep  = Policy_Checks::evaluate_all( $live );
		if ( ! empty( $rep['failures'] ) ) {
			Policy_Checks::record_override_audit( $rep['failures'], 'import' );
			Policy_Checks::after_policy_saved( $live, $rep['failures'] );
		} else {
			Policy_Checks::after_policy_saved( $live, null );
		}

		$args = array( 'handl_aicac_imported' => '1' );
		$ignored = isset( $pending['ignored'] ) && is_array( $pending['ignored'] ) ? $pending['ignored'] : array();
		if ( ! empty( $ignored ) ) {
			$args['handl_aicac_import_ignored'] = implode( ',', array_map( 'strval', $ignored ) );
		}

		wp_safe_redirect(
			add_query_arg(
				array_merge( $redirect_base, $args ),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Read-only compare against uploaded JSON backup (AICAC-DIFF / #146). Never writes policy.
	 */
	private function handle_compare_rules_preview(): void {
		$this->require_admin_mutation( 'handl_aicac_compare_rules' );

		$redirect_base = array(
			'handl_aicac_tab' => 'policy-tools',
		);

		$read = $this->read_uploaded_rules_json( 'handl_aicac_compare_file' );
		if ( empty( $read['ok'] ) ) {
			$code = isset( $read['error'] ) ? (string) $read['error'] : 'upload_failed';
			wp_safe_redirect(
				add_query_arg(
					array_merge( $redirect_base, array( 'handl_aicac_compare_error' => $code ) ),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		$this->store_compare_preview_from_raw( (string) $read['raw'], $redirect_base );
	}

	/**
	 * AICAC-SCHED-EXPORT (#179): one-click compare using the latest stored email backup.
	 */
	private function handle_compare_latest_backup(): void {
		$this->require_admin_mutation( 'handl_aicac_compare_latest_backup' );

		$redirect_base = array(
			'handl_aicac_tab' => 'policy-tools',
		);

		$latest = Policy_Backup::get_latest();
		if ( null === $latest ) {
			wp_safe_redirect(
				add_query_arg(
					array_merge( $redirect_base, array( 'handl_aicac_compare_error' => 'no_file' ) ),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		$this->store_compare_preview_from_raw( (string) $latest['json'], $redirect_base );
	}

	/**
	 * Parse export JSON and park a compare preview transient (read-only).
	 *
	 * @param array<string,string> $redirect_base
	 */
	private function store_compare_preview_from_raw( string $raw, array $redirect_base ): void {
		$parsed = Policy_Transfer::parse_import( $raw );
		if ( empty( $parsed['ok'] ) ) {
			$code = isset( $parsed['error'] ) ? (string) $parsed['error'] : 'invalid_json';
			wp_safe_redirect(
				add_query_arg(
					array_merge( $redirect_base, array( 'handl_aicac_compare_error' => $code ) ),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		$user_id = get_current_user_id();
		set_transient(
			Policy_Transfer::compare_transient_key( $user_id ),
			array(
				'policy'         => $parsed['policy'],
				'ignored'        => $parsed['ignored'],
				'plugin_version' => $parsed['plugin_version'],
				'exported_at'    => $parsed['exported_at'],
			),
			Policy_Transfer::PREVIEW_TTL
		);

		wp_safe_redirect(
			add_query_arg(
				array_merge( $redirect_base, array( 'handl_aicac_compare_preview' => '1' ) ),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Shared upload reader for import + compare (same size / empty / JSON path).
	 *
	 * @return array{ok:true,raw:string}|array{ok:false,error:string}
	 */
	private function read_uploaded_rules_json( string $file_field ): array {
		if ( empty( $_FILES[ $file_field ] ) || ! is_array( $_FILES[ $file_field ] ) ) {
			return array(
				'ok'    => false,
				'error' => 'no_file',
			);
		}

		$file = $_FILES[ $file_field ];
		$err  = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;
		if ( UPLOAD_ERR_NO_FILE === $err ) {
			return array(
				'ok'    => false,
				'error' => 'empty',
			);
		}
		if ( UPLOAD_ERR_OK !== $err ) {
			return array(
				'ok'    => false,
				'error' => 'upload_failed',
			);
		}

		$size = isset( $file['size'] ) ? (int) $file['size'] : 0;
		if ( $size <= 0 ) {
			return array(
				'ok'    => false,
				'error' => 'empty',
			);
		}
		if ( $size > Policy_Transfer::MAX_UPLOAD_BYTES ) {
			return array(
				'ok'    => false,
				'error' => 'too_large',
			);
		}

		$tmp = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';
		if ( '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			return array(
				'ok'    => false,
				'error' => 'upload_failed',
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local upload tmp only.
		$raw = file_get_contents( $tmp );
		if ( ! is_string( $raw ) ) {
			return array(
				'ok'    => false,
				'error' => 'upload_failed',
			);
		}

		return array(
			'ok'  => true,
			'raw' => $raw,
		);
	}

	/**
	 * Map import error codes to admin-facing messages (AC4).
	 */
	private function import_error_message( string $code ): string {
		$messages = array(
			'empty'                => __( 'Import failed: the file was empty. Your current rules were not changed.', 'handl-ai-connector-access-control' ),
			'no_file'              => __( 'Import failed: no file was selected. Your current rules were not changed.', 'handl-ai-connector-access-control' ),
			'upload_failed'        => __( 'Import failed: the file could not be uploaded. Your current rules were not changed.', 'handl-ai-connector-access-control' ),
			'too_large'            => __( 'Import failed: the file is larger than 1 MB. Your current rules were not changed.', 'handl-ai-connector-access-control' ),
			'invalid_json'         => __( 'Import failed: the file is not valid JSON. Your current rules were not changed.', 'handl-ai-connector-access-control' ),
			'missing_required_keys'=> __( 'Import failed: the file is missing plugin_version or exported_at. Your current rules were not changed.', 'handl-ai-connector-access-control' ),
			'preview_expired'      => __( 'Import failed: the preview expired. Upload the file again. Your current rules were not changed.', 'handl-ai-connector-access-control' ),
		);

		return $messages[ $code ] ?? __( 'Import failed. Your current rules were not changed.', 'handl-ai-connector-access-control' );
	}

	/**
	 * Map compare error codes to admin-facing messages (AICAC-DIFF).
	 */
	private function compare_error_message( string $code ): string {
		$messages = array(
			'empty'                 => __( 'Compare failed: the file was empty. Your current rules were not changed.', 'handl-ai-connector-access-control' ),
			'no_file'               => __( 'Compare failed: no file was selected. Your current rules were not changed.', 'handl-ai-connector-access-control' ),
			'upload_failed'         => __( 'Compare failed: the file could not be uploaded. Your current rules were not changed.', 'handl-ai-connector-access-control' ),
			'too_large'             => __( 'Compare failed: the file is larger than 1 MB. Your current rules were not changed.', 'handl-ai-connector-access-control' ),
			'invalid_json'          => __( 'Compare failed: the file is not valid JSON. Your current rules were not changed.', 'handl-ai-connector-access-control' ),
			'missing_required_keys' => __( 'Compare failed: this does not appear to be a valid HandL rules export. Your current rules were not changed.', 'handl-ai-connector-access-control' ),
		);

		return $messages[ $code ] ?? __( 'Compare failed. Your current rules were not changed.', 'handl-ai-connector-access-control' );
	}

	/**
	 * AICAC-RULE-TEST: Rules-tab list + add form + pending save confirm.
	 *
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_policy_checks_section( array $plugins, bool $show_confirm ): void {
		echo '<div id="handl-aicac-policy-checks" class="handl-aicac-policy-checks" style="margin:0 0 1.5em;">';
		echo '<h2>' . esc_html__( 'Policy checks', 'handl-ai-connector-access-control' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Save sample AI calls with the Allow or Deny result you expect. Before rules, presets, restores, or imports are applied, the plugin runs the checks again and warns if a result would change.', 'handl-ai-connector-access-control' ) . '</p>';

		if ( $show_confirm ) {
			$this->render_policy_checks_save_confirm( $plugins );
		}

		$checks = Policy_Checks::get_all();
		if ( empty( $checks ) ) {
			echo '<p class="description">' . esc_html__( 'No policy checks yet. Add one below.', 'handl-ai-connector-access-control' ) . '</p>';
		} else {
			echo '<table class="widefat striped" style="max-width:52em;margin:0.5em 0 1em;">';
			echo '<thead><tr>';
			echo '<th scope="col">' . esc_html__( 'Check', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Should be', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Status', 'handl-ai-connector-access-control' ) . '</th>';
			echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'handl-ai-connector-access-control' ) . '</span></th>';
			echo '</tr></thead><tbody>';
			$live = Policy::get_policy();
			foreach ( $checks as $check ) {
				$row = Policy_Checks::evaluate_one( $check, $live );
				echo '<tr>';
				echo '<td>' . esc_html( Policy_Checks::check_label( $check, $plugins ) ) . '</td>';
				echo '<td>' . esc_html( 'allow' === $check['expected'] ? __( 'Allow', 'handl-ai-connector-access-control' ) : __( 'Deny', 'handl-ai-connector-access-control' ) ) . '</td>';
				if ( ! empty( $row['pass'] ) ) {
					echo '<td><span style="color:#008a20;">' . esc_html__( 'Passing', 'handl-ai-connector-access-control' ) . '</span></td>';
				} else {
					echo '<td><span style="color:#d63638;">' . esc_html__( 'Failing', 'handl-ai-connector-access-control' ) . '</span>. ';
					echo esc_html__( 'Current result:', 'handl-ai-connector-access-control' ) . ' ';
					echo esc_html( 'allow' === $row['actual'] ? __( 'Allow', 'handl-ai-connector-access-control' ) : __( 'Deny', 'handl-ai-connector-access-control' ) );
					echo '</td>';
				}
				echo '<td>';
				echo '<form method="post" style="display:inline;margin:0;">';
				wp_nonce_field( 'handl_aicac_policy_check_delete', 'handl_aicac_nonce' );
				echo '<input type="hidden" name="handl_aicac_action" value="policy_check_delete" />';
				echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
				echo '<input type="hidden" name="handl_aicac_check_id" value="' . esc_attr( (string) $check['id'] ) . '" />';
				submit_button( __( 'Remove', 'handl-ai-connector-access-control' ), 'small', 'submit', false );
				echo '</form>';
				echo '</td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}

		// Add form.
		echo '<form method="post" style="max-width:52em;border:1px solid #c3c4c7;padding:12px 16px;background:#fff;">';
		wp_nonce_field( 'handl_aicac_policy_check_add', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="policy_check_add" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
		echo '<h3 style="margin-top:0;">' . esc_html__( 'Add a policy check', 'handl-ai-connector-access-control' ) . '</h3>';
		echo '<p><label for="handl-aicac-check-plugin"><strong>' . esc_html__( 'Plugin file', 'handl-ai-connector-access-control' ) . '</strong></label><br />';
		echo '<input type="text" class="regular-text" id="handl-aicac-check-plugin" name="handl_aicac_check_plugin" placeholder="my-plugin/my-plugin.php" required /></p>';
		echo '<p><label for="handl-aicac-check-family"><strong>' . esc_html__( 'AI type', 'handl-ai-connector-access-control' ) . '</strong></label><br />';
		echo '<select id="handl-aicac-check-family" name="handl_aicac_check_family">';
		echo '<option value="">' . esc_html__( 'Any AI type (tests a Text call)', 'handl-ai-connector-access-control' ) . '</option>';
		foreach ( Operations::family_labels() as $fid => $flabel ) {
			echo '<option value="' . esc_attr( (string) $fid ) . '">' . esc_html( (string) $flabel ) . '</option>';
		}
		echo '</select></p>';
		echo '<p><label for="handl-aicac-check-tool"><strong>' . esc_html__( 'Tool name to include (optional)', 'handl-ai-connector-access-control' ) . '</strong></label><br />';
		echo '<input type="text" class="regular-text" id="handl-aicac-check-tool" name="handl_aicac_check_tool" /></p>';
		echo '<p><label for="handl-aicac-check-expected"><strong>' . esc_html__( 'Must be', 'handl-ai-connector-access-control' ) . '</strong></label><br />';
		echo '<select id="handl-aicac-check-expected" name="handl_aicac_check_expected">';
		echo '<option value="deny">' . esc_html__( 'Deny', 'handl-ai-connector-access-control' ) . '</option>';
		echo '<option value="allow">' . esc_html__( 'Allow', 'handl-ai-connector-access-control' ) . '</option>';
		echo '</select></p>';
		echo '<p><label for="handl-aicac-check-label"><strong>' . esc_html__( 'Short label (optional)', 'handl-ai-connector-access-control' ) . '</strong></label><br />';
		echo '<input type="text" class="regular-text" id="handl-aicac-check-label" name="handl_aicac_check_label" /></p>';
		submit_button( __( 'Add check', 'handl-ai-connector-access-control' ), 'secondary', 'submit', false );
		echo '</form>';
		echo '</div>';
	}

	/**
	 * Pending manual-save confirm when checks would fail.
	 *
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_policy_checks_save_confirm( array $plugins ): void {
		$pending = get_transient( Policy_Checks::preview_transient_key( get_current_user_id() ) );
		if ( ! is_array( $pending ) || empty( $pending['policy'] ) || ! is_array( $pending['policy'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'That save preview expired. Save your rules again.', 'handl-ai-connector-access-control' ) . '</p></div>';
			return;
		}
		$fails = isset( $pending['failures'] ) && is_array( $pending['failures'] ) ? $pending['failures'] : array();
		$count = count( $fails );
		echo '<div class="handl-aicac-checks-confirm notice notice-warning" style="padding:12px 16px;max-width:52em;">';
		echo '<p><strong>';
		echo esc_html(
			sprintf(
				/* translators: %d: number of failing checks */
				_n(
					'This change breaks %d policy check',
					'This change breaks %d policy checks',
					$count,
					'handl-ai-connector-access-control'
				),
				$count
			)
		);
		echo '</strong></p>';
		$this->render_policy_checks_failure_block( $fails, $plugins );
		echo '<form method="post">';
		wp_nonce_field( 'handl_aicac_policy_checks_save_confirm', 'handl_aicac_nonce' );
		echo '<input type="hidden" name="handl_aicac_action" value="policy_checks_save_confirm" />';
		echo '<input type="hidden" name="handl_aicac_tab" value="policy-tools" />';
		echo '<p><label><input type="checkbox" name="handl_aicac_checks_override" value="1" required /> ';
		echo esc_html__( 'Save anyway, even though policy checks will fail', 'handl-ai-connector-access-control' );
		echo '</label></p>';
		submit_button( __( 'Save rules anyway', 'handl-ai-connector-access-control' ), 'primary', 'submit', false );
		echo ' ';
		echo '<a class="button" href="' . esc_url( self::screen_url( 'rules' ) ) . '">' . esc_html__( 'Cancel', 'handl-ai-connector-access-control' ) . '</a>';
		echo '</form>';
		echo '</div>';
	}

	/**
	 * @param list<array<string,mixed>>         $failures
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_policy_checks_failure_block( array $failures, array $plugins ): void {
		if ( empty( $failures ) ) {
			return;
		}
		$count = count( $failures );
		echo '<div class="notice notice-warning inline" style="margin:0.5em 0 1em;">';
		echo '<p><strong>';
		echo esc_html(
			sprintf(
				/* translators: %d: number of failing checks */
				_n(
					'This change breaks %d policy check',
					'This change breaks %d policy checks',
					$count,
					'handl-ai-connector-access-control'
				),
				$count
			)
		);
		echo '</strong></p><ul style="margin-left:1.2em;list-style:disc;">';
		foreach ( $failures as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$check = isset( $row['check'] ) && is_array( $row['check'] ) ? $row['check'] : array();
			$exp   = ( 'allow' === ( $row['expected'] ?? '' ) ) ? __( 'Allow', 'handl-ai-connector-access-control' ) : __( 'Deny', 'handl-ai-connector-access-control' );
			$act   = ( 'allow' === ( $row['actual'] ?? '' ) ) ? __( 'Allow', 'handl-ai-connector-access-control' ) : __( 'Deny', 'handl-ai-connector-access-control' );
			echo '<li>';
			echo esc_html( Policy_Checks::check_label( $check, $plugins ) );
			echo ' — ';
			echo esc_html(
				sprintf(
					/* translators: 1: expected Allow/Deny, 2: actual Allow/Deny */
					__( 'expected %1$s, would be %2$s', 'handl-ai-connector-access-control' ),
					$exp,
					$act
				)
			);
			echo '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * @param array<string,array<string,mixed>> $plugins
	 */
	private function render_policy_checks_dashboard_line( array $plugins ): void {
		$failing = Policy_Checks::get_failing_dashboard();
		if ( empty( $failing ) ) {
			return;
		}
		// Drop rows that now pass under the live policy.
		$live    = Policy::get_policy();
		$still   = array();
		foreach ( $failing as $row ) {
			$check = isset( $row['check'] ) && is_array( $row['check'] ) ? $row['check'] : array();
			$eval  = Policy_Checks::evaluate_one( $check, $live );
			if ( empty( $eval['pass'] ) ) {
				$still[] = $eval;
			}
		}
		if ( empty( $still ) ) {
			Policy_Checks::clear_failing_dashboard();
			return;
		}
		Policy_Checks::set_failing_dashboard( $still );

		echo '<div class="notice notice-warning inline handl-aicac-policy-checks-failing" style="margin:12px 0;padding:8px 12px;">';
		echo '<p style="margin:0 0 6px;"><strong>' . esc_html__( 'Policy checks need attention', 'handl-ai-connector-access-control' ) . '</strong></p>';
		echo '<p class="description" style="margin:0 0 6px;">' . esc_html__( 'A saved change left one or more policy checks failing. Fix the rules or update the checks on the Rules tab.', 'handl-ai-connector-access-control' ) . '</p>';
		echo '<ul style="margin:0;padding-left:1.2em;">';
		foreach ( $still as $row ) {
			$check = isset( $row['check'] ) && is_array( $row['check'] ) ? $row['check'] : array();
			echo '<li>' . esc_html( Policy_Checks::check_label( $check, $plugins ) ) . '</li>';
		}
		echo '</ul>';
		$rules = self::screen_url( 'policy-tools' ) . '#handl-aicac-policy-checks';
		echo '<p style="margin:8px 0 0;"><a class="button button-small" href="' . esc_url( $rules ) . '">' . esc_html__( 'Open policy checks', 'handl-ai-connector-access-control' ) . '</a></p>';
		echo '</div>';
	}

	private function handle_policy_check_add(): void {
		$this->require_admin_mutation( 'handl_aicac_policy_check_add' );

		$check = Policy_Checks::sanitize_check(
			array(
				'plugin'   => isset( $_POST['handl_aicac_check_plugin'] ) ? wp_unslash( (string) $_POST['handl_aicac_check_plugin'] ) : '',
				'family'   => isset( $_POST['handl_aicac_check_family'] ) ? wp_unslash( (string) $_POST['handl_aicac_check_family'] ) : '',
				'tool'     => isset( $_POST['handl_aicac_check_tool'] ) ? wp_unslash( (string) $_POST['handl_aicac_check_tool'] ) : '',
				'expected' => isset( $_POST['handl_aicac_check_expected'] ) ? wp_unslash( (string) $_POST['handl_aicac_check_expected'] ) : 'deny',
				'label'    => isset( $_POST['handl_aicac_check_label'] ) ? wp_unslash( (string) $_POST['handl_aicac_check_label'] ) : '',
			)
		);

		$redirect = array(
			'page'            => 'handl-ai-connector-access-control',
			'handl_aicac_tab' => 'policy-tools',
		);
		if ( null === $check ) {
			wp_safe_redirect( self::redirect_url( $redirect ) );
			exit;
		}

		$all   = Policy_Checks::get_all();
		$all[] = $check;
		Policy_Checks::save_all( $all );

		$redirect['handl_aicac_checks_saved'] = '1';
		wp_safe_redirect( self::redirect_url( $redirect ) );
		exit;
	}

	private function handle_policy_check_delete(): void {
		$this->require_admin_mutation( 'handl_aicac_policy_check_delete' );

		$id = isset( $_POST['handl_aicac_check_id'] ) ? sanitize_key( wp_unslash( (string) $_POST['handl_aicac_check_id'] ) ) : '';
		$all = array();
		foreach ( Policy_Checks::get_all() as $check ) {
			if ( (string) $check['id'] !== $id ) {
				$all[] = $check;
			}
		}
		Policy_Checks::save_all( $all );

		wp_safe_redirect(
			self::redirect_url( array(
					'page'                     => 'handl-ai-connector-access-control',
					'handl_aicac_tab'          => 'rules',
					'handl_aicac_checks_saved' => '1',
				) )
		);
		exit;
	}

	private function handle_policy_checks_save_confirm(): void {
		$this->require_admin_mutation( 'handl_aicac_policy_checks_save_confirm' );

		$key     = Policy_Checks::preview_transient_key( get_current_user_id() );
		$pending = get_transient( $key );
		delete_transient( $key );

		$redirect = array(
			'page'            => 'handl-ai-connector-access-control',
			'handl_aicac_tab' => 'policy-tools',
		);

		if ( ! is_array( $pending ) || empty( $pending['policy'] ) || ! is_array( $pending['policy'] ) ) {
			wp_safe_redirect( self::redirect_url( $redirect ) );
			exit;
		}
		if ( empty( $_POST['handl_aicac_checks_override'] ) ) {
			// Re-show confirm.
			set_transient( $key, $pending, Policy_Checks::PREVIEW_TTL );
			$redirect['handl_aicac_checks_confirm'] = '1';
			wp_safe_redirect( self::redirect_url( $redirect ) );
			exit;
		}

		$policy = $pending['policy'];
		Policy::save_policy( $policy );
		$fails = isset( $pending['failures'] ) && is_array( $pending['failures'] ) ? $pending['failures'] : array();
		// Recompute against saved (sanitized) policy.
		$rep = Policy_Checks::evaluate_all( Policy::get_policy() );
		$fails = $rep['failures'];
		if ( ! empty( $fails ) ) {
			Policy_Checks::record_override_audit( $fails, 'manual' );
			Policy_Checks::after_policy_saved( Policy::get_policy(), $fails );
		} else {
			Policy_Checks::after_policy_saved( Policy::get_policy(), null );
		}

		wp_safe_redirect(
			self::redirect_url(
				array_merge( $redirect, array( 'settings-updated' => 'true' ) )
			)
		);
		exit;
	}

}
