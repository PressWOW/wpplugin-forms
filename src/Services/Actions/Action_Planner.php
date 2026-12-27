<?php
/**
 * Deterministic submission action planner.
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
 * Applies action cardinality and execution priority before provider side effects.
 */
final class Action_Planner {

	private Formula_Engine $formula_engine;
	private Template_Resolver $template_resolver;

	public function __construct( private Action_Type_Registry $registry ) {
		$this->formula_engine    = new Formula_Engine();
		$this->template_resolver = new Template_Resolver( $this->formula_engine );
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
	 * Read/persistence normalization must never turn an invalid execution plan
	 * into an apparently absent action list and thereby activate legacy defaults.
	 *
	 * @param array<int, array<string, mixed>> $actions Structurally normalized envelopes.
	 * @return array<int, array<string, mixed>>
	 */
	public function normalize( array $actions ): array {
		return $this->repair_duplicate_ids( $this->prune_singletons( $actions ) );
	}

	/**
	 * Build one stable dependency-aware execution plan.
	 *
	 * Each edge is `[ prerequisite action ID, dependent action ID ]`.
	 *
	 * @param array<int, array<string, mixed>> $actions Structurally normalized envelopes.
	 * @param array<int, mixed> $dependency_edges Explicit ordering edges from the future dependency compiler seam.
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
	 * @param array<string, bool>              $invalid_action_ids Actions known to be unsafe from definition-driven integrity checks.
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
	 * @param array<int, array<string, mixed>> $actions            Action envelopes.
	 * @param array<string, mixed>             $payload            Submitted values.
	 * @param array<string, string>            $labels             Submitted labels.
	 * @param array<string, mixed>             $reserved           Server-owned values.
	 * @param array<int, mixed>                $explicit_edges     Explicit edges.
	 * @param array<string, bool>              $invalid_action_ids Actions known to be unsafe from definition-driven integrity checks.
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
		$dependency_edges = array_merge( $compiled['edges'], $explicit_edges );
		$nodes            = array();
		$order            = array();
		foreach ( $actions as $position => $action ) {
			$id = is_string( $action['id'] ?? null ) ? $action['id'] : '';
			if ( '' === $id || isset( $nodes[ $id ] ) ) {
				$id = "__position_$position";
			}
			$nodes[ $id ] = $action;
			$order[ $id ] = $position;
		}

		$incoming = array_fill_keys( array_keys( $nodes ), 0 );
		$outgoing = array_fill_keys( array_keys( $nodes ), array() );
		foreach ( $dependency_edges as $edge ) {
			if ( ! is_array( $edge ) || 2 !== count( $edge ) ) {
				continue;
			}
			$before = $edge[0];
			$after  = $edge[1];
			if ( ! is_string( $before ) || ! is_string( $after ) || $before === $after || ! isset( $nodes[ $before ], $nodes[ $after ] ) || isset( $outgoing[ $before ][ $after ] ) ) {
				continue;
			}
			$outgoing[ $before ][ $after ] = true;
			++$incoming[ $after ];
		}
		$blocker_closure = $this->blocker_prerequisite_closure( $nodes, $outgoing );
		if ( $strict && array_intersect_key( array_replace( $compiled['diagnostics'], $invalid_action_ids ), $blocker_closure ) ) {
			return new Action_Plan( array(), $this->preflight_error() );
		}

		$planned       = array();
		$used          = array();
		$total         = count( $nodes );
		$planned_count = 0;
		while ( $planned_count < $total ) {
			$ready = array_keys(
				array_filter(
					$incoming,
					static fn( int $count, string $id ): bool => 0 === $count && ! isset( $used[ $id ] ),
					ARRAY_FILTER_USE_BOTH
				)
			);
			if ( array() === $ready ) {
				break;
			}
			usort(
				$ready,
				function ( string $left, string $right ) use ( $nodes, $order, $blocker_closure ): int {
					$left_blocking  = $this->registry->is_blocking( (string) ( $nodes[ $left ]['type'] ?? '' ) );
					$right_blocking = $this->registry->is_blocking( (string) ( $nodes[ $right ]['type'] ?? '' ) );
					$left_priority  = isset( $blocker_closure[ $left ] ) ? 0 : 1;
					$right_priority = isset( $blocker_closure[ $right ] ) ? 0 : 1;
					if ( $left_priority !== $right_priority ) {
						return $left_priority <=> $right_priority;
					}
					return $left_blocking === $right_blocking ? $order[ $left ] <=> $order[ $right ] : ( $left_blocking ? -1 : 1 );
				}
			);
			$id          = $ready[0];
			$used[ $id ] = true;
			$planned[]   = $nodes[ $id ];
			++$planned_count;
			foreach ( array_keys( $outgoing[ $id ] ) as $dependent ) {
				--$incoming[ $dependent ];
			}
		}

		if ( $planned_count < $total ) {
			$unresolved = array_fill_keys( array_values( array_diff( array_keys( $nodes ), array_keys( $used ) ) ), true );
			if ( array_intersect_key( $unresolved, $blocker_closure ) ) {
				return new Action_Plan( array(), $this->preflight_error() );
			}
		}

		return new Action_Plan( $planned );
	}

	/**
	 * @param array<int, array<string, mixed>> $actions Action envelopes.
	 * @return array<int, array<string, mixed>>
	 */
	private function repair_duplicate_ids( array $actions ): array {
		$used = array();
		foreach ( $actions as $position => &$action ) {
			$id  = is_string( $action['id'] ?? null ) ? $action['id'] : '';
			$key = strtolower( $id );
			if ( '' === $id || isset( $used[ $key ] ) ) {
				$seed = $position . "\n" . (string) ( $action['type'] ?? '' ) . "\n" . wp_json_encode( $action );
				$id   = 'legacy-' . substr( hash( 'sha256', $seed ), 0, 32 );
				$key  = strtolower( $id );
				while ( isset( $used[ $key ] ) ) {
					$id  = 'legacy-' . substr( hash( 'sha256', $id ), 0, 32 );
					$key = strtolower( $id );
				}
				$action['id'] = $id;
			}
			$used[ $key ] = true;
		}
		unset( $action );
		return $actions;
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
		$definitions   = $this->registry->editor_definitions();
		$owners        = array();
		$output_values = array();
		$output_labels = array();
		foreach ( $actions as $action ) {
			$id         = (string) ( $action['id'] ?? '' );
			$type       = (string) ( $action['type'] ?? '' );
			$settings   = is_array( $action['settings'] ?? null ) ? $action['settings'] : array();
			$definition = $definitions[ $type ] ?? null;
			if ( '' === $id || ! is_array( $definition ) ) {
				continue;
			}
			$settings = array_replace( $definition['defaults'] ?? array(), $settings );
			foreach ( $definition['outputs'] ?? array() as $output ) {
				if ( ! is_array( $output ) || ! is_string( $output['nameSetting'] ?? null ) ) {
					continue;
				}
				$name = trim( sanitize_text_field( (string) ( $settings[ $output['nameSetting'] ] ?? '' ) ) );
				if ( '' === $name ) {
					continue;
				}
				$key = Field_Key::base_from_label( $name );
				foreach ( array_unique( array( $name, $key ) ) as $alias ) {
					if ( '' !== $alias ) {
						$folded              = Formula_Variables::fold_identifier( $alias );
						$owners[ $folded ][] = $id;
						if ( '' !== $key ) {
							$output_values[ $key ] = '1';
							$output_labels[ $key ] = $name;
						}
					}
				}
			}
		}

		$resolver_values = $reserved;
		foreach ( $output_values as $key => $value ) {
			if ( ! array_key_exists( $key, $payload ) && ! array_key_exists( $key, $resolver_values ) ) {
				$resolver_values[ $key ] = $value;
			}
		}
		$edges          = array();
		$diagnostics    = array();
		$blocking_error = null;
		$direct_owners  = array();
		foreach ( $actions as $action ) {
			$id         = (string) ( $action['id'] ?? '' );
			$type       = (string) ( $action['type'] ?? '' );
			$settings   = is_array( $action['settings'] ?? null ) ? $action['settings'] : array();
			$definition = $definitions[ $type ] ?? null;
			if ( is_array( $definition ) ) {
				$settings = array_replace( $definition['defaults'] ?? array(), $settings );
			}
			$dependencies           = array();
			$sensitive_dependencies = array();
			$inspection_error       = null;
			$requirement            = (string) ( $action['requirement'] ?? '' );
			if ( str_starts_with( $requirement, '=' ) ) {
				$inspection       = $this->formula_engine->inspect( substr( $requirement, 1 ) );
				$dependencies     = $inspection['dependencies'];
				$inspection_error = $inspection['error'];
			}
			if ( is_array( $definition ) ) {
				foreach ( $definition['controls'] ?? array() as $control ) {
					if ( is_array( $control ) ) {
						$control_result         = $this->control_dependencies( $control, $settings, $payload, $labels, $resolver_values, $output_labels, $direct_owners );
						$dependencies           = array_merge( $dependencies, $control_result['dependencies'] );
						$sensitive_dependencies = array_merge( $sensitive_dependencies, $control_result['sensitive_dependencies'] );
						$inspection_error       = $inspection_error ?? $control_result['error'];
						foreach ( $control_result['direct_owners'] as $owner ) {
							$edges[] = array( $owner, $id );
						}
					}
				}
			}
			$is_blocking = $this->registry->is_blocking( $type );
			if ( $strict && $is_blocking && null !== $inspection_error ) {
				$blocking_error = $this->preflight_error();
				break;
			}
			if ( null !== $inspection_error ) {
				$diagnostics[ $id ] = true;
			}
			foreach ( array_unique( $dependencies ) as $dependency ) {
				$resolved = $this->resolve_dependency( (string) $dependency, $payload, $labels, $reserved, $owners, array() );
				if ( 'output' === $resolved['kind'] && 1 === count( $resolved['owners'] ) ) {
					$edges[] = array( $resolved['owners'][0], $id );
					continue;
				}
				if ( $strict && $is_blocking && in_array( $resolved['kind'], array( 'missing', 'ambiguous' ), true ) ) {
					$blocking_error = $this->preflight_error();
					break 2;
				}
				if ( in_array( $resolved['kind'], array( 'missing', 'ambiguous' ), true ) ) {
					$diagnostics[ $id ] = true;
				}
			}
			foreach ( array_unique( $sensitive_dependencies ) as $dependency ) {
				$resolved = $this->resolve_dependency( (string) $dependency, $payload, $labels, $reserved, $owners, $sensitive_labels );
				if ( 'output' === $resolved['kind'] && 1 === count( $resolved['owners'] ) ) {
					$edges[] = array( $resolved['owners'][0], $id );
					continue;
				}
				if ( $strict && $is_blocking && in_array( $resolved['kind'], array( 'missing', 'ambiguous' ), true ) ) {
					$blocking_error = $this->preflight_error();
					break 2;
				}
				if ( in_array( $resolved['kind'], array( 'missing', 'ambiguous' ), true ) ) {
					$diagnostics[ $id ] = true;
				}
			}
			if ( is_array( $definition ) ) {
				foreach ( $definition['outputs'] ?? array() as $output ) {
					if ( ! is_array( $output ) || ! is_string( $output['nameSetting'] ?? null ) ) {
						continue;
					}
					$name = trim( sanitize_text_field( (string) ( $settings[ $output['nameSetting'] ] ?? '' ) ) );
					$key  = Field_Key::base_from_label( $name );
					if ( '' !== $key ) {
						$direct_owners[ $key ][] = $id;
					}
				}
			}
		}

		return array(
			'edges'          => $edges,
			'diagnostics'    => $diagnostics,
			'blocking_error' => $blocking_error,
		);
	}

	/**
	 * @param array<string, mixed>  $control Control definition.
	 * @param array<string, mixed>  $settings Action settings.
	 * @param array<string, mixed>  $payload Known output aliases.
	 * @param array<string, string> $labels Known output labels.
	 * @param array<string, mixed>  $resolver_payload Resolver-only values.
	 * @param array<string, string> $resolver_labels Resolver-only labels.
	 * @param array<string, array<int, string>> $direct_owners Prior output owners by canonical direct key.
	 * @return array{dependencies: array<int, string>, sensitive_dependencies: array<int, string>, direct_owners: array<int, string>, error: string|null}
	 */
	private function control_dependencies(
		array $control,
		array $settings,
		array $payload,
		array $labels,
		array $resolver_payload,
		array $resolver_labels,
		array $direct_owners
	): array {
		if ( ! Action_Definition_Validator::is_control_visible( $control, $settings ) ) {
			return array(
				'dependencies'           => array(),
				'sensitive_dependencies' => array(),
				'direct_owners'          => array(),
				'error'                  => null,
			);
		}
		$key   = is_string( $control['key'] ?? null ) ? $control['key'] : '';
		$value = $settings[ $key ] ?? null;
		if ( 'field' === ( $control['type'] ?? '' ) && is_string( $value ) ) {
			$reference = trim( $value );
			$owners    = array_values( array_unique( $direct_owners[ $reference ] ?? array() ) );
			return array(
				'dependencies'           => array(),
				'sensitive_dependencies' => array(),
				'direct_owners'          => array_key_exists( $reference, $payload ) || 1 !== count( $owners ) ? array() : $owners,
				'error'                  => 1 < count( $owners ) ? 'action_output_ambiguous' : null,
			);
		}
		if ( in_array( $control['type'] ?? '', array( 'text', 'textarea' ), true ) && is_string( $value ) && ( true === ( $control['placeholders'] ?? false ) || true === ( $control['formulas'] ?? false ) ) ) {
			$allow_sensitive = true === ( $control['sensitivePlaceholders'] ?? false );
			$result          = $this->template_resolver->resolve(
				$value,
				$payload,
				$labels,
				false,
				false,
				true,
				false,
				$resolver_payload,
				$resolver_labels
			);
			return array(
				'dependencies'           => $allow_sensitive ? array() : $result->dependencies,
				'sensitive_dependencies' => $allow_sensitive ? $result->dependencies : array(),
				'direct_owners'          => array(),
				'error'                  => $result->success ? null : $result->code,
			);
		}
		if ( 'key_value' !== ( $control['type'] ?? '' ) || ! is_array( $value ) ) {
			return array(
				'dependencies'           => array(),
				'sensitive_dependencies' => array(),
				'direct_owners'          => array(),
				'error'                  => null,
			);
		}
		$dependencies = array();
		$error        = null;
		foreach ( $value as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( true === ( $control['keyPlaceholders'] ?? false ) && is_string( $row['key'] ?? null ) ) {
				$result       = $this->template_resolver->resolve( $row['key'], $payload, $labels, false, false, true, false, $resolver_payload, $resolver_labels );
				$dependencies = array_merge( $dependencies, $result->dependencies );
				$error        = $error ?? ( $result->success ? null : $result->code );
			}
			if ( ( true === ( $control['valuePlaceholders'] ?? false ) || true === ( $control['formulas'] ?? false ) ) && is_string( $row['value'] ?? null ) ) {
				$result       = $this->template_resolver->resolve( $row['value'], $payload, $labels, false, false, true, false, $resolver_payload, $resolver_labels );
				$dependencies = array_merge( $dependencies, $result->dependencies );
				$error        = $error ?? ( $result->success ? null : $result->code );
			}
		}
		return array(
			'dependencies'           => $dependencies,
			'sensitive_dependencies' => array(),
			'direct_owners'          => array(),
			'error'                  => $error,
		);
	}

	/**
	 * Resolve one authored identifier using runtime namespace precedence.
	 *
	 * @param array<string, mixed>              $payload          Submitted values.
	 * @param array<string, string>             $labels           Submitted labels.
	 * @param array<string, mixed>              $reserved         Reserved values.
	 * @param array<string, array<int, string>> $owners           Output owners by folded key/name.
	 * @param array<string, string>             $sensitive_labels Present Password keys mapped to safe labels.
	 * @return array{kind: string, owners: array<int, string>}
	 */
	private function resolve_dependency( string $identifier, array $payload, array $labels, array $reserved, array $owners, array $sensitive_labels ): array {
		$folded = Formula_Variables::fold_identifier( $identifier );
		foreach ( array_keys( $payload ) as $key ) {
			if ( Formula_Variables::fold_identifier( (string) $key ) === $folded ) {
				return array(
					'kind'   => 'field',
					'owners' => array(),
				);
			}
		}
		$present_sensitive = array();
		foreach ( $sensitive_labels as $key => $label ) {
			if ( '' !== trim( (string) $key ) ) {
				$present_sensitive[ $key ] = $label;
			}
		}
		foreach ( array_keys( $present_sensitive ) as $key ) {
			if ( Formula_Variables::fold_identifier( (string) $key ) === $folded ) {
				return array(
					'kind'   => 'field',
					'owners' => array(),
				);
			}
		}
		foreach ( array_keys( $reserved ) as $key ) {
			if ( Formula_Variables::fold_identifier( (string) $key ) === $folded ) {
				return array(
					'kind'   => 'reserved',
					'owners' => array(),
				);
			}
		}
		$field_labels = 0;
		foreach ( $labels as $key => $label ) {
			if ( array_key_exists( $key, $payload ) && Formula_Variables::fold_identifier( $label ) === $folded ) {
				++$field_labels;
			}
		}
		foreach ( $present_sensitive as $label ) {
			if ( '' !== trim( $label ) && Formula_Variables::fold_identifier( $label ) === $folded ) {
				++$field_labels;
			}
		}
		if ( 1 === $field_labels ) {
			return array(
				'kind'   => 'field',
				'owners' => array(),
			);
		}
		if ( $field_labels > 1 ) {
			return array(
				'kind'   => 'ambiguous',
				'owners' => array(),
			);
		}
		$output_owners = array_values( array_unique( $owners[ $folded ] ?? array() ) );
		if ( 1 === count( $output_owners ) ) {
			return array(
				'kind'   => 'output',
				'owners' => $output_owners,
			);
		}
		return array(
			'kind'   => count( $output_owners ) > 1 ? 'ambiguous' : 'missing',
			'owners' => $output_owners,
		);
	}

	private function preflight_error(): \WP_Error {
		return new \WP_Error(
			'pwforms_validation_failed',
			__( 'The submission could not be completed because its actions are not safely configured.', 'presswow-forms' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * @param array<string, array<string, mixed>> $nodes Plan nodes.
	 * @param array<string, array<string, bool>>  $outgoing Dependency adjacency map.
	 * @return array<string, bool>
	 */
	private function blocker_prerequisite_closure( array $nodes, array $outgoing ): array {
		$incoming = array_fill_keys( array_keys( $nodes ), array() );
		foreach ( $outgoing as $before => $dependents ) {
			foreach ( array_keys( $dependents ) as $after ) {
				$incoming[ $after ][ $before ] = true;
			}
		}
		$closure = array();
		$pending = array();
		foreach ( $nodes as $id => $action ) {
			$type = (string) ( $action['type'] ?? '' );
			if ( $this->registry->is_blocking( $type ) || $this->registry->is_sensitive( $type ) ) {
				$closure[ $id ] = true;
				$pending[]      = $id;
			}
		}
		while ( array() !== $pending ) {
			$id = array_pop( $pending );
			foreach ( array_keys( $incoming[ $id ] ?? array() ) as $prerequisite ) {
				if ( ! isset( $closure[ $prerequisite ] ) ) {
					$closure[ $prerequisite ] = true;
					$pending[]                = $prerequisite;
				}
			}
		}
		return $closure;
	}
}
