/**
 * Atomic form document reconciliation tests.
 *
 * @package
 */

const {
	mergeFormDocumentPatches,
	reconcileFormDocument,
} = require( '../../src/js/editor/field-keys/form-document-transaction' );

describe( 'form document transaction', () => {
	it( 'merges identity, reference, and page patches into one unique-by-block write', () => {
		expect(
			mergeFormDocumentPatches( [
				{ clientId: 'field', attributes: { fieldKey: 'source-2' } },
				{
					clientId: 'field',
					attributes: {
						defaultValue: '=%source-2%',
						validationRules: [ { id: 'new-rule' } ],
					},
				},
				{ clientId: 'page', attributes: { pageIndex: 1 } },
			] )
		).toEqual( {
			clientIds: [ 'field', 'page' ],
			attributes: {
				field: {
					fieldKey: 'source-2',
					defaultValue: '=%source-2%',
					validationRules: [ { id: 'new-rule' } ],
				},
				page: { pageIndex: 1 },
			},
		} );
	} );

	it( 'adds new-field inheritance to the same authored document transaction', () => {
		const previous = [
			{
				clientId: 'page',
				name: 'pwforms/page',
				attributes: { pageIndex: 0 },
				innerBlocks: [],
			},
		];
		const blocks = [
			{
				...previous[ 0 ],
				innerBlocks: [
					{
						clientId: 'email',
						name: 'pwforms/textfield',
						attributes: {
							fieldKey: 'email',
							inputType: 'email',
						},
						innerBlocks: [],
					},
				],
			},
		];

		expect(
			reconcileFormDocument( blocks, previous, undefined, {}, true )
		).toEqual( {
			clientIds: [ 'email' ],
			attributes: {
				email: { semanticPurpose: 'inherit' },
			},
		} );
	} );
} );
