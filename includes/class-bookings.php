<?php
/**
 * Rendez-vous : stockage (CPT privé `alx_rdv`) et cycle de vie.
 *
 *   pending ──accept──▶ confirmed ──cancel──▶ cancelled
 *      │                                         ▲
 *      ├──decline──▶ declined                    │
 *      └──(délai dépassé, si activé)──▶ expired  │
 *   confirmed ───────────────cancel──────────────┘
 *
 * Un rendez-vous « pending » bloque déjà le créneau (site + Google Agenda,
 * événement provisoire « [À valider] ») : pas de double réservation possible.
 *
 * @package alx_booking
 */

defined( 'ABSPATH' ) || exit;

final class ALXB_Bookings {

	const CPT = 'alx_rdv';

	const STATUSES = array(
		'pending'   => 'En attente',
		'confirmed' => 'Confirmé',
		'declined'  => 'Refusé',
		'cancelled' => 'Annulé',
		'expired'   => 'Expiré',
	);

	/** Statuts qui occupent un créneau. */
	const BLOCKING = array( 'pending', 'confirmed' );

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'alxb_hourly', array( __CLASS__, 'expire_pending' ) );
	}

	public static function register(): void {
		// Mise à jour par simple remplacement des fichiers : le hook d'activation n'a pas tourné.
		if ( ! wp_next_scheduled( 'alxb_hourly' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'alxb_hourly' );
		}

		register_post_type( self::CPT, array(
			'labels'          => array(
				'name'          => 'Rendez-vous',
				'singular_name' => 'Rendez-vous',
				'menu_name'     => 'Rendez-vous',
				'all_items'     => 'Tous les rendez-vous',
				'edit_item'     => 'Rendez-vous',
				'search_items'  => 'Rechercher un rendez-vous',
				'not_found'     => 'Aucun rendez-vous',
			),
			'public'          => false,
			'show_ui'         => true,
			'show_in_menu'    => true,
			'menu_position'   => 26,
			'menu_icon'       => 'dashicons-calendar-alt',
			'supports'        => array( 'title' ),
			'capability_type' => 'post',
			'capabilities'    => array( 'create_posts' => 'do_not_allow' ), // créés uniquement par le formulaire.
			'map_meta_cap'    => true,
		) );
	}

	/* ------------------------------------------------------------------ */
	/* Lecture                                                             */
	/* ------------------------------------------------------------------ */

	public static function get( int $id ): ?array {
		$post = get_post( $id );
		if ( ! $post || self::CPT !== $post->post_type ) {
			return null;
		}
		$m = fn( $k ) => get_post_meta( $id, '_alxb_' . $k, true );
		return array(
			'id'       => $id,
			// Rendez-vous de la version 0.1 (sans calendrier) : calendrier n°1, issu de la migration.
			'calendar' => (int) $m( 'calendar' ) ?: 1,
			// Agenda Google au moment de la création : l'événement y reste même si le réglage change.
			'gcal'     => (string) $m( 'gcal' ),
			'status'   => (string) $m( 'status' ),
			'type'     => (string) $m( 'type' ),
			'lieu'     => (string) $m( 'lieu' ),
			'start'    => (int) $m( 'start' ),
			'end'      => (int) $m( 'end' ),
			'buffer'   => (int) $m( 'buffer' ),
			'name'     => (string) $m( 'name' ),
			'email'    => (string) $m( 'email' ),
			'phone'    => (string) $m( 'phone' ),
			'address'  => (string) $m( 'address' ),
			'message'  => (string) $m( 'message' ),
			'token'    => (string) $m( 'token' ),
			'event_id' => (string) $m( 'event_id' ),
			'created'  => (int) get_post_time( 'U', true, $id ),
		);
	}

	/**
	 * Agenda Google d'un rendez-vous : celui de sa création, sinon celui de son calendrier.
	 */
	public static function google_calendar( array $b ): string {
		if ( '' !== $b['gcal'] ) {
			return $b['gcal'];
		}
		$cal = ALXB_Settings::calendar( $b['calendar'] );
		return $cal ? trim( (string) $cal['calendar_id'] ) : '';
	}

	/**
	 * Condition meta_query « appartient à l'un de ces calendriers ».
	 * Les rendez-vous de la 0.1 n'ont pas de calendrier : ils comptent pour le n°1.
	 *
	 * @param int[] $cal_ids
	 */
	public static function calendar_clause( array $cal_ids ): array {
		$clause = array( 'key' => '_alxb_calendar', 'value' => array_map( 'strval', $cal_ids ), 'compare' => 'IN' );
		if ( ! in_array( 1, $cal_ids, true ) ) {
			return $clause;
		}
		return array(
			'relation' => 'OR',
			$clause,
			array( 'key' => '_alxb_calendar', 'compare' => 'NOT EXISTS' ),
		);
	}

	/**
	 * Rendez-vous qui bloquent des créneaux d'un calendrier sur une période (avec leur battement) :
	 * les siens et ceux des calendriers branchés sur le même agenda Google.
	 *
	 * @return array<array{0:int,1:int,2:int}>
	 */
	public static function blocking_intervals( array $cal, int $from, int $to ): array {
		$ids = get_posts( array(
			'post_type'      => self::CPT,
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
				array( 'key' => '_alxb_status', 'value' => self::BLOCKING, 'compare' => 'IN' ),
				array( 'key' => '_alxb_start', 'value' => $to + DAY_IN_SECONDS, 'compare' => '<', 'type' => 'NUMERIC' ),
				array( 'key' => '_alxb_end', 'value' => $from - DAY_IN_SECONDS, 'compare' => '>', 'type' => 'NUMERIC' ),
				self::calendar_clause( ALXB_Settings::linked_ids( $cal ) ),
			),
		) );
		$out = array();
		foreach ( $ids as $id ) {
			$b     = self::get( $id );
			$out[] = array( $b['start'] - $b['buffer'] * 60, $b['end'] + $b['buffer'] * 60, $b['start'] );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Création                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * @param array $data calendar, type, lieu, start, name, email, phone, address, message (déjà validés).
	 * @return int|WP_Error
	 */
	public static function create( array $data ) {
		$cal  = ALXB_Settings::calendar( (int) $data['calendar'] );
		$type = $cal ? ALXB_Settings::type( $cal, $data['type'] ) : null;
		$lieu = $cal ? ALXB_Settings::lieu( $cal, $data['lieu'] ) : null;
		if ( ! $type || ! $lieu ) {
			return new WP_Error( 'alxb_params', 'Calendrier, type de rendez-vous ou lieu invalide.' );
		}
		$end  = $data['start'] + (int) $type['duration'] * 60;
		$gcal = ALXB_Google::is_configured( $cal ) ? trim( (string) $cal['calendar_id'] ) : '';

		$id = wp_insert_post( array(
			'post_type'   => self::CPT,
			'post_status' => 'private',
			'post_title'  => sprintf( '%s — %s', $data['name'], $type['label'] ),
		), true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$meta = array(
			'calendar' => (int) $cal['id'],
			'gcal'     => $gcal,
			'status'  => 'pending',
			'type'    => $data['type'],
			'lieu'    => $data['lieu'],
			'start'   => $data['start'],
			'end'     => $end,
			'buffer'  => (int) $lieu['buffer'],
			'name'    => $data['name'],
			'email'   => $data['email'],
			'phone'   => $data['phone'],
			'address' => $data['address'],
			'message' => $data['message'],
			'token'   => wp_generate_password( 32, false ),
		);
		foreach ( $meta as $k => $v ) {
			update_post_meta( $id, '_alxb_' . $k, $v );
		}

		if ( '' !== $gcal ) {
			$event_id = ALXB_Google::create_event( $gcal, self::event_payload( self::get( $id ) ) );
			if ( is_wp_error( $event_id ) ) {
				// On n'enregistre pas un rendez-vous absent de l'agenda : risque de double réservation.
				wp_delete_post( $id, true );
				return $event_id;
			}
			update_post_meta( $id, '_alxb_event_id', $event_id );
		}

		ALXB_Availability::flush_cache();
		self::log( $id, 'Demande reçue depuis le site.' );
		return $id;
	}

	/**
	 * Événement Google Agenda correspondant au rendez-vous.
	 * Pas d'invité (un compte de service ne peut pas inviter sans délégation Workspace) :
	 * les coordonnées du client sont dans la description.
	 */
	public static function event_payload( array $b ): array {
		$cal      = ALXB_Settings::calendar( $b['calendar'] );
		$type     = $cal ? ALXB_Settings::type( $cal, $b['type'] ) : null;
		$lieu     = ( $cal ? ALXB_Settings::lieu( $cal, $b['lieu'] ) : null ) ?? array( 'label' => $b['lieu'] );
		$tz       = wp_timezone_string();
		$pending  = 'pending' === $b['status'];
		$lines    = array_filter( array(
			$pending ? '⏳ Demande à valider depuis l\'e-mail reçu ou l\'administration du site.' : '',
			'Client : ' . $b['name'],
			'Téléphone : ' . $b['phone'],
			'E-mail : ' . $b['email'],
			'Lieu : ' . $lieu['label'] . ( $b['address'] ? ' — ' . $b['address'] : '' ),
			$b['message'] ? "Message :\n" . $b['message'] : '',
			'Fiche : ' . admin_url( 'post.php?post=' . $b['id'] . '&action=edit' ),
		) );

		return array(
			'summary'            => ( $pending ? '[À valider] ' : '' ) . ( $type['label'] ?? $b['type'] ) . ' — ' . $b['name'],
			'description'        => implode( "\n", $lines ),
			'location'           => 'domicile' === $b['lieu'] ? $b['address'] : $lieu['label'],
			'start'              => array( 'dateTime' => wp_date( 'c', $b['start'] ), 'timeZone' => $tz ),
			'end'                => array( 'dateTime' => wp_date( 'c', $b['end'] ), 'timeZone' => $tz ),
			'status'             => $pending ? 'tentative' : 'confirmed',
			'colorId'            => $pending ? '5' : '2', // 5 = jaune (à valider), 2 = vert sauge (confirmé).
			'transparency'       => 'opaque',
			'extendedProperties' => array( 'private' => array( 'alxb_id' => (string) $b['id'], 'alxb_site' => home_url() ) ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Transitions                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * @return true|WP_Error
	 */
	public static function transition( int $id, string $to, string $by = 'admin' ) {
		$b = self::get( $id );
		if ( ! $b ) {
			return new WP_Error( 'alxb_404', 'Rendez-vous introuvable.' );
		}

		$allowed = array(
			'confirmed' => array( 'pending' ),
			'declined'  => array( 'pending' ),
			'expired'   => array( 'pending' ),
			'cancelled' => array( 'pending', 'confirmed' ),
		);
		if ( ! in_array( $b['status'], $allowed[ $to ] ?? array(), true ) ) {
			return new WP_Error( 'alxb_state', sprintf( 'Ce rendez-vous est déjà « %s ».', self::STATUSES[ $b['status'] ] ?? $b['status'] ) );
		}

		// Demande reçue avant que le calendrier soit relié à Google : on crée l'événement en l'acceptant.
		if ( 'confirmed' === $to && '' === $b['event_id'] ) {
			$cal = ALXB_Settings::calendar( $b['calendar'] );
			if ( $cal && ALXB_Google::is_configured( $cal ) ) {
				$sync = self::sync_event( $id );
				if ( is_wp_error( $sync ) ) {
					return $sync;
				}
				$b = self::get( $id );
			}
		}

		// Synchronisation agenda d'abord : si Google échoue, on ne change rien.
		$gcal = self::google_calendar( $b );
		if ( $b['event_id'] && '' !== $gcal && ALXB_Google::is_configured() ) {
			if ( 'confirmed' === $to ) {
				$result = ALXB_Google::update_event( $gcal, $b['event_id'], self::event_payload( array_merge( $b, array( 'status' => 'confirmed' ) ) ) );
			} else {
				$result = ALXB_Google::delete_event( $gcal, $b['event_id'] );
			}
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		update_post_meta( $id, '_alxb_status', $to );
		$b['status'] = $to;
		ALXB_Availability::flush_cache();
		self::log( $id, sprintf( 'Statut : %s (%s).', self::STATUSES[ $to ], $by ) );

		ALXB_Mailer::status_changed( $b );
		do_action( 'alxb_status_changed', $b, $to );
		return true;
	}

	/**
	 * Ajoute à Google Agenda un rendez-vous qui n'y est pas encore
	 * (pris avant que son calendrier soit relié à Google).
	 *
	 * @return true|WP_Error
	 */
	public static function sync_event( int $id ) {
		$b = self::get( $id );
		if ( ! $b ) {
			return new WP_Error( 'alxb_404', 'Rendez-vous introuvable.' );
		}
		if ( '' !== $b['event_id'] ) {
			return true;
		}
		if ( ! in_array( $b['status'], self::BLOCKING, true ) ) {
			return new WP_Error( 'alxb_state', 'Seuls les rendez-vous en attente ou confirmés sont ajoutés à l\'agenda.' );
		}
		$cal = ALXB_Settings::calendar( $b['calendar'] );
		if ( ! $cal || ! ALXB_Google::is_configured( $cal ) ) {
			return new WP_Error( 'alxb_google_conf', 'Ce calendrier n\'est pas relié à Google Agenda (Rendez-vous › Calendriers).' );
		}
		$gcal     = trim( (string) $cal['calendar_id'] );
		$event_id = ALXB_Google::create_event( $gcal, self::event_payload( $b ) );
		if ( is_wp_error( $event_id ) ) {
			return $event_id;
		}
		if ( '' === $event_id ) {
			return new WP_Error( 'alxb_google_event', 'Google Agenda n\'a pas confirmé la création de l\'événement.' );
		}
		update_post_meta( $id, '_alxb_gcal', $gcal );
		update_post_meta( $id, '_alxb_event_id', $event_id );
		ALXB_Availability::flush_cache();
		self::log( $id, 'Ajouté à Google Agenda.' );
		return true;
	}

	/**
	 * Cron horaire : expire les demandes non traitées, selon le délai de chaque calendrier.
	 */
	public static function expire_pending(): void {
		foreach ( ALXB_Settings::calendars() as $cal_id => $cal ) {
			$ttl = (int) $cal['pending_ttl'];
			if ( $ttl <= 0 ) {
				continue;
			}
			$ids = get_posts( array(
				'post_type'      => self::CPT,
				'post_status'    => 'any',
				'posts_per_page' => 50,
				'fields'         => 'ids',
				'date_query'     => array( array( 'before' => gmdate( 'Y-m-d H:i:s', time() - $ttl * HOUR_IN_SECONDS ), 'column' => 'post_date_gmt' ) ),
				'meta_query'     => array( // phpcs:ignore
					array( 'key' => '_alxb_status', 'value' => 'pending' ),
					self::calendar_clause( array( (int) $cal_id ) ),
				),
			) );
			foreach ( $ids as $id ) {
				self::transition( $id, 'expired', 'délai dépassé' );
			}
		}
	}

	/**
	 * Rendez-vous à venir (en attente ou confirmés) d'un calendrier : empêche sa suppression.
	 */
	public static function count_upcoming( int $cal_id ): int {
		$q = new WP_Query( array(
			'post_type'      => self::CPT,
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore
				array( 'key' => '_alxb_status', 'value' => self::BLOCKING, 'compare' => 'IN' ),
				array( 'key' => '_alxb_end', 'value' => time(), 'compare' => '>', 'type' => 'NUMERIC' ),
				self::calendar_clause( array( $cal_id ) ),
			),
		) );
		return (int) $q->found_posts;
	}

	public static function count_pending(): int {
		$q = new WP_Query( array(
			'post_type'      => self::CPT,
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_query'     => array( array( 'key' => '_alxb_status', 'value' => 'pending' ) ), // phpcs:ignore
		) );
		return (int) $q->found_posts;
	}

	/* ------------------------------------------------------------------ */
	/* Journal                                                             */
	/* ------------------------------------------------------------------ */

	public static function log( int $id, string $message ): void {
		add_post_meta( $id, '_alxb_log', array( 'time' => time(), 'message' => $message ) );
	}

	public static function history( int $id ): array {
		return (array) get_post_meta( $id, '_alxb_log' );
	}
}
