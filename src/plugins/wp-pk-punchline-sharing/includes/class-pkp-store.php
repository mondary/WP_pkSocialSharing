<?php
/**
 * Options, héritage des réglages PK SocialSharing et journal.
 *
 * @package PK_Punchline_Sharing
 */

if (!defined('ABSPATH')) {
	exit;
}

final class PKP_Store {

	const OPTION = 'pkpunchline_options';
	const LOG_OPTION = 'pkpunchline_log';
	const OLD_OPTION = 'pkliap_options';

	/**
	 * Valeurs par défaut. Les clés héritables restent vides : elles sont
	 * résolues à la volée depuis PK SocialSharing si elles ne sont pas saisies.
	 *
	 * @return array
	 */
	public static function defaults(): array {
		return [
			'linkedin_enabled' => 1,
			'x_enabled' => 1,

			'linkedin_access_token' => '',
			'linkedin_author_urn' => '',
			'linkedin_visibility' => '',
			'linkedin_version' => '',
			'linkedin_client_id' => '',
			'linkedin_client_secret' => '',
			'linkedin_refresh_token' => '',
			'linkedin_access_expires_at' => 0,
			'linkedin_refresh_expires_at' => 0,

			'x_api_key' => '',
			'x_api_secret' => '',
			'x_access_token' => '',
			'x_access_token_secret' => '',
			'x_browser_enabled' => 0,
			'x_browser_runner_token' => '',

			'translate_provider' => '',
			'translate_source_lang' => 'fr',
			'translate_target_lang' => 'en',
			'translate_gemini_key' => '',
			'translate_gemini_model' => '',
			'translate_deepl_key' => '',
			'translate_deepl_free' => 1,
			'translate_mymemory_email' => '',
			'translate_opencode_key' => '',
			'translate_opencode_model' => '',
			'translate_opencode_endpoint' => '',

			'slots' => "10:00\n11:00\n12:00\n13:00\n14:00",
			'one_per_day' => 1,
			'days_ahead' => 365,
			'retry_minutes' => 10,
			'max_attempts' => 5,
			'dry_run' => 0,
			'linkedin_max_chars' => 3000,
			'x_max_chars' => 280,
			'site_reflections_enabled' => 1,

			'log_enabled' => 0,
		];
	}

	/**
	 * Correspondance avec les clés de PK SocialSharing.
	 *
	 * @return array<string,string>
	 */
	public static function inherit_map(): array {
		return [
			'linkedin_access_token' => 'access_token',
			'linkedin_author_urn' => 'author_urn',
			'linkedin_visibility' => 'visibility',
			'linkedin_version' => 'linkedin_version',
			'linkedin_client_id' => 'client_id',
			'linkedin_client_secret' => 'client_secret',
			'linkedin_refresh_token' => 'refresh_token',
			'linkedin_access_expires_at' => 'access_token_expires_at',
			'linkedin_refresh_expires_at' => 'refresh_token_expires_at',
			'x_api_key' => 'x_api_key',
			'x_api_secret' => 'x_api_secret',
			'x_access_token' => 'x_access_token',
			'x_access_token_secret' => 'x_access_token_secret',
			'translate_provider' => 'translate_provider',
			'translate_gemini_key' => 'translate_gemini_key',
			'translate_gemini_model' => 'translate_gemini_model',
			'translate_deepl_key' => 'translate_deepl_key',
			'translate_deepl_free' => 'translate_deepl_free',
			'translate_mymemory_email' => 'translate_mymemory_email',
			'translate_opencode_key' => 'translate_opencode_key',
			'translate_opencode_model' => 'translate_opencode_model',
			'translate_opencode_endpoint' => 'translate_opencode_endpoint',
		];
	}

	public static function install_defaults(): void {
		if (false === get_option(self::OPTION, false)) {
			add_option(self::OPTION, self::defaults(), '', false);
		}
	}

	/**
	 * @return array
	 */
	public static function get(): array {
		$opt = get_option(self::OPTION, []);
		if (!is_array($opt)) {
			$opt = [];
		}
		return array_merge(self::defaults(), $opt);
	}

	/**
	 * @return array
	 */
	public static function old(): array {
		$old = get_option(self::OLD_OPTION, []);
		$old = is_array($old) ? $old : [];
		// Les tokens LinkedIn de PK SocialSharing vivent dans des options dédiées.
		$token = get_option('pkliap_access_token', null);
		if ($token !== null && $token !== false && $token !== '') {
			$old['access_token'] = (string) $token;
		}
		$expires = get_option('pkliap_access_token_expires_at', null);
		if ($expires !== null && $expires !== false) {
			$old['access_token_expires_at'] = (int) $expires;
		}
		$refresh = get_option('pkliap_refresh_token', null);
		if ($refresh !== null && $refresh !== false && $refresh !== '') {
			$old['refresh_token'] = (string) $refresh;
		}
		$refresh_expires = get_option('pkliap_refresh_token_expires_at', null);
		if ($refresh_expires !== null && $refresh_expires !== false) {
			$old['refresh_token_expires_at'] = (int) $refresh_expires;
		}
		return $old;
	}

	/**
	 * Resynchronise les réglages LinkedIn de PK SocialSharing dans nos options
	 * locales (utile quand PK SocialSharing a reconnecté le compte).
	 */
	public static function sync_linkedin_from_old(): int {
		$old = self::old();
		if (!$old) {
			return 0;
		}
		$keys = [
			'linkedin_access_token' => 'access_token',
			'linkedin_author_urn' => 'author_urn',
			'linkedin_visibility' => 'visibility',
			'linkedin_version' => 'linkedin_version',
			'linkedin_client_id' => 'client_id',
			'linkedin_client_secret' => 'client_secret',
			'linkedin_refresh_token' => 'refresh_token',
			'linkedin_access_expires_at' => 'access_token_expires_at',
			'linkedin_refresh_expires_at' => 'refresh_token_expires_at',
		];
		$patch = [];
		foreach ($keys as $new_key => $old_key) {
			if (array_key_exists($old_key, $old) && $old[$old_key] !== '' && null !== $old[$old_key]) {
				$patch[$new_key] = $old[$old_key];
			}
		}
		if ($patch) {
			self::update($patch);
		}
		return count($patch);
	}

	/**
	 * Met à jour les options sans écraser les valeurs absentes.
	 *
	 * @param array $patch
	 * @return array
	 */
	public static function update(array $patch): array {
		$opt = array_merge(self::get(), $patch);
		update_option(self::OPTION, $opt, false);
		return $opt;
	}

	/**
	 * Valeur effective : option propre, puis héritage PK SocialSharing, puis défaut.
	 *
	 * @param string $key
	 * @return mixed
	 */
	public static function effective(string $key) {
		$opt = get_option(self::OPTION, []);
		$opt = is_array($opt) ? $opt : [];

		if (array_key_exists($key, $opt) && $opt[$key] !== '' && null !== $opt[$key]) {
			return $opt[$key];
		}

		$map = self::inherit_map();
		if (isset($map[$key])) {
			$old = self::old();
			if (array_key_exists($map[$key], $old) && $old[$map[$key]] !== '' && null !== $old[$map[$key]]) {
				return $old[$map[$key]];
			}
		}

		$defaults = self::defaults();
		return $defaults[$key] ?? '';
	}

	/**
	 * Indique si la valeur vient de PK SocialSharing.
	 *
	 * @param string $key
	 * @return bool
	 */
	public static function inherited(string $key): bool {
		$opt = get_option(self::OPTION, []);
		$opt = is_array($opt) ? $opt : [];
		if (array_key_exists($key, $opt) && $opt[$key] !== '' && null !== $opt[$key]) {
			return false;
		}
		$map = self::inherit_map();
		if (!isset($map[$key])) {
			return false;
		}
		$old = self::old();
		return array_key_exists($map[$key], $old) && $old[$map[$key]] !== '' && null !== $old[$map[$key]];
	}

	/**
	 * Source d'une valeur : synced (copiée de PK SocialSharing), old (héritée
	 * dynamiquement), own (saisie ici), default.
	 *
	 * @param string $key
	 * @return string
	 */
	public static function source(string $key): string {
		$opt = get_option(self::OPTION, []);
		$opt = is_array($opt) ? $opt : [];
		$own = array_key_exists($key, $opt) ? $opt[$key] : '';
		$map = self::inherit_map();
		$old = self::old();
		$old_value = isset($map[$key]) && array_key_exists($map[$key], $old) ? $old[$map[$key]] : '';

		$own_set = ($own !== '' && null !== $own);
		$old_set = ($old_value !== '' && null !== $old_value);

		if ($own_set) {
			if ($old_set && (string) $own === (string) $old_value) {
				return 'synced';
			}
			return 'own';
		}
		if ($old_set) {
			return 'old';
		}
		return 'default';
	}

	public static function source_label(string $key): string {
		$labels = [
			'synced' => 'synchronisé depuis PK SocialSharing',
			'old' => 'hérité de PK SocialSharing',
			'own' => 'valeur propre',
			'default' => 'valeur par défaut',
		];
		$source = self::source($key);
		return $labels[$source] ?? $source;
	}

	/**
	 * Vrai si les clés critiques sont stockées dans ce plugin (own ou synced),
	 * et non lues dynamiquement dans PK SocialSharing.
	 */
	public static function autonomous(): bool {
		$keys = [
			'linkedin_access_token',
			'linkedin_author_urn',
			'x_api_key',
			'x_api_secret',
			'x_access_token',
			'x_access_token_secret',
		];
		foreach ($keys as $key) {
			$source = self::source($key);
			if ($source === 'old' || $source === 'default') {
				return false;
			}
		}
		return true;
	}

	/**
	 * Copie dans nos options toutes les valeurs encore héritées.
	 *
	 * @return int Nombre de valeurs copiées.
	 */
	public static function make_autonomous(): int {
		$old = self::old();
		if (!$old) {
			return 0;
		}
		$opt = get_option(self::OPTION, []);
		$opt = is_array($opt) ? $opt : [];
		$patch = [];
		foreach (self::inherit_map() as $new_key => $old_key) {
			$own_empty = !array_key_exists($new_key, $opt) || $opt[$new_key] === '' || null === $opt[$new_key];
			if ($own_empty && array_key_exists($old_key, $old) && $old[$old_key] !== '' && null !== $old[$old_key]) {
				$patch[$new_key] = $old[$old_key];
			}
		}
		if ($patch) {
			self::update($patch);
			self::log(count($patch) . ' réglage(s) copié(s) pour rendre le plugin autonome.');
		}
		return count($patch);
	}

	/**
	 * Copie les réglages utiles de PK SocialSharing dans nos propres options.
	 *
	 * @return int Nombre de valeurs importées.
	 */
	public static function import_from_old(): int {
		$old = self::old();
		if (!$old) {
			return 0;
		}
		$patch = [];
		foreach (self::inherit_map() as $new_key => $old_key) {
			if (array_key_exists($old_key, $old) && $old[$old_key] !== '' && null !== $old[$old_key]) {
				$patch[$new_key] = $old[$old_key];
			}
		}
		if ($patch) {
			self::update($patch);
		}
		return count($patch);
	}

	/**
	 * Écrit une ligne dans le journal (borné à 120 entrées).
	 *
	 * @param string $message
	 * @return void
	 */
	public static function log(string $message): void {
		$log = get_option(self::LOG_OPTION, []);
		if (!is_array($log)) {
			$log = [];
		}
		$log[] = [
			'ts' => time(),
			'message' => $message,
		];
		if (count($log) > 120) {
			$log = array_slice($log, -120);
		}
		update_option(self::LOG_OPTION, $log, false);

		if ((int) self::effective('log_enabled') === 1) {
			error_log('[pkpunchline] ' . $message);
		}
	}

	/**
	 * @return array
	 */
	public static function get_log(): array {
		$log = get_option(self::LOG_OPTION, []);
		return is_array($log) ? array_reverse($log) : [];
	}

	public static function clear_log(): void {
		update_option(self::LOG_OPTION, [], false);
	}

	/**
	 * Créneaux valides, triés et dédupliqués.
	 *
	 * @return string[] Ex. ['10:00','11:00'].
	 */
	public static function slots(): array {
		$raw = (string) self::effective('slots');
		$lines = preg_split('/[\s,;]+/', $raw) ?: [];
		$slots = [];
		foreach ($lines as $line) {
			$line = trim((string) $line);
			if (preg_match('/^([01]?[0-9]|2[0-3]):([0-5][0-9])$/', $line, $m)) {
				$slots[] = sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
			}
		}
		$slots = array_values(array_unique($slots));
		sort($slots);
		return $slots ?: ['10:00', '11:00', '12:00', '13:00', '14:00'];
	}
}
