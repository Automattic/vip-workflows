/**
 * The stored post, as against the copy the editor loaded.
 *
 * `storedPostChanged` decides whether an agent's run changed what a save from
 * the editor would write over; `discardPostEdits` takes unsaved edits out of
 * the editor. Both talk to core-data, which is an ES module Jest cannot load,
 * so the registry here is a stand-in that answers as core-data does: the
 * loaded record with raw text, REST with `{ raw, rendered }`.
 *
 * @package
 */

import apiFetch from '@wordpress/api-fetch';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );

import {
	discardPostEdits,
	storedPostChanged,
} from '../../src/editor/stored-post';

const LOADED = {
	id: 42,
	title: 'Budget vote',
	content: '<!-- wp:paragraph --><p>Draft.</p><!-- /wp:paragraph -->',
	excerpt: '',
	modified_gmt: '2026-01-05T10:00:00',
};

const stored = ( fields = {} ) => ( {
	title: { raw: LOADED.title, rendered: LOADED.title },
	content: { raw: LOADED.content, rendered: '<p>Draft.</p>' },
	excerpt: { raw: LOADED.excerpt, rendered: '' },
	...fields,
} );

/**
 * A registry that answers for one post the way core-data does.
 *
 * @param {Object}  options          Options.
 * @param {Object}  options.loaded   The record the editor loaded, raw.
 * @param {Object}  options.edits    The author's unsaved edits.
 * @param {?Object} options.postType The post type object, or null for none.
 * @return {Object} The registry, and the spy its edits go to.
 */
function fakeRegistry( {
	loaded = LOADED,
	edits = {},
	postType = { rest_base: 'posts', rest_namespace: 'wp/v2' },
} = {} ) {
	const editEntityRecord = jest.fn();
	return {
		editEntityRecord,
		registry: {
			select: () => ( {
				getRawEntityRecord: () => loaded,
				getEntityRecordEdits: () => edits,
			} ),
			resolveSelect: () => ( {
				getPostType: () => Promise.resolve( postType ),
			} ),
			dispatch: () => ( { editEntityRecord } ),
		},
	};
}

beforeEach( () => {
	apiFetch.mockReset();
} );

describe( 'storedPostChanged', () => {
	it( 'reads the stored text from the post type’s own route, and nothing else', async () => {
		apiFetch.mockResolvedValue( stored() );
		const { registry } = fakeRegistry( {
			postType: { rest_base: 'stories', rest_namespace: 'newsroom/v1' },
		} );

		await storedPostChanged( registry, 'story', 42 );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/newsroom/v1/stories/42?context=edit&_fields=title,content,excerpt',
		} );
	} );

	it( 'says no when the stored text is the text the editor loaded', async () => {
		apiFetch.mockResolvedValue( stored() );
		const { registry } = fakeRegistry();

		await expect( storedPostChanged( registry, 'post', 42 ) ).resolves.toBe(
			false
		);
	} );

	it.each( [
		[ 'title', { title: { raw: 'Budget vote passes' } } ],
		[
			'content',
			{
				content: {
					raw: '<!-- wp:paragraph {"metadata":{"noteId":7}} --><p>Draft.</p><!-- /wp:paragraph -->',
				},
			},
		],
		[ 'excerpt', { excerpt: { raw: 'The council voted.' } } ],
	] )( 'says yes when the stored %s is new', async ( _field, change ) => {
		apiFetch.mockResolvedValue( stored( change ) );
		const { registry } = fakeRegistry();

		await expect( storedPostChanged( registry, 'post', 42 ) ).resolves.toBe(
			true
		);
	} );

	// A draft's autosave by its own author is stored as a save. Core then
	// updates the loaded copy's text but not its dates, so the dates differ
	// while nothing an agent wrote is at stake.
	it( 'does not take a newer date alone for a change', async () => {
		apiFetch.mockResolvedValue(
			stored( { modified_gmt: '2026-01-05T10:07:00' } )
		);
		const { registry } = fakeRegistry();

		await expect( storedPostChanged( registry, 'post', 42 ) ).resolves.toBe(
			false
		);
	} );

	// A post type without an excerpt has the field on neither side.
	it( 'treats a field the post type does not have as unchanged', async () => {
		const { excerpt, ...loaded } = LOADED;
		apiFetch.mockResolvedValue( {
			title: stored().title,
			content: stored().content,
		} );
		const { registry } = fakeRegistry( { loaded } );

		expect( excerpt ).toBe( '' );
		await expect( storedPostChanged( registry, 'page', 42 ) ).resolves.toBe(
			false
		);
	} );

	it( 'rejects when the stored post cannot be read', async () => {
		apiFetch.mockRejectedValue( new Error( 'offline' ) );
		const { registry } = fakeRegistry();

		await expect(
			storedPostChanged( registry, 'post', 42 )
		).rejects.toThrow( 'offline' );
	} );

	it( 'rejects for a post type with no REST route, without a request', async () => {
		const { registry } = fakeRegistry( { postType: null } );

		await expect(
			storedPostChanged( registry, 'ghost', 42 )
		).rejects.toThrow( 'No REST route for post type "ghost".' );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );
} );

describe( 'discardPostEdits', () => {
	it( 'sets every edited attribute back to the loaded copy’s value', () => {
		const { registry, editEntityRecord } = fakeRegistry( {
			edits: {
				title: 'Budget vote, updated',
				content: () => 'serialized on demand',
				// Core keeps the parsed blocks as an edit of their own; the
				// loaded record has none, so `undefined` is what clears it.
				blocks: [ { name: 'core/paragraph' } ],
			},
		} );

		discardPostEdits( registry, 'post', 42 );

		expect( editEntityRecord ).toHaveBeenCalledTimes( 1 );
		expect( editEntityRecord ).toHaveBeenCalledWith(
			'postType',
			'post',
			42,
			{
				title: LOADED.title,
				content: LOADED.content,
				blocks: undefined,
			},
			{ undoIgnore: true }
		);
	} );

	it( 'leaves the excerpt, which was not edited, out of it', () => {
		const { registry, editEntityRecord } = fakeRegistry( {
			edits: { title: 'Budget vote, updated' },
		} );

		discardPostEdits( registry, 'post', 42 );

		expect( Object.keys( editEntityRecord.mock.calls[ 0 ][ 3 ] ) ).toEqual(
			[ 'title' ]
		);
	} );

	it( 'does nothing when there are no edits', () => {
		const { registry, editEntityRecord } = fakeRegistry();

		discardPostEdits( registry, 'post', 42 );

		expect( editEntityRecord ).not.toHaveBeenCalled();
	} );
} );
