/**
 * Per-rendered-form submission attempt identity.
 *
 * @package
 */

import { createUuid } from '../shared/uuid';

const attempts = new WeakMap();

const createAttemptUuid = () => {
	const cryptoApi = globalThis.crypto;
	if (
		typeof cryptoApi?.randomUUID !== 'function' &&
		typeof cryptoApi?.getRandomValues !== 'function'
	) {
		throw new Error( 'Secure UUID generation is unavailable.' );
	}
	return createUuid();
};

/**
 * Return the stable UUID v4 for one rendered form instance.
 *
 * @param {HTMLFormElement} form Form instance.
 * @return {string} UUID v4.
 */
export const attemptIdFor = ( form ) => {
	if ( ! attempts.has( form ) ) {
		attempts.set( form, createAttemptUuid() );
	}
	return attempts.get( form );
};

/**
 * Start a fresh attempt after a terminal result or confirmed reset.
 *
 * @param {HTMLFormElement} form Form instance.
 * @return {string} UUID v4.
 */
export const rotateAttemptId = ( form ) => {
	const next = createAttemptUuid();
	attempts.set( form, next );
	return next;
};
