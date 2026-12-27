<?php
/**
 * Action planner runtime integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;

final class ActionPlannerRuntimeIntegrationTest extends WP_UnitTestCase {

	private function context(): Action_Context {
		return new Action_Context( 0, 0, array(), array(), 'https://example.org/' );
	}

	public function test_runtime_repairs_duplicate_ids_before_results_are_recorded(): void {
		$handler   = new class() extends Action_Type {
			public function type(): string {
				return 'duplicate-id-fixture'; }
			public function sanitize( array $config ): array {
				return array( 'type' => $this->type() ); }
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok(); }
		};
		$duplicate = '11111111-1111-4111-8111-111111111111';
		$results   = ( new Action_Runner( array( $handler ) ) )->run_all(
			array(
				array(
					'id'   => $duplicate,
					'type' => 'duplicate-id-fixture',
				),
				array(
					'id'   => strtoupper( $duplicate ),
					'type' => 'duplicate-id-fixture',
				),
			),
			$this->context()
		);
		$ids       = array_column( $results->all(), 'id' );

		$this->assertCount( 2, $ids );
		$this->assertSame( $duplicate, $ids[0] );
		$this->assertNotSame( strtolower( $ids[0] ), strtolower( $ids[1] ) );
		$this->assertStringStartsWith( 'legacy-', $ids[1] );
	}

	public function test_blocker_prerequisite_closure_runs_before_unrelated_irreversible_action(): void {
		$events   = array();
		$ordinary = $this->ordinary( $events );
		$producer = $this->producer( $events );
		$blocker  = $this->blocker( $events );
		$results  = ( new Action_Runner( array( $ordinary, $producer, $blocker ) ) )->run_all(
			array(
				array( 'type' => 'closure-ordinary' ),
				array(
					'type'     => 'closure-producer',
					'settings' => array( 'outputName' => 'Gate Token' ),
				),
				array(
					'type'        => 'closure-blocker',
					'requirement' => '=%Gate Token% == "ready"',
					'settings'    => array(),
				),
			),
			$this->context()
		);

		$this->assertSame( array( 'producer', 'blocker' ), $events );
		$this->assertSame( array( 'closure-producer', 'closure-blocker' ), array_column( $results->all(), 'type' ) );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
	}

	public function test_invalid_and_throwing_definitions_keep_capabilities_through_execution(): void {
		foreach ( array( false, true ) as $throws ) {
			$runs     = 0;
			$handler  = $this->capable_invalid_definition( $runs, $throws );
			$registry = new Action_Type_Registry( array( $handler ) );
			$registry->freeze();
			$actions = ( new Action_Resolver( $registry ) )->normalize_structure(
				array( array( 'type' => $handler->type() ), array( 'type' => $handler->type() ) )
			);
			$results = ( new Action_Runner( $registry ) )->run_all( $actions, $this->context() );

			$this->assertCount( 1, $actions );
			$this->assertSame( 1, $runs );
			$this->assertCount( 1, $results->all() );
		}
	}

	public function test_malformed_blocker_preflight_stops_every_provider_side_effect(): void {
		$events   = array();
		$ordinary = $this->ordinary( $events );
		$blocker  = $this->blocker( $events );
		$results  = ( new Action_Runner( array( $ordinary, $blocker ) ) )->run_all(
			array(
				array( 'type' => 'closure-ordinary' ),
				array(
					'type'        => 'closure-blocker',
					'requirement' => '=(broken',
					'settings'    => array(),
				),
			),
			$this->context()
		);

		$this->assertSame( array(), $events );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
		$this->assertSame( 'pwforms_validation_failed', $results->blocking_error()->get_error_code() );
	}

	public function test_missing_and_ambiguous_blocker_producers_fail_before_side_effects(): void {
		foreach ( array( 'missing', 'ambiguous' ) as $case ) {
			$events  = array();
			$actions = array( array( 'type' => 'closure-ordinary' ) );
			$types   = array( $this->ordinary( $events ), $this->blocker( $events ) );
			if ( 'ambiguous' === $case ) {
				$types[]   = $this->chain_action( $events );
				$actions[] = array(
					'type'     => 'chain-action',
					'settings' => array(
						'outputName' => 'Gate Token',
						'template'   => '',
					),
				);
				$actions[] = array(
					'type'     => 'chain-action',
					'settings' => array(
						'outputName' => 'Gate Token',
						'template'   => '',
					),
				);
			}
			$actions[] = array(
				'type'        => 'closure-blocker',
				'requirement' => '=%Gate Token% == "ready"',
				'settings'    => array(),
			);
			$results   = ( new Action_Runner( $types ) )->run_all( $actions, $this->context() );

			$this->assertSame( array(), $events, $case );
			$this->assertInstanceOf( WP_Error::class, $results->blocking_error(), $case );
		}
	}

	public function test_blocker_relevant_cycle_stops_independent_action_before_execution(): void {
		$events  = array();
		$results = ( new Action_Runner( array( $this->ordinary( $events ), $this->chain_action( $events ), $this->blocker( $events ) ) ) )->run_all(
			array(
				array( 'type' => 'closure-ordinary' ),
				array(
					'type'     => 'chain-action',
					'settings' => array(
						'outputName' => 'Alpha Output',
						'template'   => '%Beta Output%',
					),
				),
				array(
					'type'     => 'chain-action',
					'settings' => array(
						'outputName' => 'Beta Output',
						'template'   => '%Alpha Output%',
					),
				),
				array(
					'type'        => 'closure-blocker',
					'requirement' => '=%Alpha Output% == "ready"',
					'settings'    => array(),
				),
			),
			$this->context()
		);

		$this->assertSame( array(), $events );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
	}

	public function test_persistence_normalized_cycle_fails_before_any_side_effect(): void {
		$events   = array();
		$types    = array( $this->ordinary( $events ), $this->chain_action( $events ), $this->blocker( $events ) );
		$registry = new Action_Type_Registry( $types );
		$registry->freeze();
		$raw       = array(
			array(
				'id'          => '71000000-0000-4000-8000-000000000000',
				'type'        => 'closure-ordinary',
				'requirement' => '',
				'settings'    => array(),
			),
			array(
				'id'          => '71000000-0000-4000-8000-000000000002',
				'type'        => 'chain-action',
				'requirement' => '=%Beta Output% == "ready"',
				'settings'    => array(
					'outputName' => 'Alpha Output',
					'template'   => '',
				),
			),
			array(
				'id'          => '71000000-0000-4000-8000-000000000003',
				'type'        => 'chain-action',
				'requirement' => '=%Alpha Output% == "ready"',
				'settings'    => array(
					'outputName' => 'Beta Output',
					'template'   => '',
				),
			),
			array(
				'id'          => '71000000-0000-4000-8000-000000000004',
				'type'        => 'closure-blocker',
				'requirement' => '=%Alpha Output% == "ready"',
				'settings'    => array(),
			),
		);
		$persisted = ( new Action_Resolver( $registry ) )->sanitize_for_persistence( $raw );

		$this->assertSame( array_column( $raw, 'requirement' ), array_column( $persisted, 'requirement' ) );
		$results = ( new Action_Runner( $registry ) )->run_all( $persisted, $this->context() );
		$this->assertSame( array(), $events );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
	}

	public function test_read_normalization_never_replaces_a_cycle_with_legacy_defaults(): void {
		$events   = array();
		$registry = new Action_Type_Registry( array( $this->chain_action( $events ), $this->blocker( $events ) ) );
		$registry->freeze();
		$raw = array(
			array(
				'type'        => 'chain-action',
				'requirement' => '=%Beta Output% == "ready"',
				'settings'    => array(
					'outputName' => 'Alpha Output',
					'template'   => '',
				),
			),
			array(
				'type'        => 'chain-action',
				'requirement' => '=%Alpha Output% == "ready"',
				'settings'    => array(
					'outputName' => 'Beta Output',
					'template'   => '',
				),
			),
			array(
				'type'        => 'closure-blocker',
				'requirement' => '=%Alpha Output% == "ready"',
				'settings'    => array(),
			),
		);

		$normalized = ( new Action_Resolver( $registry ) )->normalize_structure( $raw );
		$this->assertSame( array( 'chain-action', 'chain-action', 'closure-blocker' ), array_column( $normalized, 'type' ) );
		$persisted = ( new Action_Resolver( $registry ) )->sanitize_for_persistence( $raw );
		$this->assertSame( array( 'chain-action', 'chain-action', 'closure-blocker' ), array_column( $persisted, 'type' ) );
	}

	public function test_resolve_form_actions_does_not_seed_email_over_a_cyclic_action_list(): void {
		$events   = array();
		$registry = new Action_Type_Registry( array( $this->chain_action( $events ), $this->blocker( $events ) ) );
		$registry->freeze();
		$resolver = new Action_Resolver( $registry );
		$form_id  = self::factory()->post->create( array( 'post_type' => 'pwforms_form' ) );
		$raw      = array(
			array(
				'type'        => 'chain-action',
				'requirement' => '=%Beta Output% == "ready"',
				'settings'    => array(
					'outputName' => 'Alpha Output',
					'template'   => '',
				),
			),
			array(
				'type'        => 'chain-action',
				'requirement' => '=%Alpha Output% == "ready"',
				'settings'    => array(
					'outputName' => 'Beta Output',
					'template'   => '',
				),
			),
			array(
				'type'        => 'closure-blocker',
				'requirement' => '=%Alpha Output% == "ready"',
				'settings'    => array(),
			),
		);
		update_post_meta( $form_id, '_pwforms_actions', $raw );

		$resolved = $resolver->resolve_form_actions( $form_id );
		$this->assertSame( array( 'chain-action', 'chain-action', 'closure-blocker' ), array_column( $resolved, 'type' ) );
		$this->assertNotContains( 'email', array_column( $resolved, 'type' ) );
	}

	public function test_transitive_configurable_dependency_chain_runs_before_unrelated_action(): void {
		$events  = array();
		$results = ( new Action_Runner( array( $this->ordinary( $events ), $this->chain_action( $events ), $this->blocker( $events ) ) ) )->run_all(
			array(
				array( 'type' => 'closure-ordinary' ),
				array(
					'type'     => 'chain-action',
					'settings' => array(
						'outputName' => 'First',
						'template'   => '',
					),
				),
				array(
					'type'     => 'chain-action',
					'settings' => array(
						'outputName' => 'Second',
						'template'   => '%First%',
					),
				),
				array(
					'type'        => 'closure-blocker',
					'requirement' => '=%Second% == "ready"',
					'settings'    => array(),
				),
			),
			$this->context()
		);

		$this->assertSame( array( 'chain:First', 'chain:Second', 'blocker' ), $events );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
	}

	public function test_submitted_field_collision_wins_and_does_not_invent_output_edge(): void {
		$events  = array();
		$context = new Action_Context( 0, 0, array( 'status' => 'submitted' ), array( 'status' => 'Status' ), 'https://example.org/' );
		$runner  = new Action_Runner( array( $this->chain_action( $events ), $this->blocker( $events ) ) );
		$results = $runner->run_all(
			array(
				array(
					'type'     => 'chain-action',
					'settings' => array(
						'outputName' => 'Status',
						'template'   => '',
					),
				),
				array(
					'type'        => 'closure-blocker',
					'requirement' => '=%status% == "submitted"',
					'settings'    => array(),
				),
			),
			$context
		);

		$this->assertSame( array( 'blocker' ), $events );
		$this->assertSame( 'submitted', $results->final_fields()->payload()['status'] );
	}

	public function test_invalid_nonblocking_prerequisite_stops_all_closure_and_unrelated_side_effects(): void {
		foreach ( array( 'missing', 'ambiguous', 'malformed' ) as $case ) {
			$events     = array();
			$sanitizes  = 0;
			$hook_calls = 0;
			add_action(
				'pwforms_action_run',
				static function () use ( &$hook_calls ): void {
					++$hook_calls;
				}
			);
			$template = match ( $case ) {
				'missing'   => '%Missing%',
				'malformed' => '(=broken',
				default     => '%Shared%',
			};
			$actions = array(
				array( 'type' => 'closure-ordinary' ),
				array(
					'type'     => 'prerequisite-action',
					'settings' => array(
						'outputName' => 'Second',
						'template'   => $template,
					),
				),
				array(
					'type'        => 'closure-blocker',
					'requirement' => '=%Second% == "ready"',
					'settings'    => array(),
				),
			);
			if ( 'ambiguous' === $case ) {
				array_splice(
					$actions,
					1,
					0,
					array(
						array(
							'type'     => 'prerequisite-action',
							'settings' => array(
								'outputName' => 'Shared',
								'template'   => '',
							),
						),
						array(
							'type'     => 'prerequisite-action',
							'settings' => array(
								'outputName' => 'Shared',
								'template'   => '',
							),
						),
					)
				);
			}
			$results = ( new Action_Runner( array( $this->ordinary( $events ), $this->prerequisite_action( $events, $sanitizes ), $this->blocker( $events ) ) ) )->run_all( $actions, $this->context() );

			$this->assertSame( 0, $sanitizes, $case );
			$this->assertSame( array(), $events, $case );
			$this->assertSame( 0, $hook_calls, $case );
			$this->assertSame( array(), $results->all(), $case );
			$this->assertInstanceOf( WP_Error::class, $results->blocking_error(), $case );
			remove_all_actions( 'pwforms_action_run' );
		}
	}

	public function test_blank_output_name_does_not_create_field_owner_or_side_effects(): void {
		$events     = array();
		$sanitizes  = 0;
		$hook_calls = 0;
		add_action(
			'pwforms_action_run',
			static function () use ( &$hook_calls ): void {
				++$hook_calls;
			}
		);
		$results = ( new Action_Runner( array( $this->ordinary( $events ), $this->prerequisite_action( $events, $sanitizes ), $this->blocker( $events ) ) ) )->run_all(
			array(
				array( 'type' => 'closure-ordinary' ),
				array(
					'type'     => 'prerequisite-action',
					'settings' => array(
						'outputName' => '',
						'template'   => '',
					),
				),
				array(
					'type'        => 'closure-blocker',
					'requirement' => '=%field% == "ready"',
					'settings'    => array(),
				),
			),
			$this->context()
		);

		$this->assertSame( 0, $sanitizes );
		$this->assertSame( array(), $events );
		$this->assertSame( 0, $hook_calls );
		$this->assertSame( array(), $results->all() );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
		remove_all_actions( 'pwforms_action_run' );
	}

	public function test_default_output_name_orders_legacy_envelope_before_blocker(): void {
		$events    = array();
		$sanitizes = 0;
		$results   = ( new Action_Runner( array( $this->ordinary( $events ), $this->prerequisite_action( $events, $sanitizes ), $this->blocker( $events ) ) ) )->run_all(
			array(
				array( 'type' => 'closure-ordinary' ),
				array(
					'type'     => 'prerequisite-action',
					'settings' => array( 'template' => '' ),
				),
				array(
					'type'        => 'closure-blocker',
					'requirement' => '=%Output% == "ready"',
					'settings'    => array(),
				),
			),
			$this->context()
		);

		$this->assertSame( 1, $sanitizes );
		$this->assertSame( array( 'prerequisite', 'blocker' ), $events );
		$this->assertSame( array( 'prerequisite-action', 'closure-blocker' ), array_column( $results->all(), 'type' ) );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
	}

	private function ordinary( array &$events ): Action_Type {
		return new class( $events ) extends Action_Type {
			public function __construct( private array &$events ) {}
			public function type(): string {
				return 'closure-ordinary'; }
			public function sanitize( array $config ): array {
				return array( 'type' => $this->type() ); }
			public function run( array $config, Action_Context $context ): Action_Result {
				$this->events[] = 'ordinary';
				return Action_Result::ok(); }
		};
	}

	private function producer( array &$events ): Action_Type {
		return new class( $events ) extends Action_Type {
			public function __construct( private array &$events ) {}
			public function type(): string {
				return 'closure-producer'; }
			public function definition(): array {
				return array(
					'label'    => 'Producer',
					'defaults' => array( 'outputName' => 'Gate Token' ),
					'controls' => array(
						array(
							'key'   => 'outputName',
							'type'  => 'output_name',
							'label' => 'Output',
						),
					),
					'outputs'  => array(
						'token' => array(
							'nameSetting' => 'outputName',
							'type'        => 'string',
						),
					),
				); }
			public function sanitize( array $config ): array {
				return array(
					'type'       => $this->type(),
					'outputName' => (string) ( $config['outputName'] ?? '' ),
				); }
			public function run( array $config, Action_Context $context ): Action_Result {
				$this->events[] = 'producer';
				return Action_Result::ok( array(), array( 'token' => 'ready' ) ); }
		};
	}

	private function blocker( array &$events ): Action_Type {
		return new class( $events ) extends Action_Type {
			public function is_blocking(): bool {
				return true;
			}
			public function __construct( private array &$events ) {}
			public function type(): string {
				return 'closure-blocker'; }
			public function definition(): array {
				return array(
					'label'    => 'Blocker',
					'defaults' => array(),
					'controls' => array(),
					'outputs'  => array(),
				); }
			public function sanitize( array $config ): array {
				return array( 'type' => $this->type() ); }
			public function run( array $config, Action_Context $context ): Action_Result {
				$this->events[] = 'blocker';
				return Action_Result::fail( 'closure_blocked' ); }
			public function blocking_error( Action_Result $result ): WP_Error {
				return new WP_Error( 'pwforms_validation_failed' ); }
		};
	}

	private function chain_action( array &$events ): Action_Type {
		return new class( $events ) extends Action_Type {
			public function __construct( private array &$events ) {}
			public function type(): string {
				return 'chain-action'; }
			public function definition(): array {
				return array(
					'label'    => 'Chain action',
					'defaults' => array(
						'outputName' => 'Chain output',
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
				return array(
					'type'       => $this->type(),
					'outputName' => (string) ( $config['outputName'] ?? '' ),
					'template'   => (string) ( $config['template'] ?? '' ),
				);
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				$this->events[] = 'chain:' . $config['outputName'];
				return Action_Result::ok( array(), array( 'value' => 'ready' ) );
			}
		};
	}

	private function prerequisite_action( array &$events, int &$sanitizes ): Action_Type {
		return new class( $events, $sanitizes ) extends Action_Type {
			public function __construct( private array &$events, private int &$sanitizes ) {}
			public function type(): string {
				return 'prerequisite-action';
			}
			public function definition(): array {
				return array(
					'label'    => 'Prerequisite',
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
				++$this->sanitizes;
				return $config;
			}
			public function run( array $config, Action_Context $context ): Action_Result {
				$this->events[] = 'prerequisite';
				return Action_Result::ok( array(), array( 'value' => 'ready' ) );
			}
		};
	}

	private function capable_invalid_definition( int &$runs, bool $throws ): Action_Type {
		return new class( $runs, $throws ) extends Action_Type {
			public function is_blocking(): bool {
				return true;
			}
			public function is_singleton(): bool {
				return true;
			}
			public function __construct( private int &$runs, private bool $throws ) {}
			public function type(): string {
				return $this->throws ? 'throwing-runtime-capable' : 'invalid-runtime-capable'; }
			public function definition(): array {
				if ( $this->throws ) {
					throw new RuntimeException( 'Definition failed.' );
				} return array( 'label' => '' ); }
			public function sanitize( array $config ): array {
				return array( 'type' => $this->type() ); }
			public function run( array $config, Action_Context $context ): Action_Result {
				++$this->runs;
				return Action_Result::ok(); }
			public function blocking_error( Action_Result $result ): WP_Error {
				return new WP_Error( 'unused' ); }
		};
	}
}
