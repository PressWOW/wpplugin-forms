<?php
/**
 * Request-scoped validation rule registry.
 *
 * @package PressWOW\Forms\Services\Validation
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Validation;

use LogicException;
use PressWOW\Forms\Services\Schema_Value_Guard;
use Throwable;

/** Validates and freezes semantic rule definitions for one registry instance. */
final class Validation_Rule_Registry {

	private const MAX_FORMULA_LENGTH = 4096;
	private const MAX_LENGTH_LIMIT   = 100000;
	private const ALL_FIELDS         = array( 'text', 'textarea', 'password', 'email', 'tel', 'url', 'number', 'date', 'time', 'decimal', 'currency', 'single-checkbox', 'multiple-checkboxes', 'radio-buttons', 'dropdown' );
	private const TEXT_FIELDS        = array( 'text', 'textarea', 'password' );
	private const NUMBER_FIELDS      = array( 'number', 'decimal', 'currency' );
	private const USERNAME_FIELDS    = array( 'text', 'email' );
	private const DEFINITION_KEYS    = array( 'type', 'label', 'description', 'supportedFields', 'singleton', 'mandatory', 'parameterSchema', 'compiler', 'defaultMessage', 'editor' );
	private const MANDATORY_BUILTINS = array(
		'email_format'    => array( 'email' ),
		'phone_format'    => array( 'tel' ),
		'url_format'      => array( 'url' ),
		'integer_format'  => array( 'number' ),
		'date_format'     => array( 'date' ),
		'time_format'     => array( 'time' ),
		'decimal_format'  => array( 'decimal' ),
		'currency_format' => array( 'currency' ),
	);

	/** @var array<string, array<string, mixed>> */
	private array $definitions = array();

	/** @var array<string, array<int, string>> */
	private array $trusted_builtins = array();

	/** @var array<string, array<string, mixed>>|null */
	private ?array $editor_definitions = null;

	private bool $freezing = false;
	private bool $frozen   = false;

	/** Register the request freeze point. */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'freeze' ), 5 );
	}

	/** Apply `pwforms_validation_rule_definitions` and freeze valid definitions. */
	public function freeze(): void {
		if ( $this->frozen || $this->freezing ) {
			return;
		}
		$this->freezing = true;
		$builtins       = $this->builtins();
		try {
			$filtered = apply_filters( 'pwforms_validation_rule_definitions', $builtins );
		} catch ( Throwable ) {
			$filtered = $builtins;
		}
		$this->definitions = $this->validate_filtered_map( $filtered, $builtins );
		$this->frozen      = true;
		$this->freezing    = false;
	}

	/** @return array<string, mixed>|null */
	public function get( string $type ): ?array {
		$this->assert_frozen();
		return $this->definitions[ $type ] ?? null;
	}

	/** @return array<string, array<string, mixed>> */
	public function all(): array {
		$this->assert_frozen();
		return $this->definitions;
	}

	/** @return array<string, array<string, mixed>> */
	public function editor_definitions(): array {
		$this->assert_frozen();
		if ( null === $this->editor_definitions ) {
			$this->editor_definitions = $this->build_editor_definitions( $this->definitions );
		}
		return $this->editor_definitions;
	}

	/** @return array<string, array<string, mixed>> */
	private function builtins(): array {
		$mk_schema    = static function ( array $props = array(), array $req = array(), ?array $disc = null ): array {
			$s = array(
				'properties'           => $props,
				'required'             => $req,
				'additionalProperties' => false,
			);
			if ( null !== $disc ) {
				$s['discriminator'] = $disc;
			}
			return $s;
		};
		$str_fmt      = static fn( string $fmt ): array => array(
			'type'   => 'string',
			'trim'   => true,
			'format' => $fmt,
		);
		$ed_param     = static fn( string $key, string $type, array $extra = array() ): array => array(
			'key'  => $key,
			'type' => $type,
		) + $extra;
		$mk_ed        = static fn( string $group, array $params = array() ): array => array(
			'group'      => $group,
			'parameters' => $params,
		);
		$formula_prop = array(
			'formula' => array(
				'type'             => 'string',
				'trim'             => true,
				'scrubInvalidUtf8' => true,
				'minCodePoints'    => 1,
				'maxCodePoints'    => self::MAX_FORMULA_LENGTH,
			),
		);
		$empty_schema = $mk_schema();
		$len_schema   = $mk_schema(
			array(
				'length' => array(
					'type'    => 'integer',
					'coerce'  => 'digit_string',
					'minimum' => 0,
					'maximum' => self::MAX_LENGTH_LIMIT,
				),
			),
			array( 'length' )
		);
		$dec_schema   = $mk_schema( array( 'value' => $str_fmt( 'canonical_decimal' ) ), array( 'value' ) );
		$equals_s     = $mk_schema(
			array(
				'fieldKey'        => $str_fmt( 'key' ),
				'caseInsensitive' => array(
					'type'    => 'boolean',
					'coerce'  => 'php_boolean',
					'default' => false,
				),
			),
			array( 'fieldKey' )
		);
		$bound_schema = static fn( string $fmt ): array => $mk_schema(
			array(
				'mode' => array(
					'type'    => 'string',
					'enum'    => array( 'fixed', 'formula' ),
					'default' => 'fixed',
				),
			),
			array(),
			array(
				'property' => 'mode',
				'mapping'  => array(
					'fixed'   => array(
						'properties' => array( 'value' => $str_fmt( $fmt ) ),
						'required'   => array( 'value' ),
					),
					'formula' => array(
						'properties' => $formula_prop,
						'required'   => array( 'formula' ),
					),
				),
			)
		);
		$std_empty    = $mk_ed( 'standard' );
		$mandatory_ed = $mk_ed( 'mandatory' );
		$len_ed       = $mk_ed(
			'standard',
			array(
				$ed_param(
					'length',
					'number',
					array(
						'min' => 0,
						'max' => self::MAX_LENGTH_LIMIT,
					)
				),
			)
		);
		$val_ed       = $mk_ed( 'standard', array( $ed_param( 'value', 'text' ) ) );
		$bound_ed     = static fn( string $vt ): array => $mk_ed( 'standard', array( $ed_param( 'mode', 'segmented', array( 'options' => array( 'fixed', 'formula' ) ) ), $ed_param( 'value', $vt ), $ed_param( 'formula', 'formula' ) ) );
		$bound_desc   = __( 'Use a fixed value or a restricted formula as an inclusive bound.', 'presswow-forms' );
		$mand_desc    = __( 'This check is required for the selected field type.', 'presswow-forms' );
		$never        = static fn(): bool => false;

		$specs = array(
			'required'                     => array( __( 'Required', 'presswow-forms' ), __( 'Require a value before the form can continue.', 'presswow-forms' ), self::ALL_FIELDS, true, $empty_schema, static fn(): string => __( 'This field is required.', 'presswow-forms' ), $std_empty ),
			'minimum_length'               => array( __( 'Minimum length', 'presswow-forms' ), __( 'Require at least the specified number of characters.', 'presswow-forms' ), self::TEXT_FIELDS, true, $len_schema, static fn(): string => __( 'This value is too short.', 'presswow-forms' ), $len_ed ),
			'maximum_length'               => array( __( 'Maximum length', 'presswow-forms' ), __( 'Limit the number of characters.', 'presswow-forms' ), self::TEXT_FIELDS, true, $len_schema, static fn(): string => __( 'This value is too long.', 'presswow-forms' ), $len_ed ),
			'minimum_value'                => array( __( 'Minimum value', 'presswow-forms' ), __( 'Require a value at or above the configured minimum.', 'presswow-forms' ), self::NUMBER_FIELDS, true, $dec_schema, static fn(): string => __( 'This value is below the minimum.', 'presswow-forms' ), $val_ed ),
			'maximum_value'                => array( __( 'Maximum value', 'presswow-forms' ), __( 'Require a value at or below the configured maximum.', 'presswow-forms' ), self::NUMBER_FIELDS, true, $dec_schema, static fn(): string => __( 'This value is above the maximum.', 'presswow-forms' ), $val_ed ),
			'minimum_date'                 => array( __( 'Minimum date', 'presswow-forms' ), $bound_desc, array( 'date' ), true, $bound_schema( 'date' ), static fn(): string => __( 'Choose a later date.', 'presswow-forms' ), $bound_ed( 'date' ) ),
			'maximum_date'                 => array( __( 'Maximum date', 'presswow-forms' ), $bound_desc, array( 'date' ), true, $bound_schema( 'date' ), static fn(): string => __( 'Choose an earlier date.', 'presswow-forms' ), $bound_ed( 'date' ) ),
			'minimum_time'                 => array( __( 'Minimum time', 'presswow-forms' ), $bound_desc, array( 'time' ), true, $bound_schema( 'time' ), static fn(): string => __( 'Choose a later time.', 'presswow-forms' ), $bound_ed( 'time' ) ),
			'maximum_time'                 => array( __( 'Maximum time', 'presswow-forms' ), $bound_desc, array( 'time' ), true, $bound_schema( 'time' ), static fn(): string => __( 'Choose an earlier time.', 'presswow-forms' ), $bound_ed( 'time' ) ),
			'equals_field'                 => array( __( 'Equals another field', 'presswow-forms' ), __( 'Compare this value with another field.', 'presswow-forms' ), self::ALL_FIELDS, true, $equals_s, static fn(): string => __( 'This value does not match.', 'presswow-forms' ), $mk_ed( 'standard', array( $ed_param( 'fieldKey', 'field' ), $ed_param( 'caseInsensitive', 'toggle' ) ) ) ),
			'wordpress_username_format'    => array( __( 'WordPress username format', 'presswow-forms' ), __( 'Require a username accepted by WordPress.', 'presswow-forms' ), self::USERNAME_FIELDS, true, $empty_schema, static fn(): string => __( 'Enter a valid WordPress username.', 'presswow-forms' ), $std_empty ),
			'wordpress_username_available' => array( __( 'Available WordPress username', 'presswow-forms' ), __( 'Require a username that is not already registered.', 'presswow-forms' ), self::USERNAME_FIELDS, true, $empty_schema, static fn(): string => __( 'This username is already registered.', 'presswow-forms' ), $std_empty ),
			'wordpress_email_available'    => array( __( 'Available WordPress email', 'presswow-forms' ), __( 'Require an email address that is not already registered.', 'presswow-forms' ), array( 'email' ), true, $empty_schema, static fn(): string => __( 'This email address is already registered.', 'presswow-forms' ), $std_empty ),
			'custom_formula'               => array( __( 'Custom formula', 'presswow-forms' ), __( 'Validate with a restricted Boolean formula.', 'presswow-forms' ), self::ALL_FIELDS, false, $mk_schema( $formula_prop, array( 'formula' ) ), static fn(): string => __( 'This value is invalid.', 'presswow-forms' ), $mk_ed( 'custom', array( $ed_param( 'formula', 'formula' ) ) ) ),
			'email_format'                 => array( __( 'Email format', 'presswow-forms' ), $mand_desc, array( 'email' ), true, $empty_schema, static fn(): string => __( 'Enter a valid email address.', 'presswow-forms' ), $mandatory_ed ),
			'phone_format'                 => array( __( 'Phone format', 'presswow-forms' ), $mand_desc, array( 'tel' ), true, $empty_schema, static fn(): string => __( 'Enter a valid phone number.', 'presswow-forms' ), $mandatory_ed ),
			'url_format'                   => array( __( 'Web address format', 'presswow-forms' ), $mand_desc, array( 'url' ), true, $empty_schema, static fn(): string => __( 'Enter a valid web address.', 'presswow-forms' ), $mandatory_ed ),
			'integer_format'               => array( __( 'Integer format', 'presswow-forms' ), $mand_desc, array( 'number' ), true, $empty_schema, static fn(): string => __( 'Enter a valid integer.', 'presswow-forms' ), $mandatory_ed ),
			'date_format'                  => array( __( 'Date format', 'presswow-forms' ), $mand_desc, array( 'date' ), true, $empty_schema, static fn(): string => __( 'Enter a valid date.', 'presswow-forms' ), $mandatory_ed ),
			'time_format'                  => array( __( 'Time format', 'presswow-forms' ), $mand_desc, array( 'time' ), true, $empty_schema, static fn(): string => __( 'Enter a valid time.', 'presswow-forms' ), $mandatory_ed ),
			'decimal_format'               => array( __( 'Decimal format', 'presswow-forms' ), $mand_desc, array( 'decimal' ), true, $empty_schema, static fn(): string => __( 'Enter a valid decimal value.', 'presswow-forms' ), $mandatory_ed ),
			'currency_format'              => array( __( 'Currency amount format', 'presswow-forms' ), $mand_desc, array( 'currency' ), true, $empty_schema, static fn(): string => __( 'Enter a valid currency amount.', 'presswow-forms' ), $mandatory_ed ),
		);

		$indexed = array();
		foreach ( $specs as $type => [ $label, $desc, $fields, $singleton, $schema, $default_message, $editor ] ) {
			$mand_field       = self::MANDATORY_BUILTINS[ $type ][0] ?? null;
			$indexed[ $type ] = array(
				'type'            => $type,
				'label'           => $label,
				'description'     => $desc,
				'supportedFields' => $fields,
				'singleton'       => $singleton,
				'mandatory'       => null !== $mand_field ? static fn( array $field ): bool => self::field_type( $field ) === $mand_field : $never,
				'parameterSchema' => $schema,
				'compiler'        => $type,
				'defaultMessage'  => $default_message,
				'editor'          => $editor,
			);
		}
		return $indexed;
	}

	/**
	 * @param mixed                               $filtered Filtered registry candidate.
	 * @param array<string, array<string, mixed>> $builtins Built-in definitions.
	 * @return array<string, array<string, mixed>>
	 */
	private function validate_filtered_map( mixed $filtered, array $builtins ): array {
		if ( ! is_array( $filtered ) ) {
			return array();
		}
		$valid = array();
		foreach ( $filtered as $type => $definition ) {
			if ( ! is_string( $type ) || ! is_array( $definition ) ) {
				continue;
			}
			if ( isset( $builtins[ $type ] ) && $definition === $builtins[ $type ] ) {
				$valid[ $type ]                  = $definition;
				$this->trusted_builtins[ $type ] = self::MANDATORY_BUILTINS[ $type ] ?? array();
			} elseif ( $this->valid_definition( $type, $definition ) ) {
				$valid[ $type ] = $definition;
			}
		}
		return $valid;
	}

	/** @param array<string, mixed> $definition Definition candidate. */
	private function valid_definition( string $type, array $definition ): bool {
		if (
			count( self::DEFINITION_KEYS ) !== count( $definition )
			|| array() !== array_diff( self::DEFINITION_KEYS, array_keys( $definition ) )
			|| $type !== $definition['type']
			|| ! self::valid_slug( $type )
			|| ! is_string( $definition['label'] ) || '' === trim( $definition['label'] )
			|| ! is_string( $definition['description'] )
			|| ! self::valid_string_list( $definition['supportedFields'] )
			|| ! is_bool( $definition['singleton'] )
			|| ! is_callable( $definition['mandatory'] )
			|| ! is_array( $definition['parameterSchema'] ) || ! Validation_Parameter_Schema::is_valid( $definition['parameterSchema'] )
			|| ! is_string( $definition['compiler'] ) || ! self::valid_slug( $definition['compiler'] )
			|| ! is_callable( $definition['defaultMessage'] )
			|| ! is_array( $definition['editor'] ) || ! Schema_Value_Guard::is_json_safe( $definition['editor'], 0, 20 )
		) {
			return false;
		}
		return $definition['singleton'] || array() === $this->evaluate_mandatory_fields( $definition );
	}

	/**
	 * @param array<string, mixed> $definition Rule definition.
	 * @return array<int, string>|null
	 */
	private function evaluate_mandatory_fields( array $definition ): ?array {
		$mandatory = array();
		foreach ( $definition['supportedFields'] as $field_type ) {
			try {
				$result = ( $definition['mandatory'] )(
					array(
						'inputType' => $field_type,
						'type'      => $field_type,
					)
				);
			} catch ( Throwable ) {
				return null;
			}
			if ( ! is_bool( $result ) ) {
				return null;
			}
			if ( $result ) {
				$mandatory[] = $field_type;
			}
		}
		return $mandatory;
	}

	/**
	 * @param array<string, array<string, mixed>> $definitions Frozen definitions.
	 * @return array<string, array<string, mixed>>
	 */
	private function build_editor_definitions( array $definitions ): array {
		$editor_definitions = array();
		foreach ( $definitions as $type => $definition ) {
			try {
				$message = ( $definition['defaultMessage'] )();
			} catch ( Throwable ) {
				continue;
			}
			if ( ! is_string( $message ) ) {
				continue;
			}

			$trusted       = array_key_exists( $type, $this->trusted_builtins );
			$mandatory_for = $trusted ? $this->trusted_builtins[ $type ] : $this->evaluate_mandatory_fields( $definition );
			if ( null === $mandatory_for || ( array() !== $mandatory_for && ! $definition['singleton'] ) ) {
				continue;
			}

			$editor_definition = array(
				'type'            => $type,
				'label'           => $definition['label'],
				'description'     => $definition['description'],
				'supportedFields' => array_values( $definition['supportedFields'] ),
				'singleton'       => $definition['singleton'],
				'mandatoryFor'    => $mandatory_for,
				'parameterSchema' => $definition['parameterSchema'],
				'compiler'        => $definition['compiler'],
				'defaultMessage'  => self::sanitize_message( $message ),
				'editor'          => $definition['editor'],
			);
			if ( array() !== $mandatory_for ) {
				$editor_definition['mandatoryId'] = Validation_Rule_Schema::mandatory_id( $type );
			}
			if ( $trusted || Schema_Value_Guard::is_json_safe( $editor_definition, 0, 20 ) ) {
				$editor_definitions[ $type ] = $editor_definition;
			}
		}
		return $editor_definitions;
	}

	private function assert_frozen(): void {
		if ( ! $this->frozen ) {
			throw new LogicException( 'The validation rule registry has not been frozen.' );
		}
	}

	/** @param array<string, mixed> $field Field descriptor. */
	public static function field_type( array $field ): string {
		$input_type = is_string( $field['inputType'] ?? null ) ? sanitize_key( $field['inputType'] ) : '';
		if ( '' !== $input_type ) {
			return $input_type;
		}
		$type = is_string( $field['type'] ?? null ) ? sanitize_key( $field['type'] ) : '';
		return 'textfield' === $type ? 'text' : $type;
	}

	public static function sanitize_message( string $message ): string {
		return self::limit_code_points( self::sanitize_plain_text( $message ), 500 );
	}

	public static function sanitize_plain_text( string $value, bool $keep_newlines = false ): string {
		if ( '' === $value ) {
			return '';
		}
		if ( ctype_print( $value ) ) {
			if ( ! str_contains( $value, '<' ) && ! str_contains( $value, '%' ) && ( $keep_newlines || ! str_contains( $value, '  ' ) ) ) {
				return trim( $value );
			}
		} else {
			$value = wp_check_invalid_utf8( $value, true );
		}
		if ( str_contains( $value, '<' ) ) {
			$value = self::strip_message_markup( $value );
		}
		$value = trim( $keep_newlines ? $value : ( preg_replace( '/[\r\n\t ]+/', ' ', $value ) ?? '' ) );
		if ( str_contains( $value, '%' ) ) {
			$removed = false;
			while ( 1 === preg_match( '/%[a-f0-9]{2}/i', $value ) ) {
				$value   = preg_replace( '/%[a-f0-9]{2}/i', '', $value ) ?? '';
				$removed = true;
			}
			if ( $removed ) {
				$value = trim( preg_replace( '/ +/', ' ', $value ) ?? '' );
			}
		}
		return $value;
	}

	private static function strip_message_markup( string $message ): string {
		$output = '';
		$cursor = 0;
		$length = strlen( $message );
		while ( $cursor < $length ) {
			$lt = strpos( $message, '<', $cursor );
			if ( false === $lt ) {
				return $output . substr( $message, $cursor );
			}
			$output .= substr( $message, $cursor, $lt - $cursor );

			if ( '<!--' === substr( $message, $lt, 4 ) ) {
				$end = strpos( $message, '-->', $lt + 4 );
				if ( false === $end ) {
					return $output . self::escape_message_html( substr( $message, $lt ) );
				}
				$cursor = $end + 3;
				continue;
			}
			$candidate = substr( $message, $lt );
			if ( 1 !== preg_match( '/^(?:<\/?[A-Za-z]|<![A-Za-z]|<\?)/', $candidate ) ) {
				$output .= '&lt;';
				$cursor  = $lt + 1;
				continue;
			}
			$quote   = '';
			$tag_end = null;
			for ( $i = $lt + 1; $i < $length; ++$i ) {
				$ch = $message[ $i ];
				if ( '' !== $quote ) {
					if ( $ch === $quote ) {
						$quote = '';
					}
				} elseif ( '"' === $ch || "'" === $ch ) {
					$quote = $ch;
				} elseif ( '>' === $ch ) {
					$tag_end = $i;
					break;
				}
			}
			if ( null === $tag_end ) {
				return $output . self::escape_message_html( $candidate );
			}
			$name = 1 === preg_match( '/^<([A-Za-z][A-Za-z0-9:-]*)\b/', substr( $message, $lt, $tag_end - $lt + 1 ), $m ) ? strtolower( $m[1] ) : '';
			if ( 'script' === $name || 'style' === $name ) {
				$close_pos = stripos( $message, '</' . $name . '>', $tag_end + 1 );
				if ( false !== $close_pos ) {
					$cursor = $close_pos + strlen( $name ) + 3;
					continue;
				}
			}
			$cursor = $tag_end + 1;
		}
		return $output;
	}

	private static function escape_message_html( string $value ): string {
		return strtr(
			wp_kses_normalize_entities( $value ),
			array(
				'<' => '&lt;',
				'>' => '&gt;',
				'"' => '&quot;',
				"'" => '&#039;',
			)
		);
	}

	private static function valid_slug( string $value ): bool {
		return 1 === preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $value );
	}

	private static function valid_string_list( mixed $value ): bool {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || array() === $value ) {
			return false;
		}
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) || ! self::valid_slug( $item ) ) {
				return false;
			}
		}
		return count( $value ) === count( array_unique( $value ) );
	}

	/** @internal Shared by validation schema normalization. */
	public static function limit_code_points( string $value, int $maximum ): string {
		return strlen( $value ) <= $maximum ? $value : mb_substr( $value, 0, $maximum, 'UTF-8' );
	}
}
