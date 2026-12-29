/**
 * Reconcile identities copied by Gutenberg block duplication.
 *
 * @package
 */

import { createUuid, UUID_PATTERN } from '../../shared/uuid';
import {
	createFormulaVariables,
	foldFormulaIdentifier,
} from '../../formulas/formula-variables';
import { findFormulaEnd } from '../../formulas/template-resolver';
import { assignFieldKeys, isFieldBlock } from '../settings/field-key';
import { areValuesEqual, isObject, walkBlocks } from '../utils';

const TEXT_FORMULA_FIELDS = new Set( [
	'pwforms/textfield',
	'pwforms/textarea',
] );
const CHOICE_FORMULA_FIELDS = new Set( [
	'pwforms/radio-buttons',
	'pwforms/dropdown',
] );
const FORMULA_TOKEN_RE =
	/'(?:\\.|[^'\\])*(?:'|$)|"(?:\\.|[^"\\])*(?:"|$)|%([^%]+)%/g;

const collectFields = ( blocks ) => {
	const fields = [];
	walkBlocks( blocks, ( block ) => {
		if ( isFieldBlock( block.name ) ) {
			fields.push( block );
		}
	} );
	return fields;
};

const fieldKeysFor = ( fields ) =>
	assignFieldKeys(
		fields.map( ( field ) => ( {
			label: field.attributes?.label || '',
			fieldKey: field.attributes?.fieldKey || '',
		} ) )
	);

const sameBlockStructure = ( first, second ) => {
	const left = first?.innerBlocks || [];
	const right = second?.innerBlocks || [];
	return (
		( first?.name || '' ) === ( second?.name || '' ) &&
		left.length === right.length &&
		areValuesEqual( first?.attributes || {}, second?.attributes || {} ) &&
		left.every( ( child, i ) => sameBlockStructure( child, right[ i ] ) )
	);
};

const pairSubtree = ( source, copy, pairs ) => {
	if ( ! source?.clientId || ! copy?.clientId ) {
		return;
	}
	pairs.push( { source, copy } );
	( source.innerBlocks || [] ).forEach( ( child, i ) =>
		pairSubtree( child, copy.innerBlocks?.[ i ], pairs )
	);
};

const copiedPairsBetween = ( blocks, previousBlocks ) => {
	if ( ! Array.isArray( previousBlocks ) || ! previousBlocks.length ) {
		return [];
	}

	const previousIds = new Set();
	const previousByName = new Map();
	walkBlocks( previousBlocks, ( block ) => {
		if ( ! block.clientId ) {
			return false;
		}
		previousIds.add( block.clientId );
		if ( ! previousByName.has( block.name ) ) {
			previousByName.set( block.name, [] );
		}
		previousByName.get( block.name ).push( block );
		return undefined;
	} );

	const currentOrder = new Map();
	const roots = [];
	const visit = ( list, parentId = '' ) => {
		for ( const block of Array.isArray( list ) ? list : [] ) {
			if ( ! block?.clientId ) {
				continue;
			}
			currentOrder.set( block.clientId, currentOrder.size );
			if (
				! previousIds.has( block.clientId ) &&
				( ! parentId || previousIds.has( parentId ) )
			) {
				roots.push( block );
			}
			visit( block.innerBlocks, block.clientId );
		}
	};
	visit( blocks );

	const pairs = [];
	for ( const copy of roots ) {
		const candidates = previousByName.get( copy.name ) || [];
		const copyPos = currentOrder.get( copy.clientId ) ?? Infinity;
		for ( let i = candidates.length - 1; i >= 0; i -= 1 ) {
			const source = candidates[ i ];
			if (
				( currentOrder.get( source.clientId ) ?? Infinity ) < copyPos &&
				sameBlockStructure( source, copy )
			) {
				pairSubtree( source, copy, pairs );
				break;
			}
		}
	}
	return pairs;
};

const hasFormulaDefault = ( block ) =>
	( TEXT_FORMULA_FIELDS.has( block?.name ) &&
		block.attributes?.inputType !== 'password' ) ||
	( CHOICE_FORMULA_FIELDS.has( block?.name ) &&
		block.attributes?.defaultMode === 'custom' );

const rewriteFormulaTokens = ( source, resolver, fieldKeyMap ) => {
	if ( typeof source !== 'string' || ! source.includes( '%' ) ) {
		return source;
	}
	const remap = ( match, raw ) => {
		if ( raw === undefined ) {
			return match;
		}
		const id = raw.trim();
		const resolved =
			foldFormulaIdentifier( id ) === 'value'
				? null
				: resolver.resolve( id );
		const next = resolved?.found
			? fieldKeyMap.get( resolved.key )
			: undefined;
		return next ? `%${ next }%` : match;
	};
	if ( source.startsWith( '=' ) ) {
		return `=${ source.slice( 1 ).replace( FORMULA_TOKEN_RE, remap ) }`;
	}

	let out = '';
	let pos = 0;
	while ( pos < source.length ) {
		const start = source.indexOf( '(=', pos );
		if ( start < 0 ) {
			return out + source.slice( pos ).replace( /%([^%]+)%/g, remap );
		}
		out += source.slice( pos, start ).replace( /%([^%]+)%/g, remap );
		const end = findFormulaEnd( source, start + 2 );
		if ( end < 0 ) {
			return (
				out +
				`(=${ source
					.slice( start + 2 )
					.replace( FORMULA_TOKEN_RE, remap ) }`
			);
		}
		out += `(=${ source
			.slice( start + 2, end )
			.replace( FORMULA_TOKEN_RE, remap ) })`;
		pos = end + 1;
	}
	return out;
};

const rewriteValidationParameters = (
	value,
	resolver,
	fieldKeyMap,
	semantics
) => {
	if ( Array.isArray( value ) ) {
		return value.map( ( item ) =>
			rewriteValidationParameters(
				item,
				resolver,
				fieldKeyMap,
				semantics
			)
		);
	}
	if ( ! isObject( value ) ) {
		return value;
	}
	return Object.fromEntries(
		Object.entries( value ).map( ( [ key, item ] ) => {
			const kind = semantics.get( key );
			if ( kind === 'field' && typeof item === 'string' ) {
				return [ key, fieldKeyMap.get( item ) || item ];
			}
			if ( kind === 'formula' && typeof item === 'string' ) {
				return [
					key,
					rewriteFormulaTokens( item, resolver, fieldKeyMap ),
				];
			}
			return [
				key,
				rewriteValidationParameters(
					item,
					resolver,
					fieldKeyMap,
					semantics
				),
			];
		} )
	);
};

const allocateRuleId = ( seenIds, idFactory ) => {
	for ( let attempt = 0; attempt < 100; attempt += 1 ) {
		const candidate = idFactory();
		if (
			typeof candidate === 'string' &&
			UUID_PATTERN.test( candidate ) &&
			! seenIds.has( candidate.toLowerCase() )
		) {
			return candidate;
		}
	}
	let candidate = createUuid();
	while ( seenIds.has( candidate.toLowerCase() ) ) {
		candidate = createUuid();
	}
	return candidate;
};

export const reconcileFieldIdentities = (
	blocks,
	idFactory = createUuid,
	previousBlocks = [],
	definitions = globalThis.pwformsEditorConfig?.validationRuleDefinitions ||
		{}
) => {
	const fields = collectFields( blocks );
	const keys = fieldKeysFor( fields );
	const seenIds = new Set();
	const reservedIds = new Set(
		fields.flatMap( ( f ) =>
			( f.attributes?.validationRules || [] )
				.map( ( r ) =>
					typeof r?.id === 'string' && UUID_PATTERN.test( r.id )
						? r.id.toLowerCase()
						: ''
				)
				.filter( Boolean )
		)
	);

	const patchByClientId = new Map();
	const patch = ( clientId, attributes ) => {
		if ( clientId && Object.keys( attributes ).length ) {
			patchByClientId.set( clientId, {
				...( patchByClientId.get( clientId ) || {} ),
				...attributes,
			} );
		}
	};

	fields.forEach( ( field, index ) => {
		const attributes = {};
		if ( ( field.attributes?.fieldKey || '' ) !== keys[ index ] ) {
			attributes.fieldKey = keys[ index ];
		}
		const rules = field.attributes?.validationRules;
		if ( Array.isArray( rules ) && rules.length ) {
			let rulesChanged = false;
			const fieldRuleIds = [];
			const validationRules = rules.map( ( rule ) => {
				const id = typeof rule?.id === 'string' ? rule.id : '';
				if ( ! UUID_PATTERN.test( id ) ) {
					return rule;
				}
				const lower = id.toLowerCase();
				if ( ! seenIds.has( lower ) ) {
					fieldRuleIds.push( lower );
					return rule;
				}
				const nextId = allocateRuleId( reservedIds, idFactory );
				const nextLower = nextId.toLowerCase();
				reservedIds.add( nextLower );
				fieldRuleIds.push( nextLower );
				rulesChanged = true;
				return { ...rule, id: nextId };
			} );
			fieldRuleIds.forEach( ( id ) => seenIds.add( id ) );
			if ( rulesChanged ) {
				attributes.validationRules = validationRules;
			}
		}
		patch( field.clientId, attributes );
	} );

	const copiedPairs = copiedPairsBetween( blocks, previousBlocks );
	if ( copiedPairs.length ) {
		const previousFields = [];
		const boundaries = new Map();
		walkBlocks( previousBlocks, ( block ) => {
			if ( block.clientId ) {
				boundaries.set( block.clientId, previousFields.length );
			}
			if ( isFieldBlock( block.name ) ) {
				previousFields.push( block );
			}
		} );
		const previousKeys = fieldKeysFor( previousFields );
		const previousDescriptors = previousFields.map( ( f, i ) => ( {
			key: previousKeys[ i ],
			label: f.attributes?.label || '',
		} ) );
		const prevKeyById = new Map(
			previousFields.map( ( f, i ) => [ f.clientId, previousKeys[ i ] ] )
		);
		const currKeyById = new Map(
			fields.map( ( f, i ) => [ f.clientId, keys[ i ] ] )
		);

		const fieldKeyMap = new Map();
		for ( const { source, copy } of copiedPairs ) {
			const srcKey = prevKeyById.get( source.clientId );
			const dstKey = currKeyById.get( copy.clientId );
			if ( srcKey && dstKey ) {
				fieldKeyMap.set( srcKey, dstKey );
			}
		}

		if ( fieldKeyMap.size ) {
			const semanticsCache = new Map();
			const semanticsFor = ( type ) => {
				if ( ! semanticsCache.has( type ) ) {
					semanticsCache.set(
						type,
						new Map(
							( definitions?.[ type ]?.editor?.parameters || [] )
								.filter(
									( p ) =>
										typeof p?.key === 'string' &&
										( p.type === 'field' ||
											p.type === 'formula' )
								)
								.map( ( p ) => [ p.key, p.type ] )
						)
					);
				}
				return semanticsCache.get( type );
			};

			for ( const { source, copy } of copiedPairs ) {
				const resolver = createFormulaVariables(
					previousDescriptors,
					new Map(),
					boundaries.get( source.clientId ) ?? Infinity
				);
				const attributes = {};
				const copyAttrs = copy.attributes || {};
				const rewriteAttr = ( key ) => {
					if ( typeof copyAttrs[ key ] === 'string' ) {
						const next = rewriteFormulaTokens(
							copyAttrs[ key ],
							resolver,
							fieldKeyMap
						);
						if ( next !== copyAttrs[ key ] ) {
							attributes[ key ] = next;
						}
					}
				};
				rewriteAttr( 'visibilityCondition' );
				if ( hasFormulaDefault( copy ) ) {
					rewriteAttr( 'defaultValue' );
				}
				if ( Array.isArray( copyAttrs.validationRules ) ) {
					const currentRules =
						patchByClientId.get( copy.clientId )?.validationRules ||
						copyAttrs.validationRules;
					const validationRules = currentRules.map( ( rule ) => {
						const semantics = semanticsFor( rule?.type );
						return semantics.size
							? {
									...rule,
									parameters: rewriteValidationParameters(
										rule?.parameters || {},
										resolver,
										fieldKeyMap,
										semantics
									),
								}
							: rule;
					} );
					if ( ! areValuesEqual( validationRules, currentRules ) ) {
						attributes.validationRules = validationRules;
					}
				}
				patch( copy.clientId, attributes );
			}
		}
	}

	return [
		...new Set( [
			...fields.map( ( f ) => f.clientId ),
			...patchByClientId.keys(),
		] ),
	]
		.filter( ( id ) => patchByClientId.has( id ) )
		.map( ( clientId ) => ( {
			clientId,
			attributes: patchByClientId.get( clientId ),
		} ) );
};
