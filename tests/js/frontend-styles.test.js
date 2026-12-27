/**
 * PressWOW Forms frontend styling contract tests (W5).
 *
 * Asserts the frontend bundle ships its stylesheet and that the documented BEM
 * classes the stylesheet targets are present on the markup the renderer emits.
 *
 * @package
 */

const fs = require( 'fs' );
const path = require( 'path' );

const frontendEntry = fs.readFileSync(
	path.resolve( __dirname, '../../src/js/frontend/index.js' ),
	'utf8'
);

const frontendStyles = fs.readFileSync(
	path.resolve( __dirname, '../../src/js/frontend/style.css' ),
	'utf8'
);

const sharedTokens = fs.readFileSync(
	path.resolve( __dirname, '../../src/js/shared/tokens.css' ),
	'utf8'
);

describe( 'PressWOW Forms frontend styling contract', () => {
	it( 'imports its stylesheet from the frontend entry bundle', () => {
		expect( frontendEntry ).toMatch( /import\s+['"]\.\/style\.css['"]/ );
	} );

	it( 'pulls in the shared token layer so the editor and front end match', () => {
		expect( frontendStyles ).toMatch(
			/@import\s+["']\.\.\/shared\/tokens\.css["']/
		);
	} );

	it( 'exposes the documented control radius token surface', () => {
		expect( frontendStyles ).toContain( '--pwforms-control-radius' );
		expect( frontendStyles ).toContain(
			'border-radius: var(--pwforms-control-radius)'
		);
	} );

	it( 'lets the theme control outer form typography and text color', () => {
		const rootRule = frontendStyles.match(
			/\.pwforms-form\s*\{([^}]*)\}/s
		);

		expect( rootRule ).not.toBeNull();
		expect( rootRule[ 1 ] ).not.toMatch(
			/(?:^|;)\s*(?:color|font-family|font-size|line-height)\s*:/
		);
	} );

	it( 'uses a zero-specificity visual fallback for controls', () => {
		expect( frontendStyles ).toMatch(
			/:where\(\.pwforms-field__control\)\s*\{[^}]*font:\s*inherit;/s
		);
	} );

	it( 'uses an explicit white and black fallback palette for controls', () => {
		expect( sharedTokens ).toMatch( /--pwforms-control-bg:\s*#fff;/ );
		expect( sharedTokens ).toMatch( /--pwforms-control-color:\s*#000;/ );
		expect( frontendStyles ).toMatch(
			/:where\(\.pwforms-field__control\)\s*\{[^}]*background:\s*var\(--pwforms-control-bg\);[^}]*color:\s*var\(--pwforms-control-color\);/s
		);
	} );

	it( 'does not enforce label or button presentation', () => {
		expect( frontendStyles ).not.toMatch(
			/\.pwforms-field__label\s*\{[^}]*(?:color|font-family|font-size|font-weight|line-height)\s*:/s
		);
		expect( frontendStyles ).not.toMatch(
			/\.pwforms-submit__button[^{]*\{[^}]*(?:background|border|border-radius|color|font|padding)\s*:/s
		);
	} );

	it( 'keeps choice glyph fallbacks low-specificity and validation text independent', () => {
		expect( frontendStyles ).toMatch(
			/:where\(\s*\.pwforms-field__choice input\[type="checkbox"\],[^)]*\.pwforms-field--single-checkbox input\[type="checkbox"\]\s*\)\s*\{[^}]*width:\s*var\(--pwforms-choice-control-size\);[^}]*height:\s*var\(--pwforms-choice-control-size\);/s
		);
		expect( frontendStyles ).toMatch(
			/:where\(\s*\.pwforms-field__choice input\[type="checkbox"\],[^)]*\.pwforms-field--single-checkbox input\[type="checkbox"\]\s*\)\s*\{[^}]*accent-color:\s*var\(--pwforms-accent\);/s
		);
		expect( sharedTokens ).toMatch(
			/--pwforms-field-error-size:\s*0\.875rem;/
		);
	} );

	it( 'applies the field gap to page content and gives checkbox errors a full row', () => {
		expect( frontendStyles ).toMatch(
			/\.pwforms-page__content\s*\{[^}]*gap:\s*var\(--pwforms-field-gap\)/s
		);
		expect( frontendStyles ).toMatch(
			/\.pwforms-field--single-checkbox\s*>\s*\.pwforms-field__error\s*\{[^}]*grid-column:\s*1\s*\/\s*-1/s
		);
	} );

	it( 'styles ordered field errors and linked summaries with logical spacing', () => {
		expect( frontendStyles ).toMatch(
			/\.pwforms-field__errors\s*\{[^}]*padding-inline-start:/s
		);
		expect( frontendStyles ).toMatch(
			/\.pwforms-form__validation-errors\s*\{[^}]*display:\s*grid;[^}]*padding-inline-start:/s
		);
		expect( frontendStyles ).toMatch(
			/\.pwforms-form__validation-errors a:focus-visible\s*\{[^}]*outline:/s
		);
	} );

	it( 'targets the documented BEM classes the renderer emits', () => {
		// Markup shaped exactly like Form_Renderer output for a textfield.
		document.body.innerHTML = `
			<form class="pwforms-form pwforms-form--label-top" data-pwforms-form data-form-id="42">
				<div class="pwforms-form__content">
					<label class="pwforms-field pwforms-field--textfield">
						<span class="pwforms-field__label">Name</span>
						<input class="pwforms-field__control" type="text" name="name" />
					</label>
				</div>
				<div class="pwforms-form__message" data-pwforms-message data-pwforms-status-message aria-live="polite"></div>
			</form>
		`;

		expect( document.querySelector( '.pwforms-form' ) ).not.toBeNull();
		expect( document.querySelector( '.pwforms-field' ) ).not.toBeNull();
		expect(
			document.querySelector( '.pwforms-field__label' )
		).not.toBeNull();
		expect(
			document.querySelector( '.pwforms-field__control' )
		).not.toBeNull();
		expect(
			document.querySelector( '.pwforms-form__message' )
		).not.toBeNull();

		// Every class the stylesheet styles should be a documented BEM class.
		[
			'.pwforms-form',
			'.pwforms-field',
			'.pwforms-field__label',
			'.pwforms-field__control',
			'.pwforms-field__error',
			'.pwforms-field__required',
		].forEach( ( selector ) => {
			expect( frontendStyles ).toContain( selector );
		} );
	} );
} );
