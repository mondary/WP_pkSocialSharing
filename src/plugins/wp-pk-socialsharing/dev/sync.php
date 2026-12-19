<?php
/**
 * Development-only plugin sync endpoint.
 *
 * This file is NOT part of the WordPress.org package. It is loaded only when
 * PKLIAP_ENABLE_SYNC_ROUTES is defined and true in wp-config.php, and the
 * folder is excluded from the public zip.
 *
 * @package PK Social Auto Publisher
 */

if (!defined('ABSPATH')) {
	exit;
}

final class PKLIAP_Dev_Sync {
	private static function base_dir(): string {
		return dirname(__DIR__);
	}

	private static function version(): string {
		$data = get_file_data(self::base_dir() . '/pk-linkedin-autopublish.php', ['Version' => 'Version'], 'plugin');
		$ver = is_array($data) ? (string) ($data['Version'] ?? '') : '';
		return $ver !== '' ? $ver : '0.00';
	}

	public static function init(): void {
		add_action('rest_api_init', [__CLASS__, 'register_routes']);
	}

	public static function register_routes(): void {
		$permission = static function (): bool {
			return current_user_can('update_plugins');
		};

		register_rest_route('pksocialsharing/v1', '/sync-plugin/manifest', [
			'methods' => 'GET',
			'permission_callback' => $permission,
			'callback' => [__CLASS__, 'rest_manifest'],
		]);

		register_rest_route('pksocialsharing/v1', '/sync-plugin', [
			'methods' => 'POST',
			'permission_callback' => $permission,
			'callback' => [__CLASS__, 'rest_sync'],
		]);
	}

	public static function rest_manifest(WP_REST_Request $request): WP_REST_Response {
		$base_dir = trailingslashit(self::base_dir());

		return new WP_REST_Response([
			'slug' => basename(self::base_dir()),
			'version' => self::version(),
			'base' => basename(self::base_dir()),
			'files' => array_values(self::collect_files($base_dir)),
		], 200);
	}

	public static function rest_sync(WP_REST_Request $request): WP_REST_Response {
		$params = $request->get_json_params();
		if (!is_array($params)) {
			return new WP_REST_Response(['error' => 'JSON invalide'], 400);
		}

		$dry_run = !empty($params['dry_run']);
		$files = isset($params['files']) && is_array($params['files']) ? $params['files'] : [];
		$delete_paths = isset($params['delete_paths']) && is_array($params['delete_paths']) ? $params['delete_paths'] : [];
		$base_dir = trailingslashit(self::base_dir());
		$written = [];
		$deleted = [];
		$errors = [];

		foreach ($files as $item) {
			$rel = is_array($item) ? (string) ($item['path'] ?? '') : '';
			$content_b64 = is_array($item) ? (string) ($item['content_b64'] ?? '') : '';
			if ($rel === '' || $content_b64 === '') {
				$errors[] = ['type' => 'file', 'message' => 'Entrée fichier invalide'];
				continue;
			}
			$rel = ltrim($rel, '/');
			if (!self::is_safe_rel_path($rel)) {
				$errors[] = ['type' => 'file', 'path' => $rel, 'message' => 'Chemin interdit'];
				continue;
			}

			if (!$dry_run) {
				$abs = $base_dir . $rel;
				$dir = dirname($abs);
				if (!is_dir($dir) && !wp_mkdir_p($dir)) {
					$errors[] = ['type' => 'file', 'path' => $rel, 'message' => 'Impossible de créer le dossier'];
					continue;
				}
				$decoded = base64_decode($content_b64, true);
				if ($decoded === false) {
					$errors[] = ['type' => 'file', 'path' => $rel, 'message' => 'base64 invalide'];
					continue;
				}
				if (file_put_contents($abs, $decoded) === false) {
					$errors[] = ['type' => 'file', 'path' => $rel, 'message' => 'Écriture échouée'];
					continue;
				}
			}

			$written[] = $rel;
		}

		foreach ($delete_paths as $rel) {
			$rel = is_string($rel) ? ltrim($rel, '/') : '';
			if ($rel === '') {
				continue;
			}
			if (!self::is_safe_rel_path($rel)) {
				$errors[] = ['type' => 'delete', 'path' => $rel, 'message' => 'Chemin interdit'];
				continue;
			}
			if (!$dry_run) {
				$abs = $base_dir . $rel;
				if (file_exists($abs) && is_file($abs) && !unlink($abs)) {
					$errors[] = ['type' => 'delete', 'path' => $rel, 'message' => 'Suppression échouée'];
					continue;
				}
			}
			$deleted[] = $rel;
		}

		$status = $errors ? 207 : 200;
		return new WP_REST_Response([
			'slug' => basename(self::base_dir()),
			'dry_run' => $dry_run,
			'written' => $written,
			'deleted' => $deleted,
			'errors' => $errors,
		], $status);
	}

	private static function is_safe_rel_path(string $rel): bool {
		if ($rel === '' || strpos($rel, "\0") !== false) {
			return false;
		}
		if (strpos($rel, '..') !== false || strncmp($rel, '.', 1) === 0) {
			return false;
		}
		return (bool) preg_match('#^[A-Za-z0-9/_\.-]+$#', $rel);
	}

	private static function collect_files(string $base_dir): array {
		$base_dir = trailingslashit($base_dir);
		$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base_dir, FilesystemIterator::SKIP_DOTS));
		$files = [];
		foreach ($rii as $file) {
			if (!$file->isFile()) {
				continue;
			}
			$abs = $file->getPathname();
			$rel = str_replace($base_dir, '', $abs);
			$rel = str_replace('\\', '/', $rel);

			if (strpos($rel, '/.DS_Store') !== false || strpos($rel, '/.git') !== false || strpos($rel, '/node_modules/') !== false) {
				continue;
			}
			if (!self::is_safe_rel_path($rel)) {
				continue;
			}
			$content = file_get_contents($abs);
			if ($content === false) {
				continue;
			}
			$files[$rel] = [
				'path' => $rel,
				'size' => strlen($content),
				'sha1' => sha1($content),
			];
		}
		ksort($files);
		return $files;
	}
}

PKLIAP_Dev_Sync::init();
