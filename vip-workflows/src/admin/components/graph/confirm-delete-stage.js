/**
 * confirmDeleteStage — the one question every way of deleting a stage asks.
 *
 * A stage can be deleted from its right-click menu, with the keyboard, from its
 * own panel and from the sequence's Stages list. The editor has no undo, so
 * each of them asks first, and in the same words.
 *
 * @package
 */

import { __ } from '@wordpress/i18n';

/**
 * Ask whether to delete a stage.
 *
 * @param {(message: string, options?: Object) => Promise<boolean|string>} confirm The `confirm()` of a `useConfirm()` host.
 * @return {Promise<boolean>} Resolves true when the author confirms.
 */
export async function confirmDeleteStage( confirm ) {
	return (
		true ===
		( await confirm( __( 'This can’t be undone.', 'vip-workflows' ), {
			title: __( 'Delete this stage?', 'vip-workflows' ),
			confirmLabel: __( 'Delete', 'vip-workflows' ),
			isDestructive: true,
		} ) )
	);
}
