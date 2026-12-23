( function ( wp ) {
	const el = wp.element.createElement;
	const { InspectorControls, useBlockProps } = wp.blockEditor;
	const { PanelBody, TextControl, ToggleControl, Disabled } = wp.components;

	wp.blocks.registerBlockType( 'uptouch/newsletter-form', {
		edit( { attributes, setAttributes } ) {
			const text = ( key, label, placeholder ) => el( TextControl, {
				label, placeholder, value: attributes[ key ],
				onChange: ( value ) => setAttributes( { [ key ]: value } ),
				__nextHasNoMarginBottom: true, __next40pxDefaultSize: true,
			} );
			return el( 'div', useBlockProps(),
				el( InspectorControls, null,
					el( PanelBody, { title: 'Form' },
						text( 'heading', 'Heading' ),
						text( 'text', 'Text' ),
						text( 'button', 'Button label', 'Subscribe' ),
						el( ToggleControl, {
							label: 'Ask for first name',
							checked: attributes.name !== 'no',
							onChange: ( on ) => setAttributes( { name: on ? 'yes' : 'no' } ),
							__nextHasNoMarginBottom: true,
						} )
					)
				),
				el( Disabled, null, el( wp.serverSideRender, { block: 'uptouch/newsletter-form', attributes } ) )
			);
		},
		save: () => null,
	} );
} )( window.wp );
