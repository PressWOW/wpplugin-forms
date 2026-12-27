<?php
/**
 * Condition evaluator unit tests (pure PHP — future branching seam).
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Condition_Evaluator;

final class ConditionEvaluatorUnitTest extends TestCase {

	public function test_string_equality_and_inequality(): void {
		$this->assertTrue( Condition_Evaluator::evaluate( 'pro', '==', 'pro' ) );
		$this->assertFalse( Condition_Evaluator::evaluate( 'pro', '==', 'basic' ) );
		$this->assertTrue( Condition_Evaluator::evaluate( 'pro', '!=', 'basic' ) );
	}

	public function test_numeric_comparison(): void {
		$this->assertTrue( Condition_Evaluator::evaluate( '5', '>', '3' ) );
		$this->assertTrue( Condition_Evaluator::evaluate( '5', '>=', '5' ) );
		$this->assertFalse( Condition_Evaluator::evaluate( '2', '>', '3' ) );
	}

	public function test_numeric_contains_and_not_contains(): void {
		$this->assertTrue( Condition_Evaluator::evaluate( 12345, 'contains', '234' ) );
		$this->assertTrue( Condition_Evaluator::evaluate( '12345', 'contains', '234' ) );
		$this->assertFalse( Condition_Evaluator::evaluate( 12345, 'contains', '99' ) );
		$this->assertTrue( Condition_Evaluator::evaluate( 12345, 'not_contains', '99' ) );
		$this->assertFalse( Condition_Evaluator::evaluate( 12345, 'not_contains', '234' ) );
		$this->assertTrue( Condition_Evaluator::evaluate( '12.50', 'contains', '.5' ) );
		$this->assertTrue( Condition_Evaluator::evaluate( '0042', 'contains', '42' ) );
	}

	public function test_array_contains(): void {
		$this->assertTrue( Condition_Evaluator::evaluate( array( 'a', 'b' ), 'contains', 'b' ) );
		$this->assertFalse( Condition_Evaluator::evaluate( array( 'a', 'b' ), 'contains', 'c' ) );
		$this->assertTrue( Condition_Evaluator::evaluate( array( 'a' ), 'not_contains', 'z' ) );
	}

	public function test_unknown_operator_is_false(): void {
		$this->assertFalse( Condition_Evaluator::evaluate( 'a', 'like', 'a' ) );
	}
}
