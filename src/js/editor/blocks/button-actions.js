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

export const normalizeButtonAction = ( value ) =>
	BUTTON_ACTIONS.some( ( action ) => action.value === value )
		? value
		: 'submit';

const panelOrder = [ 'previous', 'next', 'submit', 'reset' ];

export const BUTTON_PANEL_ACTIONS = panelOrder.map( ( value ) =>
	BUTTON_ACTIONS.find( ( action ) => action.value === value )
);

export const buttonTextForControl = ( value ) =>
	String( value ?? '' )
		.replace( /<[^>]*>/g, ' ' )
		.replace( /\s+/g, ' ' )
		.trim();

const actionLabel = ( action ) =>
	BUTTON_ACTIONS.find(
		( candidate ) => candidate.value === normalizeButtonAction( action )
	).label;

export const buttonAccessibleNames = ( buttons ) => {
	const normalized = buttons.map( ( button ) => ( {
		text: buttonTextForControl( button?.text ),
		action: normalizeButtonAction( button?.action ),
	} ) );
	const emptyActionCounts = new Map();
	const used = new Set();

	normalized.forEach( ( button ) => {
		if ( button.text ) {
			used.add( button.text.toLowerCase() );
			return;
		}
		emptyActionCounts.set(
			button.action,
			( emptyActionCounts.get( button.action ) || 0 ) + 1
		);
	} );

	return normalized.map( ( button ) => {
		if ( button.text ) {
			return undefined;
		}

		const base = actionLabel( button.action );
		let candidate = base;
		if (
			emptyActionCounts.get( button.action ) > 1 ||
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
