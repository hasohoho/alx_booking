<?php
/**
 * Bloc « Réservation de rendez-vous » + shortcode.
 *
 *   [alx_booking id="2"]                  calendrier n°2 (Rendez-vous › Calendriers)
 *   [alx_booking]                         calendrier par défaut (le plus ancien)
 *   [alx_booking id="2" theme="alxcomm"]  force un style, quel que soit celui du calendrier
 *
 * Autant de calendriers que voulu, sur des pages différentes ou sur la même page.
 *
 * @package alx_booking
 */

defined( 'ABSPATH' ) || exit;

final class ALXB_Front {

	const BLOCK = 'alx-booking/calendrier';

	/** Style utilisé si le calendrier n'en précise pas, ou si le sien n'existe plus. */
	const DEFAULT_THEME = 'charlene';

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'editor_data' ) );
		add_action( 'enqueue_block_assets', array( __CLASS__, 'editor_styles' ) );
	}

	public static function register(): void {
		register_block_type( ALXB_DIR . 'blocks/calendrier' );
		add_shortcode( 'alx_booking', array( __CLASS__, 'shortcode' ) );
	}

	/**
	 * @param array|string $atts
	 */
	public static function shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'id' => 0, 'theme' => '' ), (array) $atts, 'alx_booking' );
		return render_block( array(
			'blockName'    => self::BLOCK,
			'attrs'        => array( 'calendarId' => absint( $atts['id'] ), 'theme' => sanitize_key( $atts['theme'] ) ),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		) );
	}

	/**
	 * Styles d'affichage disponibles : clé => [ label, css ].
	 * « css » = URL d'une feuille chargée APRÈS style.css (null = styles de base seuls).
	 * Chaque style est une classe .alxb--theme-<clé> qui surcharge les variables et les formes de base.
	 *
	 * Ajouter le style d'un nouveau client, depuis son thème ou une extension :
	 *   add_filter( 'alxb_themes', function ( $themes ) {
	 *       $themes['dupont'] = array( 'label' => 'Dupont', 'css' => get_stylesheet_directory_uri() . '/alx-booking-dupont.css' );
	 *       return $themes;
	 *   } );
	 *
	 * @return array<string, array{label: string, css: ?string}>
	 */
	public static function themes(): array {
		$base   = ALXB_URL . 'blocks/calendrier/themes/';
		$themes = array(
			'charlene' => array( 'label' => 'Les Intérieurs de Charlène', 'css' => null ),
			'alxcomm'  => array( 'label' => 'ALXCOMM', 'css' => $base . 'alxcomm.css' ),
		);
		return (array) apply_filters( 'alxb_themes', $themes );
	}

	/**
	 * Style à afficher : celui demandé (shortcode ou bloc), sinon celui du calendrier, sinon le style par défaut.
	 */
	public static function resolve_theme( string $requested, array $cal ): string {
		$themes = self::themes();
		foreach ( array( $requested, (string) ( $cal['theme'] ?? '' ) ) as $key ) {
			if ( '' !== $key && isset( $themes[ $key ] ) ) {
				return $key;
			}
		}
		return self::DEFAULT_THEME;
	}

	/**
	 * Charge la feuille du style (une seule fois par page, même avec plusieurs calendriers).
	 */
	public static function enqueue_theme( string $key ): void {
		$css = self::themes()[ $key ]['css'] ?? null;
		if ( $css ) {
			wp_enqueue_style( 'alxb-theme-' . $key, $css, array( generate_block_asset_handle( self::BLOCK, 'style' ) ), ALXB_VERSION );
		}
	}

	/**
	 * Listes des calendriers et des styles pour les menus déroulants du bloc dans l'éditeur.
	 */
	public static function editor_data(): void {
		$list = array();
		foreach ( ALXB_Settings::calendars() as $id => $cal ) {
			$list[] = array( 'value' => $id, 'label' => sprintf( '#%d — %s', $id, $cal['name'] ) );
		}
		$themes = array();
		foreach ( self::themes() as $key => $theme ) {
			$themes[] = array( 'value' => $key, 'label' => $theme['label'] );
		}
		wp_add_inline_script(
			generate_block_asset_handle( self::BLOCK, 'editorScript' ),
			'window.alxbCalendars = ' . wp_json_encode( $list ) . '; window.alxbThemes = ' . wp_json_encode( $themes ) . ';',
			'before'
		);
	}

	/**
	 * Aperçu fidèle dans l'éditeur (iframe incluse) : toutes les feuilles de style sont chargées.
	 * Côté visiteurs, seule celle du style affiché est chargée, au rendu du calendrier.
	 */
	public static function editor_styles(): void {
		if ( is_admin() ) {
			foreach ( array_keys( self::themes() ) as $key ) {
				self::enqueue_theme( $key );
			}
		}
	}
}
