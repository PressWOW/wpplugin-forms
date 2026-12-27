/**
 * Shared label-position helpers.
 *
 * Extracted from `editor/index.js` so both the field blocks and the settings
 * modal can consume them without a circular import (`index.js` imports the
 * modal for its side effect; importing back from `index.js` would be fragile).
 *
 * @package
 */

import { __ } from '@wordpress/i18n';

export const labelPositionOptions = [
	{ label: __( 'Left', 'presswow-forms' ), value: 'left' },
	{ label: __( 'Top', 'presswow-forms' ), value: 'top' },
	{ label: __( 'In field', 'presswow-forms' ), value: 'inside' },
];

/**
 * Clamp a label-position value to the allowed set, defaulting to `left`.
 *
 * @param {string}  position     Raw position value.
 * @param {boolean} allowInherit Whether `inherit` is a valid value.
 * @return {string} A valid label-position value.
 */
export const normalizeLabelPosition = ( position, allowInherit = false ) => {
	const allowed = allowInherit
		? [ 'inherit', 'left', 'top', 'inside' ]
		: [ 'left', 'top', 'inside' ];
	return allowed.includes( position ) ? position : 'left';
};
