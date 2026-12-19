<?php
/**
 * Publication X (OAuth 1.0a, texte anglais).
 *
 * @package PK_Punchline_Sharing
 */

if (!defined('ABSPATH')) {
	exit;
}

final class PKP_X {

	public static function ready(): bool {
		return trim((string) PKP_Store::effective('x_api_key')) !== ''
			&& trim((string) PKP_Store::effective('x_api_secret')) !== ''
			&& trim((string) PKP_Store::effective('x_access_token')) !== ''
			&& trim((string) PKP_Store::effective('x_access_token_secret')) !== '';
	}

	public static function label(): string {
		if (!self::ready()) {
			return 'Non configuré';
		}
		return PKP_Store::inherited('x_api_key') ? 'Connecté (hérité)' : 'Connecté';
	}

	/**
	 * Test en lecture seule.
	 *
	 * @return string|WP_Error
	 */
	public static function test() {
		if (!self::ready()) {
			return new WP_Error('pkp_x_not_ready', 'Clés X manquantes.');
		}
		$res = self::api_request(
			'GET',
			'https://api.x.com/2/users/me',
			(string) PKP_Store::effective('x_api_key'),
			(string) PKP_Store::effective('x_api_secret'),
			(string) PKP_Store::effective('x_access_token'),
			(string) PKP_Store::effective('x_access_token_secret')
		);
		if (is_wp_error($res)) {
			$res = self::api_request(
				'GET',
				'https://api.twitter.com/2/users/me',
				(string) PKP_Store::effective('x_api_key'),
				(string) PKP_Store::effective('x_api_secret'),
				(string) PKP_Store::effective('x_access_token'),
				(string) PKP_Store::effective('x_access_token_secret')
			);
		}
		if (is_wp_error($res)) {
			return $res;
		}
		$username = (string) ($res['body']['data']['username'] ?? '');
		$name = (string) ($res['body']['data']['name'] ?? '');
		if ($username !== '') {
			return '@' . $username . ($name !== '' ? ' (' . $name . ')' : '');
		}
		return 'Token valide';
	}

	/**
	 * Profil X (nom, username, avatar) pour les aperçus, mis en cache 12 h.
	 *
	 * @return array{name:string,username:string,avatar:string}
	 */
	public static function profile(): array {
		$cached = get_transient('pkp_x_profile');
		if (is_array($cached)) {
			return $cached;
		}
		if (get_transient('pkp_x_profile_fail')) {
			return [];
		}
		if (!self::ready()) {
			return [];
		}
		$res = self::api_request(
			'GET',
			'https://api.x.com/2/users/me',
			(string) PKP_Store::effective('x_api_key'),
			(string) PKP_Store::effective('x_api_secret'),
			(string) PKP_Store::effective('x_access_token'),
			(string) PKP_Store::effective('x_access_token_secret')
		);
		if (is_wp_error($res)) {
			// api.x.com refuse parfois l'OAuth 1.0a de ce token ; l'hôte historique fonctionne.
			$fields = self::api_request(
				'GET',
				'https://api.twitter.com/2/users/me?user.fields=profile_image_url,name,username',
				(string) PKP_Store::effective('x_api_key'),
				(string) PKP_Store::effective('x_api_secret'),
				(string) PKP_Store::effective('x_access_token'),
				(string) PKP_Store::effective('x_access_token_secret')
			);
			if (is_wp_error($fields)) {
				PKP_Store::log('Profil X fields : ' . $fields->get_error_message());
			} else {
				$res = $fields;
			}
		}
		if (is_wp_error($res)) {
			$res = self::api_request(
				'GET',
				'https://api.twitter.com/2/users/me',
				(string) PKP_Store::effective('x_api_key'),
				(string) PKP_Store::effective('x_api_secret'),
				(string) PKP_Store::effective('x_access_token'),
				(string) PKP_Store::effective('x_access_token_secret')
			);
		}
		if (is_wp_error($res)) {
			PKP_Store::log('Profil X indisponible : ' . $res->get_error_message());
			set_transient('pkp_x_profile_fail', 1, HOUR_IN_SECONDS);
			return [];
		}
		$data = $res['body']['data'] ?? [];
		if (!is_array($data) || !$data) {
			PKP_Store::log('Profil X : réponse vide (' . substr((string) wp_json_encode($res['body'] ?? []), 0, 300) . ').');
			set_transient('pkp_x_profile_fail', 1, HOUR_IN_SECONDS);
			return [];
		}
		$profile = [
			'name' => (string) ($data['name'] ?? ''),
			'username' => (string) ($data['username'] ?? ''),
			'avatar' => (string) ($data['profile_image_url'] ?? ''),
			'verified' => !empty($data['verified']),
			'verified_type' => (string) ($data['verified_type'] ?? ''),
		];
		set_transient('pkp_x_profile', $profile, 12 * HOUR_IN_SECONDS);
		delete_transient('pkp_x_profile_fail');
		return $profile;
	}

	/**
	 * Test de l'upload d'image (sans publier de tweet).
	 *
	 * @param int $punchline_id
	 * @return string|WP_Error media_id.
	 */
	public static function test_media(int $punchline_id) {
		$image_id = PKP_CPT::image_id($punchline_id);
		if ($image_id <= 0) {
			return new WP_Error('pkp_x_test_no_image', 'Cette punchline n’a pas d’image.');
		}
		return self::upload_media($image_id);
	}

	/**
	 * Retire les liens x.com/twitter.com du texte publié sur X.
	 * Un lien de citation dans une punchline ne doit pas être reposté.
	 */
	public static function strip_x_links(string $text): string {
		$text = str_replace(["\r\n", "\r"], "\n", $text);
		$text = preg_replace('~(?<![\w/])(?:https?://)?(?:www\.|mobile\.)?(?:x|twitter)\.com(?:/[^\s]*)?~i', '', $text);
		$text = preg_replace('/^[ \t]+$/m', '', (string) $text);
		$text = preg_replace("/\n{3,}/", "\n\n", (string) $text);
		return trim((string) $text);
	}

	/**
	 * Publie un tweet unique ou un thread si le texte dépasse la limite.
	 *
	 * @param int    $punchline_id
	 * @param string $text
	 * @return array{id:string,url:string,thread?:bool,count?:int}|WP_Error
	 */
	public static function publish(int $punchline_id, string $text) {
		$text = trim(self::strip_x_links($text));
		if ($text === '') {
			return new WP_Error('pkp_x_empty', 'Texte X vide.');
		}
		if (!self::ready()) {
			return new WP_Error('pkp_x_not_ready', 'X non configuré (clés API ou tokens manquants).');
		}
		$chunks = self::split_thread($text);
		if (count($chunks) <= 1) {
			return self::publish_single($punchline_id, $text);
		}
		// Reprise d'un thread déjà commencé : on ne retente pas le post long.
		$thread_ids = get_post_meta($punchline_id, PKP_CPT::META_X_THREAD_IDS, true);
		if (!empty($thread_ids)) {
			return self::publish_thread($punchline_id, $chunks);
		}
		// Compte X Premium : X peut accepter le texte entier en un seul post.
		// Sinon, on bascule sur un thread découpé.
		$long = self::publish_single($punchline_id, $text, true);
		if (!is_wp_error($long)) {
			return $long;
		}
		return self::publish_thread($punchline_id, $chunks);
	}

	/**
	 * Découpe un texte en tweets numérotés ≤ limite (par défaut 280).
	 * Le découpage suit les paragraphes (séparés par une ligne vide) et ne
	 * coupe jamais une phrase en plein milieu ; un paragraphe trop long est
	 * réparti par phrases entières.
	 *
	 * @param string $text
	 * @param int    $limit 0 = réglage x_max_chars.
	 * @return string[]
	 */
	public static function split_thread(string $text, int $limit = 0): array {
		$text = trim(self::strip_x_links($text));
		if ($text === '') {
			return [];
		}
		if ($limit <= 0) {
			$limit = (int) PKP_Store::effective('x_max_chars');
		}
		if ($limit <= 0) {
			$limit = 280;
		}
		if (self::weighted_length($text) <= $limit) {
			return [$text];
		}

		$reserve = 6;
		$chunks = [];
		for ($attempt = 0; $attempt < 4; $attempt++) {
			$body_limit = max(1, $limit - $reserve);
			$chunks = self::pack_thread($text, $body_limit);
			$n = count($chunks);
			if ($n <= 1) {
				break;
			}
			$needed = strlen(' (' . $n . '/' . $n . ')');
			if ($needed <= $reserve) {
				break;
			}
			$reserve = $needed;
		}
		if (!$chunks) {
			return [$text];
		}
		$n = count($chunks);
		foreach ($chunks as $i => &$chunk) {
			$chunk = rtrim($chunk) . ' (' . ($i + 1) . '/' . $n . ')';
		}
		unset($chunk);
		return array_values($chunks);
	}

	/**
	 * Assemble les tweets (sans suffixe) en respectant paragraphes et phrases.
	 *
	 * @return string[]
	 */
	private static function pack_thread(string $text, int $body_limit): array {
		$paragraphs = preg_split('/\n\s*\n+/u', $text);
		if (!is_array($paragraphs)) {
			$paragraphs = [$text];
		}
		$units = [];
		$prev_para = null;
		$para_idx = 0;
		foreach ($paragraphs as $paragraph) {
			$paragraph = trim((string) $paragraph);
			if ($paragraph === '') {
				continue;
			}
			$para_idx++;
			if (self::weighted_length($paragraph) <= $body_limit) {
				self::push_thread_unit($units, $prev_para, $paragraph, $para_idx);
				continue;
			}
			$normalized = preg_replace('/\s+/u', ' ', $paragraph) ?? $paragraph;
			$normalized = trim($normalized);
			$split = preg_replace('/([.!?…]+(?:["»”’\'\)\]]+)?)\s+/u', "$1\n", $normalized) ?? $normalized;
			$sentences = array_map('trim', explode("\n", $split));
			foreach ($sentences as $sentence) {
				if ($sentence === '') {
					continue;
				}
				if (self::weighted_length($sentence) <= $body_limit) {
					self::push_thread_unit($units, $prev_para, $sentence, $para_idx);
					continue;
				}
				foreach (self::split_long_thread_unit($sentence, $body_limit) as $fragment) {
					self::push_thread_unit($units, $prev_para, $fragment, $para_idx);
				}
			}
		}
		if (!$units) {
			return [$text];
		}
		$chunks = [];
		$current = '';
		foreach ($units as $unit) {
			if ($current === '') {
				$current = $unit['text'];
				continue;
			}
			$candidate = $current . $unit['sep'] . $unit['text'];
			if (self::weighted_length($candidate) <= $body_limit) {
				$current = $candidate;
			} else {
				$chunks[] = $current;
				$current = $unit['text'];
			}
		}
		if (trim($current) !== '') {
			$chunks[] = $current;
		}
		return $chunks;
	}

	private static function push_thread_unit(array &$units, &$prev_para, string $text, int $para_idx): void {
		$text = trim($text);
		if ($text === '') {
			return;
		}
		$sep = '';
		if (!empty($units)) {
			$sep = ($prev_para === $para_idx) ? ' ' : "\n\n";
		}
		$units[] = ['text' => $text, 'sep' => $sep];
		$prev_para = $para_idx;
	}

	/**
	 * Cas limite : une phrase (ou un mot/URL) dépasse à elle seule la limite.
	 * On coupe alors aux espaces, puis en dernier recours par caractères.
	 *
	 * @return string[]
	 */
	private static function split_long_thread_unit(string $text, int $body_limit): array {
		$words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
		if (!is_array($words)) {
			$words = [$text];
		}
		$fragments = [];
		$current = '';
		foreach ($words as $word) {
			if (self::weighted_length($word) > $body_limit) {
				if ($current !== '') {
					$fragments[] = $current;
					$current = '';
				}
				$piece = '';
				$chars = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY);
				if (!is_array($chars)) {
					$chars = [$word];
				}
				foreach ($chars as $char) {
					if ($piece !== '' && self::weighted_length($piece . $char) > $body_limit) {
						$fragments[] = $piece;
						$piece = $char;
					} else {
						$piece .= $char;
					}
				}
				if ($piece !== '') {
					$fragments[] = $piece;
				}
				continue;
			}
			$candidate = $current === '' ? $word : $current . ' ' . $word;
			if ($current !== '' && self::weighted_length($candidate) > $body_limit) {
				$fragments[] = $current;
				$current = $word;
			} else {
				$current = $candidate;
			}
		}
		if ($current !== '') {
			$fragments[] = $current;
		}
		return $fragments ?: [$text];
	}

	/**
	 * @return array{id:string,url:string}|WP_Error
	 */
	private static function publish_single(int $punchline_id, string $text, bool $allow_long = false) {
		$max = (int) PKP_Store::effective('x_max_chars');
		if ($max <= 0) {
			$max = 280;
		}
		$length = self::weighted_length($text);
		if (!$allow_long && $length > $max) {
			return new WP_Error('pkp_x_too_long', 'Texte X trop long (' . $length . '/' . $max . ' caractères pondérés).');
		}
		delete_post_meta($punchline_id, PKP_CPT::META_X_THREAD_IDS);
		delete_post_meta($punchline_id, PKP_CPT::META_X_THREAD_INDEX);
		delete_post_meta($punchline_id, PKP_CPT::META_X_THREAD_COUNT);

		$payload = ['text' => $text];
		$image_id = PKP_CPT::image_id($punchline_id);
		if ($image_id > 0) {
			$media_id = self::upload_media($image_id);
			if (is_wp_error($media_id)) {
				return $media_id;
			}
			$payload['media'] = ['media_ids' => [(string) $media_id]];
		}
		$res = self::post_tweet($payload);
		if (is_wp_error($res)) {
			return $res;
		}
		$id = (string) ($res['body']['data']['id'] ?? '');
		return [
			'id' => $id,
			'url' => $id !== '' ? 'https://x.com/i/status/' . $id : '',
		];
	}

	/**
	 * Publie un thread. Reprend après le dernier tweet réussi en cas de retry.
	 *
	 * @param string[] $chunks
	 * @return array{id:string,url:string,thread:bool,count:int}|WP_Error
	 */
	private static function publish_thread(int $punchline_id, array $chunks) {
		$max = (int) PKP_Store::effective('x_max_chars');
		if ($max <= 0) {
			$max = 280;
		}
		foreach ($chunks as $i => $chunk) {
			if (self::weighted_length($chunk) > $max) {
				return new WP_Error('pkp_x_thread_chunk', 'Tweet ' . ($i + 1) . ' du thread trop long (' . self::weighted_length($chunk) . '/' . $max . ').');
			}
		}

		$ids_raw = get_post_meta($punchline_id, PKP_CPT::META_X_THREAD_IDS, true);
		$ids = [];
		if (is_string($ids_raw) && $ids_raw !== '') {
			$decoded = json_decode($ids_raw, true);
			if (is_array($decoded)) {
				$ids = array_values(array_map('strval', $decoded));
			}
		} elseif (is_array($ids_raw)) {
			$ids = array_values(array_map('strval', $ids_raw));
		}
		$index = (int) get_post_meta($punchline_id, PKP_CPT::META_X_THREAD_INDEX, true);
		if ($index < 0) {
			$index = 0;
		}
		$total = count($chunks);
		if ($index >= $total && !empty($ids)) {
			return [
				'id' => (string) $ids[0],
				'url' => 'https://x.com/i/status/' . (string) $ids[0],
				'thread' => true,
				'count' => $total,
			];
		}

		for ($i = $index; $i < $total; $i++) {
			$payload = ['text' => $chunks[$i]];
			if ($i === 0) {
				$image_id = PKP_CPT::image_id($punchline_id);
				if ($image_id > 0) {
					$media_id = self::upload_media($image_id);
					if (is_wp_error($media_id)) {
						return $media_id;
					}
					$payload['media'] = ['media_ids' => [(string) $media_id]];
				}
			} else {
				$previous = $ids[$i - 1] ?? '';
				if ($previous === '') {
					return new WP_Error('pkp_x_thread_state', 'État du thread incomplet : tweet précédent introuvable.');
				}
				$payload['reply'] = ['in_reply_to_tweet_id' => $previous];
			}

			$res = self::post_tweet($payload);
			if (is_wp_error($res)) {
				return new WP_Error(
					'pkp_x_thread_failed',
					'Thread ' . ($i + 1) . '/' . $total . ' : ' . $res->get_error_message()
				);
			}
			$tweet_id = (string) ($res['body']['data']['id'] ?? '');
			if ($tweet_id === '') {
				return new WP_Error('pkp_x_thread_empty', 'Thread ' . ($i + 1) . '/' . $total . ' : X n’a pas renvoyé d’ID.');
			}
			$ids[$i] = $tweet_id;
			update_post_meta($punchline_id, PKP_CPT::META_X_THREAD_IDS, wp_json_encode($ids));
			update_post_meta($punchline_id, PKP_CPT::META_X_THREAD_INDEX, $i + 1);
			update_post_meta($punchline_id, PKP_CPT::META_X_THREAD_COUNT, $total);
		}

		$first = (string) ($ids[0] ?? '');
		return [
			'id' => $first,
			'url' => $first !== '' ? 'https://x.com/i/status/' . $first : '',
			'thread' => true,
			'count' => $total,
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private static function post_tweet(array $payload) {
		$args = [
			(string) PKP_Store::effective('x_api_key'),
			(string) PKP_Store::effective('x_api_secret'),
			(string) PKP_Store::effective('x_access_token'),
			(string) PKP_Store::effective('x_access_token_secret'),
		];
		$res = self::api_request('POST', 'https://api.x.com/2/tweets', $args[0], $args[1], $args[2], $args[3], [], $payload);
		if (is_wp_error($res)) {
			$res = self::api_request('POST', 'https://api.twitter.com/2/tweets', $args[0], $args[1], $args[2], $args[3], [], $payload);
		}
		return $res;
	}

	private static function percent_encode(string $value): string {
		return str_replace('%7E', '~', rawurlencode($value));
	}

	/**
	 * Longueur pondérée X : la plupart des caractères latins comptent 1,
	 * les emojis et caractères non latins comptent 2.
	 */
	private static function weighted_length(string $text): int {
		if (!function_exists('mb_strlen')) {
			return strlen($text);
		}
		if (!function_exists('mb_ord')) {
			return (int) mb_strlen($text);
		}
		$chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
		if (!is_array($chars)) {
			return (int) mb_strlen($text);
		}
		$total = 0;
		foreach ($chars as $char) {
			$cp = mb_ord($char, 'UTF-8');
			if (($cp >= 0 && $cp <= 4351)
				|| ($cp >= 8192 && $cp <= 8205)
				|| ($cp >= 8208 && $cp <= 8223)
				|| ($cp >= 8242 && $cp <= 8247)) {
				$total += 1;
			} else {
				$total += 2;
			}
		}
		return $total;
	}

	private static function nonce(): string {
		try {
			return bin2hex(random_bytes(16));
		} catch (Throwable $e) {
			return wp_generate_password(32, false, false);
		}
	}

	private static function signature(string $method, string $url, array $params, string $consumer_secret, string $token_secret): string {
		$pairs = [];
		foreach ($params as $k => $v) {
			$values = is_array($v) ? $v : [$v];
			foreach ($values as $one) {
				$pairs[] = [self::percent_encode((string) $k), self::percent_encode((string) $one)];
			}
		}
		usort($pairs, static function (array $a, array $b): int {
			$cmp = strcmp($a[0], $b[0]);
			return $cmp !== 0 ? $cmp : strcmp($a[1], $b[1]);
		});
		$normalized = [];
		foreach ($pairs as $pair) {
			$normalized[] = $pair[0] . '=' . $pair[1];
		}
		$parts = wp_parse_url($url);
		$scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : 'https';
		$host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
		$path = isset($parts['path']) ? (string) $parts['path'] : '';
		$base = strtoupper($method) . '&' . self::percent_encode($scheme . '://' . $host . $path) . '&' . self::percent_encode(implode('&', $normalized));
		$key = self::percent_encode($consumer_secret) . '&' . self::percent_encode($token_secret);
		return base64_encode(hash_hmac('sha1', $base, $key, true));
	}

	/**
	 * Upload une image via l'API média X (OAuth 1.0a, v1.1).
	 *
	 * @param int $attachment_id
	 * @return string|WP_Error media_id
	 */
	private static function upload_media(int $attachment_id) {
		$file = get_attached_file($attachment_id);
		if (!$file || !file_exists($file)) {
			return new WP_Error('pkp_x_no_image', 'Fichier image introuvable.');
		}
		$mime = (string) get_post_mime_type($attachment_id);
		if ($mime === '') {
			$mime = 'image/jpeg';
		}
		$size = (int) filesize($file);
		$limit = ($mime === 'image/gif') ? 15 * 1024 * 1024 : 5 * 1024 * 1024;
		if ($size > $limit) {
			return new WP_Error('pkp_x_image_too_big', 'Image trop lourde pour X (' . round($size / 1048576, 1) . ' Mo, max ' . round($limit / 1048576) . ' Mo).');
		}
		$data = file_get_contents($file);
		if ($data === false || $data === '') {
			return new WP_Error('pkp_x_image_read', 'Impossible de lire l’image.');
		}
		$params = [
			'media_data' => base64_encode($data),
			'media_category' => ($mime === 'image/gif') ? 'tweet_gif' : 'tweet_image',
		];
		$res = self::api_form_request(
			'POST',
			'https://upload.twitter.com/1.1/media/upload.json',
			$params,
			(string) PKP_Store::effective('x_api_key'),
			(string) PKP_Store::effective('x_api_secret'),
			(string) PKP_Store::effective('x_access_token'),
			(string) PKP_Store::effective('x_access_token_secret')
		);
		if (is_wp_error($res)) {
			return $res;
		}
		$media_id = (string) ($res['body']['media_id_string'] ?? $res['body']['media_id'] ?? '');
		if ($media_id === '') {
			return new WP_Error('pkp_x_media_empty', 'X n’a pas renvoyé de media_id.');
		}
		$info = $res['body']['processing_info'] ?? null;
		if (is_array($info)) {
			$state = (string) ($info['state'] ?? '');
			for ($i = 0; $i < 12 && in_array($state, ['pending', 'in_progress'], true); $i++) {
				sleep(2);
				$status_url = 'https://upload.twitter.com/1.1/media/upload.json?command=STATUS&media_id=' . rawurlencode($media_id);
				$status_res = self::api_request(
					'GET',
					$status_url,
					(string) PKP_Store::effective('x_api_key'),
					(string) PKP_Store::effective('x_api_secret'),
					(string) PKP_Store::effective('x_access_token'),
					(string) PKP_Store::effective('x_access_token_secret')
				);
				if (is_wp_error($status_res)) {
					return $status_res;
				}
				$info = $status_res['body']['processing_info'] ?? [];
				$state = is_array($info) ? (string) ($info['state'] ?? '') : '';
			}
			if ($state === 'failed') {
				return new WP_Error('pkp_x_media_failed', 'X a échoué à traiter l’image.');
			}
		}
		return $media_id;
	}

	/**
	 * Requête OAuth 1.0a avec corps form-urlencoded (media upload X).
	 *
	 * @return array|WP_Error
	 */
	private static function api_form_request(
		string $method,
		string $url,
		array $params,
		string $consumer_key,
		string $consumer_secret,
		string $token,
		string $token_secret
	) {
		$oauth = [
			'oauth_consumer_key' => $consumer_key,
			'oauth_nonce' => self::nonce(),
			'oauth_signature_method' => 'HMAC-SHA1',
			'oauth_timestamp' => (string) time(),
			'oauth_version' => '1.0',
		];
		if ($token !== '') {
			$oauth['oauth_token'] = $token;
		}
		$signature_params = array_merge($params, $oauth);
		$oauth['oauth_signature'] = self::signature($method, $url, $signature_params, $consumer_secret, $token_secret);
		ksort($oauth);
		$header = [];
		foreach ($oauth as $k => $v) {
			$header[] = self::percent_encode((string) $k) . '="' . self::percent_encode((string) $v) . '"';
		}
		$res = wp_remote_post($url, [
			'timeout' => 120,
			'headers' => [
				'Authorization' => 'OAuth ' . implode(', ', $header),
				'Content-Type' => 'application/x-www-form-urlencoded',
				'Accept' => 'application/json',
			],
			'body' => http_build_query($params, '', '&', PHP_QUERY_RFC3986),
		]);
		if (is_wp_error($res)) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code($res);
		$raw = (string) wp_remote_retrieve_body($res);
		$body = json_decode($raw, true);
		if ($code < 200 || $code >= 300) {
			$msg = 'X média HTTP ' . $code . '.';
			if (is_array($body) && !empty($body['errors'][0]['message'])) {
				$msg .= ' ' . (string) $body['errors'][0]['message'];
			} elseif (is_array($body) && !empty($body['detail'])) {
				$msg .= ' ' . (string) $body['detail'];
			} elseif ($raw !== '') {
				$msg .= ' ' . substr(wp_strip_all_tags($raw), 0, 280);
			}
			return new WP_Error('pkp_x_media_http', $msg, ['code' => $code]);
		}
		return [
			'code' => $code,
			'body' => is_array($body) ? $body : [],
			'raw_body' => $raw,
		];
	}

	/**
	 * @return array|WP_Error
	 */
	private static function api_request(
		string $method,
		string $url,
		string $consumer_key,
		string $consumer_secret,
		string $token,
		string $token_secret,
		array $oauth_extra = [],
		array $json_body = []
	) {
		$oauth = [
			'oauth_consumer_key' => $consumer_key,
			'oauth_nonce' => self::nonce(),
			'oauth_signature_method' => 'HMAC-SHA1',
			'oauth_timestamp' => (string) time(),
			'oauth_version' => '1.0',
		];
		if ($token !== '') {
			$oauth['oauth_token'] = $token;
		}
		foreach ($oauth_extra as $k => $v) {
			$oauth[(string) $k] = (string) $v;
		}

		$query = [];
		$parts = wp_parse_url($url);
		if (isset($parts['query'])) {
			// parse_str() transforme les points des clés (user.fields) en
			// underscores, ce qui casse la signature OAuth. On décode à la main.
			foreach (explode('&', (string) $parts['query']) as $pair) {
				if ($pair === '') {
					continue;
				}
				$kv = explode('=', $pair, 2);
				$key = rawurldecode($kv[0]);
				$value = rawurldecode($kv[1] ?? '');
				if ($key !== '') {
					$query[$key] = $value;
				}
			}
		}
		$signature_params = array_merge($query, $oauth);
		$oauth['oauth_signature'] = self::signature($method, $url, $signature_params, $consumer_secret, $token_secret);

		ksort($oauth);
		$header = [];
		foreach ($oauth as $k => $v) {
			$header[] = self::percent_encode((string) $k) . '="' . self::percent_encode((string) $v) . '"';
		}

		$args = [
			'method' => strtoupper($method),
			'timeout' => 45,
			'headers' => [
				'Authorization' => 'OAuth ' . implode(', ', $header),
				'Accept' => 'application/json',
			],
		];
		if (!empty($json_body)) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body'] = wp_json_encode($json_body);
		}

		$res = wp_remote_request($url, $args);
		if (is_wp_error($res)) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code($res);
		$raw = (string) wp_remote_retrieve_body($res);
		$body = json_decode($raw, true);
		if ($code < 200 || $code >= 300) {
			$msg = 'X HTTP ' . $code . '.';
			if (is_array($body) && !empty($body['detail'])) {
				$msg .= ' ' . (string) $body['detail'];
			} elseif (is_array($body) && !empty($body['title'])) {
				$msg .= ' ' . (string) $body['title'];
			} elseif ($raw !== '') {
				$msg .= ' ' . substr(wp_strip_all_tags($raw), 0, 280);
			}
			return new WP_Error('pkp_x_http', $msg, ['code' => $code]);
		}
		return [
			'code' => $code,
			'body' => is_array($body) ? $body : [],
			'raw_body' => $raw,
		];
	}
}
