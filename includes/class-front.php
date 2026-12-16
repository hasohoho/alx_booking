<?php
/**
 * Bloc « Réservation de rendez-vous » + shortcode.
 *
 *   [alx_booking id="2"]   calendrier n°2 (Rendez-vous › Calendriers)
 *   [alx_booking]          calendrier par défaut (le plus ancien)
 *
 * Autant de calendriers que voulu, sur des pages différentes ou sur la même page.
 *
 * @package alx_booking
 */

defined( 'ABSPATH' ) || exit;

final class ALXB_Front {

	const BLOCK = 'alx-booking/calendrier';

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'editor_data' ) );
	}

	public static function register(): void {
		register_block_type( ALXB_DIR . 'blocks/calendrier' );
		add_shortcode( 'alx_booking', array( __CLASS__, 'shortcode' ) );
	}

	/**
	 * @param array|string $atts
	 */
	public static function shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'id' => 0 ), (array) $atts, 'alx_booking' );
		return render_block( array(
			'blockName'    => self::BLOCK,
			'attrs'        => array( 'calendarId' => absint( $atts['id'] ) ),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		) );
	}

	/**
	 * Liste des calendriers pour le menu déroulant du bloc dans l'éditeur.
	 */
	public static function editor_data(): void {
		$list = array();
		foreach ( ALXB_Settings::calendars() as $id => $cal ) {
			$list[] = array( 'value' => $id, 'label' => sprintf( '#%d — %s', $id, $cal['name'] ) );
		}
		wp_add_inline_script(
			generate_block_asset_handle( self::BLOCK, 'editorScript' ),
			'window.alxbCalendars = ' . wp_json_encode( $list ) . ';',
			'before'
		);
	}
}
