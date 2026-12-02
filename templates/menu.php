<?php
defined( 'ABSPATH' ) || exit;

/**
 * Menu template (plats)
 *
 * @var array $data Contains 'categories' key with plats data
 * @var array $atts Shortcode attributes (layout, show_prices, show_images, show_allergens)
 */

$layout = isset( $atts['layout'] ) ? sanitize_text_field( $atts['layout'] ) : 'list';
$show_prices = isset( $atts['show_prices'] ) ? filter_var( $atts['show_prices'], FILTER_VALIDATE_BOOLEAN ) : true;
$show_images = isset( $atts['show_images'] ) ? filter_var( $atts['show_images'], FILTER_VALIDATE_BOOLEAN ) : true;
$show_allergens = isset( $atts['show_allergens'] ) ? filter_var( $atts['show_allergens'], FILTER_VALIDATE_BOOLEAN ) : true;

$categories = isset( $data['categories'] ) ? $data['categories'] : [];
$has_images = false;

// La page porte déjà un h1. Sans titre de carte, les catégories deviennent le
// premier niveau du contenu : les laisser en h3 ferait sauter le h2 et casserait
// le plan de la page pour un lecteur d'écran.
$category_level = ! empty( $data['menuTitre'] ) ? 3 : 2;

// Check if any plat has images
if ( $show_images ) {
	foreach ( $categories as $category ) {
		foreach ( $category['plats'] ?? [] as $plat ) {
			if ( isset( $plat['imageUrl'] ) && $plat['imageUrl'] ) {
				$has_images = true;
				break 2;
			}
		}
	}
}

// Only ship the lightbox script when there is actually something to open.
if ( $has_images && 'list' === $layout ) {
	wp_enqueue_script( 'couverty-lightbox' );
}
?>

<div class="couverty-menu couverty-menu--<?php echo esc_attr( $layout ); ?>">
	<?php if ( ! empty( $data['menuTitre'] ) || ! empty( $data['menuDescription'] ) ) : ?>
		<div class="couverty-menu__header">
			<?php if ( ! empty( $data['menuTitre'] ) ) : ?>
				<h2 class="couverty-menu__title"><?php echo esc_html( $data['menuTitre'] ); ?></h2>
			<?php endif; ?>
			<?php if ( ! empty( $data['menuDescription'] ) ) : ?>
				<p class="couverty-menu__description"><?php echo esc_html( $data['menuDescription'] ); ?></p>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<?php foreach ( $categories as $category ) : ?>
		<div class="couverty-category">
			<?php if ( isset( $category['nom'] ) ) : ?>
				<?php
				printf(
					'<h%1$d class="couverty-category__title">%2$s</h%1$d>',
					(int) $category_level,
					esc_html( $category['nom'] )
				);
				?>
			<?php endif; ?>

			<?php if ( isset( $category['description'] ) && $category['description'] ) : ?>
				<p class="couverty-category__description"><?php echo esc_html( $category['description'] ); ?></p>
			<?php endif; ?>

			<?php $price_labels = $show_prices ? couverty_price_labels( $category ) : ''; ?>
			<?php if ( '' !== $price_labels ) : ?>
				<p class="couverty-category__price-labels"><?php echo esc_html( $price_labels ); ?></p>
			<?php endif; ?>

			<div class="couverty-category__items">
				<?php foreach ( $category['plats'] ?? [] as $plat ) : ?>
					<div class="couverty-plat">
						<?php if ( 'grid' === $layout && $show_images && isset( $plat['imageUrl'] ) && $plat['imageUrl'] ) : ?>
							<img
								class="couverty-plat__image"
								src="<?php echo esc_url( $plat['imageUrl'] ); ?>"
								alt="<?php echo esc_attr( $plat['nom'] ?? '' ); ?>"
								loading="lazy"
							>
						<?php endif; ?>

						<div class="couverty-plat__header">
							<div class="couverty-plat__name-wrapper">
								<span class="couverty-plat__name"><?php echo esc_html( $plat['nom'] ?? '' ); ?></span>
								<?php if ( 'list' === $layout && $show_images && isset( $plat['imageUrl'] ) && $plat['imageUrl'] ) : ?>
									<button class="couverty-plat__image-btn" data-src="<?php echo esc_url( $plat['imageUrl'] ); ?>" data-alt="<?php echo esc_attr( $plat['nom'] ?? '' ); ?>" aria-label="<?php esc_attr_e( 'Voir la photo du plat', 'couverty' ); ?>">
										<svg class="couverty-plat__image-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
											<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
											<circle cx="12" cy="12" r="3"></circle>
										</svg>
									</button>
								<?php endif; ?>
							</div>
							<?php $prices = $show_prices ? couverty_item_prices( $plat, $category ) : ''; ?>
							<?php if ( '' !== $prices ) : ?>
								<span class="couverty-plat__price"><?php echo esc_html( $prices ); ?></span>
							<?php endif; ?>
						</div>

						<?php if ( isset( $plat['description'] ) && $plat['description'] ) : ?>
							<p class="couverty-plat__description"><?php echo esc_html( $plat['description'] ); ?></p>
						<?php endif; ?>

						<div class="couverty-plat__tags">
							<?php if ( ! empty( $plat['vegetarien'] ) ) : ?>
								<span class="couverty-tag couverty-tag--vege"><?php esc_html_e( 'Végétarien', 'couverty' ); ?></span>
							<?php endif; ?>
							<?php if ( ! empty( $plat['vegan'] ) ) : ?>
								<span class="couverty-tag couverty-tag--vegan"><?php esc_html_e( 'Vegan', 'couverty' ); ?></span>
							<?php endif; ?>
							<?php if ( ! empty( $plat['sansGluten'] ) ) : ?>
								<span class="couverty-tag couverty-tag--sg"><?php esc_html_e( 'Sans gluten', 'couverty' ); ?></span>
							<?php endif; ?>
						</div>

						<?php if ( $show_allergens && ! empty( $plat['allergenes'] ) && is_array( $plat['allergenes'] ) ) : ?>
							<p class="couverty-plat__allergens">
								<?php
								printf(
									/* translators: %s: comma-separated allergen list */
									esc_html__( 'Allergènes : %s', 'couverty' ),
									esc_html( implode( ', ', $plat['allergenes'] ) )
								);
								?>
							</p>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
	<?php endforeach; ?>

	<?php if ( ! empty( $data['menuNotes'] ) ) : ?>
		<div class="couverty-menu__notes">
			<?php echo nl2br( esc_html( $data['menuNotes'] ) ); ?>
		</div>
	<?php endif; ?>
</div>
