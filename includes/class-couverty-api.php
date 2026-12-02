<?php
/**
 * Couverty API client
 */

defined( 'ABSPATH' ) || exit;

class Couverty_API {
	/**
	 * How long a failed request is remembered before we retry the API.
	 *
	 * Without this, a Couverty outage means every page view fires a fresh
	 * blocking HTTP request.
	 */
	const FAILURE_TTL = 60;

	/**
	 * How long the last good answer is kept, to be served while the API is down.
	 *
	 * Never 0: a transient without expiry is autoloaded on every request.
	 */
	const STALE_TTL = WEEK_IN_SECONDS;

	/**
	 * Seconds a visitor's page view may wait on the API, and what a sync may.
	 */
	const TIMEOUT_PAGE = 8;
	const TIMEOUT_SYNC = 15;

	/**
	 * API key
	 *
	 * @var string
	 */
	private $api_key = '';

	/**
	 * Base URL
	 *
	 * @var string
	 */
	private $base_url = 'https://couverty.ch';

	/**
	 * Cache duration in seconds
	 *
	 * @var int
	 */
	private $cache_duration = 600;

	/**
	 * Last error encountered, for admin diagnostics.
	 *
	 * @var WP_Error|null
	 */
	private $last_error = null;

	/**
	 * Constructor
	 *
	 * @param array $settings Settings array
	 */
	public function __construct( $settings = array() ) {
		$this->api_key        = isset( $settings['api_key'] ) ? $settings['api_key'] : '';
		$this->base_url       = isset( $settings['base_url'] ) ? $settings['base_url'] : 'https://couverty.ch';
		$this->cache_duration = isset( $settings['cache_duration'] ) ? (int) $settings['cache_duration'] : 600;

		if ( $this->cache_duration <= 0 ) {
			$this->cache_duration = 600;
		}
	}

	/**
	 * Make API request
	 *
	 * @param string $endpoint API endpoint
	 * @param array  $params   Query parameters
	 * @param int    $timeout  Seconds to wait for the answer
	 *
	 * @return array|WP_Error Decoded payload, or WP_Error describing what went wrong.
	 */
	private function request( $endpoint, $params, $timeout ) {
		if ( empty( $this->api_key ) ) {
			return new WP_Error(
				'couverty_no_api_key',
				__( 'Aucune clé API renseignée.', 'couverty' )
			);
		}

		$url = rtrim( $this->base_url, '/' ) . $endpoint;

		if ( ! empty( $params ) ) {
			$url = add_query_arg( $params, $url );
		}

		$response = wp_remote_get( $url, array(
			'timeout'    => $timeout,
			'user-agent' => 'Couverty-WP/' . COUVERTY_VERSION . '; ' . home_url( '/' ),
			'headers'    => array(
				'X-API-Key' => $this->api_key,
				'Accept'    => 'application/json',
			),
		) );

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'couverty_transport_error',
				sprintf(
					/* translators: %s: underlying transport error message */
					__( 'Impossible de joindre Couverty : %s', 'couverty' ),
					$response->get_error_message()
				)
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = wp_remote_retrieve_body( $response );
		$data   = json_decode( $body, true );

		if ( 200 !== $status ) {
			return $this->http_error( $status, $data );
		}

		// Unwrap API response envelope: { success: true, data: {...} }.
		if ( is_array( $data ) && isset( $data['data'] ) ) {
			return $data['data'];
		}

		if ( ! is_array( $data ) ) {
			return new WP_Error(
				'couverty_invalid_response',
				__( 'Réponse inattendue de l\'API Couverty.', 'couverty' )
			);
		}

		return $data;
	}

	/**
	 * Turn an HTTP status into an actionable error message.
	 *
	 * @param int        $status HTTP status code.
	 * @param array|null $data   Decoded response body, if any.
	 *
	 * @return WP_Error
	 */
	private function http_error( $status, $data ) {
		$remote_message = is_array( $data ) && ! empty( $data['error'] ) ? (string) $data['error'] : '';

		switch ( $status ) {
			case 401:
				$code    = 'couverty_unauthorized';
				$message = __( 'Clé API invalide, expirée ou révoquée. Générez-en une nouvelle depuis votre tableau de bord Couverty.', 'couverty' );
				break;

			case 403:
				$code    = 'couverty_forbidden';
				$message = __( 'Cette clé API n\'a pas les permissions nécessaires (menu:read et restaurant:read).', 'couverty' );
				break;

			case 429:
				$code    = 'couverty_rate_limited';
				$message = __( 'Quota de requêtes dépassé. Augmentez la durée du cache ou attendez la prochaine heure.', 'couverty' );
				break;

			case 404:
				$code    = 'couverty_not_found';
				$message = __( 'Ressource introuvable côté Couverty. Vérifiez que votre établissement est bien actif.', 'couverty' );
				break;

			default:
				$code    = 'couverty_server_error';
				$message = sprintf(
					/* translators: %d: HTTP status code */
					__( 'L\'API Couverty a répondu avec une erreur (HTTP %d).', 'couverty' ),
					$status
				);
		}

		if ( $remote_message ) {
			$message .= ' ' . $remote_message;
		}

		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * Get menu
	 *
	 * Always the full payload (`plats`, `boissons`, `menuSemaine`): one request
	 * and one cache entry serve every block of a page, and a sync refreshes all
	 * of them at once.
	 *
	 * @param string $type  Ignored. Kept so that a `get_menu( 'plats' )` written
	 *                      against an earlier version is not read as `$force`.
	 * @param bool   $force Ask the API now, ignoring the cache (sync).
	 *
	 * @return array|null
	 */
	public function get_menu( $type = 'all', $force = false ) {
		return $this->get_cached( 'couverty_menu_all', '/api/public/v1/menu', array( 'type' => 'all' ), $force );
	}

	/**
	 * Get restaurant info
	 *
	 * @param bool $force Ask the API now, ignoring the cache (sync).
	 *
	 * @return array|null
	 */
	public function get_restaurant_info( $force = false ) {
		return $this->get_cached( 'couverty_restaurant', '/api/public/v1/restaurant', array(), $force );
	}

	/**
	 * Get upcoming events for a tenant
	 *
	 * Not cached: only the sync reads them, and it wants the current list.
	 *
	 * @param string $slug Tenant slug.
	 * @return array|null Array of events or null on error. Response shape: { events: [...] }.
	 */
	public function get_events( $slug ) {
		if ( empty( $slug ) ) {
			return null;
		}

		$data = $this->request( '/api/public/' . rawurlencode( $slug ) . '/events', array(), self::TIMEOUT_SYNC );

		$this->last_error = is_wp_error( $data ) ? $data : null;

		return is_wp_error( $data ) ? null : $data;
	}

	/**
	 * Build the public URL for an event detail page.
	 *
	 * @param string $slug     Tenant slug.
	 * @param string $event_id Event ID.
	 * @return string
	 */
	public function build_event_url( $slug, $event_id ) {
		return rtrim( $this->base_url, '/' ) . '/' . rawurlencode( $slug ) . '/evenements/' . rawurlencode( $event_id );
	}

	/**
	 * The last error encountered by this client, if any.
	 *
	 * @return WP_Error|null
	 */
	public function get_last_error() {
		return $this->last_error;
	}

	/**
	 * Human-readable message for the last error, or an empty string.
	 *
	 * @return string
	 */
	public function get_last_error_message() {
		return is_wp_error( $this->last_error ) ? $this->last_error->get_error_message() : '';
	}

	/**
	 * Test connection to API
	 *
	 * @return array { success: bool, error?: string, code?: string, data?: array }
	 */
	public function test_connection() {
		// Bypass both the positive and the negative cache for an explicit test.
		$this->forget_failure( 'couverty_restaurant' );
		$data = $this->request( '/api/public/v1/restaurant', array(), self::TIMEOUT_SYNC );

		if ( is_wp_error( $data ) ) {
			$this->last_error = $data;
			return array(
				'success' => false,
				'code'    => $data->get_error_code(),
				'error'   => $data->get_error_message(),
			);
		}

		$this->last_error = null;

		return array(
			'success' => true,
			'data'    => $data,
		);
	}

	/**
	 * Every cache key this plugin writes, so we can clear them without
	 * touching the options table directly (works with Redis/Memcached).
	 *
	 * @return string[]
	 */
	private function cache_keys() {
		return array( 'couverty_menu_all', 'couverty_restaurant' );
	}

	/**
	 * Clear all plugin caches
	 */
	public function clear_cache() {
		foreach ( $this->cache_keys() as $key ) {
			delete_transient( $key );
			$this->forget_failure( $key );
		}

		// Sweep leftovers from older versions or removed slugs. Skipped when an
		// external object cache is active, since transients aren't in the DB then.
		if ( ! wp_using_ext_object_cache() ) {
			global $wpdb;

			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
					$wpdb->esc_like( '_transient_couverty_' ) . '%',
					$wpdb->esc_like( '_transient_timeout_couverty_' ) . '%'
				)
			);
		}
	}

	/**
	 * Cache key holding the "this call recently failed" marker.
	 *
	 * @param string $key Base cache key.
	 * @return string
	 */
	private function failure_key( $key ) {
		return $key . '_err';
	}

	/**
	 * Drop the failure marker for a key.
	 *
	 * @param string $key Base cache key.
	 */
	private function forget_failure( $key ) {
		delete_transient( $this->failure_key( $key ) );
	}

	/**
	 * Answer of an API endpoint, from the cache while it is fresh
	 *
	 * An entry stays fresh for the cache duration set in the plugin, then is kept
	 * as a fallback: when the API fails, the page shows the last good answer
	 * instead of an empty block.
	 *
	 * @param string $key      Cache key
	 * @param string $endpoint API endpoint
	 * @param array  $params   Query parameters
	 * @param bool   $force    Ask the API now; a failure then returns null, so a
	 *                         sync never mistakes old data for a fresh answer.
	 *
	 * @return array|null
	 */
	private function get_cached( $key, $endpoint, $params, $force ) {
		$stale = null;

		if ( ! $force ) {
			$entry = get_transient( $key );

			if ( is_array( $entry ) && isset( $entry['couverty_cached_at'], $entry['data'] ) ) {
				$stale = $entry['data'];

				if ( time() - (int) $entry['couverty_cached_at'] < $this->cache_duration ) {
					return $stale;
				}
			}

			// Back off instead of replaying a timeout on every page view.
			$recent_failure = get_transient( $this->failure_key( $key ) );
			if ( false !== $recent_failure ) {
				$this->last_error = new WP_Error( $recent_failure['code'], $recent_failure['message'] );
				return $stale;
			}
		}

		$value = $this->request( $endpoint, $params, $force ? self::TIMEOUT_SYNC : self::TIMEOUT_PAGE );

		if ( is_wp_error( $value ) ) {
			$this->last_error = $value;
			set_transient(
				$this->failure_key( $key ),
				array(
					'code'    => $value->get_error_code(),
					'message' => $value->get_error_message(),
				),
				self::FAILURE_TTL
			);
			return $stale;
		}

		$this->last_error = null;

		// A page view only gets here when no failure is on record.
		if ( $force ) {
			$this->forget_failure( $key );
		}

		set_transient(
			$key,
			array(
				'couverty_cached_at' => time(),
				'data'               => $value,
			),
			self::STALE_TTL
		);

		return $value;
	}
}
