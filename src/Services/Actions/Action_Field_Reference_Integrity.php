<?php
/**
 * Definition-driven action field-reference integrity.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

use PressWOW\Forms\Services\Field_Key;
use PressWOW\Forms\Services\Formulas\Formula_Engine;
use PressWOW\Forms\Services\Formulas\Formula_Variables;
use PressWOW\Forms\Services\Formulas\Template_Resolver;

/**
 * Reconciles direct mappings and diagnoses every definition-declared reference.
 */
final class Action_Field_Reference_Integrity {

	private const RESERVED_DETAILS = array(
		'Page Title',
		'Page URL',
		'Source URL',
		'Submission Date',
		'Submission Time',
	);

	private Formula_Engine $formula_engine;
	private Template_Resolver $template_resolver;

	public function __construct() {
		$this->formula_engine    = new Formula_Engine();
		$this->template_resolver = new Template_Resolver( $this->formula_engine );
	}

	/**
	 * @param array<int, array<string, mixed>>    $actions Action envelopes.
	 * @param array<string, array<string, mixed>> $definitions Frozen action definitions.
	 * @param array<int, array<string, mixed>>    $descriptors Authoritative form descriptors.
	 * @return array{actions: array<int, array<string, mixed>>, diagnostics: array<int, array<string, mixed>>, repairs: array<int, array<string, mixed>>}
	 */
	public function reconcile( array $actions, array $definitions, array $descriptors ): array {
		$direct      = $this->direct_index( $descriptors );
		$dynamic     = $this->dynamic_descriptors( $descriptors, $actions, $definitions );
		$healed      = $actions;
		$diagnostics = array();
		$repairs     = array();

		foreach ( $healed as $position => &$action ) {
			$type       = is_string( $action['type'] ?? null ) ? $action['type'] : '';
			$definition = is_array( $definitions[ $type ] ?? null ) ? $definitions[ $type ] : null;
			if ( null === $definition ) {
				continue;
			}

			$settings           = is_array( $action['settings'] ?? null ) ? $action['settings'] : array();
			$effective_settings = array_replace( is_array( $definition['defaults'] ?? null ) ? $definition['defaults'] : array(), $settings );
			$id                 = is_string( $action['id'] ?? null ) ? $action['id'] : '';
			$critical           = true === ( $definition['blocking'] ?? false ) || true === ( $definition['sensitive'] ?? false );
			$this->append_dynamic_diagnostics( $diagnostics, $action['requirement'] ?? '', 'requirement', $id, $type, $critical, $dynamic, false, false );

			foreach ( $definition['controls'] ?? array() as $control ) {
				if ( ! is_array( $control ) || ! is_string( $control['key'] ?? null ) ) {
					continue;
				}
				if ( ! Action_Definition_Validator::is_control_visible( $control, $effective_settings ) ) {
					continue;
				}
				$key = $control['key'];
				if ( 'field' === ( $control['type'] ?? null ) ) {
					$this->reconcile_direct_control( $settings, $control, $direct, $diagnostics, $repairs, $id, $type, $critical );
					continue;
				}
				$this->inspect_control_value( $diagnostics, $settings[ $key ] ?? null, $control, $id, $type, $critical, $dynamic );
			}

			$action['settings'] = $settings;
			$this->add_direct_outputs( $direct, $action, $definition );
		}
		unset( $action );

		return array(
			'actions'     => $healed,
			'diagnostics' => $diagnostics,
			'repairs'     => $repairs,
		);
	}

	/**
	 * @param array<int, array<string, mixed>> $descriptors Field descriptors.
	 * @return array{available: array<string, array<string, string>>, ambiguous: array<string, bool>}
	 */
	private function direct_index( array $descriptors ): array {
		$available = array();
		$ambiguous = array();
		foreach ( $descriptors as $descriptor ) {
			if ( ! is_string( $descriptor['key'] ?? null ) || ! is_string( $descriptor['inputType'] ?? null ) ) {
				continue;
			}
			$key = trim( $descriptor['key'] );
			if ( '' === $key ) {
				continue;
			}
			if ( isset( $available[ $key ] ) || isset( $ambiguous[ $key ] ) ) {
				unset( $available[ $key ] );
				$ambiguous[ $key ] = true;
				continue;
			}
			$available[ $key ] = array(
				'key'       => $key,
				'label'     => is_string( $descriptor['label'] ?? null ) ? trim( $descriptor['label'] ) : $key,
				'inputType' => $descriptor['inputType'],
				'source'    => 'form',
			);
		}
		return array(
			'available' => $available,
			'ambiguous' => $ambiguous,
		);
	}

	/**
	 * @param array<string, mixed> $settings Action settings.
	 * @param array<string, mixed> $control Definition control.
	 * @param array{available: array<string, array<string, string>>, ambiguous: array<string, bool>} $direct Direct namespace.
	 * @param array<int, array<string, mixed>> $diagnostics Blocking diagnostics.
	 * @param array<int, array<string, mixed>> $repairs Safe repairs.
	 */
	private function reconcile_direct_control(
		array &$settings,
		array $control,
		array $direct,
		array &$diagnostics,
		array &$repairs,
		string $id,
		string $type,
		bool $critical
	): void {
		$key       = $control['key'];
		$reference = is_string( $settings[ $key ] ?? null ) ? trim( $settings[ $key ] ) : '';
		$target    = $direct['available'][ $reference ] ?? null;
		$allowed   = is_array( $control['inputTypes'] ?? null ) ? $control['inputTypes'] : array();
		$code      = null;
		if ( '' === $reference || ( ! isset( $target ) && ! isset( $direct['ambiguous'][ $reference ] ) ) ) {
			$code = 'action_field_reference_missing';
		} elseif ( isset( $direct['ambiguous'][ $reference ] ) ) {
			$code = 'action_field_reference_ambiguous';
		} elseif ( array() !== $allowed && ! in_array( $target['inputType'], $allowed, true ) ) {
			$code = 'action_field_reference_incompatible';
		}

		if ( null === $code ) {
			return;
		}
		if ( false === ( $control['required'] ?? null ) ) {
			if ( array_key_exists( $key, $settings ) && '' !== $reference ) {
				$settings[ $key ] = '';
				$repairs[]        = $this->diagnostic( 'action_field_reference_cleared', $id, $type, $key, $reference, false );
			}
			return;
		}
		$diagnostics[] = $this->diagnostic( $code, $id, $type, $key, $reference, $critical );
	}

	/**
	 * @param array<int, array<string, mixed>> $diagnostics Blocking diagnostics.
	 * @param array<string, mixed> $control Definition control.
	 * @param array{field_labels: array<string, string>, formula_field_labels: array<string, string>, resolver_labels: array<string, string>, field_keys: array<string, bool>, formula_field_keys: array<string, bool>, reserved_keys: array<string, bool>, field_label_counts: array<string, int>, formula_field_label_counts: array<string, int>, output_owners: array<string, array<int, string>>} $dynamic Dynamic namespace.
	 */
	private function inspect_control_value( array &$diagnostics, mixed $value, array $control, string $id, string $type, bool $critical, array $dynamic ): void {
		$key                   = $control['key'];
		$allow_sensitive_plain = true === ( $control['sensitivePlaceholders'] ?? false );
		if ( in_array( $control['type'] ?? '', array( 'text', 'textarea' ), true ) && is_string( $value ) && ( true === ( $control['placeholders'] ?? false ) || true === ( $control['formulas'] ?? false ) ) ) {
			$this->append_dynamic_diagnostics( $diagnostics, $value, $key, $id, $type, $critical, $dynamic, true, $allow_sensitive_plain );
			return;
		}
		if ( 'key_value' !== ( $control['type'] ?? '' ) || ! is_array( $value ) ) {
			return;
		}
		foreach ( $value as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( true === ( $control['keyPlaceholders'] ?? false ) && is_string( $row['key'] ?? null ) ) {
				$this->append_dynamic_diagnostics( $diagnostics, $row['key'], $key, $id, $type, $critical, $dynamic, true, false );
			}
			if ( ( true === ( $control['valuePlaceholders'] ?? false ) || true === ( $control['formulas'] ?? false ) ) && is_string( $row['value'] ?? null ) ) {
				$this->append_dynamic_diagnostics( $diagnostics, $row['value'], $key, $id, $type, $critical, $dynamic, true, false );
			}
		}
	}

	/**
	 * @param array<int, array<string, mixed>> $diagnostics Blocking diagnostics.
	 * @param array{field_labels: array<string, string>, formula_field_labels: array<string, string>, resolver_labels: array<string, string>, field_keys: array<string, bool>, formula_field_keys: array<string, bool>, reserved_keys: array<string, bool>, field_label_counts: array<string, int>, formula_field_label_counts: array<string, int>, output_owners: array<string, array<int, string>>} $dynamic Dynamic namespace.
	 */
	private function append_dynamic_diagnostics( array &$diagnostics, mixed $source, string $key, string $id, string $type, bool $critical, array $dynamic, bool $template, bool $allow_sensitive_plain ): void {
		if ( ! is_string( $source ) || '' === trim( $source ) ) {
			return;
		}
		$payload          = array_fill_keys( array_keys( $dynamic['formula_field_labels'] ), '1' );
		$resolver_payload = array_fill_keys( array_keys( $dynamic['resolver_labels'] ), '1' );
		if ( $template ) {
			$result = $this->template_resolver->resolve( $source, $payload, $dynamic['field_labels'], false, false, true, true, $resolver_payload, $dynamic['resolver_labels'] );
			if ( ! $result->success ) {
				$dependencies  = $result->dependencies;
				$reference     = end( $dependencies );
				$reference     = false === $reference ? '' : (string) $reference;
				$diagnostics[] = $this->diagnostic( $this->dynamic_code( (string) $result->code ), $id, $type, $key, $reference, $critical );
			}
			foreach ( $this->plain_references( $source ) as $reference ) {
				$resolution = $this->resolve_dynamic( $reference, $dynamic, $allow_sensitive_plain );
				if ( 'valid' !== $resolution ) {
					$diagnostics[] = $this->diagnostic( 'ambiguous' === $resolution ? 'action_field_reference_ambiguous' : 'action_field_reference_missing', $id, $type, $key, $reference, $critical );
				}
			}
			$this->deduplicate_tail( $diagnostics );
			return;
		}
		if ( ! str_starts_with( $source, '=' ) ) {
			$diagnostics[] = $this->diagnostic( 'action_field_reference_invalid', $id, $type, $key, '', $critical );
			return;
		}
		$inspection = $this->formula_engine->inspect( substr( $source, 1 ) );
		if ( null !== $inspection['error'] ) {
			$diagnostics[] = $this->diagnostic( $this->dynamic_code( $inspection['error'] ), $id, $type, $key, '', $critical );
			return;
		}
		foreach ( $inspection['dependencies'] as $reference ) {
			$resolution = $this->resolve_dynamic( $reference, $dynamic, false );
			if ( 'valid' !== $resolution ) {
				$diagnostics[] = $this->diagnostic( 'ambiguous' === $resolution ? 'action_field_reference_ambiguous' : 'action_field_reference_missing', $id, $type, $key, $reference, $critical );
			}
		}
	}

	/**
	 * Build the same namespace precedence used by Action_Planner: form keys,
	 * server-owned details, unique form labels, then uniquely-owned outputs.
	 *
	 * @param array<int, array<string, mixed>> $descriptors Field descriptors.
	 * @param array<int, array<string, mixed>> $actions Action envelopes.
	 * @param array<string, array<string, mixed>> $definitions Frozen action definitions.
	 * @return array{field_labels: array<string, string>, formula_field_labels: array<string, string>, resolver_labels: array<string, string>, field_keys: array<string, bool>, formula_field_keys: array<string, bool>, reserved_keys: array<string, bool>, field_label_counts: array<string, int>, formula_field_label_counts: array<string, int>, output_owners: array<string, array<int, string>>}
	 */
	private function dynamic_descriptors( array $descriptors, array $actions, array $definitions ): array {
		$field_labels               = array();
		$formula_field_labels       = array();
		$resolver_labels            = array();
		$field_keys                 = array();
		$formula_field_keys         = array();
		$reserved_keys              = array();
		$field_label_counts         = array();
		$formula_field_label_counts = array();
		$output_owners              = array();
		foreach ( $descriptors as $descriptor ) {
			if ( ! is_string( $descriptor['key'] ?? null ) || '' === trim( $descriptor['key'] ) ) {
				continue;
			}
			$key                  = trim( $descriptor['key'] );
			$label                = is_string( $descriptor['label'] ?? null ) ? trim( $descriptor['label'] ) : $key;
			$field_labels[ $key ] = $label;
			$field_keys[ Formula_Variables::fold_identifier( $key ) ] = true;
			$folded_label = Formula_Variables::fold_identifier( $label );
			if ( '' !== $folded_label ) {
				$field_label_counts[ $folded_label ] = ( $field_label_counts[ $folded_label ] ?? 0 ) + 1;
			}
			if ( 'password' !== (string) ( $descriptor['inputType'] ?? '' ) ) {
				$formula_field_labels[ $key ]                                     = $label;
				$formula_field_keys[ Formula_Variables::fold_identifier( $key ) ] = true;
				if ( '' !== $folded_label ) {
					$formula_field_label_counts[ $folded_label ] = ( $formula_field_label_counts[ $folded_label ] ?? 0 ) + 1;
				}
			}
		}
		foreach ( self::RESERVED_DETAILS as $detail ) {
			$resolver_labels[ $detail ]                                     = $detail;
			$reserved_keys[ Formula_Variables::fold_identifier( $detail ) ] = true;
		}
		foreach ( $actions as $position => $action ) {
			$type       = is_string( $action['type'] ?? null ) ? $action['type'] : '';
			$definition = is_array( $definitions[ $type ] ?? null ) ? $definitions[ $type ] : null;
			if ( null === $definition ) {
				continue;
			}
			$settings = array_replace( is_array( $definition['defaults'] ?? null ) ? $definition['defaults'] : array(), is_array( $action['settings'] ?? null ) ? $action['settings'] : array() );
			foreach ( $definition['outputs'] ?? array() as $output ) {
				if ( ! is_array( $output ) || ! is_string( $output['nameSetting'] ?? null ) ) {
					continue;
				}
				$name = is_string( $settings[ $output['nameSetting'] ] ?? null ) ? trim( $settings[ $output['nameSetting'] ] ) : '';
				if ( '' !== $name ) {
					$key                     = Field_Key::base_from_label( $name );
					$resolver_labels[ $key ] = $name;
					$owner                   = is_string( $action['id'] ?? null ) && '' !== $action['id'] ? $action['id'] : "__position_$position";
					foreach ( array_unique( array( $name, $key ) ) as $alias ) {
						$folded = Formula_Variables::fold_identifier( $alias );
						if ( '' !== $folded ) {
							$output_owners[ $folded ][] = $owner;
						}
					}
				}
			}
		}
		return array(
			'field_labels'               => $field_labels,
			'formula_field_labels'       => $formula_field_labels,
			'resolver_labels'            => $resolver_labels,
			'field_keys'                 => $field_keys,
			'formula_field_keys'         => $formula_field_keys,
			'reserved_keys'              => $reserved_keys,
			'field_label_counts'         => $field_label_counts,
			'formula_field_label_counts' => $formula_field_label_counts,
			'output_owners'              => $output_owners,
		);
	}

	/** @param array{field_labels: array<string, string>, formula_field_labels: array<string, string>, resolver_labels: array<string, string>, field_keys: array<string, bool>, formula_field_keys: array<string, bool>, reserved_keys: array<string, bool>, field_label_counts: array<string, int>, formula_field_label_counts: array<string, int>, output_owners: array<string, array<int, string>>} $dynamic Dynamic namespace. */
	private function resolve_dynamic( string $reference, array $dynamic, bool $allow_sensitive ): string {
		$folded     = Formula_Variables::fold_identifier( $reference );
		$field_keys = $allow_sensitive ? $dynamic['field_keys'] : $dynamic['formula_field_keys'];
		if ( isset( $field_keys[ $folded ] ) || isset( $dynamic['reserved_keys'][ $folded ] ) ) {
			return 'valid';
		}
		$field_labels = $allow_sensitive
			? ( $dynamic['field_label_counts'][ $folded ] ?? 0 )
			: ( $dynamic['formula_field_label_counts'][ $folded ] ?? 0 );
		if ( 1 === $field_labels ) {
			return 'valid';
		}
		if ( $field_labels > 1 ) {
			return 'ambiguous';
		}
		$output_owners = array_values( array_unique( $dynamic['output_owners'][ $folded ] ?? array() ) );
		if ( 1 === count( $output_owners ) ) {
			return 'valid';
		}
		return count( $output_owners ) > 1 ? 'ambiguous' : 'missing';
	}

	/** @return array<int, string> */
	private function plain_references( string $source ): array {
		preg_match_all( '/%([^%]+)%/u', $source, $matches );
		return array_values(
			array_unique(
				array_filter(
					array_map( 'trim', $matches[1] ),
					static fn( string $reference ): bool => '' !== $reference && 1 !== preg_match( '/^[0-9a-f]{2}$/i', $reference )
				)
			)
		);
	}

	/**
	 * @param array{available: array<string, array<string, string>>, ambiguous: array<string, bool>} $direct Direct namespace.
	 * @param array<string, mixed> $action Action envelope.
	 * @param array<string, mixed> $definition Frozen action definition.
	 */
	private function add_direct_outputs( array &$direct, array $action, array $definition ): void {
		$settings = array_replace( is_array( $definition['defaults'] ?? null ) ? $definition['defaults'] : array(), is_array( $action['settings'] ?? null ) ? $action['settings'] : array() );
		foreach ( $definition['outputs'] ?? array() as $output ) {
			if ( ! is_array( $output ) || ! is_string( $output['nameSetting'] ?? null ) ) {
				continue;
			}
			$name = is_string( $settings[ $output['nameSetting'] ] ?? null ) ? trim( $settings[ $output['nameSetting'] ] ) : '';
			if ( '' === $name ) {
				continue;
			}
			$key = Field_Key::base_from_label( $name );
			if ( 'form' === ( $direct['available'][ $key ]['source'] ?? '' ) ) {
				continue;
			}
			if ( isset( $direct['available'][ $key ] ) || isset( $direct['ambiguous'][ $key ] ) ) {
				unset( $direct['available'][ $key ] );
				$direct['ambiguous'][ $key ] = true;
				continue;
			}
			$direct['available'][ $key ] = array(
				'key'       => $key,
				'label'     => $name,
				'inputType' => is_string( $output['type'] ?? null ) ? $output['type'] : 'string',
				'source'    => 'output',
			);
		}
	}

	/** @return array<string, mixed> */
	private function diagnostic( string $code, string $id, string $type, string $key, string $reference, bool $critical ): array {
		return array(
			'actionId'   => $id,
			'actionType' => $type,
			'controlKey' => $key,
			'reference'  => $reference,
			'code'       => $code,
			'critical'   => $critical,
		);
	}

	private function dynamic_code( string $code ): string {
		return match ( $code ) {
			'formula_unknown_variable'   => 'action_field_reference_missing',
			'formula_ambiguous_variable' => 'action_field_reference_ambiguous',
			default                      => 'action_field_reference_invalid',
		};
	}

	/** @param array<int, array<string, mixed>> $diagnostics */
	private function deduplicate_tail( array &$diagnostics ): void {
		$seen        = array();
		$diagnostics = array_values(
			array_filter(
				$diagnostics,
				static function ( array $diagnostic ) use ( &$seen ): bool {
					$key = implode( "\n", array( $diagnostic['actionId'], $diagnostic['controlKey'], $diagnostic['reference'], $diagnostic['code'] ) );
					if ( isset( $seen[ $key ] ) ) {
						return false;
					}
					$seen[ $key ] = true;
					return true;
				}
			)
		);
	}
}
