/**
 * Reusable, value/onChange-bound form-setting controls (WX-3).
 *
 * The label-position and redirect-URL controls are factored here as generic
 * `value` + `onChange` components so ONE implementation drives BOTH callers:
 *
 *   - the form settings modal (FormSettingsModal.js), bound to POST META, and
 *   - the embed-block "Overrides" inspector (EmbedOverrides.js), bound to BLOCK
 *     ATTRIBUTES.
 *
 * The Actions list already has this shape (ActionsSection's value/onChange), so
 * the three overridable settings share their editor UI between form-level and
 * per-embed editing with no duplication.
 *
 * Built from core `@wordpress/components` / `@wordpress/block-editor` primitives
 * only and spaced by its wrapping layout (no ad-hoc margins).
 *
 * @package
 */

import { BaseControl, useBaseControlProps } from '@wordpress/components';
import { URLInput } from '@wordpress/block-editor';
import { __ } from '@wordpress/i18n';

import { labelPositionOptions, normalizeLabelPosition } from './label-position';
import {
	ToggleGroupControl,
	ToggleGroupControlOption,
} from '../compat/experimental-components';

/**
 * Label-position segmented control, bound to a generic value/onChange.
 *
 * @param {Object}                          props          Component props.
 * @param {string}                          props.value    Current label position.
 * @param {(...args: unknown[]) => unknown} props.onChange Writes the new position.
 */
export const LabelPositionControl = ( { value, onChange } ) => (
	<ToggleGroupControl
		label={ __( 'Label position', 'presswow-forms' ) }
		help={ __(
			'Where field labels appear relative to their control.',
			'presswow-forms'
		) }
		value={ normalizeLabelPosition( value || 'left' ) }
		isBlock
		onChange={ ( next ) => onChange( next ) }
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

/**
 * Redirect-URL field (URLInput with site-content suggestions), value/onChange.
 *
 * URLInput renders only the input, so it is wrapped in a BaseControl for the
 * label + help. An empty URL is valid — the frontend reloads the current page.
 *
 * @param {Object}                          props          Component props.
 * @param {string}                          props.value    Current redirect URL.
 * @param {(...args: unknown[]) => unknown} props.onChange Writes the new URL.
 */
export const RedirectUrlField = ( { value, onChange } ) => {
	const { baseControlProps, controlProps } = useBaseControlProps( {
		label: __( 'Redirect URL', 'presswow-forms' ),
		help: __(
			'Where to send visitors after a successful submission. Start typing to search your site, or paste any URL. Leave empty to reload the current page.',
			'presswow-forms'
		),
	} );

	return (
		<BaseControl { ...baseControlProps }>
			<URLInput
				{ ...controlProps }
				className="pwforms-settings__redirect-url"
				value={ value || '' }
				onChange={ ( url ) => onChange( url ) }
				disableSuggestions={ false }
			/>
		</BaseControl>
	);
};
