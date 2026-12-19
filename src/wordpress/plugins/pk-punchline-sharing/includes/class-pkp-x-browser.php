<?php
/**
 * Publication X via runner navigateur (ego-browser), sans crédits API.
 *
 * Le runner local interroge GET /x-browser/next avec le header
 * X-PK-Runner-Token, publie chaque tweet dans un espace de navigation isolé,
 * signale sa progression (POST /x-browser/progress), puis termine par
 * POST /x-browser/done ou POST /x-browser/release.
 *
 * @package PK_Punchline_Sharing
 */

if (!defined('ABSPATH')) {
	exit;
}

final class PKP_X_Browser {

	const CLAIM_TTL = 900;

	public static function enabled(): bool {
		return (int) PKP_Store::effective('x_browser_enabled') === 1;
	}

	public static function token(): string {
		return trim((string) PKP_Store::effective('x_browser_runner_token'));
	}

	public static function ready(): bool {
		return self::enabled() && self::token() !== '';
	}

	public static function register_routes(): void {
		$routes = [
			'next' => ['GET', 'next'],
			'done' => ['POST', 'done'],
			'progress' => ['POST', 'progress'],
			'release' => ['POST', 'release'],
			'status' => ['GET', 'status'],
		];
		foreach ($routes as $path => $cfg) {
			register_rest_route(PKP_REST::NS, '/x-browser/' . $path, [
				'methods' => $cfg[0],
				'permission_callback' => [__CLASS__, 'rest_check'],
				'callback' => [__CLASS__, $cfg[1]],
			]);
		}
	}

	public static function rest_check(WP_REST_Request $request): bool {
		if (!self::ready()) {
			return false;
		}
		$sent = (string) $request->get_header('x_pk_runner_token');
		return $sent !== '' && hash_equals(self::token(), $sent);
	}

	/**
	 * Prochaine punchline publiée dont X est en attente ou en erreur.
	 *
	 * @return WP_REST_Response
	 */
	public static function next(): WP_REST_Response {
		if ((int) PKP_Store::effective('x_enabled') !== 1) {
			return new WP_REST_Response(['empty' => true, 'reason' => 'x_disabled'], 200);
		}
		if ((int) PKP_Store::effective('dry_run') === 1) {
			return new WP_REST_Response(['empty' => true, 'reason' => 'dry_run'], 200);
		}
		$q = new WP_Query([
			'post_type' => PKP_CPT::TYPE,
			'post_status' => 'publish',
			'fields' => 'ids',
			'posts_per_page' => 50,
			'no_found_rows' => true,
			'orderby' => 'date',
			'order' => 'ASC',
			'meta_query' => [[
				'key' => PKP_CPT::META_X_STATUS,
				'value' => ['pending', 'error'],
				'compare' => 'IN',
			]],
		]);
		$now = time();
		$translation_pending = false;
		foreach ($q->posts as $raw_id) {
			$id = (int) $raw_id;
			$status = PKP_CPT::network_status($id, 'x');
			if (!in_array($status, ['pending', 'error'], true)) {
				continue;
			}
			$claimed_at = (int) get_post_meta($id, PKP_CPT::META_X_BROWSER_CLAIMED_AT, true);
			if ($claimed_at > 0 && ($now - $claimed_at) < self::CLAIM_TTL) {
				continue;
			}
			$text_fr = PKP_CPT::fr($id);
			if ($text_fr === '') {
				continue;
			}
			$text_en = PKP_Scheduler::resolve_english($id, $text_fr);
			if (is_wp_error($text_en)) {
				$translation_pending = true;
				continue;
			}
			$chunks = PKP_X::split_thread($text_en);
			if (!$chunks) {
				continue;
			}
			$post_ids = self::stored_thread_ids($id);
			$index = min(count($post_ids), count($chunks));
			update_post_meta($id, PKP_CPT::META_X_BROWSER_CLAIMED_AT, $now);
			update_post_meta($id, PKP_CPT::META_X_THREAD_COUNT, count($chunks));
			if ($index > 0) {
				update_post_meta($id, PKP_CPT::META_X_THREAD_INDEX, $index);
			}
			PKP_Store::log('#' . $id . ' X : pris par le runner navigateur (' . $index . '/' . count($chunks) . ' déjà publié).');
			return new WP_REST_Response([
				'empty' => false,
				'id' => $id,
				'chunks' => $chunks,
				'post_ids' => $post_ids,
				'index' => $index,
				'count' => count($chunks),
				'image_url' => PKP_CPT::image_url($id),
			], 200);
		}
		if ($translation_pending) {
			return new WP_REST_Response(['empty' => true, 'reason' => 'translation_pending'], 200);
		}
		return new WP_REST_Response(['empty' => true, 'reason' => 'queue_empty'], 200);
	}

	/**
	 * Progression d'un thread : tweets déjà publiés (pour reprendre sans doublon).
	 *
	 * @return WP_REST_Response
	 */
	public static function progress(WP_REST_Request $request): WP_REST_Response {
		$params = self::params($request);
		$id = (int) ($params['id'] ?? 0);
		$post_ids = self::sanitize_ids($params['post_ids'] ?? []);
		if ($id <= 0 || !$post_ids) {
			return new WP_REST_Response(['ok' => false, 'error' => 'id et post_ids sont obligatoires.'], 400);
		}
		$post = get_post($id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE || $post->post_status !== 'publish') {
			return new WP_REST_Response(['ok' => false, 'error' => 'Punchline publiée introuvable.'], 404);
		}
		$count = max(1, (int) ($params['thread_count'] ?? count($post_ids)));
		update_post_meta($id, PKP_CPT::META_X_THREAD_IDS, wp_json_encode($post_ids));
		update_post_meta($id, PKP_CPT::META_X_THREAD_INDEX, count($post_ids));
		update_post_meta($id, PKP_CPT::META_X_THREAD_COUNT, $count);
		return new WP_REST_Response([
			'ok' => true,
			'id' => $id,
			'index' => count($post_ids),
			'count' => $count,
		], 200);
	}

	/**
	 * Confirme la publication complète du thread.
	 *
	 * @return WP_REST_Response
	 */
	public static function done(WP_REST_Request $request): WP_REST_Response {
		$params = self::params($request);
		$id = (int) ($params['id'] ?? 0);
		$post = get_post($id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE || $post->post_status !== 'publish') {
			return new WP_REST_Response(['ok' => false, 'error' => 'Punchline publiée introuvable.'], 404);
		}
		$post_ids = self::sanitize_ids($params['post_ids'] ?? []);
		if (!$post_ids) {
			$post_ids = self::stored_thread_ids($id);
		}
		if (!$post_ids) {
			return new WP_REST_Response(['ok' => false, 'error' => 'Identifiants du thread manquants.'], 400);
		}
		$url = trim((string) ($params['url'] ?? ''));
		if (!self::valid_status_url($url, $post_ids[0])) {
			$url = 'https://x.com/i/status/' . $post_ids[0];
		}
		$image_attached = !empty($params['image_attached']);
		update_post_meta($id, PKP_CPT::META_X_STATUS, 'ok');
		update_post_meta($id, PKP_CPT::META_X_AT, time());
		update_post_meta($id, PKP_CPT::META_X_ID, $post_ids[0]);
		update_post_meta($id, PKP_CPT::META_X_URL, $url);
		update_post_meta($id, PKP_CPT::META_X_IMAGE_ATTACHED, $image_attached ? 1 : 0);
		update_post_meta($id, PKP_CPT::META_X_ERROR, '');
		update_post_meta($id, PKP_CPT::META_X_THREAD_IDS, wp_json_encode($post_ids));
		update_post_meta($id, PKP_CPT::META_X_THREAD_INDEX, count($post_ids));
		update_post_meta($id, PKP_CPT::META_X_THREAD_COUNT, count($post_ids));
		delete_post_meta($id, PKP_CPT::META_X_BROWSER_CLAIMED_AT);
		delete_post_meta($id, PKP_CPT::META_RETRY_AFTER);
		if (class_exists('PKP_Scheduler')) {
			PKP_Scheduler::notify_network_resolved($id, 'x');
		} else {
			self::clear_notified_failure($id, 'x');
		}
		$li_status = PKP_CPT::network_status($id, 'linkedin');
		$li_ok = (int) PKP_Store::effective('linkedin_enabled') !== 1
			|| in_array($li_status, ['ok', 'skipped', 'disabled'], true);
		if ($li_ok) {
			update_post_meta($id, PKP_CPT::META_DONE_AT, time());
		}
		PKP_Store::log('#' . $id . ' publié sur X via runner navigateur (' . count($post_ids) . ' post(s)) : ' . $url);
		return new WP_REST_Response([
			'ok' => true,
			'id' => $id,
			'network' => 'x',
			'status' => 'ok',
			'url' => $url,
			'thread_count' => count($post_ids),
			'image_attached' => $image_attached,
		], 200);
	}

	/**
	 * Libère le claim ; avec un message d'erreur, marque X en échec.
	 *
	 * @return WP_REST_Response
	 */
	public static function release(WP_REST_Request $request): WP_REST_Response {
		$params = self::params($request);
		$id = (int) ($params['id'] ?? 0);
		if ($id <= 0) {
			return new WP_REST_Response(['ok' => false, 'error' => 'id obligatoire.'], 400);
		}
		$post = get_post($id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE) {
			return new WP_REST_Response(['ok' => false, 'error' => 'Punchline introuvable.'], 404);
		}
		delete_post_meta($id, PKP_CPT::META_X_BROWSER_CLAIMED_AT);
		$error = trim(sanitize_text_field((string) ($params['error'] ?? '')));
		if ($error !== '') {
			$error = function_exists('mb_substr') ? mb_substr($error, 0, 500) : substr($error, 0, 500);
			update_post_meta($id, PKP_CPT::META_X_STATUS, 'error');
			update_post_meta($id, PKP_CPT::META_X_ERROR, $error);
			PKP_Store::log('#' . $id . ' X échec runner navigateur : ' . $error);
		} else {
			PKP_Store::log('#' . $id . ' X : claim runner navigateur libéré.');
		}
		return new WP_REST_Response(['ok' => true, 'id' => $id], 200);
	}

	/**
	 * @return WP_REST_Response
	 */
	public static function status(): WP_REST_Response {
		return new WP_REST_Response([
			'ok' => true,
			'enabled' => self::enabled(),
			'ready' => self::ready(),
			'token_configured' => self::token() !== '',
			'x_enabled' => (int) PKP_Store::effective('x_enabled') === 1,
			'dry_run' => (int) PKP_Store::effective('dry_run') === 1,
		], 200);
	}

	/**
	 * @return string[]
	 */
	public static function stored_thread_ids(int $id): array {
		$raw = get_post_meta($id, PKP_CPT::META_X_THREAD_IDS, true);
		if (is_string($raw) && $raw !== '') {
			$decoded = json_decode($raw, true);
		} elseif (is_array($raw)) {
			$decoded = $raw;
		} else {
			$decoded = [];
		}
		return self::sanitize_ids($decoded);
	}

	private static function sanitize_ids($ids): array {
		if (!is_array($ids)) {
			return [];
		}
		$out = [];
		foreach ($ids as $id) {
			$id = trim((string) $id);
			if ($id !== '' && preg_match('/^[0-9]+$/', $id)) {
				$out[] = $id;
			}
		}
		return array_values(array_unique($out));
	}

	private static function valid_status_url(string $url, string $expected_id): bool {
		if ($url === '') {
			return false;
		}
		$parts = wp_parse_url($url);
		$host = strtolower((string) ($parts['host'] ?? ''));
		$path = (string) ($parts['path'] ?? '');
		if (!in_array($host, ['x.com', 'www.x.com', 'twitter.com', 'www.twitter.com'], true)) {
			return false;
		}
		return (bool) preg_match('~/status/' . preg_quote($expected_id, '~') . '(?:/|$)~', $path);
	}

	private static function clear_notified_failure(int $id, string $network): void {
		$raw = get_post_meta($id, PKP_CPT::META_FAILURE_NOTIFIED, true);
		if (is_array($raw)) {
			$map = $raw;
		} elseif (is_string($raw) && $raw !== '') {
			$decoded = json_decode($raw, true);
			$map = is_array($decoded) ? $decoded : [];
		} else {
			$map = [];
		}
		if (!isset($map[$network])) {
			return;
		}
		unset($map[$network]);
		if ($map) {
			update_post_meta($id, PKP_CPT::META_FAILURE_NOTIFIED, $map);
		} else {
			delete_post_meta($id, PKP_CPT::META_FAILURE_NOTIFIED);
		}
	}

	/**
	 * @return array
	 */
	private static function params(WP_REST_Request $request): array {
		$params = $request->get_json_params();
		if (!is_array($params)) {
			$params = $request->get_params();
		}
		return is_array($params) ? $params : [];
	}
}
