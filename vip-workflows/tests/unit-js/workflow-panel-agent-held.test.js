/**
 * The Workflow panel on a move held at the publish boundary.
 *
 * An agent's route into a publishing stage is held unless the sequence opts
 * in. The run stops in place, and the move it chose is a person's to make: the
 * panel says so, the rail offers the stage's routed moves with the held one
 * marked, and Run again and Go back stay beside them without leading.
 *
 * @package
 */

import { render, screen, waitFor } from './helpers/render-wp-component';
import apiFetch from '@wordpress/api-fetch';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/editor', () => ( { store: 'core/editor' } ) );
jest.mock( '@wordpress/edit-post', () => ( { store: 'core/edit-post' } ) );
jest.mock( '@wordpress/notices', () => ( { store: 'core/notices' } ) );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

import { createReduxStore, register } from '@wordpress/data';

register(
	createReduxStore( 'core', {
		reducer: ( state = {} ) => state,
		selectors: { getEntityRecord: () => null },
		actions: { invalidateResolution: () => ( { type: 'NOOP' } ) },
	} )
);

register(
	createReduxStore( 'core/notices', {
		reducer: ( state = {} ) => state,
		actions: {
			createSuccessNotice: () => ( { type: 'NOOP' } ),
			createErrorNotice: () => ( { type: 'NOOP' } ),
			removeNotice: () => ( { type: 'NOOP' } ),
		},
	} )
);

register(
	createReduxStore( 'core/editor', {
		reducer: ( state = {} ) => state,
		selectors: {
			isEditorPanelRemoved: () => false,
			isEditorPanelEnabled: () => true,
			getEditedPostAttribute: () => 'draft',
			getCurrentPostAttribute: () => 'draft',
			getCurrentPostId: () => 42,
			isEditedPostDirty: () => false,
			isSavingPost: () => false,
		},
		actions: { savePost: () => ( { type: 'NOOP' } ) },
	} )
);

import { seedEditorStore } from './helpers/editor-store';
import { WorkflowPanel } from '../../src/editor/components/WorkflowPanel';
import { TransitionFlow } from '../../src/editor/components/TransitionFlow';

const STATUS_PATH = '/vip-workflows/v1/workflow/post/42/status';

const HOLD_MESSAGE =
	'The agent run completed, but attempted to publish this post. AI stages are not permitted to publish.';

const heldStatus = ( agentJob = {} ) => ( {
	has_workflow: true,
	sequence: { id: 1, name: 'AI Flow' },
	current: {
		key: 'ai_desk',
		label: 'AI Desk',
		color: '#666',
		is_terminal: false,
		agent: {
			ability_id: 'test/desk-agent',
			routing: { pass: 'live', fail: 'review' },
		},
	},
	all_statuses: [],
	transitions: [
		{
			to: 'live',
			label: 'Publish',
			status_info: { key: 'live', label: 'Live', status: 'publish' },
		},
		{
			to: 'review',
			label: 'Send to review',
			status_info: { key: 'review', label: 'Review', status: 'pending' },
		},
	],
	agent_pending: false,
	agent_job: {
		status: 'failed',
		error: HOLD_MESSAGE,
		can_rerun: true,
		revert_to: { key: 'drafting', label: 'Drafting' },
		held: { to: 'live', label: 'Live', outcome: 'pass' },
		...agentJob,
	},
	can_remove: false,
} );

/**
 * Render the panel against a status payload.
 *
 * @param {Object} payload Status payload the panel reads.
 */
async function renderPanel( payload ) {
	apiFetch.mockImplementation( ( request ) =>
		Promise.resolve( request.path === STATUS_PATH ? payload : [] )
	);

	render(
		<>
			<TransitionFlow />
			<WorkflowPanel />
		</>
	);

	await waitFor( () =>
		expect( screen.getByText( HOLD_MESSAGE ) ).toBeInTheDocument()
	);
}

describe( 'WorkflowPanel on a move held at the publish boundary', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		seedEditorStore();
	} );

	it( 'says the move is a person’s, not that the agent could not finish', async () => {
		await renderPanel( heldStatus() );

		expect(
			screen.getByText( 'The AI agent’s move needs a person.' )
		).toBeInTheDocument();
		expect(
			screen.queryByText( 'The AI agent could not finish.' )
		).not.toBeInTheDocument();
	} );

	// The held move is in everyone's payload; the transitions are filtered for
	// the reader. Someone the Publish move's role rule leaves out sees no
	// marked move, so the title must not read as if they were the person.
	it( 'says the move needs a person with permission to someone who cannot make it', async () => {
		const status = heldStatus();
		await renderPanel( {
			...status,
			transitions: status.transitions.filter(
				( transition ) => 'live' !== transition.to
			),
		} );

		expect(
			screen.getByText(
				'The AI agent’s move needs a person with permission.'
			)
		).toBeInTheDocument();
		expect(
			screen.queryByText( 'The AI agent’s move needs a person.' )
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Publish' } )
		).not.toBeInTheDocument();
	} );

	it( 'offers the held move, marked, beside the stage’s other route', async () => {
		await renderPanel( heldStatus() );

		const held = screen.getByRole( 'button', { name: 'Publish' } );
		expect( held ).toBeEnabled();
		expect(
			held.querySelector( '.vip-workflows-rail__outcome--pass' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Send to review' } )
		).toBeEnabled();
	} );

	it( 'keeps Run again and Go back, without either leading', async () => {
		await renderPanel( heldStatus() );

		expect(
			screen.getByRole( 'button', { name: 'Run again' } )
		).toHaveClass( 'is-secondary' );
		expect(
			screen.getByRole( 'button', { name: 'Go back to Drafting' } )
		).toHaveClass( 'is-secondary' );
	} );

	it( 'still leads with Run again on a failure that holds no move', async () => {
		await renderPanel( heldStatus( { held: undefined } ) );

		expect(
			screen.getByText( 'The AI agent could not finish.' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Run again' } )
		).toHaveClass( 'is-primary' );
	} );
} );
