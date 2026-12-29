<?php
/**
 * Pure PHP formula-engine and shared fixture parity tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local test fixture.

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Formulas\Formula_Engine;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;
use PressWOW\Forms\Services\Formulas\Formula_Variables;

final class FormulaEngineUnitTest extends TestCase {

	/**
	 * @dataProvider expression_provider
	 *
	 * @param array<string, mixed> $fixture Shared fixture.
	 * @param array<string, bool>  $capabilities Engine capabilities.
	 */
	public function test_shared_expression_fixture( array $fixture, array $capabilities ): void {
		$timezone = $fixture['context']['timezone'] ?? null;
		if (
			true === ( $fixture['expected']['success'] ?? false )
			&& is_string( $timezone )
			&& 1 !== preg_match( '/^[+-](?:[01]\d|2[0-3]):[0-5]\d$/D', $timezone )
			&& ! in_array( $timezone, DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true )
		) {
			$this->markTestSkipped( sprintf( 'Host PHP tzdata does not include legacy timezone %s.', $timezone ) );
		}

		$result = ( new Formula_Engine() )->evaluate(
			self::fixture_source( $fixture ),
			self::fixture_variables( $fixture ),
			$fixture['context'] ?? array(),
			$capabilities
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

	public function test_dependencies_canonicalize_and_stay_isolated_across_boundaries(): void {
		$shared   = self::fixture()['dependencies'];
		$fixture  = $shared['canonical'];
		$resolver = new Formula_Variables( $shared['descriptors'], $shared['values'], $fixture['beforeIndex'] );
		$this->assertSame( $fixture['expected'], $resolver->canonicalize_dependencies( $fixture['identifiers'] ) );

		$descriptors = array(
			array( 'key' => 'source', 'label' => 'Source value' ),
			array( 'key' => 'result', 'label' => 'Result value' ),
		);
		$first  = new Formula_Variables( $descriptors, array( 'source' => 'first' ), 1 );
		$second = new Formula_Variables( $descriptors, array( 'source' => 'second' ), 2 );

		$this->assertSame( 'first', $first->resolve( 'Source value' )['value'] );
		$this->assertSame( 'formula_self_reference', $first->resolve( 'Result value' )['error'] );
		$this->assertSame( 'second', $second->resolve( 'Source value' )['value'] );
		$this->assertSame( '', $second->resolve( 'Result value' )['value'] );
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

	public function test_source_validator_and_inert_data_boundaries(): void {
		$validator = new Formula_Source_Validator();
		$source    = "  %Amount% + 'x'\n";

		$this->assertSame( $source, $validator->validate_expression( $source )->value );
		$this->assertSame( 'formula_invalid_source', $validator->validate_expression( "\xED\xA0\x80" )->error );
		$this->assertSame( 'formula_invalid_source', $validator->validate_expression( "1\0+2" )->error );
		$this->assertTrue( $validator->validate_template( str_repeat( 'x', 20000 ) )->success );
		$this->assertSame( 'formula_source_too_long', $validator->validate_template( str_repeat( 'x', 20001 ) )->error );

		$engine = new Formula_Engine();
		$this->assertSame( 'formula_non_numeric', $engine->evaluate( '%payload%', array( 'payload' => array( 'constructor' => 'x' ) ) )->error );
		$this->assertSame( 'formula_non_numeric', $engine->evaluate( '%payload%', array( 'payload' => new stdClass() ) )->error );
		$this->assertSame( 'formula_unknown_variable', $engine->evaluate( '%GLOBALS%', array() )->error );
		$this->assertSame( 'formula_invalid_type', $engine->evaluate( "contains(%choices%, 'a')", array( 'choices' => array( 'a', INF ) ) )->error );
	}

	public function test_boolean_conditions_clock_and_length_boundaries(): void {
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
				array( 'status' => 'no', 'count' => 3, 'blocked' => 'no' )
			)->value
		);

		$boundary = '=' . str_repeat( ' ', 4091 ) . '1==1';
		$this->assertSame( 4096, mb_strlen( $boundary, 'UTF-8' ) );
		$this->assertTrue( $engine->evaluate_condition( $boundary )->value );
		$this->assertSame( array( 'missing' ), $engine->evaluate_condition( '=%missing% == "yes"' )->dependencies );

		$clock = $engine->evaluate_condition(
			"=today() == '2026-01-16' && now() == '00:30'",
			array(),
			array( 'timezone' => 'Europe/Zurich', 'serverTimestamp' => '2026-01-15T23:30:00Z' ),
			Formula_Engine::VALIDATION_CAPABILITIES
		);
		$this->assertTrue( $clock->success && true === $clock->value );
	}

	/**
	 * @dataProvider invalid_condition_provider
	 *
	 * @param mixed                $source    Condition source.
	 * @param array<string, mixed> $variables Variables.
	 * @param string               $expected  Expected error code.
	 */
	public function test_condition_contract_rejects_invalid_sources_and_non_boolean_results( mixed $source, array $variables, string $expected ): void {
		$this->assertSame( $expected, ( new Formula_Engine() )->evaluate_condition( $source, $variables )->error );
	}

	/** @return array<string, array{mixed, array<string, mixed>, string}> */
	public static function invalid_condition_provider(): array {
		return array(
			'missing leading equals' => array( '%status% == "yes"', array(), 'formula_syntax_error' ),
			'empty string'           => array( '', array(), 'formula_syntax_error' ),
			'null source'            => array( null, array(), 'formula_invalid_source' ),
			'numeric result'         => array( '=1 + 2', array(), 'formula_invalid_result_type' ),
			'list result'            => array( '=%choices%', array( 'choices' => array( 'a' ) ), 'formula_invalid_result_type' ),
			'unknown variable'       => array( '=%missing% == "yes"', array(), 'formula_unknown_variable' ),
			'nul byte'               => array( "=true\0", array(), 'formula_invalid_source' ),
			'over length limit'      => array( '=' . str_repeat( '1', 4096 ), array(), 'formula_source_too_long' ),
		);
	}

	public function test_capability_gates_and_repeated_evaluations_do_not_leak_state(): void {
		$engine  = new Formula_Engine();
		$context = array( 'timezone' => 'UTC', 'serverTimestamp' => '2026-01-15T23:30:00Z' );

		$this->assertSame( 'formula_unknown_function', $engine->inspect( 'today()' )['error'] );
		$this->assertSame( 'formula_unknown_function', $engine->evaluate( 'today()', array(), $context )->error );
		$this->assertSame( 'formula_unknown_function', $engine->evaluate_condition( '=now() == "23:30"', array(), $context )->error );
		$this->assertNull( $engine->inspect( 'today()', Formula_Engine::VALIDATION_CAPABILITIES )['error'] );
		$this->assertSame( '2026-01-15', $engine->evaluate( 'today()', array(), $context, Formula_Engine::VALIDATION_CAPABILITIES )->value );

		// Repeated evaluations with changing variables, capability key order, and >512 distinct expressions stay accurate.
		$this->assertSame( 2, $engine->evaluate( '%value% + 1', array( 'value' => 1 ) )->value );
		$this->assertSame( 6, $engine->evaluate( '%value% + 1', array( 'value' => 5 ), array(), array( 'temporal' => false ) )->value );
		$this->assertNull( $engine->inspect( 'today()', array( 'server_validation' => false, 'temporal' => true ) )['error'] );
		$this->assertNull( $engine->inspect( 'today()', array( 'temporal' => true, 'server_validation' => false ) )['error'] );
		for ( $index = 0; $index <= 513; ++$index ) {
			$this->assertNull( $engine->inspect( (string) $index )['error'] );
		}
		$this->assertSame( 0, $engine->evaluate( '0' )->value );

		foreach ( array( 'isWordPressUsernameAvailable("u")', 'isWordPressEmailAvailable("u@example.com")' ) as $source ) {
			$this->assertSame( 'formula_unknown_function', $engine->inspect( $source )['error'] );
			$this->assertSame( 'formula_unknown_function', $engine->inspect( $source, Formula_Engine::VALIDATION_CAPABILITIES )['error'] );
			$this->assertNull( $engine->inspect( $source, Formula_Engine::SERVER_VALIDATION_CAPABILITIES )['error'] );
		}
	}

	/** @return iterable<string, array{array<string, mixed>, array<string, bool>}> */
	public static function expression_provider(): iterable {
		$fixture = self::fixture();
		foreach ( $fixture['expressions'] as $case ) {
			yield 'expr: ' . $case['name'] => array( $case, array() );
		}
		foreach ( $fixture['validationExpressions'] as $case ) {
			yield 'validation: ' . $case['name'] => array( $case, Formula_Engine::VALIDATION_CAPABILITIES );
		}
		foreach ( $fixture['formatting'] as $case ) {
			yield 'format: ' . $case['name'] => array( $case, array() );
		}
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function dependency_provider(): iterable {
		foreach ( self::fixture()['dependencies']['cases'] as $case ) {
			yield $case['name'] => array( $case );
		}
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function scoped_evaluation_provider(): iterable {
		foreach ( self::fixture()['dependencies']['evaluationCases'] as $case ) {
			yield $case['name'] => array( $case );
		}
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function expression_limit_provider(): iterable {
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
		$json    = (string) file_get_contents( dirname( __DIR__, 5 ) . '/tests/fixtures/formulas.json' );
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
