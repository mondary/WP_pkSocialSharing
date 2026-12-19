<?php
/**
 * Publication LinkedIn (post texte, français).
 *
 * @package PK_Punchline_Sharing
 */

if (!defined('ABSPATH')) {
	exit;
}

final class PKP_LinkedIn {

	public static function ready(): bool {
		return trim((string) PKP_Store::effective('linkedin_access_token')) !== ''
			&& trim((string) PKP_Store::effective('linkedin_author_urn')) !== '';
	}

	public static function label(): string {
		if (!self::ready()) {
			return 'Non configuré';
		}
		return PKP_Store::inherited('linkedin_access_token') ? 'Connecté (hérité)' : 'Connecté';
	}

	/**
	 * Test en lecture seule (userinfo puis /v2/me).
	 *
	 * @return string|WP_Error
	 */
	public static function test() {
		$refresh = self::maybe_refresh_token();
		if (is_wp_error($refresh)) {
			return $refresh;
		}
		$token = trim((string) PKP_Store::effective('linkedin_access_token'));
		if ($token === '') {
			return new WP_Error('pkp_li_no_token', 'Token LinkedIn manquant.');
		}
		$res = wp_remote_get('https://api.linkedin.com/v2/userinfo', [
			'timeout' => 30,
			'headers' => ['Authorization' => 'Bearer ' . $token],
		]);
		if (!is_wp_error($res)) {
			$code = (int) wp_remote_retrieve_response_code($res);
			$body = json_decode((string) wp_remote_retrieve_body($res), true);
			if ($code === 200 && is_array($body)) {
				$name = trim((string) ($body['name'] ?? ''));
				$sub = trim((string) ($body['sub'] ?? ''));
				return $name !== '' ? $name . ($sub !== '' ? ' (' . $sub . ')' : '') : 'Token valide';
			}
		}

		$res = wp_remote_get('https://api.linkedin.com/v2/me', [
			'timeout' => 30,
			'headers' => [
				'Authorization' => 'Bearer ' . $token,
				'X-Restli-Protocol-Version' => '2.0.0',
			],
		]);
		if (is_wp_error($res)) {
			return new WP_Error('pkp_li_test_network', 'LinkedIn réseau : ' . $res->get_error_message());
		}
		$code = (int) wp_remote_retrieve_response_code($res);
		$body = json_decode((string) wp_remote_retrieve_body($res), true);
		if ($code !== 200 || !is_array($body)) {
			return new WP_Error('pkp_li_test_failed', 'LinkedIn HTTP ' . $code . ' : token refusé ou expiré.');
		}
		$name = trim((string) (($body['localizedFirstName'] ?? '') . ' ' . ($body['localizedLastName'] ?? '')));
		return $name !== '' ? $name : 'Token valide (id ' . (string) ($body['id'] ?? '?') . ')';
	}

	/**
	 * Profil LinkedIn (nom + avatar) pour les aperçus, mis en cache 12 h.
	 *
	 * @return array{name:string,picture:string}
	 */
	public static function profile(): array {
		$cached = get_transient('pkp_li_profile');
		if (is_array($cached)) {
			return $cached;
		}
		if (get_transient('pkp_li_profile_fail')) {
			return [];
		}
		$token = trim((string) PKP_Store::effective('linkedin_access_token'));
		if ($token === '') {
			return [];
		}
		$res = wp_remote_get('https://api.linkedin.com/v2/userinfo', [
			'timeout' => 10,
			'headers' => ['Authorization' => 'Bearer ' . $token],
		]);
		if (is_wp_error($res)) {
			PKP_Store::log('Profil LinkedIn indisponible : ' . $res->get_error_message());
			set_transient('pkp_li_profile_fail', 1, HOUR_IN_SECONDS);
			return [];
		}
		$code = (int) wp_remote_retrieve_response_code($res);
		$body = json_decode((string) wp_remote_retrieve_body($res), true);
		if ($code !== 200 || !is_array($body)) {
			PKP_Store::log('Profil LinkedIn : HTTP ' . $code . '.');
			set_transient('pkp_li_profile_fail', 1, HOUR_IN_SECONDS);
			return [];
		}
		$profile = [
			'name' => (string) ($body['name'] ?? ''),
			'picture' => (string) ($body['picture'] ?? ''),
		];
		set_transient('pkp_li_profile', $profile, 12 * HOUR_IN_SECONDS);
		delete_transient('pkp_li_profile_fail');
		return $profile;
	}

	/**
	 * Test de l'upload d'image (sans publier de post).
	 *
	 * @param int $punchline_id
	 * @return string|WP_Error URN LinkedIn.
	 */
	public static function test_media(int $punchline_id) {
		$image_id = PKP_CPT::image_id($punchline_id);
		if ($image_id <= 0) {
			return new WP_Error('pkp_li_test_no_image', 'Cette punchline n’a pas d’image.');
		}
		return self::upload_image($image_id);
	}

	/**
	 * Publie un post texte.
	 *
	 * @param int    $punchline_id
	 * @param string $text
	 * @return array{urn:string,url:string}|WP_Error
	 */
	public static function publish(int $punchline_id, string $text) {
		$text = trim($text);
		if ($text === '') {
			return new WP_Error('pkp_li_empty', 'Texte LinkedIn vide.');
		}
		$max = (int) PKP_Store::effective('linkedin_max_chars');
		if ($max > 0 && function_exists('mb_strlen') && mb_strlen($text) > $max) {
			return new WP_Error('pkp_li_too_long', 'Texte LinkedIn trop long (' . mb_strlen($text) . '/' . $max . ').');
		}

		$refresh = self::maybe_refresh_token();
		if (is_wp_error($refresh)) {
			return $refresh;
		}

		$token = trim((string) PKP_Store::effective('linkedin_access_token'));
		$author = trim((string) PKP_Store::effective('linkedin_author_urn'));
		if ($token === '' || $author === '') {
			return new WP_Error('pkp_li_not_ready', 'LinkedIn non configuré (token ou author URN manquant).');
		}

		$visibility = trim((string) PKP_Store::effective('linkedin_visibility'));
		if (!in_array($visibility, ['PUBLIC', 'CONNECTIONS'], true)) {
			$visibility = 'PUBLIC';
		}

		$payload = [
			'author' => $author,
			'commentary' => $text,
			'visibility' => $visibility,
			'distribution' => [
				'feedDistribution' => 'MAIN_FEED',
				'targetEntities' => [],
				'thirdPartyDistributionChannels' => [],
			],
			'lifecycleState' => 'PUBLISHED',
			'isReshareDisabledByAuthor' => false,
		];
		$image_id = PKP_CPT::image_id($punchline_id);
		if ($image_id > 0) {
			$image_urn = self::upload_image($image_id);
			if (is_wp_error($image_urn)) {
				return $image_urn;
			}
			$alt = wp_strip_all_tags(get_the_title($punchline_id));
			if ($alt === '') {
				$alt = 'Punchline';
			}
			if (function_exists('mb_substr')) {
				$alt = mb_substr($alt, 0, 300);
			} else {
				$alt = substr($alt, 0, 300);
			}
			$payload['content'] = [
				'media' => [
					'altText' => $alt,
					'id' => $image_urn,
				],
			];
		}
		$idem = 'pkp-' . $punchline_id . '-' . substr(hash('sha256', $text), 0, 24);

		$res = self::post_versioned('/rest/posts', $payload, $token, $idem);
		if (is_wp_error($res)) {
			$data = $res->get_error_data();
			$code = is_array($data) ? (int) ($data['code'] ?? 0) : 0;
			if ($code === 401) {
				$refresh = self::maybe_refresh_token(true);
				if (!is_wp_error($refresh)) {
					$token = trim((string) PKP_Store::effective('linkedin_access_token'));
					$res = self::post_versioned('/rest/posts', $payload, $token, $idem);
				}
			}
		}
		if (is_wp_error($res)) {
			return $res;
		}

		$urn = '';
		if (isset($res['headers']['x-restli-id'])) {
			$urn = (string) $res['headers']['x-restli-id'];
		}
		if ($urn === '' && isset($res['body']['id'])) {
			$urn = (string) $res['body']['id'];
		}

		$url = '';
		if ($urn !== '') {
			$url = 'https://www.linkedin.com/feed/update/' . $urn . '/';
		}

		return [
			'urn' => $urn,
			'url' => $url,
		];
	}

	/**
	 * Rafraîchit le token si expiré (ou si forcé).
	 *
	 * @param bool $force
	 * @return true|WP_Error
	 */
	private static function maybe_refresh_token(bool $force = false) {
		$expires = (int) PKP_Store::effective('linkedin_access_expires_at');
		if (!$force && ($expires <= 0 || time() < $expires)) {
			return true;
		}

		// Récupère d'abord un éventuel token plus récent reconnecté dans PK SocialSharing.
		$before_token = trim((string) PKP_Store::effective('linkedin_access_token'));
		$synced = PKP_Store::sync_linkedin_from_old();
		$after_token = trim((string) PKP_Store::effective('linkedin_access_token'));
		$after_expires = (int) PKP_Store::effective('linkedin_access_expires_at');
		if ($synced > 0 && $after_token !== '' && $after_token !== $before_token && ($after_expires <= 0 || time() < $after_expires)) {
			PKP_Store::log('LinkedIn : token synchronisé depuis PK SocialSharing.');
			return true;
		}

		$refresh_token = trim((string) PKP_Store::effective('linkedin_refresh_token'));
		$client_id = trim((string) PKP_Store::effective('linkedin_client_id'));
		$client_secret = trim((string) PKP_Store::effective('linkedin_client_secret'));
		$refresh_expires = (int) PKP_Store::effective('linkedin_refresh_expires_at');

		if ($refresh_token === '') {
			return new WP_Error('pkp_li_no_refresh', 'Token LinkedIn expiré et aucun refresh token. Reconnecte LinkedIn depuis PK SocialSharing.');
		}
		if ($client_id === '' || $client_secret === '') {
			return new WP_Error('pkp_li_no_client', 'Token LinkedIn expiré : Client ID / Secret manquants pour le refresh.');
		}
		if ($refresh_expires > 0 && time() >= $refresh_expires) {
			return new WP_Error('pkp_li_refresh_expired', 'Refresh token LinkedIn expiré. Reconnecte LinkedIn depuis PK SocialSharing.');
		}

		$res = wp_remote_post('https://www.linkedin.com/oauth/v2/accessToken', [
			'timeout' => 30,
			'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
			'body' => [
				'grant_type' => 'refresh_token',
				'refresh_token' => $refresh_token,
				'client_id' => $client_id,
				'client_secret' => $client_secret,
			],
		]);
		if (is_wp_error($res)) {
			return new WP_Error('pkp_li_refresh_network', 'Refresh LinkedIn réseau : ' . $res->get_error_message());
		}
		$code = (int) wp_remote_retrieve_response_code($res);
		$body = json_decode((string) wp_remote_retrieve_body($res), true);
		if ($code < 200 || $code >= 300 || !is_array($body)) {
			$msg = is_array($body) ? (string) ($body['error_description'] ?? $body['error'] ?? '') : '';
			return new WP_Error('pkp_li_refresh_failed', 'Refresh LinkedIn HTTP ' . $code . ($msg !== '' ? ' : ' . $msg : ''));
		}
		$access_token = trim((string) ($body['access_token'] ?? ''));
		if ($access_token === '') {
			return new WP_Error('pkp_li_refresh_empty', 'LinkedIn a renvoyé un access token vide.');
		}
		$expires_in = (int) ($body['expires_in'] ?? 0);
		$new_refresh = trim((string) ($body['refresh_token'] ?? $refresh_token));
		$refresh_expires_in = (int) ($body['refresh_token_expires_in'] ?? 0);

		PKP_Store::update([
			'linkedin_access_token' => $access_token,
			'linkedin_access_expires_at' => $expires_in > 0 ? time() + $expires_in - 60 : 0,
			'linkedin_refresh_token' => $new_refresh,
			'linkedin_refresh_expires_at' => $refresh_expires_in > 0 ? time() + $refresh_expires_in - 60 : $refresh_expires,
		]);
		PKP_Store::log('LinkedIn : access token rafraîchi.');
		return true;
	}

	/**
	 * Upload une image dans la médiathèque LinkedIn et attend qu'elle soit prête.
	 *
	 * @param int $attachment_id
	 * @return string|WP_Error URN de l'image LinkedIn.
	 */
	private static function upload_image(int $attachment_id) {
		$token = trim((string) PKP_Store::effective('linkedin_access_token'));
		$author = trim((string) PKP_Store::effective('linkedin_author_urn'));
		if ($token === '' || $author === '') {
			return new WP_Error('pkp_li_not_ready', 'LinkedIn non configuré (token ou author URN manquant).');
		}
		$file = get_attached_file($attachment_id);
		if (!$file || !file_exists($file)) {
			return new WP_Error('pkp_li_no_image', 'Fichier image introuvable.');
		}
		$mime = (string) get_post_mime_type($attachment_id);
		if ($mime === '') {
			$mime = 'image/jpeg';
		}
		$upload_file = $file;
		$temp_file = '';
		if ($mime === 'image/gif') {
			$editor = wp_get_image_editor($file);
			if (!is_wp_error($editor)) {
				if (!function_exists('wp_tempnam')) {
					require_once ABSPATH . 'wp-admin/includes/file.php';
				}
				$temp_file = wp_tempnam('pkp-gif-frame') . '.jpg';
				$saved = $editor->save($temp_file, 'image/jpeg');
				if (!is_wp_error($saved) && !empty($saved['path']) && file_exists($saved['path'])) {
					$upload_file = $saved['path'];
					$mime = 'image/jpeg';
				}
			}
		}

		try {
			$res = self::post_versioned('/rest/images?action=initializeUpload', [
				'initializeUploadRequest' => ['owner' => $author],
			], $token, 'pkp-img-' . $attachment_id . '-' . time());
			if (is_wp_error($res)) {
				return $res;
			}
			$image_urn = (string) ($res['body']['value']['image'] ?? '');
			$upload_url = (string) ($res['body']['value']['uploadUrl'] ?? '');
			if ($image_urn === '' || $upload_url === '') {
				return new WP_Error('pkp_li_image_init', 'LinkedIn n’a pas renvoyé image/uploadUrl.');
			}
			$put = wp_remote_request($upload_url, [
				'method' => 'PUT',
				'timeout' => 90,
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Content-Type' => $mime,
				],
				'body' => file_get_contents($upload_file),
			]);
			if (is_wp_error($put)) {
				return $put;
			}
			$code = (int) wp_remote_retrieve_response_code($put);
			if ($code < 200 || $code >= 300) {
				return new WP_Error('pkp_li_image_upload', 'Upload image LinkedIn HTTP ' . $code . '.');
			}
			$wait = self::wait_image($image_urn, $token);
			if (is_wp_error($wait)) {
				return $wait;
			}
			return $image_urn;
		} finally {
			if ($temp_file !== '' && file_exists($temp_file)) {
				wp_delete_file($temp_file);
			}
		}
	}

	/**
	 * @return true|WP_Error
	 */
	private static function wait_image(string $urn, string $token) {
		$version = self::normalize_version((string) PKP_Store::effective('linkedin_version'));
		if ($version === '') {
			$version = gmdate('Ym');
		}
		$last = null;
		for ($i = 0; $i < 15; $i++) {
			$headers = [
				'Authorization' => 'Bearer ' . $token,
				'LinkedIn-Version' => $version,
				'X-Restli-Protocol-Version' => '2.0.0',
			];
			$res = wp_remote_get('https://api.linkedin.com/rest/images/' . rawurlencode($urn), [
				'timeout' => 30,
				'headers' => $headers,
			]);
			if (is_wp_error($res)) {
				$last = $res;
			} else {
				$code = (int) wp_remote_retrieve_response_code($res);
				$body = json_decode((string) wp_remote_retrieve_body($res), true);
				if ($code === 403) {
					unset($headers['LinkedIn-Version']);
					$res = wp_remote_get('https://api.linkedin.com/rest/images/' . rawurlencode($urn), [
						'timeout' => 30,
						'headers' => $headers,
					]);
					if (!is_wp_error($res)) {
						$code = (int) wp_remote_retrieve_response_code($res);
						$body = json_decode((string) wp_remote_retrieve_body($res), true);
					}
				}
				$status = is_array($body) ? (string) ($body['status'] ?? '') : '';
				if ($status === 'AVAILABLE') {
					return true;
				}
				if ($status === 'PROCESSING_FAILED') {
					return new WP_Error('pkp_li_image_failed', 'LinkedIn a reçu l’image mais son traitement a échoué.');
				}
			}
			if ($i < 14) {
				sleep(2);
			}
		}
		if (is_wp_error($last)) {
			return $last;
		}
		return new WP_Error('pkp_li_image_timeout', 'LinkedIn n’a pas fini de traiter l’image. Réessaie dans quelques secondes.');
	}

	/**
	 * POST /rest/posts avec repli de version sur HTTP 426.
	 *
	 * @return array|WP_Error
	 */
	private static function post_versioned(string $path, array $payload, string $token, string $idem) {
		$configured = trim((string) PKP_Store::effective('linkedin_version'));
		$base = self::normalize_version($configured);
		$versions = [];
		$cursor = $base !== '' ? $base : gmdate('Ym');
		for ($i = 0; $i < 7; $i++) {
			$versions[] = $cursor;
			$cursor = gmdate('Ym', (int) strtotime($cursor . '01 -1 month'));
		}

		$last = null;
		foreach ($versions as $version) {
			$res = self::api_post($path, $payload, $token, [
				'LinkedIn-Version' => $version,
				'X-Restli-Protocol-Version' => '2.0.0',
				'X-Restli-Idempotency-Key' => $idem,
			]);
			if (!is_wp_error($res)) {
				if ($version !== $configured) {
					PKP_Store::update(['linkedin_version' => $version]);
				}
				return $res;
			}
			$last = $res;
			$data = $res->get_error_data();
			$code = is_array($data) ? (int) ($data['code'] ?? 0) : 0;
			if ($code !== 426) {
				return $res;
			}
		}
		return $last ?: new WP_Error('pkp_li_version', 'Aucune version LinkedIn acceptée.');
	}

	private static function normalize_version(string $raw): string {
		$raw = trim($raw);
		if (preg_match('/^([0-9]{4})([0-9]{2})(?:\.[0-9]{2})?$/', $raw, $m)) {
			return $m[1] . $m[2];
		}
		$digits = preg_replace('/[^0-9]/', '', $raw) ?? '';
		if (preg_match('/^[0-9]{6}$/', $digits)) {
			return $digits;
		}
		if (preg_match('/^[0-9]{8}$/', $digits)) {
			return substr($digits, 0, 6);
		}
		return '';
	}

	/**
	 * @return array|WP_Error
	 */
	private static function api_post(string $path, array $payload, string $token, array $extra_headers = []) {
		$res = wp_remote_post('https://api.linkedin.com' . $path, [
			'timeout' => 45,
			'headers' => array_merge([
				'Authorization' => 'Bearer ' . $token,
				'Content-Type' => 'application/json',
			], $extra_headers),
			'body' => wp_json_encode($payload),
		]);
		if (is_wp_error($res)) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code($res);
		$raw = (string) wp_remote_retrieve_body($res);
		$body = json_decode($raw, true);
		$headers = [];
		$hdrs = wp_remote_retrieve_headers($res);
		if ($hdrs) {
			foreach ($hdrs as $k => $v) {
				$headers[strtolower((string) $k)] = is_array($v) ? implode(',', $v) : (string) $v;
			}
		}
		if ($code < 200 || $code >= 300) {
			$msg = 'LinkedIn HTTP ' . $code . '.';
			if (is_array($body) && !empty($body['message'])) {
				$msg .= ' ' . (string) $body['message'];
			} elseif (is_array($body) && !empty($body['error_description'])) {
				$msg .= ' ' . (string) $body['error_description'];
			}
			return new WP_Error('pkp_li_http', $msg, ['code' => $code]);
		}
		return [
			'code' => $code,
			'headers' => $headers,
			'body' => is_array($body) ? $body : [],
		];
	}
}
