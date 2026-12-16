<?php
/**
 * Administration : liste des rendez-vous, fiche, actions, calendriers et leurs réglages.
 *
 *   Rendez-vous › Tous les rendez-vous   liste (filtrable par calendrier et par statut)
 *   Rendez-vous › Calendriers            liste des calendriers + shortcodes + clé Google commune
 *   Rendez-vous › Calendriers › Modifier réglages complets d'un calendrier
 *
 * @package alx_booking
 */

defined( 'ABSPATH' ) || exit;

final class ALXB_Admin {

	const PAGE = 'alxb-calendars';

	const DAYS = array( 1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 7 => 'Dimanche' );

	public static function init(): void {
		$cpt = ALXB_Bookings::CPT;
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_filter( "manage_{$cpt}_posts_columns", array( __CLASS__, 'columns' ) );
		add_action( "manage_{$cpt}_posts_custom_column", array( __CLASS__, 'column' ), 10, 2 );
		add_filter( "manage_edit-{$cpt}_sortable_columns", fn( $c ) => $c + array( 'alxb_when' => 'alxb_when' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'list_query' ) );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'calendar_filter' ) );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_action( 'add_meta_boxes_' . $cpt, array( __CLASS__, 'metaboxes' ) );
		add_action( 'admin_post_alxb_transition', array( __CLASS__, 'do_transition' ) );
		add_action( 'admin_post_alxb_sync', array( __CLASS__, 'do_sync' ) );
		add_action( 'admin_post_alxb_save_calendar', array( __CLASS__, 'save_calendar' ) );
		add_action( 'admin_post_alxb_duplicate_calendar', array( __CLASS__, 'duplicate_calendar' ) );
		add_action( 'admin_post_alxb_delete_calendar', array( __CLASS__, 'delete_calendar' ) );
		add_action( 'admin_post_alxb_save_google', array( __CLASS__, 'save_google' ) );
		add_action( 'admin_post_alxb_test_google', array( __CLASS__, 'test_google' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'views_edit-' . $cpt, array( __CLASS__, 'status_views' ) );
		add_action( 'admin_head', array( __CLASS__, 'css' ) );
		// Tous les RDV sont « privés » par construction : inutile de l'afficher.
		add_filter( 'display_post_states', fn( $states, $post ) => ALXB_Bookings::CPT === $post->post_type ? array() : $states, 10, 2 );
	}

	public static function menu(): void {
		global $menu;
		$pending = ALXB_Bookings::count_pending();
		if ( $pending ) {
			foreach ( $menu as $i => $item ) {
				if ( 'edit.php?post_type=' . ALXB_Bookings::CPT === $item[2] ) {
					$menu[ $i ][0] .= ' <span class="awaiting-mod"><span class="pending-count">' . $pending . '</span></span>'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				}
			}
		}
		add_submenu_page( 'edit.php?post_type=' . ALXB_Bookings::CPT, 'Calendriers de réservation', 'Calendriers', 'manage_options', self::PAGE, array( __CLASS__, 'calendars_page' ) );
	}

	private static function page_url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'edit.php?post_type=' . ALXB_Bookings::CPT . '&page=' . self::PAGE ) );
	}

	private static function shortcode( int $id ): string {
		return '[alx_booking id="' . $id . '"]';
	}

	private static function calendar_name( int $id ): string {
		$cal = ALXB_Settings::calendar( $id );
		return $cal ? $cal['name'] : sprintf( 'Calendrier n°%d (supprimé)', $id );
	}

	/* ------------------------------------------------------------------ */
	/* Liste des rendez-vous                                               */
	/* ------------------------------------------------------------------ */

	public static function columns( array $cols ): array {
		$out = array(
			'cb'           => $cols['cb'],
			'alxb_when'    => 'Date',
			'title'        => 'Client',
			'alxb_type'    => 'Rendez-vous',
			'alxb_contact' => 'Contact',
			'alxb_status'  => 'Statut',
		);
		if ( count( ALXB_Settings::calendars() ) > 1 ) {
			$out = array_slice( $out, 0, 3, true ) + array( 'alxb_cal' => 'Calendrier' ) + array_slice( $out, 3, null, true );
		}
		return $out;
	}

	public static function column( string $col, int $id ): void {
		$b   = ALXB_Bookings::get( $id );
		$cal = ALXB_Settings::calendar( $b['calendar'] );
		switch ( $col ) {
			case 'alxb_when':
				echo '<strong>' . esc_html( ucfirst( wp_date( 'D j M Y', $b['start'] ) ) ) . '</strong><br>' . esc_html( wp_date( 'H:i', $b['start'] ) . ' – ' . wp_date( 'H:i', $b['end'] ) );
				break;
			case 'alxb_cal':
				echo esc_html( self::calendar_name( $b['calendar'] ) );
				break;
			case 'alxb_type':
				$type = $cal ? ALXB_Settings::type( $cal, $b['type'] ) : null;
				$lieu = $cal ? ALXB_Settings::lieu( $cal, $b['lieu'] ) : null;
				echo esc_html( $type['label'] ?? $b['type'] ) . '<br><span class="description">' . esc_html( $lieu['label'] ?? $b['lieu'] ) . ( $b['address'] ? ' — ' . esc_html( $b['address'] ) : '' ) . '</span>';
				break;
			case 'alxb_contact':
				echo '<a href="tel:' . esc_attr( preg_replace( '/[^\d+]/', '', $b['phone'] ) ) . '">' . esc_html( $b['phone'] ) . '</a><br><a href="mailto:' . esc_attr( $b['email'] ) . '">' . esc_html( $b['email'] ) . '</a>';
				break;
			case 'alxb_status':
				echo '<span class="alxb-badge alxb-badge--' . esc_attr( $b['status'] ) . '">' . esc_html( ALXB_Bookings::STATUSES[ $b['status'] ] ?? $b['status'] ) . '</span>';
				break;
		}
	}

	private static function current_filter_calendar(): int {
		return isset( $_GET['alxb_cal'] ) ? absint( $_GET['alxb_cal'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
	}

	/**
	 * Menu déroulant « Tous les calendriers » au-dessus de la liste.
	 */
	public static function calendar_filter( string $post_type ): void {
		$cals = ALXB_Settings::calendars();
		if ( ALXB_Bookings::CPT !== $post_type || count( $cals ) < 2 ) {
			return;
		}
		$current = self::current_filter_calendar();
		echo '<select name="alxb_cal"><option value="0">Tous les calendriers</option>';
		foreach ( $cals as $id => $cal ) {
			echo '<option value="' . (int) $id . '"' . selected( $current, $id, false ) . '>' . esc_html( $cal['name'] ) . '</option>';
		}
		echo '</select>';
		$status = isset( $_GET['alxb_status'] ) ? sanitize_key( $_GET['alxb_status'] ) : ''; // phpcs:ignore
		if ( $status ) {
			echo '<input type="hidden" name="alxb_status" value="' . esc_attr( $status ) . '">';
		}
	}

	public static function list_query( WP_Query $q ): void {
		if ( ! is_admin() || ! $q->is_main_query() || ALXB_Bookings::CPT !== $q->get( 'post_type' ) ) {
			return;
		}
		$meta   = array();
		$status = isset( $_GET['alxb_status'] ) ? sanitize_key( $_GET['alxb_status'] ) : ''; // phpcs:ignore
		if ( $status && isset( ALXB_Bookings::STATUSES[ $status ] ) ) {
			$meta[] = array( 'key' => '_alxb_status', 'value' => $status );
		}
		$cal = self::current_filter_calendar();
		if ( $cal ) {
			$meta[] = ALXB_Bookings::calendar_clause( array( $cal ) );
		}
		if ( $meta ) {
			$q->set( 'meta_query', $meta );
		}
		$sorted_by_user = 'alxb_when' === $q->get( 'orderby' );
		$q->set( 'meta_key', '_alxb_start' );
		$q->set( 'orderby', 'meta_value_num' );
		if ( ! $sorted_by_user ) {
			$q->set( 'order', 'DESC' );
		}
	}

	public static function status_views( array $views ): array {
		$base    = admin_url( 'edit.php?post_type=' . ALXB_Bookings::CPT );
		$cal     = self::current_filter_calendar();
		$base    = $cal ? add_query_arg( 'alxb_cal', $cal, $base ) : $base;
		$current = isset( $_GET['alxb_status'] ) ? sanitize_key( $_GET['alxb_status'] ) : ''; // phpcs:ignore
		$out     = array( 'all' => $views['all'] ?? '' );
		foreach ( array( 'pending', 'confirmed', 'declined', 'cancelled', 'expired' ) as $s ) {
			$out[ $s ] = sprintf( '<a href="%s"%s>%s</a>', esc_url( add_query_arg( 'alxb_status', $s, $base ) ), $current === $s ? ' class="current"' : '', esc_html( ALXB_Bookings::STATUSES[ $s ] ) );
		}
		return $out;
	}

	private static function action_url( int $id, string $to ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=alxb_transition&id=' . $id . '&to=' . $to ), 'alxb_transition_' . $id );
	}

	public static function row_actions( array $actions, WP_Post $post ): array {
		if ( ALXB_Bookings::CPT !== $post->post_type ) {
			return $actions;
		}
		$b   = ALXB_Bookings::get( $post->ID );
		$out = array( 'view' => '<a href="' . esc_url( get_edit_post_link( $post->ID ) ) . '">Voir</a>' );
		if ( 'pending' === $b['status'] ) {
			$out['accept']  = '<a href="' . esc_url( self::action_url( $post->ID, 'confirmed' ) ) . '">Accepter</a>';
			$out['decline'] = '<a href="' . esc_url( self::action_url( $post->ID, 'declined' ) ) . '" onclick="return confirm(\'Refuser cette demande ? Le client sera prévenu.\')">Refuser</a>';
		}
		if ( 'confirmed' === $b['status'] ) {
			$out['cancel'] = '<a href="' . esc_url( self::action_url( $post->ID, 'cancelled' ) ) . '" onclick="return confirm(\'Annuler ce rendez-vous ? Le client sera prévenu.\')">Annuler</a>';
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Fiche d'un rendez-vous                                              */
	/* ------------------------------------------------------------------ */

	public static function metaboxes(): void {
		remove_meta_box( 'submitdiv', ALXB_Bookings::CPT, 'side' );
		add_meta_box( 'alxb_details', 'Détails du rendez-vous', array( __CLASS__, 'box_details' ), ALXB_Bookings::CPT, 'normal', 'high' );
		add_meta_box( 'alxb_actions', 'Statut', array( __CLASS__, 'box_actions' ), ALXB_Bookings::CPT, 'side', 'high' );
		add_meta_box( 'alxb_history', 'Historique', array( __CLASS__, 'box_history' ), ALXB_Bookings::CPT, 'side' );
	}

	public static function box_details( WP_Post $post ): void {
		$b    = ALXB_Bookings::get( $post->ID );
		$cal  = ALXB_Settings::calendar( $b['calendar'] );
		$type = $cal ? ALXB_Settings::type( $cal, $b['type'] ) : null;
		$lieu = $cal ? ALXB_Settings::lieu( $cal, $b['lieu'] ) : null;
		$rows = array(
			'Calendrier'  => esc_html( self::calendar_name( $b['calendar'] ) ),
			'Rendez-vous' => esc_html( $type['label'] ?? $b['type'] ),
			'Date'        => esc_html( ucfirst( wp_date( 'l j F Y, H:i', $b['start'] ) ) . ' – ' . wp_date( 'H:i', $b['end'] ) ),
			'Lieu'        => esc_html( ( $lieu['label'] ?? $b['lieu'] ) ),
			'Adresse'     => esc_html( $b['address'] ),
			'Client'      => esc_html( $b['name'] ),
			'Téléphone'   => '<a href="tel:' . esc_attr( preg_replace( '/[^\d+]/', '', $b['phone'] ) ) . '">' . esc_html( $b['phone'] ) . '</a>',
			'E-mail'      => '<a href="mailto:' . esc_attr( $b['email'] ) . '">' . esc_html( $b['email'] ) . '</a>',
			'Message'     => nl2br( esc_html( $b['message'] ) ),
			'Google'      => $b['event_id'] ? 'Synchronisé ✓' : ( $cal && ALXB_Google::is_configured( $cal ) ? 'Non synchronisé' : 'Agenda non connecté' ),
		);
		echo '<table class="form-table alxb-details"><tbody>';
		foreach ( array_filter( $rows ) as $label => $value ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td>' . $value . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table>';
	}

	public static function box_actions( WP_Post $post ): void {
		$b = ALXB_Bookings::get( $post->ID );
		echo '<p><span class="alxb-badge alxb-badge--' . esc_attr( $b['status'] ) . '">' . esc_html( ALXB_Bookings::STATUSES[ $b['status'] ] ?? '' ) . '</span></p>';
		if ( 'pending' === $b['status'] ) {
			echo '<p><a class="button button-primary button-large" href="' . esc_url( self::action_url( $post->ID, 'confirmed' ) ) . '">Accepter</a> ';
			echo '<a class="button button-large" href="' . esc_url( self::action_url( $post->ID, 'declined' ) ) . '" onclick="return confirm(\'Refuser cette demande ? Le client sera prévenu.\')">Refuser</a></p>';
		} elseif ( 'confirmed' === $b['status'] ) {
			echo '<p><a class="button" href="' . esc_url( self::action_url( $post->ID, 'cancelled' ) ) . '" onclick="return confirm(\'Annuler ce rendez-vous ? Le client sera prévenu.\')">Annuler le rendez-vous</a></p>';
		}
		echo '<p class="description">Le client est prévenu par e-mail à chaque changement, et Google Agenda est mis à jour.</p>';

		// Rendez-vous absent de l'agenda (pris avant la connexion Google).
		if ( '' === $b['event_id'] && in_array( $b['status'], ALXB_Bookings::BLOCKING, true ) ) {
			$cal = ALXB_Settings::calendar( $b['calendar'] );
			if ( $cal && ALXB_Google::is_configured( $cal ) ) {
				$url = wp_nonce_url( admin_url( 'admin-post.php?action=alxb_sync&id=' . $post->ID ), 'alxb_sync_' . $post->ID );
				echo '<p><strong>Absent de Google Agenda.</strong><br><a class="button" href="' . esc_url( $url ) . '">Ajouter à Google Agenda</a></p>';
			} else {
				echo '<p><strong>Absent de Google Agenda</strong> : ce calendrier n\'y est pas relié. <a href="' . esc_url( self::page_url() ) . '">Configurer</a></p>';
			}
		}
	}

	public static function do_sync(): void {
		$id = absint( $_GET['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- vérifié juste après.
		check_admin_referer( 'alxb_sync_' . $id );
		if ( ! current_user_can( 'edit_post', $id ) ) {
			wp_die( 'Action non autorisée.' );
		}
		$result = ALXB_Bookings::sync_event( $id );
		$back   = wp_get_referer() ?: get_edit_post_link( $id, 'url' );
		wp_safe_redirect( add_query_arg( is_wp_error( $result ) ? array( 'alxb_error' => rawurlencode( $result->get_error_message() ) ) : array( 'alxb_done' => 'synced' ), $back ) );
		exit;
	}

	public static function box_history( WP_Post $post ): void {
		echo '<ul style="margin:0">';
		foreach ( array_reverse( ALXB_Bookings::history( $post->ID ) ) as $entry ) {
			echo '<li><span class="description">' . esc_html( wp_date( 'd/m/Y H:i', $entry['time'] ) ) . '</span><br>' . esc_html( $entry['message'] ) . '</li>';
		}
		echo '</ul>';
	}

	public static function do_transition(): void {
		$id = absint( $_GET['id'] ?? 0 );
		$to = sanitize_key( $_GET['to'] ?? '' );
		check_admin_referer( 'alxb_transition_' . $id );
		if ( ! current_user_can( 'edit_post', $id ) ) {
			wp_die( 'Action non autorisée.' );
		}
		$result = ALXB_Bookings::transition( $id, $to, wp_get_current_user()->display_name );
		$back   = wp_get_referer() ?: admin_url( 'edit.php?post_type=' . ALXB_Bookings::CPT );
		wp_safe_redirect( add_query_arg( is_wp_error( $result ) ? array( 'alxb_error' => rawurlencode( $result->get_error_message() ) ) : array( 'alxb_done' => $to ), $back ) );
		exit;
	}

	public static function notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification
		if ( isset( $_GET['alxb_done'] ) ) {
			$labels = array( 'confirmed' => 'Rendez-vous confirmé, le client est prévenu.', 'declined' => 'Demande refusée, le client est prévenu.', 'cancelled' => 'Rendez-vous annulé, le client est prévenu.', 'synced' => 'Rendez-vous ajouté à Google Agenda.' );
			$key    = sanitize_key( $_GET['alxb_done'] );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $labels[ $key ] ?? 'C\'est fait.' ) . '</p></div>';
		}
		if ( isset( $_GET['alxb_error'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( rawurldecode( sanitize_text_field( wp_unslash( $_GET['alxb_error'] ) ) ) ) . '</p></div>';
		}
		if ( isset( $_GET['alxb_saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>Réglages enregistrés.</p></div>';
		}
		if ( isset( $_GET['alxb_deleted'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>Calendrier supprimé. Son shortcode n\'affiche plus rien (sauf un avertissement pour les rédacteurs connectés).</p></div>';
		}
		if ( isset( $_GET['alxb_test'] ) ) {
			$ok = 'ok' === $_GET['alxb_test'];
			echo '<div class="notice notice-' . ( $ok ? 'success' : 'error' ) . '"><p>' . ( $ok ? 'Connexion à Google Agenda réussie ✓' : esc_html( rawurldecode( sanitize_text_field( wp_unslash( $_GET['alxb_msg'] ?? '' ) ) ) ) ) . '</p></div>';
		}
		// phpcs:enable
		self::google_warning();
	}

	/**
	 * Avertissement permanent (écrans Rendez-vous + tableau de bord) tant qu'un calendrier
	 * n'est pas relié à Google Agenda : sans lui, rien n'indique que l'agenda n'est pas alimenté.
	 */
	private static function google_warning(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! current_user_can( 'manage_options' ) || ( ALXB_Bookings::CPT !== $screen->post_type && 'dashboard' !== $screen->id ) ) {
			return;
		}
		$creds   = null !== ALXB_Settings::credentials();
		$missing = array_filter( ALXB_Settings::calendars(), fn( $c ) => '' === trim( (string) $c['calendar_id'] ) );
		if ( $creds && ! $missing ) {
			return;
		}
		$what = ! $creds
			? 'la clé du compte de service Google n\'est pas enregistrée'
			: 'ces calendriers n\'ont pas d\'identifiant d\'agenda : ' . implode( ', ', array_map( fn( $c ) => '« ' . $c['name'] . ' »', $missing ) );
		printf(
			'<div class="notice notice-warning"><p><strong>Google Agenda n\'est pas connecté</strong> : %s. Les rendez-vous restent enregistrés sur le site, mais n\'apparaissent pas dans l\'agenda et les indisponibilités de l\'agenda ne sont pas prises en compte. <a href="%s">Configurer</a></p></div>',
			esc_html( $what ),
			esc_url( self::page_url() )
		);
	}

	/* ------------------------------------------------------------------ */
	/* Calendriers : liste                                                 */
	/* ------------------------------------------------------------------ */

	public static function calendars_page(): void {
		if ( isset( $_GET['edit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::edit_page( absint( $_GET['edit'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$cals  = ALXB_Settings::calendars();
		$const = defined( 'ALX_BOOKING_GOOGLE_CREDENTIALS' );
		$sa    = ALXB_Google::service_email();
		?>
		<div class="wrap alxb-settings">
			<h1 class="wp-heading-inline">Calendriers de réservation</h1>
			<a href="<?php echo esc_url( self::page_url( array( 'edit' => 0 ) ) ); ?>" class="page-title-action">Ajouter un calendrier</a>
			<hr class="wp-header-end">
			<p class="description">Chaque calendrier a ses propres types de rendez-vous, horaires, règles, e-mails et agenda Google. Insérez-le avec son shortcode, ou avec le bloc « Réservation de rendez-vous » (choix du calendrier dans la barre latérale).<br>Les calendriers branchés sur le <strong>même agenda Google</strong> partagent leurs créneaux : pas de double réservation entre eux.</p>

			<table class="widefat striped alxb-cals">
				<thead><tr><th>Calendrier</th><th>Shortcode</th><th>Types de rendez-vous</th><th>Agenda Google</th><th>À venir</th></tr></thead>
				<tbody>
				<?php foreach ( $cals as $id => $cal ) : ?>
					<?php
					$upcoming = ALXB_Bookings::count_upcoming( $id );
					$edit     = self::page_url( array( 'edit' => $id ) );
					$dup      = wp_nonce_url( admin_url( 'admin-post.php?action=alxb_duplicate_calendar&id=' . $id ), 'alxb_duplicate_' . $id );
					$del      = wp_nonce_url( admin_url( 'admin-post.php?action=alxb_delete_calendar&id=' . $id ), 'alxb_delete_' . $id );
					?>
					<tr>
						<td>
							<strong><a class="row-title" href="<?php echo esc_url( $edit ); ?>"><?php echo esc_html( $cal['name'] ); ?></a></strong> <span class="description">#<?php echo (int) $id; ?></span>
							<div class="row-actions">
								<span><a href="<?php echo esc_url( $edit ); ?>">Modifier</a> | </span>
								<span><a href="<?php echo esc_url( $dup ); ?>">Dupliquer</a> | </span>
								<span class="trash"><a href="<?php echo esc_url( $del ); ?>" onclick="return confirm('Supprimer le calendrier « <?php echo esc_js( $cal['name'] ); ?> » ? Ses rendez-vous passés restent dans l\'historique.')">Supprimer</a></span>
							</div>
						</td>
						<td><input type="text" readonly class="alxb-sc" value="<?php echo esc_attr( self::shortcode( $id ) ); ?>" onfocus="this.select()" aria-label="Shortcode du calendrier <?php echo esc_attr( $cal['name'] ); ?>"></td>
						<td><?php echo esc_html( implode( ', ', array_column( (array) $cal['types'], 'label' ) ) ); ?></td>
						<td><?php echo $cal['calendar_id'] ? '<code>' . esc_html( $cal['calendar_id'] ) . '</code>' : '<span class="description">Non connecté</span>'; ?></td>
						<td><?php echo (int) $upcoming; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h2>Connexion Google (commune à tous les calendriers)</h2>
			<p class="description">Un seul compte de service Google suffit : partagez avec lui chaque agenda utilisé, puis indiquez l'identifiant de l'agenda dans chaque calendrier.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="alxb_save_google">
				<?php wp_nonce_field( 'alxb_google' ); ?>
				<table class="form-table">
					<tr><th>Clé du compte de service</th><td>
						<?php if ( $const ) : ?>
							<p>Définie dans <code>wp-config.php</code> (<code>ALX_BOOKING_GOOGLE_CREDENTIALS</code>).</p>
						<?php else : ?>
							<textarea name="credentials" rows="4" class="large-text code" placeholder="<?php echo $sa ? 'Clé enregistrée — collez une nouvelle clé JSON pour la remplacer' : 'Collez ici le contenu du fichier JSON'; ?>"></textarea>
							<p class="description">Plus sûr : placer le fichier JSON hors du dossier public et définir <code>ALX_BOOKING_GOOGLE_CREDENTIALS</code> dans wp-config.php.</p>
						<?php endif; ?>
						<?php if ( $sa ) : ?>
							<p>Compte de service : <code><?php echo esc_html( $sa ); ?></code><br><span class="description">Partagez chaque agenda avec cette adresse, droit « Apporter des modifications aux événements ».</span></p>
						<?php endif; ?>
					</td></tr>
				</table>
				<?php if ( ! $const ) : ?>
					<?php submit_button( 'Enregistrer la clé' ); ?>
				<?php endif; ?>
			</form>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Calendriers : réglages d'un calendrier                              */
	/* ------------------------------------------------------------------ */

	private static function edit_page( int $id ): void {
		$s = $id ? ALXB_Settings::calendar( $id ) : null;
		if ( $id && ! $s ) {
			echo '<div class="wrap"><h1>Calendrier introuvable</h1><p><a href="' . esc_url( self::page_url() ) . '">← Tous les calendriers</a></p></div>';
			return;
		}
		$s     = $s ?? array_replace( ALXB_Settings::defaults(), array( 'id' => 0, 'name' => '' ) );
		$types = array_merge( (array) $s['types'], array( array( 'slug' => '', 'label' => '', 'detail' => '', 'duration' => 60, 'lieux' => array( 'domicile', 'visio' ) ) ) );
		?>
		<div class="wrap alxb-settings">
			<h1><?php echo $id ? 'Calendrier « ' . esc_html( $s['name'] ) . ' »' : 'Nouveau calendrier'; ?></h1>
			<p><a href="<?php echo esc_url( self::page_url() ); ?>">← Tous les calendriers</a></p>
			<?php if ( $id ) : ?>
				<p>Shortcode : <input type="text" readonly class="alxb-sc" value="<?php echo esc_attr( self::shortcode( $id ) ); ?>" onfocus="this.select()" aria-label="Shortcode"></p>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="alxb_save_calendar">
				<input type="hidden" name="id" value="<?php echo (int) $id; ?>">
				<?php wp_nonce_field( 'alxb_calendar_' . $id ); ?>

				<table class="form-table">
					<tr><th><label for="alxb-name">Nom du calendrier</label></th><td><input id="alxb-name" class="regular-text" name="name" value="<?php echo esc_attr( $s['name'] ); ?>" required placeholder="ex. Consultations à domicile"><p class="description">Pour vous repérer dans l'administration (non affiché aux visiteurs).</p></td></tr>
				</table>

				<h2>Types de rendez-vous</h2>
				<p class="description">Laissez le nom vide pour supprimer une ligne. La dernière ligne permet d'en ajouter un.</p>
				<table class="widefat striped alxb-types">
					<thead><tr><th>Nom</th><th>Détail affiché</th><th>Durée (min)</th><th>À domicile</th><th>En visio</th></tr></thead>
					<tbody>
					<?php foreach ( $types as $i => $t ) : ?>
						<tr>
							<td><input type="hidden" name="types[<?php echo (int) $i; ?>][slug]" value="<?php echo esc_attr( $t['slug'] ); ?>"><input class="regular-text" name="types[<?php echo (int) $i; ?>][label]" value="<?php echo esc_attr( $t['label'] ); ?>"></td>
							<td><input class="regular-text" name="types[<?php echo (int) $i; ?>][detail]" value="<?php echo esc_attr( $t['detail'] ); ?>"></td>
							<td><input type="number" min="15" step="5" class="small-text" name="types[<?php echo (int) $i; ?>][duration]" value="<?php echo (int) $t['duration']; ?>"></td>
							<?php foreach ( array( 'domicile', 'visio' ) as $l ) : ?>
								<td><input type="checkbox" name="types[<?php echo (int) $i; ?>][lieux][]" value="<?php echo esc_attr( $l ); ?>" <?php checked( in_array( $l, (array) $t['lieux'], true ) ); ?>></td>
							<?php endforeach; ?>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>

				<h2>Lieux</h2>
				<table class="form-table">
					<?php foreach ( (array) $s['lieux'] as $key => $l ) : ?>
						<tr>
							<th><?php echo 'domicile' === $key ? 'À domicile' : 'À distance'; ?></th>
							<td>
								<label><input type="checkbox" name="lieux[<?php echo esc_attr( $key ); ?>][enabled]" value="1" <?php checked( ! empty( $l['enabled'] ) ); ?>> Proposé</label>
								&nbsp; Libellé <input class="regular-text" name="lieux[<?php echo esc_attr( $key ); ?>][label]" value="<?php echo esc_attr( $l['label'] ); ?>">
								&nbsp; Battement <input type="number" min="0" step="5" class="small-text" name="lieux[<?php echo esc_attr( $key ); ?>][buffer]" value="<?php echo (int) $l['buffer']; ?>"> min
								<?php if ( 'domicile' === $key ) : ?><p class="description">Temps de trajet bloqué avant et après chaque rendez-vous à domicile.</p><?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</table>

				<h2>Horaires d'ouverture</h2>
				<p class="description">Format : <code>09:00-12:00, 14:00-18:00</code>. Vide = fermé. Congés et indisponibilités : bloquez-les simplement dans Google Agenda.</p>
				<table class="form-table">
					<?php foreach ( self::DAYS as $n => $label ) : ?>
						<tr><th><?php echo esc_html( $label ); ?></th><td><input class="regular-text" name="hours[<?php echo (int) $n; ?>]" value="<?php echo esc_attr( $s['hours'][ $n ] ?? '' ); ?>" placeholder="Fermé"></td></tr>
					<?php endforeach; ?>
				</table>

				<h2>Règles</h2>
				<table class="form-table">
					<tr><th>Pas des créneaux</th><td><input type="number" min="5" step="5" class="small-text" name="step" value="<?php echo (int) $s['step']; ?>"> min <p class="description">Écart entre deux heures de début proposées.</p></td></tr>
					<tr><th>Délai minimal</th><td><input type="number" min="0" class="small-text" name="min_notice" value="<?php echo (int) $s['min_notice']; ?>"> heures avant le rendez-vous</td></tr>
					<tr><th>Réservable jusqu'à</th><td><input type="number" min="7" class="small-text" name="horizon" value="<?php echo (int) $s['horizon']; ?>"> jours à l'avance</td></tr>
					<tr><th>Maximum par jour</th><td><input type="number" min="0" class="small-text" name="max_per_day" value="<?php echo (int) $s['max_per_day']; ?>"> rendez-vous <span class="description">(0 = illimité)</span></td></tr>
					<tr><th>Demandes sans réponse</th><td>Libérer le créneau après <input type="number" min="0" class="small-text" name="pending_ttl" value="<?php echo (int) $s['pending_ttl']; ?>"> heures <span class="description">(0 = jamais, la demande reste en attente)</span></td></tr>
				</table>

				<h2>E-mails</h2>
				<table class="form-table">
					<tr><th>Nom affiché</th><td><input class="regular-text" name="pro_name" value="<?php echo esc_attr( $s['pro_name'] ); ?>"></td></tr>
					<tr><th>Notifications à</th><td><input type="email" class="regular-text" name="notify_email" value="<?php echo esc_attr( $s['notify_email'] ); ?>"><p class="description">Reçoit les demandes avec les boutons Accepter / Refuser.</p></td></tr>
					<tr><th>Page de réservation</th><td><?php wp_dropdown_pages( array( 'name' => 'booking_page', 'selected' => (int) $s['booking_page'], 'show_option_none' => '—' ) ); ?> <p class="description">Page où se trouve ce calendrier : lien « Choisir un autre créneau » des e-mails.</p></td></tr>
				</table>

				<h2>Apparence</h2>
				<table class="form-table">
					<tr><th><label for="alxb-theme">Style</label></th><td>
						<select id="alxb-theme" name="theme">
							<?php foreach ( ALXB_Front::themes() as $key => $theme ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( ALXB_Front::resolve_theme( '', $s ), $key ); ?>><?php echo esc_html( $theme['label'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">Style appliqué partout où ce calendrier est inséré. Pour un affichage particulier sur une page : <code>[alx_booking id="<?php echo (int) ( $id ?: 1 ); ?>" theme="alxcomm"]</code>.</p>
					</td></tr>
				</table>

				<h2>Google Agenda</h2>
				<table class="form-table">
					<tr><th>Identifiant de l'agenda</th><td><input class="regular-text" name="calendar_id" value="<?php echo esc_attr( $s['calendar_id'] ); ?>" placeholder="adresse@gmail.com"><p class="description">Pour l'agenda principal : l'adresse Gmail. Sinon : Paramètres de l'agenda › Intégrer l'agenda › ID de l'agenda. La clé du compte de service est commune : <a href="<?php echo esc_url( self::page_url() ); ?>">Calendriers</a>.</p></td></tr>
				</table>

				<?php submit_button( $id ? 'Enregistrer les réglages' : 'Créer le calendrier' ); ?>
			</form>

			<?php if ( $id ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="alxb_test_google">
					<input type="hidden" name="id" value="<?php echo (int) $id; ?>">
					<?php wp_nonce_field( 'alxb_test_google_' . $id ); ?>
					<?php submit_button( 'Tester la connexion à Google Agenda', 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Calendriers : actions                                               */
	/* ------------------------------------------------------------------ */

	private static function require_admin(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Action non autorisée.' );
		}
	}

	public static function save_calendar(): void {
		$id = absint( $_POST['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- vérifié juste après.
		check_admin_referer( 'alxb_calendar_' . $id );
		self::require_admin();
		if ( $id && ! ALXB_Settings::calendar( $id ) ) {
			wp_die( 'Calendrier introuvable.' );
		}
		$in  = wp_unslash( $_POST );
		$old = $id ? ALXB_Settings::calendar( $id ) : ALXB_Settings::defaults();

		$types = array();
		foreach ( (array) ( $in['types'] ?? array() ) as $t ) {
			$label = sanitize_text_field( $t['label'] ?? '' );
			if ( '' === $label ) {
				continue;
			}
			$slug = sanitize_title( $t['slug'] ?? '' ) ?: sanitize_title( $label );
			// Deux types au même slug : le second serait inaccessible (ALXB_Settings::type() renvoie le premier).
			$base = $slug;
			for ( $n = 2; in_array( $slug, array_column( $types, 'slug' ), true ); $n++ ) {
				$slug = $base . '-' . $n;
			}
			$types[] = array(
				'slug'     => $slug,
				'label'    => $label,
				'detail'   => sanitize_text_field( $t['detail'] ?? '' ),
				'duration' => max( 15, absint( $t['duration'] ?? 60 ) ),
				'lieux'    => array_values( array_intersect( array( 'domicile', 'visio' ), (array) ( $t['lieux'] ?? array() ) ) ),
			);
		}

		$lieux = array();
		foreach ( (array) $old['lieux'] as $key => $prev ) {
			$l             = $in['lieux'][ $key ] ?? array();
			$lieux[ $key ] = array(
				'label'   => sanitize_text_field( $l['label'] ?? $prev['label'] ),
				'buffer'  => absint( $l['buffer'] ?? 0 ),
				'enabled' => ! empty( $l['enabled'] ),
			);
		}

		$hours = array();
		for ( $d = 1; $d <= 7; $d++ ) {
			$hours[ $d ] = sanitize_text_field( $in['hours'][ $d ] ?? '' );
		}

		$name = sanitize_text_field( $in['name'] ?? '' );
		$id   = ALXB_Settings::save_calendar( $id, array(
			'name'         => '' !== $name ? $name : 'Calendrier sans nom',
			'types'        => $types ?: ALXB_Settings::defaults()['types'],
			'lieux'        => $lieux,
			'hours'        => $hours,
			'step'         => max( 5, absint( $in['step'] ?? 30 ) ),
			'min_notice'   => absint( $in['min_notice'] ?? 48 ),
			'horizon'      => max( 7, absint( $in['horizon'] ?? 90 ) ),
			'max_per_day'  => absint( $in['max_per_day'] ?? 0 ),
			'pending_ttl'  => absint( $in['pending_ttl'] ?? 0 ),
			'pro_name'     => sanitize_text_field( $in['pro_name'] ?? '' ),
			'notify_email' => sanitize_email( $in['notify_email'] ?? '' ),
			'booking_page' => absint( $in['booking_page'] ?? 0 ),
			'calendar_id'  => trim( sanitize_text_field( $in['calendar_id'] ?? '' ) ),
			'theme'        => ALXB_Front::resolve_theme( sanitize_key( $in['theme'] ?? '' ), array() ),
		) );
		ALXB_Availability::flush_cache();

		wp_safe_redirect( self::page_url( array( 'edit' => $id, 'alxb_saved' => 1 ) ) );
		exit;
	}

	public static function duplicate_calendar(): void {
		$id = absint( $_GET['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- vérifié juste après.
		check_admin_referer( 'alxb_duplicate_' . $id );
		self::require_admin();
		$cal = ALXB_Settings::calendar( $id );
		if ( ! $cal ) {
			wp_die( 'Calendrier introuvable.' );
		}
		$cal['name'] .= ' (copie)';
		$new          = ALXB_Settings::save_calendar( 0, $cal );
		wp_safe_redirect( self::page_url( array( 'edit' => $new, 'alxb_saved' => 1 ) ) );
		exit;
	}

	public static function delete_calendar(): void {
		$id = absint( $_GET['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- vérifié juste après.
		check_admin_referer( 'alxb_delete_' . $id );
		self::require_admin();
		$error = '';
		if ( ! ALXB_Settings::calendar( $id ) ) {
			$error = 'Calendrier introuvable.';
		} elseif ( count( ALXB_Settings::calendars() ) < 2 ) {
			$error = 'Impossible de supprimer le dernier calendrier : modifiez-le plutôt.';
		} elseif ( ( $n = ALXB_Bookings::count_upcoming( $id ) ) > 0 ) { // phpcs:ignore
			$error = sprintf( 'Ce calendrier a encore %d rendez-vous à venir (en attente ou confirmés). Traitez-les ou annulez-les avant de le supprimer.', $n );
		}
		if ( $error ) {
			wp_safe_redirect( self::page_url( array( 'alxb_error' => rawurlencode( $error ) ) ) );
			exit;
		}
		ALXB_Settings::delete_calendar( $id );
		ALXB_Availability::flush_cache();
		wp_safe_redirect( self::page_url( array( 'alxb_deleted' => 1 ) ) );
		exit;
	}

	public static function save_google(): void {
		check_admin_referer( 'alxb_google' );
		self::require_admin();
		$creds = trim( (string) wp_unslash( $_POST['credentials'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- JSON validé ci-dessous.
		if ( '' !== $creds ) {
			$json = json_decode( $creds, true );
			if ( ! is_array( $json ) || empty( $json['client_email'] ) || empty( $json['private_key'] ) ) {
				wp_safe_redirect( self::page_url( array( 'alxb_error' => rawurlencode( 'Clé JSON invalide : elle doit contenir client_email et private_key.' ) ) ) );
				exit;
			}
			update_option( ALXB_Settings::CREDENTIALS, $creds, false );
			delete_transient( 'alxb_google_token' );
			ALXB_Availability::flush_cache();
		}
		wp_safe_redirect( self::page_url( array( 'alxb_saved' => 1 ) ) );
		exit;
	}

	public static function test_google(): void {
		$id = absint( $_POST['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- vérifié juste après.
		check_admin_referer( 'alxb_test_google_' . $id );
		self::require_admin();
		$cal    = ALXB_Settings::calendar( $id );
		$result = $cal ? ALXB_Google::test( (string) $cal['calendar_id'] ) : new WP_Error( 'alxb_404', 'Calendrier introuvable.' );
		$args   = is_wp_error( $result ) ? array( 'alxb_test' => 'ko', 'alxb_msg' => rawurlencode( $result->get_error_message() ) ) : array( 'alxb_test' => 'ok' );
		wp_safe_redirect( self::page_url( array( 'edit' => $id ) + $args ) );
		exit;
	}

	public static function css(): void {
		$screen = get_current_screen();
		if ( ! $screen || ALXB_Bookings::CPT !== $screen->post_type ) {
			return;
		}
		echo '<style>
		.alxb-badge{display:inline-block;padding:2px 10px;border-radius:999px;font-size:12px;font-weight:600;background:#e5e5e5}
		.alxb-badge--pending{background:#fcefc7;color:#7a5b00}
		.alxb-badge--confirmed{background:#dcebd8;color:#2e5a24}
		.alxb-badge--declined,.alxb-badge--cancelled,.alxb-badge--expired{background:#eee;color:#666}
		.alxb-details th{width:140px;padding:8px 10px 8px 0}.alxb-details td{padding:8px 0}
		.alxb-types input.regular-text{width:100%}
		.alxb-cals{margin-top:12px}.alxb-cals .row-actions{left:0}
		.alxb-sc{font-family:Consolas,Monaco,monospace;width:13em;background:#f6f7f7}
		.column-alxb_when{width:150px}.column-alxb_status{width:110px}
		</style>';
	}
}
