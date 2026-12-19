<?php
/**
 * Traduction FR → EN pour les punchlines X.
 *
 * Providers : Gemini, DeepL, MyMemory, OpenCode (OpenAI-compatible).
 * Hérite des clés de PK SocialSharing quand elles ne sont pas saisies ici.
 *
 * @package PK_Punchline_Sharing
 */

if (!defined('ABSPATH')) {
	exit;
}

final class PKP_Translator {

	const GEMINI_FALLBACK_MODEL = 'gemini-3.1-flash-lite';

	/**
	 * Provider effectif. '' = aucun.
	 */
	public static function provider(): string {
		$provider = trim((string) PKP_Store::effective('translate_provider'));
		return in_array($provider, ['gemini', 'deepl', 'mymemory', 'opencode', 'openai_compat', 'zai_glm'], true) ? $provider : '';
	}

	public static function ready(): bool {
		$provider = self::provider();
		if ($provider === '') {
			return false;
		}
		switch ($provider) {
			case 'gemini':
				return trim((string) PKP_Store::effective('translate_gemini_key')) !== '';
			case 'deepl':
				return trim((string) PKP_Store::effective('translate_deepl_key')) !== '';
			case 'mymemory':
				return true;
			case 'opencode':
				return trim((string) PKP_Store::effective('translate_opencode_key')) !== '';
			case 'openai_compat':
				$old = PKP_Store::old();
				return !empty($old['translate_openai_compat_endpoint']);
			case 'zai_glm':
				$old = PKP_Store::old();
				return !empty($old['translate_zai_key']);
			default:
				return false;
		}
	}

	public static function label(): string {
		$provider = self::provider();
		$labels = [
			'gemini' => 'Gemini',
			'deepl' => 'DeepL',
			'mymemory' => 'MyMemory',
			'opencode' => 'OpenCode',
			'openai_compat' => 'OpenAI-compatible',
			'zai_glm' => 'Z.AI GLM',
		];
		return $labels[$provider] ?? 'Aucun';
	}

	/**
	 * Traduit un texte français vers l'anglais.
	 *
	 * @param string $text
	 * @param int    $max_chars 0 = pas de budget strict.
	 * @return string|WP_Error
	 */
	public static function translate(string $text, int $max_chars = 0) {
		$text = trim($text);
		if ($text === '') {
			return new WP_Error('pkp_tr_empty', 'Texte vide.');
		}
		$provider = self::provider();
		if ($provider === '') {
			return new WP_Error('pkp_tr_none', 'Aucun provider de traduction configuré (Réglages → Traduction).');
		}

		$provider_fingerprint = $provider;
		if ($provider === 'gemini') {
			$provider_fingerprint .= ':' . (string) PKP_Store::effective('translate_gemini_model');
		}
		$cache_key = 'pkp_tr_' . md5($provider_fingerprint . '|' . $max_chars . '|v7|' . $text);
		$cached = get_transient($cache_key);
		if (is_string($cached) && $cached !== '') {
			return $cached;
		}

		$source = (string) PKP_Store::effective('translate_source_lang');
		$target = (string) PKP_Store::effective('translate_target_lang');
		$source = $source !== '' ? $source : 'fr';
		$target = $target !== '' ? $target : 'en';
		$full = ($max_chars === 0);

		$result = self::dispatch($text, $source, $target, $provider, $max_chars, false, $full);
		if (is_wp_error($result)) {
			return $result;
		}

		$result = self::clean_output((string) $result);
		if ($result === '') {
			return new WP_Error('pkp_tr_empty_result', 'Traduction vide.');
		}
		// Les modèles ajoutent parfois des emojis décoratifs absents de la source.
		$emoji_re = '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}]+/u';
		if (!preg_match($emoji_re, $text)) {
			$stripped = preg_replace($emoji_re, '', $result);
			if (is_string($stripped)) {
				$stripped = self::clean_output($stripped);
				if ($stripped !== '') {
					$result = $stripped;
				}
			}
		}
		if (self::looks_french($result)) {
			return new WP_Error('pkp_tr_not_translated', 'La traduction semble être restée en français : « ' . self::shorten($result, 120) . ' ».');
		}
		if ($max_chars > 0 && self::mb_length($result) > $max_chars) {
			// Deuxième chance : demande explicite de condenser.
			$retry = self::dispatch($text, $source, $target, $provider, $max_chars, true, $full);
			if (!is_wp_error($retry)) {
				$retry = self::clean_output((string) $retry);
				if ($retry !== '' && !self::looks_french($retry) && self::mb_length($retry) <= $max_chars) {
					$result = $retry;
				}
			}
		}
		if ($max_chars > 0 && self::mb_length($result) > $max_chars) {
			return new WP_Error(
				'pkp_tr_too_long',
				'Traduction trop longue pour X (' . self::mb_length($result) . '/' . $max_chars . ' caractères). Raccourcis la punchline FR ou saisis la version EN à la main.'
			);
		}

		set_transient($cache_key, $result, WEEK_IN_SECONDS);
		return $result;
	}

	/**
	 * @param string $text
	 * @param string $source
	 * @param string $target
	 * @param string $provider
	 * @param int    $max_chars
	 * @param bool   $condense
	 * @return string|WP_Error
	 */
	private static function dispatch(string $text, string $source, string $target, string $provider, int $max_chars = 0, bool $condense = false, bool $full = false) {
		switch ($provider) {
			case 'gemini':
				return self::via_gemini($text, $target, $max_chars, $condense, $full);
			case 'deepl':
				return self::via_deepl($text, $source, $target);
			case 'mymemory':
				return self::via_mymemory($text, $source, $target);
			case 'opencode':
				return self::via_opencode($text, $target, $max_chars, $condense, $full);
			case 'openai_compat':
			case 'zai_glm':
				return self::via_legacy_provider($text, $target, $provider, $max_chars, $condense, $full);
			default:
				return new WP_Error('pkp_tr_unknown', 'Provider inconnu : ' . $provider);
		}
	}

	/**
	 * @return string|WP_Error
	 */
	private static function via_gemini(string $text, string $target, int $max_chars, bool $condense, bool $full = false) {
		$key = trim((string) PKP_Store::effective('translate_gemini_key'));
		if ($key === '') {
			return new WP_Error('pkp_tr_gemini_nokey', 'Gemini : clé API manquante.');
		}
		$primary = trim((string) PKP_Store::effective('translate_gemini_model'));
		if ($primary === '') {
			$primary = 'gemini-3.5-flash-lite';
		}
		$models = [$primary, self::GEMINI_FALLBACK_MODEL];
		$models = array_values(array_unique(array_filter($models)));
		$last = null;
		foreach ($models as $model) {
			$endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent?key=' . rawurlencode($key);
			$res = self::llm_request($endpoint, '', '', 'gemini', $text, $target, $max_chars, $condense, $full);
			if (!is_wp_error($res)) {
				return $res;
			}
			$last = $res;
			if (stripos($res->get_error_message(), '429') !== false) {
				break;
			}
		}
		return $last ?: new WP_Error('pkp_tr_gemini_failed', 'Gemini : aucun modèle disponible.');
	}

	/**
	 * @return string|WP_Error
	 */
	private static function via_deepl(string $text, string $source, string $target) {
		$key = trim((string) PKP_Store::effective('translate_deepl_key'));
		if ($key === '') {
			return new WP_Error('pkp_tr_deepl_nokey', 'DeepL : clé API manquante.');
		}
		$free = (int) PKP_Store::effective('translate_deepl_free') === 1;
		if ($free && substr($key, -3) !== ':fx') {
			$key .= ':fx';
		}
		$host = $free ? 'https://api-free.deepl.com' : 'https://api.deepl.com';
		$res = wp_remote_post($host . '/v2/translate', [
			'timeout' => 45,
			'headers' => [
				'Authorization' => 'DeepL-Auth-Key ' . $key,
				'Content-Type' => 'application/x-www-form-urlencoded',
			],
			'body' => http_build_query([
				'text' => $text,
				'source_lang' => strtoupper($source),
				'target_lang' => strtoupper($target),
			]),
		]);
		if (is_wp_error($res)) {
			return new WP_Error('pkp_tr_deepl_network', 'DeepL réseau : ' . $res->get_error_message());
		}
		$code = (int) wp_remote_retrieve_response_code($res);
		$body = json_decode((string) wp_remote_retrieve_body($res), true);
		if ($code !== 200 || !is_array($body)) {
			return new WP_Error('pkp_tr_deepl_http', 'DeepL HTTP ' . $code . ' : ' . substr((string) wp_remote_retrieve_body($res), 0, 200));
		}
		$translated = trim((string) ($body['translations'][0]['text'] ?? ''));
		if ($translated === '') {
			return new WP_Error('pkp_tr_deepl_empty', 'DeepL : réponse vide.');
		}
		return $translated;
	}

	/**
	 * @return string|WP_Error
	 */
	private static function via_mymemory(string $text, string $source, string $target) {
		$params = [
			'q' => $text,
			'langpair' => $source . '|' . $target,
		];
		$email = trim((string) PKP_Store::effective('translate_mymemory_email'));
		if ($email !== '' && is_email($email)) {
			$params['de'] = $email;
		}
		$res = wp_remote_get('https://api.mymemory.translated.net/get?' . http_build_query($params), ['timeout' => 30]);
		if (is_wp_error($res)) {
			return new WP_Error('pkp_tr_mm_network', 'MyMemory réseau : ' . $res->get_error_message());
		}
		$code = (int) wp_remote_retrieve_response_code($res);
		$body = json_decode((string) wp_remote_retrieve_body($res), true);
		if ($code !== 200 || !is_array($body)) {
			return new WP_Error('pkp_tr_mm_http', 'MyMemory HTTP ' . $code);
		}
		$translated = trim((string) ($body['responseData']['translatedText'] ?? ''));
		if ($translated === '' || stripos($translated, 'MYMEMORY WARNING') !== false || stripos($translated, 'INVALID') !== false) {
			return new WP_Error('pkp_tr_mm_empty', 'MyMemory : ' . $translated);
		}
		return $translated;
	}

	/**
	 * @return string|WP_Error
	 */
	private static function via_opencode(string $text, string $target, int $max_chars, bool $condense, bool $full = false) {
		$key = trim((string) PKP_Store::effective('translate_opencode_key'));
		if ($key === '') {
			return new WP_Error('pkp_tr_oc_nokey', 'OpenCode : clé API manquante.');
		}
		$endpoint = trim((string) PKP_Store::effective('translate_opencode_endpoint'));
		if ($endpoint === '') {
			$endpoint = 'https://opencode.ai/zen/v1';
		}
		$endpoint = rtrim($endpoint, '/') . '/chat/completions';
		$model = trim((string) PKP_Store::effective('translate_opencode_model'));
		if ($model === '') {
			$model = 'big-pickle';
		}
		return self::llm_request($endpoint, $key, $model, 'openai', $text, $target, $max_chars, $condense, $full);
	}

	/**
	 * Providers hérités de PK SocialSharing (OpenAI-compatible / Z.AI).
	 *
	 * @return string|WP_Error
	 */
	private static function via_legacy_provider(string $text, string $target, string $provider, int $max_chars, bool $condense, bool $full = false) {
		$old = PKP_Store::old();
		if ($provider === 'zai_glm') {
			$endpoint = rtrim((string) ($old['translate_zai_endpoint'] ?? 'https://open.bigmodel.cn/api/paas/v4'), '/') . '/chat/completions';
			$key = (string) ($old['translate_zai_key'] ?? '');
			$model = (string) ($old['translate_zai_model'] ?? 'glm-4-flash');
			return self::llm_request($endpoint, $key, $model, 'openai', $text, $target, $max_chars, $condense, $full);
		}
		$endpoint = rtrim((string) ($old['translate_openai_compat_endpoint'] ?? ''), '/') . '/chat/completions';
		$key = (string) ($old['translate_openai_compat_key'] ?? '');
		$model = (string) ($old['translate_openai_compat_model'] ?? '');
		if ($endpoint === '/chat/completions') {
			return new WP_Error('pkp_tr_legacy_endpoint', 'Endpoint OpenAI-compatible manquant dans PK SocialSharing.');
		}
		return self::llm_request($endpoint, $key, $model, 'openai', $text, $target, $max_chars, $condense, $full);
	}

	/**
	 * Appel LLM générique (Gemini generateContent ou chat/completions).
	 *
	 * @param string $endpoint
	 * @param string $key
	 * @param string $model
	 * @param string $format gemini|openai
	 * @param string $text
	 * @param string $target
	 * @param int    $max_chars
	 * @param bool   $condense
	 * @return string|WP_Error
	 */
	private static function llm_request(string $endpoint, string $key, string $model, string $format, string $text, string $target, int $max_chars, bool $condense, bool $full = false) {
		$last_call = (float) get_transient('pkp_tr_rate_limit');
		if ($last_call > 0) {
			$sleep = 3 - (microtime(true) - $last_call);
			if ($sleep > 0) {
				usleep((int) min($sleep * 1000000, 4000000));
			}
		}
		set_transient('pkp_tr_rate_limit', microtime(true), 30);

		if ($full) {
			$system = 'You are a professional translator. Translate the entire French text into English, paragraph by paragraph. Preserve all ideas, examples, nuances and paragraph breaks. Do not summarize, shorten or omit anything. Output only the translation, with no comments or quotes.';
		} else {
			$system = 'You are a professional bilingual copywriter. Translate the French punchline into natural, idiomatic English. Stay faithful to the meaning: do not add new ideas, images or details. Keep the tone, humor and rhythm. Do not add quotes, comments or explanations. Do not add emojis if the source has none. ';
			if ($max_chars > 0) {
				$system .= 'The result MUST be at most ' . $max_chars . ' characters including spaces. ';
			}
			if ($condense) {
				$system .= 'Condense the meaning if needed, but keep it self-contained and end with normal punctuation. ';
			}
			$system .= 'Output only the translated punchline.';
		}

		if ($format === 'gemini') {
			$body = [
				'system_instruction' => ['parts' => [['text' => $system]]],
				'contents' => [['role' => 'user', 'parts' => [['text' => $text]]]],
				'generationConfig' => [
					'temperature' => $condense ? 0.4 : 0.25,
					'maxOutputTokens' => $full ? 4096 : 2048,
				],
			];
			$headers = ['Content-Type' => 'application/json'];
		} else {
			$body = [
				'model' => $model,
				'messages' => [
					['role' => 'system', 'content' => $system],
					['role' => 'user', 'content' => $text],
				],
				'temperature' => $condense ? 0.4 : 0.25,
				'stream' => false,
				'max_tokens' => $full ? 4096 : 2048,
			];
			$headers = ['Content-Type' => 'application/json'];
			if ($key !== '') {
				$headers['Authorization'] = 'Bearer ' . $key;
			}
		}

		$retry_codes = [429, 500, 502, 503, 504];
		$last_error = '';
		for ($attempt = 1; $attempt <= 3; $attempt++) {
			$res = wp_remote_post($endpoint, [
				'timeout' => 60,
				'headers' => $headers,
				'body' => wp_json_encode($body),
			]);
			if (is_wp_error($res)) {
				$last_error = 'Réseau : ' . $res->get_error_message();
				if ($attempt < 3) {
					usleep($attempt * 1500000);
					continue;
				}
				return new WP_Error('pkp_tr_network', $last_error);
			}
			$code = (int) wp_remote_retrieve_response_code($res);
			$raw = (string) wp_remote_retrieve_body($res);
			$json = json_decode($raw, true);
			if ($code >= 200 && $code < 300 && is_array($json)) {
				$translated = '';
				if ($format === 'gemini') {
					$parts = $json['candidates'][0]['content']['parts'] ?? [];
					if (is_array($parts)) {
						foreach ($parts as $part) {
							if (!is_array($part) || !empty($part['thought'])) {
								continue;
							}
							if (isset($part['text'])) {
								$translated .= (string) $part['text'];
							}
						}
					}
				} else {
					$translated = (string) ($json['choices'][0]['message']['content'] ?? '');
				}
				$translated = self::clean_output($translated);
				if ($translated === '') {
					return new WP_Error('pkp_tr_empty_model', 'Réponse vide du modèle.');
				}
				$lower = strtolower($translated);
				foreach (['professional bilingual copywriter', 'translate the french punchline', 'output only the translated', 'do not add quotes'] as $leak) {
					if (strpos($lower, $leak) !== false) {
						return new WP_Error('pkp_tr_leak', 'Le modèle a recraché la consigne au lieu de traduire.');
					}
				}
				return $translated;
			}
			$message = '';
			if (is_array($json)) {
				$message = (string) ($json['error']['message'] ?? $json['message'] ?? '');
			}
			if ($message === '') {
				$message = wp_strip_all_tags($raw);
			}
			$last_error = 'HTTP ' . $code . ' : ' . trim(substr($message, 0, 240));
			if (in_array($code, $retry_codes, true) && $attempt < 3) {
				usleep($attempt * 1500000);
				continue;
			}
			return new WP_Error('pkp_tr_http', $last_error);
		}
		return new WP_Error('pkp_tr_failed', $last_error ?: 'Traduction échouée.');
	}

	/**
	 * Nettoie guillemets, fences et ellipses de fin.
	 */
	private static function clean_output(string $text): string {
		$text = trim($text);
		$text = preg_replace('/^```[a-zA-Z]*\s*/', '', $text) ?? $text;
		$text = preg_replace('/\s*```$/', '', $text) ?? $text;
		$text = trim($text);
		if (self::mb_length($text) >= 2) {
			$first = self::mb_substr($text, 0, 1);
			$last = self::mb_substr($text, -1, 1);
			if (in_array($first, ['"', "'", '`', '«'], true) && in_array($last, ['"', "'", '`', '»'], true)) {
				$text = trim(self::mb_substr($text, 1, self::mb_length($text) - 2));
			}
		}
		$text = preg_replace('/(?:…|\.{3,})\s*$/u', '', $text) ?? $text;
		$text = preg_replace('/\s+([.,!?;:])/u', '$1', $text) ?? $text;
		$text = preg_replace('/([.!?])\s*\1+/u', '$1', $text) ?? $text;
		$text = rtrim($text, " \t\n\r,;:-");
		if ($text !== '' && !preg_match('/[.!?](?:["”’\')\]]*)$/u', $text)) {
			$text .= '.';
		}
		return $text;
	}

	/**
	 * Détection grossière du français pour refuser une traduction non faite.
	 */
	private static function looks_french(string $text): bool {
		$lower = ' ' . strtolower($text) . ' ';
		$fr = [' le ', ' la ', ' les ', ' des ', ' une ', ' est ', ' pas ', ' pour ', ' avec ', ' dans ', ' sur ', ' que ', ' qui ', ' je ', ' tu ', ' il ', ' elle ', ' nous ', ' vous ', ' ils ', ' elles ', ' mon ', ' ton ', ' son ', ' ce ', ' cette ', ' ces ', ' au ', ' aux ', ' du ', ' et ', ' ou ', ' mais ', ' donc ', ' très ', ' plus ', ' sans ', ' tout ', ' comme ', ' quand ', ' aussi '];
		$en = [' the ', ' and ', ' you ', ' your ', ' with ', ' this ', ' that ', ' for ', ' not ', ' are ', ' is ', ' of ', ' to ', ' in ', ' on ', ' it ', ' be ', ' we ', ' they ', ' from ', ' have ', ' has ', ' will ', ' can ', ' just ', ' more ', ' than ', ' when ', ' what ', ' how ', ' all ', ' but ', ' so '];
		$fr_hits = 0;
		foreach ($fr as $word) {
			if (strpos($lower, $word) !== false) {
				$fr_hits++;
			}
		}
		$en_hits = 0;
		foreach ($en as $word) {
			if (strpos($lower, $word) !== false) {
				$en_hits++;
			}
		}
		return $fr_hits >= 2 && $fr_hits > $en_hits;
	}

	private static function mb_length(string $text): int {
		return function_exists('mb_strlen') ? (int) mb_strlen($text) : strlen($text);
	}

	private static function mb_substr(string $text, int $start, int $length) {
		return function_exists('mb_substr') ? mb_substr($text, $start, $length) : substr($text, $start, $length);
	}

	private static function shorten(string $text, int $length): string {
		$text = trim($text);
		if (self::mb_length($text) <= $length) {
			return $text;
		}
		return self::mb_substr($text, 0, $length - 1) . '…';
	}

	/**
	 * Test manuel depuis les réglages.
	 *
	 * @return string|WP_Error
	 */
	public static function test() {
		return self::translate('La meilleure façon de prédire l’avenir, c’est de l’écrire.', 280);
	}
}
