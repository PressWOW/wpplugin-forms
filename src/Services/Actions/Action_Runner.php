<?php
/**
 * Submission action runner.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

use Closure;
use PressWOW\Forms\Services\Formulas\Formula_Engine;
use PressWOW\Forms\Services\Formulas\Formula_Variables;
use Throwable;

/**
 * Holds the action-type registry and runs an ordered action list.
 *
 * Every run is try/catch-wrapped and recorded. Ordinary failures remain
 * non-blocking; a failed blocking action stops the remaining actions and
 * exposes a safe visitor-facing error through the result aggregate.
 */
final class Action_Runner {
	/** Request-scoped durable aggregate guard, restored across re-entrant runs. */
	private ?\Closure $continuation_guard = null;

	/**
	 * Frozen request registry, shared in production and isolated for direct use.
	 */
	private Action_Type_Registry $registry;

	/**
	 * Resolver sharing the exact frozen registry used for execution.
	 */
	private Action_Resolver $resolver;

	/**
	 * Monotonic clock.
	 *
	 * @var Closure(): float
	 */
	private Closure $clock;

	private Formula_Engine $formula_engine;

	/**
	 * Constructor.
	 *
	 * Production passes the request-scoped registry after arranging its `init`
	 * priority-5 freeze. Direct callers may pass the historical handler array (or
	 * omit it for isolated built-ins); that creates and immediately freezes an
	 * isolated registry.
	 *
	 * @param Action_Type_Registry|array<int|string, Action_Type>|null $registry_or_types Shared registry or legacy handler list.
	 * @param (callable(): float)|null                                $clock             Optional monotonic clock.
	 * @param Formula_Engine|null                                     $formula_engine    Shared condition evaluator.
	 */
	public function __construct(
		Action_Type_Registry|array|null $registry_or_types = null,
		?callable $clock = null,
		?Formula_Engine $formula_engine = null
	) {
		if ( $registry_or_types instanceof Action_Type_Registry ) {
			$this->registry = $registry_or_types;
		} elseif ( null === $registry_or_types ) {
			$this->registry = Action_Type_Registry::default_frozen();
		} else {
			$this->registry = new Action_Type_Registry( $registry_or_types );
			$this->registry->freeze();
		}

		$this->resolver       = new Action_Resolver( $this->registry );
		$this->clock          = null === $clock
			? static fn(): float => hrtime( true ) / 1_000_000_000
			: Closure::fromCallable( $clock );
		$this->formula_engine = $formula_engine ?? new Formula_Engine();
	}

	/**
	 * Run every action in order, collecting per-action results.
	 *
	 * @param array<int, mixed> $actions Ordered action configs (each with a `type`).
	 * @param Action_Context    $context Submission context.
	 * @param Transient_Field_Bag|null $sensitive_fields Request-scoped Password values.
	 * @param array<int, array<string, mixed>>|null $field_descriptors Authoritative saved form fields. Null preserves legacy direct-runner behavior.
	 * @return Action_Results
	 */
	public function run_all(
		array $actions,
		Action_Context $context,
		?Transient_Field_Bag $sensitive_fields = null,
		?array $field_descriptors = null
	): Action_Results {
		$sensitive_labels = $sensitive_fields?->preflight_labels() ?? array();
		$plan             = null === $field_descriptors
			? $this->resolver->preflight_structure( $actions, $context, array(), $sensitive_labels )
			: $this->preflight( $actions, $context, $field_descriptors, $sensitive_labels );

		return $this->run_plan( $plan, $context, $sensitive_fields );
	}

	/**
	 * Reconcile and preflight one exact action/field generation without side effects.
	 *
	 * @param array<int, mixed>                $actions           Ordered action configs.
	 * @param array<int, array<string, mixed>> $field_descriptors Authoritative field descriptors.
	 * @param array<string, string>            $sensitive_labels  Present Password keys mapped to safe labels.
	 */
	public function preflight( array $actions, Action_Context $context, array $field_descriptors, array $sensitive_labels = array() ): Action_Plan {
		$actions   = $this->resolver->normalize_structure( $actions );
		$integrity = ( new Action_Field_Reference_Integrity() )->reconcile(
			$actions,
			$this->registry->editor_definitions(),
			$field_descriptors
		);
		foreach ( $integrity['diagnostics'] as $diagnostic ) {
			if ( true === ( $diagnostic['critical'] ?? false ) ) {
				return new Action_Plan( array(), $this->reference_preflight_error(), $integrity['diagnostics'] );
			}
		}

		$invalid_action_ids = array();
		foreach ( $integrity['diagnostics'] as $diagnostic ) {
			$id = is_string( $diagnostic['actionId'] ?? null ) ? $diagnostic['actionId'] : '';
			if ( '' !== $id ) {
				$invalid_action_ids[ $id ] = true;
			}
		}
		$plan = $this->resolver->preflight_structure( $integrity['actions'], $context, $invalid_action_ids, $sensitive_labels );
		return new Action_Plan( $plan->actions, $plan->blocking_error, $integrity['diagnostics'] );
	}

	/** Execute one already-authorized plan without reading field authority again. */
	public function run_plan( Action_Plan $plan, Action_Context $context, ?Transient_Field_Bag $sensitive_fields = null, ?callable $continuation_guard = null ): Action_Results {
		$previous_guard           = $this->continuation_guard;
		$this->continuation_guard = null === $continuation_guard ? null : \Closure::fromCallable( $continuation_guard );
		try {
			return $this->run_plan_guarded( $plan, $context, $sensitive_fields );
		} finally {
			$this->continuation_guard = $previous_guard;
		}
	}

	/** Execute an authorized plan while the public entrypoint owns guard lifetime. */
	private function run_plan_guarded( Action_Plan $plan, Action_Context $context, ?Transient_Field_Bag $sensitive_fields ): Action_Results {
		$started_at         = $this->now();
		$deadline           = $started_at + $this->deadline_seconds();
		$fields             = Field_Bag::from_maps( $context->payload, $context->labels );
		$results            = new Action_Results( $fields );
		$invalid_references = array();
		if ( null !== $plan->blocking_error ) {
			$results->set_blocking_error( $plan->blocking_error );
			return $results;
		}
		foreach ( $plan->diagnostics as $diagnostic ) {
			$id = is_string( $diagnostic['actionId'] ?? null ) ? $diagnostic['actionId'] : '';
			if ( '' !== $id ) {
				$invalid_references[ $id ][] = $diagnostic;
			}
		}
		$actions     = $plan->actions;
		$definitions = $this->registry->editor_definitions();

		foreach ( $actions as $action ) {
			$id              = (string) $action['id'];
			$type            = (string) $action['type'];
			$requirement     = (string) $action['requirement'];
			$settings        = $action['settings'];
			$config          = $settings;
			$config['type']  = $type;
			$hook_context    = $context
				->with_fields( $fields )
				->with_deadline( $deadline, $this->clock );
			$handler_context = $context
				->with_fields( $fields )
				->with_deadline( $deadline, $this->clock );
			$definition      = $definitions[ $type ] ?? null;
			$handler         = $this->registry->get( $type );
			$label           = is_array( $definition )
				? sanitize_text_field( (string) ( $definition['label'] ?? $type ) )
				: $type;

			if ( isset( $invalid_references[ $id ] ) ) {
				$result = Action_Result::skip(
					'action_field_reference_invalid',
					__( 'The action was skipped because one or more saved field references are no longer valid.', 'presswow-forms' ),
					array( 'diagnostics' => $invalid_references[ $id ] )
				);
				$this->record_result( $results, $id, $type, $label, $config, $result, $hook_context );
				continue;
			}

			if ( $hook_context->remaining_time() <= 0.0 ) {
				$result = Action_Result::skip(
					'action_deadline_exceeded',
					__( 'The action was skipped because the total action deadline was exhausted.', 'presswow-forms' )
				);
				$this->record_result( $results, $id, $type, $label, $config, $result, $hook_context );
				if ( $handler instanceof Action_Type && $this->registry->is_blocking( $type ) ) {
					$results->set_blocking_error(
						new \WP_Error(
							'pwforms_validation_failed',
							__( 'The submission could not be completed before its action deadline.', 'presswow-forms' ),
							array( 'status' => 400 )
						)
					);
					break;
				}
				continue;
			}

			if ( '' !== $requirement ) {
				$condition = $this->formula_engine->evaluate_condition(
					$requirement,
					$this->formula_variables( $fields )
				);
				if ( ! $condition->success ) {
					$result = Action_Result::skip(
						'action_requirement_invalid',
						__( 'The action was skipped because its requirement could not be evaluated.', 'presswow-forms' )
					);
					$this->record_result( $results, $id, $type, $label, $config, $result, $hook_context );
					if ( $handler instanceof Action_Type && $this->registry->is_blocking( $type ) ) {
						$this->block_after_failure( $handler, Action_Result::fail( $result->code, $result->message ), $results );
						break;
					}
					continue;
				}
				if ( true !== $condition->value ) {
					$result = Action_Result::skip(
						'action_requirement_false',
						__( 'The action was skipped because its requirement was not met.', 'presswow-forms' )
					);
					$this->record_result( $results, $id, $type, $label, $config, $result, $hook_context );
					continue;
				}
			}

			if ( ! $handler instanceof Action_Type ) {
				$result = Action_Result::skip(
					'action_type_unavailable',
					sprintf(
						/* translators: %s: unavailable action type slug. */
						__( 'Action type unavailable: %s', 'presswow-forms' ),
						$type
					)
				);
				$this->record_result( $results, $id, $type, $label, $config, $result, $hook_context );
				continue;
			}

			if ( is_array( $definition ) ) {
				$config         = array_replace( $definition['defaults'] ?? array(), $settings );
				$config['type'] = $type;
			}

			try {
				$config         = $handler->sanitize( $config );
				$config['type'] = $type;
			} catch ( Throwable $exception ) {
				unset( $exception );
				$result = Action_Result::fail( 'action_sanitize_exception', __( 'The action configuration is invalid.', 'presswow-forms' ) );
				$this->record_result( $results, $id, $type, $label, $config, $result, $hook_context );
				if ( $this->block_after_failure( $handler, $result, $results ) ) {
					break;
				}
				continue;
			}

			if ( $handler_context->remaining_time() <= 0.0 ) {
				$result = Action_Result::skip(
					'action_deadline_exceeded',
					__( 'The action was skipped because the total action deadline was exhausted.', 'presswow-forms' )
				);
				$this->record_result( $results, $id, $type, $label, $config, $result, $hook_context );
				if ( $this->registry->is_blocking( $type ) ) {
					$results->set_blocking_error(
						new \WP_Error(
							'pwforms_validation_failed',
							__( 'The submission could not be completed before its action deadline.', 'presswow-forms' ),
							array( 'status' => 400 )
						)
					);
					break;
				}
				continue;
			}

			try {
				if ( $handler instanceof Sensitive_Action_Type && null !== $sensitive_fields ) {
					$references = $handler->sensitive_field_references( $config );
					$scoped     = $sensitive_fields->scope( $references );
					$result     = $handler->run_sensitive( $config, $handler_context, $scoped );
					$result     = $scoped->redact_result( $result );
				} else {
					$result = $handler->run( $config, $handler_context );
				}
			} catch ( Throwable $exception ) {
				unset( $exception );
				$result = Action_Result::fail(
					'action_exception',
					__( 'The action could not be completed.', 'presswow-forms' )
				);
			}

			$accepted = array();
			if ( $result->success && is_array( $definition ) ) {
				$accepted = $this->accept_outputs( $definition, $config, $result->outputs, $fields, $id, $type );
			}
			$result = $result->with_outputs( $accepted );

			$this->record_result( $results, $id, $type, $label, $config, $result, $hook_context );
			if ( $this->block_after_failure( $handler, $result, $results ) ) {
				break;
			}
		}

		return $results;
	}

	private function block_after_failure( Action_Type $handler, Action_Result $result, Action_Results $results ): bool {
		if ( $result->success || 'failed' !== $result->status ) {
			return false;
		}

		try {
			if ( ! $handler->is_blocking() ) {
				return false;
			}
		} catch ( Throwable ) {
			return false;
		}

		try {
			$error = $handler->blocking_error( $result );
		} catch ( Throwable ) {
			$error = new \WP_Error(
				'pwforms_validation_failed',
				__( 'The submission could not be completed.', 'presswow-forms' ),
				array( 'status' => 400 )
			);
		}
		$results->set_blocking_error( $error );

		return true;
	}

	/**
	 * Build action-condition variables from the current ordered field snapshot.
	 */
	private function formula_variables( Field_Bag $fields ): Formula_Variables {
		$descriptors = array_map(
			static fn( array $entry ): array => array(
				'key'   => $entry['key'],
				'label' => $entry['label'],
			),
			$fields->entries()
		);

		return new Formula_Variables( $descriptors, $fields->payload() );
	}

	/**
	 * Validate, merge, and snapshot successful configurable output slots.
	 *
	 * @param array<string, mixed>     $definition Valid normalized definition.
	 * @param array<string, mixed>     $config     Runtime-sanitized flat config.
	 * @param array<int|string, mixed> $raw_outputs Raw provider slot map.
	 * @param Field_Bag                $fields     Current accumulated fields.
	 * @param string                   $id         Stable action ID.
	 * @param string                   $type       Action type.
	 * @return array<int, array<string, mixed>>
	 */
	private function accept_outputs(
		array $definition,
		array $config,
		array $raw_outputs,
		Field_Bag $fields,
		string $id,
		string $type
	): array {
		$accepted = array();

		foreach ( $definition['outputs'] ?? array() as $slot => $slot_definition ) {
			if ( ! is_string( $slot ) || ! is_array( $slot_definition ) || ! array_key_exists( $slot, $raw_outputs ) ) {
				continue;
			}

			$name_setting = $slot_definition['nameSetting'] ?? null;
			if ( ! is_string( $name_setting ) || ! array_key_exists( $name_setting, $config ) ) {
				continue;
			}

			$output = Action_Output_Validator::validate( $slot_definition, $config[ $name_setting ], $raw_outputs[ $slot ] );
			if ( null === $output ) {
				continue;
			}

			$record = $fields->put_output( $output['name'], $output['value'], $output['type'], $id, $type, $slot );
			if ( null !== $record ) {
				$accepted[] = $record;
			}
		}

		return $accepted;
	}

	/**
	 * Store a result and fire the unchanged four-argument public hook.
	 *
	 * @param Action_Results             $results Aggregate.
	 * @param string                     $id      Stable action ID.
	 * @param string                     $type    Action type.
	 * @param string                     $label   Registered label or type fallback.
	 * @param array<string, mixed>       $config  Flat runtime config.
	 * @param Action_Result              $result  Final action result.
	 * @param Action_Context             $context Pre-action field snapshot.
	 */
	private function record_result(
		Action_Results $results,
		string $id,
		string $type,
		string $label,
		array $config,
		Action_Result $result,
		Action_Context $context
	): void {
		$results->add( $type, $result, $id, $label );

		/**
		 * Fires after one submission action runs or is skipped.
		 *
		 * @param string         $type    Action type.
		 * @param array<string, mixed> $config Sanitized flat action config.
		 * @param Action_Result  $result  Run result with accepted outputs.
		 * @param Action_Context $context Pre-action field snapshot and deadline.
		 */
		try {
			do_action( 'pwforms_action_run', $type, $config, $result, $context );
		} catch ( Throwable $throwable ) {
			unset( $throwable );
			// The authoritative guard below decides whether the aggregate survived.
		}
		if ( null !== $this->continuation_guard && true !== ( $this->continuation_guard )() ) {
			throw new \RuntimeException( 'The terminal submission projection changed during action execution.' );
		}
	}

	private function deadline_seconds(): float {
		try {
			$filtered = apply_filters( 'pwforms_action_deadline_seconds', 15.0 );
		} catch ( Throwable ) {
			return 15.0;
		}

		if ( ! is_numeric( $filtered ) ) {
			return 15.0;
		}

		$seconds = (float) $filtered;

		return is_finite( $seconds ) ? min( 60.0, max( 1.0, $seconds ) ) : 15.0;
	}

	private function reference_preflight_error(): \WP_Error {
		return new \WP_Error(
			'pwforms_validation_failed',
			__( 'The submission could not be completed because its actions are not safely configured.', 'presswow-forms' ),
			array( 'status' => 400 )
		);
	}

	private function now(): float {
		return (float) ( $this->clock )();
	}
}
