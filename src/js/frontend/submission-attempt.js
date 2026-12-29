import { createUuid } from '../shared/uuid';

const attempts = new WeakMap();

const createAttemptUuid = () => {
	if (
		typeof globalThis.crypto?.randomUUID !== 'function' &&
		typeof globalThis.crypto?.getRandomValues !== 'function'
	) {
		throw new Error( 'Secure UUID generation is unavailable.' );
	}
	return createUuid();
};

export const attemptIdFor = ( form ) => {
	if ( ! attempts.has( form ) ) {
		attempts.set( form, createAttemptUuid() );
	}
	return attempts.get( form );
};

export const rotateAttemptId = ( form ) => {
	const next = createAttemptUuid();
	attempts.set( form, next );
	return next;
};
