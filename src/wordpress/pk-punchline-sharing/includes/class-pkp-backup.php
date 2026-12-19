<?php
/**
 * Backup JSON des punchlines passées, présentes et à venir.
 *
 * Les fichiers sont écrits dans wp-content/pkpunchline-backups/ (o2switch),
 * hors médiathèque publique. Les images restent dans la médiathèque WordPress
 * et sont référencées par URL + chemin local.
 *
 * @package PK_Punchline_Sharing
 */

if (!defined('ABSPATH')) {
	exit;
}

final class PKP_Backup {

	const HOOK = 'pkp_daily_backup';
	const KEEP = 30;

	public static function dir(): string {
		return WP_CONTENT_DIR . '/pkpunchline-backups';
	}

	public static function schedule(): void {
		if (!wp_next_scheduled(self::HOOK)) {
			$next = strtotime('tomorrow 03:00');
			if (!$next) {
				$next = time() + HOUR_IN_SECONDS;
			}
			wp_schedule_event($next, 'daily', self::HOOK);
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook(self::HOOK);
	}

	public static function cron(): void {
		self::snapshot('daily');
	}

	/**
	 * Écrit un snapshot JSON et retourne ses métadonnées.
	 *
	 * @param string $reason
	 * @return array|WP_Error
	 */
	public static function snapshot(string $reason = 'manual') {
		$dir = self::dir();
		if (!wp_mkdir_p($dir)) {
			return new WP_Error('pkp_backup_dir', 'Impossible de créer le dossier de backup.');
		}
		self::protect($dir);
		$items = self::items();
		$generated = current_time('mysql');
		$payload = [
			'generated_at' => $generated,
			'reason' => $reason,
			'site' => home_url('/'),
			'count' => count($items),
			'items' => $items,
		];
		$base = 'punchlines-' . wp_date('Y-m-d-His');
		$filename = $base . '.json';
		$i = 2;
		while (file_exists($dir . '/' . $filename)) {
			$filename = $base . '-' . $i . '.json';
			$i++;
		}
		$path = $dir . '/' . $filename;
		$json = wp_json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if (!is_string($json) || file_put_contents($path, $json) === false) {
			return new WP_Error('pkp_backup_write', 'Impossible d’écrire le fichier de backup.');
		}
		@chmod($path, 0640);
		self::prune(self::KEEP);
		PKP_Store::log('Backup ' . $reason . ' : ' . $filename . ' (' . count($items) . ' punchlines).');
		return [
			'path' => $path,
			'filename' => $filename,
			'count' => count($items),
			'generated_at' => $generated,
			'url' => self::download_url($filename),
		];
	}

	/**
	 * Toutes les punchlines (passées, présentes, à venir), hors corbeille.
	 *
	 * @return array
	 */
	public static function items(): array {
		$q = new WP_Query([
			'post_type' => PKP_CPT::TYPE,
			'post_status' => ['future', 'publish', 'draft'],
			'fields' => 'ids',
			'posts_per_page' => -1,
			'no_found_rows' => true,
			'orderby' => 'date',
			'order' => 'ASC',
		]);
		$items = [];
		foreach ($q->posts as $id) {
			$id = (int) $id;
			$image_id = PKP_CPT::image_id($id);
			$image_path = $image_id > 0 ? get_attached_file($image_id) : '';
			$display = PKP_CPT::display_status($id);
			$thread_ids_raw = get_post_meta($id, PKP_CPT::META_X_THREAD_IDS, true);
			$thread_ids = [];
			if (is_string($thread_ids_raw) && $thread_ids_raw !== '') {
				$decoded = json_decode($thread_ids_raw, true);
				$thread_ids = is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
			}
			$items[] = [
				'id' => $id,
				'post_status' => (string) get_post_status($id),
				'status' => $display['label'],
				'scheduled_at' => (string) get_post_field('post_date', $id),
				'text_fr' => PKP_CPT::fr($id),
				'text_en' => PKP_CPT::en($id),
				'image_id' => $image_id,
				'image_url' => $image_id > 0 ? (string) wp_get_attachment_image_url($image_id, 'full') : '',
				'image_path' => is_string($image_path) ? $image_path : '',
				'linkedin' => [
					'status' => PKP_CPT::network_status($id, 'linkedin'),
					'url' => PKP_CPT::share_url($id, 'linkedin'),
					'error' => PKP_CPT::share_error($id, 'linkedin'),
				],
				'x' => [
					'status' => PKP_CPT::network_status($id, 'x'),
					'url' => PKP_CPT::share_url($id, 'x'),
					'error' => PKP_CPT::share_error($id, 'x'),
					'thread_count' => (int) get_post_meta($id, PKP_CPT::META_X_THREAD_COUNT, true),
					'thread_ids' => $thread_ids,
					'image_attached' => metadata_exists('post', $id, PKP_CPT::META_X_IMAGE_ATTACHED)
						? (int) get_post_meta($id, PKP_CPT::META_X_IMAGE_ATTACHED, true)
						: null,
				],
				'source' => (string) get_post_meta($id, PKP_CPT::META_SOURCE, true),
				'subject' => (string) get_post_meta($id, PKP_CPT::META_EMAIL_SUBJECT, true),
				'message_id' => (string) get_post_meta($id, PKP_CPT::META_MESSAGE_ID, true),
				'created_at' => (string) get_post_field('post_date', $id),
				'modified_at' => (string) get_post_field('post_modified', $id),
			];
		}
		return $items;
	}

	/**
	 * Liste des snapshots, du plus récent au plus ancien.
	 *
	 * @return array
	 */
	public static function list_files(): array {
		$files = glob(self::dir() . '/*.json') ?: [];
		usort($files, static function (string $a, string $b): int {
			return filemtime($b) <=> filemtime($a);
		});
		$out = [];
		foreach ($files as $path) {
			$filename = basename($path);
			$out[] = [
				'filename' => $filename,
				'size' => (int) filesize($path),
				'mtime' => (int) filemtime($path),
				'url' => self::download_url($filename),
			];
		}
		return $out;
	}

	public static function download_url(string $filename): string {
		$url = add_query_arg([
			'action' => 'pkp_download_backup',
			'file' => rawurlencode($filename),
		], admin_url('admin-post.php'));
		return wp_nonce_url($url, 'pkp_download_backup');
	}

	/**
	 * Handler admin-post de téléchargement.
	 */
	public static function download(): void {
		if (!current_user_can('manage_options')) {
			wp_die('Accès refusé.', '', ['response' => 403]);
		}
		check_admin_referer('pkp_download_backup');
		$file = isset($_GET['file']) ? basename(rawurldecode((string) wp_unslash($_GET['file']))) : '';
		if ($file === '' || !preg_match('/^punchlines-[0-9-]+\.json$/', $file)) {
			wp_die('Fichier invalide.', '', ['response' => 400]);
		}
		$path = self::dir() . '/' . $file;
		if (!is_file($path)) {
			wp_die('Fichier introuvable.', '', ['response' => 404]);
		}
		nocache_headers();
		header('Content-Type: application/json; charset=utf-8');
		header('Content-Disposition: attachment; filename="' . $file . '"');
		header('Content-Length: ' . (string) filesize($path));
		readfile($path);
		exit;
	}

	private static function prune(int $keep): void {
		$files = glob(self::dir() . '/*.json') ?: [];
		usort($files, static function (string $a, string $b): int {
			return filemtime($b) <=> filemtime($a);
		});
		foreach (array_slice($files, max(1, $keep)) as $old) {
			@unlink($old);
		}
	}

	private static function protect(string $dir): void {
		$htaccess = $dir . '/.htaccess';
		if (!file_exists($htaccess)) {
			@file_put_contents($htaccess, "Require all denied\nDeny from all\n");
		}
		$index = $dir . '/index.php';
		if (!file_exists($index)) {
			@file_put_contents($index, "<?php\n// Silence.\n");
		}
	}
}
