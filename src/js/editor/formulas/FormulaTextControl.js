/**
 * Shared formula-capable text control with collision-safe insertion.
 *
 * @package
 */

import { DropdownMenu, TextControl } from '@wordpress/components';
import { useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Whether an authored formula template can safely enter editor state.
 *
 * Syntax errors remain allowed and are reported as diagnostics. This guard is
 * limited to source invariants that cannot be safely persisted unchanged.
 *
 * @param {unknown} value         Candidate source.
 * @param {number}  maximumLength Maximum Unicode code-point count.
 * @return {boolean} True when the source may be stored.
 */
export const isSafeFormulaSource = ( value, maximumLength ) => {
	const source = String( value ?? '' );
	return (
		Array.from( source ).length <= maximumLength &&
		! /[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f-\u009f]/u.test(
			source
		) &&
		! /[\ud800-\udbff](?![\udc00-\udfff])|(^|[^\ud800-\udbff])[\udc00-\udfff]/u.test(
			source
		)
	);
};

export const isSafeFormulaTemplate = ( value ) =>
	isSafeFormulaSource( value, 20000 );

export const isSafeFormulaCondition = ( value ) =>
	isSafeFormulaSource( value, 4096 );

const formulaHelp = ( help, allowFormulas, mode ) => {
	if ( mode === 'condition' ) {
		const syntax = __(
			/* translators: %Field% is an example form-field token. */
			'Begin with = and use conditions such as =%Field% == "yes". Combine conditions with &&, ||, !, and parentheses.',
			'presswow-forms'
		);
		return help ? `${ help } ${ syntax }` : syntax;
	}
	if ( ! allowFormulas ) {
		return help;
	}
	const syntax = sprintf(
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

const diagnosticText = ( diagnostic ) => {
	if ( typeof diagnostic === 'string' ) {
		return diagnostic;
	}
	if ( typeof diagnostic?.message === 'string' ) {
		return diagnostic.message;
	}
	return typeof diagnostic?.code === 'string' ? diagnostic.code : '';
};

/**
 * Text control with a field-token insertion menu and optional diagnostics.
 *
 * @param {Object}                          props               Component props.
 * @param {(...args: unknown[]) => unknown} props.component     WordPress text component.
 * @param {string}                          props.label         Control label.
 * @param {string}                          props.help          Optional help text.
 * @param {boolean}                         props.allowFormulas Whether formula source rules apply.
 * @param {string}                          props.mode          Template or condition authoring mode.
 * @param {Array}                           props.choices       Available insertion choices.
 * @param {unknown}                         props.value         Current authored value.
 * @param {(...args: unknown[]) => unknown} props.onChange      Authored value writer.
 * @param {Array}                           props.diagnostics   Non-blocking diagnostics.
 * @return {Element} Formula authoring control.
 */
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
	const insertLabel = sprintf(
		/* translators: %s: label of the text field that receives the inserted form field. */
		__( 'Insert field into %s', 'presswow-forms' ),
		label
	);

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
		const element = event.currentTarget;
		selectionRef.current = {
			start: element.selectionStart ?? currentValue.length,
			end: element.selectionEnd ?? currentValue.length,
		};
	};
	const insert = ( choice ) => {
		const liveStart = inputRef.current?.selectionStart;
		const liveEnd = inputRef.current?.selectionEnd;
		const start = Math.min(
			Number.isInteger( liveStart )
				? liveStart
				: selectionRef.current.start,
			currentValue.length
		);
		const end = Math.min(
			Number.isInteger( liveEnd ) ? liveEnd : selectionRef.current.end,
			currentValue.length
		);
		const next = `${ currentValue.slice( 0, start ) }${
			choice.placeholder
		}${ currentValue.slice( end ) }`;
		const cursor = start + choice.placeholder.length;
		write( next );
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
				label={ insertLabel }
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
