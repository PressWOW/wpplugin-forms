/**
 * Shared plain-text sanitization helpers for editor and frontend validation.
 *
 * @package
 */

const SURROGATE_RE =
	/[\ud800-\udbff](?![\udc00-\udfff])|(^|[^\ud800-\udbff])[\udc00-\udfff]/gu;
const CTRL_RE = /[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f-\u009f]/gu;
const COMMENT_RE = /<!--[\s\S]*?-->/g;
const SCRIPT_STYLE_CLOSE_RE = /<\/(?:script|style)>/i;
const SCRIPT_STYLE_RE =
	/<(script|style)\b(?:[^>"']|"[^"]*"|'[^']*')*>[\s\S]*?<\/\1>/gi;
const TAG_RE = /<(?:\/?[A-Za-z]|![A-Za-z]|\?)(?:[^>"']|"[^"]*"|'[^']*')*>/g;
const TRIM_RE = /^[ \t\n\r\0\v]+|[ \t\n\r\0\v]+$/gu;
const WS_RE = /[\r\n\t ]+/gu;
const PCT_RE = /%[a-f0-9]{2}/giu;

export const scrubInvalidUnicode = ( v ) =>
	v.replace( SURROGATE_RE, ( _, pre = '' ) => `${ pre }\uFFFD` );
export const phpTrim = ( v ) => v.replace( TRIM_RE, '' );

export const sanitizeValidationPlainText = ( value, keepNewlines = false ) => {
	if ( typeof value !== 'string' || ! value ) {
		return '';
	}
	let s = scrubInvalidUnicode( value );
	if ( s.includes( '<' ) ) {
		s = s.replace( COMMENT_RE, '' );
		if ( SCRIPT_STYLE_CLOSE_RE.test( s ) ) {
			s = s.replace( SCRIPT_STYLE_RE, '' );
		}
		s = s.replace( TAG_RE, '' ).replace( /</g, '&lt;' );
	}
	s = s.replace( CTRL_RE, '' );
	s = phpTrim( keepNewlines ? s : s.replace( WS_RE, ' ' ) );
	if ( s.includes( '%' ) ) {
		const before = s;
		let prev;
		do {
			prev = s;
			s = s.replace( PCT_RE, '' );
		} while ( s !== prev );
		if ( s !== before ) {
			s = phpTrim( s.replace( / +/gu, ' ' ) );
		}
	}
	return s;
};

export const limitValidationPlainText = ( value, maximum = 500 ) => {
	const text = sanitizeValidationPlainText( value );
	return text.length <= maximum
		? text
		: Array.from( text ).slice( 0, maximum ).join( '' );
};
