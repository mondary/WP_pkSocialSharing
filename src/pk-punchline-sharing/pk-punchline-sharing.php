<?php
/**
 * Plugin Name: PK Punchline Sharing
 * Plugin URI: https://github.com/mondary/WP_PKSocialSharing
 * Description: Programme une punchline par jour et la publie sur LinkedIn en français et sur X en anglais.
 * Version: 2026.12.35
 * Author: cmondary
 * Author URI: https://github.com/mondary
 * Text Domain: pk-punchline-sharing
 * Requires at least: 6.0
 * Requires PHP: 7.4
 *
 * @package PK_Punchline_Sharing
 */

if (!defined('ABSPATH')) {
	exit;
}

define('PKP_VERSION', '2026.12.35');
define('PKP_FILE', __FILE__);
define('PKP_DIR', plugin_dir_path(__FILE__));
define('PKP_URL', plugin_dir_url(__FILE__));

require_once PKP_DIR . 'includes/class-pkp-store.php';
require_once PKP_DIR . 'includes/class-pkp-cpt.php';
require_once PKP_DIR . 'includes/class-pkp-translator.php';
require_once PKP_DIR . 'includes/class-pkp-linkedin.php';
require_once PKP_DIR . 'includes/class-pkp-x.php';
require_once PKP_DIR . 'includes/class-pkp-x-browser.php';
require_once PKP_DIR . 'includes/class-pkp-scheduler.php';
require_once PKP_DIR . 'includes/class-pkp-backup.php';
require_once PKP_DIR . 'includes/class-pkp-reflections.php';
require_once PKP_DIR . 'includes/class-pkp-rest.php';
require_once PKP_DIR . 'includes/class-pkp-admin.php';

/**
 * Bootstrap du plugin.
 */
final class PKP_Plugin {

	public static function init(): void {
		add_action('init', ['PKP_CPT', 'register']);
		add_action('init', ['PKP_Scheduler', 'maybe_schedule_cron']);
		add_filter('cron_schedules', ['PKP_Scheduler', 'cron_schedules']);
		add_action('transition_post_status', ['PKP_Scheduler', 'on_transition'], 10, 3);
		add_action('pkp_cron_tick', ['PKP_Scheduler', 'cron_tick']);
		add_action('pkp_publish_punchline', ['PKP_Scheduler', 'publish_scheduled']);
		add_action('pkp_daily_backup', ['PKP_Backup', 'cron']);
		add_action('admin_post_pkp_download_backup', ['PKP_Backup', 'download']);

		add_action('rest_api_init', ['PKP_REST', 'register_routes']);

		add_action('admin_menu', ['PKP_Admin', 'menu']);
		add_action('admin_init', ['PKP_Admin', 'handle_actions']);
		add_action('admin_enqueue_scripts', ['PKP_Admin', 'assets']);
		add_action('admin_notices', ['PKP_Admin', 'notices']);
		add_action('wp_ajax_pkp_preview_translate', ['PKP_Admin', 'ajax_preview_translate']);
		add_action('wp_ajax_pkp_preview_translate_full', ['PKP_Admin', 'ajax_preview_translate_full']);
		add_action('wp_ajax_pkp_move_punchline', ['PKP_Admin', 'ajax_move_punchline']);

		PKP_Reflections::init();
	}

	public static function activate(): void {
		PKP_Store::install_defaults();
		PKP_Store::import_from_old();
		PKP_Scheduler::schedule_cron();
		PKP_Backup::schedule();
		PKP_Backup::snapshot('activation');
		update_option('pkp_activated_at', time(), false);
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook('pkp_cron_tick');
		wp_clear_scheduled_hook('pkp_publish_punchline');
		PKP_Backup::unschedule();
	}
}

register_activation_hook(__FILE__, ['PKP_Plugin', 'activate']);
register_deactivation_hook(__FILE__, ['PKP_Plugin', 'deactivate']);

PKP_Plugin::init();
