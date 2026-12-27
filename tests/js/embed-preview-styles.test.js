const fs = require( 'fs' );
const path = require( 'path' );

const editorStyles = fs.readFileSync(
	path.resolve( __dirname, '../../src/js/editor/editor.css' ),
	'utf8'
);

const frontendStyles = fs.readFileSync(
	path.resolve( __dirname, '../../src/js/frontend/style.css' ),
	'utf8'
);

describe( 'Form embed preview styles', () => {
	test( 'leaves the selected wrapper unpadded without authored dimensions', () => {
		expect( editorStyles ).toMatch(
			/\.pwforms-embed-selected\s*\{[^}]*border:\s*0;[^}]*padding:\s*0;/s
		);
	} );

	test( 'removes the frontend form margin inside the editor preview', () => {
		expect( editorStyles ).toMatch(
			/\.pwforms-embed-preview\s+\.pwforms-form\s*\{[^}]*margin:\s*0;/s
		);
	} );

	test( 'does not add a preview-only box around the rendered page', () => {
		expect( frontendStyles ).not.toMatch(
			/\.pwforms-form--preview-page\s+\.pwforms-page\s*\{[^}]*(?:border|margin|padding)(?:-[\w-]+)?\s*:/s
		);
	} );
} );
