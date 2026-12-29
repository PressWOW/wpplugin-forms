/**
 * Shared pure utilities for the PressWOW Forms editor.
 *
 * @package
 */

export const CONTROL_CHARACTER_PATTERN =
	/[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f-\u009f]/u;

export const UNPAIRED_SURROGATE_PATTERN =
	/[\ud800-\udbff](?![\udc00-\udfff])|(^|[^\ud800-\udbff])[\udc00-\udfff]/u;

export const hasInvalidControlChars = ( value ) =>
	typeof value !== 'string' ||
	CONTROL_CHARACTER_PATTERN.test( value ) ||
	UNPAIRED_SURROGATE_PATTERN.test( value );

export const isObject = ( value ) =>
	value !== null && typeof value === 'object' && ! Array.isArray( value );

export const deepCopy = ( value ) => {
	if ( typeof globalThis.structuredClone === 'function' ) {
		return globalThis.structuredClone( value );
	}
	if ( Array.isArray( value ) ) {
		return value.map( deepCopy );
	}
	if ( isObject( value ) ) {
		return Object.fromEntries(
			Object.entries( value ).map( ( [ key, item ] ) => [
				key,
				deepCopy( item ),
			] )
		);
	}
	return value;
};

export const areValuesEqual = ( first, second ) => {
	if ( first === second ) {
		return true;
	}
	if ( Array.isArray( first ) && Array.isArray( second ) ) {
		return (
			first.length === second.length &&
			first.every( ( item, index ) =>
				areValuesEqual( item, second[ index ] )
			)
		);
	}
	if ( isObject( first ) && isObject( second ) ) {
		const firstKeys = Object.keys( first );
		const secondKeys = Object.keys( second );
		return (
			firstKeys.length === secondKeys.length &&
			firstKeys.every(
				( key ) =>
					Object.prototype.hasOwnProperty.call( second, key ) &&
					areValuesEqual( first[ key ], second[ key ] )
			)
		);
	}
	return false;
};

export const walkBlocks = ( blocks, visitor ) => {
	if ( ! Array.isArray( blocks ) ) {
		return;
	}
	for ( const block of blocks ) {
		if ( ! block ) {
			continue;
		}
		if ( visitor( block ) === false ) {
			continue;
		}
		if ( block.innerBlocks?.length ) {
			walkBlocks( block.innerBlocks, visitor );
		}
	}
};

export const nextAnimationFrame = ( callback ) => {
	if ( 'function' === typeof globalThis.requestAnimationFrame ) {
		globalThis.requestAnimationFrame( callback );
		return;
	}
	setTimeout( callback, 0 );
};

export const moveItem = ( items, from, to ) => {
	if (
		! Array.isArray( items ) ||
		! Number.isInteger( from ) ||
		! Number.isInteger( to ) ||
		from < 0 ||
		to < 0 ||
		from >= items.length ||
		to >= items.length ||
		from === to
	) {
		return items;
	}

	const next = [ ...items ];
	const [ moved ] = next.splice( from, 1 );
	next.splice( to, 0, moved );
	return next;
};

export const createInFlightRequester = ( fetcher ) => {
	const inFlight = new Map();

	return ( resourceKey, ...args ) => {
		const current = inFlight.get( resourceKey );
		if ( current ) {
			return current;
		}

		let request;
		try {
			request = Promise.resolve( fetcher( ...args ) );
		} catch ( error ) {
			request = Promise.reject( error );
		}

		inFlight.set( resourceKey, request );
		const remove = () => {
			if ( inFlight.get( resourceKey ) === request ) {
				inFlight.delete( resourceKey );
			}
		};
		request.then( remove, remove );

		return request;
	};
};
