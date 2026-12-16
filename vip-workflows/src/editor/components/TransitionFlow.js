/**
 * Transition Flow — everything that happens between pressing a transition and
 * the post arriving at its new stage.
 *
 * Two surfaces start moves: the transition rail in the Workflow panel, and
 * the split button that stands in the editor header. A move can stop to ask
 * something on the way — whether to interrupt a running agent, whether to take
 * the post live, who to assign — and can come back refused or with warnings to
 * acknowledge. None of that may belong to the surface that was pressed. The
 * panel's rail exists only while the panel is open; the header's sits in a
 * dropdown that closes the moment focus leaves it, so a dialog owned by either
 * would be unmounted mid-question.
 *
 * So this component is mounted once, at the plugin root beside the save guard,
 * and owns the whole flow. Surfaces hand it a request through the editor store
 * (`requestTransition`) and read the move in flight back out of it
 * (`getTransitioningTo`), which is what keeps the rail and the header button
 * disabled together while either one's move runs.
 *
 * Following a move into an AI stage is part of the same job, for the same
 * reason: the header can start one with the panel closed, so the poll that
 * waits for the agent and the reload that brings its rewrite into the editor
 * live here too, not in the workflow panel.
 *
 * @package
 */

import { useEffect, useRef, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { useSelect, useDispatch, useRegistry } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { store as editPostStore } from '@wordpress/edit-post';
import { store as noticesStore } from '@wordpress/notices';
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../store';
import { useConfirm, CONFIRM_ALTERNATIVE } from '../../common/use-confirm';
import { recordTracksEvent } from '../../common/tracks';
import {
	getAgentInterruptWarning,
	getCoEditingRefusal,
	getLiveEditsConfirmLabel,
	getLiveEditsConfirmTitle,
	getLiveEditsWarning,
	getStatusChangeConfirmLabel,
	getStatusChangeConfirmTitle,
} from '../../common/confirm-workflow-side-effect';
import { useHasOtherEditorsOpen } from '../co-editing';
import { refreshPostEntity } from '../refresh-post-entity';
import { discardPostEdits, storedPostChanged } from '../stored-post';
import {
	REQUIRED_METADATA_LOCK,
	useRequiredMetadataGate,
} from '../required-metadata';
import { TransitionAssignmentPopover } from './TransitionInputPopover';
import { ToolFailuresModal } from '../../common/ToolFailuresModal';
import { useWorkflowPanelSwitchedOff } from './WorkflowPanelRecovery';
import { PrePublishConfirm } from './PrePublishConfirm';

/**
 * The id a refusal reported from the header is posted under, so a second
 * refusal replaces the first rather than stacking beneath it.
 *
 * @type {string}
 */
export const HEADER_NOTICE_ID = 'vip-workflows-transition-refused';

/**
 * The id of the notice offering a reload after a stage agent rewrote the post
 * under unsaved edits.
 *
 * @type {string}
 */
const AGENT_REFRESH_NOTICE_ID = 'vip-workflows-agent-refresh';

/**
 * The editor notice that says why a stage agent moved the post here.
 *
 * @type {string}
 */
const AGENT_EXIT_REASON_NOTICE_ID = 'vip-workflows-agent-exit-reason';

/**
 * The code a move is abandoned under when the author backs out of one of its
 * questions. Nothing was written, so nothing is reported.
 *
 * @type {string}
 */
const MOVE_CANCELLED = 'vip_workflows_move_cancelled';

/**
 * Resolves once core is not in the middle of saving the post.
 *
 * savePost() returns at once, without saving, while another save is in flight
 * — the Save draft pressed a moment ago, the autosave tick — and the post
 * still reads as dirty until that one lands. Asked then, the flow would take a
 * save that is about to succeed for one that failed.
 *
 * @param {Object} registry Data registry.
 * @return {Promise<void>} Settles when no save is in flight.
 */
function whenSaveSettles( registry ) {
	const { isSavingPost } = registry.select( editorStore );

	return new Promise( ( resolve ) => {
		if ( ! isSavingPost() ) {
			resolve();
			return;
		}

		const unsubscribe = registry.subscribe( () => {
			if ( ! isSavingPost() ) {
				unsubscribe();
				resolve();
			}
		} );
	} );
}

/**
 * Whether a held Go back's question still describes the post.
 *
 * True while the post is still failed at the stage the question was asked
 * about, with the same stage to go back to.
 *
 * @param {Object} modal    The open warnings dialog's state.
 * @param {Object} workflow The current workflow status.
 * @return {boolean} Whether Continue may send the acknowledgement.
 */
function isHeldRevertCurrent( modal, workflow ) {
	return (
		workflow?.agent_job?.status === 'failed' &&
		!! modal?.fromStatus &&
		workflow?.current?.key === modal.fromStatus &&
		workflow?.agent_job?.revert_to?.key === modal.toStatus
	);
}

/**
 * Runs the transitions the rail and the header button ask for.
 *
 * @return {JSX.Element} The flow's dialogs, whichever are open.
 */
export function TransitionFlow() {
	const { postId, postType, savedStatus, workflow, request } = useSelect(
		( select ) => {
			const s = select( STORE_NAME );
			return {
				postId: s.getPostId(),
				postType: s.getPostType(),
				// The committed status, for the publish confirm: the server
				// decides the boundary crossing against what is persisted, so
				// an unsaved status edit must not change whether we ask.
				savedStatus:
					select( editorStore ).getCurrentPostAttribute( 'status' ),
				workflow: s.getWorkflowStatus(),
				request: s.getTransitionRequest(),
			};
		},
		[]
	);

	// The stage's ways out with the required-metadata locks re-decided against
	// the editor's fields — the same list the rail and the header button draw,
	// so a move they offer is a move this flow will run. See
	// required-metadata.js.
	const { transitions } = useRequiredMetadataGate();
	// Whether the required-field rows this dialog points at are reachable
	// only through a Workflow panel switched off in Preferences → Panels.
	const workflowPanelSwitchedOff = useWorkflowPanelSwitchedOff();

	// Whether someone else is in this post, which holds AI stages back (see
	// co-editing.js).
	const otherEditorsOpen = useHasOtherEditorsOpen( postId, postType );

	const [ toolFailures, setToolFailures ] = useState( null ); // blocked transition details
	const [ warningsModal, setWarningsModal ] = useState( null ); // { kind: 'transition'|'revert', fromStatus (revert only), toStatus, warnings, inputData, comment }
	/*
	 * The transition currently asking for an assignee.
	 *
	 * A transition carries at most one assignment — the write gate refuses two —
	 * so this is one request, not a queue. Dismissing its popover abandons the
	 * transition: nothing is written until the move happens, so backing out
	 * costs the post nothing.
	 */
	const [ assignmentRequest, setAssignmentRequest ] = useState( null ); // { toStatus, input, transitionLabel, anchor, initialValue }

	// The pre-publish step a publishing move is waiting on, with the resolver
	// its answer settles. See PrePublishConfirm.
	const [ prePublish, setPrePublish ] = useState( null ); // { stageLabel, scheduled, isPrivate, resolve }

	// Which surface asked for the move being run, so its refusal is reported
	// where the author is looking. Survives the warnings re-fire, which is the
	// same move continued. 'header' is the editor's own notice area, which is
	// on screen whatever sidebar is open — so it is also where a refusal goes
	// when no surface asked (the agent-held warnings below).
	const sourceRef = useRef( 'panel' );

	// Whether an agent job has been seen pending in this session, so the
	// pending → finished edge can be acted on.
	const wasAgentPendingRef = useRef( false );

	// Set once a stage agent has finished under this editor and no reload
	// followed — unsaved edits were in the way, or its route is being held.
	// Until a reload the database holds what the agent wrote and the editor an
	// older copy, so a move must not save that copy back over it.
	const agentOutranEditorRef = useRef( false );

	// The answers the author has given about the move in flight: publish a
	// live post's edits (`liveEdits`), save a live post's meta boxes or not
	// (`metaBoxes`), discard unsaved edits so the stored post moves
	// (`discardEdits`). Asked when the move is pressed and re-checked just
	// before its save, so the second look asks only about what changed in
	// between. `liveEdits` holds the edits object the yes was given for, so
	// an edit made after it is asked about again. A new move starts with none.
	const consentRef = useRef( {} );

	// The stage last announced, and whether its agent was running then.
	const announcedRef = useRef( null );

	// The reload that follows a stage agent into a clean editor. Kept here,
	// not in the effect that starts it: that effect re-runs on every status
	// read, and a read landing inside the delay would cancel the reload in
	// its cleanup, with nothing to start it again — the pending → finished
	// edge has already been spent. The editor would keep the pre-agent copy,
	// and its next save would write that back over the agent's work. Only
	// leaving the editor stops it.
	const reloadTimerRef = useRef( null );
	useEffect( () => () => clearTimeout( reloadTimerRef.current ), [] );

	const { savePost } = useDispatch( editorStore );
	const {
		createErrorNotice,
		createInfoNotice,
		createWarningNotice,
		removeNotice,
	} = useDispatch( noticesStore );
	const {
		fetchWorkflowStatus,
		receiveWorkflowStatus,
		clearTransitionRequest,
		rerunAgentStage,
		revertAgentStage,
		setTransitioningTo,
		setTransitionError,
		showWorkflowPanel,
	} = useDispatch( STORE_NAME );
	const registry = useRegistry();
	const [ confirm, confirmDialog ] = useConfirm();

	const agentIsPending = !! workflow?.agent_pending;
	const agentJobState = workflow?.agent_job;
	const transitioning = useSelect(
		( select ) => select( STORE_NAME ).isTransitioning(),
		[]
	);

	const reportError = ( message ) => {
		if ( 'header' === sourceRef.current ) {
			createErrorNotice( message, {
				id: HEADER_NOTICE_ID,
				isDismissible: true,
			} );
			return;
		}
		setTransitionError( message );
	};

	const clearErrors = () => {
		setTransitionError( null );
		removeNotice( HEADER_NOTICE_ID );
	};

	// A held Go back asks about one failed job and its way back. When a status
	// read shows the post somewhere else, the question no longer applies.
	useEffect( () => {
		if (
			warningsModal?.kind === 'revert' &&
			! isHeldRevertCurrent( warningsModal, workflow )
		) {
			setWarningsModal( null );
		}
	}, [ warningsModal, workflow ] );

	// Why a stage agent moved the post to this stage, said once where it is
	// seen without opening anything. An agent that sends a post back leaves
	// its reason as the move's comment, and the post otherwise looks exactly
	// as it did — so the next person sends it again and gets the same answer.
	// An editor notice rather than something drawn in the panel alone, which
	// is closed until someone opens it. Keyed on the move, so a poll that
	// reads the same reason says nothing new, and a later move by the same
	// agent is told again. Taken down when the post moves on.
	const agentExitReason = workflow?.agent_exit_reason;
	const agentExitReasonKey = agentExitReason?.comment
		? `${ agentExitReason.created_at }|${ agentExitReason.ability_id }|${ agentExitReason.comment }`
		: '';
	const shownAgentExitReasonRef = useRef( '' );
	useEffect( () => {
		if ( agentExitReasonKey === shownAgentExitReasonRef.current ) {
			return;
		}
		const hadReason = '' !== shownAgentExitReasonRef.current;
		shownAgentExitReasonRef.current = agentExitReasonKey;

		if ( ! agentExitReasonKey ) {
			if ( hadReason ) {
				removeNotice( AGENT_EXIT_REASON_NOTICE_ID );
			}
			return;
		}

		createInfoNotice(
			agentExitReason.label
				? sprintf(
						/* translators: 1: the agent's name, e.g. "Copy edit". 2: the reason the agent gave. */
						__(
							'%1$s moved this post here: %2$s',
							'vip-workflows'
						),
						agentExitReason.label,
						agentExitReason.comment
					)
				: sprintf(
						/* translators: %s: the reason the agent gave. */
						__(
							'An AI agent moved this post here: %s',
							'vip-workflows'
						),
						agentExitReason.comment
					),
			{ id: AGENT_EXIT_REASON_NOTICE_ID, isDismissible: true }
		);
		// eslint-disable-next-line react-hooks/exhaustive-deps -- keyed on the reason's identity; the object is a new one on every status read
	}, [ agentExitReasonKey, createInfoNotice, removeNotice ] );

	// While an agent is working, poll so every surface picks up the outcome
	// (transition away, or fail-in-place) without a manual reload.
	useEffect( () => {
		if ( ! agentIsPending ) {
			return;
		}

		const interval = setInterval( () => fetchWorkflowStatus(), 5000 );
		return () => clearInterval( interval );
	}, [ agentIsPending, fetchWorkflowStatus ] );

	// Announce every stage change, from wherever it came — the rail, the
	// header, an agent routing on, another person's move picked up by a poll.
	// Here and not in the rail: the rail is only mounted while the panel or
	// the header dropdown is open, and a move started from the header closes
	// the dropdown as it starts.
	useEffect( () => {
		const current = workflow?.current;
		const prev = announcedRef.current;

		if ( ! current ) {
			announcedRef.current = null;
			return;
		}

		announcedRef.current = { current, agentPending: agentIsPending };

		if ( ! prev || prev.current.key === current.key ) {
			return;
		}

		const lastRun = workflow.agent_last_run;
		const agentRouted =
			prev.agentPending &&
			lastRun?.stage_key === prev.current.key &&
			lastRun?.to === current.key;

		speak(
			agentRouted
				? sprintf(
						/* translators: 1: the agent stage's label, 2: the new stage's label. */
						__( '%1$s finished. Moved to %2$s.', 'vip-workflows' ),
						prev.current.label || '',
						current.label || ''
					)
				: sprintf(
						/* translators: %s: the new stage's label. */
						__( 'Moved to %s.', 'vip-workflows' ),
						current.label || ''
					),
			'polite'
		);
	}, [ workflow, agentIsPending ] );

	// When a stage agent finishes, the post it rewrote lives in the database but
	// this open editor still shows the pre-agent content. React to the pending →
	// finished edge: auto-reload when the editor is clean (nothing to lose), or
	// offer a reload when there are unsaved edits so we never discard the
	// user's in-progress work without asking. The offer is an editor notice
	// rather than something drawn in the panel, which may not be open.
	useEffect( () => {
		const wasPending = wasAgentPendingRef.current;
		wasAgentPendingRef.current = agentIsPending;

		// Only act on a pending → not-pending edge we actually observed this
		// session (ignore the initial mount and steady states).
		if ( ! wasPending || agentIsPending ) {
			return;
		}

		// A fail-in-place or held warning keeps the post in the AI stage; its
		// dedicated UI handles the next human action and no refresh is needed.
		if (
			[ 'failed', 'warnings_pending' ].includes( agentJobState?.status )
		) {
			// A held route is a finished run, whether soft warnings held it or
			// the publish boundary did: the agent may have written before it
			// was stopped, and the move that follows must not save the
			// editor's copy over what it wrote. decideSave looks.
			if (
				'warnings_pending' === agentJobState.status ||
				agentJobState.held
			) {
				agentOutranEditorRef.current = true;
			}
			return;
		}

		// The agent finished and routed the post onward. Pull its result in.
		if ( registry.select( editorStore ).isEditedPostDirty() ) {
			// A: let the user choose (keeps edits).
			agentOutranEditorRef.current = true;
			createInfoNotice(
				__(
					'The agent updated this post. Reloading discards unsaved edits.',
					'vip-workflows'
				),
				{
					id: AGENT_REFRESH_NOTICE_ID,
					isDismissible: true,
					actions: [
						{
							label: __( 'Reload', 'vip-workflows' ),
							onClick: () => window.location.reload(),
							variant: 'primary',
						},
					],
				}
			);
		} else if ( ! reloadTimerRef.current ) {
			// B: clean editor — reload discards nothing. Held just long
			// enough for the rail's outcome flash and the announcement to
			// land first; nobody clicked, so the flash is the only thing
			// saying which way the agent routed. Started once: see
			// reloadTimerRef.
			reloadTimerRef.current = setTimeout(
				() => window.location.reload(),
				800
			);
		}
	}, [
		agentIsPending,
		workflow,
		agentJobState,
		registry,
		createInfoNotice,
	] );

	// A stage agent cannot decide whether to proceed past a soft warning. Its
	// held route uses the same confirmation dialog as a human-started
	// transition, then retries the exact destination as the current person.
	useEffect( () => {
		if ( agentJobState?.status !== 'warnings_pending' ) {
			return;
		}

		// Nobody pressed anything for this dialog to open, and the panel may
		// be closed, so a refusal of its Continue goes to the editor notice.
		sourceRef.current = 'header';
		consentRef.current = {};

		setWarningsModal( {
			kind: 'transition',
			toStatus: agentJobState.to_status,
			warnings: agentJobState.soft_warnings,
			inputData: null,
			comment: agentJobState.comment,
		} );
	}, [ agentJobState ] );

	// A workflow refresh can withdraw the transition an open input popover
	// belongs to (another user moved the post, an agent finished, polling
	// re-read the stage). Drop a stored request whose destination is no longer
	// offered: committing it would fire a move the current stage does not
	// declare — and the request also holds `anchor`, a raw DOM node the
	// Popover uses verbatim (no isConnected guard upstream), so a re-key must
	// never leave a popover anchored to a detached node.
	useEffect( () => {
		const offered = ( to ) => transitions.some( ( t ) => t.to === to );

		if ( assignmentRequest && ! offered( assignmentRequest.toStatus ) ) {
			setAssignmentRequest( null );
		}
	}, [ transitions, assignmentRequest ] );

	/**
	 * Decides whether the move about to run saves the post first, asking the
	 * author whatever that decision needs from them.
	 *
	 * A move is judged, and acted on, against the *persisted* post: an AI
	 * stage runs its agent against the database row, a required metadata
	 * field is read with get_post_meta(), and the next person in the workflow
	 * opens what was saved. The author's unsaved edits are only in the editor
	 * store. So a dirty post is saved first, every time — the header button
	 * stands where Publish did, and pressing it carries the same promise that
	 * the work on screen is the work that moves on. Where that promise cannot
	 * be kept silently, the author is told:
	 *
	 * - A stage agent has outrun the editor: the database holds what the agent
	 *   wrote and the editor an older copy, so saving would undo the agent's
	 *   work. The move goes on without a save — but over unsaved edits only
	 *   once the author has chosen to discard them. A run that changed none of
	 *   the stored text has outrun nothing: the edits are saved as on any move.
	 * - Unsaved edits core will not save (no title, no content, no excerpt):
	 *   savePost() would return without a request and the next stage would get
	 *   the older stored copy. The move is stopped.
	 * - A live post's save is an Update: unsaved edits go public, and stay
	 *   public if the move is then refused. Asked first.
	 * - Classic meta boxes are a form core posts after its own save, and
	 *   isEditedPostDirty() cannot see them. Short of live the post is saved
	 *   whenever the screen has them, as core's Publish would — nothing goes
	 *   public. On a live post that save publishes whatever changed in them,
	 *   and nothing here can tell whether anything did, so the author chooses.
	 *
	 * Run twice per move: when it is pressed, so the questions come before an
	 * assignee is picked, and again just before the save, after a save in
	 * flight has landed — the post can become dirty in between. Answers are
	 * kept in consentRef, so the second run asks only about what is new: a
	 * yes to a live post's edits covers only the edits it was given for.
	 *
	 * @return {Promise<boolean>} Whether to save before the move. Rejects
	 *                            with MOVE_CANCELLED when the author backs
	 *                            out, or with an error to report.
	 */
	const decideSave = async () => {
		const editor = registry.select( editorStore );
		const consent = consentRef.current;
		const dirty = editor.isEditedPostDirty();
		const live = 'publish' === editor.getCurrentPostAttribute( 'status' );

		if ( agentOutranEditorRef.current ) {
			// Nothing unsaved, or the author has given the edits up for this
			// move: the stored post moves as it is.
			if ( ! dirty || consent.discardEdits ) {
				return false;
			}

			let changed;
			try {
				changed = await storedPostChanged( registry, postType, postId );
			} catch {
				// Unread, the stored post cannot be called unchanged, and
				// calling it changed would tell the author something nobody
				// knows. Nothing is saved and nothing moves.
				throw {
					code: 'stored_post_unread',
					message: __(
						'Could not check the saved post for changes. Try again.',
						'vip-workflows'
					),
				};
			}

			if ( changed ) {
				const discard = await confirm(
					__(
						'A recent AI agent run updated this post after you opened it, so your changes were made to an older version. To keep them, cancel, copy your changes somewhere, reload the page, and add them again.',
						'vip-workflows'
					),
					{
						title: __( 'Unsaved changes', 'vip-workflows' ),
						confirmLabel: __(
							'Discard my changes',
							'vip-workflows'
						),
						isDestructive: true,
						leadWithCancel: true,
					}
				);

				if ( true !== discard ) {
					throw { code: MOVE_CANCELLED };
				}
				consent.discardEdits = true;
				return false;
			}

			// The run stored no text the editor's copy lacks, so the editor
			// was not outrun and its edits are saved as on any other move.
			agentOutranEditorRef.current = false;
		}

		if ( dirty ) {
			if ( ! editor.isEditedPostSaveable() ) {
				throw {
					code: 'unsaveable',
					message: __(
						'Your edits can’t be saved without a title, content, or excerpt. Add one, or undo the edits.',
						'vip-workflows'
					),
				};
			}

			// A yes covers the edits on screen when it was given, not edits
			// made after it: those would go public unasked. Core's edits
			// object is replaced on every change, so a different object
			// means something was edited since, and the question comes again.
			// The loop also catches an edit landing while the dialog is open.
			let edits = live ? editor.getPostEdits() : null;
			while ( live && consent.liveEdits?.edits !== edits ) {
				const proceed = await confirm( getLiveEditsWarning(), {
					title: getLiveEditsConfirmTitle(),
					confirmLabel: getLiveEditsConfirmLabel(),
				} );

				if ( ! proceed ) {
					throw { code: MOVE_CANCELLED };
				}
				consent.liveEdits = { edits };
				edits = editor.getPostEdits();
			}
			return true;
		}

		if ( ! registry.select( editPostStore ).hasMetaBoxes() ) {
			return false;
		}

		if ( live && undefined === consent.metaBoxes ) {
			const choice = await confirm(
				__(
					'This post is live. Saving these fields publishes any changes to them.',
					'vip-workflows'
				),
				{
					title: __(
						'Save the fields below the editor?',
						'vip-workflows'
					),
					confirmLabel: __( 'Save and move', 'vip-workflows' ),
					alternativeLabel: __(
						'Move without saving',
						'vip-workflows'
					),
				}
			);

			if ( true !== choice && CONFIRM_ALTERNATIVE !== choice ) {
				throw { code: MOVE_CANCELLED };
			}
			consent.metaBoxes = true === choice;
		}

		return ( ! live || consent.metaBoxes ) && editor.isEditedPostSaveable();
	};

	/**
	 * Save the post first when decideSave() says so, and confirm it took.
	 *
	 * Waits out a save core already has in flight rather than racing it, then
	 * decides (the post can become dirty during that wait), then saves. Every
	 * request that has the server act on the post — a move, or running a stage
	 * agent again — goes through here, so the server judges the work on screen.
	 *
	 * @param {string} failureMessage What to report when the save fails.
	 * @return {Promise<void>} Resolves once the post is saved or needs no
	 *                         save. Rejects with MOVE_CANCELLED when the author
	 *                         backs out, or with an error to report.
	 */
	const saveFirst = ( failureMessage ) => {
		const editor = registry.select( editorStore );
		let saved = false;

		return whenSaveSettles( registry )
			.then( decideSave )
			.then( ( shouldSave ) => {
				saved = shouldSave;

				if ( ! saved ) {
					return;
				}

				// Core's own save controls stand down while saving is locked
				// — an upload still in flight, a plugin's pre-publish check —
				// but savePost() itself never asks.
				if ( editor.isPostSavingLocked() ) {
					throw {
						code: 'save_locked',
						message: __(
							'The post can’t be saved yet. Wait for uploads to finish, then try again.',
							'vip-workflows'
						),
					};
				}

				return savePost();
			} )
			.then( () => {
				// savePost() resolves even when the save request fails (the error
				// is recorded in the editor store, meta boxes' included). If it
				// failed, or the post is still dirty, the content never
				// persisted, so bail rather than send a request the server will
				// judge against a row that is not what the author is looking at.
				if (
					saved &&
					( editor.didPostSaveRequestFail() ||
						editor.isEditedPostDirty() )
				) {
					throw { code: 'save_failed', message: failureMessage };
				}
			} );
	};

	/**
	 * After a move the author made by discarding their unsaved edits: take the
	 * edits out of the editor, then show the stored post.
	 *
	 * Left in, the edits would stay on screen over a record re-read from the
	 * database, and a later Update would save them over the agent's version —
	 * the one thing the author was asked about and said no to. Cleared first,
	 * the reload meets a clean editor and has nothing to ask. It waits a
	 * moment, as the reload after an agent's own move does, so the move's
	 * announcement lands first.
	 */
	const showStoredPost = () => {
		discardPostEdits( registry, postType, postId );

		if ( ! reloadTimerRef.current ) {
			reloadTimerRef.current = setTimeout(
				() => window.location.reload(),
				800
			);
		}
	};

	/**
	 * Run a failed stage agent again, in place.
	 *
	 * The agent reads the stored post, so the author's unsaved edits are saved
	 * first on exactly the terms a move into an AI stage uses — the edits on
	 * screen are the edits it works from. Refused, like entering the stage,
	 * while another editor has the post open.
	 */
	const handleRerun = () => {
		consentRef.current = {};

		if ( otherEditorsOpen ) {
			reportError( getCoEditingRefusal() );
			return;
		}

		clearErrors();
		setTransitioningTo( workflow?.current?.key ?? null );

		saveFirst(
			__(
				'Could not save the post before running the agent again. Try again.',
				'vip-workflows'
			)
		)
			.then( () => rerunAgentStage() )
			.then( () => {
				if ( consentRef.current.discardEdits ) {
					showStoredPost();
				}
			} )
			.catch( ( err ) => {
				setTransitioningTo( null );

				if ( MOVE_CANCELLED === err?.code ) {
					return;
				}

				reportError(
					err?.message ||
						__(
							'Could not run the agent again. Try again.',
							'vip-workflows'
						)
				);
			} );
	};

	/**
	 * Move a post back from its failed AI stage to the stage it came from.
	 *
	 * The edge back can carry required tools, so the move can be held for
	 * soft warnings like any transition: the same dialog asks, and Continue
	 * sends it again with the acknowledgement. Go back does not save first.
	 *
	 * @param {boolean} acknowledgeWarnings Proceed despite soft warnings.
	 */
	const handleRevert = ( acknowledgeWarnings = false ) => {
		clearErrors();
		setToolFailures( null );

		revertAgentStage( { acknowledgeWarnings } )
			.then( ( response ) => {
				if (
					response?.warnings_pending &&
					response.soft_warnings?.length > 0
				) {
					// The question is about this failed job and its way
					// back; isHeldRevertCurrent() retires it if either
					// changes before it is answered.
					setWarningsModal( {
						kind: 'revert',
						fromStatus: workflow?.current?.key ?? null,
						toStatus: workflow?.agent_job?.revert_to?.key ?? null,
						warnings: response.soft_warnings,
					} );
					return;
				}

				setWarningsModal( null );

				// Held with nothing to show: nothing moved and there is
				// nothing to confirm, so re-read where the post is.
				if ( response?.warnings_pending ) {
					fetchWorkflowStatus();
				}
			} )
			.catch( ( err ) => {
				setWarningsModal( null );

				// A required tool on the edge back refused: the same
				// "Transition blocked" dialog a blocked transition opens,
				// listing which check failed. Without that list there is
				// nothing for the dialog to add, so the notice says it.
				const hardFailures = err?.data?.hard_failures;
				if (
					err?.code === 'tool_check_failed' &&
					Array.isArray( hardFailures ) &&
					hardFailures.length > 0
				) {
					setToolFailures( {
						code: err.code,
						message: err.message,
						hardFailures,
						softWarnings: err.data.soft_warnings || [],
					} );
					return;
				}

				reportError(
					err?.message ||
						__(
							'Could not move the post back. Try again.',
							'vip-workflows'
						)
				);
			} );
	};

	const handleTransition = (
		toStatus,
		acknowledgeWarnings = false,
		inputData = null,
		comment = ''
	) => {
		const editor = registry.select( editorStore );

		// Core can point the editor at another entity in place — "Edit
		// original" on a synced pattern, "Edit template" — while this plugin
		// stays mounted for the post the page was loaded with. Everything
		// below reads and saves the editor's current post, so a move run from
		// there would save the pattern and send on a post nobody saved.
		if ( editor.getCurrentPostId() !== postId ) {
			reportError(
				__(
					'Go back to the post before moving it through its workflow.',
					'vip-workflows'
				)
			);
			return;
		}

		// Refuse before saving anything: the agent's write and the shared
		// editing session would overwrite each other (see co-editing.js).
		const targetTransition = transitions.find( ( t ) => t.to === toStatus );
		const targetIsAiStage =
			!! targetTransition?.status_info?.agent?.ability_id;

		if ( targetIsAiStage && otherEditorsOpen ) {
			reportError( getCoEditingRefusal() );
			return;
		}

		setTransitioningTo( toStatus );
		clearErrors();
		setToolFailures( null );

		const requestData = {
			to_status: toStatus,
			acknowledge_warnings: acknowledgeWarnings,
		};

		if ( inputData ) {
			requestData.input_data = inputData;
		}
		if ( comment ) {
			requestData.comment = comment;
		}

		saveFirst(
			targetIsAiStage
				? __(
						'Could not save the post before starting the AI stage. Try again.',
						'vip-workflows'
					)
				: __(
						'Could not save the post before the transition. Try again.',
						'vip-workflows'
					)
		)
			.then( () => {
				return apiFetch( {
					path: `/vip-workflows/v1/workflow/post/${ postId }/transition`,
					method: 'POST',
					data: requestData,
				} );
			} )
			.then( ( response ) => {
				// Check if there are warnings pending acknowledgement. The
				// input captured for this attempt rides along: the server
				// processes input after the warning gates, so the acknowledge
				// re-fire must carry it again or the transition completes with
				// the note/assignee silently absent.
				if (
					response.warnings_pending &&
					response.soft_warnings?.length > 0
				) {
					setWarningsModal( {
						kind: 'transition',
						toStatus,
						warnings: response.soft_warnings,
						inputData,
						comment,
					} );
					setTransitioningTo( null );
					return;
				}

				// Held with nothing to show: nothing moved and there is
				// nothing to confirm. A held answer is not a status payload,
				// so it is not adopted as one; the post is read again, the
				// same as for a Go back held this way. The server sends no
				// such answer today.
				if ( response.warnings_pending ) {
					setTransitioningTo( null );
					setWarningsModal( null );
					fetchWorkflowStatus();
					return;
				}

				// A transition that leaves the user's role with no permitted
				// transitions is not a lockout: they keep `edit_post` and stay
				// in the editor with their unsaved work. The surfaces simply
				// have no move to offer at the new stage.
				//
				// The response IS a status payload, so it is adopted rather
				// than re-read; adopting it also retires any poll still in
				// flight, which would otherwise land afterwards carrying the
				// stage the post has just left.
				receiveWorkflowStatus( response );
				setTransitioningTo( null );
				setWarningsModal( null );

				// The move happened. A role assignee whose members cannot all
				// open the post is accepted, and the response says so; tell
				// the assigner, who can still pick someone else. One notice
				// per assignment slot, so a repeat replaces rather than stacks.
				// An editor notice whichever surface started the move: the
				// warning is about the move, not a refusal of it.
				( response.warnings || [] ).forEach( ( warning ) => {
					createWarningNotice( warning.message, {
						id: `vip-workflows-assignee-access-${ warning.meta_key }`,
						isDismissible: true,
					} );
				} );

				// The author gave their unsaved edits up to make this move:
				// they go now, and the editor shows the stored post.
				if ( consentRef.current.discardEdits ) {
					showStoredPost();
				}

				// The write changed the post server-side, so the editor chrome
				// (Save button, Summary status) has to re-read the record.
				refreshPostEntity( registry, postType, postId );
			} )
			.catch( ( err ) => {
				setTransitioningTo( null );

				// The author backed out of a question; nothing was written.
				if ( MOVE_CANCELLED === err?.code ) {
					return;
				}

				// A refusal that carries per-item detail: a required tool's
				// hard check, or a required metadata field left empty. Both
				// arrive in the same `hard_failures` shape and both mean the
				// same thing to the author — the transition is blocked, here
				// is the list — so both open the one dialog.
				if (
					( err.code === 'tool_check_failed' ||
						err.code === REQUIRED_METADATA_LOCK ) &&
					err.data
				) {
					setToolFailures( {
						code: err.code,
						message: err.message,
						hardFailures: err.data.hard_failures || [],
						softWarnings: err.data.soft_warnings || [],
					} );

					if ( REQUIRED_METADATA_LOCK === err.code ) {
						// A dirty post was saved before this request, so the
						// field really is empty on the server. A sequence that
						// gained it since the editor loaded would otherwise leave
						// the move offered and refused on every click. Re-read so
						// the surfaces pick up the server's lock and hold the move
						// until the field is filled.
						fetchWorkflowStatus();
					}
				} else {
					reportError(
						err.message ||
							__(
								'Could not move the post to that stage. Try again.',
								'vip-workflows'
							)
					);
				}
			} );
	};

	// Handle proceeding despite warnings — re-sending the attempt's input,
	// which the first request captured but the server has not yet consumed.
	const handleIgnoreWarnings = () => {
		if ( warningsModal?.kind === 'revert' ) {
			// The server works out the way back again when asked, so an
			// answer given about a job that has since changed would waive
			// the warnings of a different move.
			if ( ! isHeldRevertCurrent( warningsModal, workflow ) ) {
				setWarningsModal( null );
				return;
			}
			handleRevert( true );
			return;
		}
		if ( warningsModal ) {
			handleTransition(
				warningsModal.toStatus,
				true,
				warningsModal.inputData,
				warningsModal.comment
			);
		}
	};

	// Handle assignment selection (user, role, etc.)
	const handleAssignmentSelect = ( selectedValue, notes = '' ) => {
		if ( ! assignmentRequest ) {
			return;
		}

		const metaKey = assignmentRequest.input.meta_key;
		if ( ! metaKey ) {
			console.error(
				'Missing meta_key in assignment input configuration',
				assignmentRequest.input
			);
			return;
		}

		// Named the way a note is: the history labels each value by its
		// `__name`, and falls back to the raw key — a minted `wfp_n…` id.
		//
		// `selectedValue` is only null for an optional assignment Submitted
		// empty (or explicitly Cleared) — `?? ''` sends that as an explicit
		// empty value rather than omitting the key, so the server can tell
		// "clear this assignment" apart from "this transition carries no
		// assignment input at all" (an absent key is left untouched).
		const inputData = {
			[ metaKey ]: selectedValue ?? '',
			[ `${ metaKey }__name` ]:
				assignmentRequest.input.label ||
				__( 'Assignee', 'vip-workflows' ),
		};

		// Add notes if provided
		if ( notes ) {
			const notesKey = `${ metaKey }_notes`;
			inputData[ notesKey ] = notes;
			inputData[ `${ notesKey }__name` ] = __( 'Notes', 'vip-workflows' );
		}

		setAssignmentRequest( null );
		handleTransition( assignmentRequest.toStatus, false, inputData );
	};

	// `anchor` is the button that was pressed: a transition that requires
	// input opens a popover anchored to it rather than a full-screen modal.
	const handleTransitionClick = async ( transition, anchor = null ) => {
		// Check if transition is locked
		if ( transition._locked ) {
			return; // Button should be disabled, but just in case
		}

		recordTracksEvent( 'editor_transition_clicked', {
			source: sourceRef.current,
			to_agent_stage: Boolean(
				transition.status_info?.agent?.ability_id
			),
			has_gate: ( transition.required_tools?.length ?? 0 ) > 0,
		} );

		consentRef.current = {};

		// Refuse before any confirm or assignment popover; handleTransition
		// checks again for the paths that reach it directly.
		if ( transition.status_info?.agent?.ability_id && otherEditorsOpen ) {
			reportError( getCoEditingRefusal() );
			return;
		}

		// Moving the stage while a stage agent runs cancels that agent. The
		// server no longer refuses this — a human can always stop an agent —
		// so the only thing owed to the user is knowing they are about to.
		if ( agentIsPending ) {
			const proceed = await confirm( getAgentInterruptWarning(), {
				title: getStatusChangeConfirmTitle(),
				confirmLabel: getStatusChangeConfirmLabel(),
			} );

			if ( ! proceed ) {
				return;
			}
		}

		// A transition into a publish-region stage takes the post live: the
		// edge crosses the publish boundary, so the server writes `publish`
		// before the stage move. Publishing deserves an explicit yes — core's
		// own Publish button asks for one — so it is asked here, once, before
		// any input modal. Already-live posts are exempt on both sides of the
		// check: a move between two publish-region stages writes no status,
		// and a live post seated at a draft-region stage (the boundary
		// anomaly) is already published, so there is no news to confirm.
		// A scheduled post is NOT exempt — its stage stayed put, so the
		// crossing still happens and publishes it now, ahead of its schedule.
		const publishes =
			transition.status_info?.status === 'publish' &&
			workflow?.current?.status !== 'publish' &&
			savedStatus !== 'publish';

		// The question is the pre-publish step, where other plugins' checks
		// (PluginPrePublishPanel) get their turn, as they would before core's
		// Publish. A move that publishes nothing stays one click.
		if ( publishes ) {
			const proceed = await new Promise( ( resolve ) =>
				setPrePublish( {
					stageLabel: transition.status_info?.label || transition.to,
					scheduled: savedStatus === 'future',
					isPrivate: savedStatus === 'private',
					resolve,
				} )
			);

			if ( ! proceed ) {
				return;
			}
		}

		// Whether the move saves first, and anything the author has to be asked
		// about that save, comes before an assignee is picked. handleTransition
		// looks again just before the save. See decideSave.
		try {
			await decideSave();
		} catch ( err ) {
			if ( MOVE_CANCELLED !== err?.code ) {
				reportError( err.message );
			}
			return;
		}

		/*
		 * The assignment this transition asks for, if any. An assignment is the
		 * only input a transition captures; the write gate refuses any other.
		 */
		const input = ( transition.inputs || [] ).find(
			( candidate ) => 'assignment' === candidate?.type
		);

		if ( ! input ) {
			handleTransition( transition.to );
			return;
		}

		setAssignmentRequest( {
			toStatus: transition.to,
			input,
			transitionLabel: transition.label,
			anchor,
			// The post's existing assignee for this input's slot, if any —
			// so reopening the popover shows who is already assigned rather
			// than asking the user to re-pick from scratch.
			initialValue:
				workflow?.assignments?.[ input.meta_key ]?.value ?? null,
		} );
	};

	// Take up a request the moment a surface makes one. It is cleared before
	// it runs, so a re-render while a confirm is open cannot start it twice.
	useEffect( () => {
		if ( ! request ) {
			return;
		}

		clearTransitionRequest();

		// One move at a time. The surfaces disable themselves while one runs,
		// but the rail leaves the button in flight pressable, and a second run
		// would race the first one's save and its request.
		if ( transitioning ) {
			return;
		}

		sourceRef.current = request.source;
		if ( request.rerun ) {
			handleRerun();
			return;
		}
		if ( request.revert ) {
			handleRevert();
			return;
		}
		handleTransitionClick( request.transition, request.anchor );
		// Only a new request starts a move; the handler is rebuilt every
		// render and reads the current state when it runs.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ request ] );

	return (
		<>
			{ /* Tool Failures Modal. Shared with the admin Ideation workspace —
			     same dialog, same chrome, one component. */ }
			{ toolFailures && (
				<ToolFailuresModal
					title={ __( 'Transition blocked', 'vip-workflows' ) }
					message={ toolFailures.message }
					hardFailures={ toolFailures.hardFailures }
					softWarnings={ toolFailures.softWarnings }
					// The shared default reads "Required checks failed", which
					// describes a tool refusal. Nothing was checked here: the
					// sequence asked for these fields and they are blank, and
					// the heading has to say so or the list underneath looks
					// like output from a tool that does not exist.
					hardTitle={
						toolFailures.code === REQUIRED_METADATA_LOCK
							? __( 'Required fields are empty', 'vip-workflows' )
							: undefined
					}
					onClose={ () => setToolFailures( null ) }
					// The fields to fill are in a panel the person has
					// switched off, and nothing else on screen draws them:
					// the way to them is this dialog's action.
					actions={
						toolFailures.code === REQUIRED_METADATA_LOCK &&
						workflowPanelSwitchedOff ? (
							<>
								<Button
									variant="tertiary"
									onClick={ () => setToolFailures( null ) }
								>
									{ __( 'Close', 'vip-workflows' ) }
								</Button>
								<Button
									variant="primary"
									onClick={ () => {
										setToolFailures( null );
										showWorkflowPanel();
									} }
								>
									{ __(
										'Show Workflow panel',
										'vip-workflows'
									) }
								</Button>
							</>
						) : undefined
					}
				/>
			) }

			{ /* Warnings Confirmation Modal */ }
			{ warningsModal && (
				<ToolFailuresModal
					title={ __( 'Warnings detected', 'vip-workflows' ) }
					message={ __(
						'Review the warnings before you continue.',
						'vip-workflows'
					) }
					softWarnings={ warningsModal.warnings }
					// The shared default reads "(not blocking)", which is wrong
					// here: this dialog stands between the author and the
					// transition until they choose to continue past it.
					softTitle={ __( 'Warnings', 'vip-workflows' ) }
					onClose={ () => setWarningsModal( null ) }
					actions={
						/* Weight follows consequence: retreating is the
						   tertiary, first, and continuing past the warnings
						   is the action this dialog exists to gate (primary,
						   last — rightmost). "Cancel", not "Close": this is a
						   dialog with choices, and it also keeps the footer
						   clear of the Modal X's own name. */
						<>
							<Button
								variant="tertiary"
								onClick={ () => setWarningsModal( null ) }
							>
								{ __( 'Cancel', 'vip-workflows' ) }
							</Button>
							<Button
								variant="primary"
								onClick={ handleIgnoreWarnings }
								isBusy={ transitioning }
								disabled={ transitioning }
							>
								{ __( 'Continue', 'vip-workflows' ) }
							</Button>
						</>
					}
				/>
			) }

			{ /* The assignee the transition is asking for — anchored to the
			     button that asked. Dismissing it (Close, Escape,
			     click-outside) abandons the transition: nothing is written
			     until the move happens. */ }
			{ assignmentRequest && (
				<TransitionAssignmentPopover
					title={
						assignmentRequest.input.label ||
						assignmentRequest.transitionLabel ||
						__( 'Select assignee', 'vip-workflows' )
					}
					anchor={ assignmentRequest.anchor }
					assigneeType={
						assignmentRequest.input.assignee_type || 'user'
					}
					roleFilter={ assignmentRequest.input.filter?.roles || [] }
					initialValue={
						// Stored assignment values pass through
						// sanitize_text_field server-side, so a user id
						// comes back as a numeric string — coerce it to
						// match the id type the combobox's options use.
						null !== assignmentRequest.initialValue &&
						'user' ===
							( assignmentRequest.input.assignee_type || 'user' )
							? Number( assignmentRequest.initialValue )
							: assignmentRequest.initialValue
					}
					required={ !! assignmentRequest.input.required }
					notesLabel={ __( 'Notes (optional)', 'vip-workflows' ) }
					notesRequired={ false }
					onSubmit={ handleAssignmentSelect }
					onClose={ () => setAssignmentRequest( null ) }
				/>
			) }

			{ prePublish && (
				<PrePublishConfirm
					stageLabel={ prePublish.stageLabel }
					scheduled={ prePublish.scheduled }
					isPrivate={ prePublish.isPrivate }
					onConfirm={ () => {
						setPrePublish( null );
						prePublish.resolve( true );
					} }
					onCancel={ () => {
						setPrePublish( null );
						prePublish.resolve( false );
					} }
				/>
			) }

			{ confirmDialog }
		</>
	);
}
