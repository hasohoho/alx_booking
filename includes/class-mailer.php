<?php
/**
 * E-mails transactionnels + invitation .ics.
 *
 *   Demande reçue      → client (accusé, « en attente ») + pro (avec boutons Accepter / Refuser)
 *   Confirmé           → client (+ .ics à ajouter à son agenda)
 *   Refusé / Expiré    → client (invitation à choisir un autre créneau)
 *   Annulé             → client
 *
 * Gabarits surchargeables par filtre : `alxb_email_{clé}` (sujet + html).
 *
 * @package alx_booking
 */

defined( 'ABSPATH' ) || exit;

final class ALXB_Mailer {

	public static function new_request( array $b ): void {
		$what = self::summary( $b );

		self::send( $b['email'], 'client_pending', 'Votre demande de rendez-vous est bien reçue', array(
			sprintf( 'Bonjour %s,', esc_html( self::first_name( $b['name'] ) ) ),
			'Merci pour votre demande. Le créneau ci-dessous vous est réservé le temps que je le confirme :',
			self::box( $what ),
			'Vous recevrez un e-mail de confirmation très prochainement, avec le rendez-vous à ajouter à votre agenda.',
			self::signature( $b ),
		), $b );

		$accept  = ALXB_Links::url( $b['id'], 'accept' );
		$decline = ALXB_Links::url( $b['id'], 'decline' );
		self::send( (string) self::cal( $b )['notify_email'], 'pro_new', 'Nouvelle demande de rendez-vous — ' . $b['name'], array(
			'<strong>Nouvelle demande de rendez-vous à valider.</strong>',
			self::box( $what ),
			self::box( implode( '<br>', array_filter( array(
				'<strong>' . esc_html( $b['name'] ) . '</strong>',
				'<a href="tel:' . esc_attr( preg_replace( '/[^\d+]/', '', $b['phone'] ) ) . '">' . esc_html( $b['phone'] ) . '</a>',
				'<a href="mailto:' . esc_attr( $b['email'] ) . '">' . esc_html( $b['email'] ) . '</a>',
				$b['address'] ? esc_html( $b['address'] ) : '',
				$b['message'] ? '<em>« ' . nl2br( esc_html( $b['message'] ) ) . ' »</em>' : '',
			) ) ) ),
			self::button( $accept, 'Accepter le rendez-vous', '#585B4E' ) . ' &nbsp; ' . self::button( $decline, 'Refuser', '#8B8671' ),
			// Ne jamais annoncer un événement qui n'existe pas (calendrier non relié à Google).
			'<span style="font-size:13px;color:#6E6A56">' . ( '' !== $b['event_id']
				? 'Le créneau apparaît déjà dans votre Google Agenda, marqué « [À valider] ».'
				: 'Ce calendrier n\'est pas relié à Google Agenda : le rendez-vous n\'apparaît que dans l\'administration du site (menu Rendez-vous).' ) . '</span>',
		// wp_mail() découpe Reply-To sur chaque virgule, même entre guillemets :
		// « Dupont, Jean » donnerait deux adresses invalides. On retire ces caractères du nom.
		), $b, array( 'Reply-To: ' . trim( str_replace( array( ',', ';', '"', '<', '>', "\r", "\n" ), ' ', $b['name'] ) ) . ' <' . $b['email'] . '>' ) );
	}

	public static function status_changed( array $b ): void {
		$hello = sprintf( 'Bonjour %s,', esc_html( self::first_name( $b['name'] ) ) );
		$what  = self::box( self::summary( $b ) );
		$again = self::button( self::booking_page_url( $b ), 'Choisir un autre créneau', '#585B4E' );

		switch ( $b['status'] ) {
			case 'confirmed':
				$ics = self::ics_file( $b );
				self::send( $b['email'], 'client_confirmed', 'Votre rendez-vous est confirmé', array(
					$hello,
					'C\'est confirmé, à très bientôt !',
					$what,
					'Vous trouverez en pièce jointe le rendez-vous à ajouter à votre agenda.',
					'Un empêchement ? Répondez simplement à cet e-mail.',
					self::signature( $b ),
				), $b, array(), $ics ? array( $ics ) : array() );
				if ( $ics ) {
					wp_delete_file( $ics );
				}
				break;

			case 'declined':
			case 'expired':
				self::send( $b['email'], 'client_declined', 'Votre demande de rendez-vous', array(
					$hello,
					'Je ne suis malheureusement pas disponible sur le créneau demandé :',
					$what,
					'N\'hésitez pas à en choisir un autre, ou à me répondre directement pour trouver une date ensemble.',
					$again,
					self::signature( $b ),
				), $b );
				break;

			case 'cancelled':
				self::send( $b['email'], 'client_cancelled', 'Votre rendez-vous est annulé', array(
					$hello,
					'Le rendez-vous suivant est annulé :',
					$what,
					'Pour en fixer un nouveau :',
					$again,
					self::signature( $b ),
				), $b );
				break;
		}
	}

	/* ------------------------------------------------------------------ */

	public static function summary( array $b ): string {
		$cal  = self::cal( $b );
		$type = ALXB_Settings::type( $cal, $b['type'] );
		$lieu = ALXB_Settings::lieu( $cal, $b['lieu'] ) ?? array( 'label' => $b['lieu'] );
		$date = ucfirst( wp_date( 'l j F Y', $b['start'] ) ) . ', de ' . wp_date( 'H\hi', $b['start'] ) . ' à ' . wp_date( 'H\hi', $b['end'] );
		return '<strong>' . esc_html( $type['label'] ?? $b['type'] ) . '</strong><br>'
			. esc_html( $date ) . '<br>'
			. esc_html( $lieu['label'] . ( 'domicile' === $b['lieu'] && $b['address'] ? ' — ' . $b['address'] : '' ) );
	}

	/**
	 * Calendrier du rendez-vous (réglages par défaut s'il a été supprimé depuis).
	 */
	private static function cal( array $b ): array {
		return ALXB_Settings::calendar( (int) ( $b['calendar'] ?? 0 ) ) ?? array_replace( ALXB_Settings::defaults(), array( 'id' => 0 ) );
	}

	private static function first_name( string $name ): string {
		return strtok( trim( $name ), ' ' ) ?: $name;
	}

	private static function box( string $html ): string {
		return '<div style="border-left:3px solid #C8A24A;background:#F1EEE8;padding:14px 18px;line-height:1.6">' . $html . '</div>';
	}

	private static function button( string $url, string $label, string $bg ): string {
		return '<a href="' . esc_url( $url ) . '" style="display:inline-block;padding:13px 24px;background:' . esc_attr( $bg ) . ';color:#ffffff;text-decoration:none;font-weight:600">' . esc_html( $label ) . '</a>';
	}

	private static function signature( array $b ): string {
		return esc_html( (string) self::cal( $b )['pro_name'] ) . '<br><a href="' . esc_url( home_url( '/' ) ) . '" style="color:#585B4E">' . esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ) . '</a>';
	}

	private static function booking_page_url( array $b ): string {
		$page = (int) self::cal( $b )['booking_page'];
		return $page ? (string) get_permalink( $page ) : home_url( '/' );
	}

	/**
	 * @param string[] $paragraphs HTML déjà échappé.
	 */
	private static function send( string $to, string $key, string $subject, array $paragraphs, array $b, array $headers = array(), array $attachments = array() ): void {
		if ( ! is_email( $to ) ) {
			return;
		}
		$body = '<!doctype html><html lang="fr"><body style="margin:0;background:#E3DFD7;padding:24px 12px">'
			. '<div style="max-width:560px;margin:0 auto;background:#ffffff;padding:32px 28px;font-family:Helvetica,Arial,sans-serif;font-size:15px;line-height:1.6;color:#2E3028">'
			. '<p style="margin:0 0 24px;font-family:Georgia,serif;font-size:20px">' . esc_html( (string) self::cal( $b )['pro_name'] ) . '</p>'
			. implode( '', array_map( fn( $p ) => '<div style="margin:0 0 18px">' . $p . '</div>', $paragraphs ) )
			. '</div></body></html>';

		$mail = apply_filters( "alxb_email_{$key}", array( 'subject' => $subject, 'html' => $body ), $b );

		$headers[] = 'Content-Type: text/html; charset=UTF-8';
		wp_mail( $to, $mail['subject'], $mail['html'], $headers, $attachments );
	}

	/**
	 * Fichier .ics temporaire (RFC 5545).
	 */
	private static function ics_file( array $b ): ?string {
		$cal   = self::cal( $b );
		$type  = ALXB_Settings::type( $cal, $b['type'] );
		$lieu  = ALXB_Settings::lieu( $cal, $b['lieu'] ) ?? array( 'label' => $b['lieu'] );
		$esc   = fn( string $s ) => str_replace( array( '\\', ';', ',', "\r\n", "\r", "\n" ), array( '\\\\', '\;', '\,', '\n', '\n', '\n' ), $s );
		$host  = wp_parse_url( home_url(), PHP_URL_HOST );
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//ALXCOMM//alx-booking//FR',
			'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:alxb-' . $b['id'] . '@' . $host,
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
			'DTSTART:' . gmdate( 'Ymd\THis\Z', $b['start'] ),
			'DTEND:' . gmdate( 'Ymd\THis\Z', $b['end'] ),
			'SUMMARY:' . $esc( ( $type['label'] ?? $b['type'] ) . ' — ' . $cal['pro_name'] ),
			'LOCATION:' . $esc( 'domicile' === $b['lieu'] ? $b['address'] : $lieu['label'] ),
			'DESCRIPTION:' . $esc( 'Rendez-vous pris sur ' . home_url( '/' ) ),
			'STATUS:CONFIRMED',
			'BEGIN:VALARM',
			'TRIGGER:-P1D',
			'ACTION:DISPLAY',
			'DESCRIPTION:Rappel',
			'END:VALARM',
			'END:VEVENT',
			'END:VCALENDAR',
		);
		$file = trailingslashit( get_temp_dir() ) . 'rendez-vous-' . $b['id'] . '.ics';
		return false !== file_put_contents( $file, implode( "\r\n", array_map( array( __CLASS__, 'ics_fold' ), $lines ) ) . "\r\n" ) ? $file : null;
	}

	/**
	 * Repli des lignes à 75 octets (RFC 5545 §3.1), sans couper un caractère UTF-8.
	 * Une adresse longue ou accentuée dépasse vite : certains agendas (Outlook) rejettent alors le fichier.
	 */
	private static function ics_fold( string $line ): string {
		$out   = '';
		$limit = 75;
		while ( strlen( $line ) > $limit ) {
			$cut = mb_strcut( $line, 0, $limit, 'UTF-8' );
			$out .= $cut . "\r\n ";
			$line  = substr( $line, strlen( $cut ) );
			$limit = 74; // l'espace de continuation compte.
		}
		return $out . $line;
	}
}
