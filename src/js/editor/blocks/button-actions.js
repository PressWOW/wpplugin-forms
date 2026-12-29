import { __ } from '@wordpress/i18n';
import { actionIcons } from '../icons';

export const BUTTON_ACTIONS = [
	{
		label: __( 'Submit', 'presswow-forms' ),
		value: 'submit',
		icon: actionIcons.submit,
	},
	{
		label: __( 'Reset', 'presswow-forms' ),
		value: 'reset',
		icon: actionIcons.reset,
	},
	{
		label: __( 'Next', 'presswow-forms' ),
		value: 'next',
		icon: actionIcons.next,
	},
	{
		label: __( 'Previous', 'presswow-forms' ),
		value: 'previous',
		icon: actionIcons.previous,
	},
];

const ACTION_BY_VALUE = new Map(
	BUTTON_ACTIONS.map( ( action ) => [ action.value, action ] )
);

export const normalizeButtonAction = ( value ) =>
	ACTION_BY_VALUE.has( value ) ? value : 'submit';

export const BUTTON_PANEL_ACTIONS = [
	'previous',
	'next',
	'submit',
	'reset',
].map( ( value ) => ACTION_BY_VALUE.get( value ) );

export const buttonTextForControl = ( value ) =>
	String( value ?? '' )
		.replace( /<[^>]*>/g, ' ' )
		.replace( /\s+/g, ' ' )
		.trim();

export const buttonAccessibleNames = ( buttons ) => {
	const normalized = buttons.map( ( button ) => ( {
		text: buttonTextForControl( button?.text ),
		action: normalizeButtonAction( button?.action ),
	} ) );
	const emptyCounts = new Map();
	const used = new Set();

	for ( const { text, action } of normalized ) {
		if ( text ) {
			used.add( text.toLowerCase() );
		} else {
			emptyCounts.set( action, ( emptyCounts.get( action ) || 0 ) + 1 );
		}
	}

	return normalized.map( ( { text, action } ) => {
		if ( text ) {
			return undefined;
		}
		const base = ACTION_BY_VALUE.get( action ).label;
		let candidate = base;
		if (
			emptyCounts.get( action ) > 1 ||
			used.has( candidate.toLowerCase() )
		) {
			let suffix = 1;
			do {
				candidate = `${ base } ${ suffix++ }`;
			} while ( used.has( candidate.toLowerCase() ) );
		}
		used.add( candidate.toLowerCase() );
		return candidate;
	} );
};

export const buttonAccessibleName = ( text, action ) =>
	buttonAccessibleNames( [ { text, action } ] )[ 0 ];
