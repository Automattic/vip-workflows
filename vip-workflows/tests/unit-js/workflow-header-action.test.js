/**
 * The workflow split button in the editor header.
 *
 * The main half runs the stage's primary transition — the first in authored
 * order, under the author's label — through the same flow as the sidebar rail;
 * the arrow opens the rail. Core's Publish button is hidden only where it
 * could do nothing but fail, and only while this button is on screen to stand
 * in for it.
 *
 * @package
 */

import {
	render,
	screen,
	waitFor,
	act,
	fireEvent,
} from './helpers/render-wp-component';
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

// See workflow-panel-publish-confirm.test.js for why these are stubbed: ESM-only
// deps the components name but do not otherwise exercise.
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/editor', () => require( './helpers/editor-package' ) );
jest.mock( '@wordpress/edit-post', () => ( { store: 'core/edit-post' } ) );
jest.mock( '@wordpress/notices', () => ( { store: 'core/notices' } ) );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

// The stored post is read through core-data, which is stubbed above. Whether
// an agent's run changed it is each test's to say; the reading itself is
// pinned in stored-post.test.js.
jest.mock( '../../src/editor/stored-post', () => ( {
	storedPostChanged: jest.fn(),
	discardPostEdits: jest.fn(),
} ) );

import { createReduxStore, dispatch, register, select } from '@wordpress/data';
import { SlotFillProvider, Slot } from '@wordpress/components';

const NO_META = {};
const POST_ONE_CAN_PUBLISH = { _links: { 'wp:action-publish': [ {} ] } };
const POST_ONE_CANNOT_PUBLISH = { _links: {} };

/**
 * What core's editor store reports about the post, as far as the header and
 * the flow ask. Real state rather than module variables: both subscribe to it,
 * so a test that changes what core says has to reach them the way core would.
 */
const CORE_EDITOR = {
	currentPostId: 42,
	savedStatus: 'draft',
	editedStatus: 'draft',
	published: false,
	canPublish: true,
	otherEntitiesDirty: false,
	dirty: false,
	// Core replaces its edits object on every edit; a new object is an edit.
	edits: {},
	saveable: true,
	saveFailed: false,
	saving: false,
	savingLocked: false,
};

const savePost = jest.fn( () => ( { dispatch: editor } ) => {
	editor.setCoreEditor( { dirty: false } );
} );

register(
	createReduxStore( 'core', {
		reducer: ( state = {} ) => state,
		selectors: { getEntityRecord: () => null },
		actions: { invalidateResolution: () => ( { type: 'NOOP' } ) },
	} )
);

register(
	createReduxStore( 'core/editor', {
		reducer: ( state = CORE_EDITOR, action ) =>
			'SET_CORE_EDITOR' === action.type
				? { ...state, ...action.patch }
				: state,
		selectors: {
			// The Summary panel and the Workflow panel are both on screen.
			isEditorPanelRemoved: () => false,
			isEditorPanelEnabled: () => true,
			getEditedPostAttribute: ( state, attribute ) =>
				'meta' === attribute ? NO_META : state.editedStatus,
			getCurrentPostAttribute: ( state ) => state.savedStatus,
			getCurrentPostId: ( state ) => state.currentPostId,
			getCurrentPost: ( state ) =>
				state.canPublish
					? POST_ONE_CAN_PUBLISH
					: POST_ONE_CANNOT_PUBLISH,
			isCurrentPostPublished: ( state ) => state.published,
			hasNonPostEntityChanges: ( state ) => state.otherEntitiesDirty,
			isEditedPostDirty: ( state ) => state.dirty,
			getPostEdits: ( state ) => state.edits,
			isEditedPostSaveable: ( state ) => state.saveable,
			didPostSaveRequestFail: ( state ) => state.saveFailed,
			isSavingPost: ( state ) => state.saving,
			isPostSavingLocked: ( state ) => state.savingLocked,
		},
		actions: {
			setCoreEditor: ( patch ) => ( { type: 'SET_CORE_EDITOR', patch } ),
			savePost,
		},
	} )
);

/**
 * Change what core's editor store reports.
 *
 * @param {Object} patch Fields of CORE_EDITOR to replace.
 */
function setCoreEditor( patch ) {
	dispatch( 'core/editor' ).setCoreEditor( patch );
}

const createErrorNotice = jest.fn( () => ( { type: 'NOOP' } ) );
const createInfoNotice = jest.fn( () => ( { type: 'NOOP' } ) );
const removeNotice = jest.fn( () => ( { type: 'NOOP' } ) );

register(
	createReduxStore( 'core/notices', {
		reducer: ( state = {} ) => state,
		actions: {
			createSuccessNotice: () => ( { type: 'NOOP' } ),
			createErrorNotice,
			createInfoNotice,
			removeNotice,
		},
	} )
);

import {
	STORE_NAME,
	seedEditorStore,
	setHasMetaBoxes,
} from './helpers/editor-store';
import {
	WorkflowHeaderAction,
	REPLACES_PUBLISH_CLASS,
} from '../../src/editor/components/WorkflowHeaderAction';
import { TransitionFlow } from '../../src/editor/components/TransitionFlow';
import {
	discardPostEdits,
	storedPostChanged,
} from '../../src/editor/stored-post';
import { PluginPrePublishPanel } from '@wordpress/editor';

const STATUS_PATH = '/vip-workflows/v1/workflow/post/42/status';
const TRANSITION_PATH = '/vip-workflows/v1/workflow/post/42/transition';

const TO_REVIEW = {
	to: 'review',
	label: 'Send to Review',
	status_info: { key: 'review', label: 'Review', status: 'pending' },
};
const TO_LIVE = {
	to: 'live',
	label: 'Publish Now',
	status_info: { key: 'live', label: 'Live', status: 'publish' },
};

/**
 * What core reports for a live post, and the status payload for one.
 */
const LIVE = {
	savedStatus: 'publish',
	editedStatus: 'publish',
	published: true,
};
const LIVE_STATUS = {
	guard: { current_region: 'publish', can_bypass: false },
};

/**
 * A status payload.
 *
 * @param {Object} overrides Fields to replace.
 * @return {Object} Status endpoint response.
 */
function statusResponse( overrides = {} ) {
	return {
		has_workflow: true,
		sequence: { id: 1, name: 'Header Flow' },
		current: {
			key: 'draft',
			label: 'Draft',
			color: '#666',
			status: 'draft',
			is_terminal: false,
			transitions: [],
		},
		all_statuses: [],
		transitions: [ TO_REVIEW, TO_LIVE ],
		guard: { current_region: 'draft', can_bypass: false },
		can_remove: true,
		...overrides,
	};
}

/**
 * Every transition POST apiFetch has received.
 *
 * @return {Array} The POST bodies.
 */
function transitionPosts() {
	return apiFetch.mock.calls
		.filter(
			( [ { path, method } ] ) =>
				path === TRANSITION_PATH && 'POST' === method
		)
		.map( ( [ { data } ] ) => data );
}

/**
 * Render the header slot with the button and the flow, against a payload.
 *
 * @param {Object}      status     Status endpoint response.
 * @param {Function}    transition Answers the transition POST; unresolved by default.
 * @param {JSX.Element} [plugins]  Other plugins' fills, rendered alongside.
 */
async function renderHeader(
	status,
	transition = () => new Promise( () => {} ),
	plugins = null
) {
	apiFetch.mockImplementation( ( { path, method } ) => {
		if ( path === STATUS_PATH && method !== 'POST' ) {
			return Promise.resolve( status );
		}
		if ( path === TRANSITION_PATH ) {
			return transition();
		}
		return Promise.resolve( [] );
	} );

	render(
		<SlotFillProvider>
			<div className="editor-header">
				<Slot name="PinnedItems/core" />
			</div>
			<TransitionFlow />
			<WorkflowHeaderAction />
			{ plugins }
		</SlotFillProvider>
	);

	await waitFor( () =>
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( { path: STATUS_PATH } )
		)
	);
}

/**
 * Press the header's main half — Send to Review in the default payload.
 */
async function pressSendToReview() {
	await act( async () => {
		(
			await screen.findByRole( 'button', { name: 'Send to Review' } )
		).click();
	} );
}

/**
 * Press a button in an open dialog.
 *
 * @param {string} name The button's accessible name.
 */
async function pressDialogButton( name ) {
	await act( async () => {
		fireEvent.click( await screen.findByRole( 'button', { name } ) );
	} );
}

/**
 * Whether jsdom has reported a page reload. Its location cannot be replaced
 * or spied on, and it reports a reload as navigation it does not implement —
 * through console.error. That report is the reload, as far as a test can see.
 *
 * @return {number} How many reloads were asked for.
 */
function reloads() {
	return console.error.mock.calls.filter( ( [ error ] ) =>
		String( error?.message ?? error ).includes( 'navigation' )
	).length;
}

/**
 * After a move made by discarding unsaved edits: the edits are taken out of
 * the editor, and a moment later it reloads on the stored post. jsdom reports
 * the reload as an error, which is accepted here. Needs fake timers.
 */
async function storedPostIsShown() {
	await waitFor( () =>
		expect( discardPostEdits ).toHaveBeenCalledWith(
			expect.anything(),
			'post',
			42
		)
	);
	expect( discardPostEdits ).toHaveBeenCalledTimes( 1 );

	await act( async () => {
		jest.advanceTimersByTime( 800 );
	} );
	expect( reloads() ).toBe( 1 );
	expect( console ).toHaveErrored();
}

/**
 * Render a post whose stage agent is running, then let it finish and route
 * the post on while the author has unsaved edits. Needs fake timers.
 */
async function agentFinishesUnderEdits() {
	await renderHeader(
		statusResponse( { agent_pending: true, transitions: [] } )
	);
	await act( async () => {} );

	apiFetch.mockImplementation( () => Promise.resolve( statusResponse() ) );
	setCoreEditor( { dirty: true } );

	await act( async () => {
		jest.advanceTimersByTime( 5000 );
	} );
}

const TOOLTIP_DEPRECATION =
	'wp.components.Tooltip is deprecated since version 7.3 and will be removed in version 7.5. Please use Tooltip from @wordpress/ui instead.';

describe( 'WorkflowHeaderAction', () => {
	// The header action puts its main button in `Tooltip` from
	// `@wordpress/components`, which WordPress 7.3 deprecates for the one in
	// `@wordpress/ui`. The package warns one time in a file, in the first test
	// that renders the button, so each test accepts the warning if it came.
	afterEach( () => {
		console.warn.mock.calls
			.filter( ( [ message ] ) => message === TOOLTIP_DEPRECATION )
			.forEach( () =>
				// eslint-disable-next-line jest/no-standalone-expect -- the hook accepts the warning for the test that got it
				expect( console ).toHaveWarnedWith( TOOLTIP_DEPRECATION )
			);
	} );

	beforeEach( () => {
		apiFetch.mockReset();
		savePost.mockClear();
		createErrorNotice.mockClear();
		createInfoNotice.mockClear();
		removeNotice.mockClear();
		speak.mockClear();
		setCoreEditor( CORE_EDITOR );
		document.body.classList.remove( REPLACES_PUBLISH_CLASS );
		seedEditorStore();
		// An agent's run that changed the stored post, unless a test says not.
		storedPostChanged.mockReset();
		storedPostChanged.mockResolvedValue( true );
		discardPostEdits.mockClear();
	} );

	it( 'labels the main half with the first transition and stands in for Publish', async () => {
		await renderHeader( statusResponse() );

		const main = await screen.findByRole( 'button', {
			name: 'Send to Review',
		} );
		expect( main ).toHaveClass( 'is-primary' );
		expect( document.body ).toHaveClass( REPLACES_PUBLISH_CLASS );
	} );

	it( 'runs the primary transition through the flow', async () => {
		await renderHeader( statusResponse() );

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Send to Review' } )
			).click();
		} );

		await waitFor( () =>
			expect( transitionPosts() ).toEqual( [
				expect.objectContaining( { to_status: 'review' } ),
			] )
		);
	} );

	it( 'saves a dirty post before the move', async () => {
		setCoreEditor( { dirty: true } );
		await renderHeader( statusResponse() );

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Send to Review' } )
			).click();
		} );

		await waitFor( () => expect( transitionPosts() ).toHaveLength( 1 ) );
		expect( savePost ).toHaveBeenCalledTimes( 1 );
	} );

	/**
	 * Core will not save a post with no title, content or excerpt — savePost()
	 * returns without a request. Moved anyway, the next stage would get the
	 * stored copy while the editor shows the cleared one, so the move stops
	 * and says how to go on.
	 */
	it( 'stops a dirty post core will not save, and says how to go on', async () => {
		setCoreEditor( { dirty: true, saveable: false } );
		await renderHeader( statusResponse() );

		await pressSendToReview();

		await waitFor( () =>
			expect( createErrorNotice ).toHaveBeenCalledWith(
				'Your edits can’t be saved without a title, content, or excerpt. Add one, or undo the edits.',
				expect.objectContaining( {
					id: 'vip-workflows-transition-refused',
				} )
			)
		);
		expect( savePost ).not.toHaveBeenCalled();
		expect( transitionPosts() ).toHaveLength( 0 );
	} );

	it( 'moves a clean post core would not save, as nothing is left behind', async () => {
		setCoreEditor( { saveable: false } );
		await renderHeader( statusResponse() );

		await pressSendToReview();

		await waitFor( () => expect( transitionPosts() ).toHaveLength( 1 ) );
		expect( savePost ).not.toHaveBeenCalled();
		expect( createErrorNotice ).not.toHaveBeenCalled();
	} );

	it( 'stops a post whose edits become unsaveable while a save is in flight', async () => {
		setCoreEditor( { saving: true } );
		await renderHeader( statusResponse() );

		await pressSendToReview();
		await act( async () => {
			setCoreEditor( { saving: false, dirty: true, saveable: false } );
		} );

		await waitFor( () =>
			expect( createErrorNotice ).toHaveBeenCalledWith(
				expect.stringContaining( 'can’t be saved' ),
				expect.anything()
			)
		);
		expect( savePost ).not.toHaveBeenCalled();
		expect( transitionPosts() ).toHaveLength( 0 );
	} );

	/**
	 * The sidebar rail is what used to announce a move, and it is not mounted
	 * while the sidebar is closed — so the flow announces it.
	 */
	it( 'announces a move started from the header', async () => {
		await renderHeader( statusResponse(), () =>
			Promise.resolve(
				statusResponse( {
					current: {
						key: 'review',
						label: 'Review',
						status: 'pending',
						transitions: [],
					},
					transitions: [ TO_LIVE ],
				} )
			)
		);

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Send to Review' } )
			).click();
		} );

		await waitFor( () =>
			expect( speak ).toHaveBeenCalledWith( 'Moved to Review.', 'polite' )
		);
		expect( speak ).toHaveBeenCalledTimes( 1 );
	} );

	/**
	 * A held answer is not a status payload. The server never holds a
	 * transition without warnings today, but if it ever did there would be
	 * nothing to ask and nothing to adopt: the flow re-reads the post, as it
	 * already does for a Go back held the same way.
	 */
	it( 'does not take a held answer with no warnings as the post’s status', async () => {
		await renderHeader( statusResponse(), () =>
			Promise.resolve( { warnings_pending: true, soft_warnings: [] } )
		);
		await screen.findByRole( 'button', { name: 'Send to Review' } );

		const statusReads = () =>
			apiFetch.mock.calls.filter(
				( [ { path, method } ] ) =>
					path === STATUS_PATH && 'POST' !== method
			).length;
		const readsBefore = statusReads();

		await pressSendToReview();

		await waitFor( () => expect( transitionPosts() ).toHaveLength( 1 ) );
		// The post is read again, and no question is asked.
		await waitFor( () =>
			expect( statusReads() ).toBeGreaterThan( readsBefore )
		);
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();

		// The editor still shows what the server last said about the post:
		// the move is offered again, and the button is no longer busy.
		const button = await screen.findByRole( 'button', {
			name: 'Send to Review',
		} );
		expect( button ).toBeEnabled();
		expect( button ).not.toHaveClass( 'is-busy' );
	} );

	/**
	 * On a failed AI stage the header's own button is Run again or Go back,
	 * and core's Publish beside it could only fail: the publish boundary
	 * refuses the save. So it is hidden there as it is beside a transition,
	 * and the header's button is the one primary.
	 */
	it( 'stands in for Publish on a failed AI stage', async () => {
		await renderHeader(
			statusResponse( {
				transitions: [],
				agent_job: {
					status: 'failed',
					error: 'Timed out.',
					can_rerun: true,
					revert_to: { key: 'draft', label: 'Draft' },
				},
			} )
		);

		const runAgain = await screen.findByRole( 'button', {
			name: 'Run again',
		} );

		expect( document.body ).toHaveClass( REPLACES_PUBLISH_CLASS );
		expect( runAgain ).toHaveClass( 'is-primary' );
	} );

	it( 'stands in for Publish when Go back is the only action on a failed AI stage', async () => {
		await renderHeader(
			statusResponse( {
				transitions: [],
				agent_job: {
					status: 'failed',
					error: 'Timed out.',
					revert_to: { key: 'draft', label: 'Draft' },
				},
			} )
		);

		const goBack = await screen.findByRole( 'button', {
			name: 'Go back to Draft',
		} );

		expect( document.body ).toHaveClass( REPLACES_PUBLISH_CLASS );
		expect( goBack ).toHaveClass( 'is-primary' );
	} );

	it( 'leaves Publish alone on a failed AI stage for a person who can bypass the workflow', async () => {
		await renderHeader(
			statusResponse( {
				transitions: [],
				guard: { current_region: 'draft', can_bypass: true },
				agent_job: {
					status: 'failed',
					error: 'Timed out.',
					can_rerun: true,
				},
			} )
		);

		const runAgain = await screen.findByRole( 'button', {
			name: 'Run again',
		} );

		expect( document.body ).not.toHaveClass( REPLACES_PUBLISH_CLASS );
		expect( runAgain ).toHaveClass( 'is-secondary' );
	} );

	/**
	 * A failed agent stage withholds its exits, so there is no primary
	 * transition — but the header must not vanish: the stage's one way out,
	 * back where the post came from, takes the main half.
	 */
	it( 'offers Go back when the stage agent failed', async () => {
		const failed = statusResponse( {
			transitions: [],
			agent_job: {
				status: 'failed',
				error: 'Timed out.',
				revert_to: { key: 'draft', label: 'Draft' },
			},
		} );
		await renderHeader( failed );

		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				path.endsWith( '/agent-revert' ) ? statusResponse() : failed
			)
		);

		await act( async () => {
			(
				await screen.findByRole( 'button', {
					name: 'Go back to Draft',
				} )
			).click();
		} );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/vip-workflows/v1/workflow/post/42/agent-revert',
			method: 'POST',
		} );
		expect(
			await screen.findByRole( 'button', { name: 'Send to Review' } )
		).toBeInTheDocument();
	} );

	/**
	 * A Go back held for soft warnings is not a success: the header opens the
	 * same warnings dialog a held transition does, and Continue sends it again
	 * with the acknowledgement. The button stands down while each request is
	 * in flight and comes back while the dialog asks.
	 */
	it( 'shows the warnings when Go back is held, and confirms it', async () => {
		const failed = statusResponse( {
			transitions: [],
			agent_job: {
				status: 'failed',
				error: 'Timed out.',
				revert_to: { key: 'draft', label: 'Draft' },
			},
		} );
		await renderHeader( failed );

		let answerRevert;
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path.endsWith( '/agent-revert' ) ) {
				return new Promise( ( resolve ) => {
					answerRevert = resolve;
				} );
			}
			return Promise.resolve( failed );
		} );

		const goBack = await screen.findByRole( 'button', {
			name: 'Go back to Draft',
		} );
		await act( async () => {
			goBack.click();
		} );

		// In flight: the header stands down.
		expect(
			screen.getByRole( 'button', { name: 'Go back to Draft' } )
		).toHaveAttribute( 'aria-disabled', 'true' );

		await act( async () => {
			answerRevert( {
				warnings_pending: true,
				soft_warnings: [ { message: 'Readability is low' } ],
			} );
		} );

		expect(
			await screen.findByText( 'Warnings detected' )
		).toBeInTheDocument();
		expect( screen.getByText( 'Readability is low' ) ).toBeInTheDocument();
		expect( createErrorNotice ).not.toHaveBeenCalled();
		// Behind the dialog, so out of the accessibility tree while it is open.
		expect(
			screen.getByRole( 'button', {
				name: 'Go back to Draft',
				hidden: true,
			} )
		).not.toHaveAttribute( 'aria-disabled', 'true' );

		const continueButton = screen.getByRole( 'button', {
			name: 'Continue',
		} );
		await act( async () => {
			continueButton.click();
		} );
		await act( async () => {
			answerRevert( statusResponse() );
		} );

		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/vip-workflows/v1/workflow/post/42/agent-revert',
			method: 'POST',
			data: { acknowledge_warnings: true },
		} );
		expect(
			await screen.findByRole( 'button', { name: 'Send to Review' } )
		).toBeInTheDocument();
		expect( screen.queryByText( 'Warnings detected' ) ).toBeNull();
	} );

	/**
	 * A refused Go back started from the header is reported in the editor's
	 * own notice area, where the person pressing it is looking.
	 */
	it( 'reports a refused Go back in the editor notice', async () => {
		const failed = statusResponse( {
			transitions: [],
			agent_job: {
				status: 'failed',
				error: 'Timed out.',
				revert_to: { key: 'draft', label: 'Draft' },
			},
		} );
		await renderHeader( failed );

		apiFetch.mockImplementation( ( { path } ) =>
			path.endsWith( '/agent-revert' )
				? Promise.reject( {
						code: 'agent_revert_conflict',
						message:
							'This agent run changed while you were going back. Reload the post to see where it is now.',
					} )
				: Promise.resolve( failed )
		);

		const goBack = await screen.findByRole( 'button', {
			name: 'Go back to Draft',
		} );
		await act( async () => {
			goBack.click();
		} );

		await waitFor( () =>
			expect( createErrorNotice ).toHaveBeenCalledWith(
				'This agent run changed while you were going back. Reload the post to see where it is now.',
				expect.objectContaining( {
					id: 'vip-workflows-transition-refused',
				} )
			)
		);
	} );

	describe( 'Go back blocked by a required tool', () => {
		const failed = statusResponse( {
			transitions: [],
			agent_job: {
				status: 'failed',
				error: 'Timed out.',
				revert_to: { key: 'draft', label: 'Draft' },
			},
		} );

		/**
		 * Render the header, have the server refuse Go back with `refusal`,
		 * and press Go back.
		 *
		 * @param {Object} refusal The rejected apiFetch error.
		 */
		async function pressBlockedGoBack( refusal ) {
			await renderHeader( failed );
			apiFetch.mockImplementation( ( { path } ) =>
				path.endsWith( '/agent-revert' )
					? Promise.reject( refusal )
					: Promise.resolve( failed )
			);

			const goBack = await screen.findByRole( 'button', {
				name: 'Go back to Draft',
			} );
			await act( async () => {
				goBack.click();
			} );
		}

		it( 'lists the failed checks in the Transition blocked dialog', async () => {
			await pressBlockedGoBack( {
				code: 'tool_check_failed',
				message: 'Transition blocked by required checks.',
				data: {
					status: 422,
					hard_failures: [
						{
							tool: 'acme/fact-check',
							key: 'execution_error',
							message: 'The fact check service is unreachable.',
							severity: 'hard',
						},
					],
					soft_warnings: [],
				},
			} );

			expect(
				await screen.findByText( 'Transition blocked' )
			).toBeInTheDocument();
			expect(
				screen.getByText( 'The fact check service is unreachable.' )
			).toBeInTheDocument();
			expect(
				screen.getByText( 'acme/fact-check:' )
			).toBeInTheDocument();
			expect( createErrorNotice ).not.toHaveBeenCalledWith(
				'Transition blocked by required checks.',
				expect.anything()
			);
		} );

		it( 'falls back to the editor notice when the refusal lists no checks', async () => {
			await pressBlockedGoBack( {
				code: 'tool_check_failed',
				message: 'Transition blocked by required checks.',
				data: { status: 422 },
			} );

			await waitFor( () =>
				expect( createErrorNotice ).toHaveBeenCalledWith(
					'Transition blocked by required checks.',
					expect.objectContaining( {
						id: 'vip-workflows-transition-refused',
					} )
				)
			);
			expect( screen.queryByText( 'Transition blocked' ) ).toBeNull();
		} );
	} );

	/**
	 * When the failed run can run again, that is the header's action: the post
	 * stays at its stage and a fresh run starts, instead of a trip back.
	 */
	it( 'offers Run again when the failed stage agent can run again', async () => {
		const failed = statusResponse( {
			transitions: [],
			agent_job: {
				status: 'failed',
				error: 'Timed out.',
				can_rerun: true,
				revert_to: { key: 'draft', label: 'Draft' },
			},
		} );
		await renderHeader( failed );

		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				path.endsWith( '/agent-rerun' )
					? statusResponse( {
							transitions: [],
							agent_pending: true,
							agent_job: { status: 'pending', error: '' },
						} )
					: failed
			)
		);

		expect(
			screen.queryByRole( 'button', { name: 'Go back to Draft' } )
		).toBeNull();

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Run again' } )
			).click();
		} );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/vip-workflows/v1/workflow/post/42/agent-rerun',
			method: 'POST',
		} );
		expect( apiFetch ).not.toHaveBeenCalledWith(
			expect.objectContaining( {
				path: expect.stringMatching( /agent-revert$/ ),
			} )
		);

		// The run is now pending. The header keeps its button, busy, rather
		// than dropping it until the outcome arrives.
		const working = await screen.findByRole( 'button', {
			name: 'Agent working',
		} );
		expect( working ).toHaveClass( 'is-busy' );
		expect( working ).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	/**
	 * Run again refused (another person ran it first): the header reports the
	 * server's reason, and re-reads the post so it shows what the post is
	 * doing now rather than a Run again that can no longer succeed.
	 */
	it( 'reports a refused Run again and re-reads the post', async () => {
		const failed = statusResponse( {
			transitions: [],
			agent_job: {
				status: 'failed',
				error: 'Timed out.',
				can_rerun: true,
				revert_to: { key: 'draft', label: 'Draft' },
			},
		} );
		const runningNow = statusResponse( {
			transitions: [],
			agent_pending: true,
			agent_job: { status: 'pending', error: '' },
		} );
		await renderHeader( failed );

		let refused = false;
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path.endsWith( '/agent-rerun' ) ) {
				refused = true;
				return Promise.reject( {
					code: 'agent_rerun_conflict',
					message:
						'This agent run changed while you were starting it. Reload the post to see where it is now.',
				} );
			}
			return Promise.resolve(
				path === STATUS_PATH && refused ? runningNow : failed
			);
		} );

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Run again' } )
			).click();
		} );

		await waitFor( () =>
			expect( createErrorNotice ).toHaveBeenCalledWith(
				'This agent run changed while you were starting it. Reload the post to see where it is now.',
				expect.anything()
			)
		);
		expect(
			await screen.findByRole( 'button', { name: 'Agent working' } )
		).toBeInTheDocument();
	} );

	/**
	 * The agent reads the stored post, so Run again saves the author's
	 * unsaved edits first — as a move into an AI stage does — and only then
	 * asks the server to run it.
	 */
	it( 'saves unsaved edits before running the agent again', async () => {
		setCoreEditor( { dirty: true } );
		const failed = statusResponse( {
			transitions: [],
			agent_job: {
				status: 'failed',
				error: 'Timed out.',
				can_rerun: true,
				revert_to: { key: 'draft', label: 'Draft' },
			},
		} );
		await renderHeader( failed );

		const order = [];
		savePost.mockImplementationOnce( () => ( { dispatch: editor } ) => {
			order.push( 'save' );
			editor.setCoreEditor( { dirty: false } );
		} );
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path.endsWith( '/agent-rerun' ) ) {
				order.push( 'rerun' );
				return Promise.resolve(
					statusResponse( {
						transitions: [],
						agent_pending: true,
						agent_job: { status: 'pending', error: '' },
					} )
				);
			}
			return Promise.resolve( failed );
		} );

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Run again' } )
			).click();
		} );

		await waitFor( () => expect( order ).toEqual( [ 'save', 'rerun' ] ) );
	} );

	it( 'does not run the agent again when the save fails', async () => {
		setCoreEditor( { dirty: true } );
		const failed = statusResponse( {
			transitions: [],
			agent_job: {
				status: 'failed',
				error: 'Timed out.',
				can_rerun: true,
				revert_to: { key: 'draft', label: 'Draft' },
			},
		} );
		await renderHeader( failed );

		savePost.mockImplementationOnce( () => ( { dispatch: editor } ) => {
			editor.setCoreEditor( { saveFailed: true } );
		} );
		const reruns = [];
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path.endsWith( '/agent-rerun' ) ) {
				reruns.push( path );
			}
			return Promise.resolve( failed );
		} );

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Run again' } )
			).click();
		} );

		await waitFor( () =>
			expect( createErrorNotice ).toHaveBeenCalledWith(
				'Could not save the post before running the agent again. Try again.',
				expect.anything()
			)
		);
		expect( reruns ).toHaveLength( 0 );
	} );

	it( 'stays on screen, busy, while a stage agent runs', async () => {
		await renderHeader(
			statusResponse( {
				transitions: [],
				agent_pending: true,
				agent_job: { status: 'pending', error: '' },
			} )
		);

		const working = await screen.findByRole( 'button', {
			name: 'Agent working',
		} );
		expect( working ).toHaveClass( 'is-busy' );
		expect( working ).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'asks before a primary transition that publishes', async () => {
		await renderHeader(
			statusResponse( { transitions: [ TO_LIVE, TO_REVIEW ] } )
		);

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Publish Now' } )
			).click();
		} );

		expect(
			await screen.findByText( 'Publish this post?' )
		).toBeInTheDocument();
		expect( transitionPosts() ).toHaveLength( 0 );
	} );

	/**
	 * Core's Publish is hidden, and its pre-publish panel cannot be the way
	 * through, so other plugins' pre-publish checks have to be shown by the
	 * step that does publish.
	 */
	it( 'shows other plugins’ pre-publish checks before publishing', async () => {
		await renderHeader(
			statusResponse( { transitions: [ TO_LIVE, TO_REVIEW ] } ),
			undefined,
			<PluginPrePublishPanel>
				<p>SEO check passed</p>
			</PluginPrePublishPanel>
		);

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Publish Now' } )
			).click();
		} );

		const dialog = await screen.findByRole( 'dialog', {
			name: 'Publish this post?',
		} );
		expect( dialog ).toHaveTextContent( 'SEO check passed' );
		expect( dialog ).not.toHaveTextContent( 'Visibility' );
		expect( transitionPosts() ).toHaveLength( 0 );

		await act( async () => {
			screen.getByRole( 'button', { name: 'Publish' } ).click();
		} );

		await waitFor( () =>
			expect( transitionPosts() ).toEqual( [
				expect.objectContaining( { to_status: 'live' } ),
			] )
		);
	} );

	it( 'keeps a move that publishes nothing to one click', async () => {
		await renderHeader(
			statusResponse(),
			undefined,
			<PluginPrePublishPanel>
				<p>SEO check passed</p>
			</PluginPrePublishPanel>
		);

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Send to Review' } )
			).click();
		} );

		await waitFor( () => expect( transitionPosts() ).toHaveLength( 1 ) );
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( screen.queryByText( 'SEO check passed' ) ).toBeNull();
	} );

	/**
	 * Locking saving is how a plugin holds a publish; core's Publish stands
	 * down while it is held, and so does this one.
	 */
	it( 'holds Publish while a plugin has saving locked', async () => {
		setCoreEditor( { savingLocked: true } );
		await renderHeader(
			statusResponse( { transitions: [ TO_LIVE, TO_REVIEW ] } )
		);

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Publish Now' } )
			).click();
		} );

		const publish = await screen.findByRole( 'button', {
			name: 'Publish',
		} );
		expect( publish ).toHaveAttribute( 'aria-disabled', 'true' );

		await act( async () => {
			setCoreEditor( { savingLocked: false } );
		} );
		expect( publish ).not.toHaveAttribute( 'aria-disabled', 'true' );
	} );

	/**
	 * Core posts classic meta boxes after its own save, and the editor's dirty
	 * flag cannot see them. Short of live, a move saves whenever the screen
	 * has them, as core's Publish would.
	 */
	it( 'saves a clean draft first when the screen has meta boxes', async () => {
		setHasMetaBoxes( true );
		await renderHeader( statusResponse() );

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Send to Review' } )
			).click();
		} );

		await waitFor( () => expect( transitionPosts() ).toHaveLength( 1 ) );
		expect( savePost ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'does not move the post when that save fails', async () => {
		setHasMetaBoxes( true );
		savePost.mockImplementationOnce( () => ( { dispatch: editor } ) => {
			editor.setCoreEditor( { saveFailed: true } );
		} );
		await renderHeader( statusResponse() );

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Send to Review' } )
			).click();
		} );

		await waitFor( () =>
			expect( createErrorNotice ).toHaveBeenCalledWith(
				'Could not save the post before the transition. Try again.',
				expect.anything()
			)
		);
		expect( transitionPosts() ).toHaveLength( 0 );
	} );

	it( 'moves a clean live post with no meta boxes in one click', async () => {
		setCoreEditor( LIVE );
		await renderHeader( statusResponse( LIVE_STATUS ) );

		await pressSendToReview();

		await waitFor( () => expect( transitionPosts() ).toHaveLength( 1 ) );
		expect( savePost ).not.toHaveBeenCalled();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	/**
	 * Meta box edits do not show in the dirty flag, and on a live post saving
	 * them publishes whatever changed. Nothing can tell whether anything did,
	 * so the author chooses.
	 */
	it.each( [
		[ 'Save and move', 1, 1 ],
		[ 'Move without saving', 0, 1 ],
		[ 'Cancel', 0, 0 ],
	] )(
		'asks about a clean live post’s meta boxes: %s',
		async ( answer, saves, moves ) => {
			setHasMetaBoxes( true );
			setCoreEditor( LIVE );
			await renderHeader( statusResponse( LIVE_STATUS ) );

			await pressSendToReview();

			expect(
				await screen.findByText( 'Save the fields below the editor?' )
			).toBeInTheDocument();
			expect(
				screen.getByText(
					'This post is live. Saving these fields publishes any changes to them.'
				)
			).toBeInTheDocument();
			expect( savePost ).not.toHaveBeenCalled();
			expect( transitionPosts() ).toHaveLength( 0 );

			await pressDialogButton( answer );

			await waitFor( () =>
				expect( transitionPosts() ).toHaveLength( moves )
			);
			expect( savePost ).toHaveBeenCalledTimes( saves );
			expect(
				screen.queryByText( 'Save the fields below the editor?' )
			).not.toBeInTheDocument();
		}
	);

	/**
	 * The save before a move is an Update on a live post: the edits go public,
	 * and stay public if the move is refused. A workflow step does not say
	 * that, so it is asked.
	 */
	it( "asks before publishing a live post's unsaved edits", async () => {
		setCoreEditor( { ...LIVE, dirty: true } );
		await renderHeader( statusResponse( LIVE_STATUS ) );

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Send to Review' } )
			).click();
		} );

		expect(
			await screen.findByText( 'Publish your changes?' )
		).toBeInTheDocument();
		expect( savePost ).not.toHaveBeenCalled();

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Publish changes' } )
			);
		} );

		await waitFor( () => expect( transitionPosts() ).toHaveLength( 1 ) );
		expect( savePost ).toHaveBeenCalledTimes( 1 );
	} );

	/**
	 * The question is asked when the move is pressed, but the save comes
	 * later — after a save in flight lands, or an assignee is picked. Edits
	 * made in between would go public unasked, so the flow looks again just
	 * before saving.
	 */
	it( 'asks before publishing edits made while an earlier save was in flight', async () => {
		setCoreEditor( { ...LIVE, saving: true } );
		await renderHeader( statusResponse( LIVE_STATUS ) );

		await pressSendToReview();
		expect(
			screen.queryByText( 'Publish your changes?' )
		).not.toBeInTheDocument();

		// The earlier save lands; the author has typed since.
		await act( async () => {
			setCoreEditor( { saving: false, dirty: true } );
		} );

		expect(
			await screen.findByText( 'Publish your changes?' )
		).toBeInTheDocument();
		expect( savePost ).not.toHaveBeenCalled();
		expect( transitionPosts() ).toHaveLength( 0 );

		await pressDialogButton( 'Publish changes' );

		await waitFor( () => expect( transitionPosts() ).toHaveLength( 1 ) );
		expect( savePost ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'saves nothing when edits made during that wait are not confirmed', async () => {
		setCoreEditor( { ...LIVE, saving: true } );
		await renderHeader( statusResponse( LIVE_STATUS ) );

		await pressSendToReview();
		await act( async () => {
			setCoreEditor( { saving: false, dirty: true } );
		} );

		await pressDialogButton( 'Cancel' );

		expect( savePost ).not.toHaveBeenCalled();
		expect( transitionPosts() ).toHaveLength( 0 );
		expect( createErrorNotice ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'button', { name: 'Send to Review' } )
		).not.toBeDisabled();
	} );

	it( 'asks once about a live post’s edits, not again before the save', async () => {
		setCoreEditor( { ...LIVE, dirty: true } );
		await renderHeader( statusResponse( LIVE_STATUS ) );

		await pressSendToReview();
		await pressDialogButton( 'Publish changes' );

		await waitFor( () => expect( transitionPosts() ).toHaveLength( 1 ) );
		expect(
			screen.queryByText( 'Publish your changes?' )
		).not.toBeInTheDocument();
	} );

	/**
	 * A yes covers the edits on screen when it was given. Edits typed while
	 * the move waits for a save in flight were never agreed to, so they are
	 * asked about before the move's save would publish them.
	 */
	it( 'asks again about live edits made after the first yes', async () => {
		setCoreEditor( { ...LIVE, dirty: true, saving: true } );
		await renderHeader( statusResponse( LIVE_STATUS ) );

		await pressSendToReview();
		await pressDialogButton( 'Publish changes' );

		// The move waits for the save in flight. The author types meanwhile,
		// then that save lands with the new edit still unsaved.
		await act( async () => {
			setCoreEditor( { edits: { title: 'Typed during the wait' } } );
		} );
		await act( async () => {
			setCoreEditor( { saving: false } );
		} );

		expect(
			await screen.findByText( 'Publish your changes?' )
		).toBeInTheDocument();
		expect( savePost ).not.toHaveBeenCalled();
		expect( transitionPosts() ).toHaveLength( 0 );

		await pressDialogButton( 'Publish changes' );

		await waitFor( () => expect( transitionPosts() ).toHaveLength( 1 ) );
		expect( savePost ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'saves and moves nothing when the later edits are not confirmed', async () => {
		setCoreEditor( { ...LIVE, dirty: true, saving: true } );
		await renderHeader( statusResponse( LIVE_STATUS ) );

		await pressSendToReview();
		await pressDialogButton( 'Publish changes' );

		await act( async () => {
			setCoreEditor( { edits: { title: 'Typed during the wait' } } );
		} );
		await act( async () => {
			setCoreEditor( { saving: false } );
		} );

		await pressDialogButton( 'Cancel' );

		expect( savePost ).not.toHaveBeenCalled();
		expect( transitionPosts() ).toHaveLength( 0 );
		expect( createErrorNotice ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'button', { name: 'Send to Review' } )
		).not.toBeDisabled();
	} );

	/**
	 * Edits typed while the move's own save is out are not in that save, so
	 * they are not published by it. The move is not sent either: the next
	 * stage would get a post that is not what the author sees.
	 */
	it( 'does not move a live post edited during its own save', async () => {
		let landSave;
		savePost.mockImplementationOnce( () => ( { dispatch: editor } ) => {
			editor.setCoreEditor( { saving: true } );
			return new Promise( ( resolve ) => {
				landSave = () => {
					editor.setCoreEditor( { saving: false } );
					resolve();
				};
			} );
		} );
		setCoreEditor( { ...LIVE, dirty: true } );
		await renderHeader( statusResponse( LIVE_STATUS ) );

		await pressSendToReview();
		await pressDialogButton( 'Publish changes' );
		await waitFor( () => expect( savePost ).toHaveBeenCalledTimes( 1 ) );

		await act( async () => {
			setCoreEditor( { edits: { title: 'Typed during the save' } } );
			landSave();
		} );

		await waitFor( () => expect( createErrorNotice ).toHaveBeenCalled() );
		expect( savePost ).toHaveBeenCalledTimes( 1 );
		expect( transitionPosts() ).toHaveLength( 0 );
	} );

	it( 'leaves a live post and its edits alone when that is cancelled', async () => {
		setCoreEditor( { ...LIVE, dirty: true } );
		await renderHeader( statusResponse( LIVE_STATUS ) );

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Send to Review' } )
			).click();
		} );

		await act( async () => {
			fireEvent.click(
				await screen.findByRole( 'button', { name: 'Cancel' } )
			);
		} );

		expect( savePost ).not.toHaveBeenCalled();
		expect( transitionPosts() ).toHaveLength( 0 );
	} );

	it( 'draws a locked primary disabled rather than promoting the next move', async () => {
		await renderHeader(
			statusResponse( {
				transitions: [
					{
						...TO_LIVE,
						_locked: true,
						_locked_reason: 'Fill in Section first.',
					},
					TO_REVIEW,
				],
			} )
		);

		const main = await screen.findByRole( 'button', {
			name: 'Publish Now',
		} );
		expect( main ).toHaveAttribute( 'aria-disabled', 'true' );
		expect(
			screen.queryByRole( 'button', { name: 'Send to Review' } )
		).not.toBeInTheDocument();
	} );

	it( 'opens the rail from the arrow', async () => {
		await renderHeader( statusResponse() );

		await act( async () => {
			(
				await screen.findByRole( 'button', {
					name: 'Workflow transitions',
				} )
			).click();
		} );

		// The rail lists every way out — the primary again among them.
		expect(
			await screen.findByRole( 'button', { name: 'Publish Now' } )
		).toBeInTheDocument();
		expect(
			screen.getAllByRole( 'button', { name: 'Send to Review' } )
		).toHaveLength( 2 );
	} );

	it( 'sits beside core controls for a person who can bypass the workflow', async () => {
		await renderHeader(
			statusResponse( {
				guard: { current_region: 'draft', can_bypass: true },
			} )
		);

		const main = await screen.findByRole( 'button', {
			name: 'Send to Review',
		} );
		expect( main ).toHaveClass( 'is-secondary' );
		expect( document.body ).not.toHaveClass( REPLACES_PUBLISH_CLASS );
	} );

	it( 'sits beside core Save on a live post', async () => {
		await renderHeader(
			statusResponse( {
				guard: { current_region: 'publish', can_bypass: false },
			} )
		);

		expect(
			await screen.findByRole( 'button', { name: 'Send to Review' } )
		).toHaveClass( 'is-secondary' );
		expect( document.body ).not.toHaveClass( REPLACES_PUBLISH_CLASS );
	} );

	it( 'renders nothing and keeps core controls when the stage offers no move', async () => {
		await renderHeader( statusResponse( { transitions: [] } ) );

		await waitFor( () =>
			expect(
				screen.queryByRole( 'button', {
					name: 'Workflow transitions',
				} )
			).not.toBeInTheDocument()
		);
		expect( document.body ).not.toHaveClass( REPLACES_PUBLISH_CLASS );
	} );

	it( 'renders nothing for an orphaned post', async () => {
		await renderHeader(
			statusResponse( {
				has_workflow: false,
				orphaned: true,
				guard: { current_region: null, can_bypass: false },
			} )
		);

		await waitFor( () =>
			expect(
				screen.queryByRole( 'button', { name: 'Send to Review' } )
			).not.toBeInTheDocument()
		);
		expect( document.body ).not.toHaveClass( REPLACES_PUBLISH_CLASS );
	} );

	it( 'reports a refused move as an editor notice', async () => {
		await renderHeader( statusResponse(), () =>
			Promise.reject( {
				code: 'forbidden_transition',
				message: 'Not yours to move.',
			} )
		);

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Send to Review' } )
			).click();
		} );

		await waitFor( () =>
			expect( createErrorNotice ).toHaveBeenCalledWith(
				'Not yours to move.',
				expect.anything()
			)
		);
	} );

	/**
	 * Core draws one header button for several jobs. On the draft side it is
	 * still the post's Save — with "Save draft" withdrawn, the only one — in
	 * each of these states, so it is not a Publish that could only fail and
	 * must stay on screen.
	 */
	it.each( [
		[ 'a status has been picked in Summary', { editedStatus: 'pending' } ],
		[
			'the post is published privately at a draft stage',
			{
				savedStatus: 'private',
				editedStatus: 'private',
				published: true,
			},
		],
		[
			'a person who cannot publish has a pending post',
			{
				savedStatus: 'pending',
				editedStatus: 'pending',
				canPublish: false,
			},
		],
		[ 'another entity has changes to save', { otherEntitiesDirty: true } ],
	] )( 'keeps core Save when %s', async ( _when, core ) => {
		setCoreEditor( core );
		await renderHeader( statusResponse() );

		expect(
			await screen.findByRole( 'button', { name: 'Send to Review' } )
		).toHaveClass( 'is-secondary' );
		expect( document.body ).not.toHaveClass( REPLACES_PUBLISH_CLASS );
	} );

	/**
	 * "Edit original" on a synced pattern points the same editor, header and
	 * plugin area at the pattern. The header is the pattern's then: its Save
	 * must not be hidden, and the post's move must not run from there — the
	 * save that precedes a move would save the pattern and send on a post
	 * nobody saved.
	 */
	it( 'stands down while the editor is on another entity', async () => {
		setCoreEditor( { currentPostId: 99 } );
		await renderHeader( statusResponse() );

		// The status has landed, so an absent button is a decision and not a
		// payload still in flight.
		await waitFor( () =>
			expect( select( STORE_NAME ).isWorkflowStatusResolved() ).toBe(
				true
			)
		);

		expect(
			screen.queryByRole( 'button', { name: 'Send to Review' } )
		).not.toBeInTheDocument();
		expect( document.body ).not.toHaveClass( REPLACES_PUBLISH_CLASS );

		// The sidebar rail can still ask; the flow refuses.
		await act( async () => {
			dispatch( STORE_NAME ).requestTransition(
				TO_REVIEW,
				null,
				'header'
			);
		} );

		expect( createErrorNotice ).toHaveBeenCalledWith(
			'Go back to the post before moving it through its workflow.',
			expect.anything()
		);
		expect( savePost ).not.toHaveBeenCalled();
		expect( transitionPosts() ).toHaveLength( 0 );
	} );

	/**
	 * A status core wrote re-seats the post at another stage on the server —
	 * the default administrator pressing core's own Publish is the plainest
	 * case. Nothing else tells the header, which would go on offering the move
	 * out of the stage the post has left.
	 */
	it( 'reads the workflow again when the persisted status changes', async () => {
		await renderHeader(
			statusResponse( {
				guard: { current_region: 'draft', can_bypass: true },
			} )
		);
		await screen.findByRole( 'button', { name: 'Send to Review' } );

		const reads = () =>
			apiFetch.mock.calls.filter(
				( [ { path, method } ] ) =>
					path === STATUS_PATH && 'POST' !== method
			).length;
		expect( reads() ).toBe( 1 );

		await act( async () => {
			setCoreEditor( {
				savedStatus: 'publish',
				editedStatus: 'publish',
				published: true,
			} );
		} );

		expect( reads() ).toBe( 2 );
	} );

	/**
	 * Core's savePost() returns at once, without saving, while another save
	 * is in flight, and the post reads as dirty until that one lands. The move
	 * waits for it instead of calling a save that is about to succeed a
	 * failure.
	 */
	it( 'waits out a save already in flight rather than calling it failed', async () => {
		setCoreEditor( { dirty: true, saving: true } );
		await renderHeader( statusResponse() );

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Send to Review' } )
			).click();
		} );

		expect( transitionPosts() ).toHaveLength( 0 );
		expect( createErrorNotice ).not.toHaveBeenCalled();

		// The save the author started lands.
		await act( async () => {
			setCoreEditor( { dirty: false, saving: false } );
		} );

		await waitFor( () => expect( transitionPosts() ).toHaveLength( 1 ) );
		expect( savePost ).not.toHaveBeenCalled();
		expect( createErrorNotice ).not.toHaveBeenCalled();
	} );

	/**
	 * The panel's workflow-level writes (and the save guard's removal) run
	 * through the store, so a move pressed from the header cannot race one.
	 */
	it( 'stands down while a workflow write is in flight', async () => {
		await renderHeader( statusResponse() );
		const main = await screen.findByRole( 'button', {
			name: 'Send to Review',
		} );

		let finish;
		apiFetch.mockImplementation( ( { method } ) =>
			'DELETE' === method
				? new Promise( ( resolve ) => ( finish = resolve ) )
				: Promise.resolve( statusResponse() )
		);

		let removal;
		await act( async () => {
			removal = dispatch( STORE_NAME ).removeWorkflow();
		} );
		expect( main ).toHaveAttribute( 'aria-disabled', 'true' );

		await act( async () => {
			finish( true );
			await removal;
		} );
		expect( main ).not.toHaveAttribute( 'aria-disabled' );
	} );

	it( 'runs one move at a time', async () => {
		await renderHeader( statusResponse() );

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Send to Review' } )
			).click();
		} );
		await waitFor( () => expect( transitionPosts() ).toHaveLength( 1 ) );

		// The rail leaves the button in flight pressable; a second press of it
		// arrives here as a second request.
		await act( async () => {
			dispatch( STORE_NAME ).requestTransition(
				TO_REVIEW,
				null,
				'panel'
			);
		} );

		expect( transitionPosts() ).toHaveLength( 1 );
	} );

	/**
	 * Core locks saving while an upload is in flight (and plugins lock it for
	 * their own checks). Its Publish, Save draft and Ctrl+S all stand down;
	 * savePost() itself does not ask, so the button that replaces Publish has
	 * to.
	 */
	it( 'does not save or move a dirty post while saving is locked', async () => {
		setCoreEditor( { dirty: true, savingLocked: true } );
		await renderHeader( statusResponse() );

		const main = await screen.findByRole( 'button', {
			name: 'Send to Review',
		} );
		await act( async () => {
			main.click();
		} );

		await waitFor( () =>
			expect( createErrorNotice ).toHaveBeenCalledWith(
				expect.stringContaining( 'can’t be saved yet' ),
				expect.anything()
			)
		);
		expect( savePost ).not.toHaveBeenCalled();
		expect( transitionPosts() ).toHaveLength( 0 );
		expect( main ).not.toHaveAttribute( 'aria-disabled', 'true' );
	} );

	/**
	 * Nobody presses anything for the agent-held warnings dialog to open, and
	 * it opens with the sidebar closed — so a refusal of its Continue has to
	 * land in the editor's own notices, not in a panel that is not there.
	 */
	it( 'reports a refused agent-held route as an editor notice', async () => {
		await renderHeader(
			statusResponse( {
				agent_job: {
					status: 'warnings_pending',
					to_status: 'review',
					soft_warnings: [
						{ code: 'soft_check_failed', message: 'Check this.' },
					],
					comment: '',
				},
			} ),
			() =>
				Promise.reject( {
					code: 'forbidden_transition',
					message: 'Not yours to continue.',
				} )
		);

		const proceed = await screen.findByRole( 'button', {
			name: 'Continue',
		} );
		await act( async () => {
			proceed.click();
		} );

		await waitFor( () =>
			expect( createErrorNotice ).toHaveBeenCalledWith(
				'Not yours to continue.',
				expect.anything()
			)
		);
	} );

	/**
	 * Moving the stage while its agent runs stops the agent. The server allows
	 * it, so the only thing between the author and that is this question.
	 */
	it( 'asks before a move that would stop a running agent', async () => {
		await renderHeader( statusResponse( { agent_pending: true } ) );

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Send to Review' } )
			).click();
		} );

		expect(
			await screen.findByText( 'This changes the workflow' )
		).toBeInTheDocument();

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
		} );

		expect( transitionPosts() ).toHaveLength( 0 );
	} );

	/**
	 * A status read can withdraw the transition an open assignee popover
	 * belongs to — someone else moved the post. Submitting it then would fire a
	 * move the stage no longer declares, so the popover goes.
	 */
	it( 'drops the assignee popover when its transition is withdrawn', async () => {
		seedEditorStore( {
			roles: [ { slug: 'editor', name: 'Editor' } ],
		} );
		const assign = {
			...TO_REVIEW,
			inputs: [
				{
					type: 'assignment',
					assignee_type: 'role',
					meta_key: 'wfp_a1_assignee',
					label: 'Pick a reviewer',
				},
			],
		};
		await renderHeader( statusResponse( { transitions: [ assign ] } ) );

		await act( async () => {
			(
				await screen.findByRole( 'button', { name: 'Send to Review' } )
			).click();
		} );
		expect(
			await screen.findByRole( 'dialog', { name: 'Pick a reviewer' } )
		).toBeInTheDocument();

		await act( async () => {
			dispatch( STORE_NAME ).receiveWorkflowStatus(
				statusResponse( { transitions: [ TO_LIVE ] } )
			);
		} );

		expect(
			screen.queryByRole( 'dialog', { name: 'Pick a reviewer' } )
		).not.toBeInTheDocument();
		expect( transitionPosts() ).toHaveLength( 0 );
	} );

	/**
	 * An agent that finishes onto a held route may have written the post
	 * already. When it has, the editor still holds the copy from before it
	 * ran, so Continue moves the post on what the database holds and saves
	 * nothing over it.
	 */
	it( 'continues an agent-held route without saving over the agent', async () => {
		jest.useFakeTimers();

		try {
			await renderHeader(
				statusResponse( { agent_pending: true, transitions: [] } )
			);
			await act( async () => {} );

			apiFetch.mockImplementation( ( { path } ) =>
				Promise.resolve(
					path === TRANSITION_PATH
						? statusResponse()
						: statusResponse( {
								transitions: [],
								agent_job: {
									status: 'warnings_pending',
									to_status: 'review',
									soft_warnings: [
										{
											code: 'soft_check_failed',
											message: 'Check this.',
										},
									],
									comment: '',
								},
							} )
				)
			);
			setCoreEditor( { dirty: true } );

			await act( async () => {
				jest.advanceTimersByTime( 5000 );
			} );

			const proceed = await screen.findByRole( 'button', {
				name: 'Continue',
			} );
			await act( async () => {
				proceed.click();
			} );

			// The author has typed since; the agent's version is what moves.
			expect(
				await screen.findByText( 'Unsaved changes' )
			).toBeInTheDocument();
			expect( transitionPosts() ).toHaveLength( 0 );
			await pressDialogButton( 'Discard my changes' );

			await waitFor( () =>
				expect( transitionPosts() ).toEqual( [
					expect.objectContaining( {
						to_status: 'review',
						acknowledge_warnings: true,
					} ),
				] )
			);
			// The agent-held dialog is a transition, never a Go back.
			expect(
				apiFetch.mock.calls.filter( ( [ { path } ] ) =>
					String( path ).endsWith( '/agent-revert' )
				)
			).toHaveLength( 0 );
			expect( savePost ).not.toHaveBeenCalled();
			await storedPostIsShown();
		} finally {
			jest.useRealTimers();
		}
	} );

	/**
	 * A run stopped at the publish boundary has finished too. When the agent
	 * wrote the post before its move was held, whichever of the offered moves
	 * a person takes from this editor moves the agent's version, and saves
	 * nothing over it. The other route is the one pressed here, so the
	 * publish confirmation stays out of the way.
	 */
	it( 'moves on from a run held at the publish boundary without saving over the agent', async () => {
		jest.useFakeTimers();

		try {
			await renderHeader(
				statusResponse( { agent_pending: true, transitions: [] } )
			);
			await act( async () => {} );

			apiFetch.mockImplementation( ( { path } ) =>
				Promise.resolve(
					path === TRANSITION_PATH
						? statusResponse()
						: statusResponse( {
								transitions: [ TO_REVIEW, TO_LIVE ],
								agent_job: {
									status: 'failed',
									error: 'The agent run completed, but attempted to publish this post. AI stages are not permitted to publish.',
									held: {
										to: 'live',
										label: 'Live',
										outcome: 'pass',
									},
								},
							} )
				)
			);
			setCoreEditor( { dirty: true } );

			await act( async () => {
				jest.advanceTimersByTime( 5000 );
			} );

			await pressSendToReview();

			// The author has typed since; the agent's version is what moves.
			expect(
				await screen.findByText( 'Unsaved changes' )
			).toBeInTheDocument();
			expect( transitionPosts() ).toHaveLength( 0 );
			await pressDialogButton( 'Discard my changes' );

			await waitFor( () =>
				expect( transitionPosts() ).toEqual( [
					expect.objectContaining( { to_status: 'review' } ),
				] )
			);
			expect( savePost ).not.toHaveBeenCalled();
			await storedPostIsShown();
		} finally {
			jest.useRealTimers();
		}
	} );

	/**
	 * A stage agent that only returns a verdict writes nothing. The post the
	 * database holds is then the one the editor loaded, so there is nothing
	 * of the agent's to save over: the edits are saved and the move goes
	 * ahead, with no question.
	 */
	it( 'saves the edits and moves, unasked, when the held run left the stored post as it was', async () => {
		jest.useFakeTimers();

		try {
			await renderHeader(
				statusResponse( { agent_pending: true, transitions: [] } )
			);
			await act( async () => {} );

			apiFetch.mockImplementation( ( { path } ) =>
				Promise.resolve(
					path === TRANSITION_PATH
						? statusResponse()
						: statusResponse( {
								transitions: [ TO_REVIEW, TO_LIVE ],
								agent_job: {
									status: 'failed',
									error: 'The agent run completed, but attempted to publish this post. AI stages are not permitted to publish.',
									held: {
										to: 'live',
										label: 'Live',
										outcome: 'pass',
									},
								},
							} )
				)
			);
			storedPostChanged.mockResolvedValue( false );
			setCoreEditor( { dirty: true } );

			await act( async () => {
				jest.advanceTimersByTime( 5000 );
			} );

			await pressSendToReview();

			await waitFor( () =>
				expect( transitionPosts() ).toEqual( [
					expect.objectContaining( { to_status: 'review' } ),
				] )
			);
			expect( savePost ).toHaveBeenCalledTimes( 1 );
			expect(
				screen.queryByText( 'Unsaved changes' )
			).not.toBeInTheDocument();
			expect( storedPostChanged ).toHaveBeenCalledWith(
				expect.anything(),
				'post',
				42
			);
			// Asked once: the answer stands for the save that follows.
			expect( storedPostChanged ).toHaveBeenCalledTimes( 1 );

			// Nothing was given up, so nothing is discarded or reloaded.
			await act( async () => {
				jest.advanceTimersByTime( 800 );
			} );
			expect( discardPostEdits ).not.toHaveBeenCalled();
			expect( reloads() ).toBe( 0 );
		} finally {
			jest.useRealTimers();
		}
	} );

	it( 'stops the move when the stored post cannot be read', async () => {
		jest.useFakeTimers();

		try {
			await agentFinishesUnderEdits();
			storedPostChanged.mockRejectedValue( new Error( 'offline' ) );
			await pressSendToReview();

			await waitFor( () =>
				expect( createErrorNotice ).toHaveBeenCalledWith(
					'Could not check the saved post for changes. Try again.',
					expect.anything()
				)
			);
			expect(
				screen.queryByText( 'Unsaved changes' )
			).not.toBeInTheDocument();
			expect( transitionPosts() ).toHaveLength( 0 );
			expect( savePost ).not.toHaveBeenCalled();
		} finally {
			jest.useRealTimers();
		}
	} );

	/**
	 * A stage agent that sends a post back leaves its reason as the move's
	 * comment, which only the history shows. The post otherwise looks as it
	 * did, so the next person to open it is told why it is where it is, in an
	 * editor notice that needs no panel open.
	 */
	describe( 'the note a stage agent left with its move', () => {
		const AGENT_NOTE = {
			ability_id: 'workflow-agent-copy-edit/copy-edit',
			label: 'Copy edit',
			outcome: 'fail',
			from_label: 'Copy desk',
			comment:
				'The edit was larger than a copy edit: it changed 19% of the words (limit 15%).',
			created_at: '2026-12-03 12:00:00',
		};
		const NOTICE_ID = 'vip-workflows-agent-note';

		it( 'tells the person why the agent moved the post here', async () => {
			await renderHeader( statusResponse( { agent_note: AGENT_NOTE } ) );

			await waitFor( () =>
				expect( createInfoNotice ).toHaveBeenCalledWith(
					'Copy edit moved this post here: The edit was larger than a copy edit: it changed 19% of the words (limit 15%).',
					expect.objectContaining( {
						id: NOTICE_ID,
						isDismissible: true,
					} )
				)
			);
		} );

		it( 'names no agent it cannot name', async () => {
			await renderHeader(
				statusResponse( {
					agent_note: { ...AGENT_NOTE, label: '' },
				} )
			);

			await waitFor( () =>
				expect( createInfoNotice ).toHaveBeenCalledWith(
					'An AI agent moved this post here: The edit was larger than a copy edit: it changed 19% of the words (limit 15%).',
					expect.objectContaining( { id: NOTICE_ID } )
				)
			);
		} );

		it( 'says it once, however often the status is read', async () => {
			await renderHeader( statusResponse( { agent_note: AGENT_NOTE } ) );
			await waitFor( () =>
				expect( createInfoNotice ).toHaveBeenCalledTimes( 1 )
			);

			await act( async () => {
				dispatch( STORE_NAME ).receiveWorkflowStatus(
					statusResponse( { agent_note: { ...AGENT_NOTE } } )
				);
			} );

			expect( createInfoNotice ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'takes the notice down once the post has moved on', async () => {
			await renderHeader( statusResponse( { agent_note: AGENT_NOTE } ) );
			await waitFor( () =>
				expect( createInfoNotice ).toHaveBeenCalledTimes( 1 )
			);
			removeNotice.mockClear();

			await act( async () => {
				dispatch( STORE_NAME ).receiveWorkflowStatus(
					statusResponse( { agent_note: null } )
				);
			} );

			expect( removeNotice ).toHaveBeenCalledWith( NOTICE_ID );
		} );

		it( 'says nothing when there is no note', async () => {
			await renderHeader( statusResponse( { agent_note: null } ) );
			await act( async () => {} );

			expect( createInfoNotice ).not.toHaveBeenCalled();
		} );
	} );

	/**
	 * A move into an AI stage can start from the header with the sidebar
	 * closed, so waiting on the agent cannot be the sidebar panel's job: the
	 * flow polls, and offers the reload once the agent has rewritten a post
	 * the editor holds unsaved edits to.
	 */
	it( 'follows a stage agent with no sidebar open', async () => {
		jest.useFakeTimers();

		try {
			await agentFinishesUnderEdits();

			await screen.findByRole( 'button', { name: 'Send to Review' } );
			expect( createInfoNotice ).toHaveBeenCalledWith(
				expect.stringContaining( 'The agent updated this post' ),
				expect.objectContaining( { actions: expect.any( Array ) } )
			);
		} finally {
			jest.useRealTimers();
		}
	} );

	/**
	 * Once the agent has outrun the editor, the database holds its version
	 * and the screen an older copy with edits on top. Saving would undo the
	 * agent, and moving without saving leaves the edits behind — so the
	 * move says so, tells the author how to keep the edits, and leads with
	 * the answer that loses nothing.
	 */
	it( 'asks before a move would leave unsaved edits behind an agent’s newer version', async () => {
		jest.useFakeTimers();

		try {
			await agentFinishesUnderEdits();
			await pressSendToReview();

			expect(
				await screen.findByText( 'Unsaved changes' )
			).toBeInTheDocument();
			expect(
				screen.getByText(
					'A recent AI agent run updated this post after you opened it, so your changes were made to an older version. To keep them, cancel, copy your changes somewhere, reload the page, and add them again.'
				)
			).toBeInTheDocument();
			expect(
				screen.getByRole( 'button', { name: 'Cancel' } )
			).toHaveClass( 'is-primary' );
			const discard = screen.getByRole( 'button', {
				name: 'Discard my changes',
			} );
			expect( discard ).toHaveClass( 'is-secondary' );
			expect( discard ).toHaveClass( 'is-destructive' );
			// Cancel leads from the primary's place, after the other button.
			const order = screen
				.getAllByRole( 'button' )
				.map( ( button ) => button.textContent );
			expect( order.indexOf( 'Cancel' ) ).toBeGreaterThan(
				order.indexOf( 'Discard my changes' )
			);
			expect( transitionPosts() ).toHaveLength( 0 );
		} finally {
			jest.useRealTimers();
		}
	} );

	it( 'moves the agent’s version without saving over it when the edits are discarded', async () => {
		jest.useFakeTimers();

		try {
			await agentFinishesUnderEdits();
			await pressSendToReview();
			await pressDialogButton( 'Discard my changes' );

			await waitFor( () =>
				expect( transitionPosts() ).toHaveLength( 1 )
			);
			expect( savePost ).not.toHaveBeenCalled();
			// Discarded for real: out of the editor, so a later Update cannot
			// save them over the agent's version, and the stored post is shown.
			await storedPostIsShown();
		} finally {
			jest.useRealTimers();
		}
	} );

	it( 'leaves the post where it is when that is cancelled', async () => {
		jest.useFakeTimers();

		try {
			await agentFinishesUnderEdits();
			await pressSendToReview();
			await pressDialogButton( 'Cancel' );

			await act( async () => {
				jest.advanceTimersByTime( 800 );
			} );
			expect( reloads() ).toBe( 0 );
			expect( discardPostEdits ).not.toHaveBeenCalled();
			expect( transitionPosts() ).toHaveLength( 0 );
			expect( savePost ).not.toHaveBeenCalled();
			expect( createErrorNotice ).not.toHaveBeenCalled();
		} finally {
			jest.useRealTimers();
		}
	} );

	it( 'moves without asking once the edits are gone', async () => {
		jest.useFakeTimers();

		try {
			await agentFinishesUnderEdits();
			setCoreEditor( { dirty: false } );
			await pressSendToReview();

			await waitFor( () =>
				expect( transitionPosts() ).toHaveLength( 1 )
			);
			expect(
				screen.queryByText( 'Unsaved changes' )
			).not.toBeInTheDocument();
			// Nothing unsaved, so there is nothing to compare or to discard.
			expect( storedPostChanged ).not.toHaveBeenCalled();
			expect( discardPostEdits ).not.toHaveBeenCalled();
			expect( savePost ).not.toHaveBeenCalled();
		} finally {
			jest.useRealTimers();
		}
	} );

	/**
	 * A clean editor reloads a moment after its stage agent finishes. Any
	 * status read in that moment re-renders the flow, and must not cancel the
	 * reload: the finished edge is not seen twice, so a cancelled reload
	 * leaves the editor holding the pre-agent copy for its next save.
	 */
	it( 'still reloads when a status read lands inside the reload delay', async () => {
		jest.useFakeTimers();

		try {
			await renderHeader(
				statusResponse( { agent_pending: true, transitions: [] } )
			);
			await act( async () => {} );

			apiFetch.mockImplementation( () =>
				Promise.resolve( statusResponse() )
			);
			await act( async () => {
				jest.advanceTimersByTime( 5000 );
			} );
			await screen.findByRole( 'button', { name: 'Send to Review' } );

			await act( async () => {
				jest.advanceTimersByTime( 400 );
			} );
			await act( async () => {
				dispatch( STORE_NAME ).receiveWorkflowStatus(
					statusResponse()
				);
			} );
			expect( reloads() ).toBe( 0 );

			await act( async () => {
				jest.advanceTimersByTime( 400 );
			} );
			expect( reloads() ).toBe( 1 );
			expect( console ).toHaveErrored();
		} finally {
			jest.useRealTimers();
		}
	} );

	/**
	 * The reason tooltip must not be something the button is wrapped in only
	 * while it is held: that swaps the element at its position, React rebuilds
	 * the button, and focus — and any popover anchored to it — is dropped.
	 */
	it( 'keeps the same button when its lock is released', async () => {
		await renderHeader(
			statusResponse( {
				transitions: [
					{
						...TO_LIVE,
						_locked: true,
						_locked_reason: 'Fill in Section first.',
					},
					TO_REVIEW,
				],
			} )
		);

		const held = await screen.findByRole( 'button', {
			name: 'Publish Now',
		} );

		await act( async () => {
			dispatch( STORE_NAME ).receiveWorkflowStatus(
				statusResponse( { transitions: [ TO_LIVE, TO_REVIEW ] } )
			);
		} );

		const released = screen.getByRole( 'button', { name: 'Publish Now' } );
		expect( released ).not.toHaveAttribute( 'aria-disabled', 'true' );
		expect( released ).toBe( held );
	} );
} );
