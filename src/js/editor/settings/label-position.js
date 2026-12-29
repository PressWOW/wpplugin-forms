/**
 * Shared label-position helpers.
 *
 * @package
 */

import { __ } from '@wordpress/i18n';

const POSITIONS = new Set( [ 'left', 'top', 'inside' ] );

export const labelPositionOptions = [
	{ label: __( 'Left', 'presswow-forms' ), value: 'left' },
	{ label: __( 'Top', 'presswow-forms' ), value: 'top' },
	{ label: __( 'In field', 'presswow-forms' ), value: 'inside' },
];

export const normalizeLabelPosition = ( position, allowInherit = false ) =>
	POSITIONS.has( position ) || ( allowInherit && position === 'inherit' )
		? position
		: 'left';
