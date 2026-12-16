<?php
/**
 * Client Google Agenda minimal — sans Composer.
 *
 * Authentification par compte de service (JWT RS256 signé avec openssl) :
 *   1. Créer un projet Google Cloud + activer « Google Calendar API ».
 *   2. Créer un compte de service, générer une clé JSON.
 *   3. Dans Google Agenda (compte de la cliente) : Paramètres de l'agenda >
 *      Partager avec des personnes > ajouter l'e-mail du compte de service
 *      avec le droit « Apporter des modifications aux événements ».
 *
 * Aucun consentement OAuth ni jeton de rafraîchissement à gérer côté cliente.
 *
 * @package alx_booking
 */

defined( 'ABSPATH' ) || exit;

final class ALXB_Google {

	const SCOPE = 'https://www.googleapis.com/auth/calendar';

	/**
	 * Bases d'URL — surchargeables (tests avec un faux serveur Google).
	 */
	private static function api_base(): string {
		return defined( 'ALX_BOOKING_GOOGLE_API' ) ? rtrim( ALX_BOOKING_GOOGLE_API, '/' ) : 'https://www.googleapis.com/calendar/v3';
	}

	private static function token_uri( array $creds ): string {
		if ( defined( 'ALX_BOOKING_GOOGLE_TOKEN_URI' ) ) {
			return ALX_BOOKING_GOOGLE_TOKEN_URI;
		}
		return $creds['token_uri'] ?? 'https://oauth2.googleapis.com/token';
	}

	/**
	 * Clé de compte de service présente et, si un calendrier est donné, agenda Google renseigné.
	 */
	public static function is_configured( ?array $cal = null ): bool {
		return null !== ALXB_Settings::credentials() && ( null === $cal || '' !== trim( (string) $cal['calendar_id'] ) );
	}

	public static function service_email(): string {
		return (string) ( ALXB_Settings::credentials()['client_email'] ?? '' );
	}

	private static function b64url( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/**
	 * Jeton d'accès (mis en cache ~55 min).
	 *
	 * @return string|WP_Error
	 */
	public static function token() {
		$cached = get_transient( 'alxb_google_token' );
		if ( $cached ) {
			return $cached;
		}

		$creds = ALXB_Settings::credentials();
		if ( ! $creds ) {
			return new WP_Error( 'alxb_google_creds', 'Identifiants Google absents ou invalides.' );
		}

		$now    = time();
		$header = self::b64url( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) );
		$claims = self::b64url( wp_json_encode( array(
			'iss'   => $creds['client_email'],
			'scope' => self::SCOPE,
			'aud'   => self::token_uri( $creds ),
			'iat'   => $now,
			'exp'   => $now + 3600,
		) ) );

		$key = openssl_pkey_get_private( $creds['private_key'] );
		if ( ! $key || ! openssl_sign( "$header.$claims", $signature, $key, OPENSSL_ALGO_SHA256 ) ) {
			return new WP_Error( 'alxb_google_sign', 'Clé privée du compte de service illisible.' );
		}
		$jwt = "$header.$claims." . self::b64url( $signature );

		$response = wp_remote_post( self::token_uri( $creds ), array(
			'timeout' => 15,
			'body'    => array(
				'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
				'assertion'  => $jwt,
			),
		) );
		$data = self::decode( $response );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['access_token'] ) ) {
			return new WP_Error( 'alxb_google_token', 'Google n\'a pas délivré de jeton d\'accès.' );
		}

		set_transient( 'alxb_google_token', $data['access_token'], max( 60, (int) ( $data['expires_in'] ?? 3600 ) - 300 ) );
		return $data['access_token'];
	}

	/**
	 * Appel authentifié à l'API Calendar.
	 *
	 * @return array|WP_Error
	 */
	private static function request( string $method, string $path, ?array $body = null ) {
		$token = self::token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$response = wp_remote_request( self::api_base() . $path, $args );

		// Jeton révoqué / expiré côté Google : on purge le cache pour le prochain appel.
		if ( 401 === wp_remote_retrieve_response_code( $response ) ) {
			delete_transient( 'alxb_google_token' );
		}
		return self::decode( $response );
	}

	/**
	 * @param array|WP_Error $response
	 * @return array|WP_Error
	 */
	private static function decode( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code >= 400 ) {
			$message = $data['error']['message'] ?? ( $data['error_description'] ?? ( is_string( $data['error'] ?? null ) ? $data['error'] : 'Erreur inconnue' ) );
			return new WP_Error( 'alxb_google_http', sprintf( 'Google Agenda (%d) : %s', $code, $message ) );
		}
		return is_array( $data ) ? $data : array();
	}

	private static function calendar_path( string $calendar ): string {
		return '/calendars/' . rawurlencode( trim( $calendar ) );
	}

	/**
	 * Périodes occupées entre deux instants.
	 *
	 * @return array<array{0:int,1:int}>|WP_Error  Intervalles [début, fin] en timestamps.
	 */
	public static function busy( string $calendar, int $from, int $to ) {
		$calendar = trim( $calendar );
		$data     = self::request( 'POST', '/freeBusy', array(
			'timeMin' => gmdate( 'c', $from ),
			'timeMax' => gmdate( 'c', $to ),
			'items'   => array( array( 'id' => $calendar ) ),
		) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		// Google renvoie l'identifiant normalisé (minuscules) : « Charlene@Gmail.com » saisi
		// dans les réglages ne correspondrait pas. Un seul agenda demandé → une seule réponse.
		$calendars = (array) ( $data['calendars'] ?? array() );
		$cal       = $calendars[ $calendar ] ?? $calendars[ strtolower( $calendar ) ] ?? ( 1 === count( $calendars ) ? reset( $calendars ) : null );
		if ( ! $cal ) {
			return new WP_Error( 'alxb_google_cal', 'Agenda introuvable : vérifiez l\'identifiant et le partage avec le compte de service.' );
		}
		if ( ! empty( $cal['errors'] ) ) {
			$reason = (string) ( $cal['errors'][0]['reason'] ?? 'inconnu' );
			if ( 'notFound' === $reason ) {
				// Cas le plus fréquent à l'installation : on donne les deux adresses à comparer.
				return new WP_Error( 'alxb_google_cal', sprintf(
					'Google ne trouve pas l\'agenda « %s » pour le compte de service %s (notFound). Vérifiez : 1) que l\'agenda est bien partagé avec exactement cette adresse de compte de service ; 2) que l\'identifiant saisi est bien celui de cet agenda (adresse Gmail de sa propriétaire pour l\'agenda principal) ; 3) si l\'adresse n\'est pas un Gmail (Google Workspace), que l\'administrateur autorise le partage hors de l\'organisation. Un partage récent peut mettre quelques minutes à être pris en compte.',
					$calendar,
					self::service_email()
				) );
			}
			return new WP_Error( 'alxb_google_cal', 'Accès refusé à l\'agenda (' . $reason . ') : vérifiez le partage avec le compte de service.' );
		}
		$out = array();
		foreach ( $cal['busy'] ?? array() as $slot ) {
			$out[] = array( strtotime( $slot['start'] ), strtotime( $slot['end'] ) );
		}
		return $out;
	}

	/**
	 * @return string|WP_Error ID de l'événement créé.
	 */
	public static function create_event( string $calendar, array $event ) {
		$data = self::request( 'POST', self::calendar_path( $calendar ) . '/events', $event );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return (string) ( $data['id'] ?? '' );
	}

	/**
	 * @return array|WP_Error
	 */
	public static function update_event( string $calendar, string $event_id, array $fields ) {
		return self::request( 'PATCH', self::calendar_path( $calendar ) . '/events/' . rawurlencode( $event_id ), $fields );
	}

	/**
	 * @return true|WP_Error
	 */
	public static function delete_event( string $calendar, string $event_id ) {
		$data = self::request( 'DELETE', self::calendar_path( $calendar ) . '/events/' . rawurlencode( $event_id ) );
		// Déjà supprimé à la main dans l'agenda : pas une erreur pour nous.
		if ( is_wp_error( $data ) && ! preg_match( '/\((404|410)\)/', $data->get_error_message() ) ) {
			return $data;
		}
		return true;
	}

	/**
	 * Diagnostic de connexion pour la page de réglages.
	 *
	 * @return true|WP_Error
	 */
	public static function test( string $calendar ) {
		delete_transient( 'alxb_google_token' );
		if ( null === ALXB_Settings::credentials() || '' === trim( $calendar ) ) {
			return new WP_Error( 'alxb_google_conf', 'Renseignez la clé du compte de service et l\'identifiant de l\'agenda.' );
		}
		$busy = self::busy( $calendar, time(), time() + DAY_IN_SECONDS );
		return is_wp_error( $busy ) ? $busy : true;
	}
}
