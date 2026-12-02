/**
 * JavaScript parts of the Blogging Live entity fields (WordPress 7.2+), keyed
 * by field ID. The serializable parts are registered in EntityFields.php.
 */

const metaFlag = ( key ) => ( {
	getValue: ( { item } ) => !! item.meta?.[ key ],
	setValue: ( { value } ) => ( { meta: { [ key ]: !! value } } ),
	// DataViews shows booleans as "True"/"False" by default.
	render: ( { item } ) =>
		item.meta?.[ key ]
			? window.wp.i18n.__( 'Yes', 'blogging-live' )
			: window.wp.i18n.__( 'No', 'blogging-live' ),
} );

const containerOptions = async () => {
	const { apiFetch, i18n, url } = window.wp;
	const containers = await apiFetch( {
		path: url.addQueryArgs( '/wp/v2/blogging_live', {
			per_page: 100,
			status: [ 'publish', 'draft', 'pending', 'private', 'future' ],
			orderby: 'modified',
			order: 'desc',
			context: 'edit',
			_fields: [ 'id', 'title' ],
		} ),
	} );

	return [
		{
			value: 0,
			label: i18n.__( 'Select a Blogging Live', 'blogging-live' ),
		},
	].concat(
		containers.map( ( container ) => ( {
			value: container.id,
			label:
				container.title?.raw ||
				container.title?.rendered ||
				`#${ container.id }`,
		} ) )
	);
};

export default {
	blogging_live_parent: {
		getValue: ( { item } ) => Number( item.blogging_live_parent || 0 ),
		setValue: ( { value } ) => ( {
			blogging_live_parent: Number( value ) || 0,
		} ),
		getElements: containerOptions,
	},
	blogging_live_is_pinned: metaFlag( '_blogging_live_is_pinned' ),
	blogging_live_is_key_event: metaFlag( '_blogging_live_is_key_event' ),
	blogging_live_enabled: metaFlag( '_blogging_live_enabled' ),
};
