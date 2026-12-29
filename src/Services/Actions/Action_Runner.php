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
use PressWOW\Forms\Services\Sensitive_Values;
use Throwable;

/**
 * Holds the action-type registry and runs an ordered action list.
 */
final class Action_Runner {

	private ?Closure $continuation_guard = null;
	private Action_Type_Registry $registry;
	private Action_Planner $planner;
	private Action_Resolver $resolver;

	/** @var Closure(): float */
	private Closure $clock;

	private Formula_Engine $formula_engine;

	/** @param (callable(): float)|null $clock Optional monotonic clock. */
	public function __construct(
		?Action_Type_Registry $registry = null,
		?Action_Planner $planner = null,
		?callable $clock = null,
		?Formula_Engine $formula_engine = null
	) {
		$this->registry       = $registry ?? Action_Type_Registry::default_frozen();
		$this->formula_engine = $formula_engine ?? new Formula_Engine();
		$this->planner        = $planner ?? new Action_Planner( $this->registry, $this->formula_engine );
		$this->resolver       = new Action_Resolver( $this->registry, null, $this->planner );
		$this->clock          = null === $clock
			? static fn(): float => hrtime( true ) / 1_000_000_000
			: Closure::fromCallable( $clock );
	}

	/**
	 * Run every action in order, collecting per-action results.
	 *
	 * @param array<int, mixed>                     $actions           Ordered action configs.
	 * @param array<int, array<string, mixed>>|null $field_descriptors Authoritative saved form fields.
	 */
	public function run_all(
		array $actions,
		Action_Context $context,
		?Sensitive_Values $sensitive_fields = null,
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
		$integrity          = $this->planner->reconcile_field_references( $this->resolver->normalize_structure( $actions ), $field_descriptors );
		$invalid_action_ids = array();
		foreach ( $integrity['diagnostics'] as $diagnostic ) {
			if ( true === ( $diagnostic['critical'] ?? false ) ) {
				return new Action_Plan(
					array(),
					new \WP_Error( 'pwforms_validation_failed', __( 'The submission could not be completed because its actions are not safely configured.', 'presswow-forms' ), array( 'status' => 400 ) ),
					$integrity['diagnostics']
				);
			}
			$id = is_string( $diagnostic['actionId'] ?? null ) ? $diagnostic['actionId'] : '';
			if ( '' !== $id ) {
				$invalid_action_ids[ $id ] = true;
			}
		}

		$plan = $this->planner->preflight( $integrity['actions'], $context->payload, $context->labels, $context->details->variables(), array(), $invalid_action_ids, $sensitive_labels );
		return new Action_Plan( $plan->actions, $plan->blocking_error, $integrity['diagnostics'] );
	}

	/** Execute one already-authorized plan without reading field authority again. */
	public function run_plan( Action_Plan $plan, Action_Context $context, ?Sensitive_Values $sensitive_fields = null, ?callable $continuation_guard = null ): Action_Results {
		$previous_guard           = $this->continuation_guard;
		$this->continuation_guard = null === $continuation_guard ? null : Closure::fromCallable( $continuation_guard );
		try {
			return $this->run_plan_guarded( $plan, $context, $sensitive_fields );
		} finally {
			$this->continuation_guard = $previous_guard;
		}
	}

	private function run_plan_guarded( Action_Plan $plan, Action_Context $context, ?Sensitive_Values $sensitive_fields ): Action_Results {
		$fields  = Field_Bag::from_maps( $context->payload, $context->labels );
		$results = new Action_Results( $fields );
		if ( null !== $plan->blocking_error ) {
			$results->set_blocking_error( $plan->blocking_error );
			return $results;
		}

		$invalid_refs = array();
		foreach ( $plan->diagnostics as $diagnostic ) {
			$id = is_string( $diagnostic['actionId'] ?? null ) ? $diagnostic['actionId'] : '';
			if ( '' !== $id ) {
				$invalid_refs[ $id ][] = $diagnostic;
			}
		}

		$base_context = $context->with_deadline( (float) ( $this->clock )() + $this->deadline_seconds(), $this->clock );
		$definitions  = $this->registry->editor_definitions();

		foreach ( $plan->actions as $action ) {
			$id             = (string) $action['id'];
			$type           = (string) $action['type'];
			$config         = $action['settings'];
			$config['type'] = $type;
			$hook_context   = $base_context->with_fields( $fields );
			$definition     = $definitions[ $type ] ?? null;
			$handler        = $this->registry->get( $type );
			$label          = is_array( $definition ) ? (string) ( $definition['label'] ?? $type ) : $type;

			$outcome = $this->execute_action( $action, $config, $hook_context, $fields, $definition, $handler, $invalid_refs[ $id ] ?? null, $sensitive_fields );
			$this->record_result( $results, $id, $type, $label, $outcome['config'] ?? $config, $outcome['result'], $hook_context );

			if ( 'deadline_block' === $outcome['block'] ) {
				$results->set_blocking_error(
					new \WP_Error( 'pwforms_validation_failed', __( 'The submission could not be completed before its action deadline.', 'presswow-forms' ), array( 'status' => 400 ) )
				);
				break;
			}
			if ( 'handler_block' === $outcome['block'] && $handler instanceof Action_Type && $this->block_after_failure( $handler, $outcome['block_result'] ?? $outcome['result'], $results ) ) {
				break;
			}
		}

		return $results;
	}

	/**
	 * @param array<string, mixed>                  $action       Normalized action envelope.
	 * @param array<string, mixed>                  $config       Flat runtime config.
	 * @param array<string, mixed>|null             $definition   Frozen editor definition.
	 * @param array<int, array<string, mixed>>|null $invalid_diag Per-action integrity diagnostics.
	 * @return array{result: Action_Result, block: ''|'deadline_block'|'handler_block', block_result?: Action_Result, config?: array<string, mixed>}
	 */
	private function execute_action(
		array $action,
		array $config,
		Action_Context $hook_context,
		Field_Bag $fields,
		?array $definition,
		?Action_Type $handler,
		?array $invalid_diag,
		?Sensitive_Values $sensitive_fields
	): array {
		$id              = (string) $action['id'];
		$type            = (string) $action['type'];
		$requirement     = (string) $action['requirement'];
		$handler_context = clone $hook_context;

		if ( null !== $invalid_diag ) {
			return array(
				'result' => Action_Result::skip( 'action_field_reference_invalid', __( 'The action was skipped because one or more saved field references are no longer valid.', 'presswow-forms' ), array( 'diagnostics' => $invalid_diag ) ),
				'block'  => '',
			);
		}
		if ( $hook_context->remaining_time() <= 0.0 ) {
			return $this->deadline_outcome( $type, $handler );
		}

		if ( '' !== $requirement ) {
			$descriptors = array_map(
				static fn( array $e ): array => array(
					'key'   => $e['key'],
					'label' => $e['label'],
				),
				$fields->entries()
			);
			$condition   = $this->formula_engine->evaluate_condition( $requirement, new Formula_Variables( $descriptors, $fields->payload() ) );
			if ( ! $condition->success ) {
				$result = Action_Result::skip( 'action_requirement_invalid', __( 'The action was skipped because its requirement could not be evaluated.', 'presswow-forms' ) );
				return array(
					'result'       => $result,
					'block'        => $handler instanceof Action_Type && $this->registry->is_blocking( $type ) ? 'handler_block' : '',
					'block_result' => Action_Result::fail( $result->code, $result->message ),
				);
			}
			if ( true !== $condition->value ) {
				return array(
					'result' => Action_Result::skip( 'action_requirement_false', __( 'The action was skipped because its requirement was not met.', 'presswow-forms' ) ),
					'block'  => '',
				);
			}
		}

		if ( ! $handler instanceof Action_Type ) {
			/* translators: %s: unavailable action type slug. */
			$msg = sprintf( __( 'Action type unavailable: %s', 'presswow-forms' ), $type );
			return array(
				'result' => Action_Result::skip( 'action_type_unavailable', $msg ),
				'block'  => '',
			);
		}

		if ( is_array( $definition ) && is_array( $definition['defaults'] ?? null ) ) {
			$config         = array_replace( $definition['defaults'], $action['settings'] );
			$config['type'] = $type;
		}
		try {
			$config         = $handler->sanitize( $config );
			$config['type'] = $type;
		} catch ( Throwable ) {
			return array(
				'result' => Action_Result::fail( 'action_sanitize_exception', __( 'The action configuration is invalid.', 'presswow-forms' ) ),
				'block'  => 'handler_block',
				'config' => $config,
			);
		}

		if ( $handler_context->remaining_time() <= 0.0 ) {
			return $this->deadline_outcome( $type, $handler ) + array( 'config' => $config );
		}

		try {
			if ( $handler instanceof Sensitive_Action_Type && null !== $sensitive_fields ) {
				$scoped = $sensitive_fields->scope( $handler->sensitive_field_references( $config ) );
				$result = $scoped->redact_result( $handler->run_sensitive( $config, $handler_context, $scoped ) );
			} else {
				$result = $handler->run( $config, $handler_context );
			}
		} catch ( Throwable ) {
			$result = Action_Result::fail( 'action_exception', __( 'The action could not be completed.', 'presswow-forms' ) );
		}

		$accepted = array();
		if ( $result->success && is_array( $definition ) ) {
			foreach ( Action_Definition_Validator::validate_outputs( $definition, $config, $result->outputs ) as $slot => $output ) {
				$record = $fields->put_output( $output['name'], $output['value'], $output['type'], $id, $type, $slot );
				if ( null !== $record ) {
					$accepted[] = $record;
				}
			}
		}

		return array(
			'result' => $result->with_outputs( $accepted ),
			'block'  => 'handler_block',
			'config' => $config,
		);
	}

	/** @return array{result: Action_Result, block: ''|'deadline_block'} */
	private function deadline_outcome( string $type, ?Action_Type $handler ): array {
		return array(
			'result' => Action_Result::skip( 'action_deadline_exceeded', __( 'The action was skipped because the total action deadline was exhausted.', 'presswow-forms' ) ),
			'block'  => $handler instanceof Action_Type && $this->registry->is_blocking( $type ) ? 'deadline_block' : '',
		);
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
			$error = new \WP_Error( 'pwforms_validation_failed', __( 'The submission could not be completed.', 'presswow-forms' ), array( 'status' => 400 ) );
		}
		$results->set_blocking_error( $error );
		return true;
	}

	/** @param array<string, mixed> $config Flat runtime config. */
	private function record_result( Action_Results $results, string $id, string $type, string $label, array $config, Action_Result $result, Action_Context $context ): void {
		$results->add( $type, $result, $id, $label );

		/**
		 * Fires after one submission action runs or is skipped.
		 *
		 * @param string               $type    Action type.
		 * @param array<string, mixed> $config  Sanitized flat action config.
		 * @param Action_Result        $result  Run result with accepted outputs.
		 * @param Action_Context       $context Pre-action field snapshot and deadline.
		 */
		try {
			do_action( 'pwforms_action_run', $type, $config, $result, $context );
		} catch ( Throwable $ignored ) {
			unset( $ignored );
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
		$seconds = is_numeric( $filtered ) ? (float) $filtered : 15.0;
		return is_finite( $seconds ) ? min( 60.0, max( 1.0, $seconds ) ) : 15.0;
	}
}
