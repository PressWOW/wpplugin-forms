import { speak } from '@wordpress/a11y';
import {
	Button,
	Card,
	CardBody,
	CardFooter,
	Notice,
	TextControl,
} from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { ScopedModal } from '../compat/ScopedModal';
import {
	iconChevronDown as chevronDown,
	iconChevronUp as chevronUp,
	iconTrash as trash,
} from '../icons';
import { normalizeChoiceOptionValue } from './choice-option-diagnostics';
import {
	createGeneratedChoiceOption,
	findChoiceDefaultOption,
	getChoiceOptions,
	moveItem,
	removeChoiceOptionAt,
	validateChoiceOptions,
} from './choice-options-model';

let draftSequence = 0;
const createDraftKey = () => `pwforms-option-${ ++draftSequence }`;

export const normalizeDropdownOptionValue = normalizeChoiceOptionValue;

const omitEditorKey = ( option ) => {
	const next = { ...option };
	delete next._editorKey;
	return next;
};

const allocateDraftKey = ( usedKeys, keyFactory ) => {
	for ( let i = 0; i < 100; i++ ) {
		const key = String( keyFactory() || '' );
		if ( key && ! usedKeys.has( key ) ) {
			usedKeys.add( key );
			return key;
		}
	}
	let key;
	do {
		key = createDraftKey();
	} while ( usedKeys.has( key ) );
	usedKeys.add( key );
	return key;
};

export const getDropdownOptionControlId = ( editorKey, field ) =>
	`pwforms-dropdown-option-${ String( editorKey || 'option' ).replace(
		/[^A-Za-z0-9_-]/g,
		'-'
	) }-${ field }`;

export const cloneDropdownOptions = (
	options,
	keyFactory = createDraftKey
) => {
	const usedKeys = new Set();
	return getChoiceOptions( options, 2 ).map( ( option ) => ( {
		...omitEditorKey( option ),
		_editorKey: allocateDraftKey( usedKeys, keyFactory ),
	} ) );
};

export const addDropdownOption = ( options, keyFactory = createDraftKey ) => {
	const usedKeys = new Set(
		options.map( ( o ) => String( o._editorKey || '' ) )
	);
	return [
		...options,
		{
			...createGeneratedChoiceOption( options ),
			_editorKey: allocateDraftKey( usedKeys, keyFactory ),
		},
	];
};

export const moveDropdownOption = moveItem;

export const removeDropdownOption = ( options, editorKey, minimum = 2 ) => {
	if ( ! Array.isArray( options ) ) {
		return options;
	}
	const index = options.findIndex( ( o ) => o._editorKey === editorKey );
	return index === -1
		? options
		: removeChoiceOptionAt( options, index, minimum );
};

export const getDropdownDefaultKey = ( options, defaultValue ) =>
	findChoiceDefaultOption( options, defaultValue )?._editorKey || '';

const draftRowKey = ( draft, index ) =>
	draft[ index ]?._editorKey || `option-${ index + 1 }`;

export const validateDropdownOptions = ( options ) => {
	const draft = Array.isArray( options ) ? options : [];
	const { diagnostics, optionCountError, isValid } = validateChoiceOptions(
		draft,
		2
	);
	const errors = {};
	Object.entries( diagnostics.fields ).forEach( ( [ i, fieldErrors ] ) => {
		errors[ draftRowKey( draft, Number( i ) ) ] = fieldErrors;
	} );

	let firstInvalidControlId = optionCountError
		? 'pwforms-dropdown-options-add'
		: '';
	if ( ! firstInvalidControlId && diagnostics.firstInvalidIndex >= 0 ) {
		firstInvalidControlId = getDropdownOptionControlId(
			draftRowKey( draft, diagnostics.firstInvalidIndex ),
			diagnostics.firstInvalidField
		);
	}
	return { errors, firstInvalidControlId, isValid, optionCountError };
};

export const commitDropdownDraft = ( options, defaultKey ) => ( {
	options: options.map( ( option ) => ( {
		...omitEditorKey( option ),
		label: normalizeDropdownOptionValue( option.label ),
		value: normalizeDropdownOptionValue( option.value ),
	} ) ),
	defaultValue: normalizeDropdownOptionValue(
		options.find( ( o ) => o._editorKey === defaultKey )?.value
	),
} );

const revealFocused = ( event ) => {
	if (
		event.target !== event.currentTarget &&
		typeof event.target.scrollIntoView === 'function'
	) {
		event.target.scrollIntoView( { block: 'nearest', inline: 'nearest' } );
	}
};

const TEXT_COLUMNS = [
	[ 'label', __( 'Label', 'presswow-forms' ) ],
	[ 'value', __( 'Value', 'presswow-forms' ) ],
];

const HEADER_COLUMNS = [
	...TEXT_COLUMNS,
	[ 'order', __( 'Order', 'presswow-forms' ) ],
	[ 'remove', __( 'Remove', 'presswow-forms' ) ],
];

const DropdownOptionRow = ( {
	option,
	index,
	count,
	errors,
	onUpdate,
	onMove,
	onRemove,
} ) => {
	const num = index + 1;
	const key = option._editorKey;
	return (
		<tr
			className="pwforms-dropdown-options-modal__row"
			data-pwforms-option-index={ index }
		>
			{ TEXT_COLUMNS.map( ( [ field, label ] ) => (
				<td
					key={ field }
					className={ `pwforms-dropdown-options-modal__${ field }` }
				>
					<TextControl
						id={ getDropdownOptionControlId( key, field ) }
						aria-invalid={ !! errors?.[ field ] }
						label={ label }
						hideLabelFromVision
						value={ option[ field ] ?? '' }
						onChange={ ( val ) => onUpdate( key, field, val ) }
						help={ errors?.[ field ] }
					/>
				</td>
			) ) }
			<td className="pwforms-dropdown-options-modal__order">
				<div className="pwforms-dropdown-options-modal__order-actions">
					<Button
						icon={ chevronUp }
						label={ sprintf(
							/* translators: %d: Option position. */
							__( 'Move option %d up', 'presswow-forms' ),
							num
						) }
						disabled={ index === 0 }
						onClick={ () => onMove( index, index - 1 ) }
						__next40pxDefaultSize
					/>
					<Button
						icon={ chevronDown }
						label={ sprintf(
							/* translators: %d: Option position. */
							__( 'Move option %d down', 'presswow-forms' ),
							num
						) }
						disabled={ index === count - 1 }
						onClick={ () => onMove( index, index + 1 ) }
						__next40pxDefaultSize
					/>
				</div>
			</td>
			<td className="pwforms-dropdown-options-modal__remove">
				<Button
					icon={ trash }
					label={ sprintf(
						/* translators: %d: Option position. */
						__( 'Remove option %d', 'presswow-forms' ),
						num
					) }
					disabled={ count <= 2 }
					isDestructive
					onClick={ () => onRemove( option, index ) }
					__next40pxDefaultSize
				/>
			</td>
		</tr>
	);
};

const DropdownOptionsTable = ( { legendId, draft, errors, handlers } ) => (
	<Card className="pwforms-dropdown-options-modal__table">
		<CardBody>
			<fieldset className="pwforms-dropdown-options-modal__fieldset">
				<legend
					id={ legendId }
					className="pwforms-dropdown-options-modal__legend"
				>
					{ __( 'Dropdown options', 'presswow-forms' ) }
				</legend>
				<div
					className="pwforms-dropdown-options-modal__table-scroll"
					role="region"
					aria-labelledby={ legendId }
					onFocusCapture={ revealFocused }
					tabIndex={ 0 }
				>
					<table>
						<thead>
							<tr className="pwforms-dropdown-options-modal__header">
								{ HEADER_COLUMNS.map( ( [ key, heading ] ) => (
									<th
										key={ key }
										className={ `pwforms-dropdown-options-modal__${ key }` }
										scope="col"
									>
										{ heading }
									</th>
								) ) }
							</tr>
						</thead>
						<tbody>
							{ draft.map( ( option, index ) => (
								<DropdownOptionRow
									key={ option._editorKey }
									option={ option }
									index={ index }
									count={ draft.length }
									errors={ errors[ option._editorKey ] }
									{ ...handlers }
								/>
							) ) }
						</tbody>
					</table>
				</div>
			</fieldset>
		</CardBody>
	</Card>
);

export const DropdownOptionsModal = ( {
	options,
	defaultValue,
	onApply,
	onCancel,
} ) => {
	const [ draft, setDraft ] = useState( () =>
		cloneDropdownOptions( options )
	);
	const [ defaultKey, setDefaultKey ] = useState( () =>
		getDropdownDefaultKey( draft, defaultValue )
	);
	const [ focusId, setFocusId ] = useState( null );
	const validation = useMemo(
		() => validateDropdownOptions( draft ),
		[ draft ]
	);
	const legendId = `${ useInstanceId(
		DropdownOptionsModal,
		'pwforms-dropdown-options-default'
	) }-legend`;

	useEffect( () => {
		if ( focusId?.id ) {
			document.getElementById( focusId.id )?.focus();
		}
	}, [ focusId ] );

	const onUpdate = ( editorKey, field, value ) =>
		setDraft( ( cur ) =>
			cur.map( ( o ) =>
				o._editorKey === editorKey ? { ...o, [ field ]: value } : o
			)
		);

	const onMove = ( index, nextIndex ) => {
		setDraft( ( cur ) => moveDropdownOption( cur, index, nextIndex ) );
		speak(
			sprintf(
				/* translators: 1: Previous option position, 2: New option position. */
				__( 'Moved option %1$d to position %2$d.', 'presswow-forms' ),
				index + 1,
				nextIndex + 1
			),
			'assertive'
		);
	};

	const onRemove = ( option, index ) => {
		const nextDraft = removeDropdownOption( draft, option._editorKey );
		const next = nextDraft[ Math.min( index, nextDraft.length - 1 ) ];
		setDraft( nextDraft );
		if ( defaultKey === option._editorKey ) {
			setDefaultKey( '' );
		}
		if ( next ) {
			setFocusId( {
				id: getDropdownOptionControlId( next._editorKey, 'label' ),
			} );
		}
		speak(
			sprintf(
				/* translators: %d: Removed option position. */
				__( 'Removed option %d.', 'presswow-forms' ),
				index + 1
			),
			'assertive'
		);
	};

	const applyDraft = () => {
		if ( ! validation.isValid ) {
			setFocusId( { id: validation.firstInvalidControlId } );
			return;
		}
		onApply( commitDropdownDraft( draft, defaultKey ) );
	};

	return (
		<ScopedModal
			title={ __( 'Dropdown options', 'presswow-forms' ) }
			className="preferences-modal pwforms-preferences-modal pwforms-dropdown-options-modal"
			onRequestClose={ onCancel }
			isFullScreen={ false }
		>
			<div className="pwforms-dropdown-options-modal__layout">
				<div className="pwforms-dropdown-options-modal__body">
					<section className="pwforms-dropdown-options-modal__intro">
						<h2>{ __( 'Options', 'presswow-forms' ) }</h2>
						<p>
							{ __(
								'Set option labels, submitted values, and order.',
								'presswow-forms'
							) }
						</p>
					</section>

					{ ! validation.isValid && (
						<Notice status="error" isDismissible={ false }>
							{ validation.optionCountError ||
								__(
									'Fix the option errors below.',
									'presswow-forms'
								) }
						</Notice>
					) }

					<DropdownOptionsTable
						legendId={ legendId }
						draft={ draft }
						errors={ validation.errors }
						handlers={ { onUpdate, onMove, onRemove } }
					/>

					<Button
						id="pwforms-dropdown-options-add"
						className="pwforms-dropdown-options-modal__add"
						variant="secondary"
						onClick={ () =>
							setDraft( ( cur ) => addDropdownOption( cur ) )
						}
						__next40pxDefaultSize
					>
						{ __( 'Add option', 'presswow-forms' ) }
					</Button>
				</div>

				<CardFooter className="pwforms-dropdown-options-modal__footer">
					<Button onClick={ onCancel } __next40pxDefaultSize>
						{ __( 'Cancel', 'presswow-forms' ) }
					</Button>
					<Button
						variant="primary"
						onClick={ applyDraft }
						__next40pxDefaultSize
					>
						{ __( 'Apply', 'presswow-forms' ) }
					</Button>
				</CardFooter>
			</div>
		</ScopedModal>
	);
};
