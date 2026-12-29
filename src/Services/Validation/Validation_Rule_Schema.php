<?php
/**
 * Validation rule schema normalization.
 *
 * @package PressWOW\Forms\Services\Validation
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Validation;

use PressWOW\Forms\Services\Schema_Value_Guard;
use Throwable;

/** Normalizes semantic validation rules and restores mandatory rules. */
final class Validation_Rule_Schema {

	private const MAX_RULES       = 20;
	private const MAX_INPUT_RULES = 1000;

	public const BUILTIN_MANDATORY_TYPES = array( 'email_format', 'phone_format', 'url_format', 'integer_format', 'date_format', 'time_format', 'decimal_format', 'currency_format' );

	public function __construct( private Validation_Rule_Registry $registry ) {}

	/** Compute the deterministic rule ID for a mandatory rule type. */
	public static function mandatory_id( string $type ): string {
		$readable = 'mandatory-' . str_replace( '_', '-', $type );
		return in_array( $type, self::BUILTIN_MANDATORY_TYPES, true )
			? $readable
			: $readable . '-' . hash( 'sha256', $type );
	}

	/**
	 * Normalize one field's validation rules.
	 *
	 * @param array<string, mixed> $field Field schema or block attributes.
	 * @return array<int, array<string, mixed>>
	 */
	public function normalize( array $field ): array {
		$definitions = $this->registry->all();
		$field_type  = Validation_Rule_Registry::field_type( $field );
		$mandatory   = array();
		foreach ( $definitions as $type => $def ) {
			if ( ! in_array( $field_type, $def['supportedFields'], true ) ) {
				continue;
			}
			try {
				if ( true === ( $def['mandatory'] )( $field ) ) {
					$mandatory[] = $type;
				}
			} catch ( Throwable ) {
				continue;
			}
		}
		$mandatory       = array_slice( $mandatory, 0, self::MAX_RULES );
		$mandatory_set   = array_fill_keys( $mandatory, true );
		$optional_limit  = max( 0, self::MAX_RULES - count( $mandatory ) );
		$raw_rules       = is_array( $field['validationRules'] ?? null ) ? array_slice( $field['validationRules'], 0, self::MAX_INPUT_RULES ) : array();
		$seen_singletons = array();
		$seen_ids        = array();
		$normalized      = array();
		$found_mandatory = array();

		foreach ( $raw_rules as $entry ) {
			$type       = is_array( $entry ) && is_string( $entry['type'] ?? null )
				? Validation_Rule_Registry::limit_code_points( sanitize_text_field( wp_check_invalid_utf8( trim( $entry['type'] ), true ) ), 100 )
				: '';
			$definition = $definitions[ $type ] ?? null;

			if ( is_array( $definition ) && (bool) $definition['singleton'] ) {
				if ( isset( $seen_singletons[ $type ] ) ) {
					continue;
				}
				$seen_singletons[ $type ] = true;
			}

			$is_mandatory = isset( $mandatory_set[ $type ] );
			if ( $is_mandatory ) {
				$found_mandatory[ $type ] = true;
			}
			$normalized[] = array( $is_mandatory, $this->normalize_entry( $entry, $type, $definition, $field_type, $is_mandatory, $seen_ids ) );
		}

		$result = array();
		foreach ( $mandatory as $type ) {
			if ( ! isset( $found_mandatory[ $type ] ) ) {
				$result[] = array(
					'id'          => self::mandatory_id( $type ),
					'type'        => $type,
					'parameters'  => array(),
					'messageMode' => 'default',
					'message'     => '',
					'compiler'    => (string) $definitions[ $type ]['compiler'],
					'mandatory'   => true,
				);
			}
		}

		$optional_count = 0;
		foreach ( $normalized as [ $is_mandatory, $rule ] ) {
			if ( ! $is_mandatory && ++$optional_count > $optional_limit ) {
				continue;
			}
			$result[] = $rule;
		}
		return array_slice( $result, 0, self::MAX_RULES );
	}

	/**
	 * @param mixed                     $entry      Raw authored entry.
	 * @param array<string, mixed>|null $definition Known definition.
	 * @param array<string, bool>       $seen_ids   Case-insensitive set of normalized rule IDs.
	 * @return array<string, mixed>
	 */
	private function normalize_entry( mixed $entry, string $type, ?array $definition, string $field_type, bool $is_mandatory, array &$seen_ids ): array {
		$message_mode = is_array( $entry ) && 'custom' === ( $entry['messageMode'] ?? 'default' ) ? 'custom' : 'default';
		$message      = is_array( $entry ) && is_string( $entry['message'] ?? null ) ? Validation_Rule_Registry::sanitize_message( $entry['message'] ) : '';
		$id           = $is_mandatory
			? self::mandatory_id( $type )
			: ( is_array( $entry ) && is_string( $entry['id'] ?? null ) ? Validation_Rule_Registry::limit_code_points( sanitize_text_field( wp_check_invalid_utf8( trim( $entry['id'] ), true ) ), 100 ) : '' );
		$id_key       = strtolower( $id );
		$parameters   = is_array( $entry ) ? ( $entry['parameters'] ?? array() ) : null;
		$valid        = ( $is_mandatory || wp_is_uuid( $id_key ) ) && ! isset( $seen_ids[ $id_key ] );
		if ( $valid ) {
			$seen_ids[ $id_key ] = true;
			$valid               = is_array( $entry ) && null !== $definition
				&& in_array( $field_type, $definition['supportedFields'], true )
				&& is_array( $parameters ) && Schema_Value_Guard::is_json_safe( $parameters, 0, 20 );
			if ( $valid ) {
				$parameters = Validation_Parameter_Schema::normalize( $parameters, $definition['parameterSchema'], true );
				$valid      = is_array( $parameters );
			}
		}

		$rule = array(
			'id'          => $id,
			'type'        => $type,
			'parameters'  => $valid && is_array( $parameters ) ? $parameters : array(),
			'messageMode' => $message_mode,
			'message'     => $message,
			'compiler'    => $valid && null !== $definition ? (string) $definition['compiler'] : 'invalid',
			'mandatory'   => $is_mandatory,
		);
		if ( ! $valid ) {
			$rule['invalid'] = true;
			$rule['error']   = Validation_Rule_Compiler::generic_message();
		}
		return $rule;
	}
}
