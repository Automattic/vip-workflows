/**
 * The stored post, as against the copy of it this editor loaded.
 *
 * A stage agent works on the stored post while the editor stays open on the
 * copy it loaded. When the agent's run ends in this stage, a person makes the
 * next move from that editor, and two questions follow:
 *
 * - Did the run change what the editor would save over? Only then are the
 *   author's unsaved edits edits to an older version. `storedPostChanged`
 *   answers it from the text itself, not from `modified`: a draft's autosave
 *   by its own author is stored as a save, and core then updates the loaded
 *   copy's title, content and excerpt but not its dates, so a date would call
 *   the author's own autosave a change.
 * - When the author gives the edits up, are they gone? `discardPostEdits`
 *   takes them out of the editor, so nothing can save them over the stored
 *   post later.
 *
 * @package
 */

import apiFetch from '@wordpress/api-fetch';
import { store as coreStore } from '@wordpress/core-data';

/** What a save from the editor writes as text, and an autosave keeps in step. */
const TEXT_FIELDS = [ 'title', 'content', 'excerpt' ];

/**
 * A text field's stored form: REST answers `{ raw, rendered }`, the loaded
 * record holds the raw string, and a post type without the field has neither.
 *
 * @param {Object|string|undefined} value The field as either side holds it.
 * @return {string} The raw text.
 */
const rawText = ( value ) =>
	String( ( value && 'object' === typeof value ? value.raw : value ) ?? '' );

/**
 * Whether the stored post's text differs from the copy the editor loaded.
 *
 * Reads the stored post without putting it in the editor's store: received
 * there, it would become the copy the unsaved edits sit on, and the difference
 * this looks for would be gone.
 *
 * @param {Object} registry Data registry (from `useRegistry()`).
 * @param {string} postType Post type slug.
 * @param {number} postId   Post ID.
 * @return {Promise<boolean>} Resolves true when the title, content or excerpt
 *                            was stored anew after the editor's copy was read.
 *                            Rejects when the stored post cannot be read.
 */
export async function storedPostChanged( registry, postType, postId ) {
	const type = await registry
		.resolveSelect( coreStore )
		.getPostType( postType );

	if ( ! type?.rest_base ) {
		throw new Error( `No REST route for post type "${ postType }".` );
	}

	const stored = await apiFetch( {
		path: `/${ type.rest_namespace || 'wp/v2' }/${
			type.rest_base
		}/${ postId }?context=edit&_fields=${ TEXT_FIELDS.join( ',' ) }`,
	} );
	const loaded =
		registry
			.select( coreStore )
			.getRawEntityRecord( 'postType', postType, postId ) || {};

	return TEXT_FIELDS.some(
		( field ) => rawText( stored?.[ field ] ) !== rawText( loaded[ field ] )
	);
}

/**
 * Take the author's unsaved edits to the post out of the editor.
 *
 * Each edited attribute is set back to the value the loaded copy holds; core
 * drops an edit that equals it, which leaves the post with no edits. Kept out
 * of the undo history: this is not a step the author can redo their way back
 * into.
 *
 * @param {Object} registry Data registry (from `useRegistry()`).
 * @param {string} postType Post type slug.
 * @param {number} postId   Post ID.
 */
export function discardPostEdits( registry, postType, postId ) {
	const args = [ 'postType', postType, postId ];
	const core = registry.select( coreStore );
	const edited = Object.keys( core.getEntityRecordEdits( ...args ) || {} );

	if ( ! edited.length ) {
		return;
	}

	const loaded = core.getRawEntityRecord( ...args ) || {};

	registry
		.dispatch( coreStore )
		.editEntityRecord(
			...args,
			Object.fromEntries(
				edited.map( ( key ) => [ key, loaded[ key ] ] )
			),
			{ undoIgnore: true }
		);
}
