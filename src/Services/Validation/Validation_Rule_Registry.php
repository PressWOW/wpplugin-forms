<?php
/**
 * Request-scoped validation rule registry.
 *
 * @package PressWOW\Forms\Services\Validation
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Validation;

use LogicException;
use Throwable;

/**
 * Validates and freezes semantic rule definitions for one registry instance.
 */
final class Validation_Rule_Registry {

	private const MAX_FORMULA_LENGTH = 4096;
	private const MAX_LENGTH_LIMIT   = 100000;

	/** @var array<string, array<string, mixed>> */
	private array $definitions = array();

	/** @var array<string, array<string, mixed>>|null */
	private ?array $editor_definitions = null;

	private bool $freezing = false;
	private bool $frozen   = false;

	/**
	 * Register the request freeze point.
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'freeze' ), 5 );
	}

	/**
	 * Apply the public registration filter and freeze valid definitions.
	 *
	 * Extensions may add or replace definitions through
	 * `pwforms_validation_rule_definitions`. Each map key must match the
	 * definition's `type`; invalid entries are isolated and omitted.
	 */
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

		$this->definitions = $this->validate_filtered_map( $filtered );
		$this->frozen      = true;
		$this->freezing    = false;
	}

	/**
	 * Get one frozen definition.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get( string $type ): ?array {
		$this->assert_frozen();

		return $this->definitions[ $type ] ?? null;
	}

	/**
	 * Get all frozen definitions in registration order.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function all(): array {
		$this->assert_frozen();

		return $this->definitions;
	}

	/**
	 * Get JSON-safe editor definitions in registration order.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function editor_definitions(): array {
		$this->assert_frozen();

		if ( null === $this->editor_definitions ) {
			$this->editor_definitions = $this->build_editor_definitions( $this->definitions );
		}

		return $this->editor_definitions;
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function builtins(): array {
		$all_fields      = array(
			'text',
			'textarea',
			'password',
			'email',
			'tel',
			'url',
			'number',
			'date',
			'time',
			'decimal',
			'currency',
			'single-checkbox',
			'multiple-checkboxes',
			'radio-buttons',
			'dropdown',
		);
		$text_fields     = array( 'text', 'textarea', 'password' );
		$number_fields   = array( 'number', 'decimal', 'currency' );
		$username_fields = array( 'text', 'email' );
		$never           = static fn(): bool => false;

		$definitions = array(
			$this->definition(
				'required',
				__( 'Required', 'presswow-forms' ),
				__( 'Require a value before the form can continue.', 'presswow-forms' ),
				$all_fields,
				true,
				$never,
				$this->empty_parameter_schema(),
				'required',
				static fn(): string => __( 'This field is required.', 'presswow-forms' ),
				array(
					'group'      => 'standard',
					'parameters' => array(),
				)
			),
			$this->definition(
				'minimum_length',
				__( 'Minimum length', 'presswow-forms' ),
				__( 'Require at least the specified number of characters.', 'presswow-forms' ),
				$text_fields,
				true,
				$never,
				$this->length_parameter_schema(),
				'minimum_length',
				static fn(): string => __( 'This value is too short.', 'presswow-forms' ),
				$this->number_editor( 'length', 0, self::MAX_LENGTH_LIMIT )
			),
			$this->definition(
				'maximum_length',
				__( 'Maximum length', 'presswow-forms' ),
				__( 'Limit the number of characters.', 'presswow-forms' ),
				$text_fields,
				true,
				$never,
				$this->length_parameter_schema(),
				'maximum_length',
				static fn(): string => __( 'This value is too long.', 'presswow-forms' ),
				$this->number_editor( 'length', 0, self::MAX_LENGTH_LIMIT )
			),
			$this->definition(
				'minimum_value',
				__( 'Minimum value', 'presswow-forms' ),
				__( 'Require a value at or above the configured minimum.', 'presswow-forms' ),
				$number_fields,
				true,
				$never,
				$this->decimal_parameter_schema(),
				'minimum_value',
				static fn(): string => __( 'This value is below the minimum.', 'presswow-forms' ),
				$this->text_editor( 'value' )
			),
			$this->definition(
				'maximum_value',
				__( 'Maximum value', 'presswow-forms' ),
				__( 'Require a value at or below the configured maximum.', 'presswow-forms' ),
				$number_fields,
				true,
				$never,
				$this->decimal_parameter_schema(),
				'maximum_value',
				static fn(): string => __( 'This value is above the maximum.', 'presswow-forms' ),
				$this->text_editor( 'value' )
			),
			$this->bound_definition( 'minimum_date', __( 'Minimum date', 'presswow-forms' ), 'date', 'date', static fn(): string => __( 'Choose a later date.', 'presswow-forms' ) ),
			$this->bound_definition( 'maximum_date', __( 'Maximum date', 'presswow-forms' ), 'date', 'date', static fn(): string => __( 'Choose an earlier date.', 'presswow-forms' ) ),
			$this->bound_definition( 'minimum_time', __( 'Minimum time', 'presswow-forms' ), 'time', 'time', static fn(): string => __( 'Choose a later time.', 'presswow-forms' ) ),
			$this->bound_definition( 'maximum_time', __( 'Maximum time', 'presswow-forms' ), 'time', 'time', static fn(): string => __( 'Choose an earlier time.', 'presswow-forms' ) ),
			$this->definition(
				'equals_field',
				__( 'Equals another field', 'presswow-forms' ),
				__( 'Compare this value with another field.', 'presswow-forms' ),
				$all_fields,
				true,
				$never,
				$this->equals_parameter_schema(),
				'equals_field',
				static fn(): string => __( 'This value does not match.', 'presswow-forms' ),
				array(
					'group'      => 'standard',
					'parameters' => array(
						array(
							'key'  => 'fieldKey',
							'type' => 'field',
						),
						array(
							'key'  => 'caseInsensitive',
							'type' => 'toggle',
						),
					),
				)
			),
			$this->definition(
				'wordpress_username_format',
				__( 'WordPress username format', 'presswow-forms' ),
				__( 'Require a username accepted by WordPress.', 'presswow-forms' ),
				$username_fields,
				true,
				$never,
				$this->empty_parameter_schema(),
				'wordpress_username_format',
				static fn(): string => __( 'Enter a valid WordPress username.', 'presswow-forms' ),
				array(
					'group'      => 'standard',
					'parameters' => array(),
				)
			),
			$this->definition(
				'wordpress_username_available',
				__( 'Available WordPress username', 'presswow-forms' ),
				__( 'Require a username that is not already registered.', 'presswow-forms' ),
				$username_fields,
				true,
				$never,
				$this->empty_parameter_schema(),
				'wordpress_username_available',
				static fn(): string => __( 'This username is already registered.', 'presswow-forms' ),
				array(
					'group'      => 'standard',
					'parameters' => array(),
				)
			),
			$this->definition(
				'wordpress_email_available',
				__( 'Available WordPress email', 'presswow-forms' ),
				__( 'Require an email address that is not already registered.', 'presswow-forms' ),
				array( 'email' ),
				true,
				$never,
				$this->empty_parameter_schema(),
				'wordpress_email_available',
				static fn(): string => __( 'This email address is already registered.', 'presswow-forms' ),
				array(
					'group'      => 'standard',
					'parameters' => array(),
				)
			),
			$this->definition(
				'custom_formula',
				__( 'Custom formula', 'presswow-forms' ),
				__( 'Validate with a restricted Boolean formula.', 'presswow-forms' ),
				$all_fields,
				false,
				$never,
				$this->formula_parameter_schema(),
				'custom_formula',
				static fn(): string => __( 'This value is invalid.', 'presswow-forms' ),
				array(
					'group'      => 'custom',
					'parameters' => array(
						array(
							'key'  => 'formula',
							'type' => 'formula',
						),
					),
				)
			),
		);

		$mandatory = array(
			'email_format'    => array( 'email', __( 'Email format', 'presswow-forms' ), static fn(): string => __( 'Enter a valid email address.', 'presswow-forms' ) ),
			'phone_format'    => array( 'tel', __( 'Phone format', 'presswow-forms' ), static fn(): string => __( 'Enter a valid phone number.', 'presswow-forms' ) ),
			'url_format'      => array( 'url', __( 'Web address format', 'presswow-forms' ), static fn(): string => __( 'Enter a valid web address.', 'presswow-forms' ) ),
			'integer_format'  => array( 'number', __( 'Integer format', 'presswow-forms' ), static fn(): string => __( 'Enter a valid integer.', 'presswow-forms' ) ),
			'date_format'     => array( 'date', __( 'Date format', 'presswow-forms' ), static fn(): string => __( 'Enter a valid date.', 'presswow-forms' ) ),
			'time_format'     => array( 'time', __( 'Time format', 'presswow-forms' ), static fn(): string => __( 'Enter a valid time.', 'presswow-forms' ) ),
			'decimal_format'  => array( 'decimal', __( 'Decimal format', 'presswow-forms' ), static fn(): string => __( 'Enter a valid decimal value.', 'presswow-forms' ) ),
			'currency_format' => array( 'currency', __( 'Currency amount format', 'presswow-forms' ), static fn(): string => __( 'Enter a valid currency amount.', 'presswow-forms' ) ),
		);

		foreach ( $mandatory as $type => [ $input_type, $label, $default_message ] ) {
			$definitions[] = $this->definition(
				$type,
				$label,
				__( 'This check is required for the selected field type.', 'presswow-forms' ),
				array( $input_type ),
				true,
				static fn( array $field ): bool => self::field_type( $field ) === $input_type,
				$this->empty_parameter_schema(),
				$type,
				$default_message,
				array(
					'group'      => 'mandatory',
					'parameters' => array(),
				)
			);
		}

		$indexed = array();
		foreach ( $definitions as $definition ) {
			$indexed[ $definition['type'] ] = $definition;
		}

		return $indexed;
	}

	/**
	 * @param array<int, string> $supported_fields Supported field identities.
	 * @param callable           $mandatory        Mandatory predicate.
	 * @param array<string,mixed> $parameter_schema JSON-safe parameter sanitizer schema.
	 * @param callable           $default_message Default translated message callback.
	 * @param array<string,mixed> $editor          JSON-safe editor metadata.
	 * @return array<string, mixed>
	 */
	private function definition(
		string $type,
		string $label,
		string $description,
		array $supported_fields,
		bool $singleton,
		callable $mandatory,
		array $parameter_schema,
		string $compiler,
		callable $default_message,
		array $editor
	): array {
		return array(
			'type'            => $type,
			'label'           => $label,
			'description'     => $description,
			'supportedFields' => $supported_fields,
			'singleton'       => $singleton,
			'mandatory'       => $mandatory,
			'parameterSchema' => $parameter_schema,
			'compiler'        => $compiler,
			'defaultMessage'  => $default_message,
			'editor'          => $editor,
		);
	}

	/** @return array<string, mixed> */
	private function bound_definition( string $type, string $label, string $field_type, string $value_type, callable $default_message ): array {
		return $this->definition(
			$type,
			$label,
			__( 'Use a fixed value or a restricted formula as an inclusive bound.', 'presswow-forms' ),
			array( $field_type ),
			true,
			static fn(): bool => false,
			$this->bound_parameter_schema( $value_type ),
			$type,
			$default_message,
			array(
				'group'      => 'standard',
				'parameters' => array(
					array(
						'key'     => 'mode',
						'type'    => 'segmented',
						'options' => array( 'fixed', 'formula' ),
					),
					array(
						'key'  => 'value',
						'type' => $value_type,
					),
					array(
						'key'  => 'formula',
						'type' => 'formula',
					),
				),
			)
		);
	}

	/** @return array<string, mixed> */
	private function number_editor( string $key, int $minimum, int $maximum ): array {
		return array(
			'group'      => 'standard',
			'parameters' => array(
				array(
					'key'  => $key,
					'type' => 'number',
					'min'  => $minimum,
					'max'  => $maximum,
				),
			),
		);
	}

	/** @return array<string, mixed> */
	private function text_editor( string $key ): array {
		return array(
			'group'      => 'standard',
			'parameters' => array(
				array(
					'key'  => $key,
					'type' => 'text',
				),
			),
		);
	}

	/** @return array<string, mixed> */
	private function empty_parameter_schema(): array {
		return array(
			'properties'           => array(),
			'required'             => array(),
			'additionalProperties' => false,
		);
	}

	/** @return array<string, mixed> */
	private function length_parameter_schema(): array {
		return array(
			'properties'           => array(
				'length' => array(
					'type'    => 'integer',
					'coerce'  => 'digit_string',
					'minimum' => 0,
					'maximum' => self::MAX_LENGTH_LIMIT,
				),
			),
			'required'             => array( 'length' ),
			'additionalProperties' => false,
		);
	}

	/** @return array<string, mixed> */
	private function decimal_parameter_schema(): array {
		return array(
			'properties'           => array(
				'value' => array(
					'type'   => 'string',
					'trim'   => true,
					'format' => 'canonical_decimal',
				),
			),
			'required'             => array( 'value' ),
			'additionalProperties' => false,
		);
	}

	/** @return array<string, mixed> */
	private function equals_parameter_schema(): array {
		return array(
			'properties'           => array(
				'fieldKey'        => array(
					'type'   => 'string',
					'trim'   => true,
					'format' => 'key',
				),
				'caseInsensitive' => array(
					'type'    => 'boolean',
					'coerce'  => 'php_boolean',
					'default' => false,
				),
			),
			'required'             => array( 'fieldKey' ),
			'additionalProperties' => false,
		);
	}

	/** @return array<string, mixed> */
	private function formula_parameter_schema(): array {
		return array(
			'properties'           => array(
				'formula' => array(
					'type'             => 'string',
					'trim'             => true,
					'scrubInvalidUtf8' => true,
					'minCodePoints'    => 1,
					'maxCodePoints'    => self::MAX_FORMULA_LENGTH,
				),
			),
			'required'             => array( 'formula' ),
			'additionalProperties' => false,
		);
	}

	/** @return array<string, mixed> */
	private function bound_parameter_schema( string $value_type ): array {
		$value_schema = array(
			'type'   => 'string',
			'trim'   => true,
			'format' => $value_type,
		);

		return array(
			'properties'           => array(
				'mode' => array(
					'type'    => 'string',
					'enum'    => array( 'fixed', 'formula' ),
					'default' => 'fixed',
				),
			),
			'required'             => array(),
			'additionalProperties' => false,
			'discriminator'        => array(
				'property' => 'mode',
				'mapping'  => array(
					'fixed'   => array(
						'properties' => array( 'value' => $value_schema ),
						'required'   => array( 'value' ),
					),
					'formula' => array(
						'properties' => $this->formula_parameter_schema()['properties'],
						'required'   => array( 'formula' ),
					),
				),
			),
		);
	}

	/**
	 * @param mixed $filtered Filtered registry candidate.
	 * @return array<string, array<string, mixed>>
	 */
	private function validate_filtered_map( mixed $filtered ): array {
		if ( ! is_array( $filtered ) ) {
			return array();
		}

		$valid = array();
		foreach ( $filtered as $type => $definition ) {
			if ( ! is_string( $type ) || ! is_array( $definition ) || ! $this->valid_definition( $type, $definition ) ) {
				continue;
			}
			$valid[ $type ] = $definition;
		}

		return $valid;
	}

	/** @param array<string, mixed> $definition Definition candidate. */
	private function valid_definition( string $type, array $definition ): bool {
		$required_keys = array(
			'type',
			'label',
			'description',
			'supportedFields',
			'singleton',
			'mandatory',
			'parameterSchema',
			'compiler',
			'defaultMessage',
			'editor',
		);
		if (
			count( $required_keys ) !== count( $definition ) ||
			array() !== array_diff( $required_keys, array_keys( $definition ) )
		) {
			return false;
		}

		if (
			! (
				$type === $definition['type']
				&& self::valid_slug( $type )
				&& is_string( $definition['label'] )
				&& '' !== trim( $definition['label'] )
				&& is_string( $definition['description'] )
				&& self::valid_string_list( $definition['supportedFields'] )
				&& is_bool( $definition['singleton'] )
				&& is_callable( $definition['mandatory'] )
				&& is_array( $definition['parameterSchema'] )
				&& Validation_Parameter_Schema::is_valid( $definition['parameterSchema'] )
				&& is_string( $definition['compiler'] )
				&& self::valid_slug( $definition['compiler'] )
				&& is_callable( $definition['defaultMessage'] )
				&& is_array( $definition['editor'] )
				&& self::is_json_safe( $definition['editor'] )
			)
		) {
			return false;
		}

		// Non-singleton rules can repeat across a field, so they may never claim
		// mandatory status on any supported field (which relies on singleton slots).
		if ( ! $definition['singleton'] ) {
			foreach ( $definition['supportedFields'] as $field_type ) {
				try {
					$is_mandatory = ( $definition['mandatory'] )(
						array(
							'inputType' => $field_type,
							'type'      => $field_type,
						)
					);
				} catch ( Throwable ) {
					return false;
				}
				if ( ! is_bool( $is_mandatory ) || $is_mandatory ) {
					return false;
				}
			}
		}

		return true;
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

			$mandatory_for   = array();
			$mandatory_valid = true;
			foreach ( $definition['supportedFields'] as $field_type ) {
				try {
					$is_mandatory = ( $definition['mandatory'] )(
						array(
							'inputType' => $field_type,
							'type'      => $field_type,
						)
					);
					if ( ! is_bool( $is_mandatory ) ) {
						$mandatory_valid = false;
						break;
					}
					if ( $is_mandatory ) {
						$mandatory_for[] = $field_type;
					}
				} catch ( Throwable ) {
					$mandatory_valid = false;
					break;
				}
			}
			if ( ! $mandatory_valid ) {
				continue;
			}
			if ( array() !== $mandatory_for && ! $definition['singleton'] ) {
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

			if ( self::is_json_safe( $editor_definition ) ) {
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
		$value = self::strip_message_markup( wp_check_invalid_utf8( $value, true ) );
		if ( ! $keep_newlines ) {
			$value = preg_replace( '/[\r\n\t ]+/', ' ', $value ) ?? '';
		}
		$value = trim( $value );

		$removed_percent_octet = false;
		while ( 1 === preg_match( '/%[a-f0-9]{2}/i', $value, $match ) ) {
			$value                 = str_replace( $match[0], '', $value );
			$removed_percent_octet = true;
		}
		if ( $removed_percent_octet ) {
			$value = trim( preg_replace( '/ +/', ' ', $value ) ?? '' );
		}

		return $value;
	}

	private static function strip_message_markup( string $message ): string {
		$output = '';
		$cursor = 0;
		$length = strlen( $message );
		while ( $cursor < $length ) {
			$less_than = strpos( $message, '<', $cursor );
			if ( false === $less_than ) {
				return $output . substr( $message, $cursor );
			}
			$output .= substr( $message, $cursor, $less_than - $cursor );

			if ( '<!--' === substr( $message, $less_than, 4 ) ) {
				$comment_end = strpos( $message, '-->', $less_than + 4 );
				if ( false === $comment_end ) {
					return $output . self::escape_message_html( substr( $message, $less_than ) );
				}
				$cursor = $comment_end + 3;
				continue;
			}

			$candidate = substr( $message, $less_than );
			if ( 1 !== preg_match( '/^(?:<\/?[A-Za-z]|<![A-Za-z]|<\?)/', $candidate ) ) {
				$output .= '&lt;';
				$cursor  = $less_than + 1;
				continue;
			}

			$tag_end = self::message_tag_end( $message, $less_than );
			if ( null === $tag_end ) {
				return $output . self::escape_message_html( $candidate );
			}

			$tag  = substr( $message, $less_than, $tag_end - $less_than + 1 );
			$name = 1 === preg_match( '/^<([A-Za-z][A-Za-z0-9:-]*)\b/', $tag, $match ) ? strtolower( $match[1] ) : '';
			if ( 'script' === $name || 'style' === $name ) {
				$closing_tag   = '</' . $name . '>';
				$closing_start = stripos( $message, $closing_tag, $tag_end + 1 );
				if ( false !== $closing_start ) {
					$cursor = $closing_start + strlen( $closing_tag );
					continue;
				}
			}

			$cursor = $tag_end + 1;
		}

		return $output;
	}

	private static function message_tag_end( string $message, int $start ): ?int {
		$quote  = '';
		$length = strlen( $message );
		for ( $index = $start + 1; $index < $length; ++$index ) {
			$character = $message[ $index ];
			if ( '' !== $quote ) {
				if ( $character === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( '"' === $character || "'" === $character ) {
				$quote = $character;
			} elseif ( '>' === $character ) {
				return $index;
			}
		}

		return null;
	}

	private static function escape_message_html( string $value ): string {
		$value = wp_kses_normalize_entities( $value );

		return strtr(
			$value,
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

	private static function is_json_safe( mixed $value, int $depth = 0 ): bool {
		if ( $depth > 20 || is_resource( $value ) || is_object( $value ) ) {
			return false;
		}
		if ( null === $value || is_bool( $value ) || is_int( $value ) || is_string( $value ) ) {
			return true;
		}
		if ( is_float( $value ) ) {
			return is_finite( $value );
		}
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $item ) {
			if ( ! self::is_json_safe( $item, $depth + 1 ) ) {
				return false;
			}
		}

		return true;
	}

	/** @internal Shared by validation schema normalization. */
	public static function limit_code_points( string $value, int $maximum ): string {
		return mb_substr( $value, 0, $maximum, 'UTF-8' );
	}
}
