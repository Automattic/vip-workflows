/**
 * The Workflow panel's note from a stage agent.
 *
 * An agent that sends a post back leaves its reason as the move's comment, and
 * only the history showed it. The panel now carries it for as long as the
 * agent's move is the post's last one, so whoever opens the panel reads why
 * the post is at this stage without opening the history.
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
			createInfoNotice: () => ( { type: 'NOOP' } ),
			createWarningNotice: () => ( { type: 'NOOP' } ),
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

const REASON =
	'The edit was larger than a copy edit: it changed 19% of the words (limit 15%). Nothing was written; review the post and copy-edit it by hand.';

const statusWith = ( agentNote ) => ( {
	has_workflow: true,
	sequence: { id: 1, name: 'AI Flow' },
	current: {
		key: 'drafting',
		label: 'Drafting',
		color: '#666',
		is_terminal: false,
	},
	all_statuses: [],
	transitions: [
		{
			to: 'copy_desk',
			label: 'Send to copy desk',
			status_info: { key: 'copy_desk', label: 'Copy desk' },
		},
	],
	agent_pending: false,
	agent_job: null,
	agent_note: agentNote,
	can_remove: false,
} );

/**
 * Render the panel against a status payload and wait for its transitions.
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
		expect(
			screen.getByRole( 'button', { name: 'Send to copy desk' } )
		).toBeInTheDocument()
	);
}

describe( 'WorkflowPanel note from a stage agent', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		seedEditorStore();
	} );

	it( 'says which agent moved the post here, and why', async () => {
		await renderPanel(
			statusWith( {
				ability_id: 'workflow-agent-copy-edit/copy-edit',
				label: 'Copy edit',
				outcome: 'fail',
				from_label: 'Copy desk',
				comment: REASON,
				created_at: '2026-12-03 12:00:00',
			} )
		);

		const note = document.querySelector(
			'.vip-workflows-panel__agent-note'
		);
		expect( note ).toBeInTheDocument();
		expect( note ).toHaveTextContent( 'Copy edit moved this post here.' );
		expect( note ).toHaveTextContent( REASON );
	} );

	it( 'names no agent it cannot name', async () => {
		await renderPanel(
			statusWith( {
				ability_id: 'gone/agent',
				label: '',
				outcome: '',
				from_label: 'Copy desk',
				comment: REASON,
				created_at: '2026-12-03 12:00:00',
			} )
		);

		expect(
			screen.getByText( 'An AI agent moved this post here.' )
		).toBeInTheDocument();
	} );

	it( 'shows no note when the post’s last move was not an agent’s', async () => {
		await renderPanel( statusWith( null ) );

		expect(
			document.querySelector( '.vip-workflows-panel__agent-note' )
		).not.toBeInTheDocument();
	} );
} );
