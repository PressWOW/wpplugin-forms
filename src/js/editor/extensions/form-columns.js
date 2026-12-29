import { registerBlockVariation } from '@wordpress/blocks';
import { InspectorControls } from '@wordpress/block-editor';
import { PanelBody, RadioControl } from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';
import {
	labelPositionOptions,
	normalizeLabelPosition,
} from '../settings/label-position';

const FORM_COLUMNS_CLASS = 'pwforms-form-columns';
const columnsLabelPositionOptions = [
	{ label: __( 'Inherit from form', 'presswow-forms' ), value: 'inherit' },
	...labelPositionOptions,
];

const splitClasses = ( className = '' ) =>
	className.split( /\s+/ ).filter( Boolean );

export const getFormColumnsLabelPosition = ( attributes = {} ) =>
	attributes.pwformsRole === 'form-columns' ||
	splitClasses( attributes.className ).includes( FORM_COLUMNS_CLASS )
		? normalizeLabelPosition(
				attributes.pwformsLabelPosition || 'inherit',
				true
			)
		: null;

const ensureFormColumnsClass = ( className = '' ) =>
	[
		...splitClasses( className ).filter(
			( item ) => item !== FORM_COLUMNS_CLASS
		),
		FORM_COLUMNS_CLASS,
	].join( ' ' );

addFilter(
	'blocks.registerBlockType',
	'presswow-forms/form-columns-attributes',
	( settings, name ) =>
		name === 'core/columns'
			? {
					...settings,
					attributes: {
						...settings.attributes,
						pwformsRole: { type: 'string' },
						pwformsLabelPosition: {
							type: 'string',
							default: 'inherit',
						},
					},
				}
			: settings
);

registerBlockVariation( 'core/columns', {
	name: 'pwforms/form-columns',
	title: __( 'Form Columns', 'presswow-forms' ),
	description: __(
		'Columns with a PressWOW Forms label-position override.',
		'presswow-forms'
	),
	icon: 'columns',
	scope: [ 'inserter', 'transform' ],
	attributes: {
		pwformsRole: 'form-columns',
		pwformsLabelPosition: 'inherit',
		className: FORM_COLUMNS_CLASS,
	},
	innerBlocks: [ [ 'core/column' ], [ 'core/column' ] ],
	isActive: ( blockAttributes ) =>
		Boolean( getFormColumnsLabelPosition( blockAttributes ) ),
} );

addFilter(
	'editor.BlockEdit',
	'presswow-forms/form-columns-controls',
	createHigherOrderComponent(
		( BlockEdit ) => ( props ) => {
			const labelPosition = getFormColumnsLabelPosition(
				props.attributes
			);
			if ( props.name !== 'core/columns' || ! labelPosition ) {
				return <BlockEdit { ...props } />;
			}

			return (
				<>
					<BlockEdit { ...props } />
					<InspectorControls group="styles">
						<PanelBody
							title={ __( 'Form styles', 'presswow-forms' ) }
						>
							<RadioControl
								label={ __(
									'Label position',
									'presswow-forms'
								) }
								selected={ labelPosition }
								options={ columnsLabelPositionOptions }
								onChange={ ( pwformsLabelPosition ) =>
									props.setAttributes( {
										pwformsLabelPosition,
										className: ensureFormColumnsClass(
											props.attributes?.className
										),
									} )
								}
							/>
						</PanelBody>
					</InspectorControls>
				</>
			);
		},
		'withFormColumnsControls'
	)
);
