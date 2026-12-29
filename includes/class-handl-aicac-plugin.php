<?php
/**
 * Main plugin bootstrap.
 *
 * @package HandL_AICAC
 */

namespace HandL\AICAC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {
	private static ?Plugin $instance = null;

	public const OPTION_KEY = 'handl_aicac_policy';
	public const LOG_OPTION_KEY = 'handl_aicac_recent_calls';

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new Plugin();
		}
		return self::$instance;
	}

	public function init(): void {
		self::migrate_legacy_options();

		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-clock.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-attribution.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-prompt-snapshot.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-operations.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cost.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cost-receipt.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-spend-threshold.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-budget.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-rate-cap.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-soft-deny.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-carpool.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-forecast.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-governance-coverage.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-usage-trends.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-daily-trends.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-provider-map.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-log-storage.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-log-retention.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-anomaly.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-latency.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-waiting-room.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-drift.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-went-ai.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-retry-storm.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-incident.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-siem.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-email-template.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-alert-health.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-webhook-delivery-log.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-alerts.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-alert-routing.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-alert-snooze.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-inbox-actions.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-access-request.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-weekly-report.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-monthly-report.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-governance-digest.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-model-force.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-shadow-ai.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-canary.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-keyscan.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-temp-allow.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-rule-notes.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-review-due.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-version-watch.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-dead-rules.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-new-plugin.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-quiet-hours.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-break-glass.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-freeze.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-seatbelt.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-pii-warn.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-mcp-gate.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-residency.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-policy.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-selftest.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-policy-simulator.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-policy-checks.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-onboarding.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-checklist.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-leads.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-policy-transfer.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-switch-import.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-presets.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-policy-packs.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-policy-backup.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-policy-snapshots.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-audit-export.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-audit-evidence.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-analytics.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-plugin-profile.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-plugin-chips.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-graduate.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-differentiator-messaging.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-pager.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-settings-search.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-caps.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-halt.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-admin.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-whats-new.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-network-admin.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-site-health.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-tamper.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-mu-guard.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-rest.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-share.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-dashboard-widget.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-adminbar.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-disclosure.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-badge.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-ai-json.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-llms-txt.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-user-quota.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-privacy-hooks.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-preflight-scan.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-chat-notify.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-threat-feed.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-rates-feed.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-demo-mode.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-why.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-first-deny.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-review-nudge.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-rescan-schedule.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-exit-interview.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-request-chat.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-outcome-replay.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-save-guard.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-offboard.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-dormant.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-provision.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-chargeback.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-recert.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-circuit-breaker.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-key-custody.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-my-ai.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-touched.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-aup.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-embargo.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-visitor.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-register.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-rollback.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-model-eol.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-spot-check.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-legal-hold.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-volume.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-carbon.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-train-exposure.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-ai-act.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-concentration.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-friction.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-drill.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-key-age.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-footprint.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-unattended.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-noise.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-succession.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-crosscheck.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-limbo.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-reconcile.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cron-pulse.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-sundial.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-witness.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-gatekeeper.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-doppelganger.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-tombstone.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-postcard.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-env-policy.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-sleepwalker.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-coach.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-welcome-back.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-dossier.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-chameleon.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-botwatch.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-dividend.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-coldcase.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-weather.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-manners.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-dejavu.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-fineprint.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-rush-hour.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-stowaway.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-snowflake.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-handshake.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-wallflower.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-chatterbox.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-rate-shock.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-deputy.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-relic.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-deny-receipt.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-roommates.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-luggage.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-detour.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-neighbors.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-understudy.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-taint.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-lookback.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-litmus.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-foyer.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-tripwire.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-optout.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-quarantine.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-phrasebook.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-prompter.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-toolbelt.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-prehistory.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-signpost.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-front-door.php';
		require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-vault.php';

		Policy::instance()->init();
		Latency::instance()->init();
		Waiting_Room::init();
		Break_Glass::init();
		Freeze::init();
		Seatbelt::init();
		Temp_Allow::instance()->init();
		New_Plugin::instance()->init();
		First_Deny::instance()->init();
		Soft_Deny::instance()->init();
		Carpool::instance()->init();
		Review_Nudge::instance()->init();
		Exit_Interview::instance()->init();
		Version_Watch::init();
		Dead_Rules::init();
		Alerts::instance()->init();
		Inbox_Actions::instance()->init();
		Access_Request::instance()->init();
		Weekly_Report::instance()->init();
		Monthly_Report::instance()->init();
		Governance_Digest::instance()->init();
		Policy_Backup::instance()->init();
		Log_Retention::instance()->init();
		Model_Force::instance()->init();
		Shadow_AI::instance()->init();
		Mcp_Gate::instance()->init();
		Canary::instance()->init();
		Keyscan::instance()->init();
		Preflight_Scan::instance()->init();
		Switch_Import::instance()->init();
		Admin::instance()->init();
		Whats_New::instance()->init();
		Network_Admin::instance()->init();
		Site_Health::instance()->init();
		Tamper::instance()->init();
		Mu_Guard::instance()->init();
		Rest::instance()->init();
		Share::instance()->init();
		Dashboard_Widget::instance()->init();
		Plugin_Chips::instance()->init();
		Adminbar::instance()->init();
		Disclosure::instance()->init();
		Badge::instance()->init();
		Ai_Json::instance()->init();
		Llms_Txt::instance()->init();
		User_Quota::instance()->init();
		Chat_Notify::init();
		Request_Chat::init();
		Threat_Feed::init();
		Demo_Mode::init();
		Why::init();
		Rescan_Schedule::init();
		Outcome_Replay::init();
		Save_Guard::init();
		Offboard::init();
		Dormant::init();
		Provision::init();
		Chargeback::init();
		Recert::init();
		Circuit_Breaker::init();
		Key_Custody::init();
		My_AI::init();
		Touched::init();
		Aup::init();
		Embargo::init();
		Visitor::init();
		Register::init();
		Rollback::init();
		Model_Eol::init();
		Spot_Check::init();
		Legal_Hold::init();
		Volume::init();
		Carbon::init();
		Train_Exposure::init();
		Ai_Act::init();
		Concentration::init();
		Friction::init();
		Drill::init();
		Key_Age::init();
		Footprint::init();
		Unattended::init();
		Noise::init();
		Succession::init();
		Crosscheck::init();
		Limbo::init();
		Reconcile::init();
		Cron_Pulse::init();
		Sundial::init();
		Witness::init();
		Gatekeeper::init();
		Doppelganger::init();
		Tombstone::init();
		Postcard::init();
		Env_Policy::init();
		Sleepwalker::init();
		Coach::init();
		Welcome_Back::init();
		Dossier::init();
		Chameleon::init();
		Botwatch::init();
		Dividend::init();
		Coldcase::init();
		Weather::init();
		Manners::init();
		Dejavu::init();
		Fineprint::init();
		Rush_Hour::init();
		Stowaway::init();
		Snowflake::init();
		Handshake::init();
		Wallflower::init();
		Chatterbox::init();
		Rate_Shock::init();
		Deputy::init();
		Relic::init();
		Deny_Receipt::init();
		Roommates::init();
		Luggage::init();
		Detour::init();
		Neighbors::init();
		Understudy::init();
		Taint::init();
		Lookback::init();
		Litmus::init();
		Foyer::init();
		Tripwire::init();
		Optout::init();
		Quarantine::init();
		Phrasebook::init();
		Prompter::init();
		Toolbelt::init();
		Prehistory::init();
		Signpost::init();
		Vault::init();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli.php';
			require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-audit.php';
			require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-policy-apply.php';
			require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-break-glass.php';
			require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-freeze.php';
			require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-selftest.php';
			require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-hardened.php';
			require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-retry-storm.php';
			require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-siem.php';
			require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-residency.php';
			require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-rate-cap.php';
			require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-rescan.php';
			require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-threat-feed.php';
			require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-latency.php';
			require_once HANDL_AICAC_DIR . '/includes/class-handl-aicac-cli-user-quota.php';
			CLI::register();
			CLI_Audit::register();
			CLI_Policy_Apply::register();
			CLI_Break_Glass::register();
			CLI_Freeze::register();
			CLI_Selftest::register();
			CLI_Hardened::register();
			CLI_Retry_Storm::register();
			CLI_Siem::register();
			CLI_Residency::register();
			CLI_Rate_Cap::register();
			CLI_Rescan::register();
			CLI_Threat_Feed::register();
			CLI_Latency::register();
			CLI_User_Quota::register();
		}
	}

	/**
	 * Copy options saved under previous plugin slugs when upgrading.
	 */
	private static function migrate_legacy_options(): void {
		// From previous rename: "HandL AI Gate".
		$legacy_policy = get_option( 'handl_aigate_policy', null );
		if ( is_array( $legacy_policy ) ) {
			$current = get_option( self::OPTION_KEY, null );
			if ( null === $current || false === $current ) {
				update_option( self::OPTION_KEY, $legacy_policy, false );
			}
			delete_option( 'handl_aigate_policy' );
		}

		$legacy_log = get_option( 'handl_aigate_recent_calls', null );
		if ( null !== $legacy_log ) {
			$current_log = get_option( self::LOG_OPTION_KEY, null );
			if ( null === $current_log || false === $current_log ) {
				update_option(
					self::LOG_OPTION_KEY,
					is_array( $legacy_log ) ? $legacy_log : array(),
					false
				);
			}
			delete_option( 'handl_aigate_recent_calls' );
		}

		// From original submission: "AI Not".
		$legacy_policy = get_option( 'ai_not_policy', null );
		if ( is_array( $legacy_policy ) ) {
			$current = get_option( self::OPTION_KEY, null );
			if ( null === $current || false === $current ) {
				update_option( self::OPTION_KEY, $legacy_policy, false );
			}
			delete_option( 'ai_not_policy' );
		}

		$legacy_log = get_option( 'ai_not_recent_calls', null );
		if ( null !== $legacy_log ) {
			$current_log = get_option( self::LOG_OPTION_KEY, null );
			if ( null === $current_log || false === $current_log ) {
				update_option(
					self::LOG_OPTION_KEY,
					is_array( $legacy_log ) ? $legacy_log : array(),
					false
				);
			}
			delete_option( 'ai_not_recent_calls' );
		}
	}
}
