( function () {
	const root = document.getElementById( 'updp-import' );
	const post = async ( action, fields = {} ) => {
		const body = new FormData();
		Object.entries( { action, _ajax_nonce: root.dataset.nonce, ...fields } ).forEach( ( [ key, value ] ) => body.append( key, value ) );
		const response = await fetch( root.dataset.ajax, { method: 'POST', body } );
		if ( response.status === 403 ) {
			window.location.reload(); // Signed out, or the page has been open for a day.
		}
		return response.json();
	};

	// Choosing a file: read its first part, and offer the columns.
	const file = document.getElementById( 'updp-csv' );
	if ( file ) {
		const PART = 65536;
		const problem = document.getElementById( 'updp-problem' );
		const columns = document.getElementById( 'updp-columns' );
		const selects = [ 'email', 'name', 'status' ].map( ( key ) => [ key, document.getElementById( 'updp-' + key ) ] );
		const show = ( on ) => {
			columns.hidden = ! on;
			// Without a choice made here, the server works out the columns itself.
			selects.forEach( ( [ , select ] ) => ( select.disabled = ! on ) );
		};
		const row = ( cells, tag ) => {
			const tr = document.createElement( 'tr' );
			cells.forEach( ( text ) => {
				const cell = document.createElement( tag );
				cell.textContent = text;
				tr.append( cell );
			} );
			return tr;
		};
		const inspect = async () => {
			const chosen = file.files[ 0 ];
			show( false );
			problem.textContent = '';
			if ( ! chosen ) {
				return;
			}
			if ( chosen.size > Number( file.dataset.max ) ) {
				problem.textContent = file.dataset.tooLarge;
				file.value = '';
				return;
			}
			let result;
			try {
				result = await post( 'updp_import_preview', { part: chosen.slice( 0, PART ), partial: chosen.size > PART ? '1' : '' } );
			} catch ( error ) {
				return; // The upload still works.
			}
			if ( chosen !== file.files[ 0 ] ) {
				return;
			}
			if ( ! result.success ) {
				problem.textContent = result.data || '';
				return;
			}
			const seen = result.data;
			selects.forEach( ( [ key, select ] ) => {
				select.replaceChildren();
				if ( key !== 'email' ) {
					select.add( new Option( select.dataset.none, '-1' ) );
				}
				seen.columns.forEach( ( label, index ) => select.add( new Option( label, index ) ) );
				select.value = String( seen[ key ] );
			} );
			document.getElementById( 'updp-first-word' ).checked = seen.first_word;
			document.getElementById( 'updp-sample' ).replaceChildren( row( seen.columns, 'th' ), ...seen.rows.map( ( cells ) => row( cells, 'td' ) ) );
			show( true );
		};
		file.addEventListener( 'change', inspect );
		if ( file.files.length ) {
			inspect(); // Chosen before this script ran, or kept by the browser on a reload.
		}
	}

	// A running import: keep it going, and show how far it is.
	if ( root.dataset.state === 'running' ) {
		const wait = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) );
		( async () => {
			for ( ;; ) {
				let pause = 500;
				try {
					const { data } = await post( 'updp_import_step' );
					if ( data.state !== 'running' ) {
						window.location.reload();
						return;
					}
					document.getElementById( 'updp-progress' ).innerHTML = data.html; // Built and escaped by the plugin.
					document.getElementById( 'updp-error' ).textContent = data.error;
					pause = data.error ? 15000 : pause;
				} catch ( error ) {
					pause = 15000;
				}
				await wait( pause );
			}
		} )();
	}
} )();
