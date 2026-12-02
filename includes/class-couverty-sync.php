<?php
/**
 * Couverty data sync — Custom Post Types
 *
 * Syncs menu, drinks, and daily menu data from the Couverty API
 * into WordPress CPTs so the data is available natively in ALL
 * page builders and editors (Gutenberg, Bricks, Elementor, etc.).
 */

defined( 'ABSPATH' ) || exit;

class Couverty_Sync {

	const CRON_HOOK        = 'couverty_sync_event';
	const CRON_RESYNC_HOOK = 'couverty_force_sync_event';
	const CRON_INTERVAL    = 'couverty_30min';

	private static $hooks_registered = false;

	/**
	 * Constructor — hooks are registered only once, even if multiple instances are created.
	 */
	public function __construct() {
		if ( self::$hooks_registered ) {
			return;
		}
		self::$hooks_registered = true;

		add_action( 'init', array( $this, 'register_content_types' ) );
		add_action( self::CRON_HOOK, array( $this, 'sync' ) );
		add_action( self::CRON_RESYNC_HOOK, array( $this, 'force_sync' ) );
		add_filter( 'cron_schedules', array( $this, 'add_cron_schedule' ) );
		// Ceinture et bretelles pour les sites où une extension SEO a déjà listé ces types.
		add_filter( 'wp_sitemaps_post_types', array( $this, 'exclude_from_sitemap' ) );
		add_filter( 'wpseo_sitemap_exclude_post_type', array( $this, 'exclude_from_yoast_sitemap' ), 10, 2 );
		add_filter( 'rank_math/sitemap/excluded_post_types', array( $this, 'exclude_from_rank_math' ) );
	}

	// ─── Activation / Deactivation ──────────────────────────────────

	/**
	 * Plugin activation — register CPTs + schedule cron
	 *
	 * No flush_rewrite_rules() needed: every CPT and taxonomy here is
	 * registered with rewrite => false and has_archive => false.
	 */
	public static function activate() {
		$instance = new self();
		$instance->register_content_types();
		self::schedule_resync();
	}

	/**
	 * Plugin deactivation — unschedule cron
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::CRON_RESYNC_HOOK );
	}

	/**
	 * Make sure the recurring sync is scheduled, and queue a one-off full
	 * re-sync shortly after. Used on activation and after an update, so the
	 * API round-trip never happens inside a visitor's page load.
	 */
	public static function schedule_resync() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, self::CRON_INTERVAL, self::CRON_HOOK );
		}

		if ( ! wp_next_scheduled( self::CRON_RESYNC_HOOK ) ) {
			wp_schedule_single_event( time() + 30, self::CRON_RESYNC_HOOK );
		}
	}

	/**
	 * Cron callback for the one-off full re-sync.
	 */
	public function force_sync() {
		$this->sync( true );
	}

	/**
	 * Register 30-minute cron interval
	 *
	 * @param array $schedules Existing schedules.
	 * @return array
	 */
	public function add_cron_schedule( $schedules ) {
		$schedules[ self::CRON_INTERVAL ] = array(
			'interval' => 1800,
			'display'  => __( 'Every 30 minutes', 'couverty' ),
		);
		return $schedules;
	}

	// ─── Content types registration ─────────────────────────────────

	/**
	 * Register all CPTs, taxonomies, and meta fields
	 */
	public function register_content_types() {
		// CPTs.
		$this->register_cpt( 'couverty_plat', __( 'Plats', 'couverty' ), __( 'Plat', 'couverty' ), 'dashicons-food' );
		$this->register_cpt( 'couverty_boisson', __( 'Boissons', 'couverty' ), __( 'Boisson', 'couverty' ), 'dashicons-coffee' );
		$this->register_cpt( 'couverty_menu_jour', __( 'Menus du jour', 'couverty' ), __( 'Menu du jour', 'couverty' ), 'dashicons-calendar-alt' );
		$this->register_cpt( 'couverty_evenement', __( 'Événements', 'couverty' ), __( 'Événement', 'couverty' ), 'dashicons-calendar' );

		// Taxonomies.
		$this->register_tax( 'couverty_cat_plat', 'couverty_plat', __( 'Categories plats', 'couverty' ) );
		$this->register_tax( 'couverty_cat_boisson', 'couverty_boisson', __( 'Categories boissons', 'couverty' ) );

		// Meta fields.
		$this->register_meta();
	}

	/** Types de contenu du plugin. */
	const POST_TYPES = array( 'couverty_plat', 'couverty_boisson', 'couverty_menu_jour', 'couverty_evenement' );

	/**
	 * Retire les fiches synchronisées du sitemap natif de WordPress.
	 *
	 * @param array $post_types Types indexés par nom.
	 * @return array
	 */
	public function exclude_from_sitemap( $post_types ) {
		foreach ( self::POST_TYPES as $type ) {
			unset( $post_types[ $type ] );
		}
		return $post_types;
	}

	/**
	 * Idem pour le sitemap Yoast SEO.
	 *
	 * @param bool   $excluded  Exclusion déjà décidée.
	 * @param string $post_type Type.
	 * @return bool
	 */
	public function exclude_from_yoast_sitemap( $excluded, $post_type ) {
		return $excluded || in_array( $post_type, self::POST_TYPES, true );
	}

	/**
	 * Idem pour Rank Math.
	 *
	 * @param array $post_types Types exclus.
	 * @return array
	 */
	public function exclude_from_rank_math( $post_types ) {
		return array_values( array_unique( array_merge( (array) $post_types, self::POST_TYPES ) ) );
	}

	/**
	 * Register a single CPT
	 *
	 * @param string $slug  Post type slug.
	 * @param string $plural Plural label.
	 * @param string $singular Singular label.
	 * @param string $icon  Dashicon class.
	 */
	private function register_cpt( $slug, $plural, $singular, $icon ) {
		register_post_type( $slug, array(
			'labels'              => array(
				'name'          => $plural,
				'singular_name' => $singular,
			),
			// Miroirs de données pour les constructeurs de pages et la REST API :
			// « public » les rend visibles à Bricks, Elementor ou Divi, mais aucune
			// fiche n'a d'URL propre ni de place dans les sitemaps, la vraie page
			// est celle qui porte le bloc.
			'public'              => true,
			'publicly_queryable'  => false,
			'query_var'           => false,
			'show_ui'             => false,
			'show_in_nav_menus'   => false,
			'show_in_rest'        => true,
			'supports'            => array( 'title', 'editor', 'custom-fields' ),
			'has_archive'         => false,
			'rewrite'             => false,
			'exclude_from_search' => true,
			'capability_type'     => 'post',
			'map_meta_cap'        => true,
			'capabilities'        => array(
				'create_posts' => 'do_not_allow',
			),
		) );
	}

	/**
	 * Register a taxonomy
	 *
	 * @param string $slug      Taxonomy slug.
	 * @param string $post_type Associated post type.
	 * @param string $label     Display label.
	 */
	private function register_tax( $slug, $post_type, $label ) {
		register_taxonomy( $slug, $post_type, array(
			'labels'            => array(
				'name'          => $label,
				'singular_name' => $label,
			),
			'hierarchical'      => true,
			'public'            => true,
			'show_ui'           => false,
			'show_in_rest'      => true,
			'show_admin_column' => false,
			'rewrite'           => false,
		) );
	}

	/**
	 * Register all meta fields with REST API visibility
	 */
	private function register_meta() {
		$fields = array(
			'couverty_plat' => array(
				'couverty_prix'        => array( 'type' => 'string',  'default' => '', 'label' => __( 'Prix', 'couverty' ), 'description' => __( 'Formatted price, e.g. 18.- / 28.-', 'couverty' ) ),
				'couverty_prix_libelles' => array( 'type' => 'string', 'default' => '', 'label' => __( 'Libellés des prix', 'couverty' ), 'description' => __( 'Noms des colonnes de prix, par exemple Verre / Bouteille', 'couverty' ) ),
				'couverty_image_url'   => array( 'type' => 'string',  'default' => '', 'label' => __( 'Image URL', 'couverty' ) ),
				'couverty_vegetarien'  => array( 'type' => 'boolean', 'default' => false, 'label' => __( 'Végétarien', 'couverty' ) ),
				'couverty_vegan'       => array( 'type' => 'boolean', 'default' => false, 'label' => __( 'Végan', 'couverty' ) ),
				'couverty_sans_gluten' => array( 'type' => 'boolean', 'default' => false, 'label' => __( 'Sans gluten', 'couverty' ) ),
				'couverty_allergenes'  => array( 'type' => 'string',  'default' => '', 'label' => __( 'Allergènes', 'couverty' ) ),
				'couverty_external_id' => array( 'type' => 'string',  'default' => '' ),
				'couverty_ordre'       => array( 'type' => 'integer', 'default' => 0 ),
			),
			'couverty_boisson' => array(
				'couverty_prix'        => array( 'type' => 'string',  'default' => '', 'label' => __( 'Prix', 'couverty' ), 'description' => __( 'Formatted price, e.g. 5.-', 'couverty' ) ),
				'couverty_prix_libelles' => array( 'type' => 'string', 'default' => '', 'label' => __( 'Libellés des prix', 'couverty' ), 'description' => __( 'Noms des colonnes de prix, par exemple Verre / Bouteille', 'couverty' ) ),
				'couverty_volume'      => array( 'type' => 'string',  'default' => '', 'label' => __( 'Volume', 'couverty' ) ),
				'couverty_region'      => array( 'type' => 'string',  'default' => '', 'label' => __( 'Région', 'couverty' ) ),
				'couverty_annee'       => array( 'type' => 'integer', 'default' => 0, 'label' => __( 'Année', 'couverty' ) ),
				'couverty_external_id' => array( 'type' => 'string',  'default' => '' ),
				'couverty_ordre'       => array( 'type' => 'integer', 'default' => 0 ),
			),
			'couverty_menu_jour' => array(
				'couverty_jour'        => array( 'type' => 'integer', 'default' => 0 ),
				'couverty_jour_label'  => array( 'type' => 'string',  'default' => '', 'label' => __( 'Jour', 'couverty' ) ),
				'couverty_entree'      => array( 'type' => 'string',  'default' => '', 'label' => __( 'Entrée', 'couverty' ) ),
				'couverty_plat'        => array( 'type' => 'string',  'default' => '', 'label' => __( 'Plat', 'couverty' ) ),
				'couverty_dessert'     => array( 'type' => 'string',  'default' => '', 'label' => __( 'Dessert', 'couverty' ) ),
				'couverty_entree_html' => array( 'type' => 'string',  'default' => '', 'label' => __( 'Entrée (HTML)', 'couverty' ), 'description' => __( 'Alternatives séparées par un « ou » en italique : pour un élément texte qui accepte le HTML', 'couverty' ) ),
				'couverty_plat_html'   => array( 'type' => 'string',  'default' => '', 'label' => __( 'Plat (HTML)', 'couverty' ), 'description' => __( 'Idem, pour le plat', 'couverty' ) ),
				'couverty_dessert_html' => array( 'type' => 'string', 'default' => '', 'label' => __( 'Dessert (HTML)', 'couverty' ), 'description' => __( 'Idem, pour le dessert', 'couverty' ) ),
				'couverty_prix'        => array( 'type' => 'string',  'default' => '', 'label' => __( 'Prix', 'couverty' ), 'description' => __( 'Formatted price, e.g. 18.-', 'couverty' ) ),
				'couverty_external_id' => array( 'type' => 'string',  'default' => '' ),
			),
			'couverty_evenement' => array(
				'couverty_date_debut'  => array( 'type' => 'string', 'default' => '', 'label' => __( 'Date de début', 'couverty' ), 'description' => __( 'ISO 8601 datetime', 'couverty' ) ),
				'couverty_date_fin'    => array( 'type' => 'string', 'default' => '', 'label' => __( 'Date de fin', 'couverty' ), 'description' => __( 'ISO 8601 datetime (optional)', 'couverty' ) ),
				'couverty_image_url'   => array( 'type' => 'string', 'default' => '', 'label' => __( 'Image URL', 'couverty' ) ),
				'couverty_url'         => array( 'type' => 'string', 'default' => '', 'label' => __( 'Lien vers l\'événement', 'couverty' ), 'description' => __( 'URL of the public event detail page', 'couverty' ) ),
				'couverty_external_id' => array( 'type' => 'string', 'default' => '' ),
			),
		);

		foreach ( $fields as $post_type => $metas ) {
			foreach ( $metas as $key => $config ) {
				$args = array(
					'type'         => $config['type'],
					'single'       => true,
					'default'      => $config['default'],
					'show_in_rest' => true,
				);
				if ( 'string' === $config['type'] ) {
					// Les champs HTML ne gardent que la balise du « ou » ; sanitize_text_field la retirerait.
					if ( '_html' === substr( $key, -5 ) ) {
						$args['sanitize_callback'] = array( __CLASS__, 'sanitize_alternatives_html' );
					} elseif ( '_url' === substr( $key, -4 ) ) {
						$args['sanitize_callback'] = 'esc_url_raw';
					} else {
						$args['sanitize_callback'] = 'sanitize_text_field';
					}
				}
				if ( ! empty( $config['label'] ) ) {
					$args['label'] = $config['label'];
				}
				if ( ! empty( $config['description'] ) ) {
					$args['description'] = $config['description'];
				}
				register_post_meta( $post_type, $key, $args );
			}
		}
	}

	// ─── Sync ───────────────────────────────────────────────────────

	/**
	 * Sync all data from the Couverty API
	 *
	 * @return array { success: bool, error?: string, counts?: array }
	 */
	public function sync( $force = false ) {
		$settings = Couverty::get_settings();

		if ( empty( $settings['api_key'] ) ) {
			$error = __( 'Aucune clé API renseignée.', 'couverty' );
			$this->save_sync_status( false, $error );
			return array( 'success' => false, 'error' => $error );
		}

		$api = Couverty::get_instance()->get_api();

		// Lue à chaque passage : la fiche du restaurant porte le slug, dont les
		// événements ont besoin, et `menuUpdatedAt`, qui dit si la carte a changé.
		$restaurant = $api->get_restaurant_info( true );
		if ( is_array( $restaurant ) ) {
			update_option( 'couverty_restaurant_data', $restaurant, true );
		}

		$slug           = ! empty( $restaurant['slug'] ) ? $restaurant['slug'] : $settings['slug'];
		$remote_updated = isset( $restaurant['menuUpdatedAt'] ) ? $restaurant['menuUpdatedAt'] : null;

		if ( ! $force && $remote_updated && get_option( 'couverty_menu_updated_at', '' ) === $remote_updated ) {
			// La carte n'a pas bougé. Les événements n'ont pas de marqueur de
			// changement : ils sont relus à chaque passage, sinon un événement
			// créé ou passé attendrait la prochaine modification de la carte.
			$this->sync_evenements( $api, $slug );

			$this->save_sync_status( true, __( 'Aucun changement détecté, synchronisation ignorée.', 'couverty' ) );
			update_option( 'couverty_last_sync', current_time( 'mysql', true ), false );
			return array( 'success' => true, 'skipped' => true );
		}

		// Demandée à l'API sans passer par le cache, qui n'est remplacé qu'en cas de
		// réponse valide : une panne laisse aux pages la dernière carte connue.
		$menu = $api->get_menu( 'all', true );

		// `plats` et `boissons` sont toujours là dans une vraie réponse : sans eux
		// (réponse d'un proxy, par exemple), rien n'est lu ni nettoyé.
		if ( ! is_array( $menu ) || ! isset( $menu['plats'], $menu['boissons'] ) ) {
			$error = $api->get_last_error_message();
			if ( ! $error ) {
				$error = __( 'L\'API n\'a renvoyé aucune donnée : les données existantes sont conservées.', 'couverty' );
			}

			$this->save_sync_status( false, $error );
			return array( 'success' => false, 'error' => $error );
		}

		$counts = array(
			'plats'    => $this->sync_plats( $menu['plats'] ),
			'boissons' => $this->sync_boissons( $menu['boissons'] ),
		);

		// Une réponse valide sans `menuSemaine` veut dire « aucun menu du jour » :
		// les fiches restantes doivent partir, pas rester affichées.
		$counts['menus'] = $this->sync_menu_du_jour( isset( $menu['menuSemaine'] ) ? $menu['menuSemaine'] : array() );

		$counts['evenements'] = $this->sync_evenements( $api, $slug );

		if ( $remote_updated ) {
			update_option( 'couverty_menu_updated_at', $remote_updated, false );
		}

		// En GMT, comme save_sync_status() : l'écran d'admin le compare à time().
		update_option( 'couverty_last_sync', current_time( 'mysql', true ), false );
		$this->save_sync_status( true, '', $counts );

		// Sans `menuUpdatedAt` (carte jamais modifiée), chaque passage planifié arrive
		// ici : rien n'a pu changer, le cache de page reste en place.
		if ( $force || $remote_updated ) {
			$this->purge_page_caches();
		}

		/**
		 * Fires after Couverty data was copied into WordPress.
		 *
		 * @param array $counts Synced items: plats, boissons, menus, evenements.
		 */
		do_action( 'couverty_synced', $counts );

		return array( 'success' => true, 'counts' => $counts );
	}

	/**
	 * Vide le cache de page des extensions courantes après une synchronisation.
	 *
	 * Sans cela, une page mise en cache garde l'ancienne carte jusqu'à son
	 * expiration. Chaque appel est l'API publique de l'extension et ne fait rien
	 * quand elle est absente. À désactiver avec
	 * `add_filter( 'couverty_purge_page_cache', '__return_false' )`.
	 */
	private function purge_page_caches() {
		if ( ! apply_filters( 'couverty_purge_page_cache', true ) ) {
			return;
		}

		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain(); // WP Rocket.
		}
		if ( function_exists( 'w3tc_flush_posts' ) ) {
			w3tc_flush_posts(); // W3 Total Cache.
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache(); // WP Super Cache.
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache(); // SiteGround Optimizer.
		}

		do_action( 'litespeed_purge_all' ); // LiteSpeed Cache.
	}

	/**
	 * Save sync status for admin display
	 *
	 * @param bool   $success Whether sync succeeded.
	 * @param string $error   Error message if failed.
	 * @param array  $counts  Synced item counts.
	 */
	private function save_sync_status( $success, $error = '', $counts = array() ) {
		// Timestamps are stored in GMT so they can be compared with time() directly.
		update_option( 'couverty_sync_status', array(
			'success' => $success,
			'error'   => $error,
			'counts'  => $counts,
			'time'    => current_time( 'mysql', true ),
		), false );
	}

	/**
	 * Sync plats into couverty_plat CPT
	 *
	 * @param array $data Plats data with 'categories' key.
	 * @return int Number of synced items.
	 */
	private function sync_plats( $data ) {
		if ( ! isset( $data['categories'] ) || ! is_array( $data['categories'] ) ) {
			return 0;
		}

		$synced_ids = array();
		$term_ids   = array();

		foreach ( $data['categories'] as $category ) {
			$term_id    = $this->get_or_create_term( $category, 'couverty_cat_plat' );
			$term_ids[] = $term_id;
			$cat_plats  = isset( $category['plats'] ) && is_array( $category['plats'] ) ? $category['plats'] : array();

			foreach ( $cat_plats as $plat ) {
				$prix = couverty_item_prices( $plat, $category );

				$post_id = $this->upsert(
					'couverty_plat',
					isset( $plat['id'] ) ? $plat['id'] : '',
					array(
						'post_title'   => isset( $plat['nom'] ) ? $plat['nom'] : '',
						'post_content' => isset( $plat['description'] ) ? $plat['description'] : '',
						'post_status'  => 'publish',
						'menu_order'   => isset( $plat['ordre'] ) ? (int) $plat['ordre'] : 0,
					),
					array(
						'couverty_prix'       => $prix,
						'couverty_prix_libelles' => couverty_price_labels( $category ),
						'couverty_image_url'  => isset( $plat['imageUrl'] ) ? $plat['imageUrl'] : '',
						'couverty_vegetarien'     => ! empty( $plat['vegetarien'] ) ? '1' : '0',
						'couverty_vegan'          => ! empty( $plat['vegan'] ) ? '1' : '0',
						'couverty_sans_gluten'    => ! empty( $plat['sansGluten'] ) ? '1' : '0',
						'couverty_allergenes'     => isset( $plat['allergenes'] ) && is_array( $plat['allergenes'] )
							? implode( ', ', $plat['allergenes'] ) : '',
						'couverty_ordre'          => isset( $plat['ordre'] ) ? (int) $plat['ordre'] : 0,
					)
				);

				if ( $post_id && $term_id ) {
					wp_set_object_terms( $post_id, array( (int) $term_id ), 'couverty_cat_plat' );
				}

				if ( $post_id ) {
					$synced_ids[] = $post_id;
				}
			}
		}

		// La liste vient d'une réponse valide : vide, elle veut dire que la carte a
		// été vidée dans Couverty. Une panne n'arrive jamais jusqu'ici (voir sync()).
		$this->cleanup( 'couverty_plat', $synced_ids );
		$this->cleanup_terms( 'couverty_cat_plat', $term_ids );

		return count( $synced_ids );
	}

	/**
	 * Sync boissons into couverty_boisson CPT
	 *
	 * @param array $data Boissons data with 'categories' key.
	 * @return int Number of synced items.
	 */
	private function sync_boissons( $data ) {
		if ( ! isset( $data['categories'] ) || ! is_array( $data['categories'] ) ) {
			return 0;
		}

		$synced_ids = array();
		$term_ids   = array();

		foreach ( $data['categories'] as $category ) {
			$term_id      = $this->get_or_create_term( $category, 'couverty_cat_boisson' );
			$term_ids[]   = $term_id;
			$cat_boissons = isset( $category['boissons'] ) && is_array( $category['boissons'] ) ? $category['boissons'] : array();

			foreach ( $cat_boissons as $boisson ) {
				$prix = couverty_item_prices( $boisson, $category );

				$post_id = $this->upsert(
					'couverty_boisson',
					isset( $boisson['id'] ) ? $boisson['id'] : '',
					array(
						'post_title'   => isset( $boisson['nom'] ) ? $boisson['nom'] : '',
						'post_content' => isset( $boisson['description'] ) ? $boisson['description'] : '',
						'post_status'  => 'publish',
						'menu_order'   => isset( $boisson['ordre'] ) ? (int) $boisson['ordre'] : 0,
					),
					array(
						'couverty_prix'   => $prix,
						'couverty_prix_libelles' => couverty_price_labels( $category ),
						'couverty_volume' => isset( $boisson['volume'] ) ? $boisson['volume'] : '',
						'couverty_region'         => isset( $boisson['region'] ) ? $boisson['region'] : '',
						'couverty_annee'          => isset( $boisson['annee'] ) ? (int) $boisson['annee'] : 0,
						'couverty_ordre'          => isset( $boisson['ordre'] ) ? (int) $boisson['ordre'] : 0,
					)
				);

				if ( $post_id && $term_id ) {
					wp_set_object_terms( $post_id, array( (int) $term_id ), 'couverty_cat_boisson' );
				}

				if ( $post_id ) {
					$synced_ids[] = $post_id;
				}
			}
		}

		$this->cleanup( 'couverty_boisson', $synced_ids );
		$this->cleanup_terms( 'couverty_cat_boisson', $term_ids );

		return count( $synced_ids );
	}

	/**
	 * Sync menu du jour into couverty_menu_jour CPT
	 *
	 * @param array $data Menu semaine data with 'menus' key.
	 * @return int Number of synced items.
	 */
	private function sync_menu_du_jour( $data ) {
		$menus      = isset( $data['menus'] ) && is_array( $data['menus'] ) ? $data['menus'] : array();
		$synced_ids = array();
		$day_names  = couverty_day_labels();

		// L'API n'envoie que les menus du mode en cours : celui de la semaine
		// (jour 0) ou ceux des jours.
		foreach ( $menus as $menu ) {
			$jour       = isset( $menu['jour'] ) ? (int) $menu['jour'] : 0;
			$jour_label = isset( $day_names[ $jour ] ) ? $day_names[ $jour ] : (string) $jour;
			$prix       = couverty_format_price( isset( $menu['prix'] ) ? $menu['prix'] : 0 );

			$post_id = $this->upsert(
				'couverty_menu_jour',
				isset( $menu['id'] ) ? $menu['id'] : '',
				array(
					'post_title'   => $jour_label,
					'post_content' => isset( $menu['plat'] ) ? $menu['plat'] : '',
					'post_status'  => 'publish',
					'menu_order'   => $jour,
				),
				array(
					'couverty_jour'       => $jour,
					'couverty_jour_label' => $jour_label,
					'couverty_entree'     => isset( $menu['entree'] ) ? $menu['entree'] : '',
					'couverty_plat'       => isset( $menu['plat'] ) ? $menu['plat'] : '',
					'couverty_dessert'    => isset( $menu['dessert'] ) ? $menu['dessert'] : '',
					// Mêmes services, le « ou » entre alternatives porté par une balise que
					// le CSS du plugin met en italique : pour les constructeurs de pages.
					'couverty_entree_html'  => $this->alternatives_html( $menu, 'entrees', 'entree' ),
					'couverty_plat_html'    => $this->alternatives_html( $menu, 'plats', 'plat' ),
					'couverty_dessert_html' => $this->alternatives_html( $menu, 'desserts', 'dessert' ),
					'couverty_prix'       => $prix,
				)
			);

			if ( $post_id ) {
				$synced_ids[] = $post_id;
			}
		}

		$this->cleanup( 'couverty_menu_jour', $synced_ids );

		return count( $synced_ids );
	}

	/**
	 * Ne laisse passer que l'emphase du « ou » dans un champ HTML.
	 *
	 * @param string $value Valeur enregistrée.
	 * @return string
	 */
	public static function sanitize_alternatives_html( $value ) {
		return wp_kses( (string) $value, array( 'em' => array( 'class' => array() ) ) );
	}

	/**
	 * Alternatives d'un service en HTML : « A <em>ou</em> B », chaque texte échappé.
	 *
	 * @param array  $menu     Menu du jour de l'API.
	 * @param string $plural   Clé tableau (plats).
	 * @param string $singular Clé chaîne de compatibilité (plat).
	 * @return string
	 */
	private function alternatives_html( $menu, $plural, $singular ) {
		if ( isset( $menu[ $plural ] ) && is_array( $menu[ $plural ] ) ) {
			$values = $menu[ $plural ];
		} else {
			$values = isset( $menu[ $singular ] ) ? array( $menu[ $singular ] ) : array();
		}
		$values = array_filter( array_map( 'trim', array_map( 'strval', $values ) ) );
		if ( ! $values ) {
			return '';
		}
		$or = '<em class="couverty-menu-jour__or-inline">' . esc_html__( 'ou', 'couverty' ) . '</em>';
		return implode( ' ' . $or . ' ', array_map( 'esc_html', $values ) );
	}

	/**
	 * Sync upcoming events into couverty_evenement CPT
	 *
	 * @param Couverty_API $api  API client.
	 * @param string       $slug Tenant slug.
	 * @return int Number of synced items.
	 */
	private function sync_evenements( $api, $slug ) {
		if ( ! $slug ) {
			return 0;
		}

		$response = $api->get_events( $slug );

		if ( ! is_array( $response ) || ! isset( $response['events'] ) || ! is_array( $response['events'] ) ) {
			return 0;
		}

		$synced_ids = array();

		foreach ( $response['events'] as $event ) {
			$event_id = isset( $event['id'] ) ? $event['id'] : '';

			$post_id = $this->upsert(
				'couverty_evenement',
				$event_id,
				array(
					'post_title'   => isset( $event['titre'] ) ? $event['titre'] : '',
					'post_content' => isset( $event['description'] ) ? $event['description'] : '',
					'post_status'  => 'publish',
				),
				array(
					'couverty_date_debut' => isset( $event['dateDebut'] ) ? $event['dateDebut'] : '',
					'couverty_date_fin'   => isset( $event['dateFin'] ) ? $event['dateFin'] : '',
					'couverty_image_url'  => isset( $event['imageUrl'] ) ? $event['imageUrl'] : '',
					'couverty_url'        => $api->build_event_url( $slug, $event_id ),
				)
			);

			if ( $post_id ) {
				$synced_ids[] = $post_id;
			}
		}

		$this->cleanup( 'couverty_evenement', $synced_ids );

		return count( $synced_ids );
	}

	// ─── Helpers ────────────────────────────────────────────────────

	/**
	 * Insert or update a post by external ID
	 *
	 * @param string $post_type   Post type.
	 * @param string $external_id Couverty ID.
	 * @param array  $args        wp_insert_post args.
	 * @param array  $meta        Meta key/value pairs.
	 * @return int Post ID or 0 on failure.
	 */
	private function upsert( $post_type, $external_id, $args, $meta = array() ) {
		$external_id = (string) $external_id;

		// Sans identifiant, la recherche ci-dessous trouverait n'importe quelle fiche.
		if ( '' === $external_id ) {
			return 0;
		}

		// Texte brut, toujours : WordPress ne filtre le HTML à l'enregistrement que
		// pour les comptes sans « unfiltered_html », et the_content exécute les shortcodes.
		$args['post_type']    = $post_type;
		$args['post_title']   = sanitize_text_field( $args['post_title'] );
		$args['post_content'] = strip_shortcodes( sanitize_textarea_field( $args['post_content'] ) );

		$existing = get_posts( array(
			'post_type'      => $post_type,
			'meta_key'       => 'couverty_external_id',
			'meta_value'     => $external_id,
			'posts_per_page' => 1,
			'post_status'    => 'any',
		) );

		if ( ! $existing ) {
			$post_id = wp_insert_post( wp_slash( $args ) );
		} else {
			$post_id = $existing[0]->ID;

			// Une fiche inchangée n'est pas réécrite : la synchro passe toutes les
			// 30 minutes, et chaque écriture réveille les extensions accrochées à save_post.
			// Décodée avant comparaison : WordPress peut avoir stocké « & » en « &amp; ».
			foreach ( array( 'post_title', 'post_content', 'post_status', 'menu_order' ) as $field ) {
				if ( isset( $args[ $field ] ) && wp_specialchars_decode( (string) $existing[0]->$field ) !== (string) $args[ $field ] ) {
					$args['ID'] = $post_id;
					wp_update_post( wp_slash( $args ) );
					break;
				}
			}
		}

		if ( is_wp_error( $post_id ) || ! $post_id ) {
			return 0;
		}

		$meta['couverty_external_id'] = $external_id;

		foreach ( $meta as $key => $value ) {
			update_post_meta( $post_id, $key, wp_slash( $value ) );
		}

		return $post_id;
	}

	/**
	 * Delete posts that were not part of the latest sync
	 *
	 * @param string $post_type Post type.
	 * @param array  $keep_ids  Post IDs to keep.
	 */
	private function cleanup( $post_type, $keep_ids ) {
		$all = get_posts( array(
			'post_type'      => $post_type,
			'posts_per_page' => -1,
			'post_status'    => 'any',
			'fields'         => 'ids',
		) );

		foreach ( $all as $post_id ) {
			if ( ! in_array( $post_id, $keep_ids, true ) ) {
				wp_delete_post( $post_id, true );
			}
		}
	}

	/**
	 * Get or create a taxonomy term from a category array
	 *
	 * Le terme est retrouvé par l'identifiant Couverty de la catégorie, pas par son
	 * nom : deux sous-catégories « Rouges » rangées sous deux catégories différentes
	 * gardent chacune la leur, et une catégorie renommée garde ses fiches.
	 *
	 * @param array  $category Category data with 'id', 'nom' and optional 'description'.
	 * @param string $taxonomy Taxonomy slug.
	 * @return int Term ID or 0.
	 */
	private function get_or_create_term( $category, $taxonomy ) {
		$name        = isset( $category['nom'] ) ? sanitize_text_field( (string) $category['nom'] ) : '';
		$external_id = isset( $category['id'] ) ? (string) $category['id'] : '';

		if ( '' === $name || '' === $external_id ) {
			return 0;
		}

		$description = isset( $category['description'] ) ? sanitize_textarea_field( (string) $category['description'] ) : '';

		$known = get_terms( array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'number'     => 1,
			'meta_key'   => 'couverty_external_id',
			'meta_value' => $external_id,
		) );

		if ( is_array( $known ) && $known ) {
			$term = $known[0];

			// Décodés avant comparaison : WordPress stocke « & » en « &amp; ».
			if ( wp_specialchars_decode( $term->name ) !== $name || wp_specialchars_decode( $term->description ) !== $description ) {
				wp_update_term( $term->term_id, $taxonomy, wp_slash( array( 'name' => $name, 'description' => $description ) ) );
			}

			return (int) $term->term_id;
		}

		$args = array( 'description' => $description );

		// Un terme créé avant la 1.13.2 n'a pas d'identifiant : la première catégorie
		// de ce nom le reprend. S'il appartient déjà à une autre catégorie, celle-ci
		// reçoit le sien, avec un slug distinct sans lequel WordPress le refuserait.
		$existing = term_exists( $name, $taxonomy );
		$term_id  = is_array( $existing ) ? (int) $existing['term_id'] : (int) $existing;

		if ( $term_id && '' !== (string) get_term_meta( $term_id, 'couverty_external_id', true ) ) {
			$term_id      = 0;
			$args['slug'] = sanitize_title( $name . '-' . $external_id );
		}

		if ( ! $term_id ) {
			$created = wp_insert_term( wp_slash( $name ), $taxonomy, wp_slash( $args ) );

			if ( is_wp_error( $created ) ) {
				return 0;
			}

			$term_id = (int) $created['term_id'];
		}

		update_term_meta( $term_id, 'couverty_external_id', $external_id );

		return $term_id;
	}

	/**
	 * Delete the categories that were not part of the latest sync
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @param array  $keep_ids Term IDs to keep.
	 */
	private function cleanup_terms( $taxonomy, $keep_ids ) {
		$all = get_terms( array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'fields'     => 'ids',
		) );

		foreach ( array_diff( $all, $keep_ids ) as $term_id ) {
			wp_delete_term( (int) $term_id, $taxonomy );
		}
	}

	/**
	 * Delete all synced CPT data (for uninstall)
	 */
	public static function delete_all_data() {
		// À la désinstallation le plugin n'est pas chargé : sans ses taxonomies,
		// get_terms() renvoie une erreur et les catégories resteraient en base.
		$sync = new self();
		$sync->register_content_types();

		foreach ( self::POST_TYPES as $type ) {
			$sync->cleanup( $type, array() );
		}

		foreach ( array( 'couverty_cat_plat', 'couverty_cat_boisson' ) as $taxonomy ) {
			$sync->cleanup_terms( $taxonomy, array() );
			// Cache de hiérarchie que WordPress réécrit pendant la suppression des termes.
			delete_option( $taxonomy . '_children' );
		}

		delete_option( 'couverty_restaurant_data' );
		delete_option( 'couverty_last_sync' );
	}
}
