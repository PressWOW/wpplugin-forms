/**
 * Shared formula-capable text control with collision-safe insertion.
 *
 * @package
 */

import { DropdownMenu, TextControl } from '@wordpress/components';
import { useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { TEMPLATE_LIMITS } from '../../formulas/template-resolver';
import { hasInvalidControlChars } from '../utils';

export const isSafeFormulaSource = ( value, maximumLength ) => {
	const source = String( value ?? '' );
	return (
		Array.from( source ).length <= maximumLength &&
		! hasInvalidControlChars( source )
	);
};

export const isSafeFormulaTemplate = ( value ) =>
	isSafeFormulaSource( value, TEMPLATE_LIMITS.templateLength );

export const isSafeFormulaCondition = ( value ) =>
	isSafeFormulaSource( value, 4096 );

const formulaHelp = ( help, allowFormulas, mode ) => {
	if ( mode !== 'condition' && ! allowFormulas ) {
		return help;
	}
	const syntax =
		mode === 'condition'
			? __(
					/* translators: %Field% is an example form-field token. */
					'Begin with = and use conditions such as =%Field% == "yes". Combine conditions with &&, ||, !, and parentheses.',
					'presswow-forms'
				)
			: sprintf(
					/* translators: 1: example field token, 2: the same token inside a formula. */
					__(
						'Use %1$s placeholders or formula segments such as (=toUpper(%2$s)).',
						'presswow-forms'
					),
					'%Field%',
					'%Field%'
				);
	return help ? `${ help } ${ syntax }` : syntax;
};

const choiceTitle = ( choice ) => {
	if ( choice.source === 'details' ) {
		return sprintf(
			/* translators: %s: submission detail name. */
			__( '%s (submission detail)', 'presswow-forms' ),
			choice.label
		);
	}
	if ( choice.source === 'action' ) {
		return sprintf(
			/* translators: 1: output name, 2: source action. */
			__( '%1$s — from %2$s', 'presswow-forms' ),
			choice.label,
			choice.actionLabel
		);
	}
	return choice.placeholder === `%${ choice.label }%`
		? choice.label
		: sprintf(
				/* translators: 1: field label, 2: stable field key. */
				__( '%1$s — %2$s', 'presswow-forms' ),
				choice.label,
				choice.key
			);
};

const diagnosticText = ( item ) => {
	if ( typeof item === 'string' ) {
		return item;
	}
	if ( typeof item?.message === 'string' ) {
		return item.message;
	}
	return typeof item?.code === 'string' ? item.code : '';
};

export const FormulaTextControl = ( {
	component: Component = TextControl,
	label,
	help,
	allowFormulas = false,
	mode = 'template',
	choices = [],
	value = '',
	onChange,
	diagnostics = [],
	...props
} ) => {
	const inputRef = useRef();
	const currentValue = String( value ?? '' );
	const selectionRef = useRef( {
		start: currentValue.length,
		end: currentValue.length,
	} );
	const safeChoices = ( Array.isArray( choices ) ? choices : [] ).filter(
		( choice ) => typeof choice?.placeholder === 'string'
	);
	const messages = ( Array.isArray( diagnostics ) ? diagnostics : [] )
		.map( diagnosticText )
		.filter( Boolean );

	const write = ( next ) => {
		const safe =
			mode === 'condition'
				? isSafeFormulaCondition( next )
				: ! allowFormulas || isSafeFormulaTemplate( next );
		if ( safe ) {
			onChange( next );
		}
	};
	const rememberSelection = ( event ) => {
		selectionRef.current = {
			start: event.currentTarget.selectionStart ?? currentValue.length,
			end: event.currentTarget.selectionEnd ?? currentValue.length,
		};
	};
	const clampIndex = ( live, fallback ) =>
		Math.min(
			Number.isInteger( live ) ? live : fallback,
			currentValue.length
		);
	const insert = ( choice ) => {
		const start = clampIndex(
			inputRef.current?.selectionStart,
			selectionRef.current.start
		);
		const end = clampIndex(
			inputRef.current?.selectionEnd,
			selectionRef.current.end
		);
		const cursor = start + choice.placeholder.length;
		write(
			`${ currentValue.slice( 0, start ) }${
				choice.placeholder
			}${ currentValue.slice( end ) }`
		);
		window.setTimeout( () => {
			inputRef.current?.focus();
			inputRef.current?.setSelectionRange?.( cursor, cursor );
			selectionRef.current = { start: cursor, end: cursor };
		}, 0 );
	};

	return (
		<div className="pwforms-actions__placeholder-control pwforms-formula-control">
			<Component
				ref={ inputRef }
				className="pwforms-actions__placeholder-input pwforms-formula-control__input"
				label={ label }
				help={ formulaHelp( help, allowFormulas, mode ) }
				value={ currentValue }
				onChange={ write }
				onSelect={ rememberSelection }
				onFocus={ rememberSelection }
				{ ...props }
			/>
			<DropdownMenu
				className="pwforms-actions__placeholder-menu pwforms-formula-control__menu"
				icon="shortcode"
				label={ sprintf(
					/* translators: %s: label of the text field that receives the inserted form field. */
					__( 'Insert field into %s', 'presswow-forms' ),
					label
				) }
				toggleProps={ {
					variant: 'tertiary',
					size: 'small',
					showTooltip: true,
					disabled: safeChoices.length === 0,
				} }
				controls={ safeChoices.map( ( choice ) => ( {
					title: choiceTitle( choice ),
					onClick: () => insert( choice ),
				} ) ) }
			>
				{ () => null }
			</DropdownMenu>
			{ messages.map( ( message, index ) => (
				<p
					className="pwforms-formula-control__diagnostic"
					role="status"
					key={ `${ index }:${ message }` }
				>
					{ message }
				</p>
			) ) }
		</div>
	);
};
