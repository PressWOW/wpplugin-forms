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

const columnsLabelPositionOptions = [
	{ label: __( 'Inherit from form', 'presswow-forms' ), value: 'inherit' },
	...labelPositionOptions,
];

const classList = ( className = '' ) =>
	className.split( /\s+/ ).filter( Boolean );

export const getFormColumnsLabelPosition = ( attributes = {} ) => {
	const classes = classList( attributes.className || '' );
	if (
		attributes.pwformsRole !== 'form-columns' &&
		! classes.includes( 'pwforms-form-columns' )
	) {
		return null;
	}

	const classPosition = classes
		.find( ( className ) =>
			className.startsWith( 'pwforms-label-position-' )
		)
		?.replace( 'pwforms-label-position-', '' );
	const attributePosition = attributes.pwformsLabelPosition;

	// A non-inherited attribute is the current source of truth. Core supplies
	// the registered `inherit` default to older class-only blocks, so let their
	// authored class win over that default to preserve the legacy preview.
	if ( attributePosition && attributePosition !== 'inherit' ) {
		return normalizeLabelPosition( attributePosition, true );
	}
	if ( classPosition ) {
		return normalizeLabelPosition( classPosition, true );
	}
	return 'inherit';
};

const getFormColumnsClassName = (
	className = '',
	labelPosition = 'inherit'
) => {
	const clean = classList( className ).filter(
		( item ) =>
			item !== 'pwforms-form-columns' &&
			! item.startsWith( 'pwforms-label-position-' )
	);

	return [
		...clean,
		'pwforms-form-columns',
		`pwforms-label-position-${ normalizeLabelPosition(
			labelPosition,
			true
		) }`,
	].join( ' ' );
};
addFilter(
	'blocks.registerBlockType',
	'presswow-forms/form-columns-attributes',
	( settings, name ) => {
		if ( name !== 'core/columns' ) {
			return settings;
		}

		return {
			...settings,
			attributes: {
				...settings.attributes,
				pwformsRole: {
					type: 'string',
				},
				pwformsLabelPosition: {
					type: 'string',
					default: 'inherit',
				},
			},
		};
	}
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
		className: getFormColumnsClassName( '', 'inherit' ),
	},
	innerBlocks: [ [ 'core/column' ], [ 'core/column' ] ],
	isActive: ( blockAttributes ) =>
		!! getFormColumnsLabelPosition( blockAttributes ),
} );

const withFormColumnsControls = createHigherOrderComponent(
	( BlockEdit ) => ( props ) => {
		const labelPosition = getFormColumnsLabelPosition( props.attributes );

		if ( props.name !== 'core/columns' || ! labelPosition ) {
			return <BlockEdit { ...props } />;
		}

		return (
			<>
				<BlockEdit { ...props } />
				<InspectorControls group="styles">
					<PanelBody title={ __( 'Form styles', 'presswow-forms' ) }>
						<RadioControl
							label={ __( 'Label position', 'presswow-forms' ) }
							selected={ labelPosition }
							options={ columnsLabelPositionOptions }
							onChange={ ( pwformsLabelPosition ) =>
								props.setAttributes( {
									pwformsLabelPosition,
									className: getFormColumnsClassName(
										props.attributes?.className || '',
										pwformsLabelPosition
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
);

addFilter(
	'editor.BlockEdit',
	'presswow-forms/form-columns-controls',
	withFormColumnsControls
);
