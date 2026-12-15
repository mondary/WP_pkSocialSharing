<?php
/**
 * Section publique « Réflexions » : archive et pages des punchlines publiées.
 *
 * Réversible : l'option site_reflections_enabled masque tout (routes, menu,
 * flux, sitemap) ; purge_all() supprime les réflexions et leurs marqueurs.
 *
 * @package PK_Punchline_Sharing
 */

if (!defined('ABSPATH')) {
	exit;
}

final class PKP_Reflections {

	const CPT = 'pkp_reflection';
	const OPTION_ENABLED = 'site_reflections_enabled';
	const OPTION_FLUSH = 'pkp_reflections_flush_needed';

	const META_SITE_PUBLISH = '_pkp_site_publish';
	const META_PUNCHLINE_ID = '_pkp_punchline_id';
	const META_REFLECTION_ID = '_pkp_reflection_id';
	const META_EN = '_pkp_reflection_en';
	const META_LI_URL = '_pkp_reflection_li_url';
	const META_X_URL = '_pkp_reflection_x_url';

	public static function init(): void {
		add_action('init', [__CLASS__, 'register_cpt']);
		add_action('init', [__CLASS__, 'maybe_flush'], 999);
		add_filter('template_include', [__CLASS__, 'template_include']);
		add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_assets']);
		add_filter('wp_nav_menu_items', [__CLASS__, 'menu_items'], 10, 2);
		add_action('wp', [__CLASS__, 'prepare_head']);
		add_action('wp_head', [__CLASS__, 'output_head'], 2);
		add_action('pre_get_posts', [__CLASS__, 'archive_query']);
		add_action('transition_post_status', [__CLASS__, 'on_transition'], 20, 3);
		add_action('post_updated', [__CLASS__, 'on_post_updated'], 20, 3);
		add_action('added_post_meta', [__CLASS__, 'on_meta_change'], 20, 4);
		add_action('updated_post_meta', [__CLASS__, 'on_meta_change'], 20, 4);
		add_action('deleted_post_meta', [__CLASS__, 'on_meta_delete'], 20, 4);
		add_action('before_delete_post', [__CLASS__, 'on_delete_punchline']);
	}

	public static function enabled(): bool {
		return (int) PKP_Store::effective(self::OPTION_ENABLED) === 1;
	}

	public static function register_cpt(): void {
		if (!self::enabled()) {
			return;
		}
		register_post_type(self::CPT, [
			'labels' => [
				'name' => 'Réflexions',
				'singular_name' => 'Réflexion',
				'archives' => 'Réflexions',
			],
			'public' => true,
			'publicly_queryable' => true,
			'exclude_from_search' => false,
			'show_ui' => false,
			'show_in_menu' => false,
			'show_in_admin_bar' => false,
			'show_in_rest' => false,
			'has_archive' => 'reflexions',
			'rewrite' => [
				'slug' => 'reflexions',
				'with_front' => false,
				'feeds' => true,
				'pages' => true,
			],
			'query_var' => true,
			'supports' => ['title', 'editor', 'thumbnail', 'excerpt', 'custom-fields'],
			'taxonomies' => [],
			'hierarchical' => false,
			'delete_with_user' => false,
		]);
	}

	public static function maybe_flush(): void {
		if (get_option(self::OPTION_FLUSH)) {
			delete_option(self::OPTION_FLUSH);
			flush_rewrite_rules(false);
		}
	}

	public static function flush_rules(): void {
		update_option(self::OPTION_FLUSH, 1, false);
		flush_rewrite_rules(false);
		delete_option(self::OPTION_FLUSH);
		do_action('litespeed_purge_all');
	}

	private static function purge_reflection_cache(int $reflection_id): void {
		if ($reflection_id > 0) {
			$url = get_permalink($reflection_id);
			if ($url) {
				do_action('litespeed_purge_url', $url);
			}
		}
		$archive = get_post_type_archive_link(self::CPT);
		if ($archive) {
			do_action('litespeed_purge_url', $archive);
		}
	}

	public static function template_include(string $template): string {
		if (!self::enabled()) {
			return $template;
		}
		if (is_post_type_archive(self::CPT)) {
			$file = PKP_DIR . 'templates/reflections-archive.php';
			return file_exists($file) ? $file : $template;
		}
		if (is_singular(self::CPT)) {
			$file = PKP_DIR . 'templates/reflection-single.php';
			return file_exists($file) ? $file : $template;
		}
		return $template;
	}

	public static function enqueue_assets(): void {
		if (!self::enabled()) {
			return;
		}
		if (is_post_type_archive(self::CPT) || is_singular(self::CPT)) {
			wp_enqueue_style('pkp-reflections', PKP_URL . 'assets/reflections.css', [], PKP_VERSION);
		}
	}

	public static function archive_query($query): void {
		if (is_admin() || !$query->is_main_query() || !self::enabled()) {
			return;
		}
		if ($query->is_post_type_archive(self::CPT)) {
			$query->set('posts_per_page', 12);
			$query->set('orderby', 'date');
			$query->set('order', 'DESC');
		}
	}

	public static function menu_items($items, $args) {
		if (!self::enabled() || is_admin()) {
			return $items;
		}
		$location = isset($args->theme_location) ? (string) $args->theme_location : '';
		if (!in_array($location, ['primary', 'mobile', 'main'], true)) {
			return $items;
		}
		if (strpos((string) $items, 'pkp-reflections-menu') !== false) {
			return $items;
		}
		$url = get_post_type_archive_link(self::CPT);
		if (!$url) {
			return $items;
		}
		$current = (is_post_type_archive(self::CPT) || is_singular(self::CPT)) ? ' current-menu-item' : '';
		$items .= '<li class="menu-item pkp-reflections-menu' . $current . '"><a href="' . esc_url($url) . '">Réflexions</a></li>';
		return $items;
	}

	private static function is_reflections_page(): bool {
		return self::enabled() && (is_post_type_archive(self::CPT) || is_singular(self::CPT));
	}

	/**
	 * Prend la main sur les balises SEO des pages Réflexions (au lieu des métas
	 * génériques du mu-plugin PK SEO Head / Slim SEO), sans toucher au reste du site.
	 */
	public static function prepare_head(): void {
		if (!self::is_reflections_page()) {
			return;
		}
		remove_action('wp_head', 'pkseo_head', 1);
		remove_action('wp_head', 'rel_canonical');
		remove_all_actions('slim_seo_head');
	}

	public static function output_head(): void {
		if (!self::is_reflections_page()) {
			return;
		}
		$site_name = get_bloginfo('name');
		$is_single = is_singular(self::CPT);
		$description = 'Notes et analyses sur l’IA, le logiciel, le SaaS et ce qui change vraiment.';
		$url = (string) get_post_type_archive_link(self::CPT);
		$image = '';
		$type = 'website';
		$schema = [
			'@context' => 'https://schema.org',
			'@type' => 'CollectionPage',
			'name' => 'Réflexions',
			'description' => $description,
			'url' => $url,
		];
		if ($is_single) {
			$id = (int) get_queried_object_id();
			$title = get_the_title($id);
			$excerpt = get_the_excerpt($id);
			if ($excerpt === '') {
				$excerpt = wp_strip_all_tags((string) get_post_field('post_content', $id));
			}
			$description = wp_strip_all_tags((string) $excerpt);
			if (function_exists('mb_substr')) {
				$description = mb_substr($description, 0, 160);
			} else {
				$description = substr($description, 0, 160);
			}
			$url = (string) get_permalink($id);
			$type = 'article';
			if (has_post_thumbnail($id)) {
				$image = (string) wp_get_attachment_image_url(get_post_thumbnail_id($id), 'large');
			}
			$schema = [
				'@context' => 'https://schema.org',
				'@type' => 'BlogPosting',
				'headline' => $title,
				'description' => $description,
				'url' => $url,
				'datePublished' => get_the_date('c', $id),
				'dateModified' => get_the_modified_date('c', $id),
				'author' => ['@type' => 'Person', 'name' => $site_name],
				'publisher' => ['@type' => 'Person', 'name' => $site_name],
			];
			if ($image !== '') {
				$schema['image'] = [$image];
			}
		}
		$og_title = wp_get_document_title();
		echo '<meta name="description" content="' . esc_attr($description) . '" />' . "\n";
		echo '<link rel="canonical" href="' . esc_url($url) . '" />' . "\n";
		echo '<meta property="og:site_name" content="' . esc_attr($site_name) . '" />' . "\n";
		echo '<meta property="og:type" content="' . esc_attr($type) . '" />' . "\n";
		echo '<meta property="og:title" content="' . esc_attr($og_title) . '" />' . "\n";
		echo '<meta property="og:description" content="' . esc_attr($description) . '" />' . "\n";
		echo '<meta property="og:url" content="' . esc_url($url) . '" />' . "\n";
		if ($image !== '') {
			echo '<meta property="og:image" content="' . esc_url($image) . '" />' . "\n";
		}
		echo '<meta property="og:locale" content="' . esc_attr(get_locale()) . '" />' . "\n";
		echo '<meta name="twitter:card" content="summary_large_image" />' . "\n";
		echo '<meta name="twitter:title" content="' . esc_attr($og_title) . '" />' . "\n";
		echo '<meta name="twitter:description" content="' . esc_attr($description) . '" />' . "\n";
		if ($image !== '') {
			echo '<meta name="twitter:image" content="' . esc_url($image) . '" />' . "\n";
		}
		echo '<script type="application/ld+json">' . wp_json_encode($schema) . '</script>' . "\n";
	}

	public static function site_publish_enabled(int $punchline_id): bool {
		$meta = get_post_meta($punchline_id, self::META_SITE_PUBLISH, true);
		return $meta !== '0';
	}

	/**
	 * Formate le texte de la punchline pour le site (sans Markdown ni hashtags isolés).
	 */
	private static function format_content(string $text): string {
		$text = str_replace(["\r\n", "\r"], "\n", trim($text));
		if ($text === '') {
			return '';
		}
		$text = preg_replace('/\*\*(.+?)\*\*/us', '$1', $text) ?? $text;
		$text = preg_replace('/`([^`]+)`/u', '$1', $text) ?? $text;
		$lines = explode("\n", $text);
		while (!empty($lines)) {
			$last = trim((string) end($lines));
			if ($last === '') {
				array_pop($lines);
				continue;
			}
			if (preg_match('/^(?:#[\p{L}\p{N}_]+(?:\s+|$))+$/u', $last)) {
				array_pop($lines);
				continue;
			}
			break;
		}
		$clean = trim(implode("\n", $lines));
		$clean = preg_replace("/\n{3,}/", "\n\n", $clean) ?? $clean;
		return $clean;
	}

	private static function derive_title(string $text): string {
		$paragraphs = preg_split('/\n\s*\n+/u', trim($text));
		$first = is_array($paragraphs) && isset($paragraphs[0]) ? trim((string) $paragraphs[0]) : trim($text);
		$first = preg_replace('/^[\s\p{So}\p{Sk}\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}]+/u', '', $first) ?? $first;
		$first = preg_replace('/\s+/u', ' ', trim($first)) ?? trim($first);
		if ($first === '') {
			return 'Réflexion';
		}
		if (function_exists('mb_strlen') && mb_strlen($first) > 96) {
			$first = rtrim(mb_substr($first, 0, 95)) . '…';
		} elseif (!function_exists('mb_strlen') && strlen($first) > 96) {
			$first = rtrim(substr($first, 0, 95)) . '…';
		}
		return $first;
	}

	private static function derive_excerpt(string $content): string {
		return wp_trim_words(wp_strip_all_tags($content), 30, '…');
	}

	private static function unique_slug(string $title, int $punchline_id): string {
		$slug = sanitize_title($title);
		if ($slug === '') {
			$slug = 'reflexion-' . $punchline_id;
		}
		if (function_exists('mb_substr') && mb_strlen($slug) > 80) {
			$slug = rtrim(mb_substr($slug, 0, 80), '-');
		}
		return wp_unique_post_slug($slug, 0, 'publish', self::CPT, 0);
	}

	public static function find_reflection_id(int $punchline_id): int {
		$linked = (int) get_post_meta($punchline_id, self::META_REFLECTION_ID, true);
		if ($linked > 0) {
			$post = get_post($linked);
			if ($post && $post->post_type === self::CPT && $post->post_status !== 'trash') {
				return $linked;
			}
		}
		$found = get_posts([
			'post_type' => self::CPT,
			'post_status' => 'any',
			'fields' => 'ids',
			'posts_per_page' => 1,
			'no_found_rows' => true,
			'meta_key' => self::META_PUNCHLINE_ID,
			'meta_value' => $punchline_id,
		]);
		if ($found) {
			$id = (int) $found[0];
			update_post_meta($punchline_id, self::META_REFLECTION_ID, $id);
			return $id;
		}
		return 0;
	}

	public static function delete_reflection_for_punchline(int $punchline_id): void {
		$reflection_id = self::find_reflection_id($punchline_id);
		if ($reflection_id > 0) {
			wp_delete_post($reflection_id, true);
		}
		delete_post_meta($punchline_id, self::META_REFLECTION_ID);
	}

	/**
	 * Crée, met à jour ou supprime la réflexion publique liée à une punchline.
	 *
	 * @return int|WP_Error ID de la réflexion (0 si non publiée sur le site).
	 */
	public static function sync(int $punchline_id) {
		if (!self::enabled()) {
			return 0;
		}
		$post = get_post($punchline_id);
		if (!$post || $post->post_type !== PKP_CPT::TYPE) {
			return 0;
		}
		$existing = self::find_reflection_id($punchline_id);
		if ($post->post_status !== 'publish' || !self::site_publish_enabled($punchline_id)) {
			if ($existing > 0) {
				wp_delete_post($existing, true);
				self::purge_reflection_cache(0);
			}
			delete_post_meta($punchline_id, self::META_REFLECTION_ID);
			return 0;
		}
		$fr = PKP_CPT::fr($punchline_id);
		$content = self::format_content($fr);
		if ($content === '') {
			return 0;
		}
		$en = self::format_content(PKP_CPT::en($punchline_id));
		$title = self::derive_title($fr);
		$excerpt = self::derive_excerpt($content);
		$date = (string) get_post_field('post_date', $punchline_id);
		$date_gmt = (string) get_post_field('post_date_gmt', $punchline_id);
		$meta = [
			self::META_PUNCHLINE_ID => $punchline_id,
			self::META_EN => $en,
			self::META_LI_URL => PKP_CPT::share_url($punchline_id, 'linkedin'),
			self::META_X_URL => PKP_CPT::share_url($punchline_id, 'x'),
		];
		if ($existing > 0) {
			$res = wp_update_post([
				'ID' => $existing,
				'post_title' => $title,
				'post_content' => $content,
				'post_excerpt' => $excerpt,
				'post_status' => 'publish',
				'post_date' => $date,
				'post_date_gmt' => $date_gmt,
				'edit_date' => true,
			], true);
			if (is_wp_error($res)) {
				return $res;
			}
			$reflection_id = $existing;
		} else {
			$reflection_id = wp_insert_post([
				'post_type' => self::CPT,
				'post_status' => 'publish',
				'post_title' => $title,
				'post_name' => self::unique_slug($title, $punchline_id),
				'post_content' => $content,
				'post_excerpt' => $excerpt,
				'post_date' => $date,
				'post_date_gmt' => $date_gmt,
				'post_author' => $post->post_author ? (int) $post->post_author : 1,
				'comment_status' => 'closed',
				'ping_status' => 'closed',
				'meta_input' => $meta,
			], true);
			if (is_wp_error($reflection_id)) {
				return $reflection_id;
			}
			$reflection_id = (int) $reflection_id;
		}
		foreach ($meta as $key => $value) {
			update_post_meta($reflection_id, $key, $value);
		}
		$image_id = PKP_CPT::image_id($punchline_id);
		if ($image_id > 0) {
			set_post_thumbnail($reflection_id, $image_id);
		} else {
			delete_post_thumbnail($reflection_id);
		}
		update_post_meta($punchline_id, self::META_REFLECTION_ID, $reflection_id);
		self::purge_reflection_cache($reflection_id);
		return $reflection_id;
	}

	public static function sync_all_published(): int {
		$ids = get_posts([
			'post_type' => PKP_CPT::TYPE,
			'post_status' => 'publish',
			'fields' => 'ids',
			'posts_per_page' => -1,
			'no_found_rows' => true,
			'orderby' => 'date',
			'order' => 'ASC',
		]);
		$count = 0;
		foreach ($ids as $id) {
			$res = self::sync((int) $id);
			if (!is_wp_error($res) && $res > 0) {
				$count++;
			}
		}
		return $count;
	}

	/**
	 * Supprime toutes les pages Réflexions, les marqueurs et désactive la section.
	 *
	 * @return array{reflections:int,flags:int}
	 */
	public static function purge_all(): array {
		$reflections = get_posts([
			'post_type' => self::CPT,
			'post_status' => 'any',
			'fields' => 'ids',
			'posts_per_page' => -1,
			'no_found_rows' => true,
		]);
		$reflection_count = 0;
		foreach ($reflections as $id) {
			if (wp_delete_post((int) $id, true)) {
				$reflection_count++;
			}
		}
		$flags = 0;
		$punchline_ids = get_posts([
			'post_type' => PKP_CPT::TYPE,
			'post_status' => 'any',
			'fields' => 'ids',
			'posts_per_page' => -1,
			'no_found_rows' => true,
			'meta_query' => [
				'relation' => 'OR',
				['key' => self::META_SITE_PUBLISH, 'compare' => 'EXISTS'],
				['key' => self::META_REFLECTION_ID, 'compare' => 'EXISTS'],
			],
		]);
		foreach ($punchline_ids as $id) {
			delete_post_meta((int) $id, self::META_SITE_PUBLISH);
			delete_post_meta((int) $id, self::META_REFLECTION_ID);
			$flags++;
		}
		PKP_Store::update([self::OPTION_ENABLED => 0]);
		update_option(self::OPTION_FLUSH, 1, false);
		do_action('litespeed_purge_all');
		PKP_Store::log('Section Réflexions purgée : ' . $reflection_count . ' réflexion(s), ' . $flags . ' marqueur(s) supprimé(s).');
		return ['reflections' => $reflection_count, 'flags' => $flags];
	}

	public static function on_transition(string $new_status, string $old_status, $post): void {
		if (!$post || $post->post_type !== PKP_CPT::TYPE) {
			return;
		}
		if ($new_status === 'publish' || $old_status === 'publish') {
			self::sync((int) $post->ID);
		}
	}

	public static function on_post_updated(int $post_id, $post_after, $post_before): void {
		if (!$post_after || $post_after->post_type !== PKP_CPT::TYPE) {
			return;
		}
		if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
			return;
		}
		if ($post_after->post_status === 'publish' || ($post_before && $post_before->post_status === 'publish')) {
			self::sync($post_id);
		}
	}

	public static function on_meta_change($meta_id, $object_id, $meta_key, $meta_value): void {
		if ($meta_key !== self::META_SITE_PUBLISH || get_post_type($object_id) !== PKP_CPT::TYPE) {
			return;
		}
		self::sync((int) $object_id);
	}

	public static function on_meta_delete($meta_ids, $object_id, $meta_key, $meta_value): void {
		if ($meta_key !== self::META_SITE_PUBLISH || get_post_type($object_id) !== PKP_CPT::TYPE) {
			return;
		}
		self::sync((int) $object_id);
	}

	public static function on_delete_punchline(int $post_id): void {
		if (get_post_type($post_id) === PKP_CPT::TYPE) {
			self::delete_reflection_for_punchline($post_id);
		}
	}
}
