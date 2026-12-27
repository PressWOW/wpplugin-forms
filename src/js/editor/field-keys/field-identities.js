/**
 * Reconcile identities copied by Gutenberg block duplication.
 *
 * @package
 */

import { createUuid } from '../../shared/uuid';
import {
	createFormulaVariables,
	foldFormulaIdentifier,
} from '../../formulas/formula-variables';
import { assignFieldKeys, isFieldBlock } from '../settings/field-key';

const UUID_PATTERN =
	/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iu;

const editorDefinitions = () =>
	globalThis.pwformsEditorConfig?.validationRuleDefinitions || {};

const collectFields = ( blocks ) => {
	const fields = [];
	const walk = ( list ) =>
		( Array.isArray( list ) ? list : [] ).forEach( ( block ) => {
			if ( isFieldBlock( block?.name ) ) {
				fields.push( block );
			}
			walk( block?.innerBlocks );
		} );
	walk( blocks );
	return fields;
};

const stableValue = ( value ) => {
	if ( Array.isArray( value ) ) {
		return value.map( stableValue );
	}
	if ( value && typeof value === 'object' ) {
		return Object.keys( value )
			.sort()
			.reduce( ( result, key ) => {
				result[ key ] = stableValue( value[ key ] );
				return result;
			}, {} );
	}
	return value;
};

const comparableBlock = ( block ) => ( {
	name: block?.name || '',
	attributes: block?.attributes || {},
	innerBlocks: ( Array.isArray( block?.innerBlocks )
		? block.innerBlocks
		: []
	).map( comparableBlock ),
} );

const blockSignature = ( block ) =>
	JSON.stringify( stableValue( comparableBlock( block ) ) );

const indexBlocks = ( blocks ) => {
	const ordered = [];
	const byClientId = new Map();
	const parentByClientId = new Map();
	const walk = ( list, parentClientId = '' ) =>
		( Array.isArray( list ) ? list : [] ).forEach( ( block ) => {
			if ( ! block?.clientId ) {
				return;
			}
			ordered.push( block );
			byClientId.set( block.clientId, block );
			parentByClientId.set( block.clientId, parentClientId );
			walk( block.innerBlocks, block.clientId );
		} );
	walk( blocks );
	return { ordered, byClientId, parentByClientId };
};

const blockFieldBoundaries = ( blocks ) => {
	const boundaries = new Map();
	let fieldIndex = 0;
	const walk = ( list ) =>
		( Array.isArray( list ) ? list : [] ).forEach( ( block ) => {
			if ( block?.clientId ) {
				boundaries.set( block.clientId, fieldIndex );
			}
			if ( isFieldBlock( block?.name ) ) {
				fieldIndex += 1;
			}
			walk( block?.innerBlocks );
		} );
	walk( blocks );
	return boundaries;
};

const pairSubtree = ( source, copy, pairs ) => {
	if ( ! source?.clientId || ! copy?.clientId ) {
		return;
	}
	pairs.push( { source, copy } );
	const sourceChildren = Array.isArray( source.innerBlocks )
		? source.innerBlocks
		: [];
	const copyChildren = Array.isArray( copy.innerBlocks )
		? copy.innerBlocks
		: [];
	sourceChildren.forEach( ( child, index ) =>
		pairSubtree( child, copyChildren[ index ], pairs )
	);
};

const copiedSubtrees = ( blocks, previousBlocks ) => {
	if ( ! Array.isArray( previousBlocks ) || previousBlocks.length === 0 ) {
		return [];
	}
	const current = indexBlocks( blocks );
	const previous = indexBlocks( previousBlocks );
	const previousIds = new Set( previous.byClientId.keys() );
	const previousOrder = new Map(
		previous.ordered.map( ( block, index ) => [ block.clientId, index ] )
	);
	const currentOrder = new Map(
		current.ordered.map( ( block, index ) => [ block.clientId, index ] )
	);
	const roots = current.ordered.filter( ( block ) => {
		if ( previousIds.has( block.clientId ) ) {
			return false;
		}
		const parentId = current.parentByClientId.get( block.clientId );
		return ! parentId || previousIds.has( parentId );
	} );

	return roots.flatMap( ( copy ) => {
		const signature = blockSignature( copy );
		const copyPosition = currentOrder.get( copy.clientId ) ?? Infinity;
		const candidates = previous.ordered
			.filter( ( source ) => blockSignature( source ) === signature )
			.filter(
				( source ) =>
					( currentOrder.get( source.clientId ) ?? Infinity ) <
					copyPosition
			)
			.sort(
				( left, right ) =>
					( previousOrder.get( right.clientId ) ?? -1 ) -
					( previousOrder.get( left.clientId ) ?? -1 )
			);
		if ( candidates.length === 0 ) {
			return [];
		}
		const pairs = [];
		pairSubtree( candidates[ 0 ], copy, pairs );
		return [ pairs ];
	} );
};

const formulaDefault = ( block ) => {
	if ( [ 'pwforms/textfield', 'pwforms/textarea' ].includes( block?.name ) ) {
		return block.attributes?.inputType !== 'password';
	}
	return (
		[ 'pwforms/radio-buttons', 'pwforms/dropdown' ].includes(
			block?.name
		) && block.attributes?.defaultMode === 'custom'
	);
};

const rewriteFormulaTokens = ( source, resolver, fieldKeyMap ) => {
	if ( typeof source !== 'string' || ! source.includes( '%' ) ) {
		return source;
	}
	let result = '';
	let position = 0;
	let formulaDepth = source.startsWith( '=' ) ? 1 : 0;
	let quote = '';
	let escaped = false;

	while ( position < source.length ) {
		const character = source[ position ];
		if ( formulaDepth > 0 && quote ) {
			result += character;
			if ( escaped ) {
				escaped = false;
			} else if ( character === '\\' ) {
				escaped = true;
			} else if ( character === quote ) {
				quote = '';
			}
			position += 1;
			continue;
		}
		if (
			formulaDepth === 0 &&
			character === '(' &&
			source[ position + 1 ] === '='
		) {
			formulaDepth = 1;
			result += '(=';
			position += 2;
			continue;
		}
		if ( formulaDepth > 0 && [ "'", '"' ].includes( character ) ) {
			quote = character;
			result += character;
			position += 1;
			continue;
		}
		if ( formulaDepth > 0 && character === '(' ) {
			formulaDepth += 1;
		} else if ( formulaDepth > 0 && character === ')' ) {
			formulaDepth -= 1;
		}
		if ( character !== '%' ) {
			result += character;
			position += 1;
			continue;
		}

		const end = source.indexOf( '%', position + 1 );
		if ( end < 0 ) {
			result += source.slice( position );
			break;
		}
		const identifier = source.slice( position + 1, end ).trim();
		if ( foldFormulaIdentifier( identifier ) === 'value' ) {
			result += source.slice( position, end + 1 );
			position = end + 1;
			continue;
		}
		const resolved = resolver.resolve( identifier );
		const remapped = resolved.found
			? fieldKeyMap.get( resolved.key )
			: undefined;
		result += remapped
			? `%${ remapped }%`
			: source.slice( position, end + 1 );
		position = end + 1;
	}

	return result;
};

const validationParameterSemantics = ( rule, definitions ) =>
	new Map(
		( Array.isArray( definitions?.[ rule?.type ]?.editor?.parameters )
			? definitions[ rule.type ].editor.parameters
			: []
		)
			.filter(
				( parameter ) =>
					typeof parameter?.key === 'string' &&
					[ 'field', 'formula' ].includes( parameter?.type )
			)
			.map( ( parameter ) => [ parameter.key, parameter.type ] )
	);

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
	if ( ! value || typeof value !== 'object' ) {
		return value;
	}
	return Object.entries( value ).reduce( ( result, [ key, item ] ) => {
		if ( semantics.get( key ) === 'field' && typeof item === 'string' ) {
			result[ key ] = fieldKeyMap.get( item ) || item;
		} else if (
			semantics.get( key ) === 'formula' &&
			typeof item === 'string'
		) {
			result[ key ] = rewriteFormulaTokens( item, resolver, fieldKeyMap );
		} else {
			result[ key ] = rewriteValidationParameters(
				item,
				resolver,
				fieldKeyMap,
				semantics
			);
		}
		return result;
	}, {} );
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

/**
 * Return block-attribute patches for copied field keys and authored rule UUIDs.
 *
 * Deterministic mandatory rule IDs are intentionally field-local and are not
 * UUIDs. Malformed IDs remain untouched so validation can continue to fail
 * closed. The first valid identity in document order always wins.
 *
 * @param {Array<Object>}                   blocks         Complete editor block tree.
 * @param {(...args: unknown[]) => unknown} idFactory      UUID source.
 * @param {Array<Object>}                   previousBlocks Previous editor block tree.
 * @param {Object}                          definitions    Frozen validation definitions.
 * @return {Array<{clientId: string, attributes: Object}>} Attribute patches.
 */
export const reconcileFieldIdentities = (
	blocks,
	idFactory = createUuid,
	previousBlocks = [],
	definitions = editorDefinitions()
) => {
	const fields = collectFields( blocks );
	const keys = assignFieldKeys(
		fields.map( ( field ) => ( {
			label: field.attributes?.label || '',
			fieldKey: field.attributes?.fieldKey || '',
		} ) )
	);
	const seenIds = new Set();
	const reservedIds = new Set(
		fields.flatMap( ( field ) =>
			( field.attributes?.validationRules || [] )
				.map( ( rule ) =>
					typeof rule?.id === 'string' ? rule.id.toLowerCase() : ''
				)
				.filter( ( id ) => UUID_PATTERN.test( id ) )
		)
	);
	const patchByClientId = new Map();
	const patch = ( clientId, attributes ) => {
		if ( ! clientId || Object.keys( attributes ).length === 0 ) {
			return;
		}
		patchByClientId.set( clientId, {
			...( patchByClientId.get( clientId ) || {} ),
			...attributes,
		} );
	};

	fields.forEach( ( field, fieldIndex ) => {
		const attributes = {};
		const fieldKey = field.attributes?.fieldKey || '';
		if ( fieldKey !== keys[ fieldIndex ] ) {
			attributes.fieldKey = keys[ fieldIndex ];
		}

		const rules = Array.isArray( field.attributes?.validationRules )
			? field.attributes.validationRules
			: [];
		let rulesChanged = false;
		const validationRules = rules.map( ( rule ) => {
			const id = typeof rule?.id === 'string' ? rule.id : '';
			if ( ! UUID_PATTERN.test( id ) ) {
				return rule;
			}

			const key = id.toLowerCase();
			if ( ! seenIds.has( key ) ) {
				return rule;
			}

			const nextId = allocateRuleId( reservedIds, idFactory );
			reservedIds.add( nextId.toLowerCase() );
			rulesChanged = true;
			return { ...rule, id: nextId };
		} );
		validationRules.forEach( ( rule ) => {
			const id =
				typeof rule?.id === 'string' ? rule.id.toLowerCase() : '';
			if ( UUID_PATTERN.test( id ) ) {
				seenIds.add( id );
			}
		} );

		if ( rulesChanged ) {
			attributes.validationRules = validationRules;
		}
		patch( field.clientId, attributes );
	} );

	const previousFields = collectFields( previousBlocks );
	const previousKeys = assignFieldKeys(
		previousFields.map( ( field ) => ( {
			label: field.attributes?.label || '',
			fieldKey: field.attributes?.fieldKey || '',
		} ) )
	);
	const previousDescriptors = previousFields.map( ( field, index ) => ( {
		key: previousKeys[ index ],
		label: field.attributes?.label || '',
	} ) );
	const previousFieldKeyByClientId = new Map(
		previousFields.map( ( field, index ) => [
			field.clientId,
			previousKeys[ index ],
		] )
	);
	const currentFieldKeyByClientId = new Map(
		fields.map( ( field, index ) => [ field.clientId, keys[ index ] ] )
	);
	const boundaries = blockFieldBoundaries( previousBlocks );

	const copiedPairs = copiedSubtrees( blocks, previousBlocks ).flat();
	const fieldKeyMap = new Map();
	copiedPairs.forEach( ( { source, copy } ) => {
		if ( ! isFieldBlock( source.name ) || ! isFieldBlock( copy.name ) ) {
			return;
		}
		const sourceKey = previousFieldKeyByClientId.get( source.clientId );
		const copyKey = currentFieldKeyByClientId.get( copy.clientId );
		if ( sourceKey && copyKey ) {
			fieldKeyMap.set( sourceKey, copyKey );
		}
	} );

	if ( fieldKeyMap.size > 0 ) {
		copiedPairs.forEach( ( { source, copy } ) => {
			const beforeIndex = boundaries.get( source.clientId ) ?? Infinity;
			const resolver = createFormulaVariables(
				previousDescriptors,
				new Map(),
				beforeIndex
			);
			const attributes = {};
			const copyAttributes = copy.attributes || {};

			if ( typeof copyAttributes.visibilityCondition === 'string' ) {
				const visibilityCondition = rewriteFormulaTokens(
					copyAttributes.visibilityCondition,
					resolver,
					fieldKeyMap
				);
				if (
					visibilityCondition !== copyAttributes.visibilityCondition
				) {
					attributes.visibilityCondition = visibilityCondition;
				}
			}
			if (
				formulaDefault( copy ) &&
				typeof copyAttributes.defaultValue === 'string'
			) {
				const defaultValue = rewriteFormulaTokens(
					copyAttributes.defaultValue,
					resolver,
					fieldKeyMap
				);
				if ( defaultValue !== copyAttributes.defaultValue ) {
					attributes.defaultValue = defaultValue;
				}
			}
			if ( Array.isArray( copyAttributes.validationRules ) ) {
				const currentRules =
					patchByClientId.get( copy.clientId )?.validationRules ||
					copyAttributes.validationRules;
				const validationRules = currentRules.map( ( rule ) => ( {
					...rule,
					parameters: rewriteValidationParameters(
						rule?.parameters || {},
						resolver,
						fieldKeyMap,
						validationParameterSemantics( rule, definitions )
					),
				} ) );
				if (
					JSON.stringify( validationRules ) !==
					JSON.stringify( currentRules )
				) {
					attributes.validationRules = validationRules;
				}
			}
			patch( copy.clientId, attributes );
		} );
	}

	return fields
		.map( ( field ) => field.clientId )
		.concat(
			Array.from( patchByClientId.keys() ).filter(
				( clientId ) =>
					! fields.some( ( field ) => field.clientId === clientId )
			)
		)
		.filter( ( clientId, index, ids ) => ids.indexOf( clientId ) === index )
		.filter( ( clientId ) => patchByClientId.has( clientId ) )
		.map( ( clientId ) => ( {
			clientId,
			attributes: patchByClientId.get( clientId ),
		} ) );
};
