/**
 * PressWOW Forms block icons.
 *
 * Monochrome Lucide (https://lucide.dev/) icons rendered as inline SVG React
 * elements — no npm dependency. block.json `icon` only accepts a dashicon
 * string, so these elements are set on the JS `registerBlockType()` settings
 * object (and on each variation), where the React value overrides block.json.
 *
 * Icons inherit color via `currentColor` and carry NO color values, so they
 * follow the editor's icon color in every context. See docs/icons.md for the
 * icon-name table, the license, and how to add or change an icon.
 *
 * @package
 */

import { createElement as el } from '@wordpress/element';

// Shared Lucide wrapper. Mirrors Lucide's SVG conventions (24x24 viewBox,
// no fill, 2px round-cap/round-join stroke in currentColor). Attribute names
// are camelCased for React (strokeWidth, strokeLinecap, strokeLinejoin);
// geometry attributes (rx/ry/x1/x2/y1/y2/cx/cy/d) keep their SVG names.
export const lucideIcon = ( children ) =>
	el(
		'svg',
		{
			xmlns: 'http://www.w3.org/2000/svg',
			viewBox: '0 0 24 24',
			width: 24,
			height: 24,
			// `fill`/`stroke` go in inline `style`, NOT attributes, so they beat
			// Gutenberg's `.components-button svg { fill: currentColor }` rule —
			// which overrides the `fill="none"` attribute and renders these
			// stroke icons as solid black shapes. Inline style outranks any CSS
			// selector; children inherit fill:none from the svg.
			style: { fill: 'none', stroke: 'currentColor' },
			strokeWidth: 2,
			strokeLinecap: 'round',
			strokeLinejoin: 'round',
			'aria-hidden': true,
			focusable: false,
		},
		children
	);

// clipboard-list
export const iconForm = lucideIcon( [
	el( 'rect', { key: 'k1', width: 8, height: 4, x: 8, y: 2, rx: 1, ry: 1 } ),
	el( 'path', {
		key: 'k2',
		d: 'M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2',
	} ),
	el( 'path', { key: 'k3', d: 'M12 11h4' } ),
	el( 'path', { key: 'k4', d: 'M12 16h4' } ),
	el( 'path', { key: 'k5', d: 'M8 11h.01' } ),
	el( 'path', { key: 'k6', d: 'M8 16h.01' } ),
] );

// layout-panel-top
export const iconPage = lucideIcon( [
	el( 'rect', { key: 'k1', width: 18, height: 7, x: 3, y: 3, rx: 1 } ),
	el( 'rect', { key: 'k2', width: 7, height: 7, x: 3, y: 14, rx: 1 } ),
	el( 'rect', { key: 'k3', width: 7, height: 7, x: 14, y: 14, rx: 1 } ),
] );

// type
export const iconText = lucideIcon( [
	el( 'path', { key: 'k1', d: 'M12 4v16' } ),
	el( 'path', { key: 'k2', d: 'M4 7V5a1 1 0 0 1 1-1h14a1 1 0 0 1 1 1v2' } ),
	el( 'path', { key: 'k3', d: 'M9 20h6' } ),
] );

// mail
export const iconEmail = lucideIcon( [
	el( 'path', {
		key: 'k1',
		d: 'm22 7-8.991 5.727a2 2 0 0 1-2.009 0L2 7',
	} ),
	el( 'rect', { key: 'k2', x: 2, y: 4, width: 20, height: 16, rx: 2 } ),
] );

// phone
export const iconPhone = lucideIcon( [
	el( 'path', {
		key: 'k1',
		d: 'M13.832 16.568a1 1 0 0 0 1.213-.303l.355-.465A2 2 0 0 1 17 15h3a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2A18 18 0 0 1 2 4a2 2 0 0 1 2-2h3a2 2 0 0 1 2 2v3a2 2 0 0 1-.8 1.6l-.468.351a1 1 0 0 0-.292 1.233a14 14 0 0 0 6.392 6.384',
	} ),
] );

// link
export const iconUrl = lucideIcon( [
	el( 'path', {
		key: 'k1',
		d: 'M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71',
	} ),
	el( 'path', {
		key: 'k2',
		d: 'M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71',
	} ),
] );

// hash
export const iconNumber = lucideIcon( [
	el( 'line', { key: 'k1', x1: 4, x2: 20, y1: 9, y2: 9 } ),
	el( 'line', { key: 'k2', x1: 4, x2: 20, y1: 15, y2: 15 } ),
	el( 'line', { key: 'k3', x1: 10, x2: 8, y1: 3, y2: 21 } ),
	el( 'line', { key: 'k4', x1: 16, x2: 14, y1: 3, y2: 21 } ),
] );

// lock
export const iconPassword = lucideIcon( [
	el( 'rect', {
		key: 'k1',
		width: 18,
		height: 11,
		x: 3,
		y: 11,
		rx: 2,
		ry: 2,
	} ),
	el( 'path', { key: 'k2', d: 'M7 11V7a5 5 0 0 1 10 0v4' } ),
] );

// calendar-days
export const iconDate = lucideIcon( [
	el( 'path', { key: 'k1', d: 'M8 2v4' } ),
	el( 'path', { key: 'k2', d: 'M16 2v4' } ),
	el( 'rect', { key: 'k3', width: 18, height: 18, x: 3, y: 4, rx: 2 } ),
	el( 'path', { key: 'k4', d: 'M3 10h18' } ),
	el( 'path', { key: 'k5', d: 'M8 14h.01M12 14h.01M16 14h.01' } ),
] );

// clock
export const iconTime = lucideIcon( [
	el( 'circle', { key: 'k1', cx: 12, cy: 12, r: 10 } ),
	el( 'polyline', { key: 'k2', points: '12 6 12 12 16 14' } ),
] );

// binary
export const iconDecimal = lucideIcon( [
	el( 'rect', { key: 'k1', x: 3, y: 4, width: 6, height: 16, rx: 3 } ),
	el( 'path', { key: 'k2', d: 'M15 4h3v16M14 20h5' } ),
	el( 'circle', { key: 'k3', cx: 12, cy: 18, r: 1 } ),
] );

// banknote
export const iconCurrency = lucideIcon( [
	el( 'rect', { key: 'k1', width: 20, height: 12, x: 2, y: 6, rx: 2 } ),
	el( 'circle', { key: 'k2', cx: 12, cy: 12, r: 2 } ),
	el( 'path', { key: 'k3', d: 'M6 10h.01M18 14h.01' } ),
] );

// text-cursor-input
export const iconTextarea = lucideIcon( [
	el( 'path', {
		key: 'k1',
		d: 'M12 20h-1a2 2 0 0 1-2-2 2 2 0 0 1-2 2H6',
	} ),
	el( 'path', {
		key: 'k2',
		d: 'M13 8h7a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-7',
	} ),
	el( 'path', {
		key: 'k3',
		d: 'M5 16H4a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2h1',
	} ),
	el( 'path', { key: 'k4', d: 'M6 4h1a2 2 0 0 1 2 2 2 2 0 0 1 2-2h1' } ),
	el( 'path', { key: 'k5', d: 'M9 6v12' } ),
] );

// square-check
export const iconCheckbox = lucideIcon( [
	el( 'rect', { key: 'k1', width: 18, height: 18, x: 3, y: 3, rx: 2 } ),
	el( 'path', { key: 'k2', d: 'm9 12 2 2 4-4' } ),
] );

// list-checks
export const iconCheckboxes = lucideIcon( [
	el( 'path', { key: 'k1', d: 'M13 5h8' } ),
	el( 'path', { key: 'k2', d: 'M13 12h8' } ),
	el( 'path', { key: 'k3', d: 'M13 19h8' } ),
	el( 'path', { key: 'k4', d: 'm3 17 2 2 4-4' } ),
	el( 'path', { key: 'k5', d: 'm3 7 2 2 4-4' } ),
] );

// circle-dot
export const iconRadio = lucideIcon( [
	el( 'circle', { key: 'k1', cx: 12, cy: 12, r: 10 } ),
	el( 'circle', { key: 'k2', cx: 12, cy: 12, r: 1 } ),
] );

// chevron-down
export const iconDropdown = lucideIcon( [
	el( 'path', { key: 'k1', d: 'm6 9 6 6 6-6' } ),
] );

// rectangle-horizontal
export const iconButtons = lucideIcon( [
	el( 'rect', { key: 'k1', width: 20, height: 12, x: 2, y: 6, rx: 2 } ),
] );

// mouse-pointer-click
export const iconButton = lucideIcon( [
	el( 'path', { key: 'k1', d: 'M14 4.1 12 6' } ),
	el( 'path', { key: 'k2', d: 'm5.1 8-2.9-.8' } ),
	el( 'path', { key: 'k3', d: 'm6 12-1.9 2' } ),
	el( 'path', { key: 'k4', d: 'M7.2 2.2 8 5.1' } ),
	el( 'path', {
		key: 'k5',
		d: 'M9.037 9.69a.498.498 0 0 1 .653-.653l11 4.5a.5.5 0 0 1-.074.949l-4.349 1.041a1 1 0 0 0-.74.739l-1.04 4.35a.5.5 0 0 1-.95.074z',
	} ),
] );

// send
export const iconSubmit = lucideIcon( [
	el( 'path', {
		key: 'k1',
		d: 'M14.536 21.686a.5.5 0 0 0 .937-.024l6.5-19a.496.496 0 0 0-.635-.635l-19 6.5a.5.5 0 0 0-.024.937l7.93 3.18a2 2 0 0 1 1.112 1.11z',
	} ),
	el( 'path', { key: 'k2', d: 'm21.854 2.147-10.94 10.939' } ),
] );

// rotate-ccw
export const iconReset = lucideIcon( [
	el( 'path', {
		key: 'k1',
		d: 'M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8',
	} ),
	el( 'path', { key: 'k2', d: 'M3 3v5h5' } ),
] );

// arrow-right
export const iconNext = lucideIcon( [
	el( 'path', { key: 'k1', d: 'M5 12h14' } ),
	el( 'path', { key: 'k2', d: 'm12 5 7 7-7 7' } ),
] );

// arrow-left
export const iconPrevious = lucideIcon( [
	el( 'path', { key: 'k1', d: 'm12 19-7-7 7-7' } ),
	el( 'path', { key: 'k2', d: 'M19 12H5' } ),
] );

// chevron-right/left — Core Preferences category navigation.
export const iconChevronRight = lucideIcon( [
	el( 'path', { key: 'k1', d: 'm9 18 6-6-6-6' } ),
] );

export const iconChevronLeft = lucideIcon( [
	el( 'path', { key: 'k1', d: 'm15 18-6-6 6-6' } ),
] );

// chevron-up — move an options-table row up.
export const iconChevronUp = lucideIcon( [
	el( 'path', { key: 'k1', d: 'm18 15-6-6-6 6' } ),
] );

// chevron-down — move an options-table row down.
export const iconChevronDown = lucideIcon( [
	el( 'path', { key: 'k1', d: 'm6 9 6 6 6-6' } ),
] );

// trash-2 — remove an options-table row.
export const iconTrash = lucideIcon( [
	el( 'path', { key: 'k1', d: 'M3 6h18' } ),
	el( 'path', { key: 'k2', d: 'M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6' } ),
	el( 'path', { key: 'k3', d: 'M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2' } ),
	el( 'line', { key: 'k4', x1: 10, x2: 10, y1: 11, y2: 17 } ),
	el( 'line', { key: 'k5', x1: 14, x2: 14, y1: 11, y2: 17 } ),
] );

// plus — add an options-table row.
export const iconPlus = lucideIcon( [
	el( 'path', { key: 'k1', d: 'M5 12h14' } ),
	el( 'path', { key: 'k2', d: 'M12 5v14' } ),
] );

// Action-name → icon map for the button block. Used both to set the block
// preview icon for the currently selected action and to decorate the action
// SelectControl options in the button Inspector.
export const actionIcons = {
	submit: iconSubmit,
	reset: iconReset,
	next: iconNext,
	previous: iconPrevious,
};
