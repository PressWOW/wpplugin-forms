<?php
/**
 * Shared field markup primitives.
 *
 * @package PressWOW\Forms\Blocks
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Blocks;

use PressWOW\Forms\Domain\Field_Semantic_Purpose;
use PressWOW\Forms\Services\Structured_Text_Value;

/**
 * Builds field markup shared by full forms and standalone block previews.
 *
 * @internal
 */
final class Field_Markup {

	/**
	 * Build a fallback accessible name when an authored field label is blank.
	 *
	 * @param string $label Authored field label.
	 * @param string $key   Resolved field key.
	 * @return string Escaped HTML attribute, or an empty string for labelled fields.
	 */
	public static function accessible_label_attr( string $label, string $key ): string {
		if ( '' !== trim( wp_strip_all_tags( $label ) ) ) {
			return '';
		}

		$name = preg_replace( '/[-_]+/u', ' ', $key );
		$name = is_string( $name ) ? preg_replace( '/\s+/u', ' ', $name ) : '';
		$name = is_string( $name ) ? trim( $name ) : '';
		$name = '' !== $name ? $name : __( 'Field', 'presswow-forms' );

		return 'aria-label="' . esc_attr( $name ) . '"';
	}

	/**
	 * Normalize a textfield input type to a rendered HTML input type.
	 *
	 * @param string $input_type Raw input type.
	 * @return string
	 */
	public static function html_input_type( string $input_type ): string {
		$map = array(
			'text'     => 'text',
			'email'    => 'text',
			'tel'      => 'tel',
			'url'      => 'text',
			'number'   => 'text',
			'password' => 'password',
			'date'     => 'text',
			'time'     => 'text',
			'decimal'  => 'text',
			'currency' => 'text',
		);

		return $map[ $input_type ] ?? 'text';
	}

	/**
	 * Resolve the `inputmode` attribute for a textfield input type.
	 *
	 * @param string               $input_type Raw input type.
	 * @param array<string, mixed> $field      Field schema.
	 * @return string Pre-escaped attribute string, empty when not needed.
	 */
	public static function input_mode_attr( string $input_type, array $field = array() ): string {
		$map = array(
			'email'    => 'inputmode="email"',
			'url'      => 'inputmode="url"',
			'number'   => 'inputmode="numeric"',
			'date'     => 'inputmode="numeric"',
			'decimal'  => 'inputmode="decimal"',
			'currency' => 'inputmode="decimal"',
		);
		if ( 'time' === $input_type && 'HH:MM AM/PM' !== ( $field['formatPattern'] ?? '' ) ) {
			return 'inputmode="numeric"';
		}

		return $map[ $input_type ] ?? '';
	}

	/**
	 * Resolve the autocomplete hint for contact text fields.
	 *
	 * @param string               $input_type Raw input type.
	 * @param array<string, mixed> $field      Field schema.
	 * @return string Pre-escaped attribute string, empty when not needed.
	 */
	public static function autocomplete_attr( string $input_type, array $field = array() ): string {
		if ( 'password' === $input_type ) {
			$value = (string) ( $field['autocomplete'] ?? 'off' );
			$value = in_array( $value, array( 'current-password', 'new-password', 'off' ), true ) ? $value : 'off';
			return 'autocomplete="' . esc_attr( $value ) . '"';
		}
		$block_type = 'textarea' === ( $field['type'] ?? '' ) ? 'textarea' : 'textfield';
		$purpose    = Field_Semantic_Purpose::effective( (string) ( $field['semanticPurpose'] ?? '' ), $block_type, $input_type );
		$token      = Field_Semantic_Purpose::autocomplete( $purpose );

		return '' === $token ? '' : 'autocomplete="' . esc_attr( $token ) . '"';
	}

	/**
	 * Build escaped structured-field data attributes.
	 *
	 * @param array<string, mixed> $field Field schema.
	 * @return string
	 */
	public static function structured_data_attrs( array $field ): string {
		$input_type = (string) ( $field['inputType'] ?? '' );
		if ( 'number' === $input_type ) {
			return 'data-pwforms-type="number"';
		}
		if ( ! Structured_Text_Value::supports_display( $input_type ) ) {
			return '';
		}

		$values = array(
			'type'               => $input_type,
			'format-pattern'     => (string) ( $field['formatPattern'] ?? '' ),
			'mask'               => Structured_Text_Value::mask( $field ),
			'decimal-places'     => (string) ( $field['decimalPlaces'] ?? 2 ),
			'decimal-separator'  => (string) ( $field['decimalSeparator'] ?? '.' ),
			'grouping-separator' => (string) ( $field['groupingSeparator'] ?? '' ),
			'currency-symbol'    => (string) ( $field['currencySymbol'] ?? '' ),
			'currency-position'  => (string) ( $field['currencyPosition'] ?? 'left' ),
		);

		$attrs = array();
		foreach ( $values as $name => $value ) {
			$attrs[] = sprintf( 'data-pwforms-%s="%s"', $name, esc_attr( $value ) );
		}

		return implode( ' ', $attrs );
	}

	/**
	 * Render WordPress button markup.
	 *
	 * @param string $text               Button text.
	 * @param string $action             Button action.
	 * @param string $extra_class        Optional wrapper class.
	 * @param string $unavailable_reason Stable pagination unavailability reason.
	 * @param string $accessible_name    Accessible name for empty visible text.
	 * @return string
	 */
	public static function button(
		string $text,
		string $action,
		string $extra_class = '',
		string $unavailable_reason = '',
		string $accessible_name = ''
	): string {
		$classes = 'wp-block-button';
		if ( '' !== $extra_class ) {
			$classes .= ' ' . self::sanitize_class_list( $extra_class );
		}

		$action               = Button_Accessibility::normalize_action( $action );
		$type                 = 'submit' === $action ? 'submit' : 'button';
		$is_unavailable       = ( 'next' === $action && 'no-next-page' === $unavailable_reason )
			|| ( 'previous' === $action && 'no-previous-page' === $unavailable_reason );
		$disabled_attributes  = $is_unavailable
			? sprintf(
				' disabled aria-disabled="true" data-pwforms-action-unavailable="%s"',
				esc_attr( $unavailable_reason )
			)
			: '';
		$accessible_attribute = '' !== $accessible_name
			? ' aria-label="' . esc_attr( $accessible_name ) . '"'
			: '';

		return sprintf(
			'<div class="%1$s"><button class="wp-block-button__link wp-element-button pwforms-submit__button" type="%2$s" data-pwforms-action="%3$s"%5$s%6$s>%4$s</button></div>',
			esc_attr( $classes ),
			esc_attr( $type ),
			esc_attr( $action ),
			esc_html( $text ),
			$disabled_attributes,
			$accessible_attribute
		);
	}

	/**
	 * Sanitize a space-separated class list.
	 *
	 * @param string $classes Raw class list.
	 * @return string
	 */
	private static function sanitize_class_list( string $classes ): string {
		$parts = preg_split( '/\s+/', $classes );
		if ( ! is_array( $parts ) ) {
			return '';
		}

		$clean = array_filter( array_map( 'sanitize_html_class', $parts ) );

		return implode( ' ', $clean );
	}
}
