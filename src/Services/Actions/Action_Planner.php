<?php
/**
 * Deterministic submission action planner and field-reference integrity checker.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

use PressWOW\Forms\Services\Field_Key;
use PressWOW\Forms\Services\Formulas\Formula_Engine;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;
use PressWOW\Forms\Services\Formulas\Formula_Variables;
use PressWOW\Forms\Services\Formulas\Template_Resolver;
use PressWOW\Forms\Services\Placeholder_Resolver;

/**
 * Applies action cardinality, dependency ordering, and field-reference integrity.
 */
final class Action_Planner {

	private const SEGMENT_LIMIT    = 100;
	private const RESERVED_DETAILS = array( 'Page Title', 'Page URL', 'Source URL', 'Submission Date', 'Submission Time' );

	private Formula_Engine $formula_engine;
	private Formula_Source_Validator $source_validator;

	public function __construct(
		private Action_Type_Registry $registry,
		?Formula_Engine $formula_engine = null
	) {
		$this->source_validator = new Formula_Source_Validator();
		$this->formula_engine   = $formula_engine ?? new Formula_Engine( $this->source_validator );
	}

	/**
	 * Retain the first registered singleton envelope and all repeatable envelopes.
	 *
	 * @param array<int, array<string, mixed>> $actions Structurally normalized envelopes.
	 * @return array<int, array<string, mixed>>
	 */
	public function prune_singletons( array $actions ): array {
		$seen = array();
		$plan = array();
		foreach ( $actions as $action ) {
			$type = is_string( $action['type'] ?? null ) ? $action['type'] : '';
			if ( $this->registry->is_singleton( $type ) ) {
				if ( isset( $seen[ $type ] ) ) {
					continue;
				}
				$seen[ $type ] = true;
			}
			$plan[] = $action;
		}
		return $plan;
	}

	/**
	 * Heal cardinality and identity without interpreting runtime dependencies.
	 *
	 * @param array<int, array<string, mixed>> $actions Structurally normalized envelopes.
	 * @return array<int, array<string, mixed>>
	 */
	public function normalize( array $actions ): array {
		$actions = $this->prune_singletons( $actions );
		$used    = array();
		foreach ( $actions as $position => &$action ) {
			$id  = is_string( $action['id'] ?? null ) ? $action['id'] : '';
			$key = strtolower( $id );
			if ( '' === $id || isset( $used[ $key ] ) ) {
				$seed = $position . "\n" . (string) ( $action['type'] ?? '' ) . "\n" . (string) wp_json_encode( $action );
				do {
					$id   = self::uuid_from_seed( $seed );
					$key  = strtolower( $id );
					$seed = $id;
				} while ( isset( $used[ $key ] ) );
				$action['id'] = $id;
			}
			$used[ $key ] = true;
		}
		unset( $action );
		return $actions;
	}

	/**
	 * Build one stable dependency-aware execution plan.
	 *
	 * @param array<int, array<string, mixed>> $actions          Structurally normalized envelopes.
	 * @param array<int, mixed>                $dependency_edges Explicit ordering edges `[ before_id, after_id ]`.
	 * @return array<int, array<string, mixed>>
	 */
	public function plan( array $actions, array $dependency_edges = array() ): array {
		return $this->build_plan( $actions, array(), array(), array(), $dependency_edges, false )->actions;
	}

	/**
	 * Validate dependencies against the real submission namespace before execution.
	 *
	 * @param array<int, array<string, mixed>> $actions            Structurally normalized envelopes.
	 * @param array<string, mixed>             $payload            Submitted values.
	 * @param array<string, string>            $labels             Submitted labels.
	 * @param array<string, mixed>             $reserved           Server-owned submission details.
	 * @param array<int, mixed>                $dependency_edges   Explicit extension ordering edges.
	 * @param array<string, bool>              $invalid_action_ids Actions diagnosed by field-reference integrity checks.
	 * @param array<string, string>            $sensitive_labels   Present Password keys mapped to safe labels.
	 */
	public function preflight(
		array $actions,
		array $payload,
		array $labels,
		array $reserved,
		array $dependency_edges = array(),
		array $invalid_action_ids = array(),
		array $sensitive_labels = array()
	): Action_Plan {
		return $this->build_plan( $actions, $payload, $labels, $reserved, $dependency_edges, true, $invalid_action_ids, $sensitive_labels );
	}

	/**
	 * Reconcile direct field mappings and diagnose every definition-declared reference.
	 *
	 * @param array<int, array<string, mixed>>         $actions     Action envelopes.
	 * @param array<int, array<string, mixed>>         $descriptors Authoritative form descriptors.
	 * @param array<string, array<string, mixed>>|null $definitions Optional frozen action definitions.
	 * @return array{actions: array<int, array<string, mixed>>, diagnostics: array<int, array<string, mixed>>, repairs: array<int, array<string, mixed>>}
	 */
	public function reconcile_field_references( array $actions, array $descriptors, ?array $definitions = null ): array {
		$definitions ??= $this->registry->editor_definitions();
		/** @var array{available: array<string, array{inputType: string, source: string}>, ambiguous: array<string, true>} $direct */
		$direct     = array(
			'available' => array(),
			'ambiguous' => array(),
		);
		$ordinary   = array();
		$ord_labels = array();
		$sensitive  = array();
		foreach ( $descriptors as $descriptor ) {
			$key = is_string( $descriptor['key'] ?? null ) ? trim( $descriptor['key'] ) : '';
			if ( '' === $key ) {
				continue;
			}
			$label      = is_string( $descriptor['label'] ?? null ) ? trim( $descriptor['label'] ) : $key;
			$input_type = is_string( $descriptor['inputType'] ?? null ) ? $descriptor['inputType'] : null;
			if ( 'password' === $input_type ) {
				$sensitive[ $key ] = $label;
			} else {
				$ordinary[ $key ]   = '1';
				$ord_labels[ $key ] = $label;
			}
			if ( null !== $input_type ) {
				self::register_direct_entry( $direct, $key, $input_type, 'form' );
			}
		}

		$reserved    = array_fill_keys( self::RESERVED_DETAILS, '1' );
		$outputs     = self::collect_output_metadata( $actions, $definitions, true );
		$scope       = self::build_scope( $ordinary, $ord_labels, $reserved, $sensitive, $outputs['owners'] );
		$scan_lbl    = self::unambiguous_labels( $ord_labels, $scope['ordinary_label_counts'] );
		$res_vals    = $reserved + $outputs['values'];
		$res_lbls    = array_combine( self::RESERVED_DETAILS, self::RESERVED_DETAILS ) + $outputs['labels'];
		$healed      = $actions;
		$diagnostics = array();
		$seen_diags  = array();
		$repairs     = array();

		$push = static function ( string $code, string $id, string $type, string $key, string $ref, bool $critical ) use ( &$diagnostics, &$seen_diags ): void {
			$dedupe = $id . "\n" . $key . "\n" . $ref . "\n" . $code;
			if ( ! isset( $seen_diags[ $dedupe ] ) ) {
				$seen_diags[ $dedupe ] = true;
				$diagnostics[]         = array(
					'actionId'   => $id,
					'actionType' => $type,
					'controlKey' => $key,
					'reference'  => $ref,
					'code'       => $code,
					'critical'   => $critical,
				);
			}
		};

		/** @param array<int, string> $refs */
		$check_refs = static function ( array $refs, string $id, string $type, string $key, bool $critical, bool $allow_sensitive ) use ( $scope, $push ): void {
			foreach ( array_unique( $refs ) as $ref ) {
				[ $kind ] = self::resolve_identifier( (string) $ref, $scope, $allow_sensitive );
				if ( 'missing' === $kind || 'ambiguous' === $kind ) {
					$push( 'ambiguous' === $kind ? 'action_field_reference_ambiguous' : 'action_field_reference_missing', $id, $type, $key, (string) $ref, $critical );
				}
			}
		};

		foreach ( $healed as $position => &$action ) {
			$type       = is_string( $action['type'] ?? null ) ? $action['type'] : '';
			$definition = is_array( $definitions[ $type ] ?? null ) ? $definitions[ $type ] : null;
			if ( null === $definition ) {
				continue;
			}

			$settings  = is_array( $action['settings'] ?? null ) ? $action['settings'] : array();
			$effective = $outputs['effective'][ $position ] ?? array_replace( is_array( $definition['defaults'] ?? null ) ? $definition['defaults'] : array(), $settings );
			$id        = is_string( $action['id'] ?? null ) ? $action['id'] : '';
			$critical  = true === ( $definition['blocking'] ?? false ) || true === ( $definition['sensitive'] ?? false );
			$req       = $action['requirement'] ?? '';

			if ( is_string( $req ) && '' !== trim( $req ) ) {
				if ( ! str_starts_with( $req, '=' ) ) {
					$push( 'action_field_reference_invalid', $id, $type, 'requirement', '', $critical );
				} else {
					$insp = $this->formula_engine->inspect( substr( $req, 1 ) );
					if ( null !== $insp['error'] ) {
						$push( self::dynamic_code( $insp['error'] ), $id, $type, 'requirement', '', $critical );
					} else {
						$check_refs( $insp['dependencies'], $id, $type, 'requirement', $critical, false );
					}
				}
			}

			foreach ( $definition['controls'] ?? array() as $control ) {
				if ( ! is_array( $control ) || ! is_string( $control['key'] ?? null ) || ! Action_Definition_Validator::is_control_visible( $control, $effective ) ) {
					continue;
				}
				$key = $control['key'];
				if ( 'field' === ( $control['type'] ?? null ) ) {
					$ref     = is_string( $settings[ $key ] ?? null ) ? trim( $settings[ $key ] ) : '';
					$target  = $direct['available'][ $ref ] ?? null;
					$allowed = is_array( $control['inputTypes'] ?? null ) ? $control['inputTypes'] : array();
					$code    = match ( true ) {
						'' === $ref || ( null === $target && ! isset( $direct['ambiguous'][ $ref ] ) ) => 'action_field_reference_missing',
						isset( $direct['ambiguous'][ $ref ] )                                          => 'action_field_reference_ambiguous',
						array() !== $allowed && ! in_array( $target['inputType'], $allowed, true )     => 'action_field_reference_incompatible',
						default                                                                        => null,
					};
					if ( null !== $code ) {
						if ( false === ( $control['required'] ?? null ) ) {
							if ( array_key_exists( $key, $settings ) && '' !== $ref ) {
								$settings[ $key ] = '';
								$repairs[]        = array(
									'actionId'   => $id,
									'actionType' => $type,
									'controlKey' => $key,
									'reference'  => $ref,
									'code'       => 'action_field_reference_cleared',
									'critical'   => false,
								);
							}
						} else {
							$push( $code, $id, $type, $key, $ref, $critical );
						}
					}
					continue;
				}

				foreach ( self::control_templates( $control, $settings[ $key ] ?? null ) as $entry ) {
					if ( '' === trim( $entry['source'] ) ) {
						continue;
					}
					$insp = $this->inspect_template( $entry['source'], $ordinary, $scan_lbl, $res_vals, $res_lbls );
					if ( null !== $insp['error'] ) {
						$push( self::dynamic_code( $insp['error'] ), $id, $type, $key, '', $critical );
					}
					$check_refs( $insp['formula_deps'], $id, $type, $key, $critical, false );
					$check_refs( $insp['plain_deps'], $id, $type, $key, $critical, $entry['allow_sensitive'] );
				}
			}

			$action['settings'] = $settings;
			foreach ( $outputs['by_action'][ $position ] ?? array() as $output ) {
				if ( 'form' !== ( $direct['available'][ $output['key'] ]['source'] ?? '' ) ) {
					self::register_direct_entry( $direct, $output['key'], $output['type'], 'output' );
				}
			}
		}
		unset( $action );

		return array(
			'actions'     => $healed,
			'diagnostics' => $diagnostics,
			'repairs'     => $repairs,
		);
	}

	/** Derive a deterministic RFC 4122 UUID from a canonical seed. */
	public static function uuid_from_seed( string $seed ): string {
		$hex = hash( 'sha256', $seed );
		return sprintf(
			'%s-%s-4%s-%x%s-%s',
			substr( $hex, 0, 8 ),
			substr( $hex, 8, 4 ),
			substr( $hex, 13, 3 ),
			( hexdec( $hex[16] ) & 0x3 ) | 0x8,
			substr( $hex, 17, 3 ),
			substr( $hex, 20, 12 )
		);
	}

	/**
	 * @param array<int, array<string, mixed>> $actions            Action envelopes.
	 * @param array<string, mixed>             $payload            Submitted values.
	 * @param array<string, string>            $labels             Submitted labels.
	 * @param array<string, mixed>             $reserved           Server-owned values.
	 * @param array<int, mixed>                $explicit_edges     Explicit edges.
	 * @param array<string, bool>              $invalid_action_ids Invalid actions from integrity checks.
	 * @param array<string, string>            $sensitive_labels   Present Password keys mapped to safe labels.
	 */
	private function build_plan(
		array $actions,
		array $payload,
		array $labels,
		array $reserved,
		array $explicit_edges,
		bool $strict,
		array $invalid_action_ids = array(),
		array $sensitive_labels = array()
	): Action_Plan {
		$actions  = $this->normalize( $actions );
		$compiled = $this->compile_dependency_edges( $actions, $payload, $labels, $reserved, $strict, $sensitive_labels );
		if ( null !== $compiled['blocking_error'] ) {
			return new Action_Plan( array(), $compiled['blocking_error'] );
		}

		$nodes    = array();
		$order    = array();
		$blocking = array();
		$incoming = array();
		$outgoing = array();
		$reverse  = array();
		$closure  = array();
		$pending  = array();

		foreach ( $actions as $position => $action ) {
			$id = is_string( $action['id'] ?? null ) ? $action['id'] : '';
			if ( '' === $id || isset( $nodes[ $id ] ) ) {
				$id = "__position_$position";
			}
			$type            = (string) ( $action['type'] ?? '' );
			$is_blocking     = $this->registry->is_blocking( $type );
			$nodes[ $id ]    = $action;
			$order[ $id ]    = $position;
			$blocking[ $id ] = $is_blocking;
			$incoming[ $id ] = 0;
			$outgoing[ $id ] = array();
			$reverse[ $id ]  = array();
			if ( $is_blocking || $this->registry->is_sensitive( $type ) ) {
				$closure[ $id ] = true;
				$pending[]      = $id;
			}
		}

		foreach ( array_merge( $compiled['edges'], $explicit_edges ) as $edge ) {
			if ( ! is_array( $edge ) || 2 !== count( $edge ) ) {
				continue;
			}
			[ $before, $after ] = $edge;
			if ( ! is_string( $before ) || ! is_string( $after ) || $before === $after || ! isset( $nodes[ $before ], $nodes[ $after ] ) || isset( $outgoing[ $before ][ $after ] ) ) {
				continue;
			}
			$outgoing[ $before ][ $after ] = true;
			$reverse[ $after ][ $before ]  = true;
			++$incoming[ $after ];
		}

		while ( array() !== $pending ) {
			$id = array_pop( $pending );
			foreach ( array_keys( $reverse[ $id ] ?? array() ) as $prerequisite ) {
				if ( ! isset( $closure[ $prerequisite ] ) ) {
					$closure[ $prerequisite ] = true;
					$pending[]                = $prerequisite;
				}
			}
		}

		if ( $strict && array_intersect_key( array_replace( $compiled['diagnostics'], $invalid_action_ids ), $closure ) ) {
			return new Action_Plan( array(), self::preflight_error() );
		}

		$priority = array();
		$ready    = array();
		foreach ( $incoming as $id => $count ) {
			$priority[ $id ] = ( isset( $closure[ $id ] ) ? 0 : 2 ) + ( $blocking[ $id ] ? 0 : 1 );
			if ( 0 === $count ) {
				$ready[] = $id;
			}
		}

		$planned = array();
		$used    = array();
		while ( array() !== $ready ) {
			usort(
				$ready,
				static function ( string $left, string $right ) use ( $priority, $order ): int {
					$cmp = $priority[ $left ] <=> $priority[ $right ];
					return 0 !== $cmp ? $cmp : $order[ $left ] <=> $order[ $right ];
				}
			);
			$id          = array_shift( $ready );
			$used[ $id ] = true;
			$planned[]   = $nodes[ $id ];
			foreach ( array_keys( $outgoing[ $id ] ) as $dependent ) {
				if ( 0 === --$incoming[ $dependent ] ) {
					$ready[] = $dependent;
				}
			}
		}

		return count( $planned ) < count( $nodes ) && array_intersect_key( array_diff_key( $nodes, $used ), $closure )
			? new Action_Plan( array(), self::preflight_error() )
			: new Action_Plan( $planned );
	}

	/**
	 * @param array<int, array<string, mixed>> $actions          Action envelopes.
	 * @param array<string, mixed>             $payload          Submitted values.
	 * @param array<string, string>            $labels           Submitted labels.
	 * @param array<string, mixed>             $reserved         Reserved values.
	 * @param array<string, string>            $sensitive_labels Present Password keys mapped to safe labels.
	 * @return array{edges: array<int, array{0: string, 1: string}>, diagnostics: array<string, bool>, blocking_error: \WP_Error|null}
	 */
	private function compile_dependency_edges(
		array $actions,
		array $payload,
		array $labels,
		array $reserved,
		bool $strict,
		array $sensitive_labels
	): array {
		$definitions     = $this->registry->editor_definitions();
		$outputs         = self::collect_output_metadata( $actions, $definitions, false );
		$scope           = self::build_scope( $payload, $labels, $reserved, $sensitive_labels, $outputs['owners'] );
		$scan_labels     = self::unambiguous_labels( $labels, $scope['ordinary_label_counts'] );
		$resolver_values = $reserved + array_diff_key( $outputs['values'], $payload );

		$edges          = array();
		$diagnostics    = array();
		$blocking_error = null;
		$direct_owners  = array();

		foreach ( $actions as $position => $action ) {
			$id               = (string) ( $action['id'] ?? '' );
			$type             = (string) ( $action['type'] ?? '' );
			$definition       = is_array( $definitions[ $type ] ?? null ) ? $definitions[ $type ] : null;
			$settings         = $outputs['effective'][ $position ] ?? ( is_array( $action['settings'] ?? null ) ? $action['settings'] : array() );
			$deps             = array();
			$sensitive_deps   = array();
			$inspection_error = null;
			$requirement      = (string) ( $action['requirement'] ?? '' );
			if ( str_starts_with( $requirement, '=' ) ) {
				$insp             = $this->formula_engine->inspect( substr( $requirement, 1 ) );
				$deps             = $insp['dependencies'];
				$inspection_error = $insp['error'];
			}

			if ( null !== $definition ) {
				foreach ( $definition['controls'] ?? array() as $control ) {
					if ( ! is_array( $control ) || ! Action_Definition_Validator::is_control_visible( $control, $settings ) ) {
						continue;
					}
					$value = $settings[ is_string( $control['key'] ?? null ) ? $control['key'] : '' ] ?? null;
					if ( 'field' === ( $control['type'] ?? '' ) && is_string( $value ) ) {
						$ref    = trim( $value );
						$owners = array_keys( $direct_owners[ $ref ] ?? array() );
						if ( ! array_key_exists( $ref, $payload ) && 1 === count( $owners ) ) {
							$edges[] = array( $owners[0], $id );
						} elseif ( count( $owners ) > 1 ) {
							$inspection_error ??= 'action_output_ambiguous';
						}
						continue;
					}
					foreach ( self::control_templates( $control, $value ) as $entry ) {
						$insp = $this->inspect_template( $entry['source'], $payload, $scan_labels, $resolver_values, $outputs['labels'] );
						$deps = array_merge( $deps, $insp['formula_deps'] );
						if ( $entry['allow_sensitive'] ) {
							$sensitive_deps = array_merge( $sensitive_deps, $insp['plain_deps'] );
						} else {
							$deps = array_merge( $deps, $insp['plain_deps'] );
						}
						$inspection_error ??= $insp['error'];
					}
				}
			}

			$is_blocking = $this->registry->is_blocking( $type );
			if ( null !== $inspection_error ) {
				if ( $strict && $is_blocking ) {
					$blocking_error = self::preflight_error();
					break;
				}
				$diagnostics[ $id ] = true;
			}

			foreach ( array( array( $deps, false ), array( $sensitive_deps, true ) ) as [ $group, $allow_sensitive ] ) {
				foreach ( array_unique( $group ) as $dependency ) {
					[ $kind, $owner ] = self::resolve_identifier( (string) $dependency, $scope, $allow_sensitive );
					if ( 'output' === $kind && null !== $owner ) {
						$edges[] = array( $owner, $id );
					} elseif ( 'missing' === $kind || 'ambiguous' === $kind ) {
						if ( $strict && $is_blocking ) {
							$blocking_error = self::preflight_error();
							break 3;
						}
						$diagnostics[ $id ] = true;
					}
				}
			}

			foreach ( $outputs['by_action'][ $position ] ?? array() as $output ) {
				$direct_owners[ $output['key'] ][ $id ] = true;
			}
		}

		return array(
			'edges'          => $edges,
			'diagnostics'    => $diagnostics,
			'blocking_error' => $blocking_error,
		);
	}

	/**
	 * Inspect template syntax, formula dependencies, and plain placeholder dependencies without evaluating formulas.
	 *
	 * @param array<string, mixed>  $payload          Known field values.
	 * @param array<string, string> $labels           Unambiguous field labels.
	 * @param array<string, mixed>  $resolver_payload Reserved/output values.
	 * @param array<string, string> $resolver_labels  Reserved/output labels.
	 * @return array{formula_deps: array<int, string>, plain_deps: array<int, string>, error: string|null}
	 */
	private function inspect_template( string $source, array $payload, array $labels, array $resolver_payload, array $resolver_labels ): array {
		$out = array(
			'formula_deps' => array(),
			'plain_deps'   => array(),
			'error'        => null,
		);
		if ( '' === $source ) {
			return $out;
		}
		$validation = $this->source_validator->validate_template( $source );
		if ( ! $validation->success ) {
			$out['error'] = $validation->error;
			return $out;
		}
		if ( str_starts_with( $source, '=' ) ) {
			$insp                = $this->formula_engine->inspect( substr( $source, 1 ) );
			$out['formula_deps'] = $insp['dependencies'];
			$out['error']        = $insp['error'];
			return $out;
		}
		if ( ! str_contains( $source, '(=' ) && ! str_contains( $source, '%' ) ) {
			return $out;
		}

		$scanned = Template_Resolver::scan_segments( $source, self::SEGMENT_LIMIT );
		if ( null !== $scanned['error'] ) {
			$out['error'] = $scanned['error'];
			return $out;
		}
		foreach ( $scanned['segments'] as $segment ) {
			if ( 'formula' === $segment['type'] ) {
				$insp                = $this->formula_engine->inspect( $segment['value'] );
				$out['formula_deps'] = array_merge( $out['formula_deps'], $insp['dependencies'] );
				$out['error']      ??= $insp['error'];
			} elseif ( str_contains( $segment['value'], '%' ) ) {
				$out['plain_deps'] = array_merge(
					$out['plain_deps'],
					Placeholder_Resolver::scan( $segment['value'], $payload, $labels, false, $resolver_payload, $resolver_labels )['dependencies']
				);
			}
		}
		return $out;
	}

	/**
	 * Build a pre-folded scope index for O(1) identifier resolution.
	 *
	 * @param array<string, mixed>               $payload          Ordinary keys.
	 * @param array<string, string>              $labels           Ordinary labels.
	 * @param array<string, mixed>               $reserved         Reserved keys.
	 * @param array<string, string>              $sensitive_labels Sensitive key => label map.
	 * @param array<string, array<string, true>> $output_owners    Pre-folded output owner sets.
	 * @return array{ordinary_keys: array<string, true>, sensitive_keys: array<string, true>, reserved_keys: array<string, true>, ordinary_label_counts: array<string, int>, sensitive_label_counts: array<string, int>, output_owners: array<string, array<string, true>>}
	 */
	private static function build_scope( array $payload, array $labels, array $reserved, array $sensitive_labels, array $output_owners ): array {
		$ordinary_keys          = array();
		$sensitive_keys         = array();
		$reserved_keys          = array();
		$ordinary_label_counts  = array();
		$sensitive_label_counts = array();

		foreach ( array_keys( $payload ) as $key ) {
			$ordinary_keys[ Formula_Variables::fold_identifier( (string) $key ) ] = true;
		}
		foreach ( $labels as $key => $label ) {
			$folded = array_key_exists( $key, $payload ) ? Formula_Variables::fold_identifier( $label ) : '';
			if ( '' !== $folded ) {
				$ordinary_label_counts[ $folded ] = ( $ordinary_label_counts[ $folded ] ?? 0 ) + 1;
			}
		}
		foreach ( $sensitive_labels as $key => $label ) {
			if ( '' === trim( (string) $key ) ) {
				continue;
			}
			$sensitive_keys[ Formula_Variables::fold_identifier( (string) $key ) ] = true;
			$folded = Formula_Variables::fold_identifier( $label );
			if ( '' !== $folded ) {
				$sensitive_label_counts[ $folded ] = ( $sensitive_label_counts[ $folded ] ?? 0 ) + 1;
			}
		}
		foreach ( array_keys( $reserved ) as $key ) {
			$reserved_keys[ Formula_Variables::fold_identifier( (string) $key ) ] = true;
		}

		return array(
			'ordinary_keys'          => $ordinary_keys,
			'sensitive_keys'         => $sensitive_keys,
			'reserved_keys'          => $reserved_keys,
			'ordinary_label_counts'  => $ordinary_label_counts,
			'sensitive_label_counts' => $sensitive_label_counts,
			'output_owners'          => $output_owners,
		);
	}

	/**
	 * @param array<string, string> $labels       Key-to-label map.
	 * @param array<string, int>    $label_counts Folded label frequencies.
	 * @return array<string, string>
	 */
	private static function unambiguous_labels( array $labels, array $label_counts ): array {
		return array_filter(
			$labels,
			static fn( string $label ): bool => 1 === ( $label_counts[ Formula_Variables::fold_identifier( $label ) ] ?? 0 )
		);
	}

	/**
	 * Collect folded output owner sets, per-action outputs, and effective settings in one pass.
	 *
	 * @param array<int, array<string, mixed>>    $actions              Action envelopes.
	 * @param array<string, array<string, mixed>> $definitions          Frozen action definitions.
	 * @param bool                                $allow_position_owner Whether missing IDs fall back to positional owners.
	 * @return array{owners: array<string, array<string, true>>, values: array<string, string>, labels: array<string, string>, by_action: array<int, array<int, array{key: string, name: string, type: string}>>, effective: array<int, array<string, mixed>>}
	 */
	private static function collect_output_metadata( array $actions, array $definitions, bool $allow_position_owner ): array {
		$owners    = array();
		$values    = array();
		$labels    = array();
		$by_action = array();
		$effective = array();

		foreach ( $actions as $position => $action ) {
			$type       = is_string( $action['type'] ?? null ) ? $action['type'] : '';
			$definition = is_array( $definitions[ $type ] ?? null ) ? $definitions[ $type ] : null;
			if ( null === $definition ) {
				continue;
			}
			$settings               = array_replace( is_array( $definition['defaults'] ?? null ) ? $definition['defaults'] : array(), is_array( $action['settings'] ?? null ) ? $action['settings'] : array() );
			$effective[ $position ] = $settings;
			$id                     = is_string( $action['id'] ?? null ) ? $action['id'] : '';
			$owner                  = '' !== $id ? $id : ( $allow_position_owner ? "__position_$position" : '' );

			$resolved = array();
			foreach ( $definition['outputs'] ?? array() as $output ) {
				if ( ! is_array( $output ) || ! is_string( $output['nameSetting'] ?? null ) ) {
					continue;
				}
				$raw  = $settings[ $output['nameSetting'] ] ?? '';
				$name = is_string( $raw ) ? trim( sanitize_text_field( $raw ) ) : '';
				$key  = '' !== $name ? Field_Key::base_from_label( $name ) : '';
				if ( '' === $key ) {
					continue;
				}
				$resolved[] = array(
					'key'  => $key,
					'name' => $name,
					'type' => is_string( $output['type'] ?? null ) ? $output['type'] : 'string',
				);
				if ( '' === $owner ) {
					continue;
				}
				$values[ $key ] = '1';
				$labels[ $key ] = $name;
				foreach ( array_unique( array( $name, $key ) ) as $alias ) {
					$folded = Formula_Variables::fold_identifier( $alias );
					if ( '' !== $folded ) {
						$owners[ $folded ][ $owner ] = true;
					}
				}
			}
			$by_action[ $position ] = $resolved;
		}

		return array(
			'owners'    => $owners,
			'values'    => $values,
			'labels'    => $labels,
			'by_action' => $by_action,
			'effective' => $effective,
		);
	}

	/**
	 * @param array<string, mixed> $control Control definition.
	 * @return array<int, array{source: string, allow_sensitive: bool}>
	 */
	private static function control_templates( array $control, mixed $value ): array {
		$type = $control['type'] ?? '';
		if ( in_array( $type, array( 'text', 'textarea' ), true ) && is_string( $value ) && ( true === ( $control['placeholders'] ?? false ) || true === ( $control['formulas'] ?? false ) ) ) {
			return array(
				array(
					'source'          => $value,
					'allow_sensitive' => true === ( $control['sensitivePlaceholders'] ?? false ),
				),
			);
		}
		if ( 'key_value' !== $type || ! is_array( $value ) ) {
			return array();
		}

		$entries = array();
		foreach ( $value as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( true === ( $control['keyPlaceholders'] ?? false ) && is_string( $row['key'] ?? null ) ) {
				$entries[] = array(
					'source'          => $row['key'],
					'allow_sensitive' => false,
				);
			}
			if ( ( true === ( $control['valuePlaceholders'] ?? false ) || true === ( $control['formulas'] ?? false ) ) && is_string( $row['value'] ?? null ) ) {
				$entries[] = array(
					'source'          => $row['value'],
					'allow_sensitive' => false,
				);
			}
		}
		return $entries;
	}

	/**
	 * @param array{ordinary_keys: array<string, true>, sensitive_keys: array<string, true>, reserved_keys: array<string, true>, ordinary_label_counts: array<string, int>, sensitive_label_counts: array<string, int>, output_owners: array<string, array<string, true>>} $scope Pre-folded scope.
	 * @return array{0: string, 1: string|null}
	 */
	private static function resolve_identifier( string $identifier, array $scope, bool $allow_sensitive ): array {
		$folded = Formula_Variables::fold_identifier( $identifier );
		if ( isset( $scope['ordinary_keys'][ $folded ] ) || ( $allow_sensitive && isset( $scope['sensitive_keys'][ $folded ] ) ) ) {
			return array( 'field', null );
		}
		if ( isset( $scope['reserved_keys'][ $folded ] ) ) {
			return array( 'reserved', null );
		}
		$label_count = ( $scope['ordinary_label_counts'][ $folded ] ?? 0 ) + ( $allow_sensitive ? ( $scope['sensitive_label_counts'][ $folded ] ?? 0 ) : 0 );
		if ( 1 === $label_count ) {
			return array( 'field', null );
		}
		if ( $label_count > 1 ) {
			return array( 'ambiguous', null );
		}
		$owners = $scope['output_owners'][ $folded ] ?? array();
		$count  = count( $owners );
		return 1 === $count ? array( 'output', (string) array_key_first( $owners ) ) : array( $count > 1 ? 'ambiguous' : 'missing', null );
	}

	/**
	 * @param array{available: array<string, array{inputType: string, source: string}>, ambiguous: array<string, true>} $direct Direct namespace.
	 * @param-out array{available: array<string, array{inputType: string, source: string}>, ambiguous: array<string, true>} $direct
	 */
	private static function register_direct_entry( array &$direct, string $key, string $input_type, string $source ): void {
		if ( isset( $direct['available'][ $key ] ) || isset( $direct['ambiguous'][ $key ] ) ) {
			unset( $direct['available'][ $key ] );
			$direct['ambiguous'][ $key ] = true;
			return;
		}
		$direct['available'][ $key ] = array(
			'inputType' => $input_type,
			'source'    => $source,
		);
	}

	private static function dynamic_code( string $code ): string {
		return match ( $code ) {
			'formula_unknown_variable'   => 'action_field_reference_missing',
			'formula_ambiguous_variable' => 'action_field_reference_ambiguous',
			default                      => 'action_field_reference_invalid',
		};
	}

	private static function preflight_error(): \WP_Error {
		return new \WP_Error(
			'pwforms_validation_failed',
			__( 'The submission could not be completed because its actions are not safely configured.', 'presswow-forms' ),
			array( 'status' => 400 )
		);
	}
}
