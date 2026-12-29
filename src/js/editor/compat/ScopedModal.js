/**
 * Modal wrapper with a modal-local Popover slot.
 *
 * Keeps Dropdown, DropdownMenu, and Tooltip popovers inside the modal's
 * unhidden accessibility tree even after WordPress Modal marks sibling
 * document.body nodes (including the shared Popover fallback container)
 * aria-hidden="true" / inert.
 *
 * @package
 */

import { Modal, Popover, SlotFillProvider } from '@wordpress/components';

const MODAL_POPOVER_SLOT_NAME = 'Popover';

export const ScopedModal = ( { children, ...props } ) => {
	const PopoverSlot = Popover?.Slot;
	const SlotNameProvider = Popover?.__unstableSlotNameProvider;
	const content = (
		<SlotFillProvider>
			{ children }
			{ PopoverSlot ? (
				<div className="pwforms-modal-popover-slot">
					<PopoverSlot name={ MODAL_POPOVER_SLOT_NAME } />
				</div>
			) : null }
		</SlotFillProvider>
	);

	return (
		<Modal { ...props }>
			{ SlotNameProvider ? (
				<SlotNameProvider value={ MODAL_POPOVER_SLOT_NAME }>
					{ content }
				</SlotNameProvider>
			) : (
				content
			) }
		</Modal>
	);
};
