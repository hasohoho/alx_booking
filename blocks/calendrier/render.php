<?php
/**
 * Rendu du calendrier de réservation (structure de la maquette : 3 colonnes).
 * Le JS (view.js) charge les disponibilités réelles via l'API REST.
 *
 * @package alx_booking
 */

defined( 'ABSPATH' ) || exit;

// Calendrier choisi dans le bloc ou par [alx_booking id="…"] ; 0 = calendrier par défaut.
$alxb_cal_id = (int) ( $attributes['calendarId'] ?? 0 ) ?: ALXB_Settings::default_id();
$alxb_cal    = ALXB_Settings::calendar( $alxb_cal_id );

// Calendrier supprimé ou id erroné : rien pour les visiteurs, un avertissement pour les rédacteurs.
$alxb_warn = function ( string $msg ) {
	if ( current_user_can( 'edit_posts' ) ) {
		echo '<p class="alxb-warning" style="padding:12px 16px;border-left:4px solid #A3412C;background:#FBEFEC">' . esc_html( $msg ) . '</p>';
	}
};
if ( ! $alxb_cal ) {
	$alxb_warn( sprintf( 'ALX Booking : le calendrier n°%d n\'existe pas (Rendez-vous › Calendriers).', $alxb_cal_id ) );
	return;
}

$alxb_types = array_values( array_filter(
	(array) $alxb_cal['types'],
	fn( $t ) => (bool) array_filter( (array) $t['lieux'], fn( $l ) => null !== ALXB_Settings::lieu( $alxb_cal, $l ) )
) );
if ( ! $alxb_types ) {
	$alxb_warn( sprintf( 'ALX Booking : le calendrier « %s » n\'a aucun type de rendez-vous proposé dans un lieu activé.', $alxb_cal['name'] ) );
	return;
}

$alxb_lieux = array();
foreach ( (array) $alxb_cal['lieux'] as $alxb_key => $alxb_l ) {
	if ( ! empty( $alxb_l['enabled'] ) ) {
		$alxb_lieux[] = array( 'key' => $alxb_key, 'label' => $alxb_l['label'] );
	}
}

$alxb_config = array(
	'rest'     => esc_url_raw( rest_url( ALXB_Rest::NS ) ),
	'calendar' => (int) $alxb_cal['id'],
	'horizon'  => (int) $alxb_cal['horizon'],
	'types'   => array_map( fn( $t ) => array( 'slug' => $t['slug'], 'label' => $t['label'], 'lieux' => $t['lieux'] ), $alxb_types ),
	'lieux'   => $alxb_lieux,
);

// Style : celui du bloc / shortcode, sinon celui du calendrier (Rendez-vous › Calendriers › Apparence).
$alxb_theme = ALXB_Front::resolve_theme( sanitize_key( (string) ( $attributes['theme'] ?? '' ) ), $alxb_cal );
ALXB_Front::enqueue_theme( $alxb_theme );

$alxb_privacy = get_privacy_policy_url();
$alxb_uid     = wp_unique_id( 'alxb-' );
?>
<div <?php echo get_block_wrapper_attributes( array( 'class' => 'alxb alxb--theme-' . $alxb_theme ) ); // phpcs:ignore ?> data-alxb="<?php echo esc_attr( wp_json_encode( $alxb_config ) ); ?>">
	<form class="alxb__widget" novalidate>
		<div class="alxb__col alxb__col--rdv">
			<h3 class="alxb__step">1. Le rendez-vous</h3>
			<?php foreach ( $alxb_types as $alxb_i => $alxb_t ) : ?>
				<button type="button" class="alxb-opt alxb-opt--col" data-type="<?php echo esc_attr( $alxb_t['slug'] ); ?>" aria-pressed="<?php echo 0 === $alxb_i ? 'true' : 'false'; ?>">
					<span class="alxb-opt__title"><?php echo esc_html( $alxb_t['label'] ); ?></span>
					<?php if ( $alxb_t['detail'] ) : ?><span class="alxb-opt__detail"><?php echo esc_html( $alxb_t['detail'] ); ?></span><?php endif; ?>
				</button>
			<?php endforeach; ?>

			<h3 class="alxb__step alxb__step--sub">Le lieu</h3>
			<div class="alxb__row">
				<?php foreach ( $alxb_lieux as $alxb_i => $alxb_l ) : ?>
					<button type="button" class="alxb-opt" data-lieu="<?php echo esc_attr( $alxb_l['key'] ); ?>" aria-pressed="<?php echo 0 === $alxb_i ? 'true' : 'false'; ?>"><?php echo esc_html( $alxb_l['label'] ); ?></button>
				<?php endforeach; ?>
			</div>
		</div>

		<div class="alxb__col alxb__col--date">
			<h3 class="alxb__step">2. La date</h3>
			<div class="alxb-cal__head">
				<button type="button" class="alxb-cal__nav" data-nav="-1" aria-label="Mois précédent"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 6l-6 6 6 6"/></svg></button>
				<p class="alxb-cal__month" aria-live="polite"></p>
				<button type="button" class="alxb-cal__nav" data-nav="1" aria-label="Mois suivant"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg></button>
			</div>
			<div class="alxb-cal__weekdays" aria-hidden="true"><span>lun.</span><span>mar.</span><span>mer.</span><span>jeu.</span><span>ven.</span><span>sam.</span><span>dim.</span></div>
			<div class="alxb-cal__grid" aria-busy="true"></div>
			<p class="alxb-cal__status" role="status"></p>
		</div>

		<div class="alxb__col alxb__col--slot">
			<h3 class="alxb__step">3. L'horaire</h3>
			<p class="alxb__hint">Choisissez d'abord une date dans le calendrier.</p>
			<div class="alxb__slots-wrap" hidden>
				<p class="alxb__day"></p>
				<div class="alxb__slots"></div>
			</div>

			<div class="alxb__fields">
				<div class="alxb-field"><label for="<?php echo esc_attr( $alxb_uid ); ?>-name">Prénom et nom</label><input class="alxb-fld" id="<?php echo esc_attr( $alxb_uid ); ?>-name" name="name" type="text" autocomplete="name" required></div>
				<div class="alxb-field"><label for="<?php echo esc_attr( $alxb_uid ); ?>-email">E-mail</label><input class="alxb-fld" id="<?php echo esc_attr( $alxb_uid ); ?>-email" name="email" type="email" autocomplete="email" required></div>
				<div class="alxb-field"><label for="<?php echo esc_attr( $alxb_uid ); ?>-phone">Téléphone</label><input class="alxb-fld" id="<?php echo esc_attr( $alxb_uid ); ?>-phone" name="phone" type="tel" autocomplete="tel" required></div>
				<div class="alxb-field" data-show-for="domicile"><label for="<?php echo esc_attr( $alxb_uid ); ?>-address">Adresse du rendez-vous</label><input class="alxb-fld" id="<?php echo esc_attr( $alxb_uid ); ?>-address" name="address" type="text" autocomplete="street-address" placeholder="N°, rue, commune"></div>
				<div class="alxb-field"><label for="<?php echo esc_attr( $alxb_uid ); ?>-message">Votre projet en une phrase <span class="alxb-opt-label">(facultatif)</span></label><textarea class="alxb-fld" id="<?php echo esc_attr( $alxb_uid ); ?>-message" name="message" rows="2"></textarea></div>
				<div class="alxb-hp" aria-hidden="true"><label>Site web <input name="website" type="text" tabindex="-1" autocomplete="off"></label></div>
				<label class="alxb-consent"><input type="checkbox" name="consent" value="1" required> <span>J'accepte que ces informations soient utilisées pour organiser le rendez-vous.<?php if ( $alxb_privacy ) : ?> <a href="<?php echo esc_url( $alxb_privacy ); ?>">Politique de confidentialité</a><?php endif; ?></span></label>
			</div>

			<p class="alxb__recap" aria-live="polite">Choisissez une date puis un horaire pour confirmer.</p>
			<p class="alxb__error" role="alert" hidden></p>
			<button type="submit" class="alxb-btn alxb-btn--accent" disabled>Envoyer ma demande</button>
		</div>
	</form>

	<div class="alxb__done" role="status" hidden tabindex="-1">
		<h3 class="alxb__done-title">Demande envoyée</h3>
		<p class="alxb__done-recap"></p>
		<p class="alxb__done-text">Le créneau vous est réservé. Vous allez recevoir un e-mail récapitulatif, puis la confirmation définitive très prochainement, avec le rendez-vous à ajouter à votre agenda.</p>
		<button type="button" class="alxb-btn alxb-btn--line" data-restart>Faire une autre demande</button>
	</div>

	<noscript><p>Le calendrier nécessite JavaScript. Vous pouvez aussi nous contacter par téléphone ou par e-mail.</p></noscript>
</div>
