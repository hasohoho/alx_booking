<?php
/**
 * Liens signés « Accepter / Refuser » envoyés à la professionnelle.
 *
 * - Pas besoin d'être connectée : le lien porte une signature HMAC (id + action + jeton du RDV).
 * - Le GET n'agit pas : il affiche une page avec un bouton de confirmation (POST).
 *   Les antivirus de messagerie « cliquent » sur les liens des e-mails pour les analyser :
 *   sans cette étape, une demande pourrait être acceptée ou refusée toute seule.
 *
 * @package alx_booking
 */

defined( 'ABSPATH' ) || exit;

final class ALXB_Links {

	const ACTIONS = array(
		'accept'  => array( 'to' => 'confirmed', 'label' => 'Accepter ce rendez-vous', 'done' => 'Rendez-vous confirmé. Le client vient de recevoir sa confirmation.' ),
		'decline' => array( 'to' => 'declined', 'label' => 'Refuser ce rendez-vous', 'done' => 'Demande refusée. Le client a été prévenu et le créneau est libéré.' ),
	);

	public static function init(): void {
		add_action( 'template_redirect', array( __CLASS__, 'handle' ), 1 );
	}

	private static function sign( int $id, string $action, string $token ): string {
		return hash_hmac( 'sha256', "$id|$action|$token", wp_salt( 'auth' ) );
	}

	public static function url( int $id, string $action ): string {
		$b = ALXB_Bookings::get( $id );
		return add_query_arg( array(
			'alxb'   => $action,
			'id'     => $id,
			'sig'    => self::sign( $id, $action, $b['token'] ),
		), home_url( '/' ) );
	}

	public static function handle(): void {
		$action = isset( $_GET['alxb'] ) ? sanitize_key( wp_unslash( $_GET['alxb'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! isset( self::ACTIONS[ $action ] ) ) {
			return;
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );

		$id  = absint( $_GET['id'] ?? 0 ); // phpcs:ignore
		$sig = sanitize_text_field( wp_unslash( $_GET['sig'] ?? '' ) ); // phpcs:ignore
		$b   = $id ? ALXB_Bookings::get( $id ) : null;

		if ( ! $b || ! hash_equals( self::sign( $id, $action, $b['token'] ), $sig ) ) {
			self::page( 'Lien invalide', '<p>Ce lien n\'est pas valide ou a expiré.</p>', 403 );
		}

		$recap = '<p class="recap">' . ALXB_Mailer::summary( $b ) . '<br>' . esc_html( $b['name'] ) . ' · ' . esc_html( $b['phone'] ) . '</p>';

		if ( 'POST' === $_SERVER['REQUEST_METHOD'] ) {
			$result = ALXB_Bookings::transition( $id, self::ACTIONS[ $action ]['to'], 'lien e-mail' );
			if ( is_wp_error( $result ) ) {
				self::page( 'Action impossible', $recap . '<p>' . esc_html( $result->get_error_message() ) . '</p>', 409 );
			}
			self::page( 'C\'est fait', $recap . '<p>' . esc_html( self::ACTIONS[ $action ]['done'] ) . '</p>' );
		}

		if ( 'pending' !== $b['status'] ) {
			self::page( 'Déjà traité', $recap . '<p>Ce rendez-vous est déjà « ' . esc_html( ALXB_Bookings::STATUSES[ $b['status'] ] ?? $b['status'] ) . ' ».</p>' );
		}

		$form = '<form method="post"><button type="submit" class="' . ( 'accept' === $action ? 'ok' : 'no' ) . '">' . esc_html( self::ACTIONS[ $action ]['label'] ) . '</button></form>';
		self::page( 'accept' === $action ? 'Accepter la demande ?' : 'Refuser la demande ?', $recap . $form );
	}

	private static function page( string $title, string $html, int $code = 200 ): void {
		status_header( $code );
		?>
<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title><?php echo esc_html( $title ); ?></title>
<style>
body{margin:0;min-height:100vh;display:grid;place-items:center;background:#E3DFD7;font:16px/1.6 Helvetica,Arial,sans-serif;color:#2E3028;padding:20px}
main{background:#fff;max-width:480px;width:100%;padding:36px 32px;border:1px solid #585B4E}
h1{font:500 28px/1.2 Georgia,serif;margin:0 0 20px}
.recap{border-left:3px solid #C8A24A;background:#F1EEE8;padding:14px 18px}
button{font:600 15px Helvetica,Arial,sans-serif;min-height:52px;padding:0 26px;border:0;color:#fff;cursor:pointer;width:100%}
.ok{background:#585B4E}.ok:hover{background:#2E3028}.no{background:#8B8671}.no:hover{background:#6E6A56}
a{color:#585B4E}
</style></head>
<body><main><h1><?php echo esc_html( $title ); ?></h1><?php echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- HTML construit dans cette classe, valeurs déjà échappées. ?>
<p style="margin-top:24px;font-size:14px"><a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . ALXB_Bookings::CPT ) ); ?>">Voir tous les rendez-vous</a></p></main></body></html>
		<?php
		exit;
	}
}
