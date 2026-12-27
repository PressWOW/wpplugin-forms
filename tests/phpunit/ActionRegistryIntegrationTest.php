<?php
/**
 * Action type registry integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Definition_Validator;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;

final class ActionRegistryIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( 'pwforms_action_types' );

		parent::tear_down();
	}

	public function test_registry_applies_filter_once_and_freezes_shared_handlers(): void {
		$calls   = 0;
		$fixture = $this->configurable_action( 'fixture-ai', $this->valid_definition() );

		add_filter(
			'pwforms_action_types',
			static function ( array $types ) use ( &$calls, $fixture ): array {
				++$calls;
				$types['fixture-ai'] = $fixture;

				return $types;
			}
		);

		$registry = $this->registry();
		$registry->freeze();
		$registry->freeze();

		$this->assertSame( 1, $calls );
		$this->assertSame( $fixture, $registry->get( 'fixture-ai' ) );
		$this->assertSame( $registry->get( 'fixture-ai' ), $registry->get( 'fixture-ai' ) );
		$this->assertSame( $fixture, $registry->all()['fixture-ai'] );
		$this->assertSame( 'fixture-ai', $registry->editor_definitions()['fixture-ai']['type'] );
	}

	public function test_register_hooks_freezes_on_init_priority_five(): void {
		$registry = $this->registry();
		$registry->register_hooks();

		$this->assertSame( 5, has_action( 'init', array( $registry, 'freeze' ) ) );

		remove_action( 'init', array( $registry, 'freeze' ), 5 );
	}

	public function test_registry_rejects_invalid_slugs_and_key_type_mismatches(): void {
		add_filter(
			'pwforms_action_types',
			function ( array $types ): array {
				$types['wrong-key'] = $this->legacy_action( 'actual-key' );
				$types['Bad Slug']  = $this->legacy_action( 'Bad Slug' );

				return $types;
			}
		);

		$registry = $this->registry();
		$registry->freeze();

		$this->assertNull( $registry->get( 'wrong-key' ) );
		$this->assertNull( $registry->get( 'Bad Slug' ) );
		$this->assertArrayHasKey( 'builtin', $registry->all() );
	}

	public function test_filtered_map_can_replace_or_remove_builtins(): void {
		$replacement = $this->legacy_action( 'builtin' );

		add_filter(
			'pwforms_action_types',
			static function ( array $types ) use ( $replacement ): array {
				$types['builtin'] = $replacement;

				return $types;
			},
			10
		);
		add_filter(
			'pwforms_action_types',
			static function ( array $types ): array {
				unset( $types['removable'] );

				return $types;
			},
			20
		);

		$registry = new Action_Type_Registry(
			array(
				$this->legacy_action( 'builtin' ),
				$this->legacy_action( 'removable' ),
			)
		);
		$registry->freeze();

		$this->assertSame( $replacement, $registry->get( 'builtin' ) );
		$this->assertNull( $registry->get( 'removable' ) );
	}

	public function test_invalid_and_throwing_definitions_remain_executable_but_are_not_exported(): void {
		$invalid  = $this->configurable_action(
			'invalid-definition',
			array(
				'label'    => 'Invalid',
				'controls' => array(
					array(
						'key'   => 'prompt',
						'type'  => 'unsupported',
						'label' => 'Prompt',
					),
				),
			)
		);
		$throwing = new class() extends Action_Type {
			public function type(): string {
				return 'throwing-definition';
			}

			public function definition(): array {
				throw new RuntimeException( 'Definition failed.' );
			}

			public function sanitize( array $config ): array {
				return $config;
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
		};

		$registry = new Action_Type_Registry( array( $invalid, $throwing ) );
		$registry->freeze();

		$this->assertSame( $invalid, $registry->get( 'invalid-definition' ) );
		$this->assertSame( $throwing, $registry->get( 'throwing-definition' ) );
		$this->assertArrayNotHasKey( 'invalid-definition', $registry->editor_definitions() );
		$this->assertArrayNotHasKey( 'throwing-definition', $registry->editor_definitions() );
	}

	public function test_capabilities_survive_an_invalid_definition_while_handler_remains_executable(): void {
		$handler  = new class() extends Action_Type {
			public function type(): string {
				return 'invalid-capable'; }
			public function is_singleton(): bool {
				return true; }
			public function is_blocking(): bool {
				return true; }
			public function definition(): array {
				return array( 'label' => '' ); }
			public function sanitize( array $config ): array {
				return $config; }
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok(); }
			public function blocking_error( Action_Result $result ): WP_Error {
				return new WP_Error( 'blocked' ); }
		};
		$throwing = new class() extends Action_Type {
			public function type(): string {
				return 'throwing-capable'; }
			public function is_singleton(): bool {
				return true; }
			public function is_blocking(): bool {
				return true; }
			public function definition(): array {
				throw new RuntimeException( 'Definition failed.' ); }
			public function sanitize( array $config ): array {
				return $config; }
			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok(); }
			public function blocking_error( Action_Result $result ): WP_Error {
				return new WP_Error( 'blocked' ); }
		};
		$registry = new Action_Type_Registry( array( $handler, $throwing ) );
		$registry->freeze();

		$this->assertSame( $handler, $registry->get( 'invalid-capable' ) );
		$this->assertTrue( $registry->is_singleton( 'invalid-capable' ) );
		$this->assertTrue( $registry->is_blocking( 'invalid-capable' ) );
		$this->assertArrayNotHasKey( 'invalid-capable', $registry->editor_definitions() );
		$this->assertSame( $throwing, $registry->get( 'throwing-capable' ) );
		$this->assertTrue( $registry->is_singleton( 'throwing-capable' ) );
		$this->assertTrue( $registry->is_blocking( 'throwing-capable' ) );
		$this->assertArrayNotHasKey( 'throwing-capable', $registry->editor_definitions() );
	}

	public function test_throwing_filter_falls_back_to_original_builtin_instances(): void {
		$builtin = $this->legacy_action( 'builtin' );

		add_filter(
			'pwforms_action_types',
			static function (): array {
				throw new RuntimeException( 'Registration failed.' );
			}
		);

		$registry = new Action_Type_Registry( array( $builtin ) );
		$registry->freeze();

		$this->assertSame( $builtin, $registry->get( 'builtin' ) );
	}

	public function test_validator_normalizes_every_control_and_output_type(): void {
		$normalized = Action_Definition_Validator::normalize( $this->valid_definition() );

		$this->assertNotNull( $normalized );
		$this->assertSame( 'admin-generic', $normalized['icon'] );
		$this->assertCount( 8, $normalized['controls'] );
		$this->assertSame( true, $normalized['controls'][0]['placeholders'] );
		$this->assertSame( '!=', $normalized['controls'][1]['visibleWhen']['operator'] );
		$this->assertSame( 0, $normalized['controls'][2]['min'] );
		$this->assertSame( false, $normalized['controls'][7]['keyPlaceholders'] );
		$this->assertSame( 'number', $normalized['outputs']['score']['type'] );
		$this->assertSame( 100, $normalized['outputs']['tags']['maxItems'] );
	}

	public function test_validator_rejects_invalid_control_and_output_schema(): void {
		$invalid_definitions = array(
			$this->definition_with_control(
				array(
					'key'     => 'enabled',
					'type'    => 'toggle',
					'label'   => 'Enabled',
					'options' => array(),
				)
			),
			$this->definition_with_control(
				array(
					'key'     => 'mode',
					'type'    => 'select',
					'label'   => 'Mode',
					'options' => array(
						array(
							'value' => array(),
							'label' => 'Bad',
						),
					),
				)
			),
			$this->definition_with_control(
				array(
					'key'         => 'prompt',
					'type'        => 'text',
					'label'       => 'Prompt',
					'visibleWhen' => array(
						'key'      => 'mode',
						'operator' => '>',
						'value'    => 'short',
					),
				)
			),
			$this->definition_with_output(
				array(
					'nameSetting' => 'outputField',
					'type'        => 'boolean',
					'maxLength'   => 10,
				)
			),
			$this->definition_with_output(
				array(
					'nameSetting' => 'outputField',
					'type'        => 'object',
				)
			),
			array(
				'label'    => 'Unsafe defaults',
				'defaults' => array( 'callback' => static fn() => true ),
				'controls' => array(),
			),
			array(
				'label'    => 'Invalid UTF-8',
				'defaults' => array( 'value' => "\xB1\x31" ),
				'controls' => array(),
			),
			array(
				'label'    => 'Invalid UTF-8 key',
				'defaults' => array( "\xB1\x31" => 'value' ),
				'controls' => array(),
			),
		);

		foreach ( $invalid_definitions as $definition ) {
			$this->assertNull( Action_Definition_Validator::normalize( $definition ) );
		}
	}

	public function test_validator_rejects_output_limits_above_hard_caps(): void {
		$invalid_outputs = array(
			array(
				'nameSetting' => 'outputField',
				'type'        => 'string',
				'maxLength'   => 100_001,
			),
			array(
				'nameSetting' => 'outputField',
				'type'        => 'list<string>',
				'maxItems'    => 101,
			),
			array(
				'nameSetting'   => 'outputField',
				'type'          => 'list<string>',
				'itemMaxLength' => 100_001,
			),
			array(
				'nameSetting' => 'outputField',
				'type'        => 'number',
				'min'         => INF,
			),
			array(
				'nameSetting' => 'outputField',
				'type'        => 'number',
				'min'         => 10,
				'max'         => 5,
			),
		);

		foreach ( $invalid_outputs as $output ) {
			$this->assertNull( Action_Definition_Validator::normalize( $this->definition_with_output( $output ) ) );
		}
	}

	public function test_registry_reads_before_freeze_throw_logic_exception(): void {
		$registry = $this->registry();

		foreach ( array( 'get', 'all', 'editor_definitions' ) as $method ) {
			try {
				'get' === $method ? $registry->get( 'builtin' ) : $registry->{$method}();
				$this->fail( sprintf( '%s() did not throw before freeze.', $method ) );
			} catch ( LogicException $exception ) {
				$this->assertSame( 'The action type registry has not been frozen.', $exception->getMessage() );
			}
		}
	}

	public function test_freeze_defers_editor_and_settings_definitions_until_requested(): void {
		$calls   = (object) array(
			'definition'          => 0,
			'settings_definition' => 0,
			'settings_configured' => 0,
		);
		$handler = new class( $calls ) extends Action_Type {
			public function __construct( private object $calls ) {}

			public function type(): string {
				return 'lazy-fixture';
			}

			public function definition(): array {
				++$this->calls->definition;
				return array( 'label' => 'Lazy Fixture', 'controls' => array() );
			}

			public function settings_definition(): array {
				++$this->calls->settings_definition;
				return array(
					'label'       => 'Lazy Settings',
					'description' => 'Settings description.',
					'controls'    => array(),
				);
			}

			public function settings_configured(): bool {
				++$this->calls->settings_configured;
				return true;
			}

			public function sanitize( array $config ): array {
				return $config;
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
		};

		$registry = new Action_Type_Registry( array( $handler ) );
		$registry->freeze();

		$this->assertSame( 0, $calls->definition );
		$this->assertSame( 0, $calls->settings_definition );
		$this->assertSame( 0, $calls->settings_configured );
		$this->assertSame( $handler, $registry->get( 'lazy-fixture' ) );

		$settings_defs = $registry->settings_definitions();
		$this->assertArrayHasKey( 'lazy-fixture', $settings_defs );
		$this->assertSame( 1, $calls->settings_definition );
		$this->assertSame( 0, $calls->definition );

		$editor_defs = $registry->editor_definitions();
		$this->assertArrayHasKey( 'lazy-fixture', $editor_defs );
		$this->assertSame( 1, $calls->definition );
		$this->assertSame( 1, $calls->settings_configured );

		// Second reads are memoized.
		$registry->settings_definitions();
		$registry->editor_definitions();
		$this->assertSame( 1, $calls->definition );
		$this->assertSame( 1, $calls->settings_definition );
		$this->assertSame( 1, $calls->settings_configured );
	}

	private function registry(): Action_Type_Registry {
		return new Action_Type_Registry( array( $this->legacy_action( 'builtin' ) ) );
	}

	private function legacy_action( string $type ): Action_Type {
		return new class( $type ) extends Action_Type {
			public function __construct( private string $type ) {}

			public function type(): string {
				return $this->type;
			}

			public function sanitize( array $config ): array {
				return $config;
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
		};
	}

	/**
	 * @param array<string, mixed> $definition Action definition.
	 */
	private function configurable_action( string $type, array $definition ): Action_Type {
		return new class( $type, $definition ) extends Action_Type {
			/**
			 * @param array<string, mixed> $definition Action definition.
			 */
			public function __construct( private string $type, private array $definition ) {}

			public function type(): string {
				return $this->type;
			}

			public function definition(): array {
				return $this->definition;
			}

			public function sanitize( array $config ): array {
				return $config;
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				return Action_Result::ok();
			}
		};
	}

	/**
	 * @return array<string, mixed>
	 */
	private function valid_definition(): array {
		return array(
			'label'       => 'Fixture action',
			'description' => 'Runs a fixture action.',
			'icon'        => 'dashicons-invalid icon',
			'defaults'    => array(
				'prompt'     => 'Classify %Message%',
				'mode'       => 'short',
				'headers'    => array(),
				'outputName' => 'Result',
			),
			'controls'    => array(
				array(
					'key'          => 'title',
					'type'         => 'text',
					'label'        => 'Title',
					'placeholders' => true,
				),
				array(
					'key'          => 'prompt',
					'type'         => 'textarea',
					'label'        => 'Prompt',
					'help'         => 'Prompt text.',
					'placeholders' => true,
					'visibleWhen'  => array(
						'key'      => 'mode',
						'operator' => '!=',
						'value'    => '',
					),
				),
				array(
					'key'   => 'temperature',
					'type'  => 'number',
					'label' => 'Temperature',
					'min'   => 0,
					'max'   => 2,
					'step'  => 0.1,
				),
				array(
					'key'   => 'enabled',
					'type'  => 'toggle',
					'label' => 'Enabled',
				),
				array(
					'key'     => 'mode',
					'type'    => 'select',
					'label'   => 'Mode',
					'options' => array(
						array(
							'value' => 'short',
							'label' => 'Short',
						),
						array(
							'value' => 2,
							'label' => 'Two',
						),
						array(
							'value' => true,
							'label' => 'Enabled',
						),
					),
				),
				array(
					'key'        => 'sourceField',
					'type'       => 'field',
					'label'      => 'Source field',
					'inputTypes' => array( 'text', 'textarea' ),
				),
				array(
					'key'   => 'outputName',
					'type'  => 'output_name',
					'label' => 'Output field name',
				),
				array(
					'key'               => 'headers',
					'type'              => 'key_value',
					'label'             => 'Headers',
					'keyPlaceholders'   => false,
					'valuePlaceholders' => true,
					'reorderable'       => true,
				),
			),
			'outputs'     => array(
				'text'    => array(
					'nameSetting' => 'outputName',
					'type'        => 'string',
					'maxLength'   => 2_000,
				),
				'score'   => array(
					'nameSetting' => 'outputName',
					'type'        => 'number',
					'min'         => -1,
					'max'         => 1,
				),
				'enabled' => array(
					'nameSetting' => 'outputName',
					'type'        => 'boolean',
				),
				'tags'    => array(
					'nameSetting'   => 'outputName',
					'type'          => 'list<string>',
					'maxItems'      => 100,
					'itemMaxLength' => 200,
				),
				'values'  => array(
					'nameSetting' => 'outputName',
					'type'        => 'list<number>',
					'maxItems'    => 10,
					'itemMin'     => 0,
					'itemMax'     => 100,
				),
				'flags'   => array(
					'nameSetting' => 'outputName',
					'type'        => 'list<boolean>',
					'maxItems'    => 5,
				),
			),
		);
	}

	/**
	 * @param array<string, mixed> $control Control definition.
	 * @return array<string, mixed>
	 */
	private function definition_with_control( array $control ): array {
		return array(
			'label'    => 'Fixture action',
			'controls' => array( $control ),
		);
	}

	/**
	 * @param array<string, mixed> $output Output definition.
	 * @return array<string, mixed>
	 */
	private function definition_with_output( array $output ): array {
		return array(
			'label'    => 'Fixture action',
			'controls' => array(
				array(
					'key'   => 'outputField',
					'type'  => 'output_name',
					'label' => 'Output field',
				),
			),
			'outputs'  => array( 'result' => $output ),
		);
	}
}
