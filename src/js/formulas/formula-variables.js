/**
 * Safe formula-variable lookup and dependency canonicalization.
 *
 * @package
 */

/**
 * Normalize an identifier for deterministic, locale-neutral lookup.
 *
 * JavaScript has no native full-case-fold operation. Folding each code point
 * through its uppercase expansion and lowercase result handles the supported
 * multi-character folds without optional Unicode-normalization dependencies.
 * Dotless `ı` is preserved as the known exception.
 *
 * @param {unknown} value Candidate identifier.
 * @return {string} Folded identifier, or an empty string for non-strings.
 */
export const foldFormulaIdentifier = ( value ) => {
	if ( typeof value !== 'string' ) {
		return '';
	}

	let folded = value.trim();
	for ( let pass = 0; pass < 3; pass += 1 ) {
		const next = Array.from( folded )
			.map( ( codePoint ) =>
				codePoint === '\u0131'
					? codePoint
					: codePoint.toUpperCase().toLowerCase()
			)
			.join( '' );
		if ( next === folded ) {
			return next;
		}
		folded = next;
	}
	return folded;
};

const valueMap = ( values ) => {
	if ( values instanceof Map ) {
		return new Map( values );
	}
	if ( ! values || typeof values !== 'object' || Array.isArray( values ) ) {
		return new Map();
	}
	return new Map( Object.entries( values ) );
};

const missing = ( error = 'formula_unknown_variable', key = null ) => ( {
	found: false,
	key,
	value: null,
	error,
} );

const descriptorIndexes = new WeakMap();

const descriptorIndex = ( descriptors ) => {
	const source = Array.isArray( descriptors ) ? descriptors : [];
	if ( descriptorIndexes.has( source ) ) {
		return descriptorIndexes.get( source );
	}

	const prepared = source
		.map( ( descriptor, index ) => ( {
			key:
				typeof descriptor?.key === 'string'
					? descriptor.key.trim()
					: '',
			label:
				typeof descriptor?.label === 'string' ? descriptor.label : '',
			index,
		} ) )
		.filter( ( descriptor ) => descriptor.key );
	const keys = new Map();
	const labels = new Map();

	prepared.forEach( ( descriptor ) => {
		const normalizedKey = foldFormulaIdentifier( descriptor.key );
		if ( normalizedKey && ! keys.has( normalizedKey ) ) {
			keys.set( normalizedKey, descriptor );
		}

		const normalizedLabel = foldFormulaIdentifier( descriptor.label );
		if ( normalizedLabel ) {
			const matches = labels.get( normalizedLabel ) || [];
			matches.push( descriptor );
			labels.set( normalizedLabel, matches );
		}
	} );

	const index = { keys, labels };
	descriptorIndexes.set( source, index );
	return index;
};

/**
 * Build a closed variable resolver from ordered field descriptors.
 *
 * @param {Array<{key: string, label?: string}>} descriptors Ordered fields.
 * @param {Object|Map}                           values      Values keyed by canonical field key.
 * @param {number}                               beforeIndex Exclusive document-order boundary.
 * @return {{resolve: ((...args: unknown[]) => unknown), canonicalizeDependencies: ((...args: unknown[]) => unknown)}} Resolver API.
 */
export const createFormulaVariables = (
	descriptors,
	values,
	beforeIndex = Infinity
) => {
	const storedValues = valueMap( values );
	const { keys, labels } = descriptorIndex( descriptors );

	const resultFor = ( descriptor ) => ( {
		found: true,
		key: descriptor.key,
		value: storedValues.has( descriptor.key )
			? storedValues.get( descriptor.key )
			: '',
		error: null,
	} );

	const outOfScope = ( descriptor ) =>
		missing(
			descriptor.index === beforeIndex
				? 'formula_self_reference'
				: 'formula_forward_reference',
			descriptor.key
		);

	const resolve = ( identifier ) => {
		const normalized = foldFormulaIdentifier( identifier );
		if ( ! normalized ) {
			return missing();
		}

		const keyMatch = keys.get( normalized );
		if ( keyMatch ) {
			return keyMatch.index < beforeIndex
				? resultFor( keyMatch )
				: outOfScope( keyMatch );
		}

		const allMatches = labels.get( normalized ) || [];
		const scopedMatches = allMatches.filter(
			( descriptor ) => descriptor.index < beforeIndex
		);
		if ( scopedMatches.length === 1 ) {
			return resultFor( scopedMatches[ 0 ] );
		}
		if ( scopedMatches.length > 1 ) {
			return missing();
		}

		if ( allMatches.length === 1 ) {
			return outOfScope( allMatches[ 0 ] );
		}
		return missing();
	};

	const canonicalizeDependencies = ( identifiers ) => {
		const canonicalKeys = [];
		const errors = [];
		const seen = new Set();
		( Array.isArray( identifiers ) ? identifiers : [] ).forEach(
			( identifier ) => {
				const resolved = resolve( identifier );
				if ( ! resolved.found ) {
					errors.push( {
						identifier,
						error: resolved.error,
					} );
					return;
				}
				if ( ! seen.has( resolved.key ) ) {
					seen.add( resolved.key );
					canonicalKeys.push( resolved.key );
				}
			}
		);
		return { keys: canonicalKeys, errors };
	};

	return { resolve, canonicalizeDependencies };
};
