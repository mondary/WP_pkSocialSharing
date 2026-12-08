<?php
/**
 * Désinstallation : on retire les options et les tâches planifiées.
 * Les punchlines sont conservées (données éditoriales).
 *
 * @package PK_Punchline_Sharing
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
	exit;
}

delete_option('pkpunchline_options');
delete_option('pkpunchline_log');
delete_option('pkp_activated_at');

wp_clear_scheduled_hook('pkp_cron_tick');
wp_clear_scheduled_hook('pkp_publish_punchline');
wp_clear_scheduled_hook('pkp_daily_backup');
