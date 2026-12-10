/**
 * Deleting a stage from the editor's own controls asks first.
 *
 * A stage can be deleted from the canvas (its right-click menu and the
 * keyboard, pinned in `graph-canvas-menus.test.js`), from its own panel, and
 * from the sequence's Stages list. The editor has no undo, so the panel and the
 * list ask the same question the canvas asks, and delete only on a yes.
 *
 * @package
 */

import { act, fireEvent, screen, within } from './helpers/render-wp-component';

import {
	canvas,
	renderSequenceEditor,
	resetCanvas,
	settle,
} from './helpers/sequence-editor';

jest.mock( '@wordpress/api-fetch' );
jest.mock(
	'../../src/admin/components/graph/GraphCanvas',
	() => require( './helpers/graph-canvas-stub' ).GraphCanvasStub
);

const STAGES = [
	{
		key: 'draft',
		label: 'Draft',
		color: '#C36EFF',
		status: 'draft',
		region_entry: true,
		transitions: [ { to: 'review', label: 'Send to review' } ],
	},
	{
		key: 'review',
		label: 'Review',
		color: '#3858E9',
		status: 'draft',
		transitions: [ { to: 'published', label: 'Publish' } ],
	},
	{
		key: 'published',
		label: 'Published',
		color: '#00A32A',
		status: 'publish',
		region_entry: true,
		is_terminal: true,
		transitions: [],
	},
];

const stageKeys = () => canvas().stages.map( ( stage ) => stage.key );

const renderEditor = () =>
	renderSequenceEditor( {
		mode: 'workflow',
		config: {
			statuses: STAGES,
			post_types: [ 'post' ],
			settings: {},
			metadata_fields: [],
		},
	} );

const question = () =>
	screen.getByRole( 'dialog', { name: 'Delete this stage?' } );

async function answer( name ) {
	fireEvent.click( within( question() ).getByRole( 'button', { name } ) );
	await settle();
}

beforeEach( () => {
	window.location.hash = '';
	resetCanvas();
} );

afterEach( () => {
	jest.clearAllMocks();
} );

describe( 'the stage panel’s Delete stage', () => {
	async function pressDeleteStage() {
		await renderEditor();
		await act( async () => canvas().onSelectNode( 'review' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Delete stage' } )
		);
		await settle();
	}

	it( 'asks first, in the words the canvas menu uses', async () => {
		await pressDeleteStage();

		expect(
			within( question() ).getByText( 'This can’t be undone.' )
		).toBeInTheDocument();
		expect( stageKeys() ).toEqual( [ 'draft', 'review', 'published' ] );
	} );

	it( 'keeps the stage when the delete is cancelled', async () => {
		await pressDeleteStage();
		await answer( 'Cancel' );

		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect( stageKeys() ).toEqual( [ 'draft', 'review', 'published' ] );
	} );

	it( 'deletes the stage once confirmed', async () => {
		await pressDeleteStage();
		await answer( 'Delete' );

		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect( stageKeys() ).toEqual( [ 'draft', 'published' ] );
	} );
} );

describe( 'the Stages list’s Remove stage', () => {
	async function pressRemoveReview() {
		await renderEditor();
		// One Remove per stage, in the order the stages are listed.
		fireEvent.click(
			screen.getAllByRole( 'button', { name: 'Remove stage' } )[ 1 ]
		);
		await settle();
	}

	it( 'asks first, and keeps the stage when cancelled', async () => {
		await pressRemoveReview();

		expect( question() ).toBeInTheDocument();
		expect( stageKeys() ).toEqual( [ 'draft', 'review', 'published' ] );

		await answer( 'Cancel' );
		expect( stageKeys() ).toEqual( [ 'draft', 'review', 'published' ] );
	} );

	it( 'deletes the stage once confirmed', async () => {
		await pressRemoveReview();
		await answer( 'Delete' );

		expect( stageKeys() ).toEqual( [ 'draft', 'published' ] );
	} );
} );

// The canvas asks for its own menu and for the keyboard, so what it hands back
// is a confirmed delete: asking again here would be a second question.
describe( 'a delete the canvas already confirmed', () => {
	it( 'is not asked about again', async () => {
		await renderEditor();
		await act( async () => canvas().onDeleteNode( 'review' ) );

		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect( stageKeys() ).toEqual( [ 'draft', 'published' ] );
	} );
} );
