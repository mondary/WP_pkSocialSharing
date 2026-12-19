<?php
/**
 * API REST : ingestion mail, calendrier, état et maintenance.
 *
 * Namespace : pkpunchline/v1
 * Auth : mot de passe d'application WordPress (manage_options).
 *
 * @package PK_Punchline_Sharing
 */

if (!defined('ABSPATH')) {
	exit;
}

final class PKP_REST {

	const NS = 'pkpunchline/v1';

	public static function register_routes(): void {
		PKP_X_Browser::register_routes();
		register_rest_route(self::NS, '/ingest', [
			'methods' => 'POST',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'ingest'],
		]);
		register_rest_route(self::NS, '/update', [
			'methods' => 'POST',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'update'],
		]);
		register_rest_route(self::NS, '/calendar', [
			'methods' => 'GET',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'calendar'],
		]);
		register_rest_route(self::NS, '/status', [
			'methods' => 'GET',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'status'],
		]);
		register_rest_route(self::NS, '/cron', [
			'methods' => ['GET', 'POST'],
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'cron'],
		]);
		register_rest_route(self::NS, '/reflections/sync', [
			'methods' => 'POST',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'reflections_sync'],
		]);
		register_rest_route(self::NS, '/notifications', [
			'methods' => 'GET',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'notifications'],
		]);
		register_rest_route(self::NS, '/notifications/ack', [
			'methods' => 'POST',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'notifications_ack'],
		]);
		register_rest_route(self::NS, '/translate-preview', [
			'methods' => 'POST',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'translate_preview'],
		]);
		register_rest_route(self::NS, '/test/linkedin', [
			'methods' => 'POST',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'test_linkedin'],
		]);
		register_rest_route(self::NS, '/test/x', [
			'methods' => 'POST',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'test_x'],
		]);
		register_rest_route(self::NS, '/test/linkedin-media', [
			'methods' => 'POST',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'test_linkedin_media'],
		]);
		register_rest_route(self::NS, '/test/x-media', [
			'methods' => 'POST',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'test_x_media'],
		]);
		register_rest_route(self::NS, '/retry', [
			'methods' => 'POST',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'retry'],
		]);
		register_rest_route(self::NS, '/mark-x-published', [
			'methods' => 'POST',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'mark_x_published'],
		]);
		register_rest_route(self::NS, '/delete', [
			'methods' => 'POST',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'delete'],
		]);
		register_rest_route(self::NS, '/settings', [
			'methods' => 'POST',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'settings'],
		]);
		register_rest_route(self::NS, '/backup', [
			'methods' => 'POST',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'backup'],
		]);
		register_rest_route(self::NS, '/backup/list', [
			'methods' => 'GET',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'backup_list'],
		]);
		register_rest_route(self::NS, '/log', [
			'methods' => 'GET',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'log'],
		]);
		register_rest_route(self::NS, '/profiles/refresh', [
			'methods' => 'POST',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'refresh_profiles'],
		]);
		register_rest_route(self::NS, '/thread-preview', [
			'methods' => 'POST',
			'permission_callback' => [__CLASS__, 'can_manage'],
			'callback' => [__CLASS__, 'thread_preview'],
		]);
	}

	public static function can_manage(): bool {
		return current_user_can('manage_options');
	}

	public static function ingest(WP_REST_Request $request): WP_REST_Response {
		$params = $request->get_json_params();
		if (!is_array($params)) {
			$params = $request->get_params();
		}
		$text_fr = trim((string) ($params['text_fr'] ?? ''));
		if ($text_fr === '') {
			return new WP_REST_Response(['ok' => false, 'error' => 'text_fr est obligatoire.'], 400);
		}
		$text_en = trim((string) ($params['text_en'] ?? ''));
		$date = trim((string) ($params['date'] ?? ''));
		$time = trim((string) ($params['time'] ?? ''));
		$source = trim((string) ($params['source'] ?? 'email'));
		$subject = trim((string) ($params['subject'] ?? ''));
		$from_email = trim((string) ($params['from_email'] ?? ($params['sender'] ?? '')));
		$message_id = trim((string) ($params['message_id'] ?? ''));
		$image_id = (int) ($params['image_id'] ?? 0);
		$image_url = trim((string) ($params['image_url'] ?? ''));
		$networks_param = $params['networks'] ?? null;
		$dry_run = !empty($params['dry_run']);

		if ($image_id <= 0 && $image_url !== '') {
			$sideload = self::sideload_image($image_url, $text_fr);
			if (is_wp_error($sideload)) {
				return new WP_REST_Response(['ok' => false, 'error' => 'Image : ' . $sideload->get_error_message()], 422);
			}
			$image_id = (int) $sideload;
		}
		$x_chunks = $text_en !== '' ? PKP_X::split_thread($text_en) : [];
		$x_thread_count = $x_chunks ? count($x_chunks) : 1;

		if ($dry_run) {
			$slot = PKP_Scheduler::next_free_slot();
			if (is_wp_error($slot)) {
				return new WP_REST_Response(['ok' => false, 'error' => $slot->get_error_message()], 422);
			}
			return new WP_REST_Response([
				'ok' => true,
				'dry_run' => true,
				'date' => $slot['date'],
				'time' => $slot['time'],
				'datetime' => $slot['datetime'],
			], 200);
		}

		$res = PKP_Scheduler::create([
			'text_fr' => $text_fr,
			'text_en' => $text_en,
			'date' => $date,
			'time' => $time,
			'source' => $source,
			'subject' => $subject,
			'from_email' => $from_email,
			'message_id' => $message_id,
			'image_id' => $image_id,
		]);
		if (is_wp_error($res)) {
			$data = $res->get_error_data();
			return new WP_REST_Response([
				'ok' => false,
				'error' => $res->get_error_message(),
				'code' => $res->get_error_code(),
				'next' => is_array($data) ? ($data['next'] ?? null) : null,
			], 422);
		}

		$id = (int) ($res['id'] ?? 0);
		if (empty($res['existing']) && $networks_param !== null) {
			$raw_networks = is_array($networks_param) ? $networks_param : preg_split('/[\s,;]+/', (string) $networks_param);
			$networks = [];
			foreach ((array) $raw_networks as $raw_network) {
				$network = sanitize_key((string) $raw_network);
				if (in_array($network, ['linkedin', 'x'], true)) {
					$networks[] = $network;
				}
			}
			$networks = array_values(array_unique($networks));
			if ($networks) {
				if (!in_array('linkedin', $networks, true)) {
					update_post_meta($id, PKP_CPT::META_LI_STATUS, 'disabled');
				}
				if (!in_array('x', $networks, true)) {
					update_post_meta($id, PKP_CPT::META_X_STATUS, 'disabled');
				}
			}
		}
		return new WP_REST_Response([
			'ok' => true,
			'id' => $id,
			'existing' => !empty($res['existing']),
			'date' => $res['date'] ?? get_post_time('Y-m-d', false, $id),
			'time' => $res['time'] ?? get_post_time('H:i', false, $id),
			'datetime' => $res['datetime'] ?? get_post_field('post_date', $id),
			'text_fr' => $res['text_fr'] ?? PKP_CPT::fr($id),
			'text_en' => $res['text_en'] ?? PKP_CPT::en($id),
			'image_id' => (int) ($res['image_id'] ?? PKP_CPT::image_id($id)),
			'image_url' => (string) ($res['image_url'] ?? PKP_CPT::image_url($id)),
			'x_thread_count' => $x_thread_count,
			'x_thread' => $x_chunks,
			'dry_run' => (int) PKP_Store::effective('dry_run') === 1,
			'edit_url' => self::edit_url($id),
			'calendar_url' => admin_url('admin.php?page=pk-punchline'),
		], !empty($res['existing']) ? 200 : 201);
	}

	/**
	 * Modifie les textes FR/EN d'une punchline existante sans toucher à sa date,
	 * son heure ni son image (sauf si une nouvelle date/heure ou image est fournie).
	 */
	public static function update(WP_REST_Request $request): WP_REST_Response {
		$params = $request->get_json_params();
		if (!is_array($params)) {
			$params = $request->get_params();
		}
		$id = (int) ($params['id'] ?? $params['target_id'] ?? 0);
		$post = $id > 0 ? get_post($id) : null;
		if (!$post || $post->post_type !== PKP_CPT::TYPE || $post->post_status === 'trash') {
			return new WP_REST_Response(['ok' => false, 'error' => 'Punchline introuvable.'], 404);
		}
		if ($post->post_status === 'publish') {
			return new WP_REST_Response(['ok' => false, 'error' => 'Cette punchline est déjà publiée : impossible de la modifier.'], 409);
		}
		$text_fr = trim(sanitize_textarea_field(wp_unslash((string) ($params['text_fr'] ?? ''))));
		if ($text_fr === '') {
			return new WP_REST_Response(['ok' => false, 'error' => 'text_fr est obligatoire.'], 400);
		}
		if (function_exists('mb_strlen') && mb_strlen($text_fr) > 3000) {
			return new WP_REST_Response(['ok' => false, 'error' => 'Punchline FR trop longue (3000 caractères max).'], 400);
		}
		$text_en = null;
		if (array_key_exists('text_en', $params)) {
			$text_en = trim(sanitize_textarea_field(wp_unslash((string) $params['text_en'])));
			if ($text_en !== '' && function_exists('mb_strlen') && mb_strlen($text_en) > 10000) {
				return new WP_REST_Response(['ok' => false, 'error' => 'Version EN trop longue (10 000 caractères max).'], 400);
			}
		}
		$image_id = (int) ($params['image_id'] ?? 0);
		$image_url = trim((string) ($params['image_url'] ?? ''));
		if ($image_id <= 0 && $image_url !== '') {
			$sideload = self::sideload_image($image_url, $text_fr);
			if (is_wp_error($sideload)) {
				return new WP_REST_Response(['ok' => false, 'error' => 'Image : ' . $sideload->get_error_message()], 422);
			}
			$image_id = (int) $sideload;
		}
		if ($image_id > 0) {
			$mime = (string) get_post_mime_type($image_id);
			if ($mime === '' || strpos($mime, 'image/') !== 0) {
				return new WP_REST_Response(['ok' => false, 'error' => 'L’image fournie n’est pas une image valide (ID ' . $image_id . ').'], 422);
			}
		}
		$date = trim((string) ($params['date'] ?? ''));
		$time = trim((string) ($params['time'] ?? ''));
		if ($date !== '') {
			if ($time === '') {
				$time = get_post_time('H:i', false, $id);
			}
			$moved = PKP_Scheduler::reschedule($id, $date, $time);
			if (is_wp_error($moved)) {
				return new WP_REST_Response([
					'ok' => false,
					'error' => $moved->get_error_message(),
					'code' => $moved->get_error_code(),
				], 422);
			}
		}

		wp_update_post([
			'ID' => $id,
			'post_content' => $text_fr,
			'post_title' => wp_trim_words($text_fr, 14, '…'),
		]);
		if ($text_en !== null) {
			update_post_meta($id, PKP_CPT::META_TEXT_EN, $text_en);
			update_post_meta($id, PKP_CPT::META_TEXT_EN_AUTO, 0);
			delete_post_meta($id, PKP_CPT::META_X_TEXT_HASH);
		}
		if ($image_id > 0) {
			set_post_thumbnail($id, $image_id);
			update_post_meta($id, PKP_CPT::META_IMAGE_ID, $image_id);
		}

		$source = trim((string) ($params['source'] ?? 'email'));
		$subject = trim((string) ($params['subject'] ?? ''));
		$from_email = trim((string) ($params['from_email'] ?? ($params['sender'] ?? '')));
		if ($from_email !== '') {
			update_post_meta($id, PKP_CPT::META_EMAIL_FROM, $from_email);
		}
		PKP_Store::log('Punchline #' . $id . ' modifiée (' . ($source !== '' ? $source : 'email') . ($subject !== '' ? ' — ' . $subject : '') . ').');
		$text_en_out = PKP_CPT::en($id);
		$image_id_out = PKP_CPT::image_id($id);
		$x_chunks = $text_en_out !== '' ? PKP_X::split_thread($text_en_out) : [];
		return new WP_REST_Response([
			'ok' => true,
			'updated' => true,
			'id' => $id,
			'date' => get_post_time('Y-m-d', false, $id),
			'time' => get_post_time('H:i', false, $id),
			'datetime' => get_post_field('post_date', $id),
			'text_fr' => PKP_CPT::fr($id),
			'text_en' => $text_en_out,
			'image_id' => $image_id_out,
			'image_url' => $image_id_out > 0 ? PKP_CPT::image_url($id) : '',
			'x_thread_count' => $x_chunks ? count($x_chunks) : 1,
			'x_thread' => $x_chunks,
			'dry_run' => (int) PKP_Store::effective('dry_run') === 1,
			'edit_url' => self::edit_url($id),
			'calendar_url' => admin_url('admin.php?page=pk-punchline'),
		], 200);
	}

	public static function calendar(WP_REST_Request $request): WP_REST_Response {
		$tz = function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('UTC');
		$from = (string) ($request->get_param('from') ?? '');
		$to = (string) ($request->get_param('to') ?? '');
		$first = new DateTimeImmutable('first day of this month', $tz);
		$last = $first->modify('+2 months')->modify('last day of this month');
		if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $from)) {
			$first = new DateTimeImmutable($from . ' 00:00:00', $tz);
		}
		if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $to)) {
			$last = new DateTimeImmutable($to . ' 23:59:59', $tz);
		}

		$q = new WP_Query([
			'post_type' => PKP_CPT::TYPE,
			'post_status' => ['future', 'publish'],
			'fields' => 'ids',
			'posts_per_page' => -1,
			'no_found_rows' => true,
			'orderby' => 'date',
			'order' => 'ASC',
			'date_query' => [[
				'after' => $first->format('Y-m-d H:i:s'),
				'before' => $last->format('Y-m-d H:i:s'),
				'inclusive' => true,
			]],
		]);

		$items = [];
		foreach ($q->posts as $id) {
			$id = (int) $id;
			$display = PKP_CPT::display_status($id);
			$items[] = [
				'id' => $id,
				'date' => get_post_time('Y-m-d', false, $id),
				'time' => get_post_time('H:i', false, $id),
				'datetime' => get_post_field('post_date', $id),
				'post_status' => get_post_status($id),
				'status' => $display['label'],
				'tone' => $display['tone'],
				'text_fr' => PKP_CPT::fr($id),
				'text_en' => PKP_CPT::en($id),
				'image_id' => PKP_CPT::image_id($id),
				'image_url' => PKP_CPT::image_url($id),
				'image_thumb' => PKP_CPT::image_id($id) > 0 ? (string) wp_get_attachment_image_url(PKP_CPT::image_id($id), 'thumbnail') : '',
				'linkedin' => [
					'status' => PKP_CPT::network_status($id, 'linkedin'),
					'url' => PKP_CPT::share_url($id, 'linkedin'),
					'error' => PKP_CPT::share_error($id, 'linkedin'),
				],
				'x' => [
					'status' => PKP_CPT::network_status($id, 'x'),
					'url' => PKP_CPT::share_url($id, 'x'),
					'error' => PKP_CPT::share_error($id, 'x'),
				],
				'source' => (string) get_post_meta($id, PKP_CPT::META_SOURCE, true),
				'edit_url' => self::edit_url($id),
			];
		}

		return new WP_REST_Response([
			'ok' => true,
			'from' => $first->format('Y-m-d'),
			'to' => $last->format('Y-m-d'),
			'count' => count($items),
			'items' => $items,
		], 200);
	}

	public static function status(): WP_REST_Response {
		$li_ready = PKP_LinkedIn::ready();
		$x_ready = PKP_X::ready();
		$tr_ready = PKP_Translator::ready();
		$next = PKP_Scheduler::next_free_slot();
		$counts = PKP_Scheduler::counts();

		return new WP_REST_Response([
			'ok' => true,
			'version' => PKP_VERSION,
			'now' => current_time('mysql'),
			'timezone' => function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC',
			'autonomous' => PKP_Store::autonomous(),
			'linkedin' => [
				'enabled' => (int) PKP_Store::effective('linkedin_enabled') === 1,
				'ready' => $li_ready,
				'label' => PKP_LinkedIn::label(),
				'source' => PKP_Store::source('linkedin_access_token'),
				'author' => (string) PKP_Store::effective('linkedin_author_urn'),
			],
			'x' => [
				'enabled' => (int) PKP_Store::effective('x_enabled') === 1,
				'ready' => PKP_X_Browser::enabled() ? PKP_X_Browser::ready() : $x_ready,
				'label' => PKP_X_Browser::enabled()
					? (PKP_X_Browser::ready() ? 'Runner navigateur' : 'Runner navigateur (token manquant)')
					: PKP_X::label(),
				'source' => PKP_X_Browser::enabled() ? 'local' : PKP_Store::source('x_api_key'),
				'mode' => PKP_X_Browser::enabled() ? 'browser' : 'api',
			],
			'x_browser' => [
				'enabled' => PKP_X_Browser::enabled(),
				'ready' => PKP_X_Browser::ready(),
				'token_configured' => PKP_X_Browser::token() !== '',
			],
			'translator' => [
				'ready' => $tr_ready,
				'provider' => PKP_Translator::provider(),
				'label' => PKP_Translator::label(),
				'source' => PKP_Store::source('translate_provider'),
			],
			'slots' => PKP_Store::slots(),
			'one_per_day' => (int) PKP_Store::effective('one_per_day') === 1,
			'dry_run' => (int) PKP_Store::effective('dry_run') === 1,
			'next_slot' => is_wp_error($next) ? null : $next,
			'counts' => $counts,
			'ingest_url' => rest_url(self::NS . '/ingest'),
			'calendar_url' => rest_url(self::NS . '/calendar'),
			'cron_url' => rest_url(self::NS . '/cron'),
		], 200);
	}

	public static function cron(): WP_REST_Response {
		PKP_Scheduler::cron_tick();
		$counts = PKP_Scheduler::counts();
		$next = PKP_Scheduler::next_free_slot();
		return new WP_REST_Response([
			'ok' => true,
			'ran_at' => current_time('mysql'),
			'counts' => $counts,
			'next_slot' => is_wp_error($next) ? null : $next,
		], 200);
	}

	public static function translate_preview(WP_REST_Request $request): WP_REST_Response {
		$params = $request->get_json_params();
		if (!is_array($params)) {
			$params = $request->get_params();
		}
		$text = trim((string) ($params['text'] ?? ''));
		if ($text === '') {
			return new WP_REST_Response(['ok' => false, 'error' => 'text est obligatoire.'], 400);
		}
		$max = (int) ($params['max_chars'] ?? 0);
		$res = PKP_Translator::translate($text, $max);
		if (is_wp_error($res)) {
			return new WP_REST_Response(['ok' => false, 'error' => $res->get_error_message(), 'provider' => PKP_Translator::provider()], 422);
		}
		return new WP_REST_Response([
			'ok' => true,
			'provider' => PKP_Translator::provider(),
			'text' => $res,
			'length' => function_exists('mb_strlen') ? mb_strlen($res) : strlen($res),
		], 200);
	}

	public static function test_linkedin(): WP_REST_Response {
		$res = PKP_LinkedIn::test();
		if (is_wp_error($res)) {
			return new WP_REST_Response(['ok' => false, 'error' => $res->get_error_message()], 422);
		}
		return new WP_REST_Response(['ok' => true, 'message' => $res], 200);
	}

	public static function test_x(): WP_REST_Response {
		$res = PKP_X::test();
		if (is_wp_error($res)) {
			return new WP_REST_Response(['ok' => false, 'error' => $res->get_error_message()], 422);
		}
		return new WP_REST_Response(['ok' => true, 'message' => $res], 200);
	}

	public static function test_linkedin_media(WP_REST_Request $request): WP_REST_Response {
		$params = $request->get_json_params();
		if (!is_array($params)) {
			$params = $request->get_params();
		}
		$id = (int) ($params['id'] ?? 0);
		$res = PKP_LinkedIn::test_media($id);
		if (is_wp_error($res)) {
			return new WP_REST_Response(['ok' => false, 'error' => $res->get_error_message()], 422);
		}
		return new WP_REST_Response(['ok' => true, 'urn' => $res], 200);
	}

	public static function test_x_media(WP_REST_Request $request): WP_REST_Response {
		$params = $request->get_json_params();
		if (!is_array($params)) {
			$params = $request->get_params();
		}
		$id = (int) ($params['id'] ?? 0);
		$res = PKP_X::test_media($id);
		if (is_wp_error($res)) {
			return new WP_REST_Response(['ok' => false, 'error' => $res->get_error_message()], 422);
		}
		return new WP_REST_Response(['ok' => true, 'media_id' => $res], 200);
	}

	public static function retry(WP_REST_Request $request): WP_REST_Response {
		$params = $request->get_json_params();
		if (!is_array($params)) {
			$params = $request->get_params();
		}
		$id = (int) ($params['id'] ?? 0);
		$network = sanitize_key((string) ($params['network'] ?? ''));
		$targets = [];
		if (in_array($network, ['linkedin', 'x'], true)) {
			$targets = [$network];
		} else {
			$post = get_post($id);
			if (!$post || $post->post_type !== PKP_CPT::TYPE) {
				return new WP_REST_Response(['ok' => false, 'error' => 'Punchline introuvable.'], 422);
			}
			if ($post->post_status !== 'publish') {
				return new WP_REST_Response(['ok' => false, 'error' => 'La punchline n’est pas encore publiée.'], 422);
			}
			foreach (['linkedin', 'x'] as $candidate) {
				if (in_array(PKP_CPT::network_status($id, $candidate), ['error', 'pending'], true)) {
					$targets[] = $candidate;
				}
			}
			if (!$targets) {
				return new WP_REST_Response(['ok' => false, 'error' => 'Aucun réseau en échec à relancer pour cette punchline.'], 422);
			}
		}

		$results = [];
		foreach ($targets as $target) {
			$res = PKP_Scheduler::retry_network($id, $target);
			if (is_wp_error($res)) {
				if (count($targets) === 1) {
					return new WP_REST_Response(['ok' => false, 'error' => $res->get_error_message()], 422);
				}
				$results[] = [
					'network' => $target,
					'status' => 'error',
					'error' => $res->get_error_message(),
					'url' => '',
				];
				continue;
			}
			$results[] = [
				'network' => $target,
				'status' => PKP_CPT::network_status($id, $target),
				'error' => PKP_CPT::share_error($id, $target),
				'url' => PKP_CPT::share_url($id, $target),
			];
		}
		$response = [
			'ok' => true,
			'id' => $id,
			'date' => get_post_time('Y-m-d', false, $id),
			'time' => get_post_time('H:i', false, $id),
			'results' => $results,
			'edit_url' => self::edit_url($id),
			'calendar_url' => admin_url('admin.php?page=pk-punchline'),
		];
		if (count($results) === 1) {
			$response['network'] = $results[0]['network'];
			$response['status'] = $results[0]['status'];
			$response['error'] = $results[0]['error'];
			$response['url'] = $results[0]['url'];
		}
		return new WP_REST_Response($response, 200);
	}

	public static function reflections_sync(WP_REST_Request $request): WP_REST_Response {
		$params = $request->get_json_params();
		if (!is_array($params)) {
			$params = $request->get_params();
		}
		$publish = array_key_exists('publish', $params) ? (bool) filter_var($params['publish'], FILTER_VALIDATE_BOOLEAN) : null;
		$ids = [];
		if (isset($params['ids']) && is_array($params['ids'])) {
			foreach ($params['ids'] as $id) {
				$id = (int) $id;
				if ($id > 0) {
					$ids[] = $id;
				}
			}
		}
		$results = [];
		if ($ids) {
			foreach ($ids as $id) {
				if (get_post_type($id) !== PKP_CPT::TYPE) {
					$results[$id] = ['ok' => false, 'error' => 'Punchline introuvable.'];
					continue;
				}
				if ($publish !== null) {
					update_post_meta($id, PKP_Reflections::META_SITE_PUBLISH, $publish ? 1 : 0);
				}
				$res = PKP_Reflections::sync($id);
				if (is_wp_error($res)) {
					$results[$id] = ['ok' => false, 'error' => $res->get_error_message()];
				} else {
					$results[$id] = [
						'ok' => true,
						'reflection_id' => (int) $res,
						'url' => $res > 0 ? (string) get_permalink((int) $res) : '',
					];
				}
			}
		} else {
			$count = PKP_Reflections::sync_all_published();
			$results['all'] = ['ok' => true, 'count' => $count];
		}
		PKP_Reflections::flush_rules();
		return new WP_REST_Response([
			'ok' => true,
			'enabled' => PKP_Reflections::enabled(),
			'results' => $results,
		], 200);
	}

	public static function notifications(): WP_REST_Response {
		$queue = get_option('pkpunchline_notifications', []);
		if (!is_array($queue)) {
			$queue = [];
		}
		return new WP_REST_Response([
			'ok' => true,
			'count' => count($queue),
			'notifications' => array_values($queue),
		], 200);
	}

	public static function notifications_ack(WP_REST_Request $request): WP_REST_Response {
		$params = $request->get_json_params();
		if (!is_array($params)) {
			$params = $request->get_params();
		}
		$ids = $params['ids'] ?? ($params['id'] ?? []);
		if (!is_array($ids)) {
			$ids = [$ids];
		}
		$ids = array_values(array_filter(array_map('strval', $ids)));
		$queue = get_option('pkpunchline_notifications', []);
		if (!is_array($queue)) {
			$queue = [];
		}
		$kept = [];
		foreach ($queue as $entry) {
			if (is_array($entry) && isset($entry['id']) && in_array((string) $entry['id'], $ids, true)) {
				continue;
			}
			$kept[] = $entry;
		}
		update_option('pkpunchline_notifications', array_values($kept), false);
		return new WP_REST_Response([
			'ok' => true,
			'removed' => count($queue) - count($kept),
			'remaining' => count($kept),
		], 200);
	}

	/**
	 * Enregistre dans le calendrier un post X publié manuellement.
	 */
	public static function mark_x_published(WP_REST_Request $request): WP_REST_Response {
		$params = $request->get_json_params();
		if (!is_array($params)) {
			$params = $request->get_params();
		}
		$id = (int) ($params['id'] ?? 0);
		$text = trim((string) ($params['text'] ?? ''));
		$url = esc_url_raw(trim((string) ($params['url'] ?? '')));
		$post = get_post($id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE || $post->post_status !== 'publish') {
			return new WP_REST_Response(['ok' => false, 'error' => 'Punchline publiée introuvable.'], 404);
		}
		if ($text === '' || (function_exists('mb_strlen') ? mb_strlen($text) : strlen($text)) > 10000) {
			return new WP_REST_Response(['ok' => false, 'error' => 'Le texte EN est vide ou dépasse 10 000 caractères.'], 400);
		}
		$parts = wp_parse_url($url);
		$host = strtolower((string) ($parts['host'] ?? ''));
		$path = (string) ($parts['path'] ?? '');
		if (!in_array($host, ['x.com', 'www.x.com', 'twitter.com', 'www.twitter.com'], true)
			|| !preg_match('~/status/([0-9]+)(?:/|$)~', $path, $match)) {
			return new WP_REST_Response(['ok' => false, 'error' => 'URL de post X invalide.'], 400);
		}
		$thread_ids = $params['post_ids'] ?? [$match[1]];
		if (!is_array($thread_ids) || !$thread_ids) {
			return new WP_REST_Response(['ok' => false, 'error' => 'Identifiants du thread invalides.'], 400);
		}
		$thread_ids = array_values(array_map('strval', $thread_ids));
		foreach ($thread_ids as $thread_id) {
			if (!preg_match('/^[0-9]+$/', $thread_id)) {
				return new WP_REST_Response(['ok' => false, 'error' => 'Identifiant de post X invalide.'], 400);
			}
		}
		if ($thread_ids[0] !== $match[1]) {
			return new WP_REST_Response(['ok' => false, 'error' => 'Le premier identifiant ne correspond pas à l’URL du post.'], 400);
		}

		update_post_meta($id, PKP_CPT::META_TEXT_EN, $text);
		update_post_meta($id, PKP_CPT::META_TEXT_EN_AUTO, 0);
		update_post_meta($id, PKP_CPT::META_X_STATUS, 'ok');
		update_post_meta($id, PKP_CPT::META_X_AT, time());
		update_post_meta($id, PKP_CPT::META_X_ID, $thread_ids[0]);
		update_post_meta($id, PKP_CPT::META_X_URL, $url);
		update_post_meta($id, PKP_CPT::META_X_IMAGE_ATTACHED, !empty($params['image_attached']) ? 1 : 0);
		update_post_meta($id, PKP_CPT::META_X_ERROR, '');
		update_post_meta($id, PKP_CPT::META_X_THREAD_IDS, wp_json_encode($thread_ids));
		update_post_meta($id, PKP_CPT::META_X_THREAD_INDEX, count($thread_ids));
		update_post_meta($id, PKP_CPT::META_X_THREAD_COUNT, count($thread_ids));
		delete_post_meta($id, PKP_CPT::META_RETRY_AFTER);
		PKP_Store::log('#' . $id . ' : thread X publié manuellement (' . count($thread_ids) . ' posts) : ' . $url);

		return new WP_REST_Response([
			'ok' => true,
			'id' => $id,
			'network' => 'x',
			'status' => 'ok',
			'url' => $url,
			'thread_count' => count($thread_ids),
			'image_attached' => !empty($params['image_attached']),
		], 200);
	}

	public static function delete(WP_REST_Request $request): WP_REST_Response {
		$params = $request->get_json_params();
		if (!is_array($params)) {
			$params = $request->get_params();
		}
		$id = (int) ($params['id'] ?? 0);
		$post = get_post($id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE) {
			return new WP_REST_Response(['ok' => false, 'error' => 'Punchline introuvable.'], 404);
		}
		wp_clear_scheduled_hook(PKP_Scheduler::SINGLE_HOOK, [$id]);
		$trashed = wp_trash_post($id);
		if (!$trashed) {
			return new WP_REST_Response(['ok' => false, 'error' => 'Suppression impossible.'], 500);
		}
		return new WP_REST_Response(['ok' => true, 'id' => $id, 'trashed' => true], 200);
	}

	public static function settings(WP_REST_Request $request): WP_REST_Response {		$params = $request->get_json_params();
		if (!is_array($params)) {
			$params = $request->get_params();
		}
		$patch = [];
		foreach (['linkedin_enabled', 'x_enabled', 'x_browser_enabled', 'one_per_day', 'log_enabled', 'dry_run', 'site_reflections_enabled'] as $key) {
			if (array_key_exists($key, $params)) {
				$patch[$key] = empty($params[$key]) ? 0 : 1;
			}
		}
		if (array_key_exists('x_browser_runner_token', $params)) {
			$patch['x_browser_runner_token'] = preg_replace('/[^a-zA-Z0-9]/', '', (string) $params['x_browser_runner_token']);
		}
		if (array_key_exists('site_reflections_enabled', $patch)
			&& (int) $patch['site_reflections_enabled'] !== (int) PKP_Store::effective('site_reflections_enabled')) {
			update_option(PKP_Reflections::OPTION_FLUSH, 1, false);
		}
		foreach (['days_ahead', 'retry_minutes', 'max_attempts', 'linkedin_max_chars', 'x_max_chars'] as $key) {
			if (array_key_exists($key, $params)) {
				$patch[$key] = $key === 'days_ahead' ? min(3650, max(1, (int) $params[$key])) : max(1, (int) $params[$key]);
			}
		}
		if (array_key_exists('slots', $params)) {
			$raw = is_array($params['slots']) ? implode("\n", $params['slots']) : (string) $params['slots'];
			$slots = [];
			foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $line) {
				if (preg_match('/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/', trim($line))) {
					$slots[] = str_pad(trim($line), 5, '0', STR_PAD_LEFT);
				}
			}
			$slots = array_values(array_unique($slots));
			sort($slots);
			if ($slots) {
				$patch['slots'] = implode("\n", $slots);
			}
		}
		if (!$patch) {
			return new WP_REST_Response(['ok' => false, 'error' => 'Aucun réglage reconnu.'], 400);
		}
		PKP_Store::update($patch);
		PKP_Store::log('Réglages mis à jour via REST : ' . implode(', ', array_keys($patch)));
		return new WP_REST_Response([
			'ok' => true,
			'linkedin_enabled' => (int) PKP_Store::effective('linkedin_enabled'),
			'x_enabled' => (int) PKP_Store::effective('x_enabled'),
			'one_per_day' => (int) PKP_Store::effective('one_per_day'),
			'dry_run' => (int) PKP_Store::effective('dry_run'),
			'site_reflections_enabled' => (int) PKP_Store::effective('site_reflections_enabled'),
			'x_browser_enabled' => (int) PKP_Store::effective('x_browser_enabled'),
			'x_browser_ready' => PKP_X_Browser::ready(),
			'slots' => PKP_Store::slots(),
		], 200);
	}

	public static function backup(): WP_REST_Response {
		$res = PKP_Backup::snapshot('rest');
		if (is_wp_error($res)) {
			return new WP_REST_Response(['ok' => false, 'error' => $res->get_error_message()], 500);
		}
		return new WP_REST_Response([
			'ok' => true,
			'filename' => $res['filename'],
			'path' => $res['path'],
			'count' => $res['count'],
			'generated_at' => $res['generated_at'],
			'download_url' => $res['url'],
		], 201);
	}

	public static function backup_list(): WP_REST_Response {
		$files = PKP_Backup::list_files();
		return new WP_REST_Response([
			'ok' => true,
			'dir' => PKP_Backup::dir(),
			'count' => count($files),
			'files' => $files,
		], 200);
	}

	public static function log(WP_REST_Request $request): WP_REST_Response {
		$limit = max(1, min(200, (int) ($request->get_param('limit') ?? 50)));
		$log = PKP_Store::get_log();
		return new WP_REST_Response([
			'ok' => true,
			'count' => count($log),
			'items' => array_slice($log, 0, $limit),
		], 200);
	}

	public static function refresh_profiles(): WP_REST_Response {
		delete_transient('pkp_li_profile');
		delete_transient('pkp_li_profile_fail');
		delete_transient('pkp_x_profile');
		delete_transient('pkp_x_profile_fail');
		$li = PKP_LinkedIn::profile();
		$x = PKP_X::profile();
		return new WP_REST_Response([
			'ok' => true,
			'linkedin' => $li,
			'x' => $x,
		], 200);
	}

	public static function thread_preview(WP_REST_Request $request): WP_REST_Response {
		$params = $request->get_json_params();
		if (!is_array($params)) {
			$params = $request->get_params();
		}
		$text = trim((string) ($params['text'] ?? ''));
		if ($text === '') {
			return new WP_REST_Response(['ok' => false, 'error' => 'text est obligatoire.'], 400);
		}
		$chunks = PKP_X::split_thread($text);
		return new WP_REST_Response([
			'ok' => true,
			'count' => count($chunks),
			'chunks' => $chunks,
		], 200);
	}

	private static function edit_url(int $id): string {
		return admin_url('admin.php?page=pk-punchline-edit&id=' . $id);
	}

	/**
	 * Télécharge une image distante dans la médiathèque WordPress.
	 *
	 * @return int|WP_Error
	 */
	private static function sideload_image(string $url, string $description) {
		if (!preg_match('#^https?://#i', $url)) {
			return new WP_Error('pkp_bad_image_url', 'URL d’image invalide.');
		}
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$id = media_sideload_image($url, 0, $description, 'id');
		if (is_wp_error($id)) {
			return $id;
		}
		return (int) $id;
	}
}
