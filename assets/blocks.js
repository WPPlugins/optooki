/* Optooki blocks for the block editor: no build step, plain wp.* globals. */
( function ( wp ) {
	if ( ! wp || ! wp.blocks ) {
		return;
	}
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var be = wp.blockEditor;
	var c = wp.components;
	var data = window.optookiBlocks || { services: [], categories: {} };

	var logo = el(
		'svg',
		{ viewBox: '0 0 24 24', width: 24, height: 24, fill: 'none', stroke: 'currentColor', strokeWidth: 2, strokeLinecap: 'round', strokeLinejoin: 'round' },
		el( 'path', { d: 'M12 2a10 10 0 1 0 10 10 4 4 0 0 1-5-5 4 4 0 0 1-5-5' } ),
		el( 'path', { d: 'M8.5 8.5v.01' } ),
		el( 'path', { d: 'M16 15.5v.01' } ),
		el( 'path', { d: 'M12 12v.01' } ),
		el( 'path', { d: 'M11 17v.01' } ),
		el( 'path', { d: 'M7 14v.01' } )
	);

	wp.blocks.registerBlockType( 'optooki/preferences-button', {
		title: __( 'Manage cookies button', 'optooki' ),
		description: __( 'Button that opens the cookie preferences of the Optooki banner.', 'optooki' ),
		icon: logo,
		edit: function ( props ) {
			var a = props.attributes;
			var blockProps = be.useBlockProps( { className: 'optooki-preferences wp-element-button' } );
			return el(
				wp.element.Fragment,
				null,
				el(
					be.BlockControls,
					null,
					el( be.AlignmentControl, {
						value: a.textAlign,
						onChange: function ( v ) {
							props.setAttributes( { textAlign: v || '' } );
						},
					} )
				),
				el(
					'div',
					{ style: a.textAlign ? { textAlign: a.textAlign } : undefined },
					el( be.RichText, Object.assign( {}, blockProps, {
						tagName: 'span',
						value: a.label,
						placeholder: __( 'Manage cookies', 'optooki' ),
						allowedFormats: [],
						withoutInteractiveFormatting: true,
						onChange: function ( v ) {
							props.setAttributes( { label: v } );
						},
					} ) )
				)
			);
		},
		save: function () {
			return null;
		},
	} );

	wp.blocks.registerBlockType( 'optooki/cookie-list', {
		title: __( 'Cookie list', 'optooki' ),
		description: __( 'Table of the cookies of the site by category, kept up to date from your Optooki dashboard. For your cookie policy.', 'optooki' ),
		icon: logo,
		edit: function () {
			var blockProps = be.useBlockProps( { className: 'optooki-cookie-list-preview' } );
			var groups = {};
			( data.services || [] ).forEach( function ( s ) {
				( groups[ s.category ] = groups[ s.category ] || [] ).push( s );
			} );
			var keys = Object.keys( groups );
			var body = keys.length
				? el(
					'div',
					{ className: 'optooki-cookie-list-preview__groups' },
					keys.map( function ( k ) {
						return el(
							'div',
							{ key: k, className: 'optooki-cookie-list-preview__group' },
							el( 'strong', null, ( data.categories && data.categories[ k ] ) || k ),
							el(
								'ul',
								null,
								groups[ k ].map( function ( s ) {
									return el( 'li', { key: s.id }, s.name );
								} )
							)
						);
					} )
				)
				: el( 'p', null, __( 'Declare your services in the Optooki dashboard: they show up here.', 'optooki' ) );
			return el(
				'div',
				blockProps,
				el(
					c.Placeholder,
					{
						icon: logo,
						label: __( 'Cookie list', 'optooki' ),
						instructions: __( 'On the site, the banner fills this place with the table of cookies, in the visitor\'s language. Preview of the declared services:', 'optooki' ),
					},
					body
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
