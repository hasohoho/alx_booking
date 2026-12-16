<?php
/**
 * Réglages : plusieurs calendriers de réservation, chacun avec sa configuration complète
 * (types, lieux, horaires, règles, e-mails, agenda Google).
 * Seule la clé du compte de service Google est commune : un compte peut accéder à plusieurs agendas.
 *
 *   option alx_booking_calendars = [ id => [ name, types, lieux, hours, … ] ]
 *
 * Les identifiants ne sont jamais réutilisés : un shortcode [alx_booking id="3"] d'un calendrier
 * supprimé ne se met pas à afficher un autre calendrier créé plus tard.
 *
 * @package alx_booking
 */

defined( 'ABSPATH' ) || exit;

final class ALXB_Settings {

	const CALENDARS   = 'alx_booking_calendars';
	const NEXT_ID     = 'alxb_next_calendar_id';
	const LEGACY      = 'alx_booking_settings'; // Réglages uniques de la version 0.1.
	const CREDENTIALS = 'alx_booking_google_credentials';

	/** @var array<int, array>|null Cache de requête. */
	private static ?array $cache = null;

	/**
	 * Valeurs par défaut d'un calendrier — calées sur la maquette des Intérieurs de Charlène.
	 */
	public static function defaults(): array {
		return array(
			'name'         => 'Calendrier principal',
			'types'        => array(
				array(
					'slug'     => 'diagnostic',
					'label'    => 'Diagnostic intérieur',
					'detail'   => '2 h, à partir de 299 € TTC',
					'duration' => 120,
					'lieux'    => array( 'domicile', 'visio' ),
				),
				array(
					'slug'     => 'premier-echange',
					'label'    => 'Premier échange pour un projet sur-mesure',
					'detail'   => '45 min, sans engagement',
					'duration' => 45,
					'lieux'    => array( 'domicile', 'visio' ),
				),
			),
			'lieux'        => array(
				// buffer = temps de trajet bloqué avant ET après le rendez-vous (minutes).
				'domicile' => array( 'label' => 'À domicile', 'buffer' => 45, 'enabled' => true ),
				'visio'    => array( 'label' => 'À distance, en visio', 'buffer' => 0, 'enabled' => true ),
			),
			// 1 = lundi … 7 = dimanche. Plusieurs plages séparées par des virgules.
			'hours'        => array(
				1 => '09:00-12:00, 14:00-18:00',
				2 => '09:00-12:00, 14:00-18:00',
				3 => '09:00-12:00, 14:00-18:00',
				4 => '09:00-12:00, 14:00-18:00',
				5 => '09:00-12:00, 14:00-17:00',
				6 => '',
				7 => '',
			),
			'step'         => 30,  // pas entre deux débuts de créneau (min).
			'min_notice'   => 48,  // délai minimal avant un rendez-vous (h).
			'horizon'      => 90,  // réservable jusqu'à J+N (jours).
			'max_per_day'  => 2,   // rendez-vous maximum par jour (en attente + confirmés).
			'pending_ttl'  => 0,   // expiration auto des demandes non traitées (h). 0 = jamais.
			'notify_email' => get_option( 'admin_email' ),
			'pro_name'     => get_bloginfo( 'name' ),
			'booking_page' => 0,   // page « Choisir un autre créneau » des e-mails.
			'calendar_id'  => '',  // identifiant Google Agenda.
			'theme'        => 'charlene', // style d'affichage (ALXB_Front::themes()).
		);
	}

	public static function install_defaults(): void {
		self::migrate();
	}

	/**
	 * Première exécution (ou mise à jour depuis la 0.1) : crée le calendrier n°1
	 * à partir des anciens réglages uniques, s'ils existent.
	 */
	public static function migrate(): void {
		if ( false !== get_option( self::CALENDARS ) ) {
			return;
		}
		$legacy = get_option( self::LEGACY );
		$first  = array_replace( self::defaults(), is_array( $legacy ) ? $legacy : array() );

		$first['booking_page'] = (int) get_option( 'alxb_booking_page', 0 );
		add_option( self::CALENDARS, array( 1 => $first ), '', false );
		add_option( self::NEXT_ID, 2, '', false );
		self::$cache = null;
	}

	/**
	 * Tous les calendriers, triés par identifiant.
	 *
	 * @return array<int, array>
	 */
	public static function calendars(): array {
		if ( null === self::$cache ) {
			self::$cache = array();
			foreach ( (array) get_option( self::CALENDARS, array() ) as $id => $cal ) {
				if ( is_array( $cal ) && (int) $id > 0 ) {
					self::$cache[ (int) $id ] = array_replace( self::defaults(), $cal, array( 'id' => (int) $id ) );
				}
			}
			ksort( self::$cache );
		}
		return self::$cache;
	}

	public static function calendar( int $id ): ?array {
		return self::calendars()[ $id ] ?? null;
	}

	/**
	 * Calendrier utilisé quand aucun id n'est précisé (bloc ou shortcode sans id) : le plus ancien.
	 */
	public static function default_id(): int {
		return (int) ( array_key_first( self::calendars() ) ?? 0 );
	}

	/**
	 * Crée ($id = 0) ou met à jour un calendrier.
	 *
	 * @return int Identifiant du calendrier.
	 */
	public static function save_calendar( int $id, array $values ): int {
		$all = (array) get_option( self::CALENDARS, array() );
		if ( $id <= 0 || ! isset( $all[ $id ] ) ) {
			$id = max( (int) get_option( self::NEXT_ID, 1 ), $all ? max( array_map( 'intval', array_keys( $all ) ) ) + 1 : 1 );
			update_option( self::NEXT_ID, $id + 1, false );
		}
		unset( $values['id'] );
		$all[ $id ] = array_replace( $all[ $id ] ?? self::defaults(), $values );
		update_option( self::CALENDARS, $all, false );
		self::$cache = null;
		return $id;
	}

	public static function delete_calendar( int $id ): void {
		$all = (array) get_option( self::CALENDARS, array() );
		unset( $all[ $id ] );
		update_option( self::CALENDARS, $all, false );
		self::$cache = null;
	}

	/**
	 * Calendriers qui partagent leurs créneaux avec $cal : lui-même, et ceux branchés
	 * sur le même agenda Google (même personne, plusieurs pages ou offres).
	 *
	 * @return int[]
	 */
	public static function linked_ids( array $cal ): array {
		$gcal = strtolower( trim( (string) $cal['calendar_id'] ) );
		$ids  = array( (int) $cal['id'] );
		if ( '' !== $gcal ) {
			foreach ( self::calendars() as $id => $other ) {
				if ( strtolower( trim( (string) $other['calendar_id'] ) ) === $gcal ) {
					$ids[] = $id;
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Type de rendez-vous d'un calendrier, par slug.
	 */
	public static function type( array $cal, string $slug ): ?array {
		foreach ( (array) $cal['types'] as $type ) {
			if ( $type['slug'] === $slug ) {
				return $type;
			}
		}
		return null;
	}

	/**
	 * Lieu activé d'un calendrier, par clé.
	 */
	public static function lieu( array $cal, string $key ): ?array {
		$lieux = (array) $cal['lieux'];
		return ( isset( $lieux[ $key ] ) && ! empty( $lieux[ $key ]['enabled'] ) ) ? $lieux[ $key ] : null;
	}

	/**
	 * Plages horaires d'un jour ISO (1-7) → [[minutesDébut, minutesFin], …].
	 */
	public static function ranges_for( array $cal, int $iso_day ): array {
		$raw    = (string) ( $cal['hours'][ $iso_day ] ?? '' );
		$ranges = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', $raw ) ) ) as $chunk ) {
			if ( preg_match( '/^(\d{1,2})[:h](\d{2})\s*-\s*(\d{1,2})[:h](\d{2})$/', $chunk, $m ) ) {
				$start = (int) $m[1] * 60 + (int) $m[2];
				$end   = (int) $m[3] * 60 + (int) $m[4];
				if ( $end > $start ) {
					$ranges[] = array( $start, $end );
				}
			}
		}
		return $ranges;
	}

	/**
	 * Identifiants du compte de service Google (communs à tous les calendriers).
	 * Priorité : constante ALX_BOOKING_GOOGLE_CREDENTIALS (chemin d'un .json hors webroot), puis option.
	 */
	public static function credentials(): ?array {
		$json = '';
		if ( defined( 'ALX_BOOKING_GOOGLE_CREDENTIALS' ) && is_readable( ALX_BOOKING_GOOGLE_CREDENTIALS ) ) {
			$json = (string) file_get_contents( ALX_BOOKING_GOOGLE_CREDENTIALS );
		} else {
			$json = (string) get_option( self::CREDENTIALS, '' );
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || empty( $data['client_email'] ) || empty( $data['private_key'] ) ) {
			return null;
		}
		return $data;
	}
}
