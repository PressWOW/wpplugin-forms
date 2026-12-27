<?php
/**
 * Unified validation compiler and evaluator tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Field_Key;
use PressWOW\Forms\Services\Validation\Field_Validation;
use PressWOW\Forms\Services\Validation\Validation_Rule_Compiler;
use PressWOW\Forms\Services\Validation\Validation_Rule_Registry;
use PressWOW\Forms\Services\Validation\Validation_Rule_Schema;
use PressWOW\Forms\Services\Validation\Validation_Value;

final class FieldValidationTest extends WP_UnitTestCase {

	private Validation_Rule_Compiler $compiler;
	private Field_Validation $validation;

	public function set_up(): void {
		parent::set_up();
		$registry = new Validation_Rule_Registry();
		$registry->freeze();
		$this->compiler   = new Validation_Rule_Compiler( $registry, new Validation_Rule_Schema( $registry ) );
		$this->validation = new Field_Validation();
	}

	/** @dataProvider value_provider */
	public function test_validation_value_uses_type_aware_raw_evidence( mixed $raw, mixed $normalized, bool $parse_valid, string $type, bool $expected_empty ): void {
		$value = new Validation_Value( $raw, $normalized, $parse_valid, $type );

		$this->assertSame( $expected_empty, $value->empty );
		$this->assertSame( $normalized, $value->normalized );
	}

	public function value_provider(): iterable {
		yield 'empty string' => array( '', '', true, 'text', true );
		yield 'ordinary spaces' => array( '   ', '', true, 'text', true );
		yield 'password spaces' => array( '   ', '   ', true, 'password', false );
		yield 'integer zero' => array( 0, '0', true, 'number', false );
		yield 'string zero' => array( '0', '0', true, 'text', false );
		yield 'empty list' => array( array(), array(), true, 'multiple-checkboxes', true );
		yield 'empty list members' => array( array( '', null, false ), array(), true, 'multiple-checkboxes', true );
		yield 'zero list member' => array( array( '0' ), array( '0' ), true, 'multiple-checkboxes', false );
		yield 'markup only' => array( '<b></b>', '', true, 'text', true );
		yield 'percent octets only' => array( '%41%42', '', true, 'text', true );
		yield 'textarea newline' => array( "\n", '', true, 'textarea', true );
	}

	public function test_validation_value_plain_text_sanitization_matches_wordpress_without_message_cap(): void {
		$long = str_repeat( 'a', 600 );
		$this->assertSame( $long, ( new Validation_Value( $long, $long, true, 'text' ) )->raw );
		$this->assertSame( "one\ntwo", ( new Validation_Value( "<b>one</b>\ntwo%41", '', true, 'textarea' ) )->raw );
		$this->assertSame( '&lt;broken', ( new Validation_Value( '<broken', '', true, 'text' ) )->raw );
		$this->assertSame( '   ', ( new Validation_Value( '   ', '   ', true, 'password' ) )->raw );
	}

	public function test_compiler_and_evaluator_preserve_order_and_duplicate_messages(): void {
		$field   = $this->field(
			'text',
			array(
				$this->rule( 'required', array(), 'Required' ),
				$this->rule( 'minimum_length', array( 'length' => 5 ), 'Same', '00000000-0000-4000-8000-000000000002' ),
				$this->rule( 'custom_formula', array( 'formula' => '=false' ), 'Same', '00000000-0000-4000-8000-000000000003' ),
			)
		);
		$records = $this->compiler->compile( $field, array( $field ) );

		$this->assertSame( array( 'id', 'type', 'predicate', 'message', 'dependencies' ), array_keys( $records[0] ) );
		$this->assertSame( array( 'Same', 'Same' ), $this->validation->validate( $records, new Validation_Value( 'abc', 'abc', true, 'text' ) ) );
	}

	public function test_wordpress_user_rules_are_singleton_and_compile_to_canonical_records(): void {
		$registry = new Validation_Rule_Registry();
		$registry->freeze();
		$definitions = $registry->editor_definitions();

		$this->assertTrue( $definitions['wordpress_username_format']['singleton'] );
		$this->assertSame( array( 'text', 'email' ), $definitions['wordpress_username_format']['supportedFields'] );
		$this->assertSame( array( 'text', 'email' ), $definitions['wordpress_username_available']['supportedFields'] );
		$this->assertSame( array( 'email' ), $definitions['wordpress_email_available']['supportedFields'] );

		$field   = $this->field(
			'text',
			array(
				$this->rule( 'wordpress_username_format', array(), 'Syntax' ),
				$this->rule( 'wordpress_username_format', array(), 'Duplicate', '00000000-0000-4000-8000-000000000002' ),
				$this->rule( 'wordpress_username_available', array(), 'Available', '00000000-0000-4000-8000-000000000003' ),
			)
		);
		$records = $this->compiler->compile( $field, array( $field ) );

		$this->assertCount( 2, $records );
		$this->assertSame( '=isWordPressUsername(%value%)', $records[0]['predicate'] );
		$this->assertArrayNotHasKey( 'serverOnly', $records[0] );
		$this->assertSame( '=isWordPressUsernameAvailable(%value%)', $records[1]['predicate'] );
		$this->assertTrue( $records[1]['serverOnly'] );
	}

	public function test_wordpress_username_syntax_matches_stable_core_rules(): void {
		$field   = $this->field( 'text', array( $this->rule( 'wordpress_username_format', array(), 'Syntax' ) ) );
		$records = $this->compiler->compile( $field, array( $field ) );

		foreach ( array( 'ada', 'Ada.Lovelace', 'ada@example.com', 'ada-lovelace_2', 'space name' ) as $valid ) {
			$this->assertSame( array(), $this->validation->validate( $records, new Validation_Value( $valid, $valid, true, 'text' ) ), $valid );
		}
		foreach ( array( ' two words', 'two  spaces', 'colon:name', 'éclair', "ada\n", str_repeat( 'a', 61 ) ) as $invalid ) {
			$this->assertSame( array( 'Syntax' ), $this->validation->validate( $records, new Validation_Value( $invalid, $invalid, true, 'text' ) ), $invalid );
		}
	}

	public function test_server_only_availability_uses_wordpress_database_state(): void {
		$login = 'taken-user-' . wp_generate_password( 8, false );
		$email = $login . '@example.com';
		self::factory()->user->create(
			array(
				'user_login' => $login,
				'user_email' => $email,
			)
		);

		$username         = $this->field( 'text', array( $this->rule( 'wordpress_username_available', array(), 'Username taken' ) ) );
		$email_field      = $this->field( 'email', array( $this->rule( 'wordpress_email_available', array(), 'Email taken' ) ) );
		$username_records = $this->compiler->compile( $username, array( $username ) );
		$email_records    = $this->compiler->compile( $email_field, array( $email_field ) );

		$this->assertSame( array( 'Username taken' ), $this->validation->validate( $username_records, new Validation_Value( $login, $login, true, 'text' ) ) );
		$this->assertSame( array(), $this->validation->validate( $username_records, new Validation_Value( $login . '-free', $login . '-free', true, 'text' ) ) );
		$this->assertSame( array( 'Email taken' ), $this->validation->validate( $email_records, new Validation_Value( $email, $email, true, 'email' ) ) );
		$this->assertSame( array(), $this->validation->validate( $email_records, new Validation_Value( 'free-' . $email, 'free-' . $email, true, 'email' ) ) );
	}

	public function test_server_only_capability_and_compiled_record_forgery_fail_closed(): void {
		foreach ( array( '=isWordPressUsernameAvailable(%value%)', '=isWordPressEmailAvailable(%value%)' ) as $formula ) {
			$field = $this->field( 'text', array( $this->rule( 'custom_formula', array( 'formula' => $formula ), 'Forged' ) ) );
			$this->assertSame( '=false', $this->compiler->compile( $field, array( $field ) )[0]['predicate'] );
		}

		$forged = array(
			'id'           => 'forged',
			'type'         => 'custom_formula',
			'predicate'    => '=true',
			'message'      => 'Forged',
			'dependencies' => array(),
			'serverOnly'   => true,
		);
		$this->assertSame( array( 'This validation rule is invalid.' ), $this->validation->validate( array( $forged ), new Validation_Value( 'value', 'value', true, 'text' ) ) );

		$forged['type'] = 'wordpress_username_available';
		$this->assertSame( array( 'This validation rule is invalid.' ), $this->validation->validate( array( $forged ), new Validation_Value( 'value', 'value', true, 'text' ) ) );

		unset( $forged['serverOnly'] );
		$this->assertSame( array( 'This validation rule is invalid.' ), $this->validation->validate( array( $forged ), new Validation_Value( 'value', 'value', true, 'text' ) ) );

		$forged['predicate']    = '=isWordPressUsernameAvailable(%value%)';
		$forged['dependencies'] = array( 'forged' );
		$forged['serverOnly']   = true;
		$this->assertSame( array( 'This validation rule is invalid.' ), $this->validation->validate( array( $forged ), new Validation_Value( 'value', 'value', true, 'text' ), array( 'forged' => 'value' ) ) );
	}

	public function test_evaluator_caps_ordered_messages_at_twenty(): void {
		$records = array();
		foreach ( range( 1, 25 ) as $index ) {
			$records[] = array(
				'id'           => sprintf( '00000000-0000-4000-8000-%012d', $index ),
				'type'         => 'custom_formula',
				'predicate'    => '=false',
				'message'      => 'Failure ' . $index,
				'dependencies' => array(),
			);
		}

		$messages = $this->validation->validate( $records, new Validation_Value( 'value', 'value', true, 'text' ) );
		$this->assertCount( 20, $messages );
		$this->assertSame( 'Failure 1', $messages[0] );
		$this->assertSame( 'Failure 20', $messages[19] );
	}

	public function test_empty_and_parse_invalid_gates_have_single_owners(): void {
		$field   = $this->field(
			'email',
			array(
				$this->rule( 'minimum_length', array( 'length' => 20 ), 'Length' ),
				$this->rule( 'required', array(), 'Required', '00000000-0000-4000-8000-000000000002' ),
				$this->rule( 'custom_formula', array( 'formula' => '=("unterminated)' ), 'Broken', '00000000-0000-4000-8000-000000000003' ),
			)
		);
		$records = $this->compiler->compile( $field, array( $field ) );

		$this->assertSame( array( 'Required' ), $this->validation->validate( $records, new Validation_Value( '', '', true, 'email' ) ) );
		$this->assertSame( array( 'Enter a valid email address.' ), $this->validation->validate( $records, new Validation_Value( 'bad', '', false, 'email' ) ) );
		$this->assertSame(
			array( 'This validation rule is invalid.' ),
			$this->validation->validate(
				array(
					array(
						'id'           => 'x',
						'type'         => 'minimum_length',
						'predicate'    => '=false',
						'message'      => 'x',
						'dependencies' => array(),
					),
				),
				new Validation_Value( 'bad', '', false, 'email' )
			)
		);
	}

	public function test_custom_references_are_canonical_and_preceding_only(): void {
		$descriptors              = array(
			$this->field( 'text', array(), 'country', 'Country', 0, 0 ),
			$this->field( 'text', array(), 'current', 'Current', 1, 0 ),
			$this->field( 'text', array(), 'later', 'Later', 2, 0 ),
		);
		$field                    = $descriptors[1];
		$field['validationRules'] = array(
			$this->rule( 'custom_formula', array( 'formula' => '=%Country% == "CH" && %value% == "yes"' ), 'Custom' ),
		);
		$record                   = $this->compiler->compile( $field, $descriptors )[0];

		$this->assertSame( array( 'country' ), $record['dependencies'] );
		$this->assertStringContainsString( '%pwdep_636f756e747279%', $record['predicate'] );
		$this->assertSame( array(), $this->validation->validate( array( $record ), new Validation_Value( 'yes', 'yes', true, 'text' ), array( 'country' => 'CH' ) ) );

		foreach ( array( '=%current% == "x"', '=%later% == "x"', '=%Missing% == "x"' ) as $formula ) {
			$field['validationRules'][0]['parameters']['formula'] = $formula;
			$this->assertSame( '=false', $this->compiler->compile( $field, $descriptors )[0]['predicate'] );
		}
	}

	public function test_custom_rewrite_ignores_quoted_percent_text_and_aliases_utf8_dependencies(): void {
		$descriptors = array(
			$this->field( 'text', array(), 'country', 'Country', 0, 0 ),
			$this->field( 'text', array(), '%c3%a9t%c3%a9', 'Été', 1, 0 ),
			$this->field( 'text', array(), 'current', 'Current', 2, 0 ),
		);
		$field = $descriptors[2];
		$field['validationRules'] = array(
			$this->rule( 'custom_formula', array( 'formula' => '=%Country% == "CH" && "%Country%" == "%country%" && \'%Country%\' == \'%country%\' && %Été% == "oui" && "escaped \\"%Été%\\"" == "escaped \\"%Été%\\""' ), 'Custom' ),
		);
		$record = $this->compiler->compile( $field, $descriptors )[0];

		$this->assertSame( array( 'country', '%c3%a9t%c3%a9' ), $record['dependencies'] );
		$this->assertStringContainsString( '%pwdep_636f756e747279%', $record['predicate'] );
		$this->assertStringContainsString( '%pwdep_25633325613974256333256139%', $record['predicate'] );
		$this->assertStringContainsString( '"%Country%" == "%country%"', $record['predicate'] );
		$this->assertStringContainsString( "'%Country%' == '%country%'", $record['predicate'] );
		$this->assertSame( array( 'Custom' ), $this->validation->validate( array( $record ), new Validation_Value( 'x', 'x', true, 'text' ), array( 'country' => 'CH', '%c3%a9t%c3%a9' => 'oui' ) ) );
	}

	public function test_custom_formula_resolves_explicit_dependency_aliases_without_reserved_ambiguity(): void {
		$keys        = array( 'value', 'empty', 'parsevalid', 'country' );
		$descriptors = array();
		foreach ( $keys as $position => $key ) {
			$descriptors[] = $this->field( 'text', array(), $key, ucfirst( $key ), $position, 0 );
		}
		$descriptors[]             = $this->field( 'text', array(), 'current', 'Current', 4, 0 );
		$field                     = $descriptors[4];
		$tokens                    = array( '%pwdep_76616c7565%', '%pwdep_656d707479%', '%pwdep_706172736576616c6964%', '%country%' );
		$field['validationRules'] = array(
			$this->rule( 'custom_formula', array( 'formula' => '=' . implode( ' == "same" && ', $tokens ) . ' == "same" && %value% == "current" && %empty% == false && %parseValid% == true' ), 'Aliases' ),
		);
		$record = $this->compiler->compile( $field, $descriptors )[0];

		$this->assertSame( $keys, $record['dependencies'] );
		$this->assertSame( array(), $this->validation->validate( array( $record ), new Validation_Value( 'current', 'current', true, 'text' ), array_fill_keys( $keys, 'same' ) ) );
		$this->assertSame( '=false', $this->compile_custom( '=%pwdep_zz% == "x"', $field, $descriptors )['predicate'] );
		$this->assertSame( '=false', $this->compile_custom( '=%pwdep_756e6b6e6f776e% == "x"', $field, $descriptors )['predicate'] );
		$this->assertSame( '=false', $this->compile_custom( '=%pwdep_636f756e747279% == "x"', $field, $descriptors )['predicate'] );

		$ambiguous = $descriptors;
		array_splice( $ambiguous, 1, 0, array( $this->field( 'text', array(), 'value', 'Duplicate', 1, 0 ) ) );
		$ambiguous_field             = $ambiguous[5];
		$ambiguous_field['position'] = 5;
		$this->assertSame( '=false', $this->compile_custom( '=%pwdep_76616c7565% == "x"', $ambiguous_field, $ambiguous )['predicate'] );
	}

	public function test_custom_formula_resolves_canonical_reserved_keys_assigned_from_labels(): void {
		$keys = Field_Key::assign(
			array(
				array( 'label' => 'Value' ),
				array( 'label' => 'Empty' ),
				array( 'label' => 'ParseValid' ),
				array( 'label' => 'Current' ),
			)
		);
		$this->assertSame( array( 'value', 'empty', 'parsevalid', 'current' ), $keys );

		$descriptors = array();
		foreach ( $keys as $position => $key ) {
			$descriptors[] = $this->field( 'text', array(), $key, ucfirst( $key ), $position, 0 );
		}
		$field  = $descriptors[3];
		$record = $this->compile_custom(
			'=%pwdep_76616c7565% == "same" && %pwdep_656d707479% == "same" && %pwdep_706172736576616c6964% == "same" && %parseValid% == true',
			$field,
			$descriptors
		);

		$this->assertSame( array( 'value', 'empty', 'parsevalid' ), $record['dependencies'] );
		$this->assertStringContainsString( '%pwdep_706172736576616c6964%', $record['predicate'] );
		$this->assertStringContainsString( '%parseValid%', $record['predicate'] );
		$this->assertSame(
			array(),
			$this->validation->validate(
				array( $record ),
				new Validation_Value( 'current', 'current', true, 'text' ),
				array_fill_keys( array( 'value', 'empty', 'parsevalid' ), 'same' )
			)
		);
	}

	public function test_custom_formula_rejects_noncanonical_reserved_alias_bytes(): void {
		$descriptors = array(
			$this->field( 'text', array(), 'value', 'Value', 0, 0 ),
			$this->field( 'text', array(), 'empty', 'Empty', 1, 0 ),
			$this->field( 'text', array(), 'parsevalid', 'ParseValid', 2, 0 ),
			$this->field( 'text', array(), 'current', 'Current', 3, 0 ),
		);

		foreach ( array( 'Value', 'EMPTY', 'parseValid', ' value', 'value ', "parsevalid\t" ) as $decoded ) {
			$this->assertSame(
				'=false',
				$this->compile_custom( '=%pwdep_' . bin2hex( $decoded ) . '% == "same"', $descriptors[3], $descriptors )['predicate'],
				$decoded
			);
		}
	}

	public function test_custom_formula_prefers_ordinary_prefix_shaped_keys_and_labels(): void {
		$descriptors = array(
			$this->field( 'text', array(), 'pwdep_61', 'Prefix key', 0, 0 ),
			$this->field( 'text', array(), 'a', 'A', 1, 0 ),
			$this->field( 'text', array(), 'label-key', 'pwdep_62', 2, 0 ),
			$this->field( 'text', array(), 'current', 'Current', 3, 0 ),
		);
		$field = $descriptors[3];
		$record = $this->compile_custom(
			'=%pwdep_61% == "prefix" && %a% == "a" && %pwdep_62% == "label"',
			$field,
			$descriptors
		);

		$this->assertSame( array( 'pwdep_61', 'a', 'label-key' ), $record['dependencies'] );
		$this->assertStringContainsString( '%pwdep_70776465705f3631%', $record['predicate'] );
		$this->assertStringContainsString( '%pwdep_61%', $record['predicate'] );
		$this->assertStringContainsString( '%pwdep_6c6162656c2d6b6579%', $record['predicate'] );
		$this->assertSame(
			array(),
			$this->validation->validate(
				array( $record ),
				new Validation_Value( 'current', 'current', true, 'text' ),
				array(
					'pwdep_61' => 'prefix',
					'a'        => 'a',
					'label-key' => 'label',
				)
			)
		);
	}

	public function test_custom_formula_fails_closed_when_an_ordinary_key_collides_with_a_reserved_alias(): void {
		$descriptors = array(
			$this->field( 'text', array(), 'pwdep_76616c7565', 'Alias-shaped', 0, 0 ),
			$this->field( 'text', array(), 'value', 'Reserved value field', 1, 0 ),
			$this->field( 'text', array(), 'current', 'Current', 2, 0 ),
		);

		$this->assertSame(
			'=false',
			$this->compile_custom( '=%pwdep_76616c7565% == "x"', $descriptors[2], $descriptors )['predicate']
		);
	}

	public function test_dependency_aliases_support_reserved_and_non_latin_stable_keys(): void {
		foreach ( array( 'value', 'empty', 'parseValid', 'été', '日本', '%c3%a9t%c3%a9', '%e6%97%a5%e6%9c%ac' ) as $key ) {
			$record = array(
				'id' => 'x', 'type' => 'equals_field',
				'predicate' => '=equals(%value%, %pwdep_' . bin2hex( $key ) . '%, false)',
				'message' => 'Mismatch', 'dependencies' => array( $key ),
			);
			$this->assertSame( array(), $this->validation->validate( array( $record ), new Validation_Value( 'same', 'same', true, 'text' ), array( $key => 'same' ) ), $key );
		}
	}

	public function test_equals_allows_same_page_in_any_order_and_previous_pages_only(): void {
		$descriptors = array(
			$this->field( 'text', array(), 'previous', 'Previous', 0, 0 ),
			$this->field( 'text', array(), 'current', 'Current', 1, 1 ),
			$this->field( 'text', array(), 'same-later', 'Same later', 2, 1 ),
			$this->field( 'text', array(), 'later-page', 'Later page', 3, 2 ),
		);
		foreach ( array( 'previous', 'same-later' ) as $target ) {
			$field                    = $descriptors[1];
			$field['validationRules'] = array(
				$this->rule(
					'equals_field',
					array(
						'fieldKey'        => $target,
						'caseInsensitive' => true,
					),
					'Equals'
				),
			);
			$record                   = $this->compiler->compile( $field, $descriptors )[0];
			$this->assertSame( array( $target ), $record['dependencies'] );
			$this->assertSame( array(), $this->validation->validate( array( $record ), new Validation_Value( 'YES', 'YES', true, 'text' ), array( $target => 'yes' ) ) );
		}

		foreach ( array( 'current', 'later-page', 'deleted' ) as $target ) {
			$field['validationRules'] = array( $this->rule( 'equals_field', array( 'fieldKey' => $target ), 'Equals' ) );
			$this->assertSame( '=false', $this->compiler->compile( $field, $descriptors )[0]['predicate'] );
		}
	}

	public function test_equals_preserves_canonical_percent_encoded_target_keys(): void {
		$target = '%e6%97%a5%e6%9c%ac';
		$descriptors = array(
			$this->field( 'text', array(), $target, '日本', 0, 0 ),
			$this->field( 'text', array(), 'current', 'Current', 1, 0 ),
		);
		$field = $descriptors[1];
		$field['validationRules'] = array( $this->rule( 'equals_field', array( 'fieldKey' => strtoupper( $target ) ), 'Equals' ) );
		$record = $this->compiler->compile( $field, $descriptors )[0];

		$this->assertSame( array( $target ), $record['dependencies'] );
		$this->assertStringContainsString( '%pwdep_' . bin2hex( $target ) . '%', $record['predicate'] );
	}

	public function test_dependency_mismatch_and_malformed_records_fail_closed_without_values(): void {
		$record = array(
			'id'           => 'x',
			'type'         => 'custom_formula',
			'predicate'    => '=%other% == "secret"',
			'message'      => 'Authored',
			'dependencies' => array(),
		);
		$this->assertSame( array( 'This validation rule is invalid.' ), $this->validation->validate( array( $record ), new Validation_Value( 'secret', 'secret', true, 'text' ), array( 'other' => 'secret' ) ) );
		$this->assertSame( array( 'This validation rule is invalid.' ), $this->validation->validate( array( array( 'type' => 'required' ) ), new Validation_Value( '', '', true, 'text' ) ) );
		$this->assertSame( array( 'This validation rule is invalid.' ), $this->validation->validate( array( array( 'id' => 'x' ) ), new Validation_Value( '', '', true, 'text' ) ) );
		$this->assertSame( array( 'This validation rule is invalid.' ), $this->validation->validate( array( array( 'id' => 'x', 'type' => array() ) ), new Validation_Value( '', '', true, 'text' ) ) );
		$this->assertSame( array( 'This validation rule is invalid.' ), $this->validation->validate( array( array( 'id' => 'x', 'type' => 'minimum_length' ) ), new Validation_Value( '', '', true, 'text' ) ) );
	}

	public function test_date_and_time_pairs_are_inclusive_and_pair_aware(): void {
		$date         = $this->field(
			'date',
			array(
				$this->rule(
					'minimum_date',
					array(
						'mode'  => 'fixed',
						'value' => '2024-02-29',
					),
					'Min'
				),
				$this->rule(
					'maximum_date',
					array(
						'mode'  => 'fixed',
						'value' => '2024-03-01',
					),
					'Max',
					'00000000-0000-4000-8000-000000000002'
				),
			)
		);
		$date_records = $this->compiler->compile( $date, array( $date ) );
		$this->assertSame( array(), $this->validation->validate( $date_records, new Validation_Value( '2024-02-29', '2024-02-29', true, 'date' ) ) );
		$this->assertSame( array( 'Min' ), $this->validation->validate( $date_records, new Validation_Value( '2024-02-28', '2024-02-28', true, 'date' ) ) );
		$this->assertSame( array( 'Max' ), $this->validation->validate( $date_records, new Validation_Value( '2024-03-02', '2024-03-02', true, 'date' ) ) );

		$normal_time = $this->field(
			'time',
			array(
				$this->rule( 'minimum_time', array( 'mode' => 'fixed', 'value' => '09:00' ), 'Min' ),
				$this->rule( 'maximum_time', array( 'mode' => 'fixed', 'value' => '17:00' ), 'Max', '00000000-0000-4000-8000-000000000002' ),
			)
		);
		$normal_records = $this->compiler->compile( $normal_time, array( $normal_time ) );
		$this->assertSame( array( 'Min' ), $this->validation->validate( $normal_records, new Validation_Value( '08:59', '08:59', true, 'time' ) ) );
		$this->assertSame( array( 'Max' ), $this->validation->validate( $normal_records, new Validation_Value( '17:01', '17:01', true, 'time' ) ) );

		$time         = $this->field(
			'time',
			array(
				$this->rule(
					'minimum_time',
					array(
						'mode'  => 'fixed',
						'value' => '22:00',
					),
					'Min'
				),
				$this->rule(
					'maximum_time',
					array(
						'mode'  => 'fixed',
						'value' => '02:00',
					),
					'Max',
					'00000000-0000-4000-8000-000000000002'
				),
			)
		);
		$time_records = $this->compiler->compile( $time, array( $time ) );
		$this->assertSame( array(), $this->validation->validate( $time_records, new Validation_Value( '23:30', '23:30', true, 'time' ) ) );
		$this->assertSame( array( 'Min', 'Max' ), $this->validation->validate( $time_records, new Validation_Value( '12:00', '12:00', true, 'time' ) ) );

		$time['validationRules'][0]['parameters'] = array(
			'mode'    => 'formula',
			'formula' => '=1 + 2',
		);
		$time_records                             = $this->compiler->compile( $time, array( $time ) );
		$this->assertSame( array( 'Min' ), $this->validation->validate( $time_records, new Validation_Value( '01:00', '01:00', true, 'time' ) ) );

		$time['validationRules'][0]['parameters'] = array(
			'mode'  => 'fixed',
			'value' => '22:00',
		);
		$time['validationRules'][1]['parameters'] = array(
			'mode'    => 'formula',
			'formula' => '=1 + 2',
		);
		$time_records                             = $this->compiler->compile( $time, array( $time ) );
		$this->assertSame( array( 'Max' ), $this->validation->validate( $time_records, new Validation_Value( '23:00', '23:00', true, 'time' ) ) );
	}

	public function test_time_formula_pairs_keep_owner_dependency_order_and_isolate_invalid_runtime_bounds(): void {
		$descriptors = array(
			$this->field( 'text', array(), 'min-bound', 'Min bound', 0, 0 ),
			$this->field( 'text', array(), 'max-bound', 'Max bound', 1, 0 ),
			$this->field(
				'time',
				array(
					$this->rule( 'minimum_time', array( 'mode' => 'formula', 'formula' => '=%Min bound%' ), 'Min' ),
					$this->rule( 'maximum_time', array( 'mode' => 'formula', 'formula' => '=%Max bound%' ), 'Max', '00000000-0000-4000-8000-000000000002' ),
				),
				'current',
				'Current',
				2,
				0
			),
		);
		$records = $this->compiler->compile( $descriptors[2], $descriptors );

		$this->assertSame( array( 'min-bound', 'max-bound' ), $records[1]['dependencies'] );
		$this->assertSame( array( 'max-bound', 'min-bound' ), $records[2]['dependencies'] );
		$this->assertSame( array( 'Min' ), $this->validation->validate( $records, new Validation_Value( '12:00', '12:00', true, 'time' ), array( 'min-bound' => 'bad', 'max-bound' => '17:00' ) ) );
		$this->assertSame( array( 'Max' ), $this->validation->validate( $records, new Validation_Value( '12:00', '12:00', true, 'time' ), array( 'min-bound' => '09:00', 'max-bound' => 'bad' ) ) );
	}

	public function test_every_builtin_compiles_and_uses_canonical_values(): void {
		$cases = array(
			array( 'text', $this->rule( 'required', array(), 'Required' ), '', '', true, array( 'Required' ) ),
			array( 'text', $this->rule( 'minimum_length', array( 'length' => 4 ), 'Minimum' ), 'éx', 'éx', true, array( 'Minimum' ) ),
			array( 'text', $this->rule( 'maximum_length', array( 'length' => 1 ), 'Maximum' ), 'éx', 'éx', true, array( 'Maximum' ) ),
			array(
				'number',
				$this->rule( 'minimum_value', array( 'value' => '999999999999999' ), 'Minimum' ),
				'999999999999998',
				array(
					'type'  => 'numeric',
					'value' => '999999999999998',
				),
				true,
				array( 'Minimum' ),
			),
			array(
				'decimal',
				$this->rule( 'maximum_value', array( 'value' => '0.100000000000001' ), 'Maximum' ),
				'0.100000000000002',
				array(
					'type'  => 'numeric',
					'value' => '0.100000000000002',
				),
				true,
				array( 'Maximum' ),
			),
		);
		foreach ( $cases as [ $type, $rule, $raw, $normalized, $parse_valid, $expected ] ) {
			$field = $this->field( $type, array( $rule ) );
			$this->assertSame( $expected, $this->validation->validate( $this->compiler->compile( $field, array( $field ) ), new Validation_Value( $raw, $normalized, $parse_valid, $type ) ), $rule['type'] );
		}

		$formats = array(
			'email'    => 'person@example.com',
			'tel'      => '+41 44 555 12 34',
			'url'      => 'https://example.com/path',
			'number'   => '-42',
			'date'     => '2024-02-29',
			'time'     => '23:59',
			'decimal'  => '-12.50',
			'currency' => '12.50',
		);
		foreach ( $formats as $type => $canonical ) {
			$field = $this->field( $type );
			$this->assertSame( array(), $this->validation->validate( $this->compiler->compile( $field, array( $field ) ), new Validation_Value( $canonical, $canonical, true, $type ) ), $type );
		}
	}

	public function test_shared_compiled_validation_corpus(): void {
		$fixture = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/compiled-validation.json' ), true, 512, JSON_THROW_ON_ERROR );
		foreach ( $fixture['cases'] as $case ) {
			$value = $case['value'];
			$result = $this->validation->validate(
				$case['records'],
				new Validation_Value( $value['raw'], $value['normalized'], $value['parseValid'], $value['type'] ),
				$case['context']
			);
			$this->assertSame( $case['expected'], $result, $case['name'] );
		}
	}

	public function test_generic_failure_is_present_in_gettext_template(): void {
		$template = (string) file_get_contents( dirname( __DIR__, 2 ) . '/languages/presswow-forms.pot' );
		$this->assertStringContainsString( 'msgid "This validation rule is invalid."', $template );
	}

	public function test_non_boolean_custom_and_reversed_or_invalid_bounds_fail_closed(): void {
		$field = $this->field( 'text', array( $this->rule( 'custom_formula', array( 'formula' => '=%value%' ), 'Boolean only' ) ) );
		$this->assertSame( array( 'Boolean only' ), $this->validation->validate( $this->compiler->compile( $field, array( $field ) ), new Validation_Value( 'yes', 'yes', true, 'text' ) ) );

		$date = $this->field(
			'date',
			array(
				$this->rule(
					'minimum_date',
					array(
						'mode'  => 'fixed',
						'value' => '2025-01-02',
					),
					'Min'
				),
				$this->rule(
					'maximum_date',
					array(
						'mode'  => 'fixed',
						'value' => '2025-01-01',
					),
					'Max',
					'00000000-0000-4000-8000-000000000002'
				),
			)
		);
		$this->assertSame( array( 'Min', 'Max' ), $this->validation->validate( $this->compiler->compile( $date, array( $date ) ), new Validation_Value( '2025-01-01', '2025-01-01', true, 'date' ) ) );

		$date['validationRules'] = array(
			$this->rule(
				'minimum_date',
				array(
					'mode'    => 'formula',
					'formula' => '=today(',
				),
				'Min'
			),
		);
		$this->assertSame( array( 'This validation rule is invalid.' ), $this->validation->validate( $this->compiler->compile( $date, array( $date ) ), new Validation_Value( '2025-01-01', '2025-01-01', true, 'date' ) ) );
	}

	public function test_ambiguous_labels_and_unknown_extension_compilers_fail_closed(): void {
		$descriptors              = array(
			$this->field( 'text', array(), 'one', 'Duplicate', 0 ),
			$this->field( 'text', array(), 'two', 'Duplicate', 1 ),
			$this->field( 'text', array(), 'current', 'Current', 2 ),
		);
		$field                    = $descriptors[2];
		$field['validationRules'] = array( $this->rule( 'custom_formula', array( 'formula' => '=%Duplicate% == "x"' ), 'Custom' ) );
		$this->assertSame( '=false', $this->compiler->compile( $field, $descriptors )[0]['predicate'] );

		$extension = static function ( array $definitions ): array {
				$definition                    = $definitions['custom_formula'];
				$definition['type']            = 'extension_rule';
				$definition['compiler']        = 'extension_compiler';
				$definitions['extension_rule'] = $definition;
				return $definitions;
		};
		add_filter( 'pwforms_validation_rule_definitions', $extension );
		$registry = new Validation_Rule_Registry();
		$registry->freeze();
		$compiler = new Validation_Rule_Compiler( $registry, new Validation_Rule_Schema( $registry ) );
		$field    = $this->field( 'text', array( $this->rule( 'extension_rule', array( 'formula' => '=true' ), 'Extension' ) ) );
		$this->assertSame( '=false', $compiler->compile( $field, array( $field ) )[0]['predicate'] );
		remove_filter( 'pwforms_validation_rule_definitions', $extension );
	}

	/** @return array<string, mixed> */
	private function field( string $input_type, array $rules = array(), string $key = 'field', string $label = 'Field', int $position = 0, int $page = 0 ): array {
		return array(
			'type'            => 'textfield',
			'inputType'       => $input_type,
			'key'             => $key,
			'label'           => $label,
			'position'        => $position,
			'page'            => $page,
			'validationRules' => $rules,
		);
	}

	/** @return array<string, mixed> */
	private function rule( string $type, array $parameters, string $message, string $id = '00000000-0000-4000-8000-000000000001' ): array {
		return array(
			'id'          => $id,
			'type'        => $type,
			'parameters'  => $parameters,
			'messageMode' => 'custom',
			'message'     => $message,
		);
	}

	/** @return array<string, mixed> */
	private function compile_custom( string $formula, array $field, array $descriptors ): array {
		$field['validationRules'] = array( $this->rule( 'custom_formula', array( 'formula' => $formula ), 'Custom' ) );
		return $this->compiler->compile( $field, $descriptors )[0];
	}
}
