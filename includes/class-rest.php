<?php
/**
 * API REST publique du calendrier.
 *
 *   GET  /wp-json/alx-booking/v1/slots?calendar=1&type=diagnostic&lieu=domicile&month=2026-11
 *   POST /wp-json/alx-booking/v1/book
 *
 * Protection anti-abus (sans nonce, pour rester compatible avec le cache de page) :
 * champ piège, temps minimal de remplissage, limite par IP, verrou anti double-réservation.
 *
 * @package alx_booking
 */

defined( 'ABSPATH' ) || exit;

final class ALXB_Rest {

	const NS = 'alx-booking/v1';

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes(): void {
		register_rest_route( self::NS, '/slots', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => array( __CLASS__, 'slots' ),
			'args'                => array(
				// Absent (page en cache générée par la 0.1) : calendrier par défaut.
				'calendar' => array( 'default' => 0, 'sanitize_callback' => 'absint' ),
				'type'  => array( 'required' => true, 'sanitize_callback' => 'sanitize_key' ),
				'lieu'  => array( 'required' => true, 'sanitize_callback' => 'sanitize_key' ),
				'month' => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
			),
		) );

		register_rest_route( self::NS, '/book', array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => array( __CLASS__, 'book' ),
		) );
	}

	public static function slots( WP_REST_Request $req ) {
		$days = ALXB_Availability::month( (int) $req['calendar'] ?: ALXB_Settings::default_id(), $req['type'], $req['lieu'], $req['month'] );
		if ( is_wp_error( $days ) ) {
			if ( 'alxb_params' !== $days->get_error_code() ) {
				// Agenda injoignable : on n'expose pas le détail technique au visiteur.
				error_log( '[alx-booking] ' . $days->get_error_message() ); // phpcs:ignore
				return new WP_Error( 'alxb_unavailable', 'Le calendrier est momentanément indisponible.', array( 'status' => 503 ) );
			}
			return $days;
		}
		$response = rest_ensure_response( array( 'month' => $req['month'], 'days' => (object) $days ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	public static function book( WP_REST_Request $req ) {
		$p = $req->get_json_params() ?: $req->get_body_params();

		$p = is_array( $p ) ? $p : array();

		// Champ piège rempli, ou formulaire soumis en moins de 4 s (ou sans le chronomètre
		// qu'envoie toujours view.js) : robot. Réponse neutre.
		if ( ! empty( $p['website'] ) || ! isset( $p['elapsed'] ) || (int) $p['elapsed'] < 4000 ) {
			return rest_ensure_response( array( 'ok' => true ) );
		}

		$ip_key = 'alxb_rl_' . md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
		$hits   = (int) get_transient( $ip_key );
		if ( $hits >= 5 ) {
			return new WP_Error( 'alxb_rate', 'Trop de demandes. Merci de réessayer dans une heure ou de nous appeler.', array( 'status' => 429 ) );
		}

		$data = array(
			'calendar' => absint( $p['calendar'] ?? 0 ) ?: ALXB_Settings::default_id(),
			'type'    => sanitize_key( $p['type'] ?? '' ),
			'lieu'    => sanitize_key( $p['lieu'] ?? '' ),
			'date'    => sanitize_text_field( $p['date'] ?? '' ),
			'time'    => sanitize_text_field( $p['time'] ?? '' ),
			'name'    => sanitize_text_field( $p['name'] ?? '' ),
			'email'   => sanitize_email( $p['email'] ?? '' ),
			'phone'   => sanitize_text_field( $p['phone'] ?? '' ),
			'address' => sanitize_text_field( $p['address'] ?? '' ),
			'message' => sanitize_textarea_field( $p['message'] ?? '' ),
		);

		$errors = array();
		if ( mb_strlen( $data['name'] ) < 2 ) {
			$errors['name'] = 'Indiquez votre prénom et votre nom.';
		}
		if ( ! is_email( $data['email'] ) ) {
			$errors['email'] = 'Adresse e-mail invalide.';
		}
		if ( strlen( preg_replace( '/\D/', '', $data['phone'] ) ) < 9 ) {
			$errors['phone'] = 'Numéro de téléphone invalide.';
		}
		if ( 'domicile' === $data['lieu'] && mb_strlen( $data['address'] ) < 5 ) {
			$errors['address'] = 'Indiquez l\'adresse du rendez-vous.';
		}
		if ( empty( $p['consent'] ) ) {
			$errors['consent'] = 'Merci d\'accepter l\'utilisation de vos informations.';
		}
		$start = self::parse_slot( $data['date'], $data['time'] );
		if ( null === $start ) {
			$errors['slot'] = 'Choisissez une date et un horaire.';
		}
		if ( $errors ) {
			return new WP_Error( 'alxb_invalid', 'Certains champs sont à corriger.', array( 'status' => 422, 'fields' => $errors ) );
		}

		// Verrou : deux visiteurs ne peuvent pas valider le même jour au même instant.
		$lock = 'alxb_lock_' . $data['date'];
		if ( ! self::acquire( $lock ) ) {
			return new WP_Error( 'alxb_busy', 'Une autre réservation est en cours. Merci de réessayer dans quelques secondes.', array( 'status' => 409 ) );
		}
		try {
			$free = ALXB_Availability::is_free( $data['calendar'], $data['type'], $data['lieu'], $start );
			if ( is_wp_error( $free ) ) {
				return $free;
			}
			$id = ALXB_Bookings::create( array_merge( $data, array( 'start' => $start ) ) );
		} finally {
			delete_option( $lock );
		}

		if ( is_wp_error( $id ) ) {
			error_log( '[alx-booking] ' . $id->get_error_message() ); // phpcs:ignore
			return new WP_Error( 'alxb_save', 'La demande n\'a pas pu être enregistrée. Merci de réessayer ou de nous contacter par téléphone.', array( 'status' => 500 ) );
		}

		set_transient( $ip_key, $hits + 1, HOUR_IN_SECONDS );
		$booking = ALXB_Bookings::get( $id );
		ALXB_Mailer::new_request( $booking );
		do_action( 'alxb_booking_created', $booking );

		return rest_ensure_response( array(
			'ok'    => true,
			'recap' => wp_strip_all_tags( str_replace( '<br>', ' · ', ALXB_Mailer::summary( $booking ) ) ),
		) );
	}

	/**
	 * « AAAA-MM-JJ » + « HH:MM » → timestamp, ou null si la date n'existe pas
	 * (31 février, 25:99… : DateTimeImmutable lèverait une exception ou décalerait la date).
	 */
	private static function parse_slot( string $date, string $time ): ?int {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $d ) || ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $time ) ) {
			return null;
		}
		if ( ! checkdate( (int) $d[2], (int) $d[3], (int) $d[1] ) ) {
			return null;
		}
		try {
			$start = ( new DateTimeImmutable( $date . ' ' . $time, wp_timezone() ) )->getTimestamp();
		} catch ( Exception $e ) {
			return null;
		}
		// Heure inexistante (passage à l'heure d'été) : PHP la décale, on la refuse.
		return wp_date( 'Y-m-d H:i', $start ) === "$date $time" ? $start : null;
	}

	/**
	 * Verrou atomique via la clé unique de wp_options (fonctionne sans cache objet).
	 */
	private static function acquire( string $name ): bool {
		for ( $i = 0; $i < 10; $i++ ) {
			if ( add_option( $name, time(), '', false ) ) {
				return true;
			}
			if ( (int) get_option( $name ) < time() - 30 ) { // verrou orphelin.
				delete_option( $name );
				continue;
			}
			usleep( 300000 );
		}
		return false;
	}
}
