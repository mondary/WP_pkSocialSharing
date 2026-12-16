<?php
/**
 * Administration : calendrier, édition, réglages.
 *
 * @package PK_Punchline_Sharing
 */

if (!defined('ABSPATH')) {
	exit;
}

final class PKP_Admin {

	public static function menu(): void {
		add_menu_page(
			'WP PK Punchline',
			'WP PK Punchline',
			'manage_options',
			'pk-punchline',
			[__CLASS__, 'render_calendar'],
			'dashicons-format-quote',
			26
		);
		add_submenu_page('pk-punchline', 'Calendrier', 'Calendrier', 'manage_options', 'pk-punchline', [__CLASS__, 'render_calendar']);
		add_submenu_page(null, 'Punchline', 'Punchline', 'manage_options', 'pk-punchline-edit', [__CLASS__, 'render_edit']);
		add_submenu_page('pk-punchline', 'Réglages', 'Réglages', 'manage_options', 'pk-punchline-settings', [__CLASS__, 'render_settings']);
	}

	public static function assets(string $hook): void {
		if (strpos($hook, 'pk-punchline') === false) {
			return;
		}
		wp_enqueue_style('pkp-admin', PKP_URL . 'assets/admin.css', [], PKP_VERSION);
		wp_enqueue_script('pkp-admin', PKP_URL . 'assets/admin.js', [], PKP_VERSION, true);
	}

	public static function notices(): void {
		$page = isset($_GET['page']) ? sanitize_text_field(wp_unslash((string) $_GET['page'])) : '';
		if (strpos($page, 'pk-punchline') !== 0) {
			return;
		}
		$flash = self::get_flash();
		if (!$flash) {
			return;
		}
		$type = $flash['type'] === 'error' ? 'error' : ($flash['type'] === 'warn' ? 'warning' : 'success');
		echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html((string) $flash['msg']) . '</p></div>';
	}

	private static function flash(string $type, string $message): void {
		set_transient('pkp_flash_' . get_current_user_id(), ['type' => $type, 'msg' => $message], 120);
	}

	private static function get_flash(): array {
		$key = 'pkp_flash_' . get_current_user_id();
		$flash = get_transient($key);
		delete_transient($key);
		return is_array($flash) ? $flash : [];
	}

	private static function redirect(string $page, array $args = []): void {
		$url = add_query_arg(array_merge(['page' => $page], $args), admin_url('admin.php'));
		wp_safe_redirect($url);
		exit;
	}

	// =====================================================================
	// Actions
	// =====================================================================

	public static function handle_actions(): void {
		if (!current_user_can('manage_options')) {
			return;
		}
		$actions = [
			'pkp_save' => 'handle_save',
			'pkp_duplicate' => 'handle_duplicate',
			'pkp_delete' => 'handle_delete',
			'pkp_retry' => 'handle_retry',
			'pkp_publish_now' => 'handle_publish_now',
			'pkp_settings' => 'handle_settings',
			'pkp_clear_log' => 'handle_clear_log',
		];
		foreach ($actions as $action => $method) {
			add_action('admin_post_' . $action, [__CLASS__, $method]);
		}
	}

	private static function handle_save(): void {
		check_admin_referer('pkp_save');
		$id = (int) ($_POST['id'] ?? 0);
		$text_fr = sanitize_textarea_field(wp_unslash((string) ($_POST['text_fr'] ?? '')));
		$text_en = sanitize_textarea_field(wp_unslash((string) ($_POST['text_en'] ?? '')));
		$date = sanitize_text_field(wp_unslash((string) ($_POST['date'] ?? '')));
		$time = sanitize_text_field(wp_unslash((string) ($_POST['time'] ?? '')));
		$image_id = (int) ($_POST['image_id'] ?? 0);
		$remove_image = !empty($_POST['remove_image']);
		$uploaded_image_id = 0;

		if (!empty($_FILES['pkp_image']['name']) && !empty($_FILES['pkp_image']['tmp_name'])) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$upload = media_handle_upload('pkp_image', 0);
			if (is_wp_error($upload)) {
				self::flash('error', 'Image : ' . $upload->get_error_message());
				self::redirect('pk-punchline-edit', $id > 0 ? ['id' => $id] : []);
			}
			$uploaded_image_id = (int) $upload;
		}

		if (trim($text_fr) === '') {
			self::flash('error', 'La punchline FR est vide.');
			self::redirect('pk-punchline-edit', $id > 0 ? ['id' => $id] : []);
		}

		if ($id > 0) {
			$post = get_post($id);
			if (!$post || $post->post_type !== PKP_CPT::TYPE) {
				self::flash('error', 'Punchline introuvable.');
				self::redirect('pk-punchline');
			}
			wp_update_post([
				'ID' => $id,
				'post_content' => $text_fr,
				'post_title' => wp_trim_words($text_fr, 14, '…'),
			]);
			if ($remove_image) {
				delete_post_thumbnail($id);
				delete_post_meta($id, PKP_CPT::META_IMAGE_ID);
			} elseif ($uploaded_image_id > 0) {
				set_post_thumbnail($id, $uploaded_image_id);
				update_post_meta($id, PKP_CPT::META_IMAGE_ID, $uploaded_image_id);
			} elseif ($image_id > 0) {
				set_post_thumbnail($id, $image_id);
				update_post_meta($id, PKP_CPT::META_IMAGE_ID, $image_id);
			}
			$current_en = PKP_CPT::en($id);
			if ($text_en !== $current_en) {
				update_post_meta($id, PKP_CPT::META_TEXT_EN, $text_en);
				update_post_meta($id, PKP_CPT::META_TEXT_EN_AUTO, 0);
				delete_post_meta($id, PKP_CPT::META_X_TEXT_HASH);
			}
			$translated = false;
			if (!empty($_POST['pkp_do_translate'])) {
				$tr = PKP_Translator::translate($text_fr, 0);
				if (is_wp_error($tr)) {
					self::flash('error', 'Traduction : ' . $tr->get_error_message());
					self::redirect('pk-punchline-edit', ['id' => $id]);
				}
				update_post_meta($id, PKP_CPT::META_TEXT_EN, $tr);
				update_post_meta($id, PKP_CPT::META_TEXT_EN_AUTO, 1);
				update_post_meta($id, PKP_CPT::META_X_TEXT_HASH, md5($text_fr));
				$translated = true;
			}
			if ($post->post_status !== 'publish' && $date !== '') {
				$res = PKP_Scheduler::reschedule($id, $date, $time);
				if (is_wp_error($res)) {
					self::flash('error', $res->get_error_message());
					self::redirect('pk-punchline-edit', ['id' => $id]);
				}
			}
			update_post_meta($id, PKP_Reflections::META_SITE_PUBLISH, !empty($_POST['site_publish']) ? 1 : 0);
			if (PKP_Reflections::enabled()) {
				PKP_Reflections::sync($id);
			}
			self::flash('success', $translated ? 'Punchline enregistrée et traduction complète EN mise à jour.' : 'Punchline enregistrée.');
			self::redirect('pk-punchline-edit', ['id' => $id]);
		}

		$res = PKP_Scheduler::create([
			'text_fr' => $text_fr,
			'text_en' => $text_en,
			'date' => $date,
			'time' => $time,
			'source' => 'manual',
			'image_id' => $uploaded_image_id > 0 ? $uploaded_image_id : $image_id,
		]);
		if (is_wp_error($res)) {
			$data = $res->get_error_data();
			$next = is_array($data) ? ($data['next'] ?? null) : null;
			set_transient('pkp_draft_' . get_current_user_id(), [
				'text_fr' => $text_fr,
				'text_en' => $text_en,
				'date' => is_array($next) ? (string) ($next['date'] ?? '') : $date,
				'time' => is_array($next) ? (string) ($next['time'] ?? '') : $time,
				'image_id' => $uploaded_image_id > 0 ? $uploaded_image_id : $image_id,
			], 300);
			self::flash('error', $res->get_error_message());
			self::redirect('pk-punchline-edit');
		}
		update_post_meta((int) $res['id'], PKP_Reflections::META_SITE_PUBLISH, !empty($_POST['site_publish']) ? 1 : 0);
		self::flash('success', 'Punchline programmée le ' . $res['date'] . ' à ' . $res['time'] . '.');
		self::redirect('pk-punchline-edit', ['id' => (int) $res['id']]);
	}

	/**
	 * Réseaux cochés par défaut pour une duplication : pour une punchline déjà
	 * publiée, on ne repropose que les réseaux non publiés (ex. X seul).
	 *
	 * @return string[]
	 */
	private static function duplicate_default_networks(int $id): array {
		if (get_post_status($id) !== 'publish') {
			return ['linkedin', 'x'];
		}
		$networks = [];
		if (PKP_CPT::network_status($id, 'linkedin') !== 'ok') {
			$networks[] = 'linkedin';
		}
		if (PKP_CPT::network_status($id, 'x') !== 'ok') {
			$networks[] = 'x';
		}
		return $networks ?: ['linkedin', 'x'];
	}

	private static function network_labels(array $networks): string {
		$labels = [];
		if (in_array('linkedin', $networks, true)) {
			$labels[] = 'LinkedIn';
		}
		if (in_array('x', $networks, true)) {
			$labels[] = 'X';
		}
		return implode(' + ', $labels);
	}

	private static function handle_duplicate(): void {
		check_admin_referer('pkp_duplicate');
		$id = (int) ($_POST['id'] ?? 0);
		$post = get_post($id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE || $post->post_status === 'trash') {
			self::flash('error', 'Punchline introuvable.');
			self::redirect('pk-punchline');
		}
		$raw_networks = isset($_POST['networks']) && is_array($_POST['networks']) ? wp_unslash($_POST['networks']) : [];
		$networks = [];
		foreach ($raw_networks as $raw_network) {
			$network = sanitize_key((string) $raw_network);
			if (in_array($network, ['linkedin', 'x'], true)) {
				$networks[] = $network;
			}
		}
		$networks = array_values(array_unique($networks));
		if (!$networks) {
			self::flash('error', 'Choisis au moins un réseau pour la copie.');
			self::redirect('pk-punchline-edit', ['id' => $id]);
		}
		$slot = PKP_Scheduler::next_free_slot();
		if (is_wp_error($slot)) {
			self::flash('error', $slot->get_error_message());
			self::redirect('pk-punchline-edit', ['id' => $id]);
		}
		$res = PKP_Scheduler::create([
			'text_fr' => PKP_CPT::fr($id),
			'text_en' => PKP_CPT::en($id),
			'date' => $slot['date'],
			'time' => $slot['time'],
			'source' => 'duplicate',
			'subject' => (string) get_post_meta($id, PKP_CPT::META_EMAIL_SUBJECT, true),
			'image_id' => PKP_CPT::image_id($id),
		]);
		if (is_wp_error($res)) {
			self::flash('error', $res->get_error_message());
			self::redirect('pk-punchline-edit', ['id' => $id]);
		}
		$new_id = (int) $res['id'];
		if (!in_array('linkedin', $networks, true)) {
			update_post_meta($new_id, PKP_CPT::META_LI_STATUS, 'disabled');
		}
		if (!in_array('x', $networks, true)) {
			update_post_meta($new_id, PKP_CPT::META_X_STATUS, 'disabled');
		}
		$labels = self::network_labels($networks);
		PKP_Store::log('Punchline #' . $new_id . ' dupliquée depuis #' . $id . ' (' . $labels . ').');
		self::flash('success', 'Punchline dupliquée et programmée le ' . $res['date'] . ' à ' . $res['time'] . ' (' . $labels . ').');
		self::redirect('pk-punchline-edit', ['id' => $new_id]);
	}

	private static function handle_delete(): void {
		check_admin_referer('pkp_delete');
		$id = (int) ($_POST['id'] ?? 0);
		$post = get_post($id);
		if ($post && $post->post_type === PKP_CPT::TYPE) {
			wp_clear_scheduled_hook(PKP_Scheduler::SINGLE_HOOK, [$id]);
			wp_trash_post($id);
			self::flash('success', 'Punchline supprimée.');
		}
		self::redirect('pk-punchline');
	}

	private static function handle_retry(): void {
		check_admin_referer('pkp_retry');
		$id = (int) ($_POST['id'] ?? 0);
		$network = sanitize_key((string) ($_POST['network'] ?? ''));
		$res = PKP_Scheduler::retry_network($id, $network);
		if (is_wp_error($res)) {
			self::flash('error', $res->get_error_message());
		} else {
			$status = PKP_CPT::network_status($id, $network);
			if ($status === 'ok') {
				self::flash('success', 'Relance ' . ($network === 'linkedin' ? 'LinkedIn' : 'X') . ' réussie.');
			} elseif (in_array($status, ['pending', 'sending'], true)) {
				self::flash('success', 'Relance ' . ($network === 'linkedin' ? 'LinkedIn' : 'X') . ' mise en file d’attente pour le runner navigateur.');
			} else {
				$error = PKP_CPT::share_error($id, $network);
				self::flash('error', 'Relance ' . ($network === 'linkedin' ? 'LinkedIn' : 'X') . ' échouée' . ($error !== '' ? ' : ' . $error : '.'));
			}
		}
		self::redirect('pk-punchline-edit', ['id' => $id]);
	}

	private static function handle_publish_now(): void {
		check_admin_referer('pkp_publish_now');
		$id = (int) ($_POST['id'] ?? 0);
		$res = PKP_Scheduler::publish_now($id);
		if (is_wp_error($res)) {
			self::flash('error', $res->get_error_message());
		} else {
			self::flash('success', 'Punchline publiée maintenant. Vérifie les statuts réseau ci-dessous.');
		}
		self::redirect('pk-punchline-edit', ['id' => $id]);
	}

	private static function handle_settings(): void {
		check_admin_referer('pkp_settings');
		$tab = sanitize_key((string) ($_POST['tab'] ?? 'reseaux'));
		$post = isset($_POST['pkp']) && is_array($_POST['pkp']) ? wp_unslash($_POST['pkp']) : [];
		$do = sanitize_key((string) ($_POST['pkp_do'] ?? 'save'));

		if ($do === 'import') {
			$count = PKP_Store::import_from_old();
			if ($count > 0) {
				self::flash('success', $count . ' réglage(s) importé(s) depuis PK SocialSharing.');
			} else {
				self::flash('warn', 'Aucune valeur à importer depuis PK SocialSharing.');
			}
			self::redirect('pk-punchline-settings', ['tab' => 'reseaux']);
		}
		if ($do === 'autonomous') {
			$count = PKP_Store::make_autonomous();
			if ($count > 0) {
				self::flash('success', $count . ' réglage(s) copié(s). Le plugin est maintenant autonome.');
			} else {
				self::flash('success', 'Le plugin est déjà autonome : toutes les clés utiles sont stockées localement.');
			}
			self::redirect('pk-punchline-settings', ['tab' => 'reseaux']);
		}
		if ($do === 'sync_reflections') {
			$count = PKP_Reflections::sync_all_published();
			self::flash('success', $count . ' réflexion(s) synchronisée(s) sur le site.');
			self::redirect('pk-punchline-settings', ['tab' => 'reflexions']);
		}
		if ($do === 'purge_reflections') {
			$res = PKP_Reflections::purge_all();
			self::flash('success', 'Section Réflexions supprimée : ' . (int) $res['reflections'] . ' page(s), ' . (int) $res['flags'] . ' marqueur(s).');
			self::redirect('pk-punchline-settings', ['tab' => 'reflexions']);
		}
		if ($do === 'generate_x_token') {
			try {
				$token = bin2hex(random_bytes(24));
			} catch (Throwable $e) {
				$token = wp_generate_password(48, false, false);
			}
			PKP_Store::update(['x_browser_runner_token' => $token]);
			PKP_Store::log('Token runner X généré.');
			self::flash('success', 'Token runner X généré. Copie-le dans ~/.config/pk-punchline-x-runner.json.');
			self::redirect('pk-punchline-settings', ['tab' => 'reseaux']);
		}
		if ($do === 'backup_now') {
			$res = PKP_Backup::snapshot('manual');
			if (is_wp_error($res)) {
				self::flash('error', 'Backup : ' . $res->get_error_message());
			} else {
				self::flash('success', 'Backup créé : ' . $res['filename'] . ' (' . $res['count'] . ' punchlines).');
			}
			self::redirect('pk-punchline-settings', ['tab' => 'backup']);
		}
		if ($do === 'test_linkedin') {
			$res = PKP_LinkedIn::test();
			self::flash(is_wp_error($res) ? 'error' : 'success', is_wp_error($res) ? $res->get_error_message() : 'LinkedIn OK : ' . $res);
			self::redirect('pk-punchline-settings', ['tab' => 'reseaux']);
		}
		if ($do === 'test_x') {
			$res = PKP_X::test();
			self::flash(is_wp_error($res) ? 'error' : 'success', is_wp_error($res) ? $res->get_error_message() : 'X OK : ' . $res);
			self::redirect('pk-punchline-settings', ['tab' => 'reseaux']);
		}
		if ($do === 'test_translate') {
			$res = PKP_Translator::test();
			self::flash(is_wp_error($res) ? 'error' : 'success', is_wp_error($res) ? $res->get_error_message() : 'Traduction OK : ' . $res);
			self::redirect('pk-punchline-settings', ['tab' => 'traduction']);
		}

		$patch = [];

		$string_keys = [
			'linkedin_author_urn', 'linkedin_visibility', 'linkedin_version',
			'linkedin_client_id', 'x_api_key', 'x_browser_runner_token',
			'translate_gemini_model', 'translate_mymemory_email',
		];
		foreach ($string_keys as $key) {
			if (array_key_exists($key, $post)) {
				$patch[$key] = sanitize_text_field((string) $post[$key]);
			}
		}
		if (array_key_exists('x_browser_runner_token', $patch)) {
			$patch['x_browser_runner_token'] = preg_replace('/[^a-zA-Z0-9]/', '', (string) $patch['x_browser_runner_token']);
		}

		$secret_keys = [
			'linkedin_access_token', 'linkedin_client_secret', 'linkedin_refresh_token',
			'x_api_secret', 'x_access_token', 'x_access_token_secret',
			'translate_gemini_key', 'translate_deepl_key', 'translate_opencode_key',
		];
		foreach ($secret_keys as $key) {
			if (!empty($post[$key])) {
				$patch[$key] = trim((string) $post[$key]);
			}
		}

		if ($tab === 'reseaux') {
			$patch['linkedin_enabled'] = empty($post['linkedin_enabled']) ? 0 : 1;
			$patch['x_enabled'] = empty($post['x_enabled']) ? 0 : 1;
			$patch['x_browser_enabled'] = empty($post['x_browser_enabled']) ? 0 : 1;
		}

		if (array_key_exists('translate_provider', $post)) {
			$provider = sanitize_key((string) $post['translate_provider']);
			$allowed = ['', 'none', 'gemini', 'deepl', 'mymemory', 'opencode'];
			$patch['translate_provider'] = in_array($provider, $allowed, true) ? $provider : '';
		}
		if ($tab === 'traduction') {
			$patch['translate_deepl_free'] = empty($post['translate_deepl_free']) ? 0 : 1;
		}
		if (array_key_exists('slots', $post)) {
			$raw = sanitize_textarea_field((string) $post['slots']);
			$lines = preg_split('/[\s,;]+/', $raw) ?: [];
			$slots = [];
			foreach ($lines as $line) {
				if (preg_match('/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/', trim($line))) {
					$slots[] = str_pad(trim($line), 5, '0', STR_PAD_LEFT);
				}
			}
			$slots = array_values(array_unique($slots));
			sort($slots);
			$patch['slots'] = implode("\n", $slots ?: ['10:00', '11:00', '12:00', '13:00', '14:00']);
		}
		if ($tab === 'planification') {
			$patch['one_per_day'] = empty($post['one_per_day']) ? 0 : 1;
			$patch['log_enabled'] = empty($post['log_enabled']) ? 0 : 1;
			$patch['dry_run'] = empty($post['dry_run']) ? 0 : 1;
		}
		if ($tab === 'reflexions') {
			$new_enabled = empty($post['site_reflections_enabled']) ? 0 : 1;
			if ($new_enabled !== (int) PKP_Store::effective('site_reflections_enabled')) {
				update_option(PKP_Reflections::OPTION_FLUSH, 1, false);
			}
			$patch['site_reflections_enabled'] = $new_enabled;
		}
		foreach (['days_ahead', 'retry_minutes', 'max_attempts', 'linkedin_max_chars', 'x_max_chars'] as $num_key) {
			if (array_key_exists($num_key, $post)) {
				$patch[$num_key] = max(1, (int) $post[$num_key]);
			}
		}

		PKP_Store::update($patch);
		PKP_Store::log('Réglages enregistrés (onglet ' . $tab . ').');
		self::flash('success', 'Réglages enregistrés.');
		self::redirect('pk-punchline-settings', ['tab' => $tab]);
	}

	private static function handle_clear_log(): void {
		check_admin_referer('pkp_clear_log');
		PKP_Store::clear_log();
		self::flash('success', 'Journal vidé.');
		self::redirect('pk-punchline-settings', ['tab' => 'journal']);
	}

	/**
	 * AJAX : traduit le texte FR pour l'aperçu X, sans enregistrer la punchline.
	 */
	public static function ajax_preview_translate(): void {
		check_ajax_referer('pkp_preview');
		if (!current_user_can('manage_options')) {
			wp_send_json_error(['message' => 'Accès refusé.'], 403);
		}
		$text = sanitize_textarea_field(wp_unslash((string) ($_POST['text'] ?? '')));
		if (trim($text) === '') {
			wp_send_json_error(['message' => 'Texte vide.'], 400);
		}
		$max = max(20, (int) PKP_Store::effective('x_max_chars'));
		$res = PKP_Translator::translate($text, $max - 5);
		if (is_wp_error($res)) {
			wp_send_json_error(['message' => $res->get_error_message()], 422);
		}
		wp_send_json_success([
			'text' => $res,
			'length' => function_exists('mb_strlen') ? mb_strlen($res) : strlen($res),
		]);
	}

	/**
	 * AJAX : traduction complète FR → EN (pour un thread), sans budget 280.
	 */
	public static function ajax_preview_translate_full(): void {
		check_ajax_referer('pkp_preview');
		if (!current_user_can('manage_options')) {
			wp_send_json_error(['message' => 'Accès refusé.'], 403);
		}
		$text = sanitize_textarea_field(wp_unslash((string) ($_POST['text'] ?? '')));
		if (trim($text) === '') {
			wp_send_json_error(['message' => 'Texte vide.'], 400);
		}
		$res = PKP_Translator::translate($text, 0);
		if (is_wp_error($res)) {
			wp_send_json_error(['message' => $res->get_error_message()], 422);
		}
		wp_send_json_success([
			'text' => $res,
			'length' => function_exists('mb_strlen') ? mb_strlen($res) : strlen($res),
		]);
	}

	/**
	 * AJAX : déplace une punchline programmée vers une autre date depuis le calendrier.
	 */
	public static function ajax_move_punchline(): void {
		check_ajax_referer('pkp_calendar_move', 'nonce');
		if (!current_user_can('manage_options')) {
			wp_send_json_error(['message' => 'Accès refusé.'], 403);
		}
		$id = (int) ($_POST['id'] ?? 0);
		$date = sanitize_text_field(wp_unslash((string) ($_POST['date'] ?? '')));
		if ($id <= 0 || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $date)) {
			wp_send_json_error(['message' => 'Punchline ou date invalide.'], 400);
		}
		$post = get_post($id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE) {
			wp_send_json_error(['message' => 'Punchline introuvable.'], 404);
		}
		$res = PKP_Scheduler::move_to_date($id, $date);
		if (is_wp_error($res)) {
			wp_send_json_error(['message' => $res->get_error_message()], 409);
		}
		$pretty_date = wp_date('j F Y', strtotime($res['date'] . ' 12:00:00'));
		if (!$pretty_date) {
			$pretty_date = $res['date'];
		}
		if (!empty($res['swapped_with'])) {
			$pretty_from = wp_date('j F Y', strtotime($res['swapped_date'] . ' 12:00:00'));
			if (!$pretty_from) {
				$pretty_from = $res['swapped_date'];
			}
			$message = 'Punchlines échangées : déplacée au ' . $pretty_date . ' à ' . $res['time'] . ', celle du ' . $pretty_from . ' prend sa place.';
		} else {
			$message = 'Punchline déplacée au ' . $pretty_date . ' à ' . $res['time'] . '.';
		}
		self::flash('success', $message);
		wp_send_json_success([
			'message' => $message,
			'id' => $id,
			'date' => $res['date'],
			'time' => $res['time'],
			'swapped_with' => (int) ($res['swapped_with'] ?? 0),
			'month' => substr($res['date'], 0, 7),
		]);
	}

	// =====================================================================
	// Calendrier
	// =====================================================================

	public static function render_calendar(): void {
		if (!current_user_can('manage_options')) {
			return;
		}
		$tz = function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('UTC');
		$month = isset($_GET['month']) ? sanitize_text_field(wp_unslash((string) $_GET['month'])) : current_time('Y-m');
		if (!preg_match('/^[0-9]{4}-[0-9]{2}$/', $month)) {
			$month = current_time('Y-m');
		}
		$first = new DateTimeImmutable($month . '-01', $tz);
		$last = $first->modify('last day of this month');
		$prev = $first->modify('-1 month')->format('Y-m');
		$next = $first->modify('+1 month')->format('Y-m');
		$items = self::query_between($first->format('Y-m-d 00:00:00'), $last->format('Y-m-d 23:59:59'));
		$by_day = [];
		$has_future = false;
		foreach ($items as $id) {
			$day = get_post_time('Y-m-d', false, $id);
			$by_day[$day][] = $id;
			if (get_post_status($id) === 'future') {
				$has_future = true;
			}
		}
		$counts = PKP_Scheduler::counts();
		$next_slot = PKP_Scheduler::next_free_slot();
		$grid_start = $first->modify('monday this week');
		$grid_end = $last->modify('sunday this week');
		$today = current_time('Y-m-d');
		$month_label = wp_date('F Y', $first->getTimestamp());
		$view = isset($_GET['view']) ? sanitize_key(wp_unslash((string) $_GET['view'])) : 'calendar';
		if (!in_array($view, ['calendar', 'upcoming', 'published'], true)) {
			$view = 'calendar';
		}
		$pub_month = isset($_GET['pub_month']) ? sanitize_text_field(wp_unslash((string) $_GET['pub_month'])) : current_time('Y-m');
		if (!preg_match('/^[0-9]{4}-[0-9]{2}$/', $pub_month)) {
			$pub_month = current_time('Y-m');
		}
		$pub_page = isset($_GET['pub_page']) ? max(1, (int) $_GET['pub_page']) : 1;
		$future_total = (int) wp_count_posts(PKP_CPT::TYPE)->future;
		$published_total = (int) wp_count_posts(PKP_CPT::TYPE)->publish;
		?>
		<div class="wrap pkp-wrap">
			<h1 class="wp-heading-inline">WP PK Punchline <span class="pkp-version">v<?php echo esc_html(PKP_VERSION); ?></span></h1>
			<a href="<?php echo esc_url(admin_url('edit.php?page=scheduled-posts-calendar')); ?>" class="page-title-action">← Calendrier éditorial</a>
			<a href="<?php echo esc_url(admin_url('admin.php?page=pk-punchline-edit')); ?>" class="page-title-action">Ajouter une punchline</a>
			<hr class="wp-header-end">

			<div class="pkp-cards">
				<div class="pkp-card">
					<span class="pkp-card-label">Prochaine punchline</span>
					<strong class="pkp-card-value">
						<?php
						if (is_wp_error($next_slot)) {
							echo '—';
						} else {
							echo esc_html(wp_date('l j F', strtotime($next_slot['date'] . ' 12:00:00')) . ' à ' . $next_slot['time']);
						}
						?>
					</strong>
				</div>
				<div class="pkp-card">
					<span class="pkp-card-label">Programmées</span>
					<strong class="pkp-card-value"><?php echo esc_html((string) $counts['future']); ?></strong>
				</div>
				<div class="pkp-card">
					<span class="pkp-card-label">Publiées ce mois</span>
					<strong class="pkp-card-value"><?php echo esc_html((string) $counts['published_month']); ?></strong>
				</div>
				<div class="pkp-card">
					<span class="pkp-card-label">Échecs à traiter</span>
					<strong class="pkp-card-value <?php echo $counts['errors'] > 0 ? 'is-bad' : ''; ?>"><?php echo esc_html((string) $counts['errors']); ?></strong>
				</div>
			</div>

			<div class="pkp-health">
				<span class="pkp-health-item">LinkedIn <span class="pkp-badge pkp-badge--<?php echo PKP_LinkedIn::ready() ? 'ok' : 'bad'; ?>"><?php echo PKP_LinkedIn::ready() ? 'Prêt' : 'À configurer'; ?></span> <small><?php echo esc_html(PKP_LinkedIn::label()); ?></small></span>
				<span class="pkp-health-item">X <span class="pkp-badge pkp-badge--<?php echo PKP_X::ready() ? 'ok' : 'bad'; ?>"><?php echo PKP_X::ready() ? 'Prêt' : 'À configurer'; ?></span> <small><?php echo esc_html(PKP_X::label()); ?></small></span>
				<span class="pkp-health-item">Traduction <span class="pkp-badge pkp-badge--<?php echo PKP_Translator::ready() ? 'ok' : 'bad'; ?>"><?php echo PKP_Translator::ready() ? 'Prêt' : 'À configurer'; ?></span> <small><?php echo esc_html(PKP_Translator::label()); ?></small></span>
				<?php if ((int) PKP_Store::effective('dry_run') === 1) : ?>
					<span class="pkp-badge pkp-badge--warn">Dry-run</span>
				<?php endif; ?>
				<a class="pkp-health-link" href="<?php echo esc_url(admin_url('admin.php?page=pk-punchline-settings')); ?>">Configurer</a>
			</div>

			<nav class="nav-tab-wrapper pkp-view-tabs" aria-label="Vues du calendrier">
				<a class="nav-tab <?php echo $view === 'calendar' ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url(admin_url('admin.php?page=pk-punchline&view=calendar&month=' . $month)); ?>">Calendrier</a>
				<a class="nav-tab <?php echo $view === 'upcoming' ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url(admin_url('admin.php?page=pk-punchline&view=upcoming')); ?>">Prochaines punchlines <span class="pkp-tab-count"><?php echo esc_html((string) $future_total); ?></span></a>
				<a class="nav-tab <?php echo $view === 'published' ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url(admin_url('admin.php?page=pk-punchline&view=published&pub_month=' . $pub_month)); ?>">Dernières publiées <span class="pkp-tab-count"><?php echo esc_html((string) $published_total); ?></span></a>
			</nav>

			<?php if ($view === 'calendar') : ?>
			<div class="pkp-calendar-nav">
				<a class="button" href="<?php echo esc_url(admin_url('admin.php?page=pk-punchline&view=calendar&month=' . $prev)); ?>">&larr; Précédent</a>
				<strong class="pkp-calendar-title"><?php echo esc_html(ucfirst($month_label)); ?></strong>
				<a class="button" href="<?php echo esc_url(admin_url('admin.php?page=pk-punchline&view=calendar&month=' . $next)); ?>">Suivant &rarr;</a>
				<a class="button button-link" href="<?php echo esc_url(admin_url('admin.php?page=pk-punchline&view=calendar')); ?>">Aujourd’hui</a>
			</div>

			<?php if ($has_future) : ?>
				<p class="pkp-calendar-hint">Glissez une punchline programmée sur une autre date pour la reprogrammer. Sur un jour déjà occupé, les deux punchlines échangent leur date.</p>
			<?php endif; ?>
			<div class="pkp-calendar-feedback" aria-live="polite" hidden></div>
			<table class="pkp-calendar" data-move-nonce="<?php echo esc_attr(wp_create_nonce('pkp_calendar_move')); ?>" data-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-base-url="<?php echo esc_url(admin_url('admin.php?page=pk-punchline')); ?>">
				<thead>
					<tr>
						<th>Lun</th><th>Mar</th><th>Mer</th><th>Jeu</th><th>Ven</th><th>Sam</th><th>Dim</th>
					</tr>
				</thead>
				<tbody>
					<?php
					$cursor = $grid_start;
					while ($cursor <= $grid_end) {
						echo '<tr>';
						for ($i = 0; $i < 7; $i++) {
							$day = $cursor->format('Y-m-d');
							$outside = $day < $first->format('Y-m-d') || $day > $last->format('Y-m-d');
							$classes = ['pkp-day'];
							if ($outside) {
								$classes[] = 'is-outside';
							}
							if ($day === $today) {
								$classes[] = 'is-today';
							}
							echo '<td class="' . esc_attr(implode(' ', $classes)) . '" data-pkp-date="' . esc_attr($day) . '">';
							echo '<div class="pkp-day-head"><span>' . esc_html((string) (int) $cursor->format('j')) . '</span>';
							if (!$outside) {
								echo '<a class="pkp-day-add" title="Ajouter ce jour" href="' . esc_url(admin_url('admin.php?page=pk-punchline-edit&date=' . $day)) . '">+</a>';
							}
							echo '</div>';
							if (isset($by_day[$day])) {
								foreach ($by_day[$day] as $id) {
									$display = PKP_CPT::display_status($id);
									$text = wp_trim_words(PKP_CPT::fr($id), 7, '…');
									$is_future = get_post_status($id) === 'future';
									$event_class = 'pkp-event pkp-event--' . $display['tone'] . ($is_future ? ' is-draggable' : '');
									$image_id = PKP_CPT::image_id($id);
									$thumb_url = $image_id > 0 ? (string) wp_get_attachment_image_url($image_id, 'thumbnail') : '';
									if ($image_id > 0 && $thumb_url === '') {
										$thumb_url = (string) wp_get_attachment_image_url($image_id, 'medium');
									}
									$edit_url = admin_url('admin.php?page=pk-punchline-edit&id=' . $id);
									echo '<div class="' . esc_attr($event_class) . '" data-punchline-id="' . esc_attr((string) $id) . '" data-date="' . esc_attr($day) . '" data-edit-url="' . esc_url($edit_url) . '"' . ($is_future ? ' draggable="true" title="Glisser pour changer de date"' : '') . '>';
									if ($thumb_url !== '') {
										echo '<img class="pkp-event-thumb" src="' . esc_url($thumb_url) . '" alt="Image de la punchline" loading="lazy">';
									}
									echo '<span class="pkp-event-time">' . esc_html(get_post_time('H:i', false, $id)) . '</span>';
									echo '<a class="pkp-event-text" draggable="false" href="' . esc_url($edit_url) . '">' . esc_html($text) . '</a>';
									echo '<div class="pkp-event-networks">';
									echo '<span class="pkp-event-network">in ' . self::calendar_network_cell($id, 'linkedin') . '</span>';
									echo '<span class="pkp-event-network">X ' . self::calendar_network_cell($id, 'x') . '</span>';
									echo '</div>';
									echo '</div>';
								}
							}
							echo '</td>';
							$cursor = $cursor->modify('+1 day');
						}
						echo '</tr>';
					}
					?>
				</tbody>
			</table>
			<?php elseif ($view === 'upcoming') : ?>
				<h2 class="pkp-section-title">Prochaines punchlines</h2>
				<p class="description">Toutes les punchlines programmées, de la plus proche à la plus lointaine.</p>
				<?php self::render_upcoming_table(); ?>
			<?php else : ?>
				<?php
				$pub_first = new DateTimeImmutable($pub_month . '-01', $tz);
				$pub_prev = $pub_first->modify('-1 month')->format('Y-m');
				$pub_next = $pub_first->modify('+1 month')->format('Y-m');
				$pub_label = wp_date('F Y', $pub_first->getTimestamp());
				$pub_data = PKP_Scheduler::published_in_month($pub_month, $pub_page, 25);
				$pub_base = admin_url('admin.php?page=pk-punchline&view=published&pub_month=' . $pub_month);
				?>
				<div class="pkp-calendar-nav pkp-published-nav">
					<a class="button" href="<?php echo esc_url(admin_url('admin.php?page=pk-punchline&view=published&pub_month=' . $pub_prev)); ?>">&larr; Mois précédent</a>
					<strong class="pkp-calendar-title"><?php echo esc_html(ucfirst($pub_label)); ?></strong>
					<a class="button" href="<?php echo esc_url(admin_url('admin.php?page=pk-punchline&view=published&pub_month=' . $pub_next)); ?>">Mois suivant &rarr;</a>
					<a class="button button-link" href="<?php echo esc_url(admin_url('admin.php?page=pk-punchline&view=published&pub_month=' . current_time('Y-m'))); ?>">Mois courant</a>
					<form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="pkp-month-form">
						<input type="hidden" name="page" value="pk-punchline">
						<input type="hidden" name="view" value="published">
						<input type="month" name="pub_month" value="<?php echo esc_attr($pub_month); ?>" aria-label="Mois à afficher">
						<button type="submit" class="button">Afficher</button>
					</form>
				</div>
				<p class="description pkp-published-meta">
					<?php echo esc_html((string) $pub_data['total']); ?> punchline(s) publiée(s) en <?php echo esc_html($pub_label); ?> — 25 par page.
					<?php if ($pub_data['pages'] > 1) : ?>
						Page <?php echo esc_html((string) $pub_page); ?> / <?php echo esc_html((string) $pub_data['pages']); ?>.
					<?php endif; ?>
				</p>
				<?php self::render_recent_table($pub_data['ids']); ?>
				<?php if ($pub_data['pages'] > 1) : ?>
					<div class="tablenav"><div class="tablenav-pages">
						<?php
						echo wp_kses_post((string) paginate_links([
							'base' => $pub_base . '&pub_page=%#%',
							'format' => '',
							'current' => $pub_page,
							'total' => (int) $pub_data['pages'],
							'mid_size' => 1,
							'prev_text' => '&larr;',
							'next_text' => '&rarr;',
						]));
						?>
					</div></div>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * @return int[]
	 */
	private static function query_between(string $from, string $to): array {
		$q = new WP_Query([
			'post_type' => PKP_CPT::TYPE,
			'post_status' => ['future', 'publish'],
			'fields' => 'ids',
			'posts_per_page' => -1,
			'no_found_rows' => true,
			'orderby' => 'date',
			'order' => 'ASC',
			'date_query' => [[
				'after' => $from,
				'before' => $to,
				'inclusive' => true,
			]],
		]);
		return array_map('intval', $q->posts);
	}

	private static function render_upcoming_table(): void {
		$ids = PKP_Scheduler::upcoming(0);
		if (!$ids) {
			echo '<p class="pkp-empty">Aucune punchline programmée. <a href="' . esc_url(admin_url('admin.php?page=pk-punchline-edit')) . '">Ajouter la première</a>.</p>';
			return;
		}
		echo '<table class="widefat striped pkp-table"><thead><tr>';
		echo '<th style="width:120px;">Date</th><th style="width:70px;">Heure</th><th style="width:52px;">Image</th><th>Punchline FR</th><th>Version EN</th><th style="width:110px;">LinkedIn</th><th style="width:90px;">X</th><th style="width:150px;">Actions</th>';
		echo '</tr></thead><tbody>';
		foreach ($ids as $id) {
			$date = get_post_time('Y-m-d', false, $id);
			$time = get_post_time('H:i', false, $id);
			$fr = PKP_CPT::fr($id);
			$en = PKP_CPT::en($id);
			echo '<tr>';
			echo '<td>' . esc_html(wp_date('D j M', strtotime($date . ' 12:00:00'))) . '</td>';
			echo '<td><strong>' . esc_html($time) . '</strong></td>';
			$image_id = PKP_CPT::image_id($id);
			echo '<td>' . ($image_id > 0 ? get_the_post_thumbnail($id, [40, 40], ['style' => 'width:40px;height:40px;object-fit:cover;border-radius:4px;']) : '<span class="pkp-muted">—</span>') . '</td>';
			echo '<td><a href="' . esc_url(admin_url('admin.php?page=pk-punchline-edit&id=' . $id)) . '">' . esc_html(wp_trim_words($fr, 16, '…')) . '</a></td>';
			echo '<td>' . ($en !== '' ? esc_html(wp_trim_words($en, 12, '…')) : '<em class="pkp-muted">auto à la publication</em>') . '</td>';
			echo '<td>' . PKP_CPT::badge(PKP_CPT::network_status($id, 'linkedin')) . '</td>';
			echo '<td>' . PKP_CPT::badge(PKP_CPT::network_status($id, 'x')) . '</td>';
			echo '<td><a class="button button-small" href="' . esc_url(admin_url('admin.php?page=pk-punchline-edit&id=' . $id)) . '">Modifier</a>';
			echo ' <form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="pkp-inline-form" onsubmit="return confirm(\'Supprimer cette punchline ?\');">';
			wp_nonce_field('pkp_delete');
			echo '<input type="hidden" name="action" value="pkp_delete"><input type="hidden" name="id" value="' . esc_attr((string) $id) . '">';
			echo '<button type="submit" class="button button-small pkp-danger">Suppr.</button></form></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	private static function render_recent_table(array $ids): void {
		if (!$ids) {
			echo '<p class="pkp-empty">Aucune punchline publiée sur ce mois.</p>';
			return;
		}
		echo '<table class="widefat striped pkp-table"><thead><tr>';
		echo '<th style="width:120px;">Date</th><th style="width:70px;">Heure</th><th style="width:52px;">Image</th><th>Punchline</th><th style="width:110px;">LinkedIn</th><th style="width:90px;">X</th><th style="width:80px;">Statut</th><th style="width:170px;">Actions</th>';
		echo '</tr></thead><tbody>';
		foreach ($ids as $id) {
			$display = PKP_CPT::display_status($id);
			$duplicate_networks = self::duplicate_default_networks($id);
			$duplicate_labels = self::network_labels($duplicate_networks);
			$duplicate_button = count($duplicate_networks) === 1 ? 'Dupliquer ' . ($duplicate_networks[0] === 'x' ? 'X' : 'LinkedIn') : 'Dupliquer';
			$edit_url = admin_url('admin.php?page=pk-punchline-edit&id=' . $id);
			$image_id = PKP_CPT::image_id($id);
			echo '<tr>';
			echo '<td>' . esc_html(get_post_time('Y-m-d', false, $id)) . '</td>';
			echo '<td>' . esc_html(get_post_time('H:i', false, $id)) . '</td>';
			echo '<td>' . ($image_id > 0 ? '<a href="' . esc_url($edit_url) . '">' . get_the_post_thumbnail($id, [40, 40], ['style' => 'width:40px;height:40px;object-fit:cover;border-radius:4px;', 'alt' => '']) . '</a>' : '<span class="pkp-muted">—</span>') . '</td>';
			echo '<td><a href="' . esc_url($edit_url) . '">' . esc_html(wp_trim_words(PKP_CPT::fr($id), 16, '…')) . '</a></td>';
			echo '<td>' . self::network_cell($id, 'linkedin') . '</td>';
			echo '<td>' . self::network_cell($id, 'x') . '</td>';
			echo '<td><span class="pkp-badge pkp-badge--' . esc_attr($display['tone']) . '">' . esc_html($display['label']) . '</span></td>';
			echo '<td class="pkp-row-actions"><a class="button button-small" href="' . esc_url(admin_url('admin.php?page=pk-punchline-edit&id=' . $id)) . '">Modifier</a> ';
			echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="pkp-inline-form" title="Créer une copie programmée pour : ' . esc_attr($duplicate_labels) . '">';
			wp_nonce_field('pkp_duplicate');
			echo '<input type="hidden" name="action" value="pkp_duplicate"><input type="hidden" name="id" value="' . esc_attr((string) $id) . '">';
			foreach ($duplicate_networks as $duplicate_network) {
				echo '<input type="hidden" name="networks[]" value="' . esc_attr($duplicate_network) . '">';
			}
			echo '<button type="submit" class="button button-small">' . esc_html($duplicate_button) . '</button></form></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	private static function network_cell(int $id, string $network): string {
		$status = PKP_CPT::network_status($id, $network);
		$html = PKP_CPT::badge($status);
		$url = PKP_CPT::share_url($id, $network);
		if ($url !== '') {
			$html .= ' <a href="' . esc_url($url) . '" target="_blank" rel="noopener" class="pkp-ext">↗</a>';
		}
		return $html;
	}

	private static function calendar_network_cell(int $id, string $network): string {
		$status = PKP_CPT::network_status($id, $network);
		$url = PKP_CPT::share_url($id, $network);
		$error = PKP_CPT::share_error($id, $network);
		$label = $network === 'linkedin' ? 'LinkedIn' : 'X';
		$badge = PKP_CPT::badge($status);
		if ($url === '') {
			return '<span title="' . esc_attr($error !== '' ? $error : $label . ' : aucun lien de publication disponible.') . '">' . $badge . '</span>';
		}
		return '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer" draggable="false" title="Ouvrir le post ' . esc_attr($label) . '">' . $badge . '<span class="screen-reader-text">Ouvrir le post ' . esc_html($label) . '</span></a>';
	}

	// =====================================================================
	// Édition
	// =====================================================================

	public static function render_edit(): void {
		if (!current_user_can('manage_options')) {
			return;
		}
		$id = (int) ($_GET['id'] ?? 0);
		$post = $id > 0 ? get_post($id) : null;
		if ($post && $post->post_type !== PKP_CPT::TYPE) {
			$post = null;
			$id = 0;
		}
		$is_new = !$post;
		$draft = [];
		if ($is_new) {
			$draft_key = 'pkp_draft_' . get_current_user_id();
			$draft = get_transient($draft_key);
			if (is_array($draft)) {
				delete_transient($draft_key);
			} else {
				$draft = [];
			}
		}
		$fr = $post ? PKP_CPT::fr($id) : (string) ($draft['text_fr'] ?? '');
		$en = $post ? PKP_CPT::en($id) : (string) ($draft['text_en'] ?? '');
		$date = $post ? get_post_time('Y-m-d', false, $id) : (isset($_GET['date']) ? sanitize_text_field(wp_unslash((string) $_GET['date'])) : (string) ($draft['date'] ?? ''));
		$time = $post ? get_post_time('H:i', false, $id) : ((string) ($draft['time'] ?? '') !== '' ? (string) $draft['time'] : PKP_Scheduler::first_slot());
		$image_id = $post ? PKP_CPT::image_id($id) : (int) ($draft['image_id'] ?? 0);
		$site_publish = $post ? (get_post_meta($id, PKP_Reflections::META_SITE_PUBLISH, true) !== '0') : true;
		$li_profile = PKP_LinkedIn::profile();
		$x_profile = PKP_X::profile();
		$li_name = trim((string) ($li_profile['name'] ?? '')) ?: 'Votre profil LinkedIn';
		$li_avatar = trim((string) ($li_profile['picture'] ?? '')) ?: (string) get_avatar_url(get_current_user_id(), 96);
		$x_name = trim((string) ($x_profile['name'] ?? '')) ?: 'Votre compte X';
		$x_username = trim((string) ($x_profile['username'] ?? '')) ?: 'votre_compte';
		$x_avatar = trim((string) ($x_profile['avatar'] ?? '')) ?: (string) get_avatar_url(get_current_user_id(), 96);
		$preview_image_url = $image_id > 0 ? (string) wp_get_attachment_image_url($image_id, 'large') : '';
		$x_chunks = $en !== '' ? PKP_X::split_thread($en) : [];
		$x_thread_count = count($x_chunks);
		$x_first = $x_thread_count > 0 ? $x_chunks[0] : 'La traduction anglaise apparaîtra ici…';
		$x_note = '';
		$x_status = $post ? PKP_CPT::network_status($id, 'x') : 'pending';
		$x_image_meta_exists = $post && metadata_exists('post', $id, PKP_CPT::META_X_IMAGE_ATTACHED);
		$x_image_attached = $x_image_meta_exists && (int) get_post_meta($id, PKP_CPT::META_X_IMAGE_ATTACHED, true) === 1;
		if ($en === '') {
			$x_note = 'La version EN sera traduite automatiquement à la publication.';
		} elseif ($x_thread_count > 1) {
			$x_note = 'Le texte sera publié en thread de ' . $x_thread_count . ' tweets (découpage par paragraphes, sans couper les phrases). Un post long Premium via l’API X n’est pas garanti ; les crédits API restent nécessaires.';
		}
		$published = $post && $post->post_status === 'publish';
		$x_published = $published && $x_status === 'ok';
		$x_preview_image_url = $preview_image_url;
		$x_image_note = '';
		if ($x_published) {
			if ($x_image_attached) {
				$x_image_note = 'Image confirmée sur le post X publié.';
			} elseif ($x_image_meta_exists) {
				$x_image_note = 'Image affichée à titre d’aperçu seulement : elle est absente du post X publié.';
			} else {
				$x_image_note = 'Image affichée à titre d’aperçu seulement : sa présence sur cet ancien post X n’est pas vérifiée.';
			}
		} elseif ($preview_image_url !== '') {
			$x_image_note = 'Image prévue avec la prochaine publication X.';
		}
		$next_slot = PKP_Scheduler::next_free_slot();
		$slots = PKP_Store::slots();
		if (!in_array($time, $slots, true)) {
			$slots[] = $time;
			sort($slots);
		}
		?>
		<div class="wrap pkp-wrap">
			<h1 class="wp-heading-inline"><?php echo $is_new ? 'Nouvelle punchline' : 'Modifier la punchline'; ?></h1>
			<a href="<?php echo esc_url(admin_url('admin.php?page=pk-punchline')); ?>" class="page-title-action">Retour au calendrier</a>
			<hr class="wp-header-end">

			<?php if ($is_new && !is_wp_error($next_slot)) : ?>
				<div class="pkp-hint">Prochain créneau libre : <strong><?php echo esc_html(wp_date('l j F', strtotime($next_slot['date'] . ' 12:00:00')) . ' à ' . $next_slot['time']); ?></strong></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="pkp-edit-form" enctype="multipart/form-data">
				<?php wp_nonce_field('pkp_save'); ?>
				<input type="hidden" name="action" value="pkp_save">
				<input type="hidden" name="id" value="<?php echo esc_attr((string) $id); ?>">

				<div class="pkp-meta-row">
					<section class="pkp-meta-card pkp-meta-schedule">
						<label class="pkp-label" for="pkp-date">Programmation</label>
						<div class="pkp-date-row">
							<input type="date" id="pkp-date" name="date" value="<?php echo esc_attr($date); ?>" <?php echo $published ? 'disabled' : ''; ?>>
							<select name="time" <?php echo $published ? 'disabled' : ''; ?>>
								<?php foreach ($slots as $slot) : ?>
									<option value="<?php echo esc_attr($slot); ?>" <?php selected($slot, $time); ?>><?php echo esc_html($slot); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
						<small>
							<?php if ($published) : ?>
								Publiée le <?php echo esc_html(wp_date('j F Y à H:i', (int) get_post_timestamp($id, 'date'))); ?>
							<?php else : ?>
								Un post par jour par défaut. Date vide : prochain créneau libre.
							<?php endif; ?>
						</small>
						<?php if (PKP_Reflections::enabled()) : ?>
							<label class="pkp-check pkp-site-publish"><input type="checkbox" name="site_publish" value="1" <?php checked($site_publish); ?>> Publier dans « Réflexions » sur le site</label>
						<?php endif; ?>
					</section>

					<section class="pkp-meta-card">
						<span class="pkp-meta-label">Statut LinkedIn</span>
						<span class="pkp-meta-value"><?php echo PKP_CPT::badge($post ? PKP_CPT::network_status($id, 'linkedin') : 'pending'); ?></span>
					</section>

					<section class="pkp-meta-card">
						<span class="pkp-meta-label">Statut X</span>
						<span class="pkp-meta-value"><?php echo PKP_CPT::badge($x_status); ?></span>
					</section>
				</div>

				<div class="pkp-edit-grid">
					<section class="pkp-panel pkp-channel-column">
						<label class="pkp-label" for="pkp-text-fr">Punchline en français <span class="pkp-required">*</span></label>
						<textarea id="pkp-text-fr" name="text_fr" rows="7" maxlength="3000" required placeholder="Écris la punchline telle qu’elle doit apparaître sur LinkedIn…"><?php echo esc_textarea($fr); ?></textarea>
						<p class="description">Publiée telle quelle sur LinkedIn. <span id="pkp-count-fr"><?php echo esc_html((string) (function_exists('mb_strlen') ? mb_strlen($fr) : strlen($fr))); ?></span>/3000 caractères.</p>

						<div class="pkp-image-editor-slot">
							<label class="pkp-label" for="pkp-image">Image</label>
							<?php if ($image_id > 0) : ?>
								<div class="pkp-image-preview">
									<?php echo wp_get_attachment_image($image_id, [180, 180]); ?>
								</div>
								<label class="pkp-check"><input type="checkbox" name="remove_image" value="1"> Supprimer l’image</label>
							<?php endif; ?>
							<input type="file" id="pkp-image" name="pkp_image" accept="image/*">
							<input type="hidden" name="image_id" value="<?php echo esc_attr((string) $image_id); ?>">
							<p class="description">Image commune aux deux réseaux. Le statut X précise si elle est réellement publiée.</p>
						</div>

						<div class="pkp-preview-block">
							<h2>Aperçu LinkedIn <span class="pkp-preview-hint">français</span></h2>
							<div class="pkp-li-card">
								<div class="pkp-li-head">
									<img class="pkp-avatar" src="<?php echo esc_url($li_avatar); ?>" alt="">
									<div class="pkp-li-id">
										<strong><?php echo esc_html($li_name); ?></strong>
										<span>Punchline quotidienne</span>
										<span>maintenant · 🌐</span>
									</div>
									<span class="pkp-li-more">···</span>
								</div>
								<div class="pkp-li-text" id="pkp-preview-li-text"><?php echo esc_html($fr !== '' ? $fr : 'Votre punchline en français…'); ?></div>
								<div class="pkp-preview-media pkp-preview-media--li" id="pkp-preview-li-media" <?php echo $preview_image_url === '' ? 'style="display:none"' : ''; ?>>
									<img id="pkp-preview-li-image" src="<?php echo esc_url($preview_image_url); ?>" alt="">
								</div>
								<div class="pkp-li-actions">
									<span><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M2 10h4v11H2zM22 11c0-1.1-.9-2-2-2h-6.3l1-4.6c.1-.4 0-.8-.3-1.1L13 2 6.6 8.4c-.4.4-.6.9-.6 1.4V19c0 1.1.9 2 2 2h9.3c.9 0 1.7-.6 1.9-1.5l1.7-6.8c.1-.2.1-.5.1-.7v-1z"/></svg> J’aime</span>
									<span><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M4 4h16c1.1 0 2 .9 2 2v9c0 1.1-.9 2-2 2H8l-4 4V4z"/></svg> Commenter</span>
									<span><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M7 7h10v3l4-4-4-4v3H5v6h2V7zm10 10H7v-3l-4 4 4 4v-3h12v-6h-2v4z"/></svg> Republier</span>
									<span><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M2 21l21-9L2 3v7l15 2-15 2v7z"/></svg> Envoyer</span>
								</div>
							</div>
						</div>
					</section>

					<section class="pkp-panel pkp-channel-column">
						<label class="pkp-label" for="pkp-text-en">Punchline en anglais <span class="pkp-preview-hint">pour X</span></label>
						<textarea id="pkp-text-en" name="text_en" rows="7" maxlength="10000" placeholder="Version EN qui sera publiée sur X…"><?php echo esc_textarea($en); ?></textarea>
						<p class="description">Un tweet court ou un thread selon le texte. <span id="pkp-count-en"><?php echo esc_html((string) (function_exists('mb_strlen') ? mb_strlen($en) : strlen($en))); ?></span> caractères <span id="pkp-thread-info"></span>.</p>

						<div class="pkp-image-editor-slot pkp-image-editor-slot--x" aria-label="Image de l’aperçu X">
							<span id="pkp-x-editor-empty" <?php echo $preview_image_url !== '' ? 'style="display:none"' : ''; ?>>L’image sélectionnée apparaîtra ici.</span>
							<img id="pkp-x-editor-image" src="<?php echo esc_url($preview_image_url); ?>" alt="Image sélectionnée pour l’aperçu X" <?php echo $preview_image_url === '' ? 'style="display:none"' : ''; ?>>
						</div>

						<div class="pkp-preview-block">
							<h2>Aperçu X <span class="pkp-preview-hint">anglais</span> <span class="pkp-thread-badge" id="pkp-preview-x-thread-badge" <?php echo $x_thread_count > 1 ? '' : 'style="display:none"'; ?>>Thread de <?php echo esc_html((string) $x_thread_count); ?> tweets</span></h2>
							<div class="pkp-x-card">
								<div class="pkp-x-head">
									<img class="pkp-avatar" src="<?php echo esc_url($x_avatar); ?>" alt="">
									<div class="pkp-x-id">
										<strong><?php echo esc_html($x_name); ?></strong>
										<span>@<?php echo esc_html($x_username); ?> · maintenant</span>
									</div>
									<span class="pkp-x-more">···</span>
								</div>
								<div class="pkp-x-text" id="pkp-preview-x-text"><?php echo esc_html($x_first); ?></div>
								<div class="pkp-preview-media pkp-preview-media--x" id="pkp-preview-x-media" <?php echo $x_preview_image_url === '' ? 'style="display:none"' : ''; ?>>
									<img id="pkp-preview-x-image" src="<?php echo esc_url($x_preview_image_url); ?>" alt="">
								</div>
								<div class="pkp-x-actions">
									<span><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-8.5 8.5 9 9 0 0 1-3.9-.9L3 21l1.9-5.6A8.5 8.5 0 1 1 21 11.5z"/></svg> 0</span>
									<span><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M7 7h10v3l4-4-4-4v3H5v6h2V7zm10 10H7v-3l-4 4 4 4v-3h12v-6h-2v4z"/></svg> 0</span>
									<span><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 21s-7-4.5-9.3-9.2C1 8.5 2.5 5 6 5c2 0 3.2 1.1 4 2.2C10.8 6.1 12 5 14 5c3.5 0 5 3.5 3.3 6.8C19 16.5 12 21 12 21z"/></svg> 0</span>
									<span><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M4 20V10h3v10H4zm6 0V4h3v16h-3zm6 0v-7h3v7h-3z"/></svg> 0</span>
									<span><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M6 3h12v18l-6-4-6 4V3z"/></svg></span>
								</div>
							</div>
							<div class="pkp-thread-list" id="pkp-preview-x-thread-list" <?php echo $x_thread_count > 1 ? '' : 'style="display:none"'; ?>>
								<?php foreach ($x_chunks as $i => $chunk) : ?>
									<div class="pkp-thread-item">
										<span class="pkp-thread-num"><?php echo esc_html((string) ($i + 1) . '/' . (string) $x_thread_count); ?></span>
										<div class="pkp-thread-text"><?php echo esc_html($chunk); ?></div>
									</div>
								<?php endforeach; ?>
							</div>
							<p class="pkp-preview-note" id="pkp-preview-x-note"><?php echo esc_html($x_note); ?></p>
							<p class="pkp-preview-note <?php echo $x_published && !$x_image_attached ? 'pkp-image-state--bad' : ''; ?>" id="pkp-preview-x-image-note"><?php echo esc_html($x_image_note); ?></p>
							<p class="pkp-preview-tools">
								<button type="button" class="button" id="pkp-translate-preview" data-nonce="<?php echo esc_attr(wp_create_nonce('pkp_preview')); ?>" data-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>">Générer une punchline EN courte</button>
								<button type="button" class="button" id="pkp-translate-thread" data-nonce="<?php echo esc_attr(wp_create_nonce('pkp_preview')); ?>" data-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>">Traduire tout le FR en EN (thread)</button>
								<span class="pkp-preview-status" id="pkp-preview-status"></span>
							</p>
						</div>
					</section>
				</div>

				<div class="pkp-edit-actions">
					<button type="submit" class="button button-primary button-large"><?php echo $is_new ? 'Programmer la punchline' : 'Enregistrer'; ?></button>
					<?php if (!$is_new) : ?>
						<button type="submit" class="button" name="pkp_do_translate" value="1" formnovalidate>Traduire tout le FR en EN</button>
					<?php endif; ?>
				</div>
			</form>

			<?php if (!$is_new) : ?>
				<?php self::render_share_panel($id); ?>
				<?php $duplicate_defaults = self::duplicate_default_networks($id); ?>
				<div class="pkp-actions-row">
					<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="pkp-inline-form" onsubmit="return confirm(<?php echo $published ? "'Publier les réseaux encore en attente maintenant ?'" : "'Publier cette punchline immédiatement sur LinkedIn et X ?'"; ?>);">
						<?php wp_nonce_field('pkp_publish_now'); ?>
						<input type="hidden" name="action" value="pkp_publish_now">
						<input type="hidden" name="id" value="<?php echo esc_attr((string) $id); ?>">
						<button type="submit" class="button button-secondary"><?php echo $published ? 'Publier les réseaux en attente' : 'Publier maintenant'; ?></button>
					</form>
					<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="pkp-inline-form pkp-duplicate-form" title="Crée une nouvelle punchline programmée au prochain créneau libre, avec les textes et l’image de celle-ci.">
						<?php wp_nonce_field('pkp_duplicate'); ?>
						<input type="hidden" name="action" value="pkp_duplicate">
						<input type="hidden" name="id" value="<?php echo esc_attr((string) $id); ?>">
						<span class="pkp-duplicate-fields">
							<label class="pkp-check"><input type="checkbox" name="networks[]" value="linkedin" <?php checked(in_array('linkedin', $duplicate_defaults, true)); ?>> LinkedIn</label>
							<label class="pkp-check"><input type="checkbox" name="networks[]" value="x" <?php checked(in_array('x', $duplicate_defaults, true)); ?>> X</label>
						</span>
						<button type="submit" class="button">Dupliquer</button>
					</form>
					<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="pkp-inline-form" onsubmit="return confirm('Supprimer définitivement cette punchline ?');">
						<?php wp_nonce_field('pkp_delete'); ?>
						<input type="hidden" name="action" value="pkp_delete">
						<input type="hidden" name="id" value="<?php echo esc_attr((string) $id); ?>">
						<button type="submit" class="button pkp-danger">Supprimer</button>
					</form>
				</div>
			<?php endif; ?>
		</div>
		<script>
		(function () {
			var fr = document.getElementById('pkp-text-fr');
			var en = document.getElementById('pkp-text-en');
			var liText = document.getElementById('pkp-preview-li-text');
			var xText = document.getElementById('pkp-preview-x-text');
			var xNote = document.getElementById('pkp-preview-x-note');
			var liMedia = document.getElementById('pkp-preview-li-media');
			var xMedia = document.getElementById('pkp-preview-x-media');
			var liImg = document.getElementById('pkp-preview-li-image');
			var xImg = document.getElementById('pkp-preview-x-image');
			var xEditorImg = document.getElementById('pkp-x-editor-image');
			var xEditorEmpty = document.getElementById('pkp-x-editor-empty');
			var file = document.getElementById('pkp-image');
			var remove = document.querySelector('input[name="remove_image"]');
			var translateBtn = document.getElementById('pkp-translate-preview');
			var translateFullBtn = document.getElementById('pkp-translate-thread');
			var status = document.getElementById('pkp-preview-status');
			var xThreadBadge = document.getElementById('pkp-preview-x-thread-badge');
			var xThreadList = document.getElementById('pkp-preview-x-thread-list');
			var threadInfo = document.getElementById('pkp-thread-info');
			var originalImage = liImg ? liImg.getAttribute('src') : '';
			var objectUrl = null;

			function weightedLength(value) {
				var str = String(value || '');
				var chars = Array.from ? Array.from(str) : str.split('');
				var total = 0;
				for (var i = 0; i < chars.length; i++) {
					var cp = chars[i].codePointAt(0);
					if ((cp >= 0 && cp <= 4351) || (cp >= 8192 && cp <= 8205) || (cp >= 8208 && cp <= 8223) || (cp >= 8242 && cp <= 8247)) {
						total += 1;
					} else {
						total += 2;
					}
				}
				return total;
			}
			function pushThreadUnit(units, state, text, paraIdx) {
				text = String(text || '').trim();
				if (!text) return;
				var sep = '';
				if (units.length) sep = (state.prevPara === paraIdx) ? ' ' : '\n\n';
				units.push({ text: text, sep: sep });
				state.prevPara = paraIdx;
			}
			function splitLongThreadUnit(text, bodyLimit) {
				var words = String(text || '').trim().split(/\s+/).filter(Boolean);
				var fragments = [];
				var current = '';
				words.forEach(function (word) {
					if (weightedLength(word) > bodyLimit) {
						if (current) {
							fragments.push(current);
							current = '';
						}
						var piece = '';
						(Array.from ? Array.from(word) : word.split('')).forEach(function (ch) {
							if (piece && weightedLength(piece + ch) > bodyLimit) {
								fragments.push(piece);
								piece = ch;
							} else {
								piece += ch;
							}
						});
						if (piece) fragments.push(piece);
						return;
					}
					var candidate = current ? current + ' ' + word : word;
					if (current && weightedLength(candidate) > bodyLimit) {
						fragments.push(current);
						current = word;
					} else {
						current = candidate;
					}
				});
				if (current) fragments.push(current);
				return fragments.length ? fragments : [text];
			}
			function packThread(text, bodyLimit) {
				var paragraphs = text.split(/\n\s*\n+/).map(function (paragraph) {
					return paragraph.trim();
				}).filter(Boolean);
				var units = [];
				var state = { prevPara: null };
				var paraIdx = 0;
				paragraphs.forEach(function (paragraph) {
					paraIdx++;
					if (weightedLength(paragraph) <= bodyLimit) {
						pushThreadUnit(units, state, paragraph, paraIdx);
						return;
					}
					var normalized = paragraph.replace(/\s+/g, ' ').trim();
					var split = normalized.replace(/([.!?…]+(?:["»”’')\]]+)?)\s+/g, '$1\n');
					split.split('\n').forEach(function (rawSentence) {
						var sentence = rawSentence.trim();
						if (!sentence) return;
						if (weightedLength(sentence) <= bodyLimit) {
							pushThreadUnit(units, state, sentence, paraIdx);
							return;
						}
						splitLongThreadUnit(sentence, bodyLimit).forEach(function (fragment) {
							pushThreadUnit(units, state, fragment, paraIdx);
						});
					});
				});
				if (!units.length) return [text];
				var chunks = [];
				var current = '';
				units.forEach(function (unit) {
					if (!current) {
						current = unit.text;
						return;
					}
					var candidate = current + unit.sep + unit.text;
					if (weightedLength(candidate) <= bodyLimit) {
						current = candidate;
					} else {
						chunks.push(current);
						current = unit.text;
					}
				});
				if (current.trim()) chunks.push(current);
				return chunks;
			}
			function splitThread(text) {
				var limit = 280;
				var clean = String(text || '').replace(/\r\n?/g, '\n').trim();
				if (!clean) return [];
				if (weightedLength(clean) <= limit) return [clean];
				var reserve = 6;
				var chunks = [];
				for (var attempt = 0; attempt < 4; attempt++) {
					var bodyLimit = Math.max(1, limit - reserve);
					chunks = packThread(clean, bodyLimit);
					var count = chunks.length;
					if (count <= 1) break;
					var needed = (' (' + count + '/' + count + ')').length;
					if (needed <= reserve) break;
					reserve = needed;
				}
				if (!chunks.length) return [clean];
				var n = chunks.length;
				return chunks.map(function (chunk, i) {
					return chunk.replace(/\s+$/, '') + ' (' + (i + 1) + '/' + n + ')';
				});
			}

			function renderThread(chunks) {
				if (!xThreadList) return;
				xThreadList.textContent = '';
				if (!chunks || chunks.length <= 1) {
					xThreadList.style.display = 'none';
					return;
				}
				chunks.forEach(function (chunk, i) {
					var item = document.createElement('div');
					item.className = 'pkp-thread-item';
					var num = document.createElement('span');
					num.className = 'pkp-thread-num';
					num.textContent = (i + 1) + '/' + chunks.length;
					var text = document.createElement('div');
					text.className = 'pkp-thread-text';
					text.textContent = chunk;
					item.appendChild(num);
					item.appendChild(text);
					xThreadList.appendChild(item);
				});
				xThreadList.style.display = '';
			}

			function updateTexts() {
				var frValue = fr ? fr.value.trim() : '';
				var enValue = en ? en.value.trim() : '';
				if (liText) liText.textContent = frValue || 'Votre punchline en français…';
				var chunks = enValue ? splitThread(enValue) : [];
				if (xText) xText.textContent = chunks.length > 0 ? chunks[0] : 'La traduction anglaise apparaîtra ici…';
				if (xThreadBadge) {
					if (chunks.length > 1) {
						xThreadBadge.textContent = 'Thread de ' + chunks.length + ' tweets';
						xThreadBadge.style.display = '';
					} else {
						xThreadBadge.style.display = 'none';
					}
				}
				renderThread(chunks);
				if (xNote) {
					if (!enValue) {
						xNote.textContent = 'La version EN sera traduite automatiquement à la publication.';
					} else if (chunks.length > 1) {
						xNote.textContent = 'Le texte sera publié en thread de ' + chunks.length + ' tweets (découpage par paragraphes, sans couper les phrases). Un post long Premium via l’API X n’est pas garanti ; les crédits API restent nécessaires.';
					} else {
						xNote.textContent = '';
					}
				}
				if (threadInfo) threadInfo.textContent = chunks.length > 1 ? '— thread de ' + chunks.length + ' tweets' : (enValue ? '— tweet unique' : '');
			}
			function updateCounts() {
				var frCount = document.getElementById('pkp-count-fr');
				var enCount = document.getElementById('pkp-count-en');
				if (frCount && fr) frCount.textContent = String(fr.value.length);
				if (enCount && en) enCount.textContent = String(en.value.length);
			}
			function showMedia(url) {
				if (liMedia) liMedia.style.display = url ? '' : 'none';
				if (liImg && url) liImg.src = url;
				if (xMedia) xMedia.style.display = url ? '' : 'none';
				if (xImg) xImg.src = url || '';
				if (xEditorImg) {
					xEditorImg.src = url || '';
					xEditorImg.style.display = url ? '' : 'none';
				}
				if (xEditorEmpty) xEditorEmpty.style.display = url ? 'none' : '';
			}
			if (fr) fr.addEventListener('input', function () { updateTexts(); updateCounts(); });
			if (en) en.addEventListener('input', function () { updateTexts(); updateCounts(); });
			if (file) file.addEventListener('change', function () {
				if (objectUrl) URL.revokeObjectURL(objectUrl);
				if (file.files && file.files[0]) {
					objectUrl = URL.createObjectURL(file.files[0]);
					showMedia(objectUrl);
				}
			});
			if (remove) remove.addEventListener('change', function () {
				if (remove.checked) showMedia('');
				else if (originalImage) showMedia(originalImage);
			});
			function runTranslation(action, button) {
				var text = fr ? fr.value.trim() : '';
				if (!text) return;
				button.disabled = true;
				if (status) status.textContent = 'Traduction…';
				var body = new URLSearchParams();
				body.set('action', action);
				body.set('_wpnonce', button.dataset.nonce);
				body.set('text', text);
				fetch(button.dataset.ajax, {
					method: 'POST',
					credentials: 'same-origin',
					headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
					body: body.toString()
				}).then(function (r) { return r.json(); }).then(function (data) {
					if (data.success && data.data && data.data.text) {
						if (en) en.value = data.data.text;
						updateTexts();
						updateCounts();
						var suffix = '';
						if (en) {
							var chunks = splitThread(en.value);
							suffix = chunks.length > 1 ? ' Thread de ' + chunks.length + ' tweets.' : ' Tweet unique.';
						}
						if (status) status.textContent = 'Traduction insérée (' + data.data.length + ' caractères).' + suffix + ' Enregistre pour la conserver.';
					} else {
						if (status) status.textContent = (data.data && data.data.message) ? data.data.message : 'Traduction impossible.';
					}
				}).catch(function () {
					if (status) status.textContent = 'Traduction impossible.';
				}).finally(function () {
					button.disabled = false;
				});
			}
			if (translateBtn) translateBtn.addEventListener('click', function () { runTranslation('pkp_preview_translate', translateBtn); });
			if (translateFullBtn) translateFullBtn.addEventListener('click', function () { runTranslation('pkp_preview_translate_full', translateFullBtn); });
			updateTexts();
			updateCounts();
		})();
		</script>
		<?php
	}

	private static function render_share_panel(int $id): void {
		$post_status = get_post_status($id);
		$li_status = PKP_CPT::network_status($id, 'linkedin');
		$x_status = PKP_CPT::network_status($id, 'x');
		$li_error = PKP_CPT::share_error($id, 'linkedin');
		$x_error = PKP_CPT::share_error($id, 'x');
		$li_url = PKP_CPT::share_url($id, 'linkedin');
		$x_url = PKP_CPT::share_url($id, 'x');
		$source = (string) get_post_meta($id, PKP_CPT::META_SOURCE, true);
		$subject = (string) get_post_meta($id, PKP_CPT::META_EMAIL_SUBJECT, true);
		$message_id = (string) get_post_meta($id, PKP_CPT::META_MESSAGE_ID, true);
		?>
		<div class="pkp-panel pkp-share-panel">
			<h2>Statut de publication</h2>
			<p class="pkp-muted">
				Statut WordPress : <strong><?php echo esc_html($post_status === 'future' ? 'Planifié' : ($post_status === 'publish' ? 'Publié' : $post_status)); ?></strong>
				<?php if ($source !== '') : ?> · Source : <strong><?php echo esc_html($source); ?></strong><?php endif; ?>
			</p>

			<div class="pkp-share-grid">
				<div class="pkp-share-box">
					<div class="pkp-share-head">LinkedIn <?php echo PKP_CPT::badge($li_status); ?></div>
					<?php if ($li_url !== '') : ?>
						<p><a href="<?php echo esc_url($li_url); ?>" target="_blank" rel="noopener">Voir le post LinkedIn ↗</a></p>
					<?php endif; ?>
					<?php if ($li_error !== '') : ?>
						<p class="pkp-error-text"><?php echo esc_html($li_error); ?></p>
					<?php endif; ?>
					<?php if ($li_status === 'disabled') : ?>
						<p class="pkp-muted">Réseau désactivé pour cette punchline.</p>
					<?php endif; ?>
					<?php if ($post_status === 'publish' && $li_status !== 'ok' && $li_status !== 'disabled') : ?>
						<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="pkp-inline-form">
							<?php wp_nonce_field('pkp_retry'); ?>
							<input type="hidden" name="action" value="pkp_retry">
							<input type="hidden" name="id" value="<?php echo esc_attr((string) $id); ?>">
							<input type="hidden" name="network" value="linkedin">
							<button type="submit" class="button button-small">Relancer LinkedIn</button>
						</form>
					<?php endif; ?>
				</div>

				<div class="pkp-share-box">
					<div class="pkp-share-head">X (anglais) <?php echo PKP_CPT::badge($x_status); ?></div>
					<?php if ($x_url !== '') : ?>
						<p><a href="<?php echo esc_url($x_url); ?>" target="_blank" rel="noopener">Voir le tweet ↗</a></p>
					<?php endif; ?>
					<?php if ($x_error !== '') : ?>
						<?php if (stripos($x_error, 'HTTP 402') !== false && stripos($x_error, 'credits depleted') !== false) : ?>
							<p class="pkp-error-explainer">Les crédits de l’API développeur X sont épuisés. Ce n’est ni une limite de longueur ni un problème Premium. La relance automatique est suspendue ; après résolution du quota API, relance X ici.</p>
						<?php endif; ?>
						<p class="pkp-error-text"><?php echo esc_html($x_error); ?></p>
					<?php endif; ?>
					<?php
					$x_thread_count = (int) get_post_meta($id, PKP_CPT::META_X_THREAD_COUNT, true);
					if ($x_thread_count > 1) :
						?>
						<p class="pkp-muted">Thread de <?php echo esc_html((string) $x_thread_count); ?> tweets.</p>
					<?php endif; ?>
					<?php if ($x_status === 'disabled') : ?>
						<p class="pkp-muted">Réseau désactivé pour cette punchline.</p>
					<?php endif; ?>
					<?php if ($post_status === 'publish' && $x_status !== 'ok' && $x_status !== 'disabled') : ?>
						<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="pkp-inline-form">
							<?php wp_nonce_field('pkp_retry'); ?>
							<input type="hidden" name="action" value="pkp_retry">
							<input type="hidden" name="id" value="<?php echo esc_attr((string) $id); ?>">
							<input type="hidden" name="network" value="x">
							<button type="submit" class="button button-small">Relancer X</button>
						</form>
					<?php endif; ?>
				</div>
			</div>

			<?php if ($subject !== '' || $message_id !== '') : ?>
				<p class="description">
					<?php if ($subject !== '') : ?>Sujet du mail : <code><?php echo esc_html($subject); ?></code><?php endif; ?>
					<?php if ($message_id !== '') : ?> · Message-ID : <code><?php echo esc_html($message_id); ?></code><?php endif; ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	// =====================================================================
	// Réglages
	// =====================================================================

	public static function render_settings(): void {
		if (!current_user_can('manage_options')) {
			return;
		}
		$tab = isset($_GET['tab']) ? sanitize_key(wp_unslash((string) $_GET['tab'])) : 'reseaux';
		$tabs = [
			'reseaux' => 'Réseaux',
			'traduction' => 'Traduction',
			'planification' => 'Planification',
			'reflexions' => 'Réflexions',
			'api' => 'API & mail',
			'backup' => 'Backup',
			'journal' => 'Journal',
		];
		if (!isset($tabs[$tab])) {
			$tab = 'reseaux';
		}
		$opt = PKP_Store::get();
		$next = PKP_Scheduler::next_free_slot();
		?>
		<div class="wrap pkp-wrap">
			<h1>WP PK Punchline — Réglages</h1>
			<nav class="nav-tab-wrapper">
				<?php foreach ($tabs as $key => $label) : ?>
					<a class="nav-tab <?php echo $tab === $key ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url(admin_url('admin.php?page=pk-punchline-settings&tab=' . $key)); ?>"><?php echo esc_html($label); ?></a>
				<?php endforeach; ?>
			</nav>

			<?php if ($tab === 'reseaux') : ?>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="pkp-settings-form">
					<?php wp_nonce_field('pkp_settings'); ?>
					<input type="hidden" name="action" value="pkp_settings">
					<input type="hidden" name="tab" value="reseaux">

					<h2>Réseaux activés</h2>
					<label class="pkp-check"><input type="checkbox" name="pkp[linkedin_enabled]" value="1" <?php checked(1, (int) $opt['linkedin_enabled']); ?>> LinkedIn (français)</label>
					<label class="pkp-check"><input type="checkbox" name="pkp[x_enabled]" value="1" <?php checked(1, (int) $opt['x_enabled']); ?>> X (anglais)</label>
					<p class="description">
						Sources des clés :
						LinkedIn — <strong><?php echo esc_html(PKP_Store::source_label('linkedin_access_token')); ?></strong> ·
						X — <strong><?php echo esc_html(PKP_Store::source_label('x_api_key')); ?></strong> ·
						Traduction — <strong><?php echo esc_html(PKP_Store::source_label('translate_provider')); ?></strong>.
					</p>
					<p class="description">
						Autonomie :
						<?php if (PKP_Store::autonomous()) : ?>
							<strong>✅ autonome</strong> — les clés utiles sont stockées dans ce plugin. Il continue de fonctionner même si PK SocialSharing est désinstallé.
						<?php else : ?>
							<strong>⚠️ dépend encore de PK SocialSharing</strong> — certaines clés sont lues dynamiquement dans l’ancienne extension.
						<?php endif; ?>
						<button type="submit" class="button button-small" name="pkp_do" value="autonomous" formnovalidate>Rendre autonome</button>
					</p>

					<h2>LinkedIn</h2>
					<p class="description">Les valeurs vides héritent automatiquement de <strong>PK SocialSharing</strong>. <button type="submit" class="button button-small" name="pkp_do" value="import" formnovalidate>Importer les réglages PK SocialSharing</button></p>
					<table class="form-table">
						<tr>
							<th><label for="pkp-li-token">Access token</label></th>
							<td><?php self::secret_field('linkedin_access_token', 'Token LinkedIn'); ?><p class="description">Laisse vide pour conserver l’existant ou hériter de PK SocialSharing.</p></td>
						</tr>
						<tr>
							<th><label for="pkp-li-author">Author URN</label></th>
							<td><input type="text" class="regular-text" id="pkp-li-author" name="pkp[linkedin_author_urn]" value="<?php echo esc_attr((string) $opt['linkedin_author_urn']); ?>" placeholder="urn:li:person:… ou urn:li:organization:…">
							<?php self::inherited_note('linkedin_author_urn'); ?></td>
						</tr>
						<tr>
							<th><label for="pkp-li-visibility">Visibilité</label></th>
							<td>
								<select id="pkp-li-visibility" name="pkp[linkedin_visibility]">
									<option value="" <?php selected('', (string) $opt['linkedin_visibility']); ?>>Auto (hérité / PUBLIC)</option>
									<option value="PUBLIC" <?php selected('PUBLIC', (string) $opt['linkedin_visibility']); ?>>PUBLIC</option>
									<option value="CONNECTIONS" <?php selected('CONNECTIONS', (string) $opt['linkedin_visibility']); ?>>CONNECTIONS</option>
								</select>
								<?php self::inherited_note('linkedin_visibility'); ?>
							</td>
						</tr>
						<tr>
							<th><label for="pkp-li-version">Version API</label></th>
							<td><input type="text" class="small-text" id="pkp-li-version" name="pkp[linkedin_version]" value="<?php echo esc_attr((string) $opt['linkedin_version']); ?>" placeholder="auto (AAAAAM)">
							<p class="description">Laisser vide pour utiliser la version courante avec repli automatique.</p></td>
						</tr>
						<tr>
							<th>Refresh token</th>
							<td>
								<?php self::secret_field('linkedin_client_secret', 'Client Secret'); ?>
								<p class="description">Client ID :</p>
								<input type="text" class="regular-text" name="pkp[linkedin_client_id]" value="<?php echo esc_attr((string) $opt['linkedin_client_id']); ?>">
								<p class="description">Refresh token :</p>
								<?php self::secret_field('linkedin_refresh_token', 'Refresh token'); ?>
								<p class="description">Laisse vide pour hériter de PK SocialSharing.</p>
							</td>
						</tr>
					</table>
					<p><button type="submit" class="button button-primary">Enregistrer</button>
					<button type="submit" class="button" name="pkp_do" value="test_linkedin" formnovalidate>Tester LinkedIn</button></p>

					<h2>X (Twitter)</h2>
					<p class="description">Les valeurs vides héritent de PK SocialSharing.</p>
					<table class="form-table">
						<tr><th>API Key</th><td><input type="text" class="regular-text" name="pkp[x_api_key]" value="<?php echo esc_attr((string) $opt['x_api_key']); ?>"><?php self::inherited_note('x_api_key'); ?></td></tr>
						<tr><th>API Key Secret</th><td><?php self::secret_field('x_api_secret', 'API Key Secret'); ?></td></tr>
						<tr><th>Access Token</th><td><?php self::secret_field('x_access_token', 'Access Token'); ?></td></tr>
						<tr><th>Access Token Secret</th><td><?php self::secret_field('x_access_token_secret', 'Access Token Secret'); ?></td></tr>
					</table>
					<p><button type="submit" class="button button-primary">Enregistrer</button>
					<button type="submit" class="button" name="pkp_do" value="test_x" formnovalidate>Tester X</button></p>

					<h2>X — Runner navigateur (sans crédits API)</h2>
					<p class="description">Un runner local (Mac via <code>launchd</code>) interroge WordPress et publie les punchlines X dans un espace de navigation isolé ego-browser (session X existante, aucun crédit API). Voir <code>src/tools/runner/README.md</code>.</p>
					<label class="pkp-check"><input type="hidden" name="pkp[x_browser_enabled]" value="0"><input type="checkbox" name="pkp[x_browser_enabled]" value="1" <?php checked(1, (int) $opt['x_browser_enabled']); ?>> Publier sur X via le runner navigateur (au lieu de l’API)</label>
					<table class="form-table">
						<tr>
							<th>Runner Token</th>
							<td>
								<input type="text" class="regular-text" name="pkp[x_browser_runner_token]" value="<?php echo esc_attr((string) $opt['x_browser_runner_token']); ?>" placeholder="— non généré —">
								<button type="submit" class="button" name="pkp_do" value="generate_x_token" formnovalidate>Générer / Régénérer</button>
								<p class="description">À recopier dans <code>~/.config/pk-punchline-x-runner.json</code>. État : <strong><?php echo PKP_X_Browser::ready() ? 'prêt' : 'incomplet'; ?></strong>.</p>
							</td>
						</tr>
					</table>
				</form>

			<?php elseif ($tab === 'traduction') : ?>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="pkp-settings-form">
					<?php wp_nonce_field('pkp_settings'); ?>
					<input type="hidden" name="action" value="pkp_settings">
					<input type="hidden" name="tab" value="traduction">
					<table class="form-table">
						<tr>
							<th><label for="pkp-tr-provider">Provider</label></th>
							<td>
								<select id="pkp-tr-provider" name="pkp[translate_provider]">
									<option value="" <?php selected('', (string) $opt['translate_provider']); ?>>Auto (hérité de PK SocialSharing)</option>
									<option value="gemini" <?php selected('gemini', (string) $opt['translate_provider']); ?>>Gemini</option>
									<option value="deepl" <?php selected('deepl', (string) $opt['translate_provider']); ?>>DeepL</option>
									<option value="mymemory" <?php selected('mymemory', (string) $opt['translate_provider']); ?>>MyMemory</option>
									<option value="opencode" <?php selected('opencode', (string) $opt['translate_provider']); ?>>OpenCode</option>
									<option value="none" <?php selected('none', (string) $opt['translate_provider']); ?>>Aucun (EN manuel obligatoire)</option>
								</select>
								<?php self::inherited_note('translate_provider'); ?>
								<p class="description">Provider effectif : <strong><?php echo esc_html(PKP_Translator::label()); ?></strong>.</p>
							</td>
						</tr>
						<tr><th>Clé Gemini</th><td><?php self::secret_field('translate_gemini_key', 'Clé API Gemini'); ?></td></tr>
						<tr><th>Modèle Gemini</th><td><input type="text" class="regular-text" name="pkp[translate_gemini_model]" value="<?php echo esc_attr((string) $opt['translate_gemini_model']); ?>" placeholder="gemini-3.5-flash-lite"><?php self::inherited_note('translate_gemini_model'); ?></td></tr>
						<tr><th>Clé DeepL</th><td><?php self::secret_field('translate_deepl_key', 'Clé DeepL'); ?></td></tr>
						<tr><th>DeepL Free</th><td><label class="pkp-check"><input type="checkbox" name="pkp[translate_deepl_free]" value="1" <?php checked(1, (int) $opt['translate_deepl_free']); ?>> Compte gratuit (suffixe :fx)</label></td></tr>
						<tr><th>Email MyMemory</th><td><input type="email" class="regular-text" name="pkp[translate_mymemory_email]" value="<?php echo esc_attr((string) $opt['translate_mymemory_email']); ?>"><p class="description">Optionnel, augmente le quota gratuit.</p></td></tr>
						<tr><th>Clé OpenCode</th><td><?php self::secret_field('translate_opencode_key', 'Clé OpenCode'); ?></td></tr>
					</table>
					<p><button type="submit" class="button button-primary">Enregistrer</button>
					<button type="submit" class="button" name="pkp_do" value="test_translate" formnovalidate>Tester la traduction</button></p>
				</form>

			<?php elseif ($tab === 'planification') : ?>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="pkp-settings-form">
					<?php wp_nonce_field('pkp_settings'); ?>
					<input type="hidden" name="action" value="pkp_settings">
					<input type="hidden" name="tab" value="planification">
					<table class="form-table">
						<tr>
							<th><label for="pkp-slots">Créneaux</label></th>
							<td><textarea id="pkp-slots" name="pkp[slots]" rows="5" class="regular-text"><?php echo esc_textarea((string) $opt['slots']); ?></textarea>
							<p class="description">Un créneau par ligne, format HH:MM. Mêmes amplitudes que les articles : 10:00 → 14:00.</p></td>
						</tr>
						<tr><th>Un seul post par jour</th><td><label class="pkp-check"><input type="checkbox" name="pkp[one_per_day]" value="1" <?php checked(1, (int) $opt['one_per_day']); ?>> Une punchline maximum par date</label></td></tr>
						<tr><th>Jours d’avance</th><td><input type="number" min="1" max="3650" name="pkp[days_ahead]" value="<?php echo esc_attr((string) $opt['days_ahead']); ?>" class="small-text"></td></tr>
						<tr><th>Délai de relance</th><td><input type="number" min="1" max="1440" name="pkp[retry_minutes]" value="<?php echo esc_attr((string) $opt['retry_minutes']); ?>" class="small-text"> minutes</td></tr>
						<tr><th>Tentatives max</th><td><input type="number" min="1" max="20" name="pkp[max_attempts]" value="<?php echo esc_attr((string) $opt['max_attempts']); ?>" class="small-text"></td></tr>
						<tr><th>Limite LinkedIn</th><td><input type="number" min="100" max="3000" name="pkp[linkedin_max_chars]" value="<?php echo esc_attr((string) $opt['linkedin_max_chars']); ?>" class="small-text"> caractères</td></tr>
						<tr><th>Limite X</th><td><input type="number" min="100" max="280" name="pkp[x_max_chars]" value="<?php echo esc_attr((string) $opt['x_max_chars']); ?>" class="small-text"> caractères</td></tr>
						<tr><th>Journal debug</th><td><label class="pkp-check"><input type="checkbox" name="pkp[log_enabled]" value="1" <?php checked(1, (int) $opt['log_enabled']); ?>> Écrire aussi dans error_log</label></td></tr>
						<tr><th>Mode dry-run</th><td><label class="pkp-check"><input type="checkbox" name="pkp[dry_run]" value="1" <?php checked(1, (int) $opt['dry_run']); ?>> Simuler LinkedIn/X sans publier</label><p class="description">La punchline est programmée et publiée dans WordPress, mais LinkedIn et X ne reçoivent rien. Le journal contient les textes, la longueur et l’image qui auraient été envoyés. Idéal pour tester le mail, la traduction et l’image.</p></td></tr>
					</table>
					<p><button type="submit" class="button button-primary">Enregistrer</button></p>
					<p class="description">Prochain créneau calculé : <strong><?php echo is_wp_error($next) ? 'aucun' : esc_html($next['date'] . ' à ' . $next['time']); ?></strong></p>
				</form>

			<?php elseif ($tab === 'reflexions') : ?>
				<h2>Section « Réflexions » sur le site</h2>
				<p>Publie automatiquement les punchlines publiées (sauf case décochée dans leur édition) dans une section publique séparée des articles d’outils.</p>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="pkp-settings-form">
					<?php wp_nonce_field('pkp_settings'); ?>
					<input type="hidden" name="action" value="pkp_settings">
					<input type="hidden" name="tab" value="reflexions">
					<p><label class="pkp-check"><input type="checkbox" name="pkp[site_reflections_enabled]" value="1" <?php checked(1, (int) PKP_Store::effective('site_reflections_enabled')); ?>> Activer la section publique « Réflexions »</label></p>
					<?php $reflections_archive = get_post_type_archive_link(PKP_Reflections::CPT); ?>
					<?php if ($reflections_archive) : ?>
						<p class="description">Archive : <a href="<?php echo esc_url($reflections_archive); ?>" target="_blank" rel="noopener"><?php echo esc_html($reflections_archive); ?></a></p>
					<?php else : ?>
						<p class="description">Archive : <code><?php echo esc_html(home_url('/reflexions/')); ?></code> (active-la et resynchronise si nécessaire).</p>
					<?php endif; ?>
					<p><button type="submit" class="button button-primary">Enregistrer</button></p>
				</form>

				<h2>Synchronisation</h2>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
					<?php wp_nonce_field('pkp_settings'); ?>
					<input type="hidden" name="action" value="pkp_settings">
					<input type="hidden" name="tab" value="reflexions">
					<p class="description">Crée ou met à jour la page publique de chaque punchline publiée (texte FR, version EN, image, liens LinkedIn/X).</p>
					<button type="submit" class="button" name="pkp_do" value="sync_reflections">Resynchroniser les réflexions</button>
				</form>

				<h2>Réversibilité</h2>
				<p>Décocher « Activer » masque immédiatement l’archive <code>/reflexions/</code>, les pages, le lien de menu, le flux RSS et le sitemap, sans supprimer les données. Pour tout nettoyer définitivement (pages Réflexions, marqueurs sur les punchlines, option) :</p>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Supprimer définitivement toutes les pages Réflexions et les marqueurs sur les punchlines ?');">
					<?php wp_nonce_field('pkp_settings'); ?>
					<input type="hidden" name="action" value="pkp_settings">
					<input type="hidden" name="tab" value="reflexions">
					<button type="submit" class="button pkp-danger" name="pkp_do" value="purge_reflections">Supprimer la section et les marqueurs</button>
				</form>

			<?php elseif ($tab === 'api') : ?>
				<h2>API d’ingestion</h2>
				<p>Le mailbot PKCLI envoie les punchlines à cette route avec un <strong>mot de passe d’application WordPress</strong> (utilisateur administrateur).</p>
				<table class="form-table">
					<tr><th>Ingestion</th><td><code><?php echo esc_html(rest_url('pkpunchline/v1/ingest')); ?></code></td></tr>
					<tr><th>Modification</th><td><code><?php echo esc_html(rest_url('pkpunchline/v1/update')); ?></code></td></tr>
					<tr><th>Calendrier</th><td><code><?php echo esc_html(rest_url('pkpunchline/v1/calendar')); ?></code></td></tr>
					<tr><th>État</th><td><code><?php echo esc_html(rest_url('pkpunchline/v1/status')); ?></code></td></tr>
					<tr><th>Cron</th><td><code><?php echo esc_html(rest_url('pkpunchline/v1/cron')); ?></code></td></tr>
				</table>
				<h3>Exemple de corps JSON</h3>
				<pre class="pkp-pre">{
  "text_fr": "La punchline en français…",
  "text_en": "The English punchline… (optionnel)",
  "date": "2026-12-10",
  "time": "10:00",
  "source": "email",
  "subject": "Sujet du mail",
  "message_id": "&lt;id@mail&gt;"
}</pre>
				<p class="description">Sans <code>date</code>, le plugin prend le prochain créneau libre. <code>text_en</code> vide = traduction automatique.</p>
				<h3>État actuel</h3>
				<?php $counts = PKP_Scheduler::counts(); ?>
				<ul>
					<li>Programmées : <strong><?php echo esc_html((string) $counts['future']); ?></strong></li>
					<li>Publiées ce mois : <strong><?php echo esc_html((string) $counts['published_month']); ?></strong></li>
					<li>Échecs : <strong><?php echo esc_html((string) $counts['errors']); ?></strong></li>
					<li>Provider traduction : <strong><?php echo esc_html(PKP_Translator::label()); ?></strong></li>
				</ul>

			<?php elseif ($tab === 'backup') : ?>
				<h2>Backup des punchlines</h2>
				<p>Chaque snapshot JSON contient toutes les punchlines : passées, présentes et à venir, avec les textes FR/EN, les images (URL + chemin serveur) et les statuts LinkedIn/X.</p>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
					<?php wp_nonce_field('pkp_settings'); ?>
					<input type="hidden" name="action" value="pkp_settings">
					<input type="hidden" name="tab" value="backup">
					<button type="submit" class="button button-primary" name="pkp_do" value="backup_now">Exporter maintenant</button>
				</form>
				<p>Dossier serveur : <code><?php echo esc_html(PKP_Backup::dir()); ?></code> — un snapshot automatique par jour à 03:00, les 30 derniers sont conservés.</p>
				<?php $backups = PKP_Backup::list_files(); ?>
				<?php if (!$backups) : ?>
					<p class="pkp-empty">Aucun backup pour le moment. Clique sur « Exporter maintenant ».</p>
				<?php else : ?>
					<table class="widefat striped pkp-table">
						<thead><tr><th>Fichier</th><th style="width:150px;">Date</th><th style="width:90px;">Taille</th><th style="width:100px;">Télécharger</th></tr></thead>
						<tbody>
							<?php foreach ($backups as $file) : ?>
								<tr>
									<td><code><?php echo esc_html((string) $file['filename']); ?></code></td>
									<td><?php echo esc_html(wp_date('Y-m-d H:i:s', (int) $file['mtime'])); ?></td>
									<td><?php echo esc_html(size_format((int) $file['size'])); ?></td>
									<td><a class="button button-small" href="<?php echo esc_url((string) $file['url']); ?>">JSON</a></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
				<p class="description">Les images restent dans la médiathèque WordPress (o2switch). Le JSON les référence par URL et par chemin local, pour pouvoir les retrouver même sans la base de données.</p>

			<?php else : ?>
				<h2>Journal</h2>
				<?php $log = PKP_Store::get_log(); ?>
				<?php if (!$log) : ?>
					<p class="pkp-empty">Journal vide.</p>
				<?php else : ?>
					<table class="widefat striped pkp-log-table">
						<thead><tr><th style="width:160px;">Date</th><th>Message</th></tr></thead>
						<tbody>
							<?php foreach (array_slice($log, 0, 80) as $entry) : ?>
								<tr>
									<td><?php echo esc_html(wp_date('Y-m-d H:i:s', (int) ($entry['ts'] ?? 0))); ?></td>
									<td><?php echo esc_html((string) ($entry['message'] ?? '')); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="pkp-inline-form">
					<?php wp_nonce_field('pkp_clear_log'); ?>
					<input type="hidden" name="action" value="pkp_clear_log">
					<button type="submit" class="button">Vider le journal</button>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function secret_field(string $key, string $placeholder): void {
		$has = trim((string) PKP_Store::effective($key)) !== '';
		$inherited = PKP_Store::inherited($key);
		echo '<input type="password" class="regular-text" name="pkp[' . esc_attr($key) . ']" value="" autocomplete="new-password" placeholder="' . esc_attr($has ? '•••••• enregistré' : $placeholder) . '">';
		if ($inherited) {
			echo ' <span class="pkp-inherit">hérité de PK SocialSharing</span>';
		}
	}

	private static function inherited_note(string $key): void {
		if (PKP_Store::inherited($key)) {
			echo ' <span class="pkp-inherit">hérité de PK SocialSharing</span>';
		}
	}
}
