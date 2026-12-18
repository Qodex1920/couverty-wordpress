<?php
/**
 * Couverty public helper functions
 *
 * Use these functions in theme templates, page builders (Bricks, Elementor),
 * or any custom PHP code to retrieve Couverty data.
 *
 * All functions use the WordPress Transients API for caching.
 *
 * Example usage in a Bricks Code element:
 *
 *   $menu = couverty_get_menu();
 *   if ( $menu ) {
 *       foreach ( $menu['categories'] as $category ) {
 *           echo '<h2>' . esc_html( $category['nom'] ) . '</h2>';
 *           foreach ( $category['plats'] as $plat ) {
 *               echo '<p>' . esc_html( $plat['nom'] ) . ' — CHF ' . esc_html( $plat['prix'] ) . '</p>';
 *           }
 *       }
 *   }
 */

defined( 'ABSPATH' ) || exit;

/**
 * Public URL of a restaurant page on Couverty (`/reserver`, `/evenements/<id>`).
 * Restaurant pages live on resto.couverty.ch, apart from Couverty's own site
 * (couverty.ch/<slug> redirects there). A custom base URL (`COUVERTY_BASE_URL`,
 * local development) keeps them on that host.
 *
 * @param string $base_url Couverty base URL from the settings.
 * @param string $slug     Restaurant slug.
 * @param string $path     Path under the restaurant, with its leading slash.
 * @return string
 */
function couverty_page_url( $base_url, $slug, $path = '' ) {
	$base = untrailingslashit( $base_url );
	if ( 'https://couverty.ch' === $base ) {
		$base = 'https://resto.couverty.ch';
	}
	return $base . '/' . rawurlencode( $slug ) . $path;
}

/**
 * Price of a dish, a drink or a menu, written the way Couverty writes it on
 * every surface: "25.-" for a round amount, "4.50" otherwise, never a currency
 * (a menu is in one currency: repeating it on each line says nothing).
 *
 * @param float|int|string|null $amount Amount.
 * @return string Empty when the amount is missing or not above zero.
 */
function couverty_format_price( $amount ) {
	$amount = (float) $amount;

	if ( $amount <= 0 ) {
		return '';
	}

	return floor( $amount ) === $amount
		? number_format( $amount, 0, '.', '' ) . '.-'
		: number_format( $amount, 2, '.', '' );
}

/**
 * Name of a menu du jour's day, by its number: 1 (Monday) to 7 (Sunday), and
 * 0 for the single menu served all week.
 *
 * @return string[]
 */
function couverty_day_labels() {
	return array(
		0 => __( 'Cette semaine', 'couverty' ),
		1 => __( 'Lundi', 'couverty' ),
		2 => __( 'Mardi', 'couverty' ),
		3 => __( 'Mercredi', 'couverty' ),
		4 => __( 'Jeudi', 'couverty' ),
		5 => __( 'Vendredi', 'couverty' ),
		6 => __( 'Samedi', 'couverty' ),
		7 => __( 'Dimanche', 'couverty' ),
	);
}

/**
 * Labels of a category's price columns, e.g. "Verre / Bouteille".
 *
 * @param array $category Category from the API (nombrePrix, prixLabels).
 * @return string Empty when the category has a single price or no label.
 */
function couverty_price_labels( $category ) {
	$count  = isset( $category['nombrePrix'] ) ? (int) $category['nombrePrix'] : 1;
	$labels = isset( $category['prixLabels'] ) && is_array( $category['prixLabels'] ) ? $category['prixLabels'] : array();

	if ( $count < 2 || ! array_filter( $labels ) ) {
		return '';
	}

	$columns = array();
	for ( $i = 0; $i < min( $count, 3 ); $i++ ) {
		$columns[] = isset( $labels[ $i ] ) ? trim( (string) $labels[ $i ] ) : '';
	}

	return implode( ' / ', $columns );
}

/**
 * Prices of a dish or a drink, as shown on its line.
 *
 * Under labelled columns, every column is written, an empty one as a dash, so
 * that each amount stays under its label: a wine sold by the bottle only reads
 * "– / 42.-" under "Verre / Bouteille", not a bare "42.-". Same rule as
 * Couverty's own pages: the category's columns at least, one more when an old
 * price is still set beyond them.
 *
 * @param array $item     Dish or drink from the API (prix, prix2, prix3, prixAffichage).
 * @param array $category Its category (nombrePrix, prixLabels), when the prices sit under its labels.
 * @return string Empty when no price is set.
 */
function couverty_item_prices( $item, $category = array() ) {
	if ( '' === couverty_price_labels( $category ) ) {
		return ! empty( $item['prixAffichage'] )
			? (string) $item['prixAffichage']
			: couverty_format_price( isset( $item['prix'] ) ? $item['prix'] : 0 );
	}

	$prices = array();
	foreach ( array( 'prix', 'prix2', 'prix3' ) as $key ) {
		$prices[] = couverty_format_price( isset( $item[ $key ] ) ? $item[ $key ] : 0 );
	}

	$filled = array_keys( array_filter( $prices, 'strlen' ) );
	if ( ! $filled ) {
		return '';
	}

	$columns = array_slice( $prices, 0, max( (int) $category['nombrePrix'], end( $filled ) + 1 ) );

	foreach ( $columns as $i => $price ) {
		if ( '' === $price ) {
			$columns[ $i ] = '–';
		}
	}

	return implode( ' / ', $columns );
}

/**
 * Get menu (plats) data from Couverty API
 *
 * Returns an array with:
 *   - categories: array of categories, each containing:
 *       - nom: string
 *       - description: string|null
 *       - nombrePrix: int (1-3)
 *       - prixLabels: string[]|null
 *       - plats: array of plats, each containing:
 *           - nom: string
 *           - prix: float
 *           - prix2: float|null
 *           - prix3: float|null
 *           - description: string|null
 *           - imageUrl: string|null
 *           - vegetarien: bool
 *           - vegan: bool
 *           - sansGluten: bool
 *           - allergenes: string[]
 *
 * @return array|null Menu data or null on failure
 */
function couverty_get_menu() {
	$api = Couverty::get_instance()->get_api();

	if ( ! $api ) {
		return null;
	}

	$response = $api->get_menu();

	if ( ! $response || ! isset( $response['plats'] ) ) {
		return null;
	}

	return $response['plats'];
}

/**
 * Get boissons (drinks) data from Couverty API
 *
 * Returns an array with:
 *   - categories: array of categories, each containing:
 *       - nom: string
 *       - nombrePrix: int (1-3)
 *       - prixLabels: string[]|null
 *       - boissons: array of drinks, each containing:
 *           - nom: string
 *           - prix: float
 *           - prix2: float|null
 *           - prix3: float|null
 *           - description: string|null
 *           - volume: string|null
 *           - region: string|null
 *           - annee: int|null
 *
 * @return array|null Boissons data or null on failure
 */
function couverty_get_boissons() {
	$api = Couverty::get_instance()->get_api();

	if ( ! $api ) {
		return null;
	}

	$response = $api->get_menu();

	if ( ! $response || ! isset( $response['boissons'] ) ) {
		return null;
	}

	return $response['boissons'];
}

/**
 * Get menu du jour (daily/weekly menu) data from Couverty API
 *
 * Returns an array with:
 *   - config: array containing:
 *       - menuUniqueSemaine: bool
 *       - serviceSoirActif: bool
 *       - titre: string|null
 *   - menus: active menus only, each containing:
 *       - jour: int (0=week, 1=Monday, ..., 7=Sunday)
 *       - ordre: int (display order within the day)
 *       - service: 'MIDI'|'SOIR'
 *       - entrees, plats, desserts: string[] (alternatives, plats never empty)
 *       - entree, plat, dessert: the same, joined with " ou " (compat)
 *       - prix: float
 *
 * @return array|null Menu du jour data or null on failure
 */
function couverty_get_menu_du_jour() {
	$api = Couverty::get_instance()->get_api();

	if ( ! $api ) {
		return null;
	}

	$response = $api->get_menu();

	if ( ! $response || ! isset( $response['menuSemaine'] ) ) {
		return null;
	}

	return $response['menuSemaine'];
}

/**
 * Get restaurant information from Couverty API
 *
 * Returns an array with:
 *   - name: string
 *   - slug: string
 *   - contact: array (email, telephone, address)
 *   - hours: array (midi, soir)
 *   - social: array (website, facebook, instagram, ...)
 *   - branding: array (primaryColor, secondaryColor, logoUrl, coverImageUrl)
 *
 * @return array|null Restaurant data or null on failure
 */
function couverty_get_restaurant() {
	$api = Couverty::get_instance()->get_api();

	if ( ! $api ) {
		return null;
	}

	return $api->get_restaurant_info();
}
