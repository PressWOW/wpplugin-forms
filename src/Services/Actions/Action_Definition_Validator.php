<?php
/**
 * Declarative action definition and runtime output validation.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

/**
 * Normalizes the public version 1 action definition schema and validates outputs.
 */
final class Action_Definition_Validator {

	public const MAX_REPEATER_ROWS      = 1000;
	private const MAX_JSON_DEPTH        = 20;
	private const MAX_OUTPUT_NAME       = 200;
	private const MAX_OUTPUT_STRING     = 100_000;
	private const MAX_OUTPUT_LIST_ITEMS = 100;
	private const FALLBACK_DASHICON     = 'admin-generic';
	private const HEADER_KEYS           = array( 'key', 'type', 'label', 'help' );

	/** @var array<string, array{0: array<int, string>, 1: array<int, string>}> [bool keys, extra keys] */
	private const CONTROL_SPECS = array(
		'text'        => array( array( 'placeholders', 'formulas', 'sensitivePlaceholders' ), array() ),
		'textarea'    => array( array( 'placeholders', 'formulas', 'sensitivePlaceholders' ), array() ),
		'number'      => array( array(), array( 'min', 'max', 'step' ) ),
		'toggle'      => array( array(), array() ),
		'select'      => array( array(), array( 'options' ) ),
		'field'       => array( array( 'required' ), array( 'inputTypes' ) ),
		'output_name' => array( array(), array() ),
		'key_value'   => array( array( 'keyPlaceholders', 'valuePlaceholders', 'formulas', 'reorderable' ), array( 'keyOptions' ) ),
	);

	private const OUTPUT_LIMIT_KEYS = array(
		'string'        => array( 'maxLength' ),
		'number'        => array( 'min', 'max' ),
		'boolean'       => array(),
		'list<string>'  => array( 'maxItems', 'itemMaxLength' ),
		'list<number>'  => array( 'maxItems', 'itemMin', 'itemMax' ),
		'list<boolean>' => array( 'maxItems' ),
	);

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
		$key     = is_string( $condition['key'] ?? null ) ? $condition['key'] : '';
		$matches = array_key_exists( $key, $settings ) && ( $condition['value'] ?? null ) === $settings[ $key ];
		return '!=' === ( $condition['operator'] ?? '=' ) ? ! $matches : $matches;
	}

	/**
	 * Normalize one global action-settings section definition.
	 *
	 * @param array<string, mixed> $definition Raw definition.
	 * @return array<string, mixed>|null
	 */
	public static function normalize_settings( array $definition ): ?array {
		$description = $definition['description'] ?? '';
		$controls    = $definition['controls'] ?? array();
		if ( ! self::has_only_keys( $definition, array( 'label', 'description', 'controls' ) ) || ! self::is_non_empty_string( $definition['label'] ?? null ) || ! is_string( $description ) || ! is_array( $controls ) || ! array_is_list( $controls ) ) {
			return null;
		}
		$normalized = self::normalize_unique_items( $controls, array( self::class, 'normalize_settings_control' ) );
		return null === $normalized ? null : array(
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
		$description = $definition['description'] ?? '';
		$defaults    = $definition['defaults'] ?? array();
		$raw_ctrls   = $definition['controls'] ?? array();
		if ( ! self::has_only_keys( $definition, array( 'label', 'description', 'icon', 'defaults', 'controls', 'outputs' ) ) || ! self::is_non_empty_string( $definition['label'] ?? null ) || ! is_string( $description ) || ! is_array( $defaults ) || ! is_array( $raw_ctrls ) || ! array_is_list( $raw_ctrls ) ) {
			return null;
		}
		$controls = self::normalize_unique_items( $raw_ctrls, array( self::class, 'normalize_control' ) );
		$outputs  = null !== $controls ? self::normalize_outputs( $definition['outputs'] ?? array(), $controls ) : null;
		if ( null === $controls || null === $outputs ) {
			return null;
		}

		$icon       = $definition['icon'] ?? '';
		$normalized = array(
			'label'       => $definition['label'],
			'description' => $description,
			'icon'        => is_string( $icon ) && 1 === preg_match( '/^[a-z][a-z0-9-]*$/', $icon ) && ! str_starts_with( $icon, 'dashicons-' ) ? $icon : self::FALLBACK_DASHICON,
			'defaults'    => $defaults,
			'controls'    => $controls,
			'outputs'     => $outputs,
		);
		return self::is_json_utf8_safe( $normalized, 0 ) ? $normalized : null;
	}

	/**
	 * Validate every declared runtime output slot for one action execution.
	 *
	 * @param array<string, mixed>     $definition  Normalized action definition.
	 * @param array<string, mixed>     $config      Runtime-sanitized flat config.
	 * @param array<int|string, mixed> $raw_outputs Raw provider slot map.
	 * @return array<string, array{name: string, type: string, value: mixed}>
	 */
	public static function validate_outputs( array $definition, array $config, array $raw_outputs ): array {
		$validated = array();
		foreach ( is_array( $definition['outputs'] ?? null ) ? $definition['outputs'] : array() as $slot => $slot_def ) {
			$name_key = is_array( $slot_def ) ? ( $slot_def['nameSetting'] ?? null ) : null;
			if ( ! is_string( $slot ) || ! is_string( $name_key ) || ! array_key_exists( $slot, $raw_outputs ) || ! array_key_exists( $name_key, $config ) ) {
				continue;
			}
			$output = self::validate_output( $slot_def, $config[ $name_key ], $raw_outputs[ $slot ] );
			if ( null !== $output ) {
				$validated[ $slot ] = $output;
			}
		}
		return $validated;
	}

	/**
	 * Validate one declared output value and its configured field name.
	 *
	 * @param array<string, mixed> $slot_definition Normalized output definition.
	 * @return array{name: string, type: string, value: mixed}|null
	 */
	public static function validate_output( array $slot_definition, mixed $raw_name, mixed $raw_value ): ?array {
		$name = is_string( $raw_name ) ? mb_substr( trim( sanitize_text_field( $raw_name ) ), 0, self::MAX_OUTPUT_NAME, 'UTF-8' ) : '';
		$type = $slot_definition['type'] ?? null;
		if ( '' === $name || ! is_string( $type ) ) {
			return null;
		}

		$value = match ( $type ) {
			'string'        => self::validate_output_string( $raw_value, $slot_definition['maxLength'] ?? self::MAX_OUTPUT_STRING ),
			'number'        => self::validate_output_number( $raw_value, $slot_definition['min'] ?? null, $slot_definition['max'] ?? null ),
			'boolean'       => is_bool( $raw_value ) ? $raw_value : null,
			'list<string>'  => self::validate_output_list( $raw_value, $slot_definition['maxItems'] ?? self::MAX_OUTPUT_LIST_ITEMS, static fn( mixed $i ): ?string => self::validate_output_string( $i, $slot_definition['itemMaxLength'] ?? self::MAX_OUTPUT_STRING ) ),
			'list<number>'  => self::validate_output_list( $raw_value, $slot_definition['maxItems'] ?? self::MAX_OUTPUT_LIST_ITEMS, static fn( mixed $i ): int|float|null => self::validate_output_number( $i, $slot_definition['itemMin'] ?? null, $slot_definition['itemMax'] ?? null ) ),
			'list<boolean>' => self::validate_output_list( $raw_value, $slot_definition['maxItems'] ?? self::MAX_OUTPUT_LIST_ITEMS, static fn( mixed $i ): ?bool => is_bool( $i ) ? $i : null ),
			default         => null,
		};

		return null === $value ? null : array(
			'name'  => $name,
			'type'  => $type,
			'value' => $value,
		);
	}

	/**
	 * @param array<int, mixed>                                     $items      Raw list entries.
	 * @param callable(array<string, mixed>): ?array<string, mixed> $normalizer Item normalizer.
	 * @return array<int, array<string, mixed>>|null
	 */
	private static function normalize_unique_items( array $items, callable $normalizer ): ?array {
		$normalized = array();
		$keys       = array();
		foreach ( $items as $item ) {
			$clean = is_array( $item ) ? $normalizer( $item ) : null;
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
	 * @param array<int, string>   $allowed Allowed keys.
	 * @return array<string, mixed>|null
	 */
	private static function normalize_control_header( array $control, array $allowed ): ?array {
		if ( ! self::is_non_empty_string( $control['key'] ?? null ) || ! is_string( $control['type'] ?? null ) || ! self::is_non_empty_string( $control['label'] ?? null ) || ! self::has_only_keys( $control, $allowed ) || ( array_key_exists( 'help', $control ) && ! is_string( $control['help'] ) ) ) {
			return null;
		}
		$clean = array(
			'key'   => $control['key'],
			'type'  => $control['type'],
			'label' => $control['label'],
		);
		if ( array_key_exists( 'help', $control ) ) {
			$clean['help'] = $control['help'];
		}
		return $clean;
	}

	/**
	 * @param array<string, mixed> $control Raw control.
	 * @return array<string, mixed>|null
	 */
	private static function normalize_control( array $control ): ?array {
		$type = $control['type'] ?? null;
		if ( ! is_string( $type ) || ! isset( self::CONTROL_SPECS[ $type ] ) ) {
			return null;
		}
		[ $bools, $extras ] = self::CONTROL_SPECS[ $type ];
		$normalized         = self::normalize_control_header( $control, array_merge( self::HEADER_KEYS, array( 'visibleWhen' ), $bools, $extras ) );
		if ( null === $normalized ) {
			return null;
		}

		if ( array_key_exists( 'visibleWhen', $control ) ) {
			$vis = $control['visibleWhen'];
			if ( ! is_array( $vis ) || ! self::has_exact_keys( $vis, array( 'key', 'operator', 'value' ) ) || ! self::is_non_empty_string( $vis['key'] ) || ! in_array( $vis['operator'], array( '=', '!=' ), true ) || ! self::is_json_scalar( $vis['value'], true ) ) {
				return null;
			}
			$normalized['visibleWhen'] = array(
				'key'      => $vis['key'],
				'operator' => $vis['operator'],
				'value'    => $vis['value'],
			);
		}

		foreach ( $bools as $bool_key ) {
			if ( array_key_exists( $bool_key, $control ) ) {
				if ( ! is_bool( $control[ $bool_key ] ) ) {
					return null;
				}
				$normalized[ $bool_key ] = $control[ $bool_key ];
			}
		}

		if ( 'number' === $type ) {
			foreach ( $extras as $num_key ) {
				if ( array_key_exists( $num_key, $control ) ) {
					if ( ! self::is_finite_number( $control[ $num_key ] ) ) {
						return null;
					}
					$normalized[ $num_key ] = $control[ $num_key ];
				}
			}
			return ( isset( $normalized['step'] ) && $normalized['step'] <= 0 ) || ( isset( $normalized['min'], $normalized['max'] ) && $normalized['min'] > $normalized['max'] ) ? null : $normalized;
		}

		if ( 'select' === $type || ( 'key_value' === $type && array_key_exists( 'keyOptions', $control ) ) ) {
			$prop    = 'select' === $type ? 'options' : 'keyOptions';
			$options = self::normalize_options( $control[ $prop ] ?? null );
			if ( null === $options ) {
				return null;
			}
			$normalized[ $prop ] = $options;
		} elseif ( 'field' === $type && array_key_exists( 'inputTypes', $control ) ) {
			$types = $control['inputTypes'];
			if ( ! is_array( $types ) || ! array_is_list( $types ) ) {
				return null;
			}
			foreach ( $types as $item ) {
				if ( ! self::is_non_empty_string( $item ) ) {
					return null;
				}
			}
			$normalized['inputTypes'] = $types;
		}

		return $normalized;
	}

	/** @return array<int, array{value: scalar, label: string, disabled?: bool}>|null */
	private static function normalize_options( mixed $options ): ?array {
		if ( ! is_array( $options ) || ! array_is_list( $options ) || array() === $options ) {
			return null;
		}
		$normalized = array();
		foreach ( $options as $option ) {
			if ( ! is_array( $option ) || ! array_key_exists( 'value', $option ) || ! array_key_exists( 'label', $option ) || ! self::has_only_keys( $option, array( 'value', 'label', 'disabled' ) ) || ! self::is_json_scalar( $option['value'] ) || ! self::is_non_empty_string( $option['label'] ) || ( array_key_exists( 'disabled', $option ) && ! is_bool( $option['disabled'] ) ) ) {
				return null;
			}
			$clean = array(
				'value' => $option['value'],
				'label' => $option['label'],
			);
			if ( true === ( $option['disabled'] ?? false ) ) {
				$clean['disabled'] = true;
			}
			$normalized[] = $clean;
		}
		return $normalized;
	}

	/**
	 * @param mixed                            $outputs  Raw outputs.
	 * @param array<int, array<string, mixed>> $controls Normalized controls.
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
			$type = is_array( $output ) ? ( $output['type'] ?? null ) : null;
			if ( ! self::is_non_empty_string( $slot ) || ! is_array( $output ) || ! self::is_non_empty_string( $output['nameSetting'] ?? null ) || ! is_string( $type ) || ! isset( self::OUTPUT_LIMIT_KEYS[ $type ], $output_name_keys[ $output['nameSetting'] ] ) || ! self::has_only_keys( $output, array_merge( array( 'nameSetting', 'type' ), self::OUTPUT_LIMIT_KEYS[ $type ] ) ) ) {
				return null;
			}
			$clean = array(
				'nameSetting' => $output['nameSetting'],
				'type'        => $type,
			);
			foreach ( self::OUTPUT_LIMIT_KEYS[ $type ] as $key ) {
				if ( ! array_key_exists( $key, $output ) ) {
					continue;
				}
				$is_bound = in_array( $key, array( 'min', 'max', 'itemMin', 'itemMax' ), true );
				if ( $is_bound ? ! self::is_finite_number( $output[ $key ] ) : ( ! is_int( $output[ $key ] ) || $output[ $key ] < 1 ) ) {
					return null;
				}
				$clean[ $key ] = $output[ $key ];
			}
			if ( ( $clean['maxLength'] ?? 0 ) > self::MAX_OUTPUT_STRING || ( $clean['itemMaxLength'] ?? 0 ) > self::MAX_OUTPUT_STRING || ( $clean['maxItems'] ?? 0 ) > self::MAX_OUTPUT_LIST_ITEMS || ( isset( $clean['min'], $clean['max'] ) && $clean['min'] > $clean['max'] ) || ( isset( $clean['itemMin'], $clean['itemMax'] ) && $clean['itemMin'] > $clean['itemMax'] ) ) {
				return null;
			}
			$normalized[ $slot ] = $clean;
		}
		return $normalized;
	}

	/**
	 * @param array<string, mixed> $control Raw settings control.
	 * @return array<string, mixed>|null
	 */
	private static function normalize_settings_control( array $control ): ?array {
		$type = $control['type'] ?? null;
		if ( ! is_string( $type ) || ! in_array( $type, array( 'secret', 'repeater' ), true ) ) {
			return null;
		}
		$clean = self::normalize_control_header( $control, 'secret' === $type ? self::HEADER_KEYS : array_merge( self::HEADER_KEYS, array( 'columns' ) ) );
		if ( null === $clean || 'secret' === $type ) {
			return $clean;
		}
		$columns = $control['columns'] ?? null;
		if ( ! is_array( $columns ) || ! array_is_list( $columns ) || array() === $columns ) {
			return null;
		}
		$clean_columns = self::normalize_unique_items(
			$columns,
			static fn( array $col ): ?array => self::has_exact_keys( $col, array( 'key', 'label', 'type' ) ) && self::is_non_empty_string( $col['key'] ) && self::is_non_empty_string( $col['label'] ) && 'text' === $col['type'] ? $col : null
		);
		if ( null === $clean_columns ) {
			return null;
		}
		$clean['columns'] = $clean_columns;
		return $clean;
	}

	private static function validate_output_string( mixed $value, mixed $maximum ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$clean = sanitize_textarea_field( $value );
		$limit = is_int( $maximum ) ? min( self::MAX_OUTPUT_STRING, $maximum ) : self::MAX_OUTPUT_STRING;
		return ( strlen( $clean ) <= $limit || mb_strlen( $clean, 'UTF-8' ) <= $limit ) ? $clean : null;
	}

	private static function validate_output_number( mixed $value, mixed $minimum, mixed $maximum ): int|float|null {
		return self::is_finite_number( $value ) && ( ! self::is_finite_number( $minimum ) || $value >= $minimum ) && ( ! self::is_finite_number( $maximum ) || $value <= $maximum ) ? $value : null;
	}

	/**
	 * @param callable(mixed): mixed $item_validator Per-item validator returning null on failure.
	 * @return array<int, mixed>|null
	 */
	private static function validate_output_list( mixed $value, mixed $max_items, callable $item_validator ): ?array {
		$limit = is_int( $max_items ) ? min( self::MAX_OUTPUT_LIST_ITEMS, $max_items ) : self::MAX_OUTPUT_LIST_ITEMS;
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > $limit ) {
			return null;
		}
		$clean = array();
		foreach ( $value as $item ) {
			$validated = $item_validator( $item );
			if ( null === $validated ) {
				return null;
			}
			$clean[] = $validated;
		}
		return $clean;
	}

	/** Single-pass JSON-safety, depth, and UTF-8 check. */
	private static function is_json_utf8_safe( mixed $value, int $depth ): bool {
		if ( is_string( $value ) ) {
			return mb_check_encoding( $value, 'UTF-8' );
		}
		if ( null === $value || is_bool( $value ) || is_int( $value ) ) {
			return true;
		}
		if ( is_float( $value ) ) {
			return is_finite( $value );
		}
		if ( ! is_array( $value ) || $depth > self::MAX_JSON_DEPTH ) {
			return false;
		}
		foreach ( $value as $key => $item ) {
			if ( ( is_string( $key ) && ! mb_check_encoding( $key, 'UTF-8' ) ) || ! self::is_json_utf8_safe( $item, $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}

	private static function is_non_empty_string( mixed $value ): bool {
		return is_string( $value ) && '' !== trim( $value );
	}

	private static function is_json_scalar( mixed $value, bool $allow_null = false ): bool {
		return ( $allow_null && null === $value ) || is_string( $value ) || is_int( $value ) || is_bool( $value ) || ( is_float( $value ) && is_finite( $value ) );
	}

	private static function is_finite_number( mixed $value ): bool {
		return is_int( $value ) || ( is_float( $value ) && is_finite( $value ) );
	}

	/**
	 * @param array<array-key, mixed> $value   Value to inspect.
	 * @param array<int, string>      $allowed Allowed keys.
	 */
	private static function has_only_keys( array $value, array $allowed ): bool {
		return array() === array_diff_key( $value, array_flip( $allowed ) );
	}

	/**
	 * @param array<array-key, mixed> $value    Value to inspect.
	 * @param array<int, string>      $expected Expected keys.
	 */
	private static function has_exact_keys( array $value, array $expected ): bool {
		return count( $value ) === count( $expected ) && self::has_only_keys( $value, $expected );
	}
}
