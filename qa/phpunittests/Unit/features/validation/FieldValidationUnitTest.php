<?php
/**
 * Unified validation compiler, evaluator, and compiled-validation fixture unit tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local test fixture.

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Field_Key;
use PressWOW\Forms\Services\Validation\Field_Validation;
use PressWOW\Forms\Services\Validation\Validation_Rule_Compiler;
use PressWOW\Forms\Services\Validation\Validation_Rule_Registry;
use PressWOW\Forms\Services\Validation\Validation_Rule_Schema;
use PressWOW\Forms\Services\Validation\Validation_Value;

final class FieldValidationUnitTest extends TestCase {

	private Validation_Rule_Compiler $compiler;
	private Field_Validation $validation;

	protected function setUp(): void {
		parent::setUp();
		$registry = new Validation_Rule_Registry();
		$registry->freeze();
		$this->compiler   = new Validation_Rule_Compiler( $registry, new Validation_Rule_Schema( $registry ) );
		$this->validation = new Field_Validation();
	}

	protected function tearDown(): void {
		remove_all_filters( 'pwforms_validation_rule_definitions' );
		parent::tearDown();
	}

	/**
	 * @dataProvider compiled_validation_fixture_provider
	 *
	 * @param array<string, mixed> $case Shared fixture case.
	 */
	public function test_shared_compiled_validation_corpus( array $case ): void {
		$value  = $case['value'];
		$result = $this->validation->validate(
			$case['records'],
			new Validation_Value( $value['raw'], $value['normalized'], $value['parseValid'], $value['type'] ),
			$case['context']
		);

		$this->assertSame( $case['expected'], $result, $case['name'] );
	}

	/** @dataProvider value_provider */
	public function test_validation_value_uses_type_aware_raw_evidence( mixed $raw, mixed $normalized, bool $parse_valid, string $type, bool $expected_empty ): void {
		$value = new Validation_Value( $raw, $normalized, $parse_valid, $type );

		$this->assertSame( $expected_empty, $value->empty );
		$this->assertSame( $normalized, $value->normalized );
	}

	/** @return iterable<string, array{mixed, mixed, bool, string, bool}> */
	public static function value_provider(): iterable {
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

	public function test_validation_value_plain_text_sanitization_has_no_message_cap(): void {
		$long = str_repeat( 'a', 600 );
		$this->assertSame( $long, ( new Validation_Value( $long, $long, true, 'text' ) )->raw );
		$this->assertSame( "one\ntwo", ( new Validation_Value( "<b>one</b>\ntwo%41", '', true, 'textarea' ) )->raw );
		$this->assertSame( '&lt;broken', ( new Validation_Value( '<broken', '', true, 'text' ) )->raw );
		$this->assertSame( '   ', ( new Validation_Value( '   ', '   ', true, 'password' ) )->raw );
	}

	public function test_compiler_order_duplicates_cap_and_single_owner_gates(): void {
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

		// 20-message cap.
		$many = array();
		foreach ( range( 1, 25 ) as $i ) {
			$many[] = array(
				'id'           => sprintf( '00000000-0000-4000-8000-%012d', $i ),
				'type'         => 'custom_formula',
				'predicate'    => '=false',
				'message'      => 'Failure ' . $i,
				'dependencies' => array(),
			);
		}
		$capped = $this->validation->validate( $many, new Validation_Value( 'v', 'v', true, 'text' ) );
		$this->assertCount( 20, $capped );
		$this->assertSame( 'Failure 1', $capped[0] );
		$this->assertSame( 'Failure 20', $capped[19] );

		// Empty and parse-invalid gates have single owners.
		$email_field = $this->field(
			'email',
			array(
				$this->rule( 'minimum_length', array( 'length' => 20 ), 'Length' ),
				$this->rule( 'required', array(), 'Required', '00000000-0000-4000-8000-000000000002' ),
				$this->rule( 'custom_formula', array( 'formula' => '=("unterminated)' ), 'Broken', '00000000-0000-4000-8000-000000000003' ),
			)
		);
		$email_records = $this->compiler->compile( $email_field, array( $email_field ) );
		$this->assertSame( array( 'Required' ), $this->validation->validate( $email_records, new Validation_Value( '', '', true, 'email' ) ) );
		$this->assertSame( array( 'Enter a valid email address.' ), $this->validation->validate( $email_records, new Validation_Value( 'bad', '', false, 'email' ) ) );
		$this->assertSame(
			array( 'This validation rule is invalid.' ),
			$this->validation->validate(
				array( array( 'id' => 'x', 'type' => 'minimum_length', 'predicate' => '=false', 'message' => 'x', 'dependencies' => array() ) ),
				new Validation_Value( 'bad', '', false, 'email' )
			)
		);
	}

	public function test_wordpress_user_rule_compilation_syntax_and_server_only_forgery_guards(): void {
		$field = $this->field(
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

		foreach ( array( 'ada', 'Ada.Lovelace', 'ada@example.com', 'ada-lovelace_2', 'space name' ) as $valid ) {
			$this->assertSame( array(), $this->validation->validate( array( $records[0] ), new Validation_Value( $valid, $valid, true, 'text' ) ), $valid );
		}
		foreach ( array( ' two words', 'two  spaces', 'colon:name', 'éclair', "ada\n", str_repeat( 'a', 61 ) ) as $invalid ) {
			$this->assertSame( array( 'Syntax' ), $this->validation->validate( array( $records[0] ), new Validation_Value( $invalid, $invalid, true, 'text' ) ), $invalid );
		}

		// Custom formulas cannot invoke server-only DB availability predicates; forged serverOnly records fail closed.
		foreach ( array( '=isWordPressUsernameAvailable(%value%)', '=isWordPressEmailAvailable(%value%)' ) as $formula ) {
			$custom = $this->field( 'text', array( $this->rule( 'custom_formula', array( 'formula' => $formula ), 'Forged' ) ) );
			$this->assertSame( '=false', $this->compiler->compile( $custom, array( $custom ) )[0]['predicate'] );
		}

		$forgeries = array(
			array( 'id' => 'f', 'type' => 'custom_formula', 'predicate' => '=true', 'message' => 'F', 'dependencies' => array(), 'serverOnly' => true ),
			array( 'id' => 'f', 'type' => 'wordpress_username_available', 'predicate' => '=true', 'message' => 'F', 'dependencies' => array(), 'serverOnly' => true ),
			array( 'id' => 'f', 'type' => 'wordpress_username_available', 'predicate' => '=isWordPressUsernameAvailable(%value%)', 'message' => 'F', 'dependencies' => array() ),
			array( 'id' => 'f', 'type' => 'wordpress_username_available', 'predicate' => '=isWordPressUsernameAvailable(%value%)', 'message' => 'F', 'dependencies' => array( 'f' ), 'serverOnly' => true ),
		);
		foreach ( $forgeries as $forged ) {
			$this->assertSame( array( 'This validation rule is invalid.' ), $this->validation->validate( array( $forged ), new Validation_Value( 'v', 'v', true, 'text' ), array( 'f' => 'v' ) ) );
		}
	}

	public function test_custom_formula_scoping_quoting_utf8_and_reserved_dependency_aliases(): void {
		$descriptors = array(
			$this->field( 'text', array(), 'country', 'Country', 0, 0 ),
			$this->field( 'text', array(), '%c3%a9t%c3%a9', 'Été', 1, 0 ),
			$this->field( 'text', array(), 'current', 'Current', 2, 0 ),
			$this->field( 'text', array(), 'later', 'Later', 3, 0 ),
		);
		$field  = $descriptors[2];
		$record = $this->compile_custom(
			'=%Country% == "CH" && "%Country%" == "%country%" && \'%Country%\' == \'%country%\' && %Été% == "oui" && "escaped \\"%Été%\\"" == "escaped \\"%Été%\\""',
			$field,
			$descriptors
		);

		$this->assertSame( array( 'country', '%c3%a9t%c3%a9' ), $record['dependencies'] );
		$this->assertStringContainsString( '%pwdep_636f756e747279%', $record['predicate'] );
		$this->assertStringContainsString( '%pwdep_25633325613974256333256139%', $record['predicate'] );
		$this->assertStringContainsString( '"%Country%" == "%country%"', $record['predicate'] );
		$this->assertSame( array( 'Custom' ), $this->validation->validate( array( $record ), new Validation_Value( 'x', 'x', true, 'text' ), array( 'country' => 'CH', '%c3%a9t%c3%a9' => 'oui' ) ) );

		// Self, forward, and missing references fail closed.
		foreach ( array( '=%current% == "x"', '=%later% == "x"', '=%Missing% == "x"' ) as $bad_formula ) {
			$this->assertSame( '=false', $this->compile_custom( $bad_formula, $field, $descriptors )['predicate'] );
		}

		// Reserved-key aliases from Field_Key::assign() work; non-canonical/unknown/ordinary-prefixed/ambiguous aliases fail closed.
		$reserved_keys = Field_Key::assign(
			array( array( 'label' => 'Value' ), array( 'label' => 'Empty' ), array( 'label' => 'ParseValid' ), array( 'label' => 'Country' ), array( 'label' => 'Current' ) )
		);
		$this->assertSame( array( 'value', 'empty', 'parsevalid', 'country', 'current' ), $reserved_keys );
		$res_desc = array();
		foreach ( $reserved_keys as $pos => $key ) {
			$res_desc[] = $this->field( 'text', array(), $key, ucfirst( $key ), $pos, 0 );
		}
		$alias_record = $this->compile_custom(
			'=%pwdep_76616c7565% == "same" && %pwdep_656d707479% == "same" && %pwdep_706172736576616c6964% == "same" && %country% == "same" && %value% == "current" && %empty% == false && %parseValid% == true',
			$res_desc[4],
			$res_desc
		);
		$this->assertSame( array( 'value', 'empty', 'parsevalid', 'country' ), $alias_record['dependencies'] );
		$this->assertSame( array(), $this->validation->validate( array( $alias_record ), new Validation_Value( 'current', 'current', true, 'text' ), array_fill_keys( array( 'value', 'empty', 'parsevalid', 'country' ), 'same' ) ) );

		foreach ( array( '=%pwdep_zz% == "x"', '=%pwdep_756e6b6e6f776e% == "x"', '=%pwdep_636f756e747279% == "x"' ) as $bad_alias ) {
			$this->assertSame( '=false', $this->compile_custom( $bad_alias, $res_desc[4], $res_desc )['predicate'] );
		}
		foreach ( array( 'Value', 'EMPTY', 'parseValid', ' value', 'value ', "parsevalid\t" ) as $decoded ) {
			$this->assertSame( '=false', $this->compile_custom( '=%pwdep_' . bin2hex( $decoded ) . '% == "same"', $res_desc[4], $res_desc )['predicate'], $decoded );
		}

		// Ordinary prefix-shaped keys/labels work, while collisions with reserved aliases fail closed.
		$prefixed = array(
			$this->field( 'text', array(), 'pwdep_61', 'Prefix key', 0, 0 ),
			$this->field( 'text', array(), 'a', 'A', 1, 0 ),
			$this->field( 'text', array(), 'label-key', 'pwdep_62', 2, 0 ),
			$this->field( 'text', array(), 'current', 'Current', 3, 0 ),
		);
		$prefixed_rec = $this->compile_custom( '=%pwdep_61% == "p" && %a% == "a" && %pwdep_62% == "l"', $prefixed[3], $prefixed );
		$this->assertSame( array( 'pwdep_61', 'a', 'label-key' ), $prefixed_rec['dependencies'] );
		$this->assertSame( array(), $this->validation->validate( array( $prefixed_rec ), new Validation_Value( 'c', 'c', true, 'text' ), array( 'pwdep_61' => 'p', 'a' => 'a', 'label-key' => 'l' ) ) );

		$colliding = array(
			$this->field( 'text', array(), 'pwdep_76616c7565', 'Alias-shaped', 0, 0 ),
			$this->field( 'text', array(), 'value', 'Reserved value', 1, 0 ),
			$this->field( 'text', array(), 'current', 'Current', 2, 0 ),
		);
		$this->assertSame( '=false', $this->compile_custom( '=%pwdep_76616c7565% == "x"', $colliding[2], $colliding )['predicate'] );
	}

	public function test_equals_field_page_scoping_and_percent_encoded_keys(): void {
		$descriptors = array(
			$this->field( 'text', array(), 'previous', 'Previous', 0, 0 ),
			$this->field( 'text', array(), 'current', 'Current', 1, 1 ),
			$this->field( 'text', array(), 'same-later', 'Same later', 2, 1 ),
			$this->field( 'text', array(), 'later-page', 'Later page', 3, 2 ),
		);
		$field = $descriptors[1];
		foreach ( array( 'previous', 'same-later' ) as $target ) {
			$field['validationRules'] = array( $this->rule( 'equals_field', array( 'fieldKey' => $target, 'caseInsensitive' => true ), 'Equals' ) );
			$record                   = $this->compiler->compile( $field, $descriptors )[0];
			$this->assertSame( array( $target ), $record['dependencies'] );
			$this->assertSame( array(), $this->validation->validate( array( $record ), new Validation_Value( 'YES', 'YES', true, 'text' ), array( $target => 'yes' ) ) );
		}
		foreach ( array( 'current', 'later-page', 'deleted' ) as $target ) {
			$field['validationRules'] = array( $this->rule( 'equals_field', array( 'fieldKey' => $target ), 'Equals' ) );
			$this->assertSame( '=false', $this->compiler->compile( $field, $descriptors )[0]['predicate'] );
		}

		$encoded_target = '%e6%97%a5%e6%9c%ac';
		$enc_desc       = array(
			$this->field( 'text', array(), $encoded_target, '日本', 0, 0 ),
			$this->field( 'text', array(), 'current', 'Current', 1, 0 ),
		);
		$enc_field                    = $enc_desc[1];
		$enc_field['validationRules'] = array( $this->rule( 'equals_field', array( 'fieldKey' => strtoupper( $encoded_target ) ), 'Equals' ) );
		$enc_record                   = $this->compiler->compile( $enc_field, $enc_desc )[0];
		$this->assertSame( array( $encoded_target ), $enc_record['dependencies'] );
		$this->assertStringContainsString( '%pwdep_' . bin2hex( $encoded_target ) . '%', $enc_record['predicate'] );
	}

	public function test_date_and_time_pairs_formula_bounds_and_malformed_record_isolation(): void {
		// Date inclusive bounds + reversed pair + broken formula.
		$date = $this->field(
			'date',
			array(
				$this->rule( 'minimum_date', array( 'mode' => 'fixed', 'value' => '2024-02-29' ), 'Min' ),
				$this->rule( 'maximum_date', array( 'mode' => 'fixed', 'value' => '2024-03-01' ), 'Max', '00000000-0000-4000-8000-000000000002' ),
			)
		);
		$date_records = $this->compiler->compile( $date, array( $date ) );
		$this->assertSame( array(), $this->validation->validate( $date_records, new Validation_Value( '2024-02-29', '2024-02-29', true, 'date' ) ) );
		$this->assertSame( array( 'Min' ), $this->validation->validate( $date_records, new Validation_Value( '2024-02-28', '2024-02-28', true, 'date' ) ) );
		$this->assertSame( array( 'Max' ), $this->validation->validate( $date_records, new Validation_Value( '2024-03-02', '2024-03-02', true, 'date' ) ) );

		$date['validationRules'] = array( $this->rule( 'minimum_date', array( 'mode' => 'formula', 'formula' => '=today(' ), 'Min' ) );
		$this->assertSame( array( 'This validation rule is invalid.' ), $this->validation->validate( $this->compiler->compile( $date, array( $date ) ), new Validation_Value( '2025-01-01', '2025-01-01', true, 'date' ) ) );

		// Overnight time wrap + formula bound isolation.
		$time = $this->field(
			'time',
			array(
				$this->rule( 'minimum_time', array( 'mode' => 'fixed', 'value' => '22:00' ), 'Min' ),
				$this->rule( 'maximum_time', array( 'mode' => 'fixed', 'value' => '02:00' ), 'Max', '00000000-0000-4000-8000-000000000002' ),
			)
		);
		$time_records = $this->compiler->compile( $time, array( $time ) );
		$this->assertSame( array(), $this->validation->validate( $time_records, new Validation_Value( '23:30', '23:30', true, 'time' ) ) );
		$this->assertSame( array( 'Min', 'Max' ), $this->validation->validate( $time_records, new Validation_Value( '12:00', '12:00', true, 'time' ) ) );

		$time_desc = array(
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
		$pair_records = $this->compiler->compile( $time_desc[2], $time_desc );
		$this->assertSame( array( 'min-bound', 'max-bound' ), $pair_records[1]['dependencies'] );
		$this->assertSame( array( 'max-bound', 'min-bound' ), $pair_records[2]['dependencies'] );
		$this->assertSame( array( 'Min' ), $this->validation->validate( $pair_records, new Validation_Value( '12:00', '12:00', true, 'time' ), array( 'min-bound' => 'bad', 'max-bound' => '17:00' ) ) );
		$this->assertSame( array( 'Max' ), $this->validation->validate( $pair_records, new Validation_Value( '12:00', '12:00', true, 'time' ), array( 'min-bound' => '09:00', 'max-bound' => 'bad' ) ) );

		// Malformed records and ambiguous labels / unknown extension compilers fail closed.
		foreach ( array(
			array( 'id' => 'x', 'type' => 'custom_formula', 'predicate' => '=%other% == "secret"', 'message' => 'A', 'dependencies' => array() ),
			array( 'type' => 'required' ),
			array( 'id' => 'x' ),
			array( 'id' => 'x', 'type' => array() ),
			array( 'id' => 'x', 'type' => 'minimum_length' ),
		) as $bad_record ) {
			$this->assertSame( array( 'This validation rule is invalid.' ), $this->validation->validate( array( $bad_record ), new Validation_Value( 'secret', 'secret', true, 'text' ), array( 'other' => 'secret' ) ) );
		}

		$dup_desc = array(
			$this->field( 'text', array(), 'one', 'Duplicate', 0 ),
			$this->field( 'text', array(), 'two', 'Duplicate', 1 ),
			$this->field( 'text', array(), 'current', 'Current', 2 ),
		);
		$this->assertSame( '=false', $this->compile_custom( '=%Duplicate% == "x"', $dup_desc[2], $dup_desc )['predicate'] );

		add_filter(
			'pwforms_validation_rule_definitions',
			static function ( array $definitions ): array {
				$def                           = $definitions['custom_formula'];
				$def['type']                   = 'extension_rule';
				$def['compiler']               = 'extension_compiler';
				$definitions['extension_rule'] = $def;
				return $definitions;
			}
		);
		$ext_registry = new Validation_Rule_Registry();
		$ext_registry->freeze();
		$ext_compiler = new Validation_Rule_Compiler( $ext_registry, new Validation_Rule_Schema( $ext_registry ) );
		$ext_field    = $this->field( 'text', array( $this->rule( 'extension_rule', array( 'formula' => '=true' ), 'Extension' ) ) );
		$this->assertSame( '=false', $ext_compiler->compile( $ext_field, array( $ext_field ) )[0]['predicate'] );
	}

	public function test_every_builtin_format_and_non_boolean_custom_formula(): void {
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

		$non_bool = $this->field( 'text', array( $this->rule( 'custom_formula', array( 'formula' => '=%value%' ), 'Boolean only' ) ) );
		$this->assertSame( array( 'Boolean only' ), $this->validation->validate( $this->compiler->compile( $non_bool, array( $non_bool ) ), new Validation_Value( 'yes', 'yes', true, 'text' ) ) );
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function compiled_validation_fixture_provider(): iterable {
		$fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 5 ) . '/tests/fixtures/compiled-validation.json' ),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		foreach ( $fixture['cases'] as $case ) {
			yield $case['name'] => array( $case );
		}
	}

	/**
	 * @param array<int, array<string, mixed>> $rules Rules.
	 * @return array<string, mixed>
	 */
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

	/**
	 * @param array<string, mixed> $parameters Parameters.
	 * @return array<string, mixed>
	 */
	private function rule( string $type, array $parameters, string $message, string $id = '00000000-0000-4000-8000-000000000001' ): array {
		return array(
			'id'          => $id,
			'type'        => $type,
			'parameters'  => $parameters,
			'messageMode' => 'custom',
			'message'     => $message,
		);
	}

	/**
	 * @param array<string, mixed>             $field       Field.
	 * @param array<int, array<string, mixed>> $descriptors Descriptors.
	 * @return array<string, mixed>
	 */
	private function compile_custom( string $formula, array $field, array $descriptors ): array {
		$field['validationRules'] = array( $this->rule( 'custom_formula', array( 'formula' => $formula ), 'Custom' ) );
		return $this->compiler->compile( $field, $descriptors )[0];
	}
}
