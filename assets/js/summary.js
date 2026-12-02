( () => {
	'use strict';

	const { __ } = wp.i18n;
	const button = document.querySelector( '.blogging-live-summary__generate' );
	const field = document.getElementById( 'blogging-live-summary' );
	const status = document.querySelector( '.blogging-live-summary__status' );

	if ( ! button || ! field ) {
		return;
	}

	button.hidden = false;
	button.addEventListener( 'click', async () => {
		button.disabled = true;
		status.textContent = __( 'Generating summary…', 'blogging-live' );

		try {
			// The editor saves the summary with the post, so it is not saved here.
			const result = await wp.apiFetch( {
				path: '/wp-abilities/v1/abilities/blogging-live/generate-summary/run',
				method: 'POST',
				data: {
					input: { id: Number( button.dataset.id ), save: false },
				},
			} );
			field.value = result.summary;
			status.textContent = __(
				'Summary generated. Review it, then update the Blogging Live to save it.',
				'blogging-live'
			);
		} catch ( error ) {
			status.textContent =
				error?.message ||
				__( 'The summary could not be generated.', 'blogging-live' );
		} finally {
			button.disabled = false;
		}
	} );
} )();
