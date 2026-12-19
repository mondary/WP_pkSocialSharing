<?php
/**
 * Page publique d'une réflexion.
 *
 * @package PK_Punchline_Sharing
 */

if (!defined('ABSPATH')) {
	exit;
}

get_header();
?>
<main id="inner-wrap" class="wrap kt-clear" role="main">
	<div id="primary" class="content-area">
		<div class="content-container site-container">
			<div id="main" class="site-main">
				<div class="content-wrap pkp-reflections pkp-reflections--single">
					<?php
					while (have_posts()) :
						the_post();
						$reflection_id = get_the_ID();
						$en = (string) get_post_meta($reflection_id, PKP_Reflections::META_EN, true);
						$li_url = (string) get_post_meta($reflection_id, PKP_Reflections::META_LI_URL, true);
						$x_url = (string) get_post_meta($reflection_id, PKP_Reflections::META_X_URL, true);
						$archive_url = get_post_type_archive_link(PKP_Reflections::CPT);
						?>
						<article <?php post_class('pkp-reflection-single'); ?>>
							<header class="pkp-reflection-single-header">
								<?php if ($archive_url) : ?>
									<a class="pkp-reflection-back" href="<?php echo esc_url($archive_url); ?>">← Toutes les réflexions</a>
								<?php endif; ?>
								<time class="pkp-reflection-single-date" datetime="<?php echo esc_attr(get_the_date('c')); ?>"><?php echo esc_html(get_the_date('j F Y')); ?></time>
								<h1><?php the_title(); ?></h1>
							</header>

							<?php if (has_post_thumbnail()) : ?>
								<figure class="pkp-reflection-hero">
									<?php the_post_thumbnail('large'); ?>
								</figure>
							<?php endif; ?>

							<div class="pkp-reflection-content">
								<?php the_content(); ?>
							</div>

							<?php if ($en !== '') : ?>
								<details class="pkp-reflection-en">
									<summary>Read in English</summary>
									<div class="pkp-reflection-content">
										<?php echo wp_kses_post(wpautop(esc_html($en))); ?>
									</div>
								</details>
							<?php endif; ?>

							<?php if ($li_url !== '' || $x_url !== '') : ?>
								<footer class="pkp-reflection-links">
									<span>Discuter de cette réflexion :</span>
									<?php if ($li_url !== '') : ?>
										<a href="<?php echo esc_url($li_url); ?>" target="_blank" rel="noopener noreferrer">LinkedIn ↗</a>
									<?php endif; ?>
									<?php if ($x_url !== '') : ?>
										<a href="<?php echo esc_url($x_url); ?>" target="_blank" rel="noopener noreferrer">X ↗</a>
									<?php endif; ?>
								</footer>
							<?php endif; ?>
						</article>
					<?php endwhile; ?>
				</div>
			</div>
		</div>
	</div>
</main>
<?php
get_footer();
