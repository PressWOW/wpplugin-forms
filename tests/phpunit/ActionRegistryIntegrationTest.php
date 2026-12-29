<?php
/**
 * Action type registry and definition validator integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Definition_Validator;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;

final class ActionRegistryIntegrationTest extends Integration_Test_Case {

	public function test_freeze_runs_filter_once_rejects_bad_slugs_and_supports_replace_or_remove(): void {
		$calls       = 0;
		$fixture     = $this->configurable_action( 'fixture-ai', $this->valid_definition() );
		$replacement = $this->simple_action( 'builtin' );

		$this->track_filter(
			'pwforms_action_types',
			function ( array $types ) use ( &$calls, $fixture, $replacement ): array {
				++$calls;
				$types['fixture-ai'] = $fixture;
				$types['builtin']    = $replacement;
				$types['wrong-key']  = $this->simple_action( 'actual-key' );
				$types['Bad Slug']   = $this->simple_action( 'Bad Slug' );
				unset( $types['removable'] );
				return $types;
			}
		);

		$registry = new Action_Type_Registry( array( $this->simple_action( 'builtin' ), $this->simple_action( 'removable' ) ) );
		$registry->register_hooks();
		$this->assertSame( 5, has_action( 'init', array( $registry, 'freeze' ) ) );
		remove_action( 'init', array( $registry, 'freeze' ), 5 );

		$registry->freeze();
		$registry->freeze();

		$this->assertSame( 1, $calls );
		$this->assertSame( $fixture, $registry->get( 'fixture-ai' ) );
		$this->assertSame( $replacement, $registry->get( 'builtin' ) );
		$this->assertNull( $registry->get( 'removable' ) );
		$this->assertNull( $registry->get( 'wrong-key' ) );
		$this->assertNull( $registry->get( 'Bad Slug' ) );
		$this->assertSame( 'fixture-ai', $registry->editor_definitions()['fixture-ai']['type'] );
	}

	public function test_invalid_or_throwing_definitions_keep_handlers_executable_and_capabilities_intact(): void {
		$invalid = new class() extends Action_Type {
			public function type(): string { return 'invalid-capable'; }
			public function is_singleton(): bool { return true; }
			public function is_blocking(): bool { return true; }
			public function definition(): array { return array( 'label' => '' ); }
			public function sanitize( array $config ): array { return $config; }
			public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::ok(); }
		};
		$throwing = new class() extends Action_Type {
			public function type(): string { return 'throwing-capable'; }
			public function is_singleton(): bool { return true; }
			public function is_blocking(): bool { return true; }
			public function definition(): array { throw new RuntimeException( 'Definition failed.' ); }
			public function sanitize( array $config ): array { return $config; }
			public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::ok(); }
		};

		$registry = new Action_Type_Registry( array( $invalid, $throwing ) );
		$registry->freeze();

		foreach ( array( 'invalid-capable' => $invalid, 'throwing-capable' => $throwing ) as $slug => $handler ) {
			$this->assertSame( $handler, $registry->get( $slug ) );
			$this->assertTrue( $registry->is_singleton( $slug ) );
			$this->assertTrue( $registry->is_blocking( $slug ) );
			$this->assertArrayNotHasKey( $slug, $registry->editor_definitions() );
		}
	}

	public function test_throwing_filter_falls_back_to_builtins_and_unfrozen_reads_throw(): void {
		$builtin  = $this->simple_action( 'builtin' );
		$unfrozen = new Action_Type_Registry( array( $builtin ) );

		foreach ( array( 'get', 'all', 'editor_definitions' ) as $method ) {
			try {
				'get' === $method ? $unfrozen->get( 'builtin' ) : $unfrozen->{$method}();
				$this->fail( "$method() did not throw before freeze." );
			} catch ( LogicException ) {
				$this->addToAssertionCount( 1 );
			}
		}

		$this->track_filter(
			'pwforms_action_types',
			static function (): array {
				throw new RuntimeException( 'Registration failed.' );
			}
		);
		$unfrozen->freeze();
		$this->assertSame( $builtin, $unfrozen->get( 'builtin' ) );
	}

	public function test_freeze_defers_and_memoizes_editor_and_settings_definitions(): void {
		$calls   = (object) array( 'definition' => 0, 'settings_definition' => 0, 'settings_configured' => 0 );
		$handler = new class( $calls ) extends Action_Type {
			public function __construct( private object $calls ) {}
			public function type(): string { return 'lazy-fixture'; }
			public function definition(): array { ++$this->calls->definition; return array( 'label' => 'Lazy', 'controls' => array() ); }
			public function settings_definition(): array { ++$this->calls->settings_definition; return array( 'label' => 'Lazy Settings', 'controls' => array() ); }
			public function settings_configured(): bool { ++$this->calls->settings_configured; return true; }
			public function sanitize( array $config ): array { return $config; }
			public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::ok(); }
		};

		$registry = new Action_Type_Registry( array( $handler ) );
		$registry->freeze();

		$this->assertSame( 0, $calls->definition );
		$this->assertSame( 0, $calls->settings_definition );
		$this->assertArrayHasKey( 'lazy-fixture', $registry->settings_definitions() );
		$this->assertSame( 1, $calls->settings_definition );
		$this->assertSame( 0, $calls->definition );

		$this->assertArrayHasKey( 'lazy-fixture', $registry->editor_definitions() );
		$registry->settings_definitions();
		$registry->editor_definitions();
		$this->assertSame( 1, $calls->definition );
		$this->assertSame( 1, $calls->settings_definition );
		$this->assertSame( 1, $calls->settings_configured );
	}

	public function test_validator_normalizes_all_control_and_output_types(): void {
		$normalized = Action_Definition_Validator::normalize( $this->valid_definition() );

		$this->assertNotNull( $normalized );
		$this->assertSame( 'admin-generic', $normalized['icon'] );
		$this->assertCount( 8, $normalized['controls'] );
		$this->assertTrue( $normalized['controls'][0]['placeholders'] );
		$this->assertSame( '!=', $normalized['controls'][1]['visibleWhen']['operator'] );
		$this->assertSame( 'number', $normalized['outputs']['score']['type'] );
		$this->assertSame( 100, $normalized['outputs']['tags']['maxItems'] );
	}

	/**
	 * @dataProvider invalid_definition_provider
	 *
	 * @param array<string, mixed> $definition
	 */
	public function test_validator_rejects_invalid_definitions_and_caps( array $definition ): void {
		$this->assertNull( Action_Definition_Validator::normalize( $definition ) );
	}

	/** @return array<string, array{0: array<string, mixed>}> */
	public static function invalid_definition_provider(): array {
		$with_control = static fn( array $c ): array => array( 'label' => 'Fixture', 'controls' => array( $c ) );
		$with_output  = static fn( array $o ): array => array(
			'label'    => 'Fixture',
			'controls' => array( array( 'key' => 'out', 'type' => 'output_name', 'label' => 'Out' ) ),
			'outputs'  => array( 'result' => $o ),
		);

		return array(
			'toggle with options'         => array( $with_control( array( 'key' => 'e', 'type' => 'toggle', 'label' => 'E', 'options' => array() ) ) ),
			'select non-scalar option'    => array( $with_control( array( 'key' => 'm', 'type' => 'select', 'label' => 'M', 'options' => array( array( 'value' => array(), 'label' => 'Bad' ) ) ) ) ),
			'invalid visibleWhen op'      => array( $with_control( array( 'key' => 'p', 'type' => 'text', 'label' => 'P', 'visibleWhen' => array( 'key' => 'm', 'operator' => '>', 'value' => 'x' ) ) ) ),
			'boolean output maxLength'    => array( $with_output( array( 'nameSetting' => 'out', 'type' => 'boolean', 'maxLength' => 10 ) ) ),
			'unsupported object output'   => array( $with_output( array( 'nameSetting' => 'out', 'type' => 'object' ) ) ),
			'string maxLength over cap'   => array( $with_output( array( 'nameSetting' => 'out', 'type' => 'string', 'maxLength' => 100_001 ) ) ),
			'list maxItems over cap'      => array( $with_output( array( 'nameSetting' => 'out', 'type' => 'list<string>', 'maxItems' => 101 ) ) ),
			'list itemMaxLength over cap' => array( $with_output( array( 'nameSetting' => 'out', 'type' => 'list<string>', 'itemMaxLength' => 100_001 ) ) ),
			'infinite min'                => array( $with_output( array( 'nameSetting' => 'out', 'type' => 'number', 'min' => INF ) ) ),
			'min greater than max'        => array( $with_output( array( 'nameSetting' => 'out', 'type' => 'number', 'min' => 10, 'max' => 5 ) ) ),
			'closure default'             => array( array( 'label' => 'Bad', 'defaults' => array( 'cb' => static fn() => true ), 'controls' => array() ) ),
			'invalid utf8 default'        => array( array( 'label' => 'Bad', 'defaults' => array( 'v' => "\xB1\x31" ), 'controls' => array() ) ),
			'invalid utf8 default key'    => array( array( 'label' => 'Bad', 'defaults' => array( "\xB1\x31" => 'v' ), 'controls' => array() ) ),
		);
	}

	private function simple_action( string $type ): Action_Type {
		return new class( $type ) extends Action_Type {
			public function __construct( private string $type ) {}
			public function type(): string { return $this->type; }
			public function sanitize( array $config ): array { return $config; }
			public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::ok(); }
		};
	}

	/** @param array<string, mixed> $definition */
	private function configurable_action( string $type, array $definition ): Action_Type {
		return new class( $type, $definition ) extends Action_Type {
			/** @param array<string, mixed> $definition */
			public function __construct( private string $type, private array $definition ) {}
			public function type(): string { return $this->type; }
			public function definition(): array { return $this->definition; }
			public function sanitize( array $config ): array { return $config; }
			public function run( array $config, Action_Context $context ): Action_Result { return Action_Result::ok(); }
		};
	}

	/** @return array<string, mixed> */
	private function valid_definition(): array {
		return array(
			'label'       => 'Fixture action',
			'description' => 'Runs a fixture action.',
			'icon'        => 'dashicons-invalid icon',
			'defaults'    => array( 'prompt' => 'Classify %Message%', 'mode' => 'short', 'headers' => array(), 'outputName' => 'Result' ),
			'controls'    => array(
				array( 'key' => 'title', 'type' => 'text', 'label' => 'Title', 'placeholders' => true ),
				array( 'key' => 'prompt', 'type' => 'textarea', 'label' => 'Prompt', 'placeholders' => true, 'visibleWhen' => array( 'key' => 'mode', 'operator' => '!=', 'value' => '' ) ),
				array( 'key' => 'temperature', 'type' => 'number', 'label' => 'Temp', 'min' => 0, 'max' => 2, 'step' => 0.1 ),
				array( 'key' => 'enabled', 'type' => 'toggle', 'label' => 'Enabled' ),
				array( 'key' => 'mode', 'type' => 'select', 'label' => 'Mode', 'options' => array( array( 'value' => 'short', 'label' => 'Short' ), array( 'value' => 2, 'label' => 'Two' ), array( 'value' => true, 'label' => 'On' ) ) ),
				array( 'key' => 'sourceField', 'type' => 'field', 'label' => 'Source', 'inputTypes' => array( 'text', 'textarea' ) ),
				array( 'key' => 'outputName', 'type' => 'output_name', 'label' => 'Output' ),
				array( 'key' => 'headers', 'type' => 'key_value', 'label' => 'Headers', 'keyPlaceholders' => false, 'valuePlaceholders' => true, 'reorderable' => true ),
			),
			'outputs'     => array(
				'text'    => array( 'nameSetting' => 'outputName', 'type' => 'string', 'maxLength' => 2_000 ),
				'score'   => array( 'nameSetting' => 'outputName', 'type' => 'number', 'min' => -1, 'max' => 1 ),
				'enabled' => array( 'nameSetting' => 'outputName', 'type' => 'boolean' ),
				'tags'    => array( 'nameSetting' => 'outputName', 'type' => 'list<string>', 'maxItems' => 100, 'itemMaxLength' => 200 ),
				'values'  => array( 'nameSetting' => 'outputName', 'type' => 'list<number>', 'maxItems' => 10, 'itemMin' => 0, 'itemMax' => 100 ),
				'flags'   => array( 'nameSetting' => 'outputName', 'type' => 'list<boolean>', 'maxItems' => 5 ),
			),
		);
	}
}
