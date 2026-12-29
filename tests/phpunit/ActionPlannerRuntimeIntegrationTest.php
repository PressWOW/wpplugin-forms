<?php
/**
 * Action planner runtime ordering and preflight integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;

final class ActionPlannerRuntimeIntegrationTest extends Integration_Test_Case {

	private function context( array $payload = array(), array $labels = array() ): Action_Context {
		return new Action_Context( 0, 0, $payload, $labels, 'https://example.org/' );
	}

	public function test_runtime_repairs_duplicate_ids_and_preserves_singleton_blocking_capabilities(): void {
		$dup_handler = new class() extends Action_Type {
			public function type(): string { return 'dup-fixture'; }
			public function sanitize( array $config ): array { return array( 'type' => $this->type() ); }
			public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::ok(); }
		};
		$dup_id  = '11111111-1111-4111-8111-111111111111';
		$results = ( new Action_Runner( $this->action_registry( array( $dup_handler ) ) ) )->run_all(
			array(
				array( 'id' => $dup_id, 'type' => 'dup-fixture' ),
				array( 'id' => strtoupper( $dup_id ), 'type' => 'dup-fixture' ),
			),
			$this->context()
		);
		$ids = array_column( $results->all(), 'id' );
		$this->assertSame( $dup_id, $ids[0] );
		$this->assertTrue( wp_is_uuid( $ids[1] ) );
		$this->assertNotSame( strtolower( $dup_id ), strtolower( $ids[1] ) );

		foreach ( array( false, true ) as $throws ) {
			$runs     = 0;
			$handler  = $this->capable_invalid_definition( $runs, $throws );
			$registry = new Action_Type_Registry( array( $handler ) );
			$registry->freeze();
			$actions  = ( new Action_Resolver( $registry ) )->normalize_structure( array( array( 'type' => $handler->type() ), array( 'type' => $handler->type() ) ) );
			$this->assertCount( 1, $actions );
			$this->assertCount( 1, ( new Action_Runner( $registry ) )->run_all( $actions, $this->context() )->all() );
			$this->assertSame( 1, $runs );
		}
	}

	public function test_blocker_prerequisite_chains_and_default_outputs_run_before_unrelated_actions(): void {
		$events = array();
		$registry = $this->action_registry( array( $this->ordinary( $events ), $this->chain_action( $events ), $this->blocker( $events ) ) );

		// Transitive chain runs before unrelated ordinary action.
		$results = ( new Action_Runner( $registry ) )->run_all(
			array(
				array( 'type' => 'closure-ordinary' ),
				array( 'type' => 'chain-action', 'settings' => array( 'outputName' => 'First', 'template' => '' ) ),
				array( 'type' => 'chain-action', 'settings' => array( 'outputName' => 'Second', 'template' => '%First%' ) ),
				array( 'type' => 'closure-blocker', 'requirement' => '=%Second% == "ready"', 'settings' => array() ),
			),
			$this->context()
		);
		$this->assertSame( array( 'chain:First', 'chain:Second', 'blocker' ), $events );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );

		// Default outputName orders envelope before blocker.
		$events  = array();
		$results = ( new Action_Runner( $registry ) )->run_all(
			array(
				array( 'type' => 'closure-ordinary' ),
				array( 'type' => 'chain-action', 'settings' => array( 'template' => '' ) ),
				array( 'type' => 'closure-blocker', 'requirement' => '=%Chain output% == "ready"', 'settings' => array() ),
			),
			$this->context()
		);
		$this->assertSame( array( 'chain:Chain output', 'blocker' ), $events );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
	}

	public function test_submitted_field_collision_wins_over_producer_output(): void {
		$events  = array();
		$results = ( new Action_Runner( $this->action_registry( array( $this->chain_action( $events ), $this->blocker( $events ) ) ) ) )->run_all(
			array(
				array( 'type' => 'chain-action', 'settings' => array( 'outputName' => 'Status', 'template' => '' ) ),
				array( 'type' => 'closure-blocker', 'requirement' => '=%status% == "submitted"', 'settings' => array() ),
			),
			$this->context( array( 'status' => 'submitted' ), array( 'status' => 'Status' ) )
		);

		$this->assertSame( array( 'blocker' ), $events );
		$this->assertSame( 'submitted', $results->final_fields()->payload()['status'] );
	}

	/**
	 * @dataProvider invalid_plan_provider
	 *
	 * @param array<int, array<string, mixed>> $actions
	 */
	public function test_invalid_blocker_plans_fail_preflight_before_any_side_effect_or_hook( array $actions ): void {
		$events     = array();
		$hook_calls = 0;
		$this->track_filter(
			'pwforms_action_run',
			static function () use ( &$hook_calls ): void {
				++$hook_calls;
			}
		);

		$results = ( new Action_Runner( $this->action_registry( array( $this->ordinary( $events ), $this->chain_action( $events ), $this->blocker( $events ) ) ) ) )->run_all(
			$actions,
			$this->context()
		);

		$this->assertSame( array(), $events );
		$this->assertSame( 0, $hook_calls );
		$this->assertSame( array(), $results->all() );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
		$this->assertSame( 'pwforms_validation_failed', $results->blocking_error()->get_error_code() );
	}

	/** @return array<string, array{0: array<int, array<string, mixed>>}> */
	public static function invalid_plan_provider(): array {
		return array(
			'malformed blocker requirement'  => array(
				array(
					array( 'type' => 'closure-ordinary' ),
					array( 'type' => 'closure-blocker', 'requirement' => '=(broken', 'settings' => array() ),
				),
			),
			'missing blocker producer'       => array(
				array(
					array( 'type' => 'closure-ordinary' ),
					array( 'type' => 'closure-blocker', 'requirement' => '=%Missing% == "ready"', 'settings' => array() ),
				),
			),
			'ambiguous blocker producers'    => array(
				array(
					array( 'type' => 'closure-ordinary' ),
					array( 'type' => 'chain-action', 'settings' => array( 'outputName' => 'Gate', 'template' => '' ) ),
					array( 'type' => 'chain-action', 'settings' => array( 'outputName' => 'Gate', 'template' => '' ) ),
					array( 'type' => 'closure-blocker', 'requirement' => '=%Gate% == "ready"', 'settings' => array() ),
				),
			),
			'blocker-relevant cycle'         => array(
				array(
					array( 'type' => 'closure-ordinary' ),
					array( 'type' => 'chain-action', 'settings' => array( 'outputName' => 'Alpha', 'template' => '%Beta%' ) ),
					array( 'type' => 'chain-action', 'settings' => array( 'outputName' => 'Beta', 'template' => '%Alpha%' ) ),
					array( 'type' => 'closure-blocker', 'requirement' => '=%Alpha% == "ready"', 'settings' => array() ),
				),
			),
			'prereq missing dependency'      => array(
				array(
					array( 'type' => 'closure-ordinary' ),
					array( 'type' => 'chain-action', 'settings' => array( 'outputName' => 'Second', 'template' => '%Missing%' ) ),
					array( 'type' => 'closure-blocker', 'requirement' => '=%Second% == "ready"', 'settings' => array() ),
				),
			),
			'prereq malformed template'      => array(
				array(
					array( 'type' => 'closure-ordinary' ),
					array( 'type' => 'chain-action', 'settings' => array( 'outputName' => 'Second', 'template' => '(=broken' ) ),
					array( 'type' => 'closure-blocker', 'requirement' => '=%Second% == "ready"', 'settings' => array() ),
				),
			),
			'prereq ambiguous dependency'    => array(
				array(
					array( 'type' => 'closure-ordinary' ),
					array( 'type' => 'chain-action', 'settings' => array( 'outputName' => 'Shared', 'template' => '' ) ),
					array( 'type' => 'chain-action', 'settings' => array( 'outputName' => 'Shared', 'template' => '' ) ),
					array( 'type' => 'chain-action', 'settings' => array( 'outputName' => 'Second', 'template' => '%Shared%' ) ),
					array( 'type' => 'closure-blocker', 'requirement' => '=%Second% == "ready"', 'settings' => array() ),
				),
			),
			'blank output name no owner'     => array(
				array(
					array( 'type' => 'closure-ordinary' ),
					array( 'type' => 'chain-action', 'settings' => array( 'outputName' => '', 'template' => '' ) ),
					array( 'type' => 'closure-blocker', 'requirement' => '=%field% == "ready"', 'settings' => array() ),
				),
			),
		);
	}

	public function test_read_and_persistence_normalization_preserve_cyclic_actions_for_runtime_preflight(): void {
		$events   = array();
		$registry = new Action_Type_Registry( array( $this->ordinary( $events ), $this->chain_action( $events ), $this->blocker( $events ) ) );
		$registry->freeze();
		$resolver = new Action_Resolver( $registry );
		$raw      = array(
			array( 'id' => '71000000-0000-4000-8000-000000000002', 'type' => 'chain-action', 'requirement' => '=%Beta% == "ready"', 'settings' => array( 'outputName' => 'Alpha', 'template' => '' ) ),
			array( 'id' => '71000000-0000-4000-8000-000000000003', 'type' => 'chain-action', 'requirement' => '=%Alpha% == "ready"', 'settings' => array( 'outputName' => 'Beta', 'template' => '' ) ),
			array( 'id' => '71000000-0000-4000-8000-000000000004', 'type' => 'closure-blocker', 'requirement' => '=%Alpha% == "ready"', 'settings' => array() ),
		);

		$persisted = $resolver->sanitize_for_persistence( $raw );
		$this->assertSame( array_column( $raw, 'requirement' ), array_column( $persisted, 'requirement' ) );

		$form_id  = $this->create_form( '', array( Meta_Keys::ACTIONS => $raw ) );
		$resolved = $resolver->resolve_form_actions( $form_id );
		$this->assertSame( array( 'chain-action', 'chain-action', 'closure-blocker' ), array_column( $resolved, 'type' ) );
		$this->assertNotContains( 'email', array_column( $resolved, 'type' ) );

		$results = ( new Action_Runner( $registry ) )->run_all( $persisted, $this->context() );
		$this->assertSame( array(), $events );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
	}

	private function ordinary( array &$events ): Action_Type {
		return new class( $events ) extends Action_Type {
			public function __construct( private array &$events ) {}
			public function type(): string { return 'closure-ordinary'; }
			public function sanitize( array $config ): array { return array( 'type' => $this->type() ); }
			public function run( array $config, Action_Context $context ): Action_Result { $this->events[] = 'ordinary'; return Action_Result::ok(); }
		};
	}

	private function blocker( array &$events ): Action_Type {
		return new class( $events ) extends Action_Type {
			public function __construct( private array &$events ) {}
			public function is_blocking(): bool { return true; }
			public function type(): string { return 'closure-blocker'; }
			public function definition(): array { return array( 'label' => 'Blocker', 'defaults' => array(), 'controls' => array(), 'outputs' => array() ); }
			public function sanitize( array $config ): array { return array( 'type' => $this->type() ); }
			public function run( array $config, Action_Context $context ): Action_Result { $this->events[] = 'blocker'; return Action_Result::fail( 'closure_blocked' ); }
			public function blocking_error( Action_Result $result ): WP_Error { return new WP_Error( 'pwforms_validation_failed' ); }
		};
	}

	private function chain_action( array &$events ): Action_Type {
		return new class( $events ) extends Action_Type {
			public function __construct( private array &$events ) {}
			public function type(): string { return 'chain-action'; }
			public function definition(): array {
				return array(
					'label'    => 'Chain',
					'defaults' => array( 'outputName' => 'Chain output', 'template' => '' ),
					'controls' => array(
						array( 'key' => 'outputName', 'type' => 'output_name', 'label' => 'Output' ),
						array( 'key' => 'template', 'type' => 'text', 'label' => 'Template', 'placeholders' => true ),
					),
					'outputs'  => array( 'value' => array( 'nameSetting' => 'outputName', 'type' => 'string' ) ),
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

	private function capable_invalid_definition( int &$runs, bool $throws ): Action_Type {
		return new class( $runs, $throws ) extends Action_Type {
			public function __construct( private int &$runs, private bool $throws ) {}
			public function is_blocking(): bool { return true; }
			public function is_singleton(): bool { return true; }
			public function type(): string { return $this->throws ? 'throwing-runtime-capable' : 'invalid-runtime-capable'; }
			public function definition(): array {
				if ( $this->throws ) {
					throw new RuntimeException( 'Definition failed.' );
				}
				return array( 'label' => '' );
			}
			public function sanitize( array $config ): array { return array( 'type' => $this->type() ); }
			public function run( array $config, Action_Context $context ): Action_Result { ++$this->runs; return Action_Result::ok(); }
			public function blocking_error( Action_Result $result ): WP_Error { return new WP_Error( 'unused' ); }
		};
	}
}
