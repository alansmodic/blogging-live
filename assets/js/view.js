/**
 * Blogging Live reader updates, built on the Interactivity API.
 *
 * The server renders every entry and adds the directives to the container
 * (see Frontend::add_directives()), so theme template overrides keep working
 * as long as they keep the plugin's class names. Reactive state lives in the
 * container's context: the pending-updates button, the load-older button, the
 * status label, and the status message. Entry markup is server-rendered HTML,
 * so entries are inserted into the feed directly; nothing in the feed or the
 * pinned section carries directives, so hydration never re-renders them.
 */
import { store, getContext, getElement, getConfig } from '@wordpress/interactivity';

// Pages that are not live yet check for a status change at this slower pace.
const SCHEDULED_INTERVAL = 60000;

const config = () => getConfig( 'blogging-live' ) || {};
const strings = () => config().strings || {};

/**
 * Per-container state that is not rendered: timers, queues, and nodes.
 *
 * @type {WeakMap<Element, Object>}
 */
const instances = new WeakMap();

const request = async ( url ) => {
	const headers = { Accept: 'application/json' };
	const { nonce } = config();
	if ( nonce ) {
		headers[ 'X-WP-Nonce' ] = nonce;
	}

	const response = await fetch( url, { credentials: 'same-origin', headers } );

	if ( ! response.ok ) {
		throw new Error(
			`Blogging Live request failed with status ${ response.status }`
		);
	}

	return response.json();
};

const addQuery = ( endpoint, params ) => {
	const url = new URL( endpoint, window.location.href );
	Object.entries( params ).forEach( ( [ key, value ] ) => {
		if ( value ) {
			url.searchParams.set( key, value );
		}
	} );
	return url.toString();
};

/**
 * Parse server-rendered entry markup into elements. Scripts inserted through
 * HTML parsing never run, so they are recreated to let embeds initialize.
 *
 * Security: this markup is the same server-rendered the_content output the
 * page itself prints, so re-running its scripts grants nothing new. Script
 * tags only survive saving for users with unfiltered_html; everyone else's
 * entry content is filtered by kses before it reaches this feed.
 *
 * @param {string} html Entry markup.
 * @return {Element[]} Parsed elements.
 */
const toElements = ( html ) => {
	const template = document.createElement( 'template' );
	template.innerHTML = html;
	template.content.querySelectorAll( 'script' ).forEach( ( original ) => {
		const script = document.createElement( 'script' );
		Array.from( original.attributes ).forEach( ( attribute ) =>
			script.setAttribute( attribute.name, attribute.value )
		);
		script.textContent = original.textContent;
		original.replaceWith( script );
	} );
	return Array.from( template.content.children );
};

// Common embed libraries skip content added after they first ran.
const processEmbeds = ( elements ) => {
	elements.forEach( ( element ) => {
		window.twttr?.widgets?.load?.( element );
	} );
	window.instgrm?.Embeds?.process?.();
};

const dispatch = ( instance, name, detail ) =>
	instance.root.dispatchEvent( new CustomEvent( name, { detail } ) );

const pendingLabel = ( count ) =>
	count === 1
		? strings().oneNewUpdate || '1 new update'
		: ( strings().manyNewUpdates || '%d new updates' ).replace(
				'%d',
				count
		  );

const setPending = ( instance, pending ) => {
	instance.pending = pending;
	instance.context.pendingCount = pending.length;
	instance.context.pendingLabel = pending.length
		? pendingLabel( pending.length )
		: '';
};

const feedEntry = ( instance, id ) =>
	instance.entriesNode.querySelector( `[data-entry-id="${ id }"]` );

const pinnedEntry = ( instance, id ) =>
	instance.pinnedNode?.querySelector( `[data-entry-id="${ id }"]` );

const removeEmptyMessage = ( instance ) =>
	instance.root.querySelector( '.blogging-live__empty' )?.remove();

const syncPinned = ( instance, entry ) => {
	const { pinnedNode, pinnedLimit } = instance;
	if ( ! pinnedNode || ! pinnedLimit ) {
		return;
	}

	const current = pinnedEntry( instance, entry.id );
	if ( ! entry.is_pinned || ! entry.pinned_html ) {
		current?.remove();
	} else {
		const elements = toElements( entry.pinned_html );
		if ( current ) {
			current.replaceWith( ...elements );
		} else {
			pinnedNode.prepend( ...elements );
		}
		processEmbeds( elements );
		Array.from( pinnedNode.children )
			.slice( pinnedLimit )
			.forEach( ( extra ) => extra.remove() );
	}
	pinnedNode.hidden = ! pinnedNode.children.length;
};

const applyUpdates = ( instance, updated = [] ) => {
	const changedIds = [];
	const pending = [ ...instance.pending ];

	updated.forEach( ( entry ) => {
		const queued = pending.findIndex( ( item ) => item.id === entry.id );
		if ( queued !== -1 ) {
			pending[ queued ] = entry;
			return;
		}

		const current = feedEntry( instance, entry.id );
		if ( current ) {
			const elements = toElements( entry.html );
			current.replaceWith( ...elements );
			processEmbeds( elements );
			changedIds.push( entry.id );
		}
		syncPinned( instance, entry );
	} );

	setPending( instance, pending );

	if ( changedIds.length ) {
		dispatch( instance, 'blogging-live:entries-updated', {
			ids: changedIds,
		} );
	}
};

const applyRemovals = ( instance, removed = [] ) => {
	const removedIds = removed.filter(
		( id ) =>
			feedEntry( instance, id ) ||
			pinnedEntry( instance, id ) ||
			instance.pending.some( ( item ) => item.id === id )
	);
	removedIds.forEach( ( id ) => {
		feedEntry( instance, id )?.remove();
		pinnedEntry( instance, id )?.remove();
		instance.seen.delete( id );
	} );
	setPending(
		instance,
		instance.pending.filter( ( item ) => ! removed.includes( item.id ) )
	);
	if ( instance.pinnedNode ) {
		instance.pinnedNode.hidden = ! instance.pinnedNode.children.length;
	}

	if ( removedIds.length ) {
		dispatch( instance, 'blogging-live:entries-removed', {
			ids: removedIds,
		} );
	}
};

const schedule = ( instance ) => {
	window.clearTimeout( instance.timer );
	instance.timer = null;

	const { status } = instance.context;
	if ( status === 'ended' || document.hidden ) {
		return;
	}

	instance.timer = window.setTimeout(
		() => poll( instance ),
		status === 'live' ? instance.liveInterval : SCHEDULED_INTERVAL
	);
};

const poll = async ( instance ) => {
	const { root, context } = instance;

	if ( instance.busy ) {
		schedule( instance );
		return;
	}
	instance.busy = true;

	try {
		const data = await request(
			addQuery( instance.endpoint, {
				after: root.dataset.latestCursor,
				since: root.dataset.serverTime,
				per_page: 50,
			} )
		);
		const received =
			data.order === 'desc' ? [ ...data.entries ].reverse() : data.entries;
		const fresh = received.filter(
			( entry ) => ! instance.seen.has( entry.id )
		);
		fresh.forEach( ( entry ) => {
			instance.seen.add( entry.id );
			syncPinned( instance, entry );
		} );
		setPending( instance, instance.pending.concat( fresh ) );

		applyUpdates( instance, data.updated );
		applyRemovals( instance, data.removed );

		if ( data.status && data.status !== context.status ) {
			context.status = data.status;
			if ( data.status_label ) {
				context.statusLabel = data.status_label;
			}
		}

		if ( data.server_time ) {
			root.dataset.serverTime = data.server_time;
		}
		if ( data.newest_cursor ) {
			root.dataset.latestCursor = data.newest_cursor;
		}
		if ( ! root.dataset.oldestCursor && data.oldest_cursor ) {
			root.dataset.oldestCursor = data.oldest_cursor;
		}
		if ( ! instance.entriesNode.querySelector( '[data-entry-id]' ) ) {
			context.olderHidden = ! data.has_more;
		}
	} catch ( error ) {
		dispatch( instance, 'blogging-live:error', error );
	} finally {
		instance.busy = false;
		schedule( instance );
	}
};

const loadOlder = async ( instance ) => {
	const { root, context } = instance;

	if ( instance.busy || ! root.dataset.oldestCursor ) {
		return;
	}
	instance.busy = true;
	context.loading = true;
	context.message = strings().loading || 'Loading updates…';

	try {
		const data = await request(
			addQuery( instance.endpoint, { before: root.dataset.oldestCursor } )
		);
		const older = data.entries.filter(
			( entry ) => ! instance.seen.has( entry.id )
		);
		older.forEach( ( entry ) => instance.seen.add( entry.id ) );
		removeEmptyMessage( instance );

		const elements = older.flatMap( ( entry ) => toElements( entry.html ) );
		if ( instance.order === 'asc' ) {
			instance.entriesNode.prepend( ...elements.reverse() );
		} else {
			instance.entriesNode.append( ...elements );
		}
		processEmbeds( elements );

		if ( data.oldest_cursor ) {
			root.dataset.oldestCursor = data.oldest_cursor;
		}
		context.olderHidden = ! data.has_more;
		context.message = older.length
			? ''
			: strings().none || 'No additional updates.';
		dispatch( instance, 'blogging-live:entries-added', {
			ids: older.map( ( entry ) => entry.id ),
		} );
	} catch ( error ) {
		context.message =
			strings().error || 'Updates could not be loaded. Please try again.';
		dispatch( instance, 'blogging-live:error', error );
	} finally {
		context.loading = false;
		instance.busy = false;
	}
};

const instanceFor = ( element ) =>
	instances.get( element.closest( '.blogging-live' ) );

store( 'blogging-live', {
	actions: {
		showPending() {
			const instance = instanceFor( getElement().ref );
			if ( ! instance ) {
				return;
			}

			removeEmptyMessage( instance );
			const added = [];
			instance.pending.forEach( ( entry ) => {
				const elements = toElements( entry.html );
				if ( instance.order === 'desc' ) {
					instance.entriesNode.prepend( ...elements );
				} else {
					instance.entriesNode.append( ...elements );
				}
				elements.forEach( ( element ) => {
					element.classList.add( 'blogging-live-entry--new' );
					added.push( element );
				} );
			} );
			processEmbeds( added );

			const addedIds = instance.pending.map( ( entry ) => entry.id );
			setPending( instance, [] );
			dispatch( instance, 'blogging-live:entries-added', {
				ids: addedIds,
			} );
		},
		loadOlder() {
			const instance = instanceFor( getElement().ref );
			if ( instance ) {
				loadOlder( instance );
			}
		},
	},
	callbacks: {
		start() {
			const root = getElement().ref;
			const entriesNode = root.querySelector( '.blogging-live__entries' );
			if ( ! root.dataset.endpoint || ! entriesNode ) {
				return;
			}

			const instance = {
				root,
				context: getContext(),
				entriesNode,
				pinnedNode: root.querySelector( '.blogging-live__pinned' ),
				endpoint: root.dataset.endpoint,
				order: root.dataset.order || 'desc',
				pinnedLimit: Number( root.dataset.pinnedLimit || 0 ),
				liveInterval:
					Math.max( 5, Number( root.dataset.refresh || 15 ) ) * 1000,
				// Only entries in the feed count as seen: the pinned section can
				// hold older entries that still need to load into the feed later.
				seen: new Set(
					Array.from(
						entriesNode.querySelectorAll( '[data-entry-id]' )
					).map( ( entry ) => Number( entry.dataset.entryId ) )
				),
				pending: [],
				busy: false,
				timer: null,
			};
			instances.set( root, instance );
			schedule( instance );

			return () => {
				window.clearTimeout( instance.timer );
				instances.delete( root );
			};
		},
		syncStatus() {
			const { status } = getContext();
			const { ref: root } = getElement();
			const instance = instances.get( root );
			const previous = root.dataset.status;

			if ( ! instance || status === previous ) {
				return;
			}

			root.classList.remove( `blogging-live--${ previous }` );
			root.classList.add( `blogging-live--${ status }` );
			root.dataset.status = status;
			dispatch( instance, 'blogging-live:status-changed', { status } );
			// A scheduled event that goes live polls faster; an ended one stops.
			schedule( instance );
		},
		// Pause in background tabs and catch up as soon as the reader returns.
		onVisibilityChange() {
			const instance = instances.get( getElement().ref );
			if ( ! instance ) {
				return;
			}

			if ( document.hidden ) {
				window.clearTimeout( instance.timer );
				instance.timer = null;
			} else if ( instance.context.status !== 'ended' ) {
				poll( instance );
			}
		},
	},
} );
