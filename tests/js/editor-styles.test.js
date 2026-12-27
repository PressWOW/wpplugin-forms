const fs = require( 'fs' );
const path = require( 'path' );

const editorStyles = fs.readFileSync(
	path.resolve( __dirname, '../../src/js/editor/editor.css' ),
	'utf8'
);

const narrowStart = editorStyles.indexOf( '@media (max-width: 781px)' );
const narrowEnd = editorStyles.indexOf(
	'/*\n * WX-3 per-embed override editing UI.',
	narrowStart
);
const narrowStyles = editorStyles.slice( narrowStart, narrowEnd );

describe( 'Theme-first field editor styles', () => {
	test( 'uses a zero-specificity visual fallback for controls', () => {
		expect( editorStyles ).toMatch(
			/:where\(\.pwforms-field-editor \.pwforms-field__control\)\s*\{[^}]*font:\s*inherit;/s
		);
	} );

	test( 'does not enforce ordinary label presentation', () => {
		expect( editorStyles ).not.toMatch(
			/\.pwforms-field-editor \.pwforms-field__label\s*\{[^}]*(?:color|font-family|font-size|font-weight|line-height)\s*:/s
		);
	} );

	test( 'keeps checkbox and radio glyph fallbacks low-specificity', () => {
		expect( editorStyles ).toMatch(
			/:where\(\s*\.pwforms-field-editor \.pwforms-field__choice input\[type="checkbox"\],[^)]*\.pwforms-field-editor \.pwforms-field--single-checkbox input\[type="checkbox"\]\s*\)\s*\{[^}]*width:\s*var\(--pwforms-choice-control-size\);[^}]*height:\s*var\(--pwforms-choice-control-size\);/s
		);
	} );
} );

describe( 'Dropdown options modal editor styles', () => {
	test( 'keeps the one-line option table inside a local horizontal scroll region', () => {
		expect( editorStyles ).toMatch(
			/\.pwforms-dropdown-options-modal__table-scroll\s*\{[^}]*overflow-x:\s*auto;/s
		);
		expect( editorStyles ).toMatch(
			/\.pwforms-dropdown-options-modal__table-scroll :is\(input, button\)\s*\{[^}]*scroll-margin-inline:\s*8px;/s
		);
		expect( editorStyles ).toMatch(
			/\.pwforms-dropdown-options-modal__table table\s*\{[^}]*min-inline-size:\s*640px;[^}]*table-layout:\s*fixed;[^}]*width:\s*100%;/s
		);
	} );

	test( 'uses semantic table columns for the header and every row', () => {
		expect( editorStyles ).toMatch(
			/\.pwforms-dropdown-options-modal__default\s*\{[^}]*width:\s*88px;/s
		);
		expect( editorStyles ).toMatch(
			/\.pwforms-dropdown-options-modal__order\s*\{[^}]*width:\s*112px;/s
		);
		expect( editorStyles ).toMatch(
			/\.pwforms-dropdown-options-modal__remove\s*\{[^}]*width:\s*64px;/s
		);
		expect( editorStyles ).toMatch(
			/\.pwforms-dropdown-options-modal__header\s+th,\s*\.pwforms-dropdown-options-modal__row\s+td\s*\{[^}]*padding:\s*8px;/s
		);
	} );

	test( 'keeps reorder and removal actions on the same row', () => {
		expect( editorStyles ).toMatch(
			/\.pwforms-dropdown-options-modal__row\s+td\s*\{[^}]*vertical-align:\s*top;/s
		);
		expect( editorStyles ).toMatch(
			/\.pwforms-dropdown-options-modal__order-actions\s*\{[^}]*display:\s*flex;[^}]*flex-wrap:\s*nowrap;[^}]*gap:\s*8px;/s
		);
		expect( editorStyles ).toMatch(
			/\.pwforms-dropdown-options-modal__remove\s+\.components-button\s*\{[^}]*flex:\s*0 0 40px;[^}]*width:\s*40px;/s
		);
	} );

	test( 'aligns narrow modal content and footer to the Core header inset', () => {
		expect( narrowStyles ).toMatch(
			/\.pwforms-dropdown-options-modal__body\s*\{[^}]*padding-inline:\s*24px;[^}]*padding-inline-end:\s*32px;/s
		);
		expect( narrowStyles ).toMatch(
			/\.pwforms-dropdown-options-modal__footer\.components-card__footer\s*\{[^}]*padding-inline:\s*24px;/s
		);
	} );

	test( 'keeps scrolling on the body and the footer outside it', () => {
		expect( editorStyles ).toMatch(
			/\.pwforms-dropdown-options-modal__body\s*\{[^}]*align-content:\s*start;[^}]*overflow-y:\s*auto;/s
		);
		expect( editorStyles ).toMatch(
			/\.pwforms-dropdown-options-modal__footer\.components-card__footer\s*\{[^}]*flex:\s*0 0 auto;/s
		);
	} );

	test( 'keeps the dropdown layout stretched through the shared modal shell', () => {
		expect( editorStyles ).toMatch(
			/\.pwforms-settings-modal \.components-modal__content,\s*\.pwforms-dropdown-options-modal \.components-modal__content\s*\{[^}]*display:\s*flex;[^}]*height:\s*calc\(100vh - 112px\);/s
		);
		expect( editorStyles ).toMatch(
			/\.pwforms-settings-modal \.components-modal__children-container,\s*\.pwforms-dropdown-options-modal \.components-modal__children-container\s*\{[^}]*flex:\s*0 0 100%;[^}]*height:\s*100%;/s
		);
	} );

	test( 'does not restore the retired stacked card layout at narrow widths', () => {
		expect( editorStyles ).not.toMatch(
			/\.pwforms-dropdown-options-modal__card-header/
		);
		expect( editorStyles ).not.toMatch(
			/\.pwforms-dropdown-options-modal__card-actions/
		);
		expect( editorStyles ).not.toMatch(
			/\.pwforms-dropdown-options-modal__fields\s*\{/
		);
		expect( narrowStyles ).not.toMatch(
			/\.pwforms-dropdown-options-modal__row\s*\{[^}]*flex-direction:\s*column;/s
		);
		expect( narrowStyles ).not.toMatch(
			/\.pwforms-dropdown-options-modal__row\s*\{[^}]*grid-template-columns:\s*minmax\(0,\s*1fr\)/s
		);
	} );
} );

describe( 'Settings modal editor styles', () => {
	test( 'removes the complete core placeholder outline from empty embeds', () => {
		expect( editorStyles ).toMatch(
			/\.pwforms-embed-placeholder\.components-placeholder\s*\{[^}]*border:\s*0;[^}]*box-shadow:\s*none;[^}]*padding:\s*0;/s
		);
	} );

	test( 'uses the shared settings toggle rule for embed overrides', () => {
		expect( editorStyles ).not.toMatch(
			/\.pwforms-embed-overrides__open\.components-button\s*\{/
		);
	} );

	test( 'removes the native legend inset from every settings section', () => {
		expect( editorStyles ).toMatch(
			/\.pwforms-settings-modal \.preferences-modal__section-legend\s*\{\s*box-sizing:\s*border-box;\s*inline-size:\s*100%;\s*padding-inline:\s*0;\s*\}/s
		);
	} );
} );

describe( 'Validation rules editor styles', () => {
	test( 'owns desktop height and keeps the transactional footer outside the scroll body', () => {
		expect( editorStyles ).toMatch(
			/\.pwforms-validation-modal\s*\{[^}]*block-size:\s*min\(844px,\s*calc\(100dvh - 96px\)\);[^}]*max-block-size:\s*calc\(100dvh - 96px\);/s
		);
		expect( editorStyles ).toMatch(
			/\.pwforms-validation-modal \.components-modal__content\s*\{[^}]*align-self:\s*stretch;[^}]*block-size:\s*auto;[^}]*min-block-size:\s*0;[^}]*overflow:\s*hidden;/s
		);
		expect( editorStyles ).toMatch(
			/\.pwforms-validation-modal \.components-modal__children-container\s*\{[^}]*display:\s*flex;[^}]*flex-direction:\s*column;[^}]*min-block-size:\s*0;[^}]*overflow:\s*hidden;/s
		);
		expect( editorStyles ).toMatch(
			/\.pwforms-validation-modal__footer\.components-card__footer\s*\{[^}]*position:\s*sticky;[^}]*inset-block-end:\s*0;[^}]*flex:\s*0 0 auto;/s
		);

		for ( const viewportHeight of [ 720, 900, 1080 ] ) {
			const frameHeight = Math.min( 844, viewportHeight - 96 );
			const contentHeight = frameHeight - 72;
			expect( contentHeight ).toBeGreaterThan( 480 );
			expect( frameHeight ).toBeLessThan( viewportHeight );
		}
	} );

	test( 'keeps the modal transactional layout contained at narrow widths', () => {
		expect( editorStyles ).toMatch(
			/\.pwforms-validation-modal__body\s*\{[^}]*min-block-size:\s*0;[^}]*overflow-y:\s*auto;/s
		);
		expect( editorStyles ).toMatch(
			/@media \(max-width:\s*600px\)[\s\S]*\.pwforms-validation-modal\s*\{[^}]*inset-block-start:\s*56px;[^}]*inset-inline:\s*8px;[^}]*inline-size:\s*calc\(100vw - 16px\);[^}]*block-size:\s*calc\(100dvh - 64px\);/s
		);
	} );

	test( 'computes a 320px modal inside the viewport below the Core header', () => {
		const declaration = /@media \(max-width:\s*600px\)[\s\S]*?\.pwforms-validation-modal\s*\{([^}]*)\}/s.exec(
			editorStyles
		)?.[ 1 ];
		const pixels = ( property ) =>
			Number(
				new RegExp( `${ property }:\\s*(\\d+)px`, 'u' ).exec(
					declaration
				)?.[ 1 ]
			);
		const viewport = { width: 320, height: 568 };
		const inlineInset = pixels( 'inset-inline' );
		const blockStart = pixels( 'inset-block-start' );
		const inlineSize = viewport.width - 16;
		const blockSize = viewport.height - 64;

		expect( inlineInset + inlineSize + inlineInset ).toBe(
			viewport.width
		);
		expect( blockStart + blockSize ).toBeLessThanOrEqual(
			viewport.height
		);
		expect( blockStart ).toBe( 56 );
	} );

	test( 'uses logical spacing that mirrors in RTL at desktop and narrow widths', () => {
		expect( editorStyles ).toMatch(
			/\.pwforms-validation-rule__header\s*\{[^}]*padding-block:\s*12px;[^}]*padding-inline:\s*0 12px;/s
		);
		expect( editorStyles ).not.toMatch(
			/\[dir="rtl"\] \.pwforms-validation-rule__header/
		);
		expect( editorStyles ).toMatch(
			/\.pwforms-validation-rule__body\.components-card__body\s*\{[^}]*padding-block:\s*16px;[^}]*padding-inline:\s*52px 16px;/s
		);
		expect( editorStyles ).toMatch(
			/@media \(max-width:\s*600px\)[\s\S]*\.pwforms-validation-rule__body\.components-card__body\s*\{[^}]*padding-inline:\s*44px 12px;/s
		);
	} );

	test( 'keeps explicit contrast and motion fallbacks', () => {
		expect( editorStyles ).toContain( '@media (prefers-contrast: more)' );
		expect( editorStyles ).toContain(
			'@media (prefers-reduced-motion: reduce)'
		);
	} );
} );
