<?php
/**
 * Runtime action field-reference integrity integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Runner;
use PressWOW\Forms\Services\Actions\Action_Type;
use PressWOW\Forms\Services\Actions\Sensitive_Action_Context;
use PressWOW\Forms\Services\Actions\Sensitive_Action_Type;

final class ActionReferenceRuntimeIntegrationTest extends WP_UnitTestCase {

	/** @var array<int, string> */
	private array $events = array();

	private function context(): Action_Context {
		return new Action_Context(
			0,
			0,
			array( 'email' => 'person@example.org' ),
			array( 'email' => 'Email' ),
			'https://example.org/'
		);
	}

	/** @return array<int, array<string, string>> */
	private function descriptors(): array {
		return array(
			array(
				'key'       => 'email',
				'label'     => 'Email',
				'inputType' => 'email',
			),
		);
	}

	public function test_stale_ordinary_template_is_audited_and_skipped_while_a_later_valid_action_runs(): void {
		$stale = $this->ordinary_fixture(
			'ordinary-stale',
			function (): void {
				$this->events[] = 'stale';
			}
		);
		$later = $this->ordinary_fixture(
			'ordinary-later',
			function (): void {
				$this->events[] = 'later';
			}
		);

		$results = ( new Action_Runner( array( $stale, $later ) ) )->run_all(
			array(
				array(
					'type'     => 'ordinary-stale',
					'settings' => array(
						'mappedField' => 'email',
						'template'    => 'Hello %Deleted field%',
					),
				),
				array(
					'type'     => 'ordinary-later',
					'settings' => array(
						'mappedField' => 'email',
						'template'    => 'Hello %Email%',
					),
				),
			),
			$this->context(),
			null,
			$this->descriptors()
		);

		$this->assertSame( array( 'later' ), $this->events );
		$this->assertCount( 2, $results->all() );
		$this->assertSame( 'action_field_reference_invalid', $results->all()[0]['result']->code );
		$this->assertSame( 'skipped', $results->all()[0]['result']->status );
		$this->assertTrue( $results->all()[1]['result']->success );
	}

	public function test_sensitive_stale_direct_mapping_fails_before_any_provider_side_effect(): void {
		$ordinary  = $this->ordinary_fixture(
			'ordinary-before-sensitive',
			function (): void {
				$this->events[] = 'ordinary';
			}
		);
		$sensitive = $this->sensitive_fixture(
			function (): void {
				$this->events[] = 'sensitive';
			}
		);

		$results = ( new Action_Runner( array( $ordinary, $sensitive ) ) )->run_all(
			array(
				array(
					'type'     => 'ordinary-before-sensitive',
					'settings' => array(
						'mappedField' => 'email',
						'template'    => '',
					),
				),
				array(
					'type'     => 'sensitive-stale',
					'settings' => array(
						'mappedField' => 'deleted',
						'template'    => '',
					),
				),
			),
			$this->context(),
			null,
			$this->descriptors()
		);

		$this->assertSame( array(), $this->events );
		$this->assertCount( 0, $results->all() );
		$this->assertInstanceOf( WP_Error::class, $results->blocking_error() );
		$this->assertSame( 'pwforms_validation_failed', $results->blocking_error()->get_error_code() );
	}

	public function test_explicitly_optional_direct_mapping_may_clear_in_memory(): void {
		$received = null;
		$handler  = $this->ordinary_fixture(
			'optional-mapping',
			static function ( array $config ) use ( &$received ): void {
				$received = $config;
			},
			false
		);

		$results = ( new Action_Runner( array( $handler ) ) )->run_all(
			array(
				array(
					'type'     => 'optional-mapping',
					'settings' => array( 'mappedField' => 'deleted' ),
				),
			),
			$this->context(),
			null,
			$this->descriptors()
		);

		$this->assertSame( '', $received['mappedField'] );
		$this->assertTrue( $results->all()[0]['result']->success );
	}

	public function test_legacy_direct_runner_call_without_descriptors_preserves_extension_compatibility(): void {
		$runs    = 0;
		$handler = $this->ordinary_fixture(
			'legacy-compatible',
			static function () use ( &$runs ): void {
				++$runs;
			}
		);

		( new Action_Runner( array( $handler ) ) )->run_all(
			array(
				array(
					'type'     => 'legacy-compatible',
					'settings' => array(
						'mappedField' => 'deleted',
						'template'    => '',
					),
				),
			),
			$this->context()
		);

		$this->assertSame( 1, $runs );
	}

	/** @param Closure(array<string, mixed>): void|Closure(): void $callback */
	private function ordinary_fixture( string $slug, Closure $callback, bool $required = true ): Action_Type {
		return new class( $slug, $callback, $required ) extends Action_Type {

			/** @param Closure(array<string, mixed>): void|Closure(): void $callback */
			public function __construct( private string $slug, private Closure $callback, private bool $required ) {}

			public function type(): string {
				return $this->slug;
			}

			public function definition(): array {
				return ActionReferenceRuntimeIntegrationTest::fixture_definition( $this->required );
			}

			public function sanitize( array $config ): array {
				return $config;
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				unset( $context );
				( $this->callback )( $config );
				return Action_Result::ok();
			}
		};
	}

	/** @param Closure(): void $callback */
	private function sensitive_fixture( Closure $callback ): Action_Type {
		return new class( $callback ) extends Action_Type implements Sensitive_Action_Type {
			public function is_blocking(): bool {
				return true;
			}

			/** @param Closure(): void $callback */
			public function __construct( private Closure $callback ) {}

			public function type(): string {
				return 'sensitive-stale';
			}

			public function definition(): array {
				return ActionReferenceRuntimeIntegrationTest::fixture_definition();
			}

			public function sanitize( array $config ): array {
				return $config;
			}

			public function run( array $config, Action_Context $context ): Action_Result {
				unset( $config, $context );
				( $this->callback )();
				return Action_Result::ok();
			}

			public function sensitive_field_references( array $config ): array {
				return array( (string) ( $config['mappedField'] ?? '' ) );
			}

			public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $scoped_context ): Action_Result {
				unset( $config, $safe_context, $scoped_context );
				( $this->callback )();
				return Action_Result::ok();
			}

			public function blocking_error( Action_Result $result ): WP_Error {
				unset( $result );
				return new WP_Error( 'pwforms_validation_failed', 'Unsafe action.', array( 'status' => 400 ) );
			}
		};
	}

	/** @return array<string, mixed> */
	public static function fixture_definition( bool $required = true ): array {
		return array(
			'label'    => 'Ordinary fixture',
			'defaults' => array(
				'mappedField' => '',
				'template'    => '',
			),
			'controls' => array(
				array(
					'key'        => 'mappedField',
					'type'       => 'field',
					'label'      => 'Mapped field',
					'inputTypes' => array( 'email' ),
					'required'   => $required,
				),
				array(
					'key'          => 'template',
					'type'         => 'text',
					'label'        => 'Template',
					'placeholders' => true,
					'formulas'     => true,
				),
			),
		);
	}
}
