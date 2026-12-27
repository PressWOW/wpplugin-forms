/**
 * PressWOW Forms block.json metadata contract tests (W6).
 *
 * The JS entry registers edit/save while block.json owns containment, supports,
 * example previews, and the style/editorStyle handles. This asserts that JSON
 * contract from JS-land so a regression in either layer is caught by Jest.
 *
 * @package
 */

const fs = require( 'fs' );
const path = require( 'path' );

const blocksDir = path.resolve( __dirname, '../../blocks' );

const readBlock = ( slug ) =>
	JSON.parse(
		fs.readFileSync( path.join( blocksDir, slug, 'block.json' ), 'utf8' )
	);

const FIELD_BLOCKS = [
	'textfield',
	'textarea',
	'single-checkbox',
	'multiple-checkboxes',
	'radio-buttons',
	'dropdown',
];

describe( 'PressWOW Forms block metadata contract', () => {
	// Containment now rests on the block model: field blocks (and the buttons
	// group) declare `ancestor: ["pwforms/page"]`, so they may only be inserted
	// inside a page subtree — regardless of how the editor was reached. This
	// fixes the in-place "Edit form" switch bug at the block level; the server
	// `allowed_block_types_all` filter is reduced to inserter hygiene.
	it.each( [ ...FIELD_BLOCKS, 'buttons' ] )(
		'%s declares ancestor pwforms/page',
		( slug ) => {
			expect( readBlock( slug ).ancestor ).toEqual( [ 'pwforms/page' ] );
		}
	);

	// The legacy submit-button is an inserter:false back-compat block that never
	// gained ancestor scoping.
	it( 'submit-button declares no ancestor', () => {
		expect( readBlock( 'submit-button' ).ancestor ).toBeUndefined();
	} );

	it( 'page declares its allowedBlocks and providesContext, no ancestor', () => {
		const page = readBlock( 'page' );
		expect( page.ancestor ).toBeUndefined();
		expect( page.providesContext ).toEqual( {
			'pwforms/pageIndex': 'pageIndex',
		} );
		expect( page.allowedBlocks ).toEqual(
			expect.arrayContaining( [
				'pwforms/textfield',
				'pwforms/buttons',
				'core/group',
			] )
		);
	} );

	it( 'button keeps the buttons parent and declares no ancestor', () => {
		const button = readBlock( 'button' );
		expect( button.parent ).toContain( 'pwforms/buttons' );
		expect( button.ancestor ).toBeUndefined();
	} );

	it.each( FIELD_BLOCKS )(
		'%s exposes conservative spacing/typography supports and reusable:false',
		( slug ) => {
			const { supports } = readBlock( slug );
			expect( supports.spacing.margin ).toEqual( [ 'top', 'bottom' ] );
			expect( supports.typography.fontSize ).toBe( true );
			expect( supports.reusable ).toBe( false );
		}
	);

	it.each( [
		...FIELD_BLOCKS,
		'form',
		'buttons',
		'button',
		'submit-button',
	] )( '%s ships an example preview with a viewportWidth', ( slug ) => {
		const { example } = readBlock( slug );
		expect( example ).toBeDefined();
		expect( example.viewportWidth ).toBeGreaterThan( 0 );
	} );

	it.each( [
		...FIELD_BLOCKS,
		'form',
		'buttons',
		'button',
		'submit-button',
	] )( '%s declares the pwforms-editor editorStyle handle', ( slug ) => {
		// editorStyle is a string for most blocks; the form embed widens it
		// to an array so the frontend stylesheet also reaches the canvas for
		// the SSR readonly preview. Either way, pwforms-editor is present.
		const { editorStyle } = readBlock( slug );
		const handles = Array.isArray( editorStyle )
			? editorStyle
			: [ editorStyle ];
		expect( handles ).toContain( 'pwforms-editor' );
	} );

	it( 'buttons block adds horizontal/vertical blockGap support', () => {
		expect( readBlock( 'buttons' ).supports.spacing.blockGap ).toEqual( [
			'horizontal',
			'vertical',
		] );
	} );

	it( 'button mirrors core/button border, color and padding selectively', () => {
		const { supports } = readBlock( 'button' );
		expect( supports.reusable ).toBe( false );
		expect( supports.color.__experimentalSkipSerialization ).toBe( true );
		expect( supports.spacing.padding ).toEqual( [
			'horizontal',
			'vertical',
		] );
		expect( supports.__experimentalBorder.radius ).toBe( true );
	} );

	it( 'submit-button drops the unused align attribute', () => {
		const block = readBlock( 'submit-button' );
		expect( block.attributes.label ).toBeDefined();
		expect( block.attributes.align ).toBeUndefined();
		expect( block.supports.inserter ).toBe( false );
	} );

	it( 'form constrains align to wide/full and wires both style handles', () => {
		const form = readBlock( 'form' );
		expect( form.supports.align ).toEqual( [ 'wide', 'full' ] );
		expect( form.style ).toBe( 'pwforms-frontend' );
		// The embed loads BOTH editor chrome and frontend styles into the canvas
		// so the SSR readonly preview matches the front end.
		expect( form.editorStyle ).toEqual( [
			'pwforms-editor',
			'pwforms-frontend',
		] );
	} );

	it( 'form embed overrides are disabled by default', () => {
		const { attributes } = readBlock( 'form' );

		expect( attributes.overrideLabelPosition.default ).toBe( false );
		expect( attributes.overrideActions.default ).toBe( false );
		expect( attributes.overrideRedirect.default ).toBe( false );
	} );

	it.each( [ 'radio-buttons', 'dropdown' ] )(
		'%s persists explicit option/custom default mode',
		( slug ) => {
			const { attributes } = readBlock( slug );
			expect( attributes.defaultMode ).toEqual( {
				type: 'string',
				default: 'option',
			} );
		}
	);

	it.each( [ ...FIELD_BLOCKS, 'page' ] )(
		'%s persists an empty visibility condition by default',
		( slug ) => {
			expect( readBlock( slug ).attributes.visibilityCondition ).toEqual(
				{
					type: 'string',
					default: '',
				}
			);
		}
	);

	it.each( FIELD_BLOCKS )(
		'%s stores semantic validation rules',
		( slug ) => {
			expect( readBlock( slug ).attributes.validationRules ).toEqual( {
				type: 'array',
				default: [],
			} );
		}
	);

	it.each( FIELD_BLOCKS )(
		'%s has no obsolete fixed-validation attributes',
		( slug ) => {
			const { attributes } = readBlock( slug );

			[
				'required',
				'minLength',
				'maxLength',
				'minimumValue',
				'maximumValue',
			].forEach( ( attribute ) => {
				expect( attributes[ attribute ] ).toBeUndefined();
			} );
		}
	);

	it( 'textfield limits Password autocomplete to the approved values', () => {
		expect( readBlock( 'textfield' ).attributes.autocomplete ).toEqual( {
			type: 'string',
			enum: [ 'current-password', 'new-password', 'off' ],
			default: 'off',
		} );
	} );

	it( 'text fields persist only allow-listed semantic purposes', () => {
		expect( readBlock( 'textfield' ).attributes.semanticPurpose ).toEqual( {
			type: 'string',
			enum: [
				'',
				'inherit',
				'none',
				'name',
				'email',
				'organization',
				'tel',
				'url',
				'message',
			],
			default: '',
		} );
		expect( readBlock( 'textarea' ).attributes.semanticPurpose ).toEqual( {
			type: 'string',
			enum: [ '', 'inherit', 'none', 'message' ],
			default: '',
		} );
	} );

	it( 'textfield caps authored fractional precision at fifteen digits', () => {
		expect( readBlock( 'textfield' ).attributes.decimalPlaces ).toEqual( {
			type: 'number',
			default: 2,
			minimum: 0,
			maximum: 15,
		} );
	} );

	it.each( [ 'button', 'buttons', 'submit-button', 'form' ] )(
		'%s does not expose conditional visibility',
		( slug ) => {
			expect(
				readBlock( slug ).attributes?.visibilityCondition
			).toBeUndefined();
		}
	);

	it.each( [
		[ 'textfield', [ 'label', 'placeholder' ] ],
		[ 'textarea', [ 'label', 'placeholder' ] ],
		[ 'single-checkbox', [ 'label' ] ],
		[ 'multiple-checkboxes', [ 'label' ] ],
		[ 'radio-buttons', [ 'label' ] ],
		[ 'dropdown', [ 'label', 'placeholder' ] ],
		[ 'button', [ 'text' ] ],
		[ 'submit-button', [ 'label' ] ],
	] )(
		'%s marks visitor-facing scalar attributes as content',
		( slug, attributes ) => {
			const block = readBlock( slug );

			attributes.forEach( ( attribute ) => {
				expect( block.attributes[ attribute ].role ).toBe( 'content' );
			} );
		}
	);
} );
