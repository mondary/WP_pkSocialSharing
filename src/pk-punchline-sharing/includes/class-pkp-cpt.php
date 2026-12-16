<?php
/**
 * Type de contenu Punchline + accès aux champs.
 *
 * @package PK_Punchline_Sharing
 */

if (!defined('ABSPATH')) {
	exit;
}

final class PKP_CPT {

	const TYPE = 'pkp_punchline';

	const META_TEXT_EN = '_pkp_text_en';
	const META_TEXT_EN_AUTO = '_pkp_text_en_auto';
	const META_SOURCE = '_pkp_source';
	const META_IMAGE_ID = '_pkp_image_id';
	const META_EMAIL_SUBJECT = '_pkp_email_subject';
	const META_EMAIL_FROM = '_pkp_email_from';
	const META_MESSAGE_ID = '_pkp_message_id';
	const META_SCHEDULED_AT = '_pkp_scheduled_at';
	const META_FAILURE_NOTIFIED = '_pkp_failure_notified';

	const META_LI_STATUS = '_pkp_li_status';
	const META_LI_AT = '_pkp_li_at';
	const META_LI_URN = '_pkp_li_urn';
	const META_LI_URL = '_pkp_li_url';
	const META_LI_ERROR = '_pkp_li_error';
	const META_LI_ATTEMPTS = '_pkp_li_attempts';
	const META_LI_LOCK = '_pkp_li_lock';

	const META_X_STATUS = '_pkp_x_status';
	const META_X_AT = '_pkp_x_at';
	const META_X_ID = '_pkp_x_id';
	const META_X_URL = '_pkp_x_url';
	const META_X_ERROR = '_pkp_x_error';
	const META_X_ATTEMPTS = '_pkp_x_attempts';
	const META_X_LOCK = '_pkp_x_lock';
	const META_X_TEXT = '_pkp_x_text';
	const META_X_TEXT_HASH = '_pkp_x_text_hash';
	const META_X_THREAD_IDS = '_pkp_x_thread_ids';
	const META_X_THREAD_INDEX = '_pkp_x_thread_index';
	const META_X_THREAD_COUNT = '_pkp_x_thread_count';
	const META_X_IMAGE_ATTACHED = '_pkp_x_image_attached';
	const META_X_BROWSER_CLAIMED_AT = '_pkp_x_browser_claimed_at';

	const META_RETRY_AFTER = '_pkp_retry_after';
	const META_DONE_AT = '_pkp_done_at';

	public static function register(): void {
		register_post_type(self::TYPE, [
			'labels' => [
				'name' => 'Punchlines',
				'singular_name' => 'Punchline',
				'menu_name' => 'Punchlines',
				'add_new' => 'Ajouter',
				'add_new_item' => 'Ajouter une punchline',
				'edit_item' => 'Modifier la punchline',
				'new_item' => 'Nouvelle punchline',
				'view_item' => 'Voir la punchline',
				'search_items' => 'Chercher une punchline',
				'not_found' => 'Aucune punchline',
				'not_found_in_trash' => 'Aucune punchline dans la corbeille',
			],
			'public' => false,
			'publicly_queryable' => false,
			'exclude_from_search' => true,
			'show_ui' => true,
			'show_in_menu' => false,
			'show_in_admin_bar' => false,
			'show_in_rest' => false,
			'supports' => ['title', 'editor', 'thumbnail', 'custom-fields'],
			'capability_type' => 'post',
			'map_meta_cap' => true,
			'hierarchical' => false,
			'rewrite' => false,
			'query_var' => false,
			'delete_with_user' => false,
		]);
	}

	public static function fr(int $id): string {
		return trim((string) get_post_field('post_content', $id));
	}

	public static function en(int $id): string {
		return trim((string) get_post_meta($id, self::META_TEXT_EN, true));
	}

	public static function scheduled_local(int $id): string {
		$date = get_post_field('post_date', $id);
		return is_string($date) ? $date : '';
	}

	public static function image_id(int $id): int {
		$thumb = (int) get_post_thumbnail_id($id);
		if ($thumb > 0) {
			return $thumb;
		}
		return (int) get_post_meta($id, self::META_IMAGE_ID, true);
	}

	public static function image_url(int $id, string $size = 'full'): string {
		$image_id = self::image_id($id);
		if ($image_id <= 0) {
			return '';
		}
		$url = wp_get_attachment_image_url($image_id, $size);
		return is_string($url) ? $url : '';
	}

	public static function network_status(int $id, string $network): string {
		$key = $network === 'linkedin' ? self::META_LI_STATUS : self::META_X_STATUS;
		$status = (string) get_post_meta($id, $key, true);
		return $status !== '' ? $status : 'pending';
	}

	public static function share_url(int $id, string $network): string {
		$key = $network === 'linkedin' ? self::META_LI_URL : self::META_X_URL;
		return (string) get_post_meta($id, $key, true);
	}

	public static function share_error(int $id, string $network): string {
		$key = $network === 'linkedin' ? self::META_LI_ERROR : self::META_X_ERROR;
		return (string) get_post_meta($id, $key, true);
	}

	/**
	 * Statut lisible pour le calendrier.
	 *
	 * @return array{label:string,tone:string}
	 */
	public static function display_status(int $id): array {
		$post_status = (string) get_post_status($id);
		if ($post_status === 'draft') {
			return ['label' => 'Brouillon', 'tone' => 'muted'];
		}
		if ($post_status === 'future') {
			return ['label' => 'Planifié', 'tone' => 'warn'];
		}
		if ($post_status !== 'publish') {
			return ['label' => ucfirst($post_status), 'tone' => 'muted'];
		}

		$li_on = (int) PKP_Store::effective('linkedin_enabled') === 1;
		$x_on = (int) PKP_Store::effective('x_enabled') === 1;
		$li = self::network_status($id, 'linkedin');
		$x = self::network_status($id, 'x');

		$errors = 0;
		$ok = 0;
		$skipped = 0;
		$total = 0;
		if ($li_on && $li !== 'disabled') {
			$total++;
			if ($li === 'ok') {
				$ok++;
			} elseif ($li === 'error') {
				$errors++;
			} elseif ($li === 'skipped') {
				$skipped++;
			}
		}
		if ($x_on && $x !== 'disabled') {
			$total++;
			if ($x === 'ok') {
				$ok++;
			} elseif ($x === 'error') {
				$errors++;
			} elseif ($x === 'skipped') {
				$skipped++;
			}
		}

		if ($total === 0) {
			return ['label' => 'Aucun réseau', 'tone' => 'muted'];
		}
		if ($errors > 0) {
			return ['label' => $ok > 0 ? 'Partiel' : 'Échec', 'tone' => 'bad'];
		}
		if ($skipped >= $total) {
			return ['label' => 'Dry-run', 'tone' => 'muted'];
		}
		if (($ok + $skipped) >= $total) {
			return ['label' => 'Publié', 'tone' => 'ok'];
		}
		return ['label' => 'Publication…', 'tone' => 'warn'];
	}

	/**
	 * Badge HTML d'un réseau.
	 *
	 * @param string $status pending|sending|ok|error|skipped|disabled
	 * @return string
	 */
	public static function badge(string $status): string {
		$map = [
			'ok' => ['Publié', 'ok'],
			'sending' => ['En cours', 'warn'],
			'error' => ['Échec', 'bad'],
			'skipped' => ['Dry-run', 'muted'],
			'disabled' => ['Désactivé', 'muted'],
			'pending' => ['En attente', 'muted'],
		];
		$entry = $map[$status] ?? ['—', 'muted'];
		return '<span class="pkp-badge pkp-badge--' . esc_attr($entry[1]) . '">' . esc_html($entry[0]) . '</span>';
	}

	/**
	 * Supprime les métas de partage (utile avant une relance manuelle).
	 *
	 * @param int $id
	 * @param string $network linkedin|x
	 * @return void
	 */
	public static function reset_network(int $id, string $network): void {
		if ($network === 'linkedin') {
			delete_post_meta($id, self::META_LI_STATUS);
			delete_post_meta($id, self::META_LI_AT);
			delete_post_meta($id, self::META_LI_URN);
			delete_post_meta($id, self::META_LI_URL);
			delete_post_meta($id, self::META_LI_ERROR);
			delete_post_meta($id, self::META_LI_ATTEMPTS);
			delete_post_meta($id, self::META_LI_LOCK);
			return;
		}
		delete_post_meta($id, self::META_X_STATUS);
		delete_post_meta($id, self::META_X_AT);
		delete_post_meta($id, self::META_X_ID);
		delete_post_meta($id, self::META_X_URL);
		delete_post_meta($id, self::META_X_ERROR);
		delete_post_meta($id, self::META_X_ATTEMPTS);
		delete_post_meta($id, self::META_X_LOCK);
		delete_post_meta($id, self::META_X_THREAD_IDS);
		delete_post_meta($id, self::META_X_THREAD_INDEX);
		delete_post_meta($id, self::META_X_THREAD_COUNT);
		delete_post_meta($id, self::META_X_IMAGE_ATTACHED);
		delete_post_meta($id, self::META_X_BROWSER_CLAIMED_AT);
	}
}
