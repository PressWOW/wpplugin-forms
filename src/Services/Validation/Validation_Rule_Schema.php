<?php
/**
 * Validation rule schema normalization.
 *
 * @package PressWOW\Forms\Services\Validation
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Validation;

use Throwable;

/**
 * Normalizes semantic validation rules and restores mandatory rules.
 */
final class Validation_Rule_Schema {

	private const MAX_RULES               = 20;
	private const MAX_INPUT_RULES         = 1000;
	private const BUILTIN_MANDATORY_TYPES = array(
		'email_format',
		'phone_format',
		'url_format',
		'integer_format',
		'date_format',
		'time_format',
		'decimal_format',
		'currency_format',
	);

	public function __construct( private Validation_Rule_Registry $registry ) {}

	/**
	 * Normalize one field's validation rules.
	 *
	 * @param array<string, mixed> $field Field schema or block attributes.
	 * @return array<int, array<string, mixed>>
	 */
	public function normalize( array $field ): array {
		$definitions     = $this->registry->all();
		$mandatory_types = $this->mandatory_types( $definitions, $field );
		$mandatory_ids   = array_fill_keys( $mandatory_types, true );
		$optional_limit  = max( 0, self::MAX_RULES - count( $mandatory_types ) );
		$raw_rules       = is_array( $field['validationRules'] ?? null )
			? array_slice( $field['validationRules'], 0, self::MAX_INPUT_RULES )
			: array();
		$field_type      = Validation_Rule_Registry::field_type( $field );
		$seen_singletons = array();
		$seen_ids        = array();
		$normalized      = array();
		$found_mandatory = array();

		foreach ( $raw_rules as $entry ) {
			$type       = $this->entry_type( $entry );
			$definition = $definitions[ $type ] ?? null;

			if ( is_array( $definition ) && (bool) $definition['singleton'] ) {
				if ( isset( $seen_singletons[ $type ] ) ) {
					continue;
				}
				$seen_singletons[ $type ] = true;
			}

			$is_mandatory = isset( $mandatory_ids[ $type ] );
			if ( $is_mandatory ) {
				$found_mandatory[ $type ] = true;
			}

			$rule         = $this->normalize_entry(
				$entry,
				$type,
				$definition,
				$field_type,
				$is_mandatory,
				$seen_ids
			);
			$normalized[] = array(
				'mandatory' => $is_mandatory,
				'rule'      => $rule,
			);
		}

		$restored = array();
		foreach ( $mandatory_types as $type ) {
			if ( isset( $found_mandatory[ $type ] ) ) {
				continue;
			}
			$definition = $definitions[ $type ];
			$restored[] = array(
				'mandatory' => true,
				'rule'      => $this->valid_rule(
					$this->mandatory_id( $type ),
					$type,
					array(),
					'default',
					'',
					$definition,
					true
				),
			);
		}

		$items          = array_merge( $restored, $normalized );
		$result         = array();
		$optional_count = 0;
		foreach ( $items as $item ) {
			if ( ! $item['mandatory'] ) {
				if ( $optional_count >= $optional_limit ) {
					continue;
				}
				++$optional_count;
			}
			$result[] = $item['rule'];
		}

		return array_slice( $result, 0, self::MAX_RULES );
	}

	/**
	 * @param array<string, array<string, mixed>> $definitions Frozen definitions.
	 * @param array<string, mixed>                $field       Field descriptor.
	 * @return array<int, string>
	 */
	private function mandatory_types( array $definitions, array $field ): array {
		$mandatory  = array();
		$field_type = Validation_Rule_Registry::field_type( $field );
		foreach ( $definitions as $type => $definition ) {
			if ( ! in_array( $field_type, $definition['supportedFields'], true ) ) {
				continue;
			}
			try {
				$is_mandatory = ( $definition['mandatory'] )( $field );
			} catch ( Throwable ) {
				$is_mandatory = false;
			}
			if ( true === $is_mandatory ) {
				$mandatory[] = $type;
			}
		}

		return array_slice( $mandatory, 0, self::MAX_RULES );
	}

	/**
	 * @param mixed                    $entry          Raw authored entry.
	 * @param array<string,mixed>|null $definition     Known definition.
	 * @param array<string,bool>       $seen_ids       Case-insensitive set of normalized rule IDs.
	 * @return array<string, mixed>
	 */
	private function normalize_entry(
		mixed $entry,
		string $type,
		?array $definition,
		string $field_type,
		bool $is_mandatory,
		array &$seen_ids
	): array {
		$id = is_array( $entry ) && is_string( $entry['id'] ?? null )
			? $this->limit_plain_text( trim( $entry['id'] ), 100 )
			: '';
		if ( $is_mandatory ) {
			$id = $this->mandatory_id( $type );
		} elseif ( ! $this->valid_uuid( $id ) ) {
			return $this->invalid_rule( $id, $type, $entry, $is_mandatory );
		}

		$id_key = strtolower( $id );
		if ( isset( $seen_ids[ $id_key ] ) ) {
			return $this->invalid_rule( $id, $type, $entry, $is_mandatory );
		}
		$seen_ids[ $id_key ] = true;

		if ( ! is_array( $entry ) || null === $definition ) {
			return $this->invalid_rule( $id, $type, $entry, $is_mandatory );
		}

		if ( ! in_array( $field_type, $definition['supportedFields'], true ) ) {
			return $this->invalid_rule( $id, $type, $entry, $is_mandatory );
		}

		$parameters = $entry['parameters'] ?? array();
		if ( ! is_array( $parameters ) || ! $this->is_json_safe( $parameters ) ) {
			return $this->invalid_rule( $id, $type, $entry, $is_mandatory );
		}

		$parameters = Validation_Parameter_Schema::normalize( $parameters, $definition['parameterSchema'] );
		if ( ! is_array( $parameters ) || ! $this->is_json_safe( $parameters ) ) {
			return $this->invalid_rule( $id, $type, $entry, $is_mandatory );
		}

		$message_mode = 'custom' === ( $entry['messageMode'] ?? 'default' ) ? 'custom' : 'default';
		$message      = is_string( $entry['message'] ?? null )
			? Validation_Rule_Registry::sanitize_message( $entry['message'] )
			: '';

		return $this->valid_rule( $id, $type, $parameters, $message_mode, $message, $definition, $is_mandatory );
	}

	/**
	 * @param array<string,mixed> $definition Frozen definition.
	 * @param array<string,mixed> $parameters Sanitized parameters.
	 * @return array<string,mixed>
	 */
	private function valid_rule(
		string $id,
		string $type,
		array $parameters,
		string $message_mode,
		string $message,
		array $definition,
		bool $mandatory
	): array {
		return array(
			'id'          => $id,
			'type'        => $type,
			'parameters'  => $parameters,
			'messageMode' => $message_mode,
			'message'     => $message,
			'compiler'    => $definition['compiler'],
			'mandatory'   => $mandatory,
		);
	}

	/**
	 * @param mixed $entry Raw authored entry.
	 * @return array<string,mixed>
	 */
	private function invalid_rule( string $id, string $type, mixed $entry, bool $mandatory ): array {
		$message_mode = is_array( $entry ) && 'custom' === ( $entry['messageMode'] ?? 'default' ) ? 'custom' : 'default';
		$message      = is_array( $entry ) && is_string( $entry['message'] ?? null )
			? Validation_Rule_Registry::sanitize_message( $entry['message'] )
			: '';

		return array(
			'id'          => $id,
			'type'        => $type,
			'parameters'  => array(),
			'messageMode' => $message_mode,
			'message'     => $message,
			'compiler'    => 'invalid',
			'mandatory'   => $mandatory,
			'invalid'     => true,
			'error'       => __( 'This validation rule is invalid.', 'presswow-forms' ),
		);
	}

	private function entry_type( mixed $entry ): string {
		if ( ! is_array( $entry ) || ! is_string( $entry['type'] ?? null ) ) {
			return '';
		}

		return $this->limit_plain_text( trim( $entry['type'] ), 100 );
	}

	private function mandatory_id( string $type ): string {
		$readable = 'mandatory-' . str_replace( '_', '-', $type );
		if ( in_array( $type, self::BUILTIN_MANDATORY_TYPES, true ) ) {
			return $readable;
		}

		return $readable . '-' . hash( 'sha256', $type );
	}

	private function valid_uuid( string $id ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id );
	}

	private function limit_plain_text( string $value, int $maximum ): string {
		$value = sanitize_text_field( wp_check_invalid_utf8( $value, true ) );

		return Validation_Rule_Registry::limit_code_points( $value, $maximum );
	}

	private function is_json_safe( mixed $value, int $depth = 0 ): bool {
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
			if ( ! $this->is_json_safe( $item, $depth + 1 ) ) {
				return false;
			}
		}

		return true;
	}
}
