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
		const result = await response.json();
		status.textContent = result.message || form.dataset.error;
		if ( response.ok ) {
			form.reset();
		}
	} catch ( error ) {
		status.textContent = form.dataset.error;
	}
	button.disabled = false;
} );
