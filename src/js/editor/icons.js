/**
 * PressWOW Forms block icons — inline Lucide SVG React elements (see docs/icons.md).
 *
 * @package
 */

import { createElement as el } from '@wordpress/element';

const SVG_PROPS = {
	xmlns: 'http://www.w3.org/2000/svg',
	viewBox: '0 0 24 24',
	width: 24,
	height: 24,
	// Inline style outranks Gutenberg's `.components-button svg { fill: currentColor }`.
	style: { fill: 'none', stroke: 'currentColor' },
	strokeWidth: 2,
	strokeLinecap: 'round',
	strokeLinejoin: 'round',
	'aria-hidden': true,
	focusable: false,
};

const toChild = ( spec, index ) => {
	const key = `k${ index + 1 }`;
	if ( typeof spec === 'string' ) {
		return el( 'path', { key, d: spec } );
	}
	if ( Array.isArray( spec ) ) {
		return el( spec[ 0 ], { key, ...spec[ 1 ] } );
	}
	return spec;
};

export const lucideIcon = ( shapes ) =>
	el( 'svg', SVG_PROPS, shapes.map( toChild ) );

export const iconForm = lucideIcon( [
	[ 'rect', { width: 8, height: 4, x: 8, y: 2, rx: 1, ry: 1 } ],
	'M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2',
	'M12 11h4',
	'M12 16h4',
	'M8 11h.01',
	'M8 16h.01',
] );

export const iconPage = lucideIcon( [
	[ 'rect', { width: 18, height: 7, x: 3, y: 3, rx: 1 } ],
	[ 'rect', { width: 7, height: 7, x: 3, y: 14, rx: 1 } ],
	[ 'rect', { width: 7, height: 7, x: 14, y: 14, rx: 1 } ],
] );

export const iconText = lucideIcon( [
	'M12 4v16',
	'M4 7V5a1 1 0 0 1 1-1h14a1 1 0 0 1 1 1v2',
	'M9 20h6',
] );

export const iconEmail = lucideIcon( [
	'm22 7-8.991 5.727a2 2 0 0 1-2.009 0L2 7',
	[ 'rect', { x: 2, y: 4, width: 20, height: 16, rx: 2 } ],
] );

export const iconPhone = lucideIcon( [
	'M13.832 16.568a1 1 0 0 0 1.213-.303l.355-.465A2 2 0 0 1 17 15h3a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2A18 18 0 0 1 2 4a2 2 0 0 1 2-2h3a2 2 0 0 1 2 2v3a2 2 0 0 1-.8 1.6l-.468.351a1 1 0 0 0-.292 1.233a14 14 0 0 0 6.392 6.384',
] );

export const iconUrl = lucideIcon( [
	'M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71',
	'M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71',
] );

export const iconNumber = lucideIcon( [
	[ 'line', { x1: 4, x2: 20, y1: 9, y2: 9 } ],
	[ 'line', { x1: 4, x2: 20, y1: 15, y2: 15 } ],
	[ 'line', { x1: 10, x2: 8, y1: 3, y2: 21 } ],
	[ 'line', { x1: 16, x2: 14, y1: 3, y2: 21 } ],
] );

export const iconPassword = lucideIcon( [
	[ 'rect', { width: 18, height: 11, x: 3, y: 11, rx: 2, ry: 2 } ],
	'M7 11V7a5 5 0 0 1 10 0v4',
] );

export const iconDate = lucideIcon( [
	'M8 2v4',
	'M16 2v4',
	[ 'rect', { width: 18, height: 18, x: 3, y: 4, rx: 2 } ],
	'M3 10h18',
	'M8 14h.01M12 14h.01M16 14h.01',
] );

export const iconTime = lucideIcon( [
	[ 'circle', { cx: 12, cy: 12, r: 10 } ],
	[ 'polyline', { points: '12 6 12 12 16 14' } ],
] );

export const iconDecimal = lucideIcon( [
	[ 'rect', { x: 3, y: 4, width: 6, height: 16, rx: 3 } ],
	'M15 4h3v16M14 20h5',
	[ 'circle', { cx: 12, cy: 18, r: 1 } ],
] );

export const iconCurrency = lucideIcon( [
	[ 'rect', { width: 20, height: 12, x: 2, y: 6, rx: 2 } ],
	[ 'circle', { cx: 12, cy: 12, r: 2 } ],
	'M6 10h.01M18 14h.01',
] );

export const iconTextarea = lucideIcon( [
	'M12 20h-1a2 2 0 0 1-2-2 2 2 0 0 1-2 2H6',
	'M13 8h7a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-7',
	'M5 16H4a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2h1',
	'M6 4h1a2 2 0 0 1 2 2 2 2 0 0 1 2-2h1',
	'M9 6v12',
] );

export const iconCheckbox = lucideIcon( [
	[ 'rect', { width: 18, height: 18, x: 3, y: 3, rx: 2 } ],
	'm9 12 2 2 4-4',
] );

export const iconCheckboxes = lucideIcon( [
	'M13 5h8',
	'M13 12h8',
	'M13 19h8',
	'm3 17 2 2 4-4',
	'm3 7 2 2 4-4',
] );

export const iconRadio = lucideIcon( [
	[ 'circle', { cx: 12, cy: 12, r: 10 } ],
	[ 'circle', { cx: 12, cy: 12, r: 1 } ],
] );

export const iconDropdown = lucideIcon( [ 'm6 9 6 6 6-6' ] );

export const iconButtons = lucideIcon( [
	[ 'rect', { width: 20, height: 12, x: 2, y: 6, rx: 2 } ],
] );

export const iconButton = lucideIcon( [
	'M14 4.1 12 6',
	'm5.1 8-2.9-.8',
	'm6 12-1.9 2',
	'M7.2 2.2 8 5.1',
	'M9.037 9.69a.498.498 0 0 1 .653-.653l11 4.5a.5.5 0 0 1-.074.949l-4.349 1.041a1 1 0 0 0-.74.739l-1.04 4.35a.5.5 0 0 1-.95.074z',
] );

export const iconSubmit = lucideIcon( [
	'M14.536 21.686a.5.5 0 0 0 .937-.024l6.5-19a.496.496 0 0 0-.635-.635l-19 6.5a.5.5 0 0 0-.024.937l7.93 3.18a2 2 0 0 1 1.112 1.11z',
	'm21.854 2.147-10.94 10.939',
] );

export const iconReset = lucideIcon( [
	'M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8',
	'M3 3v5h5',
] );

export const iconNext = lucideIcon( [ 'M5 12h14', 'm12 5 7 7-7 7' ] );
export const iconPrevious = lucideIcon( [ 'm12 19-7-7 7-7', 'M19 12H5' ] );
export const iconChevronRight = lucideIcon( [ 'm9 18 6-6-6-6' ] );
export const iconChevronLeft = lucideIcon( [ 'm15 18-6-6 6-6' ] );
export const iconChevronUp = lucideIcon( [ 'm18 15-6-6-6 6' ] );
export const iconChevronDown = lucideIcon( [ 'm6 9 6 6 6-6' ] );

export const iconTrash = lucideIcon( [
	'M3 6h18',
	'M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6',
	'M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2',
	[ 'line', { x1: 10, x2: 10, y1: 11, y2: 17 } ],
	[ 'line', { x1: 14, x2: 14, y1: 11, y2: 17 } ],
] );

export const iconPlus = lucideIcon( [ 'M5 12h14', 'M12 5v14' ] );

export const actionIcons = {
	submit: iconSubmit,
	reset: iconReset,
	next: iconNext,
	previous: iconPrevious,
};
