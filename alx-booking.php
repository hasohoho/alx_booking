<?php
/**
 * Plugin Name:       ALX Booking — Réservation de rendez-vous
 * Description:       Prise de rendez-vous en ligne synchronisée avec Google Agenda, avec validation par le professionnel. Module maison ALXCOMM.
 * Version:           0.3.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            ALXCOMM
 * Author URI:        https://alxcomm.fr
 * License:           Propriétaire — usage réservé aux sites clients ALXCOMM
 * Text Domain:       alx-booking
 *
 * @package alx_booking
 */

defined( 'ABSPATH' ) || exit;

define( 'ALXB_VERSION', '0.3.0' );
define( 'ALXB_FILE', __FILE__ );
define( 'ALXB_DIR', plugin_dir_path( __FILE__ ) );
define( 'ALXB_URL', plugin_dir_url( __FILE__ ) );

require_once ALXB_DIR . 'includes/class-settings.php';
require_once ALXB_DIR . 'includes/class-google.php';
require_once ALXB_DIR . 'includes/class-bookings.php';
require_once ALXB_DIR . 'includes/class-availability.php';
require_once ALXB_DIR . 'includes/class-mailer.php';
require_once ALXB_DIR . 'includes/class-rest.php';
require_once ALXB_DIR . 'includes/class-links.php';
require_once ALXB_DIR . 'includes/class-admin.php';
require_once ALXB_DIR . 'includes/class-front.php';

add_action( 'plugins_loaded', function () {
	// Mise à jour 0.1 → 0.2 sans réactivation : crée le calendrier n°1 à partir des anciens réglages.
	ALXB_Settings::migrate();
	ALXB_Bookings::init();
	ALXB_Rest::init();
	ALXB_Links::init();
	ALXB_Front::init();
	if ( is_admin() ) {
		ALXB_Admin::init();
	}
} );

register_activation_hook( __FILE__, function () {
	ALXB_Settings::install_defaults();
	if ( ! wp_next_scheduled( 'alxb_hourly' ) ) {
		wp_schedule_event( time() + 300, 'hourly', 'alxb_hourly' );
	}
} );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'alxb_hourly' );
} );
