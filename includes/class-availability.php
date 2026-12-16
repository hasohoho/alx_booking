<?php
/**
 * Calcul des créneaux disponibles.
 *
 * Un créneau [début, fin] est proposé si :
 *   - il tient entièrement dans une plage d'ouverture du jour ;
 *   - début ≥ maintenant + délai minimal, et ≤ maintenant + horizon ;
 *   - [début − battement, fin + battement] ne chevauche aucune période occupée
 *     (Google Agenda + rendez-vous en attente/confirmés du site, avec leurs propres battements) ;
 *   - le nombre maximal de rendez-vous du jour n'est pas atteint.
 *
 * Chaque calendrier a ses propres règles. Les rendez-vous d'un calendrier bloquent aussi ceux
 * branchés sur le même agenda Google (même personne).
 *
 * Le battement dépend du lieu : trajet pour « à domicile », 0 pour la visio.
 *
 * @package alx_booking
 */

defined( 'ABSPATH' ) || exit;

final class ALXB_Availability {

	/**
	 * Fenêtre réservable [premier instant, dernier instant].
	 */
	public static function window( array $cal ): array {
		$now = time();
		return array(
			$now + (int) $cal['min_notice'] * HOUR_IN_SECONDS,
			$now + (int) $cal['horizon'] * DAY_IN_SECONDS,
		);
	}

	/**
	 * Périodes occupées « externes » (Google Agenda), avec cache court.
	 *
	 * @return array|WP_Error
	 */
	public static function external_busy( array $cal, int $from, int $to, bool $fresh = false ) {
		if ( ! ALXB_Google::is_configured( $cal ) ) {
			return apply_filters( 'alxb_external_busy', array(), $from, $to, $cal );
		}
		// La « génération » change à chaque création / changement de statut : le cache est alors
		// ignoré, pour qu'un créneau libéré (refus, annulation) réapparaisse tout de suite.
		$key = 'alxb_busy_' . md5( $cal['calendar_id'] . '|' . $from . '|' . $to . '|' . (int) get_option( 'alxb_busy_gen', 0 ) );
		if ( ! $fresh ) {
			$cached = get_transient( $key );
			if ( false !== $cached ) {
				return $cached;
			}
		}
		$busy = ALXB_Google::busy( (string) $cal['calendar_id'], $from, $to );
		if ( is_wp_error( $busy ) ) {
			return $busy;
		}
		$busy = apply_filters( 'alxb_external_busy', $busy, $from, $to, $cal );
		set_transient( $key, $busy, 5 * MINUTE_IN_SECONDS );
		return $busy;
	}

	/**
	 * Invalide le cache des disponibilités Google.
	 */
	public static function flush_cache(): void {
		update_option( 'alxb_busy_gen', (int) get_option( 'alxb_busy_gen', 0 ) + 1, false );
	}

	/**
	 * Créneaux d'un mois, groupés par jour.
	 *
	 * @param int    $cal_id Calendrier.
	 * @param string $month « AAAA-MM ».
	 * @param bool   $fresh Ignorer le cache Google (vérification avant réservation).
	 * @return array<string, string[]>|WP_Error  [ 'AAAA-MM-JJ' => ['09:00', …] ]
	 */
	public static function month( int $cal_id, string $type_slug, string $lieu_key, string $month, bool $fresh = false ) {
		$cal = ALXB_Settings::calendar( $cal_id );
		if ( ! $cal ) {
			return new WP_Error( 'alxb_params', 'Calendrier introuvable.', array( 'status' => 404 ) );
		}
		$type = ALXB_Settings::type( $cal, $type_slug );
		$lieu = ALXB_Settings::lieu( $cal, $lieu_key );
		if ( ! $type || ! $lieu || ! in_array( $lieu_key, (array) $type['lieux'], true ) ) {
			return new WP_Error( 'alxb_params', 'Type de rendez-vous ou lieu invalide.', array( 'status' => 400 ) );
		}
		if ( ! preg_match( '/^(\d{4})-(\d{2})$/', $month, $m ) || (int) $m[2] < 1 || (int) $m[2] > 12 ) {
			return new WP_Error( 'alxb_params', 'Mois invalide.', array( 'status' => 400 ) );
		}

		$tz          = wp_timezone();
		$month_start = new DateTimeImmutable( sprintf( '%s-01 00:00:00', $month ), $tz );
		$month_end   = $month_start->modify( 'first day of next month' );
		[ $win_from, $win_to ] = self::window( $cal );

		$from = max( $month_start->getTimestamp(), $win_from );
		$to   = min( $month_end->getTimestamp(), $win_to );
		if ( $from >= $to ) {
			return array();
		}

		$buffer   = (int) $lieu['buffer'] * 60;
		$duration = (int) $type['duration'] * 60;
		$step     = max( 5, (int) $cal['step'] ) * 60;
		$max_day  = (int) $cal['max_per_day'];

		// Marge d'un jour de part et d'autre pour les battements qui débordent.
		// Bornes fixes (le mois entier) et non $from/$to : $from dépend de time(), la clé de cache
		// changerait à chaque seconde et chaque visite interrogerait Google.
		$external = self::external_busy( $cal, $month_start->getTimestamp() - DAY_IN_SECONDS, $month_end->getTimestamp() + DAY_IN_SECONDS, $fresh );
		if ( is_wp_error( $external ) ) {
			return $external;
		}
		$local = ALXB_Bookings::blocking_intervals( $cal, $from, $to );
		$busy  = array_merge( $external, array_map( fn( $i ) => array( $i[0], $i[1] ), $local ) );

		// Rendez-vous déjà pris par jour (plafond quotidien).
		$per_day = array();
		foreach ( $local as $i ) {
			$d             = wp_date( 'Y-m-d', $i[2] );
			$per_day[ $d ] = ( $per_day[ $d ] ?? 0 ) + 1;
		}

		$out = array();
		for ( $day = $month_start; $day < $month_end; $day = $day->modify( '+1 day' ) ) {
			$key = $day->format( 'Y-m-d' );
			if ( $max_day > 0 && ( $per_day[ $key ] ?? 0 ) >= $max_day ) {
				continue;
			}
			foreach ( ALXB_Settings::ranges_for( $cal, (int) $day->format( 'N' ) ) as [ $r_start, $r_end ] ) {
				$range_end = $day->setTime( intdiv( $r_end, 60 ), $r_end % 60 )->getTimestamp();
				$t         = $day->setTime( intdiv( $r_start, 60 ), $r_start % 60 )->getTimestamp();
				for ( ; $t + $duration <= $range_end; $t += $step ) {
					if ( $t < $win_from || $t > $win_to ) {
						continue;
					}
					if ( self::overlaps( $t - $buffer, $t + $duration + $buffer, $busy ) ) {
						continue;
					}
					$out[ $key ][] = wp_date( 'H:i', $t );
				}
			}
		}

		return apply_filters( 'alxb_month_slots', $out, $type_slug, $lieu_key, $month, $cal_id );
	}

	/**
	 * Le créneau demandé est-il (toujours) libre ? Vérification à froid, sans cache.
	 *
	 * @return true|WP_Error
	 */
	public static function is_free( int $cal_id, string $type, string $lieu, int $start ) {
		$slots = self::month( $cal_id, $type, $lieu, wp_date( 'Y-m', $start ), true );
		if ( is_wp_error( $slots ) ) {
			return $slots;
		}
		$day = wp_date( 'Y-m-d', $start );
		if ( ! in_array( wp_date( 'H:i', $start ), $slots[ $day ] ?? array(), true ) ) {
			return new WP_Error( 'alxb_taken', 'Ce créneau vient d\'être pris. Merci d\'en choisir un autre.', array( 'status' => 409 ) );
		}
		return true;
	}

	private static function overlaps( int $start, int $end, array $busy ): bool {
		foreach ( $busy as [ $b_start, $b_end ] ) {
			if ( $start < $b_end && $end > $b_start ) {
				return true;
			}
		}
		return false;
	}
}
