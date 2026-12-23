document.addEventListener( 'submit', async ( event ) => {
	const form = event.target;
	if ( ! form.matches || ! form.matches( '.updp-form' ) ) {
		return;
	}
	event.preventDefault();
	const button = form.querySelector( 'button' );
	const status = form.querySelector( '.updp-status' );
	const data = Object.fromEntries( new FormData( form ) );
	data.source = location.origin + location.pathname;
	button.disabled = true;
	status.textContent = '';
	try {
		const response = await fetch( form.dataset.endpoint, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( data ),
		} );
		const result = await response.json().catch( () => ( {} ) );
		if ( typeof result.subscribed !== 'boolean' ) {
			// Not our reply: a security plugin or firewall blocks the REST API. Submit the plain way.
			HTMLFormElement.prototype.submit.call( form );
			return;
		}
		status.textContent = result.message;
		if ( result.subscribed ) {
			form.reset();
		}
	} catch ( error ) {
		status.textContent = form.dataset.error;
	}
	button.disabled = false;
} );
