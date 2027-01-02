<?php
/**
 * Action plan unit tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Planner;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Actions\Sensitive_Action_Context;
use PressWOW\Forms\Services\Actions\Sensitive_Action_Type;

final class ActionPlannerUnitTest extends TestCase {

	public function test_first_singleton_is_retained_ordinary_and_unknown_types_repeat(): void {
		$singleton = new class() extends Action_Type {
			public function type(): string {
				return 'singleton'; }
			public function is_singleton(): bool {
				return true; }
			public function sanitize( array $config ): array {
				return $config; }
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok(); }
		};
		$registry  = new Action_Type_Registry( array( $singleton ) );
		$registry->freeze();
		$planner = new Action_Planner( $registry );

		$plan = $planner->plan(
			array(
				array(
					'id'   => 'first',
					'type' => 'singleton',
				),
				array(
					'id'   => 'ordinary-1',
					'type' => 'ordinary',
				),
				array(
					'id'   => 'second',
					'type' => 'singleton',
				),
				array(
					'id'   => 'ordinary-2',
					'type' => 'ordinary',
				),
			)
		);

		$this->assertSame( array( 'first', 'ordinary-1', 'ordinary-2' ), array_column( $plan, 'id' ) );
	}

	public function test_blockers_are_prioritized_stably_without_crossing_dependency_edges(): void {
		$ordinary = $this->action( 'ordinary' );
		$blocker  = new class() extends Action_Type {
			public function type(): string {
				return 'blocker'; }
			public function is_blocking(): bool {
				return true; }
			public function sanitize( array $config ): array {
				return $config; }
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok(); }
			public function blocking_error( Action_Result $result ): WP_Error {
				return new WP_Error( 'blocked' ); }
		};
		$registry = new Action_Type_Registry( array( $ordinary, $blocker ) );
		$registry->freeze();
		$planner = new Action_Planner( $registry );
		$actions = array(
			array(
				'id'   => 'ordinary-1',
				'type' => 'ordinary',
			),
			array(
				'id'   => 'blocker-1',
				'type' => 'blocker',
			),
			array(
				'id'   => 'ordinary-2',
				'type' => 'ordinary',
			),
			array(
				'id'   => 'blocker-2',
				'type' => 'blocker',
			),
		);

		$this->assertSame(
			array( 'blocker-1', 'blocker-2', 'ordinary-1', 'ordinary-2' ),
			array_column( $planner->plan( $actions ), 'id' )
		);
		$this->assertSame(
			array( 'blocker-2', 'ordinary-1', 'blocker-1', 'ordinary-2' ),
			array_column( $planner->plan( $actions, array( array( 'ordinary-1', 'blocker-1' ) ) ), 'id' )
		);
	}

	public function test_duplicate_ids_are_repaired_before_the_plan_indexes_nodes(): void {
		$registry = new Action_Type_Registry( array( $this->action( 'ordinary' ) ) );
		$registry->freeze();
		$planner = new Action_Planner( $registry );
		$actions = array(
			array(
				'id'   => 'same',
				'type' => 'ordinary',
			),
			array(
				'id'   => 'same',
				'type' => 'ordinary',
			),
		);

		$ids = array_column( $planner->plan( $actions ), 'id' );
		$this->assertSame( 'same', $ids[0] );
		$this->assertTrue( wp_is_uuid( $ids[1], 4 ) );
		$this->assertCount( 2, array_unique( $ids ) );
	}

	public function test_blocking_cycle_fails_preflight_before_independent_action_is_planned(): void {
		$blocker  = new class() extends Action_Type {
			public function type(): string {
				return 'blocker'; }
			public function is_blocking(): bool {
				return true; }
			public function sanitize( array $config ): array {
				return $config; }
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok(); }
			public function blocking_error( Action_Result $result ): WP_Error {
				return new WP_Error( 'blocked' ); }
		};
		$registry = new Action_Type_Registry( array( $this->action( 'producer' ), $blocker, $this->action( 'ordinary' ) ) );
		$registry->freeze();
		$planner = new Action_Planner( $registry );
		$plan    = $planner->preflight(
			array(
				array(
					'id'   => 'ordinary',
					'type' => 'ordinary',
				),
				array(
					'id'   => 'producer',
					'type' => 'producer',
				),
				array(
					'id'   => 'blocker',
					'type' => 'blocker',
				),
			),
			array(),
			array(),
			array(),
			array( array( 'producer', 'blocker' ), array( 'blocker', 'producer' ) )
		);

		$this->assertNotNull( $plan->blocking_error );
		$this->assertSame( array(), $plan->actions );
	}

	public function test_ordinary_only_cycle_is_omitted_without_arbitrary_fallback_execution(): void {
		$registry = new Action_Type_Registry( array( $this->action( 'ordinary' ) ) );
		$registry->freeze();
		$plan = ( new Action_Planner( $registry ) )->preflight(
			array(
				array(
					'id'   => 'a',
					'type' => 'ordinary',
				),
				array(
					'id'   => 'b',
					'type' => 'ordinary',
				),
				array(
					'id'   => 'c',
					'type' => 'ordinary',
				),
			),
			array(),
			array(),
			array(),
			array( array( 'a', 'b' ), array( 'b', 'a' ) )
		);

		$this->assertNull( $plan->blocking_error );
		$this->assertSame( array( 'c' ), array_column( $plan->actions, 'id' ) );
	}

	public function test_invalid_nonblocking_prerequisite_in_blocker_closure_fails_preflight(): void {
		$producer = $this->configurable_producer();
		$blocker  = new class() extends Action_Type {
			public function type(): string {
				return 'blocker';
			}
			public function is_blocking(): bool {
				return true;
			}
			public function sanitize( array $config ): array {
				return $config;
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
			public function blocking_error( Action_Result $result ): WP_Error {
				return new WP_Error( 'blocked' );
			}
		};
		$registry = new Action_Type_Registry( array( $this->action( 'ordinary' ), $producer, $blocker ) );
		$registry->freeze();

		foreach ( array( '%Missing%', '(=broken', '%Shared%' ) as $template ) {
			$actions = array(
				array(
					'id'   => 'c',
					'type' => 'ordinary',
				),
				array(
					'id'       => 'a',
					'type'     => 'producer',
					'settings' => array(
						'outputName' => 'Second',
						'template'   => $template,
					),
				),
				array(
					'id'          => 'b',
					'type'        => 'blocker',
					'requirement' => '=%Second% == "ready"',
				),
			);
			if ( '%Shared%' === $template ) {
				array_splice(
					$actions,
					1,
					0,
					array(
						array(
							'id'       => 'p1',
							'type'     => 'producer',
							'settings' => array(
								'outputName' => 'Shared',
								'template'   => '',
							),
						),
						array(
							'id'       => 'p2',
							'type'     => 'producer',
							'settings' => array(
								'outputName' => 'Shared',
								'template'   => '',
							),
						),
					)
				);
			}
			$plan = ( new Action_Planner( $registry ) )->preflight( $actions, array(), array(), array() );
			$this->assertNotNull( $plan->blocking_error, $template );
			$this->assertSame( array(), $plan->actions, $template );
		}
	}

	public function test_integrity_invalid_action_ids_fail_for_direct_output_prerequisites_of_blocking_or_sensitive_actions(): void {
		$blocker   = new class() extends Action_Type {
			public function type(): string {
				return 'blocker';
			}
			public function is_blocking(): bool {
				return true;
			}
			public function sanitize( array $config ): array {
				return $config;
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
			public function blocking_error( Action_Result $result ): WP_Error {
				return new WP_Error( 'blocked' );
			}
		};
		$sensitive = new class() extends Action_Type implements Sensitive_Action_Type {
			public function type(): string {
				return 'sensitive';
			}
			public function sanitize( array $config ): array {
				return $config;
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
			public function sensitive_field_references( array $config ): array {
				return array();
			}
			public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $scoped_context ): Action_Result {
				return Action_Result::ok();
			}
		};

		$blocking_consumer = new class( $blocker ) extends Action_Type {
			public function __construct( private Action_Type $critical ) {}
			public function type(): string {
				return $this->critical->type();
			}
			public function is_blocking(): bool {
				return true;
			}
			public function definition(): array {
				return array(
					'label'    => 'Blocking consumer',
					'defaults' => array( 'mappedField' => '' ),
					'controls' => array(
						array(
							'key'      => 'mappedField',
							'type'     => 'field',
							'label'    => 'Generated field',
							'required' => true,
						),
					),
				);
			}
			public function sanitize( array $config ): array {
				return $config;
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
			public function blocking_error( Action_Result $result ): WP_Error {
				return new WP_Error( 'blocked' );
			}
		};

		$sensitive_consumer = new class( $sensitive ) extends Action_Type implements Sensitive_Action_Type {
			public function __construct( private Action_Type $critical ) {}
			public function type(): string {
				return $this->critical->type();
			}
			public function is_blocking(): bool {
				return false;
			}
			public function definition(): array {
				return array(
					'label'    => 'Sensitive non-blocking consumer',
					'defaults' => array( 'mappedField' => '' ),
					'controls' => array(
						array(
							'key'      => 'mappedField',
							'type'     => 'field',
							'label'    => 'Generated field',
							'required' => true,
						),
					),
				);
			}
			public function sanitize( array $config ): array {
				return $config;
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
			public function sensitive_field_references( array $config ): array {
				return array();
			}
			public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $scoped_context ): Action_Result {
				return Action_Result::ok();
			}
		};

		foreach ( array( $blocking_consumer, $sensitive_consumer ) as $consumer ) {
			$registry = new Action_Type_Registry( array( $this->action( 'ordinary' ), $this->configurable_producer(), $consumer ) );
			$registry->freeze();
			$actions = array(
				array(
					'id'   => 'ordinary',
					'type' => 'ordinary',
				),
				array(
					'id'       => 'producer',
					'type'     => 'producer',
					'settings' => array(
						'outputName' => 'Generated',
						'template'   => '',
					),
				),
				array(
					'id'       => 'critical',
					'type'     => $consumer->type(),
					'settings' => array( 'mappedField' => 'generated' ),
				),
			);
			$planner = new Action_Planner( $registry );

			$blocked = $planner->preflight( $actions, array(), array(), array(), array(), array( 'producer' => true ) );
			$this->assertNotNull( $blocked->blocking_error, $consumer->type() );
			$this->assertSame( array(), $blocked->actions, $consumer->type() );

			$allowed = $planner->preflight( $actions, array(), array(), array(), array(), array( 'ordinary' => true ) );
			$this->assertNull( $allowed->blocking_error, $consumer->type() );
			$this->assertSame( array( 'producer', 'critical', 'ordinary' ), array_column( $allowed->actions, 'id' ), $consumer->type() );
		}
	}

	public function test_blank_output_name_is_not_a_fake_field_owner(): void {
		$registry = $this->producer_blocker_registry();
		$plan     = ( new Action_Planner( $registry ) )->preflight(
			array(
				array(
					'id'   => 'c',
					'type' => 'ordinary',
				),
				array(
					'id'       => 'a',
					'type'     => 'producer',
					'settings' => array(
						'outputName' => '',
						'template'   => '',
					),
				),
				array(
					'id'          => 'b',
					'type'        => 'blocker',
					'requirement' => '=%field% == "ready"',
				),
			),
			array(),
			array(),
			array()
		);

		$this->assertNotNull( $plan->blocking_error );
		$this->assertSame( array(), $plan->actions );
	}

	public function test_definition_default_output_name_creates_the_runtime_owner_edge(): void {
		$registry = $this->producer_blocker_registry();
		$plan     = ( new Action_Planner( $registry ) )->preflight(
			array(
				array(
					'id'   => 'c',
					'type' => 'ordinary',
				),
				array(
					'id'       => 'a',
					'type'     => 'producer',
					'settings' => array( 'template' => '' ),
				),
				array(
					'id'          => 'b',
					'type'        => 'blocker',
					'requirement' => '=%Output% == "ready"',
				),
			),
			array(),
			array(),
			array()
		);

		$this->assertNull( $plan->blocking_error );
		$this->assertSame( array( 'a', 'b', 'c' ), array_column( $plan->actions, 'id' ) );
	}

	public function test_direct_field_mapping_prefers_submitted_payload_over_a_prior_output_owner(): void {
		$blocker  = new class() extends Action_Type {
			public function type(): string {
				return 'field-blocker';
			}
			public function is_blocking(): bool {
				return true;
			}
			public function definition(): array {
				return array(
					'label'    => 'Field blocker',
					'defaults' => array( 'mappedField' => '' ),
					'controls' => array(
						array(
							'key'      => 'mappedField',
							'type'     => 'field',
							'label'    => 'Mapped field',
							'required' => true,
						),
					),
				);
			}
			public function sanitize( array $config ): array {
				return $config;
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
			public function blocking_error( Action_Result $result ): WP_Error {
				return new WP_Error( 'blocked' );
			}
		};
		$registry = new Action_Type_Registry( array( $this->configurable_producer(), $blocker ) );
		$registry->freeze();

		$plan = ( new Action_Planner( $registry ) )->preflight(
			array(
				array(
					'id'       => 'producer',
					'type'     => 'producer',
					'settings' => array(
						'outputName' => 'Status',
						'template'   => '',
					),
				),
				array(
					'id'       => 'critical',
					'type'     => 'field-blocker',
					'settings' => array( 'mappedField' => 'status' ),
				),
			),
			array( 'status' => 'submitted' ),
			array( 'status' => 'Status' ),
			array(),
			array(),
			array( 'producer' => true )
		);

		$this->assertNull( $plan->blocking_error );
		$this->assertSame( array( 'critical', 'producer' ), array_column( $plan->actions, 'id' ) );
	}

	public function test_sensitive_placeholder_controls_use_only_the_authorized_present_namespace(): void {
		$sensitive = new class() extends Action_Type implements Sensitive_Action_Type {
			public function type(): string {
				return 'sensitive-template';
			}
			public function definition(): array {
				return array(
					'label'    => 'Sensitive template',
					'defaults' => array( 'template' => '' ),
					'controls' => array(
						array(
							'key'                   => 'template',
							'type'                  => 'textarea',
							'label'                 => 'Template',
							'placeholders'          => true,
							'sensitivePlaceholders' => true,
						),
					),
				);
			}
			public function sanitize( array $config ): array {
				return $config;
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
			public function sensitive_field_references( array $config ): array {
				return array( 'Password' );
			}
			public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $scoped_context ): Action_Result {
				return Action_Result::ok();
			}
		};
		$registry  = new Action_Type_Registry( array( $sensitive ) );
		$registry->freeze();
		$planner   = new Action_Planner( $registry );
		$actions   = array(
			array(
				'id'       => 'sensitive',
				'type'     => 'sensitive-template',
				'settings' => array( 'template' => 'Secret:%Password%' ),
			),
		);
		$namespace = array( 'password' => 'Password' );

		$allowed = $planner->preflight( $actions, array(), array(), array(), array(), array(), $namespace );
		$missing = $planner->preflight( $actions, array(), array(), array(), array(), array(), array() );

		$this->assertNull( $allowed->blocking_error );
		$this->assertSame( array( 'sensitive' ), array_column( $allowed->actions, 'id' ) );
		$this->assertNotNull( $missing->blocking_error );
		$this->assertSame( array(), $missing->actions );
	}

	public function test_hidden_sensitive_placeholder_control_does_not_join_the_plan(): void {
		$sensitive = new class() extends Action_Type implements Sensitive_Action_Type {
			public function type(): string {
				return 'conditional-sensitive-template';
			}
			public function definition(): array {
				return array(
					'label'    => 'Conditional sensitive template',
					'defaults' => array(
						'mode'     => 'none',
						'template' => '',
					),
					'controls' => array(
						array(
							'key'     => 'mode',
							'type'    => 'select',
							'label'   => 'Mode',
							'options' => array(
								array(
									'value' => 'none',
									'label' => 'None',
								),
								array(
									'value' => 'raw',
									'label' => 'Raw',
								),
							),
						),
						array(
							'key'                   => 'template',
							'type'                  => 'textarea',
							'label'                 => 'Template',
							'placeholders'          => true,
							'sensitivePlaceholders' => true,
							'visibleWhen'           => array(
								'key'      => 'mode',
								'operator' => '=',
								'value'    => 'raw',
							),
						),
					),
				);
			}
			public function sanitize( array $config ): array {
				return $config;
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
			public function sensitive_field_references( array $config ): array {
				return 'raw' === ( $config['mode'] ?? '' ) ? array( 'Missing Password' ) : array();
			}
			public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $scoped_context ): Action_Result {
				return Action_Result::ok();
			}
		};
		$registry  = new Action_Type_Registry( array( $sensitive ) );
		$registry->freeze();
		$planner = new Action_Planner( $registry );
		$action  = array(
			'id'       => 'sensitive',
			'type'     => 'conditional-sensitive-template',
			'settings' => array(
				'mode'     => 'none',
				'template' => '%Missing Password%',
			),
		);

		$hidden                     = $planner->preflight( array( $action ), array(), array(), array(), array(), array(), array() );
		$action['settings']['mode'] = 'raw';
		$visible                    = $planner->preflight( array( $action ), array(), array(), array(), array(), array(), array() );

		$this->assertNull( $hidden->blocking_error );
		$this->assertSame( array( 'sensitive' ), array_column( $hidden->actions, 'id' ) );
		$this->assertNotNull( $visible->blocking_error );
		$this->assertSame( array(), $visible->actions );
	}

	public function test_ordinary_controls_cannot_resolve_the_sensitive_namespace(): void {
		$ordinary = new class() extends Action_Type {
			public function type(): string {
				return 'ordinary-producer';
			}
			public function definition(): array {
				return array(
					'label'    => 'Ordinary producer',
					'defaults' => array(
						'template'   => '',
						'outputName' => 'Generated',
					),
					'controls' => array(
						array(
							'key'          => 'template',
							'type'         => 'textarea',
							'label'        => 'Template',
							'placeholders' => true,
						),
						array(
							'key'   => 'outputName',
							'type'  => 'output_name',
							'label' => 'Output',
						),
					),
					'outputs'  => array(
						'value' => array(
							'nameSetting' => 'outputName',
							'type'        => 'string',
						),
					),
				);
			}
			public function sanitize( array $config ): array {
				return $config;
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok( array(), array( 'value' => 'ready' ) );
			}
		};
		$blocker  = new class() extends Action_Type {
			public function type(): string {
				return 'blocker';
			}
			public function is_blocking(): bool {
				return true;
			}
			public function sanitize( array $config ): array {
				return $config;
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
			public function blocking_error( Action_Result $result ): WP_Error {
				return new WP_Error( 'blocked' );
			}
		};
		$registry = new Action_Type_Registry( array( $ordinary, $blocker ) );
		$registry->freeze();
		$namespace = array( 'password' => 'Password' );
		$plan      = ( new Action_Planner( $registry ) )->preflight(
			array(
				array(
					'id'       => 'producer',
					'type'     => 'ordinary-producer',
					'settings' => array(
						'template'   => '%Password%',
						'outputName' => 'Generated',
					),
				),
				array(
					'id'          => 'critical',
					'type'        => 'blocker',
					'requirement' => '=%Generated% == "ready"',
				),
			),
			array(),
			array(),
			array(),
			array(),
			array(),
			$namespace
		);

		$this->assertNotNull( $plan->blocking_error );
		$this->assertSame( array(), $plan->actions );
	}

	public function test_reconcile_field_references_repairs_optional_and_diagnoses_missing_incompatible_and_ambiguous_refs(): void {
		$registry = new Action_Type_Registry( array() );
		$registry->freeze();
		$planner     = new Action_Planner( $registry );
		$definitions = array(
			'producer' => array(
				'controls' => array( array( 'key' => 'outputName', 'type' => 'output_name', 'label' => 'Output' ) ),
				'outputs'  => array( 'value' => array( 'nameSetting' => 'outputName', 'type' => 'email' ) ),
			),
			'consumer' => array(
				'blocking' => true,
				'controls' => array(
					array( 'key' => 'optionalField', 'type' => 'field', 'label' => 'Optional', 'inputTypes' => array( 'email' ), 'required' => false ),
					array( 'key' => 'requiredField', 'type' => 'field', 'label' => 'Required', 'inputTypes' => array( 'email' ), 'required' => true ),
					array( 'key' => 'template', 'type' => 'text', 'label' => 'Template', 'placeholders' => true, 'formulas' => true ),
				),
				'outputs'  => array(),
			),
		);
		$fields = array(
			array( 'key' => 'email', 'label' => 'Email', 'inputType' => 'email' ),
			array( 'key' => 'name', 'label' => 'Name', 'inputType' => 'text' ),
		);

		$repaired = $planner->reconcile_field_references(
			array(
				array(
					'id'          => '11111111-1111-4111-8111-111111111111',
					'type'        => 'consumer',
					'requirement' => '=%Missing% == "yes"',
					'settings'    => array( 'optionalField' => 'deleted', 'requiredField' => 'name', 'template' => 'Hi %Gone%' ),
				),
			),
			$fields,
			$definitions
		);

		$this->assertSame( '', $repaired['actions'][0]['settings']['optionalField'] );
		$this->assertSame( 'name', $repaired['actions'][0]['settings']['requiredField'] );
		$this->assertSame( array( 'optionalField' ), array_column( $repaired['repairs'], 'controlKey' ) );
		$this->assertSame(
			array( 'action_field_reference_missing', 'action_field_reference_incompatible', 'action_field_reference_missing' ),
			array_column( $repaired['diagnostics'], 'code' )
		);

		// Producer output is valid only after its unique producer, and ambiguous when duplicated.
		$producer = array( 'id' => '11111111-1111-4111-8111-111111111111', 'type' => 'producer', 'requirement' => '', 'settings' => array( 'outputName' => 'Generated email' ) );
		$producer2 = array( 'id' => '22222222-2222-4222-8222-222222222222', 'type' => 'producer', 'requirement' => '', 'settings' => array( 'outputName' => 'Generated email' ) );
		$consumer = array( 'id' => '33333333-3333-4333-8333-333333333333', 'type' => 'consumer', 'requirement' => '', 'settings' => array( 'optionalField' => '', 'requiredField' => 'generated-email' ) );

		$this->assertSame( array(), $planner->reconcile_field_references( array( $producer, $consumer ), $fields, $definitions )['diagnostics'] );
		$this->assertSame( 'action_field_reference_missing', $planner->reconcile_field_references( array( $consumer, $producer ), $fields, $definitions )['diagnostics'][0]['code'] );
		$this->assertSame( 'action_field_reference_ambiguous', $planner->reconcile_field_references( array( $producer, $producer2, $consumer ), $fields, $definitions )['diagnostics'][0]['code'] );
	}

	public function test_requirement_rejects_reserved_details_and_action_templates_allow_bare_leading_equals(): void {
		$registry = $this->producer_blocker_registry();
		$planner  = new Action_Planner( $registry );

		$definitions = array(
			'consumer' => array(
				'blocking' => true,
				'controls' => array(
					array( 'key' => 'template', 'type' => 'text', 'label' => 'Template', 'placeholders' => true, 'formulas' => true ),
				),
				'outputs'  => array(),
			),
		);
		$fields = array(
			array( 'key' => 'name', 'label' => 'Name', 'inputType' => 'text' ),
		);

		// Requirement rejects reserved submission details when no real form field has that name.
		$reserved_req = $planner->reconcile_field_references(
			array(
				array(
					'id'          => '11111111-1111-4111-8111-111111111111',
					'type'        => 'consumer',
					'requirement' => '=%Page Title% != ""',
					'settings'    => array( 'template' => '%Page Title%' ),
				),
			),
			$fields,
			$definitions
		);
		$this->assertSame( array( 'requirement' ), array_column( $reserved_req['diagnostics'], 'controlKey' ) );
		$this->assertSame( 'action_field_reference_missing', $reserved_req['diagnostics'][0]['code'] );

		// Preflight also rejects a blocker whose requirement references a reserved detail.
		$preflight_reserved = $planner->preflight(
			array(
				array(
					'id'          => 'b',
					'type'        => 'blocker',
					'requirement' => '=%Page Title% != ""',
				),
			),
			array( 'name' => 'Ada' ),
			array( 'name' => 'Name' ),
			array( 'Page Title' => 'Contact' )
		);
		$this->assertNotNull( $preflight_reserved->blocking_error );

		// Bare leading `=` in action templates is treated as literal text; inline (=...) and %Field% still validate.
		$leading_eq = $planner->reconcile_field_references(
			array(
				array(
					'id'          => '22222222-2222-4222-8222-222222222222',
					'type'        => 'consumer',
					'requirement' => '',
					'settings'    => array( 'template' => '=Summary for %Name% (=(1 + 2))' ),
				),
			),
			$fields,
			$definitions
		);
		$this->assertSame( array(), $leading_eq['diagnostics'] );

		$leading_eq_missing = $planner->reconcile_field_references(
			array(
				array(
					'id'          => '33333333-3333-4333-8333-333333333333',
					'type'        => 'consumer',
					'requirement' => '',
					'settings'    => array( 'template' => '=Summary for %Missing%' ),
				),
			),
			$fields,
			$definitions
		);
		$this->assertSame( array( 'template' ), array_column( $leading_eq_missing['diagnostics'], 'controlKey' ) );
		$this->assertSame( 'action_field_reference_missing', $leading_eq_missing['diagnostics'][0]['code'] );

		$preflight_literal_eq = $planner->preflight(
			array(
				array(
					'id'       => 'a',
					'type'     => 'producer',
					'settings' => array(
						'outputName' => 'Output',
						'template'   => '== Literal heading for %Name% ==',
					),
				),
				array(
					'id'          => 'b',
					'type'        => 'blocker',
					'requirement' => '=%Output% == "ready"',
				),
			),
			array( 'name' => 'Ada' ),
			array( 'name' => 'Name' ),
			array()
		);
		$this->assertNull( $preflight_literal_eq->blocking_error );
	}

	private function action( string $type ): Action_Type {
		return new class( $type ) extends Action_Type {
			public function __construct( private string $slug ) {}
			public function type(): string {
				return $this->slug; }
			public function sanitize( array $config ): array {
				return $config; }
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok(); }
		};
	}

	private function configurable_producer(): Action_Type {
		return new class() extends Action_Type {
			public function type(): string {
				return 'producer';
			}
			public function definition(): array {
				return array(
					'label'    => 'Producer',
					'defaults' => array(
						'outputName' => 'Output',
						'template'   => '',
					),
					'controls' => array(
						array(
							'key'   => 'outputName',
							'type'  => 'output_name',
							'label' => 'Output',
						),
						array(
							'key'          => 'template',
							'type'         => 'text',
							'label'        => 'Template',
							'placeholders' => true,
						),
					),
					'outputs'  => array(
						'value' => array(
							'nameSetting' => 'outputName',
							'type'        => 'string',
						),
					),
				);
			}
			public function sanitize( array $config ): array {
				return $config;
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok( array(), array( 'value' => 'ready' ) );
			}
		};
	}

	private function producer_blocker_registry(): Action_Type_Registry {
		$blocker  = new class() extends Action_Type {
			public function type(): string {
				return 'blocker'; }
			public function is_blocking(): bool {
				return true; }
			public function sanitize( array $config ): array {
				return $config; }
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok(); }
			public function blocking_error( Action_Result $result ): WP_Error {
				return new WP_Error( 'blocked' ); }
		};
		$registry = new Action_Type_Registry( array( $this->action( 'ordinary' ), $this->configurable_producer(), $blocker ) );
		$registry->freeze();
		return $registry;
	}
}
