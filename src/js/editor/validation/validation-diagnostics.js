/**
 * Blocking diagnostics for validation-rule authoring.
 *
 * @package
 */

import { __ } from '@wordpress/i18n';
import { evaluateFormula, inspectFormula } from '../../formulas/formula-engine';
import { createFormulaVariables } from '../../formulas/formula-variables';
import { normalizeValidationRules } from '../../validation/rule-schema';
import { UUID_PATTERN } from '../../shared/uuid';
import {
	activeParam,
	collectValidationFields,
	draftRule,
	getEqualsChoicesFromIndex,
	hasRuleError,
	MAX_VALIDATION_RULES,
	ruleDefs,
} from './validation-model';

export const VALIDATION_DIAGNOSTICS_CONTEXT = Object.freeze( {
	timezone: 'UTC',
	serverTimestamp: '2026-01-01T12:00:00Z',
} );

const DATE_RE = /^(\d{4})-(\d{2})-(\d{2})$/u;
const TIME_RE = /^(?:[01]\d|2[0-3]):[0-5]\d$/u;
const RANGE_RE = /^(minimum|maximum)_(length|value|date|time)$/u;
const BOUND_TYPES = [ 'date', 'time', 'formula', 'number', 'text' ];

const validDate = ( value ) => {
	const m = DATE_RE.exec( String( value ?? '' ) );
	if ( ! m ) {
		return false;
	}
	const [ , y, mo, d ] = m.map( Number );
	const leap = y % 4 === 0 && ( y % 100 !== 0 || y % 400 === 0 );
	const max = [ 31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 ];
	return y >= 1 && mo >= 1 && mo <= 12 && d >= 1 && d <= max[ mo - 1 ];
};

const FORMULA_SPECS = {
	boolean: [
		'',
		( r ) => r.type === 'boolean',
		__(
			'The formula must return a Boolean value: true or false.',
			'presswow-forms'
		),
	],
	date: [
		'2026-01-01',
		( r ) => r.type === 'string' && validDate( r.value ),
		__( 'The formula must return a valid date.', 'presswow-forms' ),
	],
	time: [
		'12:00',
		( r ) => r.type === 'string' && TIME_RE.test( r.value ),
		__( 'The formula must return a valid time.', 'presswow-forms' ),
	],
};

const invalidParamKey = ( rule, def ) => {
	const params = def?.editor?.parameters || [];
	const d = def?.parameterSchema?.discriminator;
	const props = d?.mapping?.[ rule?.parameters?.[ d.property ] ]?.properties;
	const active = props
		? params.find(
				( p ) => p?.key !== d.property && Object.hasOwn( props, p?.key )
			)
		: null;
	return active?.key || params.find( ( p ) => p?.key )?.key || '';
};

export const compareCanonicalValidationNumbers = ( left, right ) => {
	const res = evaluateFormula(
		'if(%left% > %right%, 1, if(%left% < %right%, -1, 0))',
		{
			left: { type: 'numeric', value: String( left ) },
			right: { type: 'numeric', value: String( right ) },
		}
	);
	return res.success ? res.value : null;
};

const RANGE_CMP = {
	length: ( a, b ) => Number.parseInt( a, 10 ) > Number.parseInt( b, 10 ),
	value: ( a, b ) => compareCanonicalValidationNumbers( a, b ) === 1,
	date: ( a, b ) => String( a ) > String( b ),
};

const getResolver = ( ctx, allowPw, cache ) => {
	if ( ! cache[ allowPw ] ) {
		const list = [];
		let idx = -1;
		for ( const d of ctx.descriptors || [] ) {
			if ( d.clientId === ctx.currentClientId ) {
				idx = list.length;
			}
			if ( allowPw || d?.inputType !== 'password' ) {
				list.push( d );
			}
		}
		cache[ allowPw ] = createFormulaVariables(
			list,
			new Map(),
			idx < 0 ? list.length : idx
		);
	}
	return cache[ allowPw ];
};

const formulaDiagnostic = ( src, ctx, expected = 'boolean', cache = {} ) => {
	const fail = ( error ) => ( { error, value: null, type: null } );
	if ( typeof src !== 'string' || ! src.startsWith( '=' ) ) {
		return fail(
			__( 'Enter a formula beginning with =.', 'presswow-forms' )
		);
	}
	if ( Array.from( src ).length > 4096 ) {
		return fail(
			__( 'Keep the formula within 4,096 characters.', 'presswow-forms' )
		);
	}
	const expr = src.slice( 1 );
	const info = inspectFormula( expr, { temporal: true } );
	if ( info.error ) {
		return fail( __( 'Enter a valid formula.', 'presswow-forms' ) );
	}
	const allowPw = expected === 'boolean';
	const deps = info.dependencies.filter(
		( d ) => d.toLowerCase() !== 'value'
	);
	if (
		getResolver( ctx, allowPw, cache ).canonicalizeDependencies( deps )
			.errors.length
	) {
		return fail(
			allowPw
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
	const spec = FORMULA_SPECS[ expected ];
	const sample = spec ? spec[ 0 ] : '';
	const vars = Object.fromEntries(
		info.dependencies.map( ( d ) => [ d, sample ] )
	);
	const res = evaluateFormula(
		expr,
		vars,
		ctx.clock || VALIDATION_DIAGNOSTICS_CONTEXT,
		{ temporal: true }
	);
	if ( ! res.success || ! spec?.[ 1 ]( res ) ) {
		return fail( ( spec || FORMULA_SPECS.boolean )[ 2 ] );
	}
	return { error: '', value: res.value, type: res.type };
};

const resolvedBound = ( rule, def, res ) => {
	const p = ( def?.editor?.parameters || [] ).find(
		( item ) =>
			BOUND_TYPES.includes( item.type ) &&
			activeParam( item, rule.parameters, def )
	);
	if ( ! p ) {
		return null;
	}
	return {
		key: p.key,
		value:
			p.type === 'formula'
				? res.parameterResults?.[ p.key ]?.value
				: rule.parameters?.[ p.key ],
	};
};

export const validateValidationRules = ( rules, context = {} ) => {
	const src = Array.isArray( rules ) ? rules : [];
	if ( ! src.length ) {
		return {
			isValid: true,
			firstInvalidRuleId: '',
			firstInvalidParameter: '',
			rules: [],
		};
	}

	const defs = context.definitions || ruleDefs();
	const seenIds = new Set();
	const seenSingletons = new Set();
	const equalsKeys = new Set(
		( context.equalsChoices || [] ).map( ( f ) => f.key )
	);
	const cache = {};
	const pairs = new Map();

	const results = src.map( ( rule, index ) => {
		const eff = draftRule( rule );
		const def = defs?.[ rule?.type ];
		const out = {
			parameters: {},
			parameterResults: {},
			message: '',
			general: '',
		};
		const id = typeof rule?.id === 'string' ? rule.id.toLowerCase() : '';
		const dupId = Boolean( id && seenIds.has( id ) );
		if ( id ) {
			seenIds.add( id );
		}
		const dupSingle = Boolean(
			def?.singleton && seenSingletons.has( rule?.type )
		);
		if ( def?.singleton ) {
			seenSingletons.add( rule.type );
		}
		const norm = def
			? normalizeValidationRules(
					{ inputType: context.fieldType, validationRules: [ eff ] },
					{ [ def.type ]: def }
				).find( ( item ) => item.type === def.type )
			: null;
		const validId = norm?.mandatory
			? norm.id === rule?.id
			: UUID_PATTERN.test( id );

		if ( dupId || dupSingle || ! validId || ! norm || norm.invalid ) {
			out.general = __(
				'This validation rule is invalid.',
				'presswow-forms'
			);
			const key = norm?.invalid && invalidParamKey( eff, def );
			if ( key ) {
				out.parameters[ key ] = __(
					'Enter a value that matches this rule’s requirements.',
					'presswow-forms'
				);
			}
		} else {
			for ( const p of def?.editor?.parameters || [] ) {
				if ( ! activeParam( p, norm.parameters, def ) ) {
					continue;
				}
				if (
					p.type === 'field' &&
					! equalsKeys.has( norm.parameters?.[ p.key ] )
				) {
					out.parameters[ p.key ] = __(
						'Choose an available field.',
						'presswow-forms'
					);
				} else if ( p.type === 'formula' ) {
					const expected =
						p.resultType ||
						( def?.editor?.parameters || [] ).find(
							( x ) => x?.type === 'date' || x?.type === 'time'
						)?.type ||
						'boolean';
					const diag = formulaDiagnostic(
						norm.parameters?.[ p.key ],
						context,
						expected,
						cache
					);
					if ( diag.error ) {
						out.parameters[ p.key ] = diag.error;
					} else {
						out.parameterResults[ p.key ] = diag;
					}
				}
			}
		}

		if (
			rule?.messageMode === 'custom' &&
			Array.from( String( rule.message || '' ) ).length > 500
		) {
			out.message = __(
				'Keep the message within 500 characters.',
				'presswow-forms'
			);
		}

		const rp = def?.editor?.rangePair;
		const m = ! rp?.key && RANGE_RE.exec( rule?.type || '' );
		const pk =
			rp?.key && ( rp.role === 'minimum' || rp.role === 'maximum' )
				? `${ rp.key }:${ rp.role }`
				: m && `${ m[ 2 ] }:${ m[ 1 ] }`;
		if ( pk ) {
			pairs.set( pk, { rule, def, index } );
		}
		return out;
	} );

	for ( const [ key, isReversed ] of Object.entries( RANGE_CMP ) ) {
		const lo = pairs.get( `${ key }:minimum` );
		const hi = pairs.get( `${ key }:maximum` );
		if (
			! lo ||
			! hi ||
			Object.keys( results[ lo.index ].parameters ).length ||
			Object.keys( results[ hi.index ].parameters ).length
		) {
			continue;
		}
		const min = resolvedBound( lo.rule, lo.def, results[ lo.index ] );
		const max = resolvedBound( hi.rule, hi.def, results[ hi.index ] );
		if (
			min?.value !== undefined &&
			max?.value !== undefined &&
			isReversed( min.value, max.value )
		) {
			results[ hi.index ].parameters[ max.key ] = __(
				'Maximum must be at least the minimum.',
				'presswow-forms'
			);
		}
	}

	const firstBad = results.findIndex( hasRuleError );
	let changed = false;
	if ( firstBad === -1 && src.length <= MAX_VALIDATION_RULES ) {
		const all = normalizeValidationRules(
			{ inputType: context.fieldType, validationRules: src },
			defs
		);
		const types = new Set( src.map( ( r ) => r?.type ) );
		const restored = all.filter(
			( r ) => r.mandatory && ! types.has( r.type )
		).length;
		changed = all.length - restored !== src.length;
	}

	return {
		isValid:
			firstBad === -1 && ! changed && src.length <= MAX_VALIDATION_RULES,
		firstInvalidRuleId: firstBad === -1 ? '' : src[ firstBad ]?.id || '',
		firstInvalidParameter:
			firstBad === -1
				? ''
				: Object.keys( results[ firstBad ].parameters )[ 0 ] ||
					( results[ firstBad ].message ? 'message' : '' ),
		rules: results,
	};
};

export const buildValidationInventory = ( blocks ) => {
	const { descriptors, fieldBlocks } = collectValidationFields( blocks );
	return {
		descriptors,
		fields: fieldBlocks.map( ( block ) => ( {
			block,
			equalsChoices: getEqualsChoicesFromIndex(
				descriptors,
				block.clientId
			),
		} ) ),
	};
};

export const hasInvalidEditorValidation = ( blocks, definitions ) => {
	const { descriptors, fieldBlocks } = collectValidationFields( blocks );
	const seen = new Set();
	const defs = definitions || ruleDefs();

	return fieldBlocks.some( ( block ) => {
		const rules = block.attributes?.validationRules;
		if ( ! Array.isArray( rules ) || ! rules.length ) {
			return false;
		}
		for ( const rule of rules ) {
			const id =
				typeof rule?.id === 'string' ? rule.id.toLowerCase() : '';
			if ( UUID_PATTERN.test( id ) ) {
				if ( seen.has( id ) ) {
					return true;
				}
				seen.add( id );
			}
		}
		const needsEquals = rules.some( ( r ) =>
			defs?.[ r?.type ]?.editor?.parameters?.some(
				( p ) => p?.type === 'field'
			)
		);
		return ! validateValidationRules( rules, {
			fieldType:
				block.attributes?.inputType ||
				block.name.replace( 'pwforms/', '' ),
			descriptors,
			currentClientId: block.clientId,
			equalsChoices: needsEquals
				? getEqualsChoicesFromIndex( descriptors, block.clientId )
				: [],
			definitions: defs,
		} ).isValid;
	} );
};
