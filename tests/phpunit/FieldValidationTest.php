<?php
/**
 * WordPress database-backed field validation integration tests.
 *
 * Pure compiler/evaluator and compiled-validation.json parity tests live in
 * qa/phpunittests/Unit/features/validation/FieldValidationUnitTest.php.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Validation\Field_Validation;
use PressWOW\Forms\Services\Validation\Validation_Rule_Compiler;
use PressWOW\Forms\Services\Validation\Validation_Rule_Registry;
use PressWOW\Forms\Services\Validation\Validation_Rule_Schema;
use PressWOW\Forms\Services\Validation\Validation_Value;

final class FieldValidationTest extends Integration_Test_Case {

	public function test_server_only_availability_uses_wordpress_database_state(): void {
		$registry = new Validation_Rule_Registry();
		$registry->freeze();
		$compiler   = new Validation_Rule_Compiler( $registry, new Validation_Rule_Schema( $registry ) );
		$validation = new Field_Validation();

		$login = 'taken-user-' . wp_generate_password( 8, false );
		$email = $login . '@example.com';
		self::factory()->user->create(
			array(
				'user_login' => $login,
				'user_email' => $email,
			)
		);

		$username    = array(
			'type'            => 'textfield',
			'inputType'       => 'text',
			'key'             => 'username',
			'label'           => 'Username',
			'position'        => 0,
			'page'            => 0,
			'validationRules' => array(
				array(
					'id'          => '00000000-0000-4000-8000-000000000001',
					'type'        => 'wordpress_username_available',
					'parameters'  => array(),
					'messageMode' => 'custom',
					'message'     => 'Username taken',
				),
			),
		);
		$email_field = array(
			'type'            => 'textfield',
			'inputType'       => 'email',
			'key'             => 'email',
			'label'           => 'Email',
			'position'        => 0,
			'page'            => 0,
			'validationRules' => array(
				array(
					'id'          => '00000000-0000-4000-8000-000000000002',
					'type'        => 'wordpress_email_available',
					'parameters'  => array(),
					'messageMode' => 'custom',
					'message'     => 'Email taken',
				),
			),
		);

		$username_records = $compiler->compile( $username, array( $username ) );
		$email_records    = $compiler->compile( $email_field, array( $email_field ) );

		$this->assertSame( array( 'Username taken' ), $validation->validate( $username_records, new Validation_Value( $login, $login, true, 'text' ) ) );
		$this->assertSame( array(), $validation->validate( $username_records, new Validation_Value( $login . '-free', $login . '-free', true, 'text' ) ) );
		$this->assertSame( array( 'Email taken' ), $validation->validate( $email_records, new Validation_Value( $email, $email, true, 'email' ) ) );
		$this->assertSame( array(), $validation->validate( $email_records, new Validation_Value( 'free-' . $email, 'free-' . $email, true, 'email' ) ) );
	}
}
