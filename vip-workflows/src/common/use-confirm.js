/**
 * useConfirm — a promise-based replacement for `window.confirm()` built on the
 * WPDS `Modal`.
 *
 * Browser-native `confirm()` is not a design-system component and cannot be
 * styled or made accessible to match the rest of the admin. This hook returns
 * an async `confirm( message, options )` that resolves `true`/`false`, plus the
 * dialog node to render once:
 *
 *   const [ confirm, confirmDialog ] = useConfirm();
 *   // …
 *   if ( ! ( await confirm( __( 'Delete this?', 'vip-workflows' ) ) ) ) {
 *       return;
 *   }
 *   // …
 *   return ( <>{ confirmDialog } …</> );
 *
 * `options` may set `title`, `confirmLabel`, `cancelLabel`, and `isDestructive`.
 *
 * `leadWithCancel` is for a question whose safe answer is to back out: Cancel
 * becomes the primary button, in the primary's place, and the confirm button a
 * secondary one beside it.
 *
 * A question with a third answer — save and move, move without saving, or
 * cancel — sets `alternativeLabel` too. That adds a secondary button between
 * Cancel and the primary, and pressing it resolves `CONFIRM_ALTERNATIVE`
 * rather than `true`. A caller that sets it has to compare the result to
 * that constant: it is truthy.
 *
 * @package
 */

import { Modal, Button } from '@wordpress/components';
import { Text } from '@wordpress/ui';
import { useState, useRef, useCallback, useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { ModalActions } from './ModalActions';

/**
 * What `confirm()` resolves when its `alternativeLabel` button is pressed.
 *
 * @type {string}
 */
export const CONFIRM_ALTERNATIVE = 'alternative';

export function useConfirm() {
	const [ dialog, setDialog ] = useState( null );
	const resolverRef = useRef( null );

	const confirm = useCallback( ( message, options = {} ) => {
		return new Promise( ( resolve ) => {
			// A confirm opened while another is still pending: settle the prior
			// one as cancelled so its awaiter never hangs.
			resolverRef.current?.( false );
			resolverRef.current = resolve;
			setDialog( { message, ...options } );
		} );
	}, [] );

	// Resolve a still-pending confirm as cancelled if the host unmounts, so the
	// awaiting caller never hangs.
	useEffect(
		() => () => {
			resolverRef.current?.( false );
			resolverRef.current = null;
		},
		[]
	);

	const settle = useCallback( ( result ) => {
		setDialog( null );
		const resolve = resolverRef.current;
		resolverRef.current = null;
		resolve?.( result );
	}, [] );

	const cancelButton = dialog ? (
		<Button
			variant={ dialog.leadWithCancel ? 'primary' : 'tertiary' }
			onClick={ () => settle( false ) }
		>
			{ dialog.cancelLabel || __( 'Cancel', 'vip-workflows' ) }
		</Button>
	) : null;

	const confirmDialog = dialog ? (
		<Modal
			title={ dialog.title || __( 'Confirm', 'vip-workflows' ) }
			onRequestClose={ () => settle( false ) }
			size="small"
		>
			{ typeof dialog.message === 'string' ? (
				<Text variant="body-md" render={ <p /> }>
					{ dialog.message }
				</Text>
			) : (
				dialog.message
			) }
			<ModalActions>
				{ ! dialog.leadWithCancel && cancelButton }
				{ dialog.alternativeLabel && (
					<Button
						variant="secondary"
						onClick={ () => settle( CONFIRM_ALTERNATIVE ) }
					>
						{ dialog.alternativeLabel }
					</Button>
				) }
				<Button
					variant={ dialog.leadWithCancel ? 'secondary' : 'primary' }
					isDestructive={ dialog.isDestructive }
					onClick={ () => settle( true ) }
				>
					{ dialog.confirmLabel || __( 'Confirm', 'vip-workflows' ) }
				</Button>
				{ dialog.leadWithCancel && cancelButton }
			</ModalActions>
		</Modal>
	) : null;

	return [ confirm, confirmDialog ];
}
