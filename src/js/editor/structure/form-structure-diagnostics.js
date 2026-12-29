import { __ } from '@wordpress/i18n';
import { isFieldBlock } from '../settings/field-key';
import { walkBlocks } from '../utils';

const isFormControlBlock = ( name ) =>
	isFieldBlock( name ) ||
	name === 'pwforms/buttons' ||
	name === 'pwforms/button';

export const collectFormStructureDiagnostics = ( blocks ) => {
	const roots = Array.isArray( blocks ) ? blocks : [];
	const hasRootPages = roots.some(
		( block ) => block?.name === 'pwforms/page'
	);
	const diagnostics = [];

	const reportNestedPage = ( block ) => {
		if ( block.name === 'pwforms/page' ) {
			diagnostics.push( {
				clientId: String( block.clientId || '' ),
				code: 'nested_page',
				message: __(
					'Form Pages must be top-level blocks. Move this Form Page out of its parent before saving.',
					'presswow-forms'
				),
			} );
		}
	};

	for ( const root of roots ) {
		if ( ! root ) {
			continue;
		}
		if ( root.name === 'pwforms/page' ) {
			walkBlocks( root.innerBlocks, reportNestedPage );
			continue;
		}
		walkBlocks( [ root ], ( block ) => {
			reportNestedPage( block );
			if ( hasRootPages && isFormControlBlock( block.name ) ) {
				diagnostics.push( {
					clientId: String( block.clientId || '' ),
					code: 'control_outside_page',
					message: __(
						'Every form control must be inside a top-level Form Page when the form uses pages.',
						'presswow-forms'
					),
				} );
			}
		} );
	}

	return diagnostics;
};
