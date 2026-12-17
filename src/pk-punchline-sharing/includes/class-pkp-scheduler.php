<?php
/**
 * Planification, publication et reprise des punchlines.
 *
 * @package PK_Punchline_Sharing
 */

if (!defined('ABSPATH')) {
	exit;
}

final class PKP_Scheduler {

	const CRON_HOOK = 'pkp_cron_tick';
	const SINGLE_HOOK = 'pkp_publish_punchline';

	public static function cron_schedules(array $schedules): array {
		if (!isset($schedules['pkp_five_minutes'])) {
			$schedules['pkp_five_minutes'] = [
				'interval' => 5 * MINUTE_IN_SECONDS,
				'display' => 'PK Punchline — toutes les 5 minutes',
			];
		}
		return $schedules;
	}

	public static function schedule_cron(): void {
		if (!wp_next_scheduled(self::CRON_HOOK)) {
			wp_schedule_event(time() + 60, 'pkp_five_minutes', self::CRON_HOOK);
		}
	}

	public static function maybe_schedule_cron(): void {
		self::schedule_cron();
	}

	private static function tz(): DateTimeZone {
		return function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('UTC');
	}

	private static function now(): DateTimeImmutable {
		return new DateTimeImmutable('now', self::tz());
	}

	public static function first_slot(): string {
		$slots = PKP_Store::slots();
		return $slots[0] ?? '10:00';
	}

	/**
	 * Prochain créneau libre. Un seul post par jour par défaut : on saute
	 * les journées déjà occupées et on prend le premier créneau de la journée.
	 *
	 * @param int $after_ts Timestamp de départ (0 = maintenant).
	 * @return array|WP_Error
	 */
	public static function next_free_slot(int $after_ts = 0) {
		$tz = self::tz();
		$now = self::now();
		$start = $after_ts > 0 ? (new DateTimeImmutable('@' . $after_ts))->setTimezone($tz) : $now;
		$day = $start->setTime(0, 0, 0);
		$slots = PKP_Store::slots();
		$one_per_day = (int) PKP_Store::effective('one_per_day') === 1;
		$days_ahead = max(1, (int) PKP_Store::effective('days_ahead'));

		for ($i = 0; $i < $days_ahead; $i++) {
			$date = $day->format('Y-m-d');
			if ($one_per_day && self::has_on_date($date)) {
				$day = $day->modify('+1 day');
				continue;
			}
			foreach ($slots as $slot) {
				$dt = new DateTimeImmutable($date . ' ' . $slot, $tz);
				if ($dt->getTimestamp() <= $now->getTimestamp() + 60) {
					continue;
				}
				if (!$one_per_day && self::has_at($date, $slot)) {
					continue;
				}
				return [
					'date' => $date,
					'time' => $slot,
					'datetime' => $dt->format('Y-m-d H:i:s'),
					'ts' => $dt->getTimestamp(),
				];
			}
			$day = $day->modify('+1 day');
		}
		return new WP_Error('pkp_no_slot', 'Aucun créneau libre dans les ' . $days_ahead . ' prochains jours.');
	}

	public static function has_on_date(string $date, int $exclude_id = 0): bool {
		$args = [
			'post_type' => PKP_CPT::TYPE,
			'post_status' => ['future', 'publish'],
			'fields' => 'ids',
			'posts_per_page' => 1,
			'no_found_rows' => true,
			'date_query' => [[
				'after' => $date . ' 00:00:00',
				'before' => $date . ' 23:59:59',
				'inclusive' => true,
			]],
		];
		if ($exclude_id > 0) {
			$args['post__not_in'] = [$exclude_id];
		}
		$q = new WP_Query($args);
		return !empty($q->posts);
	}

	public static function has_at(string $date, string $time, int $exclude_id = 0): bool {
		$args = [
			'post_type' => PKP_CPT::TYPE,
			'post_status' => ['future', 'publish'],
			'fields' => 'ids',
			'posts_per_page' => -1,
			'no_found_rows' => true,
			'date_query' => [[
				'after' => $date . ' 00:00:00',
				'before' => $date . ' 23:59:59',
				'inclusive' => true,
			]],
		];
		if ($exclude_id > 0) {
			$args['post__not_in'] = [$exclude_id];
		}
		$q = new WP_Query($args);
		foreach ($q->posts as $id) {
			if (get_post_time('H:i', false, (int) $id) === $time) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Crée et programme une punchline.
	 *
	 * @param array $args text_fr, text_en, date, time, source, subject, message_id, from_email.
	 * @return array|WP_Error
	 */
	public static function create(array $args) {
		$text_fr = self::sanitize_text((string) ($args['text_fr'] ?? ''));
		if ($text_fr === '') {
			return new WP_Error('pkp_empty_fr', 'La punchline française est vide.');
		}
		if (function_exists('mb_strlen') && mb_strlen($text_fr) > 3000) {
			return new WP_Error('pkp_fr_too_long', 'Punchline FR trop longue (3000 caractères max).');
		}
		$text_en = self::sanitize_text((string) ($args['text_en'] ?? ''));
		if ($text_en !== '' && function_exists('mb_strlen') && mb_strlen($text_en) > 10000) {
			return new WP_Error('pkp_en_too_long', 'Version EN trop longue (10 000 caractères max).');
		}
		$image_id = (int) ($args['image_id'] ?? 0);
		if ($image_id > 0) {
			$mime = (string) get_post_mime_type($image_id);
			if ($mime === '' || strpos($mime, 'image/') !== 0) {
				return new WP_Error('pkp_bad_image', 'L’image fournie n’est pas une image valide (ID ' . $image_id . ').');
			}
		}
		$message_id = trim((string) ($args['message_id'] ?? ''));
		$source = trim((string) ($args['source'] ?? 'manual'));
		$subject = trim((string) ($args['subject'] ?? ''));
		$from_email = trim((string) ($args['from_email'] ?? ''));

		if ($message_id !== '') {
			$existing = get_posts([
				'post_type' => PKP_CPT::TYPE,
				'post_status' => 'any',
				'fields' => 'ids',
				'posts_per_page' => 1,
				'no_found_rows' => true,
				'meta_key' => PKP_CPT::META_MESSAGE_ID,
				'meta_value' => $message_id,
			]);
			if ($existing) {
				$id = (int) $existing[0];
				if (get_post_status($id) !== 'trash') {
					return [
						'id' => $id,
						'existing' => true,
						'scheduled_at' => get_post_field('post_date', $id),
					];
				}
			}
		}

		$tz = self::tz();
		$now = self::now();
		$date = trim((string) ($args['date'] ?? ''));
		$time = trim((string) ($args['time'] ?? ''));
		$slot = null;

		if ($date !== '') {
			if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $date)) {
				return new WP_Error('pkp_bad_date', 'Date invalide (format attendu : AAAA-MM-JJ).');
			}
			$time = $time !== '' ? $time : self::first_slot();
			if (!preg_match('/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/', $time)) {
				return new WP_Error('pkp_bad_time', 'Heure invalide (format attendu : HH:MM).');
			}
			$time = str_pad($time, 5, '0', STR_PAD_LEFT);
			$dt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $date . ' ' . $time, $tz);
			if (!$dt) {
				return new WP_Error('pkp_bad_datetime', 'Date/heure invalide.');
			}
			if ($dt->getTimestamp() <= $now->getTimestamp() + 60) {
				$next = self::next_free_slot();
				return new WP_Error('pkp_past_date', 'La date choisie est déjà passée.', ['next' => is_wp_error($next) ? null : $next]);
			}
			$one_per_day = (int) PKP_Store::effective('one_per_day') === 1;
			if ($one_per_day && self::has_on_date($date)) {
				$next = self::next_free_slot();
				return new WP_Error(
					'pkp_day_taken',
					'Une punchline est déjà programmée le ' . $date . '. Prochain créneau libre : ' . (is_wp_error($next) ? 'aucun' : $next['date'] . ' à ' . $next['time']) . '.',
					['next' => is_wp_error($next) ? null : $next]
				);
			}
			if (!$one_per_day && self::has_at($date, $time)) {
				$next = self::next_free_slot();
				return new WP_Error('pkp_slot_taken', 'Ce créneau est déjà occupé (' . $date . ' ' . $time . ').', ['next' => is_wp_error($next) ? null : $next]);
			}
			$slot = [
				'date' => $date,
				'time' => $time,
				'datetime' => $dt->format('Y-m-d H:i:s'),
				'ts' => $dt->getTimestamp(),
			];
		} else {
			$slot = self::next_free_slot();
			if (is_wp_error($slot)) {
				return $slot;
			}
		}

		$title = wp_trim_words($text_fr, 14, '…');
		if ($title === '') {
			$title = 'Punchline du ' . $slot['date'];
		}

		$post_id = wp_insert_post([
			'post_type' => PKP_CPT::TYPE,
			'post_status' => 'draft',
			'post_title' => $title,
			'post_content' => $text_fr,
			'post_author' => get_current_user_id() ?: 1,
		], true);
		if (is_wp_error($post_id)) {
			return $post_id;
		}
		$post_id = (int) $post_id;

		update_post_meta($post_id, PKP_CPT::META_TEXT_EN, $text_en);
		update_post_meta($post_id, PKP_CPT::META_TEXT_EN_AUTO, 0);
		update_post_meta($post_id, PKP_CPT::META_SOURCE, $source);
		update_post_meta($post_id, PKP_CPT::META_EMAIL_SUBJECT, $subject);
		update_post_meta($post_id, PKP_CPT::META_EMAIL_FROM, $from_email);
		update_post_meta($post_id, PKP_CPT::META_MESSAGE_ID, $message_id);
		update_post_meta($post_id, PKP_CPT::META_LI_STATUS, 'pending');
		update_post_meta($post_id, PKP_CPT::META_X_STATUS, 'pending');
		if ($image_id > 0) {
			set_post_thumbnail($post_id, $image_id);
			update_post_meta($post_id, PKP_CPT::META_IMAGE_ID, $image_id);
		}

		$local = $slot['datetime'];
		$gmt = get_gmt_from_date($local);
		wp_update_post([
			'ID' => $post_id,
			'post_status' => 'future',
			'post_date' => $local,
			'post_date_gmt' => $gmt,
			'edit_date' => true,
		]);

		$status = get_post_status($post_id);
		if ($status !== 'future') {
			PKP_Store::log('Création #' . $post_id . ' : statut ' . $status . ' au lieu de future (date ' . $local . ').');
			wp_delete_post($post_id, true);
			return new WP_Error('pkp_not_future', 'WordPress n’a pas accepté la programmation (statut : ' . $status . '). Vérifie le snippet « SCHEDULER - Default Next Date ».');
		}

		update_post_meta($post_id, PKP_CPT::META_SCHEDULED_AT, $slot['datetime']);
		wp_clear_scheduled_hook(self::SINGLE_HOOK, [$post_id]);
		wp_schedule_single_event($slot['ts'] + 5, self::SINGLE_HOOK, [$post_id]);

		PKP_Store::log('Punchline #' . $post_id . ' programmée le ' . $slot['date'] . ' à ' . $slot['time'] . ' (' . $source . ').');

		return [
			'id' => $post_id,
			'existing' => false,
			'date' => $slot['date'],
			'time' => $slot['time'],
			'datetime' => $slot['datetime'],
			'ts' => $slot['ts'],
			'text_fr' => $text_fr,
			'text_en' => $text_en,
			'image_id' => $image_id,
			'image_url' => $image_id > 0 ? (string) wp_get_attachment_image_url($image_id, 'full') : '',
		];
	}

	/**
	 * Déplace une punchline non publiée.
	 *
	 * @return array|WP_Error
	 */
	public static function reschedule(int $id, string $date, string $time) {
		$post = get_post($id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE) {
			return new WP_Error('pkp_not_found', 'Punchline introuvable.');
		}
		if ($post->post_status === 'publish') {
			return new WP_Error('pkp_already_published', 'Impossible de reprogrammer une punchline déjà publiée.');
		}
		$time = $time !== '' ? $time : self::first_slot();
		$time = str_pad($time, 5, '0', STR_PAD_LEFT);
		$tz = self::tz();
		$dt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $date . ' ' . $time, $tz);
		if (!$dt) {
			return new WP_Error('pkp_bad_datetime', 'Date/heure invalide.');
		}
		if ($dt->getTimestamp() <= time()) {
			return new WP_Error('pkp_past_date', 'La date choisie est déjà passée.');
		}
		$one_per_day = (int) PKP_Store::effective('one_per_day') === 1;
		if ($one_per_day && self::has_on_date($date, $id)) {
			return new WP_Error('pkp_day_taken', 'Une autre punchline est déjà programmée le ' . $date . '.');
		}
		if (!$one_per_day && self::has_at($date, $time, $id)) {
			return new WP_Error('pkp_slot_taken', 'Ce créneau est déjà occupé.');
		}

		wp_clear_scheduled_hook(self::SINGLE_HOOK, [$id]);
		wp_update_post([
			'ID' => $id,
			'post_status' => 'future',
			'post_date' => $dt->format('Y-m-d H:i:s'),
			'post_date_gmt' => get_gmt_from_date($dt->format('Y-m-d H:i:s')),
			'edit_date' => true,
		]);
		update_post_meta($id, PKP_CPT::META_SCHEDULED_AT, $dt->format('Y-m-d H:i:s'));
		wp_schedule_single_event($dt->getTimestamp() + 5, self::SINGLE_HOOK, [$id]);
		PKP_Store::log('Punchline #' . $id . ' reprogrammée le ' . $dt->format('Y-m-d H:i:s') . '.');
		return [
			'date' => $dt->format('Y-m-d'),
			'time' => $dt->format('H:i'),
			'datetime' => $dt->format('Y-m-d H:i:s'),
		];
	}

	/**
	 * Retourne les punchlines planifiées ou publiées d'une journée.
	 *
	 * @return int[]
	 */
	private static function events_on_date(string $date): array {
		$q = new WP_Query([
			'post_type' => PKP_CPT::TYPE,
			'post_status' => ['future', 'publish'],
			'fields' => 'ids',
			'posts_per_page' => -1,
			'no_found_rows' => true,
			'orderby' => 'date',
			'order' => 'ASC',
			'date_query' => [[
				'after' => $date . ' 00:00:00',
				'before' => $date . ' 23:59:59',
				'inclusive' => true,
			]],
		]);
		return array_map('intval', $q->posts);
	}

	/**
	 * Déplace une punchline programmée vers une date. Si la date est déjà
	 * occupée par une autre punchline programmée, les deux échangent leur créneau.
	 *
	 * @return array|WP_Error
	 */
	public static function move_to_date(int $id, string $date) {
		$post = get_post($id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE) {
			return new WP_Error('pkp_not_found', 'Punchline introuvable.');
		}
		if ($post->post_status !== 'future') {
			if ($post->post_status === 'publish') {
				return new WP_Error('pkp_already_published', 'Impossible de reprogrammer une punchline déjà publiée.');
			}
			return new WP_Error('pkp_not_scheduled', 'Seules les punchlines programmées peuvent être déplacées.');
		}
		if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $date)) {
			return new WP_Error('pkp_bad_date', 'Date invalide (format attendu : AAAA-MM-JJ).');
		}
		$time = get_post_time('H:i', false, $id);
		$res = self::reschedule($id, $date, $time);
		if (!is_wp_error($res)) {
			$res['swapped_with'] = 0;
			return $res;
		}
		$code = $res->get_error_code();
		if ($code !== 'pkp_day_taken' && $code !== 'pkp_slot_taken') {
			return $res;
		}

		$others = [];
		foreach (self::events_on_date($date) as $day_id) {
			if ($day_id !== $id) {
				$others[] = $day_id;
			}
		}
		if (count($others) !== 1) {
			return $res;
		}
		$other_id = (int) $others[0];
		$other = get_post($other_id);
		if (!$other || $other->post_status !== 'future') {
			return $res;
		}

		$tz = self::tz();
		$src_date = get_post_time('Y-m-d', false, $id);
		$src_time = get_post_time('H:i', false, $id);
		$dst_date = get_post_time('Y-m-d', false, $other_id);
		$dst_time = get_post_time('H:i', false, $other_id);
		$src_dt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $src_date . ' ' . $src_time, $tz);
		$dst_dt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $dst_date . ' ' . $dst_time, $tz);
		if (!$src_dt || !$dst_dt) {
			return new WP_Error('pkp_bad_datetime', 'Date/heure invalide.');
		}

		wp_clear_scheduled_hook(self::SINGLE_HOOK, [$id]);
		wp_clear_scheduled_hook(self::SINGLE_HOOK, [$other_id]);
		wp_update_post([
			'ID' => $id,
			'post_status' => 'future',
			'post_date' => $dst_dt->format('Y-m-d H:i:s'),
			'post_date_gmt' => get_gmt_from_date($dst_dt->format('Y-m-d H:i:s')),
			'edit_date' => true,
		]);
		wp_update_post([
			'ID' => $other_id,
			'post_status' => 'future',
			'post_date' => $src_dt->format('Y-m-d H:i:s'),
			'post_date_gmt' => get_gmt_from_date($src_dt->format('Y-m-d H:i:s')),
			'edit_date' => true,
		]);
		update_post_meta($id, PKP_CPT::META_SCHEDULED_AT, $dst_dt->format('Y-m-d H:i:s'));
		update_post_meta($other_id, PKP_CPT::META_SCHEDULED_AT, $src_dt->format('Y-m-d H:i:s'));
		wp_schedule_single_event($dst_dt->getTimestamp() + 5, self::SINGLE_HOOK, [$id]);
		wp_schedule_single_event($src_dt->getTimestamp() + 5, self::SINGLE_HOOK, [$other_id]);
		PKP_Store::log('Punchline #' . $id . ' échangée avec #' . $other_id . ' : #' . $id . ' au ' . $dst_dt->format('Y-m-d H:i:s') . ', #' . $other_id . ' au ' . $src_dt->format('Y-m-d H:i:s') . '.');
		return [
			'date' => $dst_dt->format('Y-m-d'),
			'time' => $dst_dt->format('H:i'),
			'datetime' => $dst_dt->format('Y-m-d H:i:s'),
			'swapped_with' => $other_id,
			'swapped_date' => $src_dt->format('Y-m-d'),
			'swapped_time' => $src_dt->format('H:i'),
		];
	}

	/**
	 * Publie tout de suite (future/draft) et tente les réseaux.
	 *
	 * @return true|WP_Error
	 */
	public static function publish_now(int $id) {
		$post = get_post($id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE) {
			return new WP_Error('pkp_not_found', 'Punchline introuvable.');
		}
		if ($post->post_status !== 'publish') {
			$now = current_time('mysql');
			wp_update_post([
				'ID' => $id,
				'post_status' => 'publish',
				'post_date' => $now,
				'post_date_gmt' => get_gmt_from_date($now),
				'edit_date' => true,
			]);
		}
		self::publish_networks($id);
		return true;
	}

	public static function on_transition(string $new_status, string $old_status, WP_Post $post): void {
		if ($post->post_type !== PKP_CPT::TYPE) {
			return;
		}
		if ($new_status === 'publish' && $old_status !== 'publish') {
			self::publish_networks((int) $post->ID);
			return;
		}
		if ($new_status === 'future') {
			if (get_post_meta($post->ID, PKP_CPT::META_LI_STATUS, true) === '') {
				update_post_meta($post->ID, PKP_CPT::META_LI_STATUS, 'pending');
			}
			if (get_post_meta($post->ID, PKP_CPT::META_X_STATUS, true) === '') {
				update_post_meta($post->ID, PKP_CPT::META_X_STATUS, 'pending');
			}
		}
	}

	public static function publish_scheduled(int $id): void {
		$post = get_post($id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE || $post->post_status !== 'future') {
			return;
		}
		$ts = function_exists('get_post_timestamp') ? (int) get_post_timestamp($id, 'date') : (int) get_post_time('U', true, $id);
		if ($ts <= time() + 60) {
			wp_publish_post($id);
		}
	}

	/**
	 * Tâche de fond : publie les punchlines dues et relance les échecs.
	 */
	public static function cron_tick(): void {
		if (get_transient('pkp_cron_lock')) {
			return;
		}
		set_transient('pkp_cron_lock', 1, 5 * MINUTE_IN_SECONDS);
		try {
			self::publish_due();
			self::retry_failed();
			self::queue_recent_failure_notifications();
			self::clean_stale_locks();
		} finally {
			delete_transient('pkp_cron_lock');
		}
	}

	/**
	 * @return array<string,string>
	 */
	private static function notified_failures(int $id): array {
		$raw = get_post_meta($id, PKP_CPT::META_FAILURE_NOTIFIED, true);
		if (is_array($raw)) {
			return $raw;
		}
		if (is_string($raw) && $raw !== '') {
			$decoded = json_decode($raw, true);
			if (is_array($decoded)) {
				return $decoded;
			}
		}
		return [];
	}

	private static function save_notified_failures(int $id, array $map): void {
		update_post_meta($id, PKP_CPT::META_FAILURE_NOTIFIED, $map);
	}

	/**
	 * Met en file un e-mail de feedback (dans le fil du mail d'origine) quand
	 * une publication échoue sur au moins un réseau.
	 */
	private static function maybe_queue_failure_notification(int $id): void {
		$post = get_post($id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE || $post->post_status !== 'publish') {
			return;
		}
		$message_id = trim((string) get_post_meta($id, PKP_CPT::META_MESSAGE_ID, true));
		if ($message_id === '') {
			return;
		}
		$notified = self::notified_failures($id);
		$new_notified = $notified;
		$errors = [];
		$new_errors = false;
		$resolved = [];
		foreach (['linkedin', 'x'] as $network) {
			$status = PKP_CPT::network_status($id, $network);
			if ($status === 'error') {
				$error = trim(PKP_CPT::share_error($id, $network));
				if ($error === '') {
					$error = 'Échec de publication.';
				}
				$errors[$network] = $error;
				if (!isset($notified[$network]) || $notified[$network] !== $error) {
					$new_notified[$network] = $error;
					$new_errors = true;
				}
			} else {
				if ($status === 'ok' && isset($notified[$network])) {
					$resolved[] = $network;
				}
				unset($new_notified[$network]);
			}
		}
		if ($new_notified !== $notified) {
			self::save_notified_failures($id, $new_notified);
		}
		if ($resolved) {
			self::enqueue_success_notification($id, $resolved, $new_notified);
		}
		if (!$new_errors || !$errors) {
			return;
		}
		$queue = get_option('pkpunchline_notifications', []);
		if (!is_array($queue)) {
			$queue = [];
		}
		foreach ($queue as $existing) {
			if (is_array($existing)
				&& (int) ($existing['punchline_id'] ?? 0) === $id
				&& isset($existing['errors'])
				&& is_array($existing['errors'])
				&& $existing['errors'] === $errors) {
				return;
			}
		}
		$queue[] = [
			'id' => 'pkp_' . $id . '_' . time() . '_' . wp_generate_password(4, false, false),
			'punchline_id' => $id,
			'message_id' => $message_id,
			'from' => trim((string) get_post_meta($id, PKP_CPT::META_EMAIL_FROM, true)),
			'subject' => (string) get_post_meta($id, PKP_CPT::META_EMAIL_SUBJECT, true),
			'date' => get_post_time('Y-m-d', false, $id),
			'time' => get_post_time('H:i', false, $id),
			'errors' => $errors,
			'edit_url' => admin_url('admin.php?page=pk-punchline-edit&id=' . $id),
			'calendar_url' => admin_url('admin.php?page=pk-punchline'),
			'created_at' => time(),
		];
		if (count($queue) > 50) {
			$queue = array_slice($queue, -50);
		}
		update_option('pkpunchline_notifications', array_values($queue), false);
		PKP_Store::log('Notification d’échec mise en file pour #' . $id . ' (' . implode(', ', array_keys($errors)) . ').');
	}

	/**
	 * Signale qu'un réseau précédemment en échec a finalement été publié
	 * (rattrapage cron/API ou runner navigateur X).
	 */
	public static function notify_network_resolved(int $id, string $network): void {
		if (!in_array($network, ['linkedin', 'x'], true)) {
			return;
		}
		$post = get_post($id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE || $post->post_status !== 'publish') {
			return;
		}
		$notified = self::notified_failures($id);
		if (!isset($notified[$network])) {
			return;
		}
		if (PKP_CPT::network_status($id, $network) !== 'ok') {
			return;
		}
		unset($notified[$network]);
		if ($notified) {
			update_post_meta($id, PKP_CPT::META_FAILURE_NOTIFIED, $notified);
		} else {
			delete_post_meta($id, PKP_CPT::META_FAILURE_NOTIFIED);
		}
		self::enqueue_success_notification($id, [$network], $notified);
	}

	/**
	 * Met en file un e-mail de feedback positif dans le fil du mail d'origine.
	 */
	private static function enqueue_success_notification(int $id, array $networks, array $remaining_errors = []): void {
		$post = get_post($id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE || $post->post_status !== 'publish') {
			return;
		}
		$message_id = trim((string) get_post_meta($id, PKP_CPT::META_MESSAGE_ID, true));
		if ($message_id === '') {
			return;
		}
		$successes = [];
		foreach ($networks as $network) {
			if (!in_array($network, ['linkedin', 'x'], true)) {
				continue;
			}
			$meta = $network === 'linkedin' ? PKP_CPT::META_LI_URL : PKP_CPT::META_X_URL;
			$successes[$network] = ['url' => trim((string) get_post_meta($id, $meta, true))];
		}
		if (!$successes) {
			return;
		}
		$queue = get_option('pkpunchline_notifications', []);
		if (!is_array($queue)) {
			$queue = [];
		}
		foreach ($queue as $existing) {
			if (is_array($existing)
				&& ($existing['type'] ?? 'failure') === 'success'
				&& (int) ($existing['punchline_id'] ?? 0) === $id
				&& isset($existing['successes'])
				&& is_array($existing['successes'])
				&& array_keys($existing['successes']) === array_keys($successes)
				&& $existing['successes'] === $successes) {
				return;
			}
		}
		$queue[] = [
			'id' => 'pkp_ok_' . $id . '_' . time() . '_' . wp_generate_password(4, false, false),
			'type' => 'success',
			'punchline_id' => $id,
			'message_id' => $message_id,
			'from' => trim((string) get_post_meta($id, PKP_CPT::META_EMAIL_FROM, true)),
			'subject' => (string) get_post_meta($id, PKP_CPT::META_EMAIL_SUBJECT, true),
			'date' => get_post_time('Y-m-d', false, $id),
			'time' => get_post_time('H:i', false, $id),
			'successes' => $successes,
			'errors' => $remaining_errors,
			'edit_url' => admin_url('admin.php?page=pk-punchline-edit&id=' . $id),
			'calendar_url' => admin_url('admin.php?page=pk-punchline'),
			'created_at' => time(),
		];
		if (count($queue) > 50) {
			$queue = array_slice($queue, -50);
		}
		update_option('pkpunchline_notifications', array_values($queue), false);
		PKP_Store::log('Notification de succès mise en file pour #' . $id . ' (' . implode(', ', array_keys($successes)) . ').');
	}

	/**
	 * Rattrape les échecs récents (24 h) pour les punchlines venues par mail.
	 */
	private static function queue_recent_failure_notifications(): void {
		$since = function_exists('wp_date') ? wp_date('Y-m-d H:i:s', time() - DAY_IN_SECONDS) : gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS);
		$q = new WP_Query([
			'post_type' => PKP_CPT::TYPE,
			'post_status' => 'publish',
			'fields' => 'ids',
			'posts_per_page' => 20,
			'no_found_rows' => true,
			'orderby' => 'date',
			'order' => 'DESC',
			'date_query' => [[
				'after' => $since,
				'inclusive' => true,
			]],
		]);
		foreach ($q->posts as $id) {
			self::maybe_queue_failure_notification((int) $id);
		}
	}

	private static function publish_due(): void {
		$now = current_time('mysql');
		$q = new WP_Query([
			'post_type' => PKP_CPT::TYPE,
			'post_status' => 'future',
			'fields' => 'ids',
			'posts_per_page' => 20,
			'no_found_rows' => true,
			'orderby' => 'date',
			'order' => 'ASC',
			'date_query' => [[
				'before' => $now,
				'inclusive' => true,
			]],
		]);
		foreach ($q->posts as $id) {
			$id = (int) $id;
			if (get_post_status($id) === 'future') {
				wp_publish_post($id);
				PKP_Store::log('Publication automatique de #' . $id . ' (créneau dépassé).');
			}
		}
	}

	private static function retry_failed(): void {
		$since = function_exists('wp_date') ? wp_date('Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS) : gmdate('Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS);
		$q = new WP_Query([
			'post_type' => PKP_CPT::TYPE,
			'post_status' => 'publish',
			'fields' => 'ids',
			'posts_per_page' => 60,
			'no_found_rows' => true,
			'orderby' => 'date',
			'order' => 'DESC',
			'date_query' => [[
				'after' => $since,
				'inclusive' => true,
			]],
		]);
		$max = max(1, (int) PKP_Store::effective('max_attempts'));
		$x_browser = PKP_X_Browser::enabled();
		foreach ($q->posts as $id) {
			$id = (int) $id;
			$retry_after = (int) get_post_meta($id, PKP_CPT::META_RETRY_AFTER, true);
			if ($retry_after > time()) {
				continue;
			}
			$li = PKP_CPT::network_status($id, 'linkedin');
			$x = PKP_CPT::network_status($id, 'x');
			$li_attempts = (int) get_post_meta($id, PKP_CPT::META_LI_ATTEMPTS, true);
			$x_attempts = (int) get_post_meta($id, PKP_CPT::META_X_ATTEMPTS, true);
			$li_at = (int) get_post_meta($id, PKP_CPT::META_LI_AT, true);
			$x_at = (int) get_post_meta($id, PKP_CPT::META_X_AT, true);
			$x_error = PKP_CPT::share_error($id, 'x');
			$x_credits_blocked = stripos($x_error, 'HTTP 402') !== false
				&& stripos($x_error, 'credits depleted') !== false;
			$li_stuck = $li === 'sending' && $li_at > 0 && (time() - $li_at) > 30 * MINUTE_IN_SECONDS;
			$x_stuck = $x === 'sending' && $x_at > 0 && (time() - $x_at) > 30 * MINUTE_IN_SECONDS;
			$need_li = (in_array($li, ['error', 'pending'], true) || $li_stuck) && $li_attempts < $max;
			$need_x = !$x_browser && !$x_credits_blocked && (in_array($x, ['error', 'pending'], true) || $x_stuck) && $x_attempts < $max;
			if ($need_li || $need_x) {
				self::publish_networks($id);
			}
		}
	}

	private static function clean_stale_locks(): void {
		$q = new WP_Query([
			'post_type' => PKP_CPT::TYPE,
			'post_status' => 'any',
			'fields' => 'ids',
			'posts_per_page' => 30,
			'no_found_rows' => true,
			'meta_query' => [
				'relation' => 'OR',
				['key' => PKP_CPT::META_LI_LOCK, 'compare' => 'EXISTS'],
				['key' => PKP_CPT::META_X_LOCK, 'compare' => 'EXISTS'],
			],
		]);
		foreach ($q->posts as $id) {
			$id = (int) $id;
			foreach ([PKP_CPT::META_LI_LOCK, PKP_CPT::META_X_LOCK] as $key) {
				$at = (int) get_post_meta($id, $key, true);
				if ($at > 0 && (time() - $at) > 30 * MINUTE_IN_SECONDS) {
					delete_post_meta($id, $key);
				}
			}
		}
	}

	/**
	 * Publie sur les réseaux activés, indépendamment par réseau.
	 *
	 * @param int    $id
	 * @param string $only '' | linkedin | x
	 * @return void
	 */
	public static function publish_networks(int $id, string $only = '', bool $notify = true): void {
		$post = get_post($id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE || $post->post_status !== 'publish') {
			return;
		}
		$text_fr = PKP_CPT::fr($id);
		if ($text_fr === '') {
			PKP_Store::log('#' . $id . ' : texte FR vide, publication annulée.');
			return;
		}

		$li_on = (int) PKP_Store::effective('linkedin_enabled') === 1;
		$x_on = (int) PKP_Store::effective('x_enabled') === 1;
		$dry_run = (int) PKP_Store::effective('dry_run') === 1;
		$max_attempts = max(1, (int) PKP_Store::effective('max_attempts'));
		$retry_minutes = max(1, (int) PKP_Store::effective('retry_minutes'));

		if ($li_on && ($only === '' || $only === 'linkedin')) {
			$status = PKP_CPT::network_status($id, 'linkedin');
			if ($dry_run) {
				if (!in_array($status, ['ok', 'skipped', 'disabled'], true)) {
					$image_id = PKP_CPT::image_id($id);
					$preview = [
						'network' => 'linkedin',
						'text' => $text_fr,
						'characters' => function_exists('mb_strlen') ? mb_strlen($text_fr) : strlen($text_fr),
						'image_id' => $image_id,
						'image_url' => $image_id > 0 ? PKP_CPT::image_url($id) : '',
						'author' => (string) PKP_Store::effective('linkedin_author_urn'),
						'visibility' => (string) PKP_Store::effective('linkedin_visibility'),
					];
					update_post_meta($id, PKP_CPT::META_LI_STATUS, 'skipped');
					update_post_meta($id, PKP_CPT::META_LI_AT, time());
					update_post_meta($id, PKP_CPT::META_LI_ERROR, 'Dry-run : non publié.');
					PKP_Store::log('#' . $id . ' DRY-RUN LinkedIn : ' . wp_json_encode($preview));
				}
			} else {
				$attempts = (int) get_post_meta($id, PKP_CPT::META_LI_ATTEMPTS, true);
				$at = (int) get_post_meta($id, PKP_CPT::META_LI_AT, true);
				$skip = in_array($status, ['ok', 'disabled'], true)
					|| ($status === 'sending' && $at > 0 && (time() - $at) < 30 * MINUTE_IN_SECONDS)
					|| (in_array($status, ['error', 'sending'], true) && $attempts >= $max_attempts);
				if (!$skip && self::acquire_lock($id, 'linkedin')) {
					try {
						update_post_meta($id, PKP_CPT::META_LI_STATUS, 'sending');
						update_post_meta($id, PKP_CPT::META_LI_AT, time());
						update_post_meta($id, PKP_CPT::META_LI_ATTEMPTS, $attempts + 1);
						update_post_meta($id, PKP_CPT::META_LI_ERROR, '');
						$res = PKP_LinkedIn::publish($id, $text_fr);
						if (is_wp_error($res)) {
							update_post_meta($id, PKP_CPT::META_LI_STATUS, 'error');
							update_post_meta($id, PKP_CPT::META_LI_ERROR, $res->get_error_message());
							update_post_meta($id, PKP_CPT::META_RETRY_AFTER, time() + $retry_minutes * MINUTE_IN_SECONDS);
							PKP_Store::log('#' . $id . ' LinkedIn échec : ' . $res->get_error_message());
						} else {
							update_post_meta($id, PKP_CPT::META_LI_STATUS, 'ok');
							update_post_meta($id, PKP_CPT::META_LI_AT, time());
							update_post_meta($id, PKP_CPT::META_LI_URN, (string) ($res['urn'] ?? ''));
							update_post_meta($id, PKP_CPT::META_LI_URL, (string) ($res['url'] ?? ''));
							update_post_meta($id, PKP_CPT::META_LI_ERROR, '');
							PKP_Store::log('#' . $id . ' publié sur LinkedIn.');
						}
					} catch (Throwable $e) {
						update_post_meta($id, PKP_CPT::META_LI_STATUS, 'error');
						update_post_meta($id, PKP_CPT::META_LI_ERROR, $e->getMessage());
						PKP_Store::log('#' . $id . ' LinkedIn exception : ' . $e->getMessage());
					} finally {
						self::release_lock($id, 'linkedin');
					}
				}
			}
		}

		if ($x_on && ($only === '' || $only === 'x')) {
			$status = PKP_CPT::network_status($id, 'x');
			if (!$dry_run && PKP_X_Browser::enabled()) {
				// Mode navigateur : le runner local publie sans crédits API.
				if (!in_array($status, ['ok', 'disabled'], true) && get_post_meta($id, PKP_CPT::META_X_STATUS, true) === '') {
					update_post_meta($id, PKP_CPT::META_X_STATUS, 'pending');
				}
			} elseif ($dry_run) {
				if (!in_array($status, ['ok', 'skipped', 'disabled'], true)) {
					$text_en = self::resolve_english($id, $text_fr);
					if (is_wp_error($text_en)) {
						update_post_meta($id, PKP_CPT::META_X_STATUS, 'error');
						update_post_meta($id, PKP_CPT::META_X_ERROR, $text_en->get_error_message());
						update_post_meta($id, PKP_CPT::META_RETRY_AFTER, time() + $retry_minutes * MINUTE_IN_SECONDS);
						PKP_Store::log('#' . $id . ' DRY-RUN X traduction échec : ' . $text_en->get_error_message());
					} else {
						$image_id = PKP_CPT::image_id($id);
						$preview = [
							'network' => 'x',
							'text' => $text_en,
							'characters' => function_exists('mb_strlen') ? mb_strlen($text_en) : strlen($text_en),
							'thread_count' => count(PKP_X::split_thread($text_en)),
							'image_id' => $image_id,
							'image_url' => $image_id > 0 ? PKP_CPT::image_url($id) : '',
						];
						update_post_meta($id, PKP_CPT::META_X_STATUS, 'skipped');
						update_post_meta($id, PKP_CPT::META_X_AT, time());
						update_post_meta($id, PKP_CPT::META_X_ERROR, 'Dry-run : non publié.');
						PKP_Store::log('#' . $id . ' DRY-RUN X : ' . wp_json_encode($preview));
					}
				}
			} else {
				$attempts = (int) get_post_meta($id, PKP_CPT::META_X_ATTEMPTS, true);
				$at = (int) get_post_meta($id, PKP_CPT::META_X_AT, true);
				$skip = in_array($status, ['ok', 'disabled'], true)
					|| ($status === 'sending' && $at > 0 && (time() - $at) < 30 * MINUTE_IN_SECONDS)
					|| (in_array($status, ['error', 'sending'], true) && $attempts >= $max_attempts);
				if (!$skip && self::acquire_lock($id, 'x')) {
					try {
						update_post_meta($id, PKP_CPT::META_X_STATUS, 'sending');
						update_post_meta($id, PKP_CPT::META_X_AT, time());
						update_post_meta($id, PKP_CPT::META_X_ATTEMPTS, $attempts + 1);
						update_post_meta($id, PKP_CPT::META_X_ERROR, '');

						$text_en = self::resolve_english($id, $text_fr);
						if (is_wp_error($text_en)) {
							update_post_meta($id, PKP_CPT::META_X_STATUS, 'error');
							update_post_meta($id, PKP_CPT::META_X_ERROR, $text_en->get_error_message());
							update_post_meta($id, PKP_CPT::META_RETRY_AFTER, time() + $retry_minutes * MINUTE_IN_SECONDS);
							PKP_Store::log('#' . $id . ' X traduction échec : ' . $text_en->get_error_message());
						} else {
							$res = PKP_X::publish($id, $text_en);
							if (is_wp_error($res)) {
								update_post_meta($id, PKP_CPT::META_X_STATUS, 'error');
								update_post_meta($id, PKP_CPT::META_X_ERROR, $res->get_error_message());
								update_post_meta($id, PKP_CPT::META_RETRY_AFTER, time() + $retry_minutes * MINUTE_IN_SECONDS);
								PKP_Store::log('#' . $id . ' X échec : ' . $res->get_error_message());
							} else {
								update_post_meta($id, PKP_CPT::META_X_STATUS, 'ok');
								update_post_meta($id, PKP_CPT::META_X_AT, time());
								update_post_meta($id, PKP_CPT::META_X_ID, (string) ($res['id'] ?? ''));
								update_post_meta($id, PKP_CPT::META_X_URL, (string) ($res['url'] ?? ''));
								update_post_meta($id, PKP_CPT::META_X_IMAGE_ATTACHED, PKP_CPT::image_id($id) > 0 ? 1 : 0);
								update_post_meta($id, PKP_CPT::META_X_ERROR, '');
								PKP_Store::log('#' . $id . ' publié sur X.');
							}
						}
					} catch (Throwable $e) {
						update_post_meta($id, PKP_CPT::META_X_STATUS, 'error');
						update_post_meta($id, PKP_CPT::META_X_ERROR, $e->getMessage());
						PKP_Store::log('#' . $id . ' X exception : ' . $e->getMessage());
					} finally {
						self::release_lock($id, 'x');
					}
				}
			}
		}

		$li_ok = !$li_on || in_array(PKP_CPT::network_status($id, 'linkedin'), ['ok', 'skipped', 'disabled'], true);
		$x_ok = !$x_on || in_array(PKP_CPT::network_status($id, 'x'), ['ok', 'skipped', 'disabled'], true);
		if ($li_ok && $x_ok) {
			update_post_meta($id, PKP_CPT::META_DONE_AT, time());
		}
		if ($notify) {
			self::maybe_queue_failure_notification($id);
		}
		if (class_exists('PKP_Reflections') && PKP_Reflections::enabled()) {
			PKP_Reflections::sync($id);
		}
	}

	/**
	 * Version anglaise : manuelle si saisie, sinon traduction auto (recalculée
	 * si le texte FR a changé depuis la dernière traduction automatique).
	 *
	 * @return string|WP_Error
	 */
	public static function resolve_english(int $id, string $text_fr) {
		$manual = PKP_CPT::en($id);
		$is_auto = (int) get_post_meta($id, PKP_CPT::META_TEXT_EN_AUTO, true) === 1;
		$hash = (string) get_post_meta($id, PKP_CPT::META_X_TEXT_HASH, true);
		$current_hash = md5($text_fr);

		if ($manual !== '' && (!$is_auto || $hash === $current_hash)) {
			$len = function_exists('mb_strlen') ? mb_strlen($manual) : strlen($manual);
			if ($len > 10000) {
				return new WP_Error('pkp_en_too_long', 'Version EN manuelle trop longue (' . $len . '/10 000).');
			}
			return $manual;
		}

		$translated = PKP_Translator::translate($text_fr, 0);
		if (is_wp_error($translated)) {
			return $translated;
		}
		update_post_meta($id, PKP_CPT::META_TEXT_EN, $translated);
		update_post_meta($id, PKP_CPT::META_TEXT_EN_AUTO, 1);
		update_post_meta($id, PKP_CPT::META_X_TEXT_HASH, $current_hash);
		return $translated;
	}

	/**
	 * Relance manuelle d'un réseau.
	 *
	 * @return true|WP_Error
	 */
	public static function retry_network(int $id, string $network) {
		$post = get_post($id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE) {
			return new WP_Error('pkp_not_found', 'Punchline introuvable.');
		}
		if ($post->post_status !== 'publish') {
			return new WP_Error('pkp_not_published', 'La punchline n’est pas encore publiée.');
		}
		if (!in_array($network, ['linkedin', 'x'], true)) {
			return new WP_Error('pkp_bad_network', 'Réseau inconnu.');
		}
		$preserve_x_thread = $network === 'x'
			&& PKP_X_Browser::enabled()
			&& PKP_X_Browser::stored_thread_ids($id) !== [];
		if ($preserve_x_thread) {
			delete_post_meta($id, PKP_CPT::META_X_ERROR);
			delete_post_meta($id, PKP_CPT::META_X_LOCK);
			delete_post_meta($id, PKP_CPT::META_X_BROWSER_CLAIMED_AT);
		} else {
			PKP_CPT::reset_network($id, $network);
		}
		delete_post_meta($id, PKP_CPT::META_RETRY_AFTER);
		update_post_meta($id, $network === 'linkedin' ? PKP_CPT::META_LI_STATUS : PKP_CPT::META_X_STATUS, 'pending');
		self::publish_networks($id, $network, false);
		// La réponse directe de relance sert de feedback : pas de second mail d'échec.
		$notified = self::notified_failures($id);
		$status = PKP_CPT::network_status($id, $network);
		if ($status === 'error') {
			$error = trim(PKP_CPT::share_error($id, $network));
			$notified[$network] = $error !== '' ? $error : 'Échec de publication.';
		} elseif (in_array($status, ['pending', 'sending'], true)) {
			// Le runner navigateur confirmera plus tard : conserver l'échec notifié
			// pour envoyer un feedback positif à la résolution.
		} else {
			unset($notified[$network]);
		}
		self::save_notified_failures($id, $notified);
		return true;
	}

	private static function acquire_lock(int $id, string $network): bool {
		$key = $network === 'linkedin' ? PKP_CPT::META_LI_LOCK : PKP_CPT::META_X_LOCK;
		$at = (int) get_post_meta($id, $key, true);
		if ($at > 0 && (time() - $at) < 15 * MINUTE_IN_SECONDS) {
			return false;
		}
		if ($at > 0) {
			delete_post_meta($id, $key);
		}
		return (bool) add_post_meta($id, $key, time(), true);
	}

	private static function release_lock(int $id, string $network): void {
		$key = $network === 'linkedin' ? PKP_CPT::META_LI_LOCK : PKP_CPT::META_X_LOCK;
		delete_post_meta($id, $key);
	}

	private static function sanitize_text(string $text): string {
		$text = wp_unslash($text);
		$text = sanitize_textarea_field($text);
		$text = preg_replace("/\r\n?/", "\n", $text) ?? $text;
		return trim($text);
	}

	/**
	 * Prochaines punchlines programmées.
	 *
	 * @return int[]
	 */
	public static function upcoming(int $limit = 10): array {
		$q = new WP_Query([
			'post_type' => PKP_CPT::TYPE,
			'post_status' => 'future',
			'fields' => 'ids',
			'posts_per_page' => $limit > 0 ? max(1, $limit) : -1,
			'no_found_rows' => true,
			'orderby' => 'date',
			'order' => 'ASC',
		]);
		return array_map('intval', $q->posts);
	}

	/**
	 * Punchlines publiées sur un mois calendaire complet (pagination 25 par défaut).
	 *
	 * @return array{ids:int[],total:int,pages:int}
	 */
	public static function published_in_month(string $month, int $page = 1, int $per_page = 25): array {
		$tz = self::tz();
		$first = new DateTimeImmutable($month . '-01', $tz);
		$last = $first->modify('last day of this month');
		$q = new WP_Query([
			'post_type' => PKP_CPT::TYPE,
			'post_status' => 'publish',
			'fields' => 'ids',
			'posts_per_page' => max(1, $per_page),
			'paged' => max(1, $page),
			'orderby' => 'date',
			'order' => 'DESC',
			'date_query' => [[
				'after' => $first->format('Y-m-d 00:00:00'),
				'before' => $last->format('Y-m-d 23:59:59'),
				'inclusive' => true,
			]],
		]);
		return [
			'ids' => array_map('intval', $q->posts),
			'total' => (int) $q->found_posts,
			'pages' => (int) $q->max_num_pages,
		];
	}

	/**
	 * Dernières punchlines publiées.
	 *
	 * @return int[]
	 */
	public static function recent(int $limit = 5): array {
		$q = new WP_Query([
			'post_type' => PKP_CPT::TYPE,
			'post_status' => 'publish',
			'fields' => 'ids',
			'posts_per_page' => max(1, $limit),
			'no_found_rows' => true,
			'orderby' => 'date',
			'order' => 'DESC',
		]);
		return array_map('intval', $q->posts);
	}

	/**
	 * @return array{future:int,published_month:int,errors:int}
	 */
	public static function counts(): array {
		$future = (int) wp_count_posts(PKP_CPT::TYPE)->future;
		$tz = self::tz();
		$first = (new DateTimeImmutable('first day of this month', $tz))->setTime(0, 0, 0);
		$last = (new DateTimeImmutable('last day of this month', $tz))->setTime(23, 59, 59);
		$q = new WP_Query([
			'post_type' => PKP_CPT::TYPE,
			'post_status' => 'publish',
			'fields' => 'ids',
			'posts_per_page' => -1,
			'no_found_rows' => true,
			'date_query' => [[
				'after' => $first->format('Y-m-d H:i:s'),
				'before' => $last->format('Y-m-d H:i:s'),
				'inclusive' => true,
			]],
		]);
		$errors = 0;
		foreach ($q->posts as $id) {
			if (PKP_CPT::network_status((int) $id, 'linkedin') === 'error' || PKP_CPT::network_status((int) $id, 'x') === 'error') {
				$errors++;
			}
		}
		return [
			'future' => $future,
			'published_month' => count($q->posts),
			'errors' => $errors,
		];
	}
}
