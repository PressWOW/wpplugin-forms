<?php
/**
 * Shared JavaScript/PHP formula-engine parity tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Formulas\Formula_Engine;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;
use PressWOW\Forms\Services\Formulas\Formula_Variables;

final class FormulaEngineIntegrationTest extends WP_UnitTestCase {

	/**
	 * @dataProvider expression_provider
	 *
	 * @param array<string, mixed> $fixture Shared fixture.
	 */
	public function test_shared_expression_fixture( array $fixture ): void {
		$result = ( new Formula_Engine() )->evaluate(
			self::fixture_source( $fixture ),
			self::fixture_variables( $fixture ),
			$fixture['context'] ?? array(),
			in_array( $fixture, self::fixture()['validationExpressions'], true ) ? Formula_Engine::VALIDATION_CAPABILITIES : array()
		);

		$this->assertSame( $fixture['expected'], $result->to_array(), $fixture['name'] );
	}

	/**
	 * @dataProvider dependency_provider
	 *
	 * @param array<string, mixed> $fixture Dependency fixture.
	 */
	public function test_key_first_unique_label_and_scope_resolution( array $fixture ): void {
		$shared   = self::fixture()['dependencies'];
		$resolver = new Formula_Variables( $shared['descriptors'], $shared['values'], $fixture['beforeIndex'] );

		$this->assertSame( $fixture['expected'], $resolver->resolve( $fixture['identifier'] ), $fixture['name'] );
	}

	public function test_dependencies_are_canonicalized_and_deduplicated(): void {
		$shared   = self::fixture()['dependencies'];
		$fixture  = $shared['canonical'];
		$resolver = new Formula_Variables( $shared['descriptors'], $shared['values'], $fixture['beforeIndex'] );

		$this->assertSame( $fixture['expected'], $resolver->canonicalize_dependencies( $fixture['identifiers'] ) );
	}

	public function test_descriptor_indexes_are_reused_across_boundaries_while_values_remain_current(): void {
		$descriptors = array(
			array(
				'key'   => 'source',
				'label' => 'Source value',
			),
			array(
				'key'   => 'result',
				'label' => 'Result value',
			),
		);
		$first       = new Formula_Variables( $descriptors, array( 'source' => 'first' ), 1 );
		$this->assertSame( 'first', $first->resolve( 'Source value' )['value'] );
		$this->assertSame( 'formula_self_reference', $first->resolve( 'Result value' )['error'] );

		$property         = new ReflectionProperty( Formula_Variables::class, 'descriptor_indexes' );
		$first_cache_size = count( $property->getValue() );
		$second           = new Formula_Variables( $descriptors, array( 'source' => 'second' ), 2 );

		$this->assertSame( 'second', $second->resolve( 'Source value' )['value'] );
		$this->assertSame( '', $second->resolve( 'Result value' )['value'] );
		$this->assertSame( $first_cache_size, count( $property->getValue() ) );
	}

	/**
	 * @dataProvider scoped_evaluation_provider
	 *
	 * @param array<string, mixed> $fixture Evaluation fixture.
	 */
	public function test_scoped_resolver_errors_are_preserved_during_evaluation( array $fixture ): void {
		$shared   = self::fixture()['dependencies'];
		$resolver = new Formula_Variables( $shared['descriptors'], $shared['values'], $fixture['beforeIndex'] );

		$this->assertSame(
			$fixture['expected'],
			( new Formula_Engine() )->evaluate( $fixture['source'], $resolver )->to_array(),
			$fixture['name']
		);
	}

	/**
	 * @dataProvider expression_limit_provider
	 *
	 * @param array<string, mixed> $fixture Limit fixture.
	 */
	public function test_shared_expression_limits( array $fixture ): void {
		$result = ( new Formula_Engine() )->evaluate(
			self::fixture_source( $fixture ),
			self::fixture_variables( $fixture )
		);

		$this->assertFalse( $result->success, $fixture['name'] );
		$this->assertSame( $fixture['error'], $result->error, $fixture['name'] );
	}

	public function test_source_validator_returns_exact_source_and_rejects_malformed_utf8(): void {
		$validator = new Formula_Source_Validator();
		$source    = "  %Amount% + 'x'\n";

		$this->assertSame( $source, $validator->validate_expression( $source )->value );
		$this->assertSame( 'formula_invalid_source', $validator->validate_expression( "\xED\xA0\x80" )->error );
		$this->assertSame( 'formula_invalid_source', $validator->validate_expression( "1\0+2" )->error );
		$this->assertTrue( $validator->validate_template( str_repeat( 'x', 20000 ) )->success );
		$this->assertSame( 'formula_source_too_long', $validator->validate_template( str_repeat( 'x', 20001 ) )->error );
	}

	public function test_array_and_object_values_remain_inert_data(): void {
		$engine = new Formula_Engine();

		$this->assertSame( 'formula_non_numeric', $engine->evaluate( '%payload%', array( 'payload' => array( 'constructor' => 'x' ) ) )->error );
		$this->assertSame( 'formula_non_numeric', $engine->evaluate( '%payload%', array( 'payload' => new stdClass() ) )->error );
		$this->assertSame( 'formula_unknown_variable', $engine->evaluate( '%GLOBALS%', array() )->error );
	}

	public function test_non_finite_list_members_are_rejected_as_an_invalid_list_type(): void {
		$result = ( new Formula_Engine() )->evaluate(
			"contains(%choices%, 'a')",
			array( 'choices' => array( 'a', INF ) )
		);

		$this->assertSame( 'formula_invalid_type', $result->error );
	}

	public function test_boolean_conditions_use_the_shared_expression_engine(): void {
		$engine = new Formula_Engine();

		$this->assertSame(
			array(
				'success'      => true,
				'value'        => true,
				'type'         => 'boolean',
				'error'        => null,
				'dependencies' => array( 'status' ),
			),
			$engine->evaluate_condition( '=%status% == "yes"', array( 'status' => 'yes' ) )->to_array()
		);
		$this->assertTrue(
			$engine->evaluate_condition(
				'=(%status% == "yes" || %count% > 2) && !(%blocked% == "yes")',
				array(
					'status'  => 'no',
					'count'   => 3,
					'blocked' => 'no',
				)
			)->value
		);
	}

	public function test_condition_contract_rejects_invalid_sources_and_non_boolean_results(): void {
		$engine = new Formula_Engine();

		$this->assertSame( 'formula_syntax_error', $engine->evaluate_condition( '%status% == "yes"' )->error );
		$this->assertSame( 'formula_syntax_error', $engine->evaluate_condition( '' )->error );
		$this->assertSame( 'formula_invalid_source', $engine->evaluate_condition( null )->error );
		$this->assertSame( 'formula_invalid_result_type', $engine->evaluate_condition( '=1 + 2' )->error );
		$this->assertSame( 'formula_invalid_result_type', $engine->evaluate_condition( '=%choices%', array( 'choices' => array( 'a' ) ) )->error );
		$this->assertSame( 'formula_unknown_variable', $engine->evaluate_condition( '=%missing% == "yes"' )->error );
		$this->assertSame( 'formula_invalid_source', $engine->evaluate_condition( "=true\0" )->error );
		$this->assertSame( 'formula_source_too_long', $engine->evaluate_condition( '=' . str_repeat( '1', 4096 ) )->error );
	}

	public function test_condition_source_limit_includes_the_leading_marker_and_errors_preserve_dependencies(): void {
		$engine   = new Formula_Engine();
		$boundary = '=' . str_repeat( ' ', 4091 ) . '1==1';

		$this->assertSame( 4096, mb_strlen( $boundary, 'UTF-8' ) );
		$this->assertTrue( $engine->evaluate_condition( $boundary )->value );
		$this->assertSame(
			array( 'missing' ),
			$engine->evaluate_condition( '=%missing% == "yes"' )->dependencies
		);
	}

	public function test_condition_evaluation_accepts_the_same_injected_clock_context(): void {
		$result = ( new Formula_Engine() )->evaluate_condition(
			"=today() == '2026-01-16' && now() == '00:30'",
			array(),
			array(
				'timezone'        => 'Europe/Zurich',
				'serverTimestamp' => '2026-01-15T23:30:00Z',
			),
			Formula_Engine::VALIDATION_CAPABILITIES
		);

		$this->assertTrue( $result->success );
		$this->assertTrue( $result->value );
	}

	public function test_clock_functions_require_the_validation_temporal_capability(): void {
		$engine  = new Formula_Engine();
		$context = array(
			'timezone'        => 'UTC',
			'serverTimestamp' => '2026-01-15T23:30:00Z',
		);

		$this->assertSame( 'formula_unknown_function', $engine->inspect( 'today()' )['error'] );
		$this->assertSame( 'formula_unknown_function', $engine->evaluate( 'today()', array(), $context )->error );
		$this->assertSame( 'formula_unknown_function', $engine->evaluate_condition( '=now() == "23:30"', array(), $context )->error );
		$this->assertNull( $engine->inspect( 'today()', Formula_Engine::VALIDATION_CAPABILITIES )['error'] );
		$this->assertSame( '2026-01-15', $engine->evaluate( 'today()', array(), $context, Formula_Engine::VALIDATION_CAPABILITIES )->value );
	}

	public function test_parse_cache_uses_exact_source_and_normalized_capabilities_without_caching_values(): void {
		$engine = new Formula_Engine();

		$this->assertSame( 2, $engine->evaluate( '%value% + 1', array( 'value' => 1 ) )->value );
		$this->assertSame( 6, $engine->evaluate( '%value% + 1', array( 'value' => 5 ), array(), array( 'temporal' => false ) )->value );
		$this->assertSame( 'formula_unknown_function', $engine->inspect( 'today()' )['error'] );
		$this->assertNull(
			$engine->inspect(
				'today()',
				array(
					'server_validation' => false,
					'temporal'          => true,
				)
			)['error']
		);
		$this->assertNull(
			$engine->inspect(
				'today()',
				array(
					'temporal'          => true,
					'server_validation' => false,
				)
			)['error']
		);
		$this->assertSame( 3, $this->parse_cache_size( $engine ) );
	}

	public function test_parse_cache_has_deterministic_request_bound(): void {
		$engine = new Formula_Engine();
		for ( $index = 0; $index <= 512; ++$index ) {
			$this->assertNull( $engine->inspect( (string) $index )['error'] );
		}

		$this->assertSame( 512, $this->parse_cache_size( $engine ) );
		$before = $this->parse_cache_keys( $engine );
		$this->assertNull( $engine->inspect( '0' )['error'] );
		$after = $this->parse_cache_keys( $engine );
		$this->assertSame( 512, count( $after ) );
		$this->assertNotSame( $before, $after );
		$this->assertSame( array_slice( $before, 1 ), array_slice( $after, 0, -1 ) );
	}

	public function test_database_functions_require_the_server_validation_capability(): void {
		$engine  = new Formula_Engine();
		$sources = array(
			'isWordPressUsernameAvailable("formula-capability-user")',
			'isWordPressEmailAvailable("formula-capability@example.com")',
		);

		foreach ( $sources as $source ) {
			$this->assertSame( 'formula_unknown_function', $engine->inspect( $source )['error'] );
			$this->assertSame( 'formula_unknown_function', $engine->inspect( $source, Formula_Engine::VALIDATION_CAPABILITIES )['error'] );
			$this->assertNull( $engine->inspect( $source, Formula_Engine::SERVER_VALIDATION_CAPABILITIES )['error'] );
			$this->assertTrue( $engine->evaluate( $source, array(), array(), Formula_Engine::SERVER_VALIDATION_CAPABILITIES )->value );
		}
	}

	private function parse_cache_size( Formula_Engine $engine ): int {
		$property = new ReflectionProperty( $engine, 'parse_cache' );
		$value    = $property->getValue( $engine );

		return is_array( $value ) ? count( $value ) : -1;
	}

	/** @return array<int, string> */
	private function parse_cache_keys( Formula_Engine $engine ): array {
		$property = new ReflectionProperty( $engine, 'parse_cache' );
		$value    = $property->getValue( $engine );

		return is_array( $value ) ? array_keys( $value ) : array();
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public function expression_provider(): iterable {
		$fixture = self::fixture();
		foreach ( array_merge( $fixture['expressions'], $fixture['validationExpressions'], $fixture['formatting'] ) as $case ) {
			yield $case['name'] => array( $case );
		}
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public function dependency_provider(): iterable {
		foreach ( self::fixture()['dependencies']['cases'] as $case ) {
			yield $case['name'] => array( $case );
		}
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public function scoped_evaluation_provider(): iterable {
		foreach ( self::fixture()['dependencies']['evaluationCases'] as $case ) {
			yield $case['name'] => array( $case );
		}
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public function expression_limit_provider(): iterable {
		foreach ( self::fixture()['limitCases'] as $case ) {
			if ( 'expression' === $case['kind'] ) {
				yield $case['name'] => array( $case );
			}
		}
	}

	/** @return array<string, mixed> */
	private static function fixture(): array {
		static $fixture;
		if ( is_array( $fixture ) ) {
			return $fixture;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local committed test fixture.
		$json = file_get_contents( dirname( __DIR__ ) . '/fixtures/formulas.json' );
		if ( false === $json ) {
			throw new RuntimeException( 'Unable to read formula fixture.' );
		}
		// PHP rejects the intentional unpaired-surrogate template fixture while
		// JavaScript preserves it. Task 2 does not consume templates, so replace
		// that one JSON token before decoding the shared document.
		$json    = str_replace( '"\\ud800"', '"__PWFORMS_UNPAIRED_SURROGATE__"', $json );
		$fixture = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );

		return $fixture;
	}

	/** @param array<string, mixed> $fixture Fixture case. */
	private static function fixture_source( array $fixture ): mixed {
		if ( array_key_exists( 'source', $fixture ) ) {
			return $fixture['source'];
		}
		if ( array_key_exists( 'sourceRepeat', $fixture ) ) {
			return ( $fixture['sourcePrefix'] ?? '' ) . str_repeat( $fixture['sourceRepeat']['value'], $fixture['sourceRepeat']['count'] );
		}
		if ( array_key_exists( 'sourceWrap', $fixture ) ) {
			$wrap = $fixture['sourceWrap'];
			return str_repeat( $wrap['prefix'], $wrap['count'] ) . $wrap['value'] . str_repeat( $wrap['suffix'], $wrap['count'] );
		}
		if ( array_key_exists( 'argumentCall', $fixture ) ) {
			$call = $fixture['argumentCall'];
			return $call['name'] . '(' . implode( ',', array_fill( 0, $call['count'], $call['value'] ) ) . ')';
		}
		throw new RuntimeException( 'Fixture has no source.' );
	}

	/**
	 * @param array<string, mixed> $fixture Fixture case.
	 * @return array<string, mixed>
	 */
	private static function fixture_variables( array $fixture ): array {
		$variables = $fixture['variables'] ?? array();
		if ( array_key_exists( 'variablesRepeat', $fixture ) ) {
			$repeat                      = $fixture['variablesRepeat'];
			$variables[ $repeat['key'] ] = str_repeat( $repeat['value'], $repeat['count'] );
		}
		return $variables;
	}
}
