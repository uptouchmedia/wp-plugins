( function ( wp ) {
	const el = wp.element.createElement;
	const { useSelect, useDispatch } = wp.data;
	const { TextControl, Button } = wp.components;

	function Panel() {
		const { id, meta, saving } = useSelect( ( select ) => {
			const editor = select( 'core/editor' );
			return {
				id: editor.getCurrentPostId(),
				meta: editor.getEditedPostAttribute( 'meta' ) || {},
				saving: editor.isSavingPost(),
			};
		}, [] );
		const { editPost, savePost } = useDispatch( 'core/editor' );

		const review = async () => {
			await savePost();
			// Stay here if the save failed; the editor shows why.
			if ( ! wp.data.select( 'core/editor' ).didPostSaveRequestFail() ) {
				window.location.href = window.updpEditor.reviewUrl + id;
			}
		};

		return el( wp.editor.PluginPostStatusInfo, null, el( 'div', { style: { width: '100%' } },
			window.updpEditor.state === 'sent' && el( 'p', null, el( 'strong', null, 'This newsletter was sent. Changes made here do not reach anyone.' ) ),
			window.updpEditor.state === 'scheduled' && el( 'p', null, el( 'strong', null, 'This newsletter is scheduled. To change it, cancel the schedule first.' ) ),
			el( 'p', null, 'The title is the email subject.' ),
			el( TextControl, {
				label: 'Preview text',
				help: 'Shown after the subject in most inboxes.',
				value: meta._updp_preview || '',
				onChange: ( value ) => editPost( { meta: { _updp_preview: value } } ),
				__nextHasNoMarginBottom: true, __next40pxDefaultSize: true,
			} ),
			el( 'p', null, 'To greet people by name, type {{{contact.first_name|there}}} in the text.' ),
			el( Button, { variant: 'primary', onClick: review, disabled: saving, isBusy: saving }, 'Save and review' )
		) );
	}
	wp.plugins.registerPlugin( 'updp', { render: Panel, icon: null } );
} )( window.wp );
