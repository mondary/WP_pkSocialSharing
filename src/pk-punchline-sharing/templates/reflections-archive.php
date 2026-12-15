<?php
/**
 * Archive publique « Réflexions ».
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
				<div class="content-wrap pkp-reflections">
					<header class="pkp-reflections-header">
						<p class="pkp-reflections-kicker">Carnet</p>
						<h1>Réflexions</h1>
						<p class="pkp-reflections-lede">Notes et analyses sur l’IA, le logiciel, le SaaS et ce qui change vraiment.</p>
					</header>

					<?php if (have_posts()) : ?>
						<div class="pkp-reflections-grid">
							<?php
							while (have_posts()) :
								the_post();
								?>
								<article <?php post_class('pkp-reflection-card'); ?>>
									<a class="pkp-reflection-card-link" href="<?php the_permalink(); ?>">
										<?php if (has_post_thumbnail()) : ?>
											<div class="pkp-reflection-card-thumb">
												<?php the_post_thumbnail('medium_large', ['loading' => 'lazy']); ?>
											</div>
										<?php endif; ?>
										<div class="pkp-reflection-card-body">
											<time class="pkp-reflection-card-date" datetime="<?php echo esc_attr(get_the_date('c')); ?>"><?php echo esc_html(get_the_date('j F Y')); ?></time>
											<h2><?php the_title(); ?></h2>
											<p><?php echo esc_html(get_the_excerpt()); ?></p>
											<span class="pkp-reflection-more">Lire la réflexion →</span>
										</div>
									</a>
								</article>
							<?php endwhile; ?>
						</div>

						<?php
						the_posts_pagination([
							'mid_size' => 1,
							'prev_text' => '← Précédentes',
							'next_text' => 'Suivantes →',
						]);
						?>
					<?php else : ?>
						<p class="pkp-reflections-empty">Aucune réflexion publiée pour le moment.</p>
					<?php endif; ?>
				</div>
			</div>
		</div>
	</div>
</main>
<?php
get_footer();
