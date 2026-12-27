<?php
/**
 * Declarative action definition validation.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

/**
 * Normalizes the public version 1 action definition schema.
 */
final class Action_Definition_Validator {

	public const MAX_REPEATER_ROWS      = 1000;
	private const MAX_JSON_DEPTH        = 20;
	private const MAX_OUTPUT_STRING     = 100_000;
	private const MAX_OUTPUT_LIST_ITEMS = 100;
	private const FALLBACK_DASHICON     = 'admin-generic';

	/**
	 * Evaluate the normalized visibleWhen contract shared by action consumers.
	 *
	 * @param array<string, mixed> $control  Normalized control definition.
	 * @param array<string, mixed> $settings Effective action settings.
	 */
	public static function is_control_visible( array $control, array $settings ): bool {
		$condition = $control['visibleWhen'] ?? null;
		if ( ! is_array( $condition ) ) {
			return true;
		}

		$key      = is_string( $condition['key'] ?? null ) ? $condition['key'] : '';
		$operator = is_string( $condition['operator'] ?? null ) ? $condition['operator'] : '=';
		$matches  = array_key_exists( $key, $settings ) && ( $condition['value'] ?? null ) === $settings[ $key ];

		return '!=' === $operator ? ! $matches : $matches;
	}

	/**
	 * Normalize one global action-settings section definition.
	 *
	 * @param array<string, mixed> $definition Raw definition.
	 * @return array<string, mixed>|null
	 */
	public static function normalize_settings( array $definition ): ?array {
		if ( ! self::has_only_keys( $definition, array( 'label', 'description', 'controls' ) ) ) {
			return null;
		}

		if ( ! isset( $definition['label'] ) || ! is_string( $definition['label'] ) || '' === trim( $definition['label'] ) ) {
			return null;
		}

		$description = $definition['description'] ?? '';
		$controls    = $definition['controls'] ?? array();
		if ( ! is_string( $description ) || ! is_array( $controls ) || ! array_is_list( $controls ) ) {
			return null;
		}

		$normalized = array();
		$keys       = array();
		foreach ( $controls as $control ) {
			if ( ! is_array( $control ) ) {
				return null;
			}

			$clean = self::normalize_settings_control( $control );
			if ( null === $clean || isset( $keys[ $clean['key'] ] ) ) {
				return null;
			}

			$keys[ $clean['key'] ] = true;
			$normalized[]          = $clean;
		}

		return array(
			'label'       => $definition['label'],
			'description' => $description,
			'controls'    => $normalized,
		);
	}

	/**
	 * Normalize one action definition.
	 *
	 * @param array<string, mixed> $definition Raw definition.
	 * @return array<string, mixed>|null
	 */
	public static function normalize( array $definition ): ?array {
		if ( ! self::has_only_keys( $definition, array( 'label', 'description', 'icon', 'defaults', 'controls', 'outputs' ) ) ) {
			return null;
		}

		if ( ! isset( $definition['label'] ) || ! is_string( $definition['label'] ) || '' === trim( $definition['label'] ) ) {
			return null;
		}

		$description = $definition['description'] ?? '';
		if ( ! is_string( $description ) ) {
			return null;
		}

		$defaults = $definition['defaults'] ?? array();
		if ( ! is_array( $defaults ) || ! self::is_json_safe( $defaults ) ) {
			return null;
		}

		$controls = self::normalize_controls( $definition['controls'] ?? array() );
		if ( null === $controls ) {
			return null;
		}

		$outputs = self::normalize_outputs( $definition['outputs'] ?? array(), $controls );
		if ( null === $outputs ) {
			return null;
		}

		$normalized = array(
			'label'       => $definition['label'],
			'description' => $description,
			'icon'        => self::normalize_icon( $definition['icon'] ?? '' ),
			'defaults'    => $defaults,
			'controls'    => $controls,
			'outputs'     => $outputs,
		);

		return self::is_json_safe( $normalized ) ? $normalized : null;
	}

	/**
	 * @param mixed $controls Raw controls.
	 * @return array<int, array<string, mixed>>|null
	 */
	private static function normalize_controls( mixed $controls ): ?array {
		if ( ! is_array( $controls ) || ! array_is_list( $controls ) ) {
			return null;
		}

		$normalized = array();
		$keys       = array();

		foreach ( $controls as $control ) {
			if ( ! is_array( $control ) ) {
				return null;
			}

			$clean = self::normalize_control( $control );
			if ( null === $clean || isset( $keys[ $clean['key'] ] ) ) {
				return null;
			}

			$keys[ $clean['key'] ] = true;
			$normalized[]          = $clean;
		}

		return $normalized;
	}

	/**
	 * @param array<string, mixed> $control Raw control.
	 * @return array<string, mixed>|null
	 */
	private static function normalize_control( array $control ): ?array {
		if (
			! isset( $control['key'], $control['type'], $control['label'] ) ||
			! is_string( $control['key'] ) ||
			'' === trim( $control['key'] ) ||
			! is_string( $control['type'] ) ||
			! is_string( $control['label'] ) ||
			'' === trim( $control['label'] )
		) {
			return null;
		}

		$type_specific_keys = array(
			'text'        => array( 'placeholders', 'formulas', 'sensitivePlaceholders' ),
			'textarea'    => array( 'placeholders', 'formulas', 'sensitivePlaceholders' ),
			'number'      => array( 'min', 'max', 'step' ),
			'toggle'      => array(),
			'select'      => array( 'options' ),
			'field'       => array( 'inputTypes', 'required' ),
			'output_name' => array(),
			'key_value'   => array( 'keyPlaceholders', 'keyOptions', 'valuePlaceholders', 'formulas', 'reorderable' ),
		);

		$type = $control['type'];
		if ( ! isset( $type_specific_keys[ $type ] ) ) {
			return null;
		}

		$allowed = array_merge( array( 'key', 'type', 'label', 'help', 'visibleWhen' ), $type_specific_keys[ $type ] );
		if ( ! self::has_only_keys( $control, $allowed ) ) {
			return null;
		}

		$normalized = array(
			'key'   => $control['key'],
			'type'  => $type,
			'label' => $control['label'],
		);

		if ( array_key_exists( 'help', $control ) ) {
			if ( ! is_string( $control['help'] ) ) {
				return null;
			}

			$normalized['help'] = $control['help'];
		}

		if ( array_key_exists( 'visibleWhen', $control ) ) {
			$visible_when = self::normalize_visibility( $control['visibleWhen'] );
			if ( null === $visible_when ) {
				return null;
			}

			$normalized['visibleWhen'] = $visible_when;
		}

		switch ( $type ) {
			case 'text':
			case 'textarea':
				foreach ( array( 'placeholders', 'formulas', 'sensitivePlaceholders' ) as $key ) {
					if ( ! self::copy_optional_boolean( $control, $normalized, $key ) ) {
						return null;
					}
				}
				break;

			case 'number':
				foreach ( array( 'min', 'max', 'step' ) as $key ) {
					if ( ! array_key_exists( $key, $control ) ) {
						continue;
					}

					if ( ! self::is_finite_number( $control[ $key ] ) ) {
						return null;
					}

					$normalized[ $key ] = $control[ $key ];
				}

				if ( isset( $normalized['step'] ) && $normalized['step'] <= 0 ) {
					return null;
				}
				if ( isset( $normalized['min'], $normalized['max'] ) && $normalized['min'] > $normalized['max'] ) {
					return null;
				}
				break;

			case 'select':
				$options = self::normalize_options( $control['options'] ?? null );
				if ( null === $options ) {
					return null;
				}

				$normalized['options'] = $options;
				break;

			case 'field':
				if ( array_key_exists( 'inputTypes', $control ) ) {
					$input_types = self::normalize_string_list( $control['inputTypes'] );
					if ( null === $input_types ) {
						return null;
					}

					$normalized['inputTypes'] = $input_types;
				}
				if ( ! self::copy_optional_boolean( $control, $normalized, 'required' ) ) {
					return null;
				}
				break;

			case 'key_value':
				foreach ( array( 'keyPlaceholders', 'valuePlaceholders', 'formulas', 'reorderable' ) as $key ) {
					if ( ! self::copy_optional_boolean( $control, $normalized, $key ) ) {
						return null;
					}
				}
				if ( array_key_exists( 'keyOptions', $control ) ) {
					$options = self::normalize_options( $control['keyOptions'] );
					if ( null === $options ) {
						return null;
					}

					$normalized['keyOptions'] = $options;
				}
				break;
		}

		return $normalized;
	}

	/**
	 * @param mixed $visibility Raw visibility condition.
	 * @return array{key: string, operator: string, value: mixed}|null
	 */
	private static function normalize_visibility( mixed $visibility ): ?array {
		if (
			! is_array( $visibility ) ||
			! self::has_exact_keys( $visibility, array( 'key', 'operator', 'value' ) ) ||
			! is_string( $visibility['key'] ) ||
			'' === trim( $visibility['key'] ) ||
			! is_string( $visibility['operator'] ) ||
			! in_array( $visibility['operator'], array( '=', '!=' ), true ) ||
			! self::is_json_scalar( $visibility['value'], true )
		) {
			return null;
		}

		return array(
			'key'      => $visibility['key'],
			'operator' => $visibility['operator'],
			'value'    => $visibility['value'],
		);
	}

	/**
	 * @param mixed $options Raw select options.
	 * @return array<int, array{value: scalar, label: string, disabled?: bool}>|null
	 */
	private static function normalize_options( mixed $options ): ?array {
		if ( ! is_array( $options ) || ! array_is_list( $options ) || array() === $options ) {
			return null;
		}

		$normalized = array();
		foreach ( $options as $option ) {
			if (
				! is_array( $option ) ||
				! array_key_exists( 'value', $option ) ||
				! array_key_exists( 'label', $option ) ||
				! self::has_only_keys( $option, array( 'value', 'label', 'disabled' ) ) ||
				! self::is_json_scalar( $option['value'] ) ||
				! is_string( $option['label'] ) ||
				'' === trim( $option['label'] ) ||
				( array_key_exists( 'disabled', $option ) && ! is_bool( $option['disabled'] ) )
			) {
				return null;
			}

			$normalized_option = array(
				'value' => $option['value'],
				'label' => $option['label'],
			);
			if ( true === ( $option['disabled'] ?? false ) ) {
				$normalized_option['disabled'] = true;
			}
			$normalized[] = $normalized_option;
		}

		return $normalized;
	}

	/**
	 * @param mixed                                   $outputs  Raw outputs.
	 * @param array<int, array<string, mixed>>        $controls Normalized controls.
	 * @return array<string, array<string, mixed>>|null
	 */
	private static function normalize_outputs( mixed $outputs, array $controls ): ?array {
		if ( ! is_array( $outputs ) ) {
			return null;
		}

		$output_name_keys = array();
		foreach ( $controls as $control ) {
			if ( 'output_name' === $control['type'] ) {
				$output_name_keys[ $control['key'] ] = true;
			}
		}

		$normalized = array();
		foreach ( $outputs as $slot => $output ) {
			if (
				! is_string( $slot ) ||
				'' === trim( $slot ) ||
				! is_array( $output )
			) {
				return null;
			}

			$clean = self::normalize_output( $output );
			if ( null === $clean || ! isset( $output_name_keys[ $clean['nameSetting'] ] ) ) {
				return null;
			}

			$normalized[ $slot ] = $clean;
		}

		return $normalized;
	}

	/**
	 * @param array<string, mixed> $output Raw output slot.
	 * @return array<string, mixed>|null
	 */
	private static function normalize_output( array $output ): ?array {
		if (
			! isset( $output['nameSetting'], $output['type'] ) ||
			! is_string( $output['nameSetting'] ) ||
			'' === trim( $output['nameSetting'] ) ||
			! is_string( $output['type'] )
		) {
			return null;
		}

		$limit_keys = array(
			'string'        => array( 'maxLength' ),
			'number'        => array( 'min', 'max' ),
			'boolean'       => array(),
			'list<string>'  => array( 'maxItems', 'itemMaxLength' ),
			'list<number>'  => array( 'maxItems', 'itemMin', 'itemMax' ),
			'list<boolean>' => array( 'maxItems' ),
		);

		$type = $output['type'];
		if ( ! isset( $limit_keys[ $type ] ) || ! self::has_only_keys( $output, array_merge( array( 'nameSetting', 'type' ), $limit_keys[ $type ] ) ) ) {
			return null;
		}

		$normalized = array(
			'nameSetting' => $output['nameSetting'],
			'type'        => $type,
		);

		foreach ( $limit_keys[ $type ] as $key ) {
			if ( ! array_key_exists( $key, $output ) ) {
				continue;
			}

			if ( in_array( $key, array( 'min', 'max', 'itemMin', 'itemMax' ), true ) ) {
				if ( ! self::is_finite_number( $output[ $key ] ) ) {
					return null;
				}
			} elseif ( ! is_int( $output[ $key ] ) || $output[ $key ] < 1 ) {
				return null;
			}

			$normalized[ $key ] = $output[ $key ];
		}

		if ( isset( $normalized['maxLength'] ) && $normalized['maxLength'] > self::MAX_OUTPUT_STRING ) {
			return null;
		}
		if ( isset( $normalized['itemMaxLength'] ) && $normalized['itemMaxLength'] > self::MAX_OUTPUT_STRING ) {
			return null;
		}
		if ( isset( $normalized['maxItems'] ) && $normalized['maxItems'] > self::MAX_OUTPUT_LIST_ITEMS ) {
			return null;
		}
		if ( isset( $normalized['min'], $normalized['max'] ) && $normalized['min'] > $normalized['max'] ) {
			return null;
		}
		if ( isset( $normalized['itemMin'], $normalized['itemMax'] ) && $normalized['itemMin'] > $normalized['itemMax'] ) {
			return null;
		}

		return $normalized;
	}

	/**
	 * @param mixed $value Raw value.
	 */
	private static function is_json_safe( mixed $value, int $depth = 0 ): bool {
		if ( $depth > self::MAX_JSON_DEPTH ) {
			return false;
		}

		if ( null === $value || is_int( $value ) || is_bool( $value ) ) {
			return true;
		}

		if ( is_string( $value ) ) {
			return 1 === preg_match( '//u', $value );
		}

		if ( is_float( $value ) ) {
			return is_finite( $value );
		}

		if ( ! is_array( $value ) ) {
			return false;
		}

		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && 1 !== preg_match( '//u', $key ) ) {
				return false;
			}

			if ( ! self::is_json_safe( $item, $depth + 1 ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param mixed $value Raw scalar.
	 */
	private static function is_json_scalar( mixed $value, bool $allow_null = false ): bool {
		if ( $allow_null && null === $value ) {
			return true;
		}

		return is_string( $value ) || is_int( $value ) || is_bool( $value ) || ( is_float( $value ) && is_finite( $value ) );
	}

	/**
	 * @param mixed $value Raw number.
	 */
	private static function is_finite_number( mixed $value ): bool {
		return is_int( $value ) || ( is_float( $value ) && is_finite( $value ) );
	}

	/**
	 * @param mixed $value Raw list.
	 * @return array<int, string>|null
	 */
	private static function normalize_string_list( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			return null;
		}

		$normalized = array();
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) || '' === trim( $item ) ) {
				return null;
			}

			$normalized[] = $item;
		}

		return $normalized;
	}

	/**
	 * @param array<string, mixed> $source Source array.
	 * @param array<string, mixed> $target Target array.
	 */
	private static function copy_optional_boolean( array $source, array &$target, string $key ): bool {
		if ( ! array_key_exists( $key, $source ) ) {
			return true;
		}

		if ( ! is_bool( $source[ $key ] ) ) {
			return false;
		}

		$target[ $key ] = $source[ $key ];

		return true;
	}

	private static function normalize_icon( mixed $icon ): string {
		if ( ! is_string( $icon ) || 1 !== preg_match( '/^[a-z][a-z0-9-]*$/', $icon ) || str_starts_with( $icon, 'dashicons-' ) ) {
			return self::FALLBACK_DASHICON;
		}

		return $icon;
	}

	/**
	 * @param array<string, mixed> $control Raw settings control.
	 * @return array<string, mixed>|null
	 */
	private static function normalize_settings_control( array $control ): ?array {
		if (
			! isset( $control['key'], $control['type'], $control['label'] ) ||
			! is_string( $control['key'] ) ||
			'' === trim( $control['key'] ) ||
			! is_string( $control['type'] ) ||
			! is_string( $control['label'] ) ||
			'' === trim( $control['label'] )
		) {
			return null;
		}

		$type    = $control['type'];
		$allowed = 'secret' === $type
			? array( 'key', 'type', 'label', 'help' )
			: array( 'key', 'type', 'label', 'help', 'columns' );

		if ( ! in_array( $type, array( 'secret', 'repeater' ), true ) || ! self::has_only_keys( $control, $allowed ) ) {
			return null;
		}

		$clean = array(
			'key'   => $control['key'],
			'type'  => $type,
			'label' => $control['label'],
		);

		if ( array_key_exists( 'help', $control ) ) {
			if ( ! is_string( $control['help'] ) ) {
				return null;
			}
			$clean['help'] = $control['help'];
		}

		if ( 'secret' === $type ) {
			return $clean;
		}

		$columns = $control['columns'] ?? null;
		if ( ! is_array( $columns ) || ! array_is_list( $columns ) || array() === $columns ) {
			return null;
		}

		$clean_columns = array();
		$column_keys   = array();
		foreach ( $columns as $column ) {
			if (
				! is_array( $column ) ||
				! self::has_exact_keys( $column, array( 'key', 'label', 'type' ) ) ||
				! is_string( $column['key'] ) ||
				'' === trim( $column['key'] ) ||
				! is_string( $column['label'] ) ||
				'' === trim( $column['label'] ) ||
				'text' !== $column['type'] ||
				isset( $column_keys[ $column['key'] ] )
			) {
				return null;
			}

			$column_keys[ $column['key'] ] = true;
			$clean_columns[]               = $column;
		}

		$clean['columns'] = $clean_columns;

		return $clean;
	}

	/**
	 * @param array<array-key, mixed> $value   Value to inspect.
	 * @param array<int, string>      $allowed Allowed keys.
	 */
	private static function has_only_keys( array $value, array $allowed ): bool {
		return array() === array_diff( array_keys( $value ), $allowed );
	}

	/**
	 * @param array<array-key, mixed> $value    Value to inspect.
	 * @param array<int, string>     $expected Expected keys.
	 */
	private static function has_exact_keys( array $value, array $expected ): bool {
		$keys = array_keys( $value );
		sort( $keys );
		sort( $expected );

		return $keys === $expected;
	}
}
