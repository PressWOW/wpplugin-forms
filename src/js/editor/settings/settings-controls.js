/**
 * Reusable value/onChange-bound form-setting controls.
 *
 * @package
 */

import { BaseControl, useBaseControlProps } from '@wordpress/components';
import { URLInput } from '@wordpress/block-editor';
import { __ } from '@wordpress/i18n';

import {
	ToggleGroupControl,
	ToggleGroupControlOption,
} from '../compat/experimental-components';
import { labelPositionOptions, normalizeLabelPosition } from './label-position';

export const LabelPositionControl = ( { value, onChange } ) => (
	<ToggleGroupControl
		label={ __( 'Label position', 'presswow-forms' ) }
		help={ __(
			'Where field labels appear relative to their control.',
			'presswow-forms'
		) }
		value={ normalizeLabelPosition( value || 'left' ) }
		isBlock
		onChange={ onChange }
	>
		{ labelPositionOptions.map( ( option ) => (
			<ToggleGroupControlOption
				key={ option.value }
				value={ option.value }
				label={ option.label }
			/>
		) ) }
	</ToggleGroupControl>
);

export const RedirectUrlField = ( { value, onChange } ) => {
	const { baseControlProps, controlProps } = useBaseControlProps( {
		label: __( 'Redirect URL', 'presswow-forms' ),
		help: __(
			'Where to send visitors after a successful submission. Start typing to search your site, or paste any URL. Leave empty to stay on the current page and show an inline confirmation message.',
			'presswow-forms'
		),
	} );

	return (
		<BaseControl { ...baseControlProps }>
			<URLInput
				{ ...controlProps }
				className="pwforms-settings__redirect-url"
				value={ value || '' }
				onChange={ onChange }
				disableSuggestions={ false }
			/>
		</BaseControl>
	);
};
