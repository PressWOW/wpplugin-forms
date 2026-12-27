import { __ } from '@wordpress/i18n';

const FORM_CONTROLS = new Set( [
	'pwforms/textfield',
	'pwforms/textarea',
	'pwforms/single-checkbox',
	'pwforms/multiple-checkboxes',
	'pwforms/radio-buttons',
	'pwforms/dropdown',
	'pwforms/buttons',
	'pwforms/button',
	'pwforms/submit-button',
] );

/**
 * Diagnose structures the root-page route model cannot represent.
 *
 * Flat legacy documents remain valid. Once a root Form Page exists, every
 * Forms control belongs to one root page and no second page may be nested.
 *
 * @param {Array<Object>} blocks Gutenberg block forest.
 * @return {Array<Object>} Diagnostics in document order.
 */
export const collectFormStructureDiagnostics = ( blocks ) => {
	const roots = Array.isArray( blocks ) ? blocks : [];
	const hasRootPages = roots.some(
		( block ) => 'pwforms/page' === block?.name
	);
	const diagnostics = [];

	const visit = ( block, insidePage, isRoot ) => {
		if ( 'pwforms/page' === block?.name && ! isRoot ) {
			diagnostics.push( {
				clientId: String( block.clientId || '' ),
				code: 'nested_page',
				message: __(
					'Form Pages must be top-level blocks. Move this Form Page out of its parent before saving.',
					'presswow-forms'
				),
			} );
		}

		if (
			hasRootPages &&
			! insidePage &&
			FORM_CONTROLS.has( block?.name )
		) {
			diagnostics.push( {
				clientId: String( block.clientId || '' ),
				code: 'control_outside_page',
				message: __(
					'Every form control must be inside a top-level Form Page when the form uses pages.',
					'presswow-forms'
				),
			} );
		}

		( block?.innerBlocks || [] ).forEach( ( child ) =>
			visit( child, insidePage, false )
		);
	};

	roots.forEach( ( block ) =>
		visit( block, 'pwforms/page' === block?.name, true )
	);
	return diagnostics;
};
