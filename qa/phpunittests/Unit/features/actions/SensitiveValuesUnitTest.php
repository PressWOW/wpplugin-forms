<?php
/**
 * Sensitive value scoping unit tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Sensitive_Values;

final class SensitiveValuesUnitTest extends TestCase {

	public function test_omitted_duplicate_password_label_remains_ambiguous(): void {
		$schema = array(
			'first'  => array(
				'type'      => 'textfield',
				'inputType' => 'password',
				'label'     => 'Password',
			),
			'second' => array(
				'type'      => 'textfield',
				'inputType' => 'password',
				'label'     => 'Password',
			),
		);
		$values = Sensitive_Values::from_request(
			array( 'first' => 'requester-chosen-secret' ),
			$schema,
			array( 'first', 'second' )
		);

		$this->assertInstanceOf( Sensitive_Values::class, $values );
		$this->assertNull( $values->transient_bag()->scope( array( 'Password' ) )->get( 'first' ) );
		$this->assertSame( 'requester-chosen-secret', $values->transient_bag()->scope( array( 'first' ) )->get( 'first' ) );
	}

	public function test_rescope_rebuilds_complete_authoritative_label_catalog(): void {
		$schema = array(
			'first'  => array(
				'type'      => 'textfield',
				'inputType' => 'password',
				'label'     => 'Password',
			),
			'second' => array(
				'type'      => 'textfield',
				'inputType' => 'password',
				'label'     => 'Password',
			),
		);
		$values = Sensitive_Values::from_request(
			array( 'first' => 'requester-chosen-secret' ),
			$schema,
			array( 'first' )
		);
		$this->assertInstanceOf( Sensitive_Values::class, $values );

		$rescoped = $values->rescope( $schema, array( 'first', 'second' ) );
		$this->assertNull( $rescoped->transient_bag()->scope( array( 'Password' ) )->get( 'first' ) );
		$this->assertSame( 'requester-chosen-secret', $rescoped->transient_bag()->scope( array( 'first' ) )->get( 'first' ) );
	}
}
