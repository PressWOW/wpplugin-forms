/**
 * Shared Gutenberg save-lock and blocking error notice hooks.
 *
 * @package
 */

import { useDispatch } from '@wordpress/data';
import { useEffect } from '@wordpress/element';

export const usePostSavingLock = (
	lockKey,
	locked,
	{ autosave = true, enabled = true } = {}
) => {
	const editor = useDispatch( 'core/editor' );

	useEffect( () => {
		if ( ! enabled ) {
			return undefined;
		}
		const unlock = () => {
			editor.unlockPostSaving?.( lockKey );
			if ( autosave ) {
				editor.unlockPostAutosaving?.( lockKey );
			}
		};
		if ( ! locked ) {
			unlock();
			return undefined;
		}
		editor.lockPostSaving?.( lockKey );
		if ( autosave ) {
			editor.lockPostAutosaving?.( lockKey );
		}
		return unlock;
	}, [ autosave, editor, enabled, lockKey, locked ] );
};

export const useBlockingErrorNotice = (
	noticeId,
	message,
	action,
	{ enabled = true } = {}
) => {
	const notices = useDispatch( 'core/notices' );

	useEffect( () => {
		if ( ! enabled ) {
			return undefined;
		}
		if ( ! message ) {
			notices.removeNotice?.( noticeId );
			return undefined;
		}
		notices.createErrorNotice?.( message, {
			id: noticeId,
			isDismissible: false,
			actions: action ? [ action ] : [],
		} );
		return () => notices.removeNotice?.( noticeId );
	}, [ action, enabled, message, noticeId, notices ] );
};
