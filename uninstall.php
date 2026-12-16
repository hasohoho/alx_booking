<?php
/**
 * Désinstallation : supprime calendriers, réglages et identifiants.
 * Les rendez-vous (CPT alx_rdv) sont conservés volontairement : historique client.
 *
 * @package alx_booking
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'alx_booking_calendars' );
delete_option( 'alxb_next_calendar_id' );
delete_option( 'alx_booking_settings' ); // réglages de la 0.1.
delete_option( 'alx_booking_google_credentials' );
delete_option( 'alxb_booking_page' );    // réglage de la 0.1.
delete_option( 'alxb_busy_gen' );
delete_transient( 'alxb_google_token' );
