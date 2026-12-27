/**
 * Blocking diagnostics for validation-rule authoring.
 *
 * Structural and parameter validity comes from the shared schema normalizer.
 * This module adds authoring-only reference, formula-result, and paired-bound
 * diagnostics without maintaining a second rule-type schema.
 *
 * @package
 */

import { __ } from '@wordpress/i18n';
import { evaluateFormula, inspectFormula } from '../../formulas/formula-engine';
import { createFormulaVariables } from '../../formulas/formula-variables';
import { normalizeValidationRules } from '../../validation/rule-schema';
import { isFieldBlock } from '../settings/field-key';
import {
	getEqualsChoicesFromIndex,
	validationFieldIndex,
} from './validation-model';

export const VALIDATION_DIAGNOSTICS_CONTEXT = Object.freeze( {
	timezone: 'UTC',
	serverTimestamp: '2026-01-01T12:00:00Z',
} );

const UUID_PATTERN =
	/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iu;
const datePattern = /^(\d{4})-(\d{2})-(\d{2})$/u;
const timePattern = /^(?:[01]\d|2[0-3]):[0-5]\d$/u;

const validDate = ( value ) => {
	const match = datePattern.exec( String( value ?? '' ) );
	if ( ! match ) {
		return false;
	}
	const year = Number( match[ 1 ] );
	const month = Number( match[ 2 ] );
	const day = Number( match[ 3 ] );
	const leap = year % 4 === 0 && ( year % 100 !== 0 || year % 400 === 0 );
	const days = [ 31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 ];
	return (
		year >= 1 &&
		month >= 1 &&
		month <= 12 &&
		day >= 1 &&
		day <= days[ month - 1 ]
	);
};

const genericParameterError = () =>
	__(
		'Enter a value that matches this rule’s requirements.',
		'presswow-forms'
	);

const firstParameterKey = ( definition ) =>
	definition?.editor?.parameters?.find( ( parameter ) => parameter?.key )
		?.key || '';

const invalidParameterKey = ( rule, definition ) => {
	const discriminator = definition?.parameterSchema?.discriminator;
	const mode = rule?.parameters?.[ discriminator?.property ];
	const branch = discriminator?.mapping?.[ mode ];
	if ( branch?.properties ) {
		const active = definition?.editor?.parameters?.find(
			( parameter ) =>
				parameter?.key !== discriminator.property &&
				Object.hasOwn( branch.properties, parameter?.key )
		);
		if ( active?.key ) {
			return active.key;
		}
	}
	return firstParameterKey( definition );
};

const authoringRule = ( rule ) =>
	rule?.draftParameters
		? { ...rule, parameters: rule.draftParameters }
		: rule;

export const compareCanonicalValidationNumbers = ( left, right ) => {
	const result = evaluateFormula(
		'if(%left% > %right%, 1, if(%left% < %right%, -1, 0))',
		{
			left: { type: 'numeric', value: String( left ) },
			right: { type: 'numeric', value: String( right ) },
		}
	);
	return result.success ? result.value : null;
};

const normalizeOne = ( rule, fieldType, definition ) => {
	if ( ! definition ) {
		return null;
	}
	const definitions = { [ definition.type ]: definition };
	return normalizeValidationRules(
		{ inputType: fieldType, validationRules: [ rule ] },
		definitions
	).find( ( item ) => item.type === definition.type );
};

const formulaDiagnostic = ( source, context, expectedType = 'boolean' ) => {
	const invalid = ( error ) => ( { error, value: null, type: null } );
	if ( typeof source !== 'string' || ! source.startsWith( '=' ) ) {
		return invalid(
			__( 'Enter a formula beginning with =.', 'presswow-forms' )
		);
	}
	if ( Array.from( source ).length > 4096 ) {
		return invalid(
			__( 'Keep the formula within 4,096 characters.', 'presswow-forms' )
		);
	}
	const inspected = inspectFormula( source.slice( 1 ), { temporal: true } );
	if ( inspected.error ) {
		return invalid( __( 'Enter a valid formula.', 'presswow-forms' ) );
	}
	const allDescriptors = context.descriptors || [];
	const originalCurrentIndex = allDescriptors.findIndex(
		( field ) => field.clientId === context.currentClientId
	);
	const allowPasswords = expectedType === 'boolean';
	const descriptors = allDescriptors.filter(
		( descriptor ) => allowPasswords || descriptor?.inputType !== 'password'
	);
	const currentIndex = allDescriptors
		.slice(
			0,
			originalCurrentIndex < 0
				? allDescriptors.length
				: originalCurrentIndex
		)
		.filter(
			( descriptor ) =>
				allowPasswords || descriptor?.inputType !== 'password'
		).length;
	const dependencies = inspected.dependencies.filter(
		( identifier ) => identifier.toLowerCase() !== 'value'
	);
	const resolver = createFormulaVariables(
		descriptors,
		new Map(),
		currentIndex < 0 ? descriptors.length : currentIndex
	);
	if ( resolver.canonicalizeDependencies( dependencies ).errors.length ) {
		return invalid(
			allowPasswords
				? __(
						'Use only available fields that come before this field.',
						'presswow-forms'
					)
				: __(
						'Use only available non-password fields that come before this field.',
						'presswow-forms'
					)
		);
	}
	let sample = '';
	if ( expectedType === 'date' ) {
		sample = '2026-01-01';
	} else if ( expectedType === 'time' ) {
		sample = '12:00';
	}
	const variables = Object.fromEntries(
		inspected.dependencies.map( ( dependency ) => [ dependency, sample ] )
	);
	const result = evaluateFormula(
		source.slice( 1 ),
		variables,
		context.clock || VALIDATION_DIAGNOSTICS_CONTEXT,
		{ temporal: true }
	);
	const validResult =
		result.success &&
		( ( expectedType === 'boolean' && result.type === 'boolean' ) ||
			( expectedType === 'date' &&
				result.type === 'string' &&
				validDate( result.value ) ) ||
			( expectedType === 'time' &&
				result.type === 'string' &&
				timePattern.test( result.value ) ) );
	if ( ! validResult ) {
		let message = __(
			'The formula must return a Boolean value: true or false.',
			'presswow-forms'
		);
		if ( expectedType === 'date' ) {
			message = __(
				'The formula must return a valid date.',
				'presswow-forms'
			);
		} else if ( expectedType === 'time' ) {
			message = __(
				'The formula must return a valid time.',
				'presswow-forms'
			);
		}
		return invalid( message );
	}
	return { error: '', value: result.value, type: result.type };
};

const formulaExpectedType = ( parameter, definition ) => {
	if ( parameter?.resultType ) {
		return parameter.resultType;
	}
	const siblingTypes = ( definition?.editor?.parameters || [] ).map(
		( item ) => item?.type
	);
	if ( siblingTypes.includes( 'date' ) ) {
		return 'date';
	}
	if ( siblingTypes.includes( 'time' ) ) {
		return 'time';
	}
	return 'boolean';
};

const activeParameter = ( parameter, rule, definition ) => {
	const discriminator = definition?.parameterSchema?.discriminator;
	if ( ! discriminator || parameter.key === discriminator.property ) {
		return true;
	}
	const branch =
		discriminator.mapping?.[ rule.parameters?.[ discriminator.property ] ];
	return Boolean( branch?.properties?.[ parameter.key ] );
};

const parameterDiagnostics = ( rule, definition, context ) => {
	const errors = {};
	const results = {};
	( definition?.editor?.parameters || [] ).forEach( ( parameter ) => {
		if ( ! activeParameter( parameter, rule, definition ) ) {
			return;
		}
		if ( parameter.type === 'field' ) {
			const choices = context.equalsChoices || [];
			if (
				! choices.some(
					( field ) =>
						field.key === rule.parameters?.[ parameter.key ]
				)
			) {
				errors[ parameter.key ] = __(
					'Choose an available field.',
					'presswow-forms'
				);
			}
		}
		if ( parameter.type === 'formula' ) {
			const expectedType = formulaExpectedType( parameter, definition );
			const diagnostic = formulaDiagnostic(
				rule.parameters?.[ parameter.key ],
				context,
				expectedType
			);
			if ( diagnostic.error ) {
				errors[ parameter.key ] = diagnostic.error;
			} else {
				results[ parameter.key ] = diagnostic;
			}
		}
	} );
	return { errors, results };
};

const resolvedBound = ( rule, definition, result ) => {
	const parameters = definition?.editor?.parameters || [];
	const temporal = parameters.find(
		( parameter ) => parameter.type === 'date' || parameter.type === 'time'
	);
	if ( temporal && activeParameter( temporal, rule, definition ) ) {
		return rule.parameters?.[ temporal.key ];
	}
	const formula = parameters.find(
		( parameter ) => parameter.type === 'formula'
	);
	if ( formula && activeParameter( formula, rule, definition ) ) {
		return result.parameterResults?.[ formula.key ]?.value;
	}
	const number = parameters.find(
		( parameter ) =>
			parameter.type === 'number' || parameter.type === 'text'
	);
	return number ? rule.parameters?.[ number.key ] : undefined;
};

export const validateValidationRules = ( rules, context = {} ) => {
	const definitions =
		context.definitions ||
		globalThis.pwformsEditorConfig?.validationRuleDefinitions ||
		{};
	const source = Array.isArray( rules ) ? rules : [];
	const seenIds = new Set();
	const seenSingletons = new Set();
	const normalizedAll = normalizeValidationRules(
		{ inputType: context.fieldType, validationRules: source },
		definitions
	);
	const results = source.map( ( rule ) => {
		const effectiveRule = authoringRule( rule );
		const definition = definitions?.[ rule?.type ];
		const output = {
			parameters: {},
			parameterResults: {},
			message: '',
			general: '',
		};
		const id = typeof rule?.id === 'string' ? rule.id.toLowerCase() : '';
		const duplicateId = id && seenIds.has( id );
		if ( id ) {
			seenIds.add( id );
		}
		const duplicateSingleton =
			definition?.singleton && seenSingletons.has( rule?.type );
		if ( definition?.singleton ) {
			seenSingletons.add( rule.type );
		}
		const normalized = normalizeOne(
			effectiveRule,
			context.fieldType,
			definition
		);
		const validId = normalized?.mandatory
			? normalized.id === rule?.id
			: UUID_PATTERN.test( id );
		if (
			duplicateId ||
			duplicateSingleton ||
			! validId ||
			! normalized ||
			normalized.invalid
		) {
			output.general = __(
				'This validation rule is invalid.',
				'presswow-forms'
			);
			const key = invalidParameterKey( effectiveRule, definition );
			if ( key && normalized?.invalid ) {
				output.parameters[ key ] = genericParameterError();
			}
		} else {
			const parameterState = parameterDiagnostics(
				normalized,
				definition,
				context
			);
			output.parameters = parameterState.errors;
			output.parameterResults = parameterState.results;
		}
		if (
			rule?.messageMode === 'custom' &&
			Array.from( String( rule.message || '' ) ).length > 500
		) {
			output.message = __(
				'Keep the message within 500 characters.',
				'presswow-forms'
			);
		}
		return output;
	} );

	const pairGroups = new Map();
	source.forEach( ( rule, index ) => {
		const definition = definitions?.[ rule?.type ];
		const pair = definition?.editor?.rangePair;
		if (
			pair?.key &&
			( pair.role === 'minimum' || pair.role === 'maximum' )
		) {
			pairGroups.set( `${ pair.key }:${ pair.role }`, {
				rule,
				definition,
				index,
			} );
			return;
		}
		const match = /^(minimum|maximum)_(length|value|date|time)$/u.exec(
			rule?.type || ''
		);
		if ( match ) {
			pairGroups.set( `${ match[ 2 ] }:${ match[ 1 ] }`, {
				rule,
				definition,
				index,
			} );
		}
	} );
	for ( const key of [ 'length', 'value', 'date' ] ) {
		const minimum = pairGroups.get( `${ key }:minimum` );
		const maximum = pairGroups.get( `${ key }:maximum` );
		if ( ! minimum || ! maximum ) {
			continue;
		}
		const min = resolvedBound(
			minimum.rule,
			minimum.definition,
			results[ minimum.index ]
		);
		const max = resolvedBound(
			maximum.rule,
			maximum.definition,
			results[ maximum.index ]
		);
		if (
			min === undefined ||
			max === undefined ||
			Object.keys( results[ minimum.index ].parameters ).length ||
			Object.keys( results[ maximum.index ].parameters ).length
		) {
			continue;
		}
		let reversed = String( min ) > String( max );
		if ( key === 'length' ) {
			reversed = Number.parseInt( min, 10 ) > Number.parseInt( max, 10 );
		} else if ( key === 'value' ) {
			reversed = compareCanonicalValidationNumbers( min, max ) === 1;
		}
		if ( reversed ) {
			const parameter = maximum.definition?.editor?.parameters?.find(
				( item ) =>
					activeParameter( item, maximum.rule, maximum.definition ) &&
					[ 'number', 'text', 'date', 'formula' ].includes(
						item.type
					)
			);
			if ( parameter ) {
				results[ maximum.index ].parameters[ parameter.key ] = __(
					'Maximum must be at least the minimum.',
					'presswow-forms'
				);
			}
		}
	}

	const firstInvalidIndex = results.findIndex(
		( errors ) =>
			errors.general ||
			errors.message ||
			Object.keys( errors.parameters ).length
	);
	const authoredTypes = new Set( source.map( ( rule ) => rule?.type ) );
	const restoredMandatoryCount = normalizedAll.filter(
		( rule ) => rule.mandatory && ! authoredTypes.has( rule.type )
	).length;
	// Implicit format checks are valid without opening a field inspector.
	// Count retained authored rules so restoration cannot conceal truncation.
	const structurallyChanged =
		normalizedAll.length - restoredMandatoryCount !== source.length;
	return {
		isValid:
			firstInvalidIndex === -1 &&
			! structurallyChanged &&
			source.length <= 20,
		firstInvalidRuleId:
			firstInvalidIndex === -1
				? ''
				: source[ firstInvalidIndex ]?.id || '',
		firstInvalidParameter:
			firstInvalidIndex === -1
				? ''
				: Object.keys( results[ firstInvalidIndex ].parameters )[ 0 ] ||
					( results[ firstInvalidIndex ].message ? 'message' : '' ),
		rules: results,
	};
};

const validationBlocks = ( blocks, output = [] ) => {
	( Array.isArray( blocks ) ? blocks : [] ).forEach( ( block ) => {
		if ( isFieldBlock( block?.name ) ) {
			output.push( block );
		}
		validationBlocks( block?.innerBlocks, output );
	} );
	return output;
};

export const buildValidationInventory = ( blocks ) => {
	const descriptors = validationFieldIndex( blocks );
	return {
		descriptors,
		fields: validationBlocks( blocks ).map( ( block ) => ( {
			block,
			equalsChoices: getEqualsChoicesFromIndex(
				descriptors,
				block.clientId
			),
		} ) ),
	};
};

export const hasInvalidEditorValidation = ( blocks, definitions ) => {
	const inventory = buildValidationInventory( blocks );
	const seenRuleIds = new Set();
	const duplicateAuthoredId = inventory.fields.some( ( { block } ) =>
		( block.attributes?.validationRules || [] ).some( ( rule ) => {
			const id =
				typeof rule?.id === 'string' ? rule.id.toLowerCase() : '';
			if ( ! UUID_PATTERN.test( id ) ) {
				return false;
			}
			if ( seenRuleIds.has( id ) ) {
				return true;
			}
			seenRuleIds.add( id );
			return false;
		} )
	);

	return (
		duplicateAuthoredId ||
		inventory.fields.some(
			( { block, equalsChoices } ) =>
				! validateValidationRules(
					block.attributes?.validationRules || [],
					{
						fieldType:
							block.attributes?.inputType ||
							block.name.replace( 'pwforms/', '' ),
						descriptors: inventory.descriptors,
						currentClientId: block.clientId,
						equalsChoices,
						definitions,
					}
				).isValid
		)
	);
};
