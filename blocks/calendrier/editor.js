/* Éditeur : choix du calendrier (barre latérale) + aperçu serveur. Les réglages sont dans Rendez-vous › Calendriers. */
( function ( wp ) {
	const el = wp.element.createElement;
	const { InspectorControls, useBlockProps } = wp.blockEditor;
	const { PanelBody, SelectControl } = wp.components;
	const calendars = window.alxbCalendars || [];
	const themes = window.alxbThemes || [];

	wp.blocks.registerBlockType( 'alx-booking/calendrier', {
		edit: function ( props ) {
			const id = props.attributes.calendarId || 0;
			const theme = props.attributes.theme || '';
			const sc = '[alx_booking' + ( id ? ' id="' + id + '"' : '' ) + ( theme ? ' theme="' + theme + '"' : '' ) + ']';
			return el(
				'div',
				useBlockProps(),
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: 'Calendrier' },
						el( SelectControl, {
							label: 'Calendrier affiché',
							value: String( id ),
							options: [ { value: '0', label: 'Par défaut (le plus ancien)' } ].concat(
								calendars.map( ( c ) => ( { value: String( c.value ), label: c.label } ) )
							),
							onChange: ( v ) => props.setAttributes( { calendarId: parseInt( v, 10 ) || 0 } ),
						} ),
						el( SelectControl, {
							label: 'Style',
							value: theme,
							options: [ { value: '', label: 'Celui du calendrier' } ].concat(
								themes.map( ( t ) => ( { value: t.value, label: t.label } ) )
							),
							onChange: ( v ) => props.setAttributes( { theme: v } ),
							help: 'Équivaut au shortcode ' + sc + '.',
						} )
					)
				),
				el( wp.serverSideRender, { block: 'alx-booking/calendrier', attributes: props.attributes } )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
