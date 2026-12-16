/**
 * Calendrier de réservation — comportement front.
 * Sans dépendance. Disponibilités réelles via /wp-json/alx-booking/v1/slots.
 */
( function () {
	const MOIS = [ 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre' ];
	const JOURS = [ 'dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi' ];
	const pad = ( n ) => String( n ).padStart( 2, '0' );
	const monthKey = ( d ) => `${ d.getFullYear() }-${ pad( d.getMonth() + 1 ) }`;

	function init( root ) {
		const cfg = JSON.parse( root.dataset.alxb );
		const $ = ( sel ) => root.querySelector( sel );
		const $$ = ( sel ) => [ ...root.querySelectorAll( sel ) ];

		const form = $( '.alxb__widget' );
		const grid = $( '.alxb-cal__grid' );
		const monthLabel = $( '.alxb-cal__month' );
		const status = $( '.alxb-cal__status' );
		const prev = $( '[data-nav="-1"]' );
		const next = $( '[data-nav="1"]' );
		const hint = $( '.alxb__hint' );
		const slotsWrap = $( '.alxb__slots-wrap' );
		const slotsBox = $( '.alxb__slots' );
		const dayLabel = $( '.alxb__day' );
		const recap = $( '.alxb__recap' );
		const error = $( '.alxb__error' );
		const submit = form.querySelector( '[type="submit"]' );
		const done = $( '.alxb__done' );

		const today = new Date();
		const first = new Date( today.getFullYear(), today.getMonth(), 1 );
		const maxOffset = Math.max( 0, Math.ceil( cfg.horizon / 30 ) );
		const openedAt = Date.now();
		const cache = new Map();

		const st = {
			type: cfg.types[ 0 ]?.slug,
			lieu: null,
			offset: 0,
			days: {},
			date: null,
			time: null,
			loading: false,
		};

		const typeCfg = () => cfg.types.find( ( t ) => t.slug === st.type );
		const lieuLabel = () => cfg.lieux.find( ( l ) => l.key === st.lieu )?.label || '';
		const typeLabel = () => typeCfg()?.label || '';

		/* ----- Étape 1 : type + lieu ----- */
		const syncLieux = () => {
			const allowed = typeCfg()?.lieux || [];
			$$( '[data-lieu]' ).forEach( ( b ) => {
				const ok = allowed.includes( b.dataset.lieu );
				b.hidden = ! ok;
				if ( ! ok && st.lieu === b.dataset.lieu ) st.lieu = null;
			} );
			if ( ! st.lieu ) st.lieu = $$( '[data-lieu]' ).find( ( b ) => ! b.hidden )?.dataset.lieu;
			$$( '[data-lieu]' ).forEach( ( b ) => b.setAttribute( 'aria-pressed', String( b.dataset.lieu === st.lieu ) ) );
			$$( '[data-show-for]' ).forEach( ( f ) => {
				const show = f.dataset.showFor === st.lieu;
				f.hidden = ! show;
				f.querySelector( 'input' ).required = show;
			} );
		};

		$$( '[data-type]' ).forEach( ( b ) =>
			b.addEventListener( 'click', () => {
				st.type = b.dataset.type;
				$$( '[data-type]' ).forEach( ( o ) => o.setAttribute( 'aria-pressed', String( o === b ) ) );
				syncLieux();
				load();
			} )
		);
		$$( '[data-lieu]' ).forEach( ( b ) =>
			b.addEventListener( 'click', () => {
				st.lieu = b.dataset.lieu;
				syncLieux();
				load();
			} )
		);

		/* ----- Étape 2 : calendrier ----- */
		const currentMonth = () => new Date( first.getFullYear(), first.getMonth() + st.offset, 1 );

		const cacheKey = ( m ) => `${ st.type }|${ st.lieu }|${ m }`;
		// Créneaux du jour choisi, même s'il appartient à un autre mois que celui affiché.
		const slotsOf = ( date ) => ( cache.get( cacheKey( date.slice( 0, 7 ) ) ) || {} )[ date ] || [];
		let seq = 0;

		async function load() {
			const m = monthKey( currentMonth() );
			const key = cacheKey( m );
			const mine = ++seq;
			st.loading = true;
			renderCal();
			let days = {};
			let msg = '';
			try {
				if ( ! cache.has( key ) ) {
					const url = `${ cfg.rest }/slots?calendar=${ cfg.calendar || 0 }&type=${ encodeURIComponent( st.type ) }&lieu=${ encodeURIComponent( st.lieu ) }&month=${ m }`;
					const res = await fetch( url, { headers: { Accept: 'application/json' } } );
					const json = await res.json();
					if ( ! res.ok ) throw new Error( json.message || 'Erreur' );
					cache.set( key, json.days || {} );
				}
				days = cache.get( key );
				msg = Object.keys( days ).length ? '' : 'Aucun créneau disponible ce mois-ci.';
			} catch ( e ) {
				msg = 'Le calendrier est momentanément indisponible. Merci de nous contacter par téléphone ou par e-mail.';
			}
			// Une requête plus récente a été lancée entre-temps (clics rapides) : on ignore celle-ci.
			if ( mine !== seq ) return;
			st.days = days;
			status.textContent = msg;
			st.loading = false;
			// La date choisie n'est plus disponible avec ces critères : on la retire.
			// Une date d'un autre mois reste choisie quand on feuillette le calendrier.
			if ( st.date ) {
				const list = slotsOf( st.date );
				if ( ! list.length ) st.date = null;
				if ( ! list.includes( st.time ) ) st.time = null;
			}
			renderCal();
			renderSlots();
			renderRecap();
		}

		function renderCal() {
			const d = currentMonth();
			const y = d.getFullYear();
			const m = d.getMonth();
			const label = `${ MOIS[ m ] } ${ y }`;
			monthLabel.textContent = label.charAt( 0 ).toUpperCase() + label.slice( 1 );
			prev.disabled = st.offset <= 0;
			next.disabled = st.offset >= maxOffset;
			grid.setAttribute( 'aria-busy', String( st.loading ) );
			grid.classList.toggle( 'is-loading', st.loading );

			const lead = ( d.getDay() + 6 ) % 7;
			const dim = new Date( y, m + 1, 0 ).getDate();
			const frag = document.createDocumentFragment();
			for ( let i = 0; i < lead; i++ ) frag.appendChild( document.createElement( 'span' ) );
			for ( let day = 1; day <= dim; day++ ) {
				const key = `${ y }-${ pad( m + 1 ) }-${ pad( day ) }`;
				const open = ! st.loading && ( st.days[ key ] || [] ).length > 0;
				const b = document.createElement( 'button' );
				b.type = 'button';
				b.className = 'alxb-day';
				b.textContent = day;
				b.disabled = ! open;
				b.setAttribute( 'aria-pressed', String( key === st.date ) );
				b.setAttribute( 'aria-label', `${ JOURS[ new Date( y, m, day ).getDay() ] } ${ day } ${ MOIS[ m ] }${ open ? '' : ', indisponible' }` );
				b.addEventListener( 'click', () => {
					st.date = key;
					st.time = null;
					renderCal();
					renderSlots();
					renderRecap();
					slotsBox.querySelector( 'button' )?.focus();
				} );
				frag.appendChild( b );
			}
			grid.replaceChildren( frag );
		}

		prev.addEventListener( 'click', () => {
			st.offset = Math.max( 0, st.offset - 1 );
			load();
		} );
		next.addEventListener( 'click', () => {
			st.offset = Math.min( maxOffset, st.offset + 1 );
			load();
		} );

		/* ----- Étape 3 : horaire + coordonnées ----- */
		const longDate = ( key ) => {
			const [ y, m, d ] = key.split( '-' ).map( Number );
			const label = `${ JOURS[ new Date( y, m - 1, d ).getDay() ] } ${ d } ${ MOIS[ m - 1 ] }`;
			return label.charAt( 0 ).toUpperCase() + label.slice( 1 );
		};

		function renderSlots() {
			hint.hidden = !! st.date;
			slotsWrap.hidden = ! st.date;
			if ( ! st.date ) return;
			dayLabel.textContent = longDate( st.date );
			slotsBox.replaceChildren(
				...slotsOf( st.date ).map( ( t ) => {
					const b = document.createElement( 'button' );
					b.type = 'button';
					b.className = 'alxb-slot';
					b.textContent = t;
					b.setAttribute( 'aria-pressed', String( t === st.time ) );
					b.addEventListener( 'click', () => {
						st.time = t;
						renderSlots();
						renderRecap();
					} );
					return b;
				} )
			);
		}

		function renderRecap() {
			const ready = !! ( st.date && st.time );
			recap.textContent = ready
				? `${ typeLabel() }, ${ longDate( st.date ).toLowerCase() } à ${ st.time }, ${ lieuLabel().toLowerCase() }.`
				: 'Choisissez une date puis un horaire pour confirmer.';
			submit.disabled = ! ready;
		}

		/* ----- Envoi ----- */
		const showError = ( msg ) => {
			error.textContent = msg;
			error.hidden = ! msg;
		};

		form.addEventListener( 'submit', async ( e ) => {
			e.preventDefault();
			showError( '' );
			form.querySelectorAll( '[aria-invalid]' ).forEach( ( f ) => f.removeAttribute( 'aria-invalid' ) );
			if ( ! form.checkValidity() ) {
				const bad = form.querySelector( ':invalid' );
				bad.setAttribute( 'aria-invalid', 'true' );
				bad.focus();
				showError( bad.type === 'checkbox' ? 'Merci d\'accepter l\'utilisation de vos informations.' : 'Merci de compléter les champs requis.' );
				return;
			}
			const fd = new FormData( form );
			const payload = {
				calendar: cfg.calendar || 0,
				type: st.type,
				lieu: st.lieu,
				date: st.date,
				time: st.time,
				name: fd.get( 'name' ),
				email: fd.get( 'email' ),
				phone: fd.get( 'phone' ),
				address: st.lieu === 'domicile' ? fd.get( 'address' ) : '',
				message: fd.get( 'message' ),
				consent: fd.get( 'consent' ) ? 1 : 0,
				website: fd.get( 'website' ),
				elapsed: Date.now() - openedAt,
			};

			submit.disabled = true;
			submit.classList.add( 'is-loading' );
			try {
				const res = await fetch( `${ cfg.rest }/book`, {
					method: 'POST',
					headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
					body: JSON.stringify( payload ),
				} );
				const json = await res.json();
				if ( ! res.ok ) {
					const fields = json.data?.fields || {};
					Object.keys( fields ).forEach( ( name ) => form.querySelector( `[name="${ name }"]` )?.setAttribute( 'aria-invalid', 'true' ) );
					showError( Object.values( fields )[ 0 ] || json.message || 'Une erreur est survenue.' );
					if ( res.status === 409 ) {
						cache.clear();
						st.time = null;
						load();
					}
					return;
				}
				root.querySelector( '.alxb__done-recap' ).textContent = recap.textContent;
				form.hidden = true;
				done.hidden = false;
				done.focus();
				done.scrollIntoView( { block: 'center', behavior: 'smooth' } );
			} catch ( err ) {
				showError( 'Connexion impossible. Vérifiez votre réseau puis réessayez.' );
			} finally {
				submit.classList.remove( 'is-loading' );
				renderRecap();
			}
		} );

		root.querySelector( '[data-restart]' ).addEventListener( 'click', () => {
			cache.clear();
			st.date = null;
			st.time = null;
			form.reset();
			done.hidden = true;
			form.hidden = false;
			syncLieux();
			load();
		} );

		syncLieux();
		load();
	}

	const boot = () => document.querySelectorAll( '.alxb[data-alxb]' ).forEach( init );
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
