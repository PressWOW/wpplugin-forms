<?php
/**
 * Validation rule registry, schema normalization, and fixture parity unit tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local test fixtures.

use PHPUnit\Framework\TestCase;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Formulas\Field_Default_Resolver;
use PressWOW\Forms\Services\Validation\Field_Validation;
use PressWOW\Forms\Services\Validation\Validation_Parameter_Schema;
use PressWOW\Forms\Services\Validation\Validation_Rule_Registry;
use PressWOW\Forms\Services\Validation\Validation_Rule_Schema;
use PressWOW\Forms\Services\Validation\Validation_Value;

final class ValidationRuleSchemaUnitTest extends TestCase {

	protected function tearDown(): void {
		remove_all_filters( 'pwforms_validation_rule_definitions' );
		parent::tearDown();
	}

	public function test_registry_contains_every_approved_rule_type_with_valid_contracts(): void {
		$registry = $this->registry();

		$this->assertSame(
			array(
				'required',
				'minimum_length',
				'maximum_length',
				'minimum_value',
				'maximum_value',
				'minimum_date',
				'maximum_date',
				'minimum_time',
				'maximum_time',
				'equals_field',
				'wordpress_username_format',
				'wordpress_username_available',
				'wordpress_email_available',
				'custom_formula',
				'email_format',
				'phone_format',
				'url_format',
				'integer_format',
				'date_format',
				'time_format',
				'decimal_format',
				'currency_format',
			),
			array_keys( $registry->all() )
		);

		foreach ( $registry->all() as $type => $definition ) {
			$this->assertSame( $type, $definition['type'] );
			$this->assertNotEmpty( $definition['supportedFields'] );
			$this->assertIsBool( $definition['singleton'] );
			$this->assertIsCallable( $definition['mandatory'] );
			$this->assertIsArray( $definition['parameterSchema'] );
			$this->assertMatchesRegularExpression( '/^[a-z0-9][a-z0-9_-]*$/', $definition['compiler'] );
			$this->assertIsCallable( $definition['defaultMessage'] );
			$this->assertIsString( $definition['defaultMessage']() );
		}
	}

	public function test_schema_preserves_order_sanitizes_parameters_and_fails_closed_on_invalid_entries(): void {
		$first  = 'C24675D8-DC4D-41AB-A6BA-BB083F340F59';
		$second = '81aa0be1-8a0c-4e56-b628-4bc9ecf47848';

		$ordered = $this->schema()->normalize(
			array(
				'inputType'       => 'text',
				'validationRules' => array(
					$this->rule( $first, 'maximum_length', array( 'length' => '20', 'ignored' => true ) ),
					$this->rule( $second, 'equals_field', array( 'fieldKey' => ' Other_Field ', 'caseInsensitive' => 1, 'ignored' => true ) ),
					$this->rule( $this->uuid( 3 ), 'custom_formula', array( 'formula' => "  =%value% == 'yes'  " ) ),
				),
			)
		);
		$this->assertSame( array( $first, $second, $this->uuid( 3 ) ), array_column( $ordered, 'id' ) );
		$this->assertSame( array( 'length' => 20 ), $ordered[0]['parameters'] );
		$this->assertSame( array( 'fieldKey' => 'other_field', 'caseInsensitive' => true ), $ordered[1]['parameters'] );
		$this->assertSame( array( 'formula' => "=%value% == 'yes'" ), $ordered[2]['parameters'] );

		// Missing, invalid, duplicate case-insensitive IDs, non-array, unknown type, bad params, unsupported field.
		$dup     = 'c24675d8-dc4d-41ab-a6ba-bb083f340f59';
		$invalid = $this->schema()->normalize(
			array(
				'inputType'       => 'text',
				'validationRules' => array(
					array( 'type' => 'custom_formula', 'parameters' => array( 'formula' => 'true' ) ),
					$this->rule( 'not-a-uuid', 'custom_formula', array( 'formula' => 'true' ) ),
					$this->rule( $dup, 'custom_formula', array( 'formula' => 'true' ) ),
					$this->rule( strtoupper( $dup ), 'custom_formula', array( 'formula' => 'true' ) ),
					'broken',
					$this->rule( $this->uuid( 10 ), 'unknown_rule' ),
					$this->rule( $this->uuid( 11 ), 'minimum_length', array( 'length' => 'many' ) ),
					$this->rule( $this->uuid( 12 ), 'minimum_value', array( 'value' => '1.5' ) ),
				),
			)
		);

		$this->assertCount( 8, $invalid );
		$this->assertTrue( $invalid[0]['invalid'] );
		$this->assertTrue( $invalid[1]['invalid'] );
		$this->assertArrayNotHasKey( 'invalid', $invalid[2] );
		$this->assertTrue( $invalid[3]['invalid'] );
		$this->assertSame( 'invalid', $invalid[3]['compiler'] );
		$this->assertSame( '', $invalid[4]['type'] );
		$this->assertSame( 'unknown_rule', $invalid[5]['type'] );
		$this->assertTrue( $invalid[6]['invalid'] );
		$this->assertTrue( $invalid[7]['invalid'] );

		// Legacy email_format rule on textarea stays fail-closed.
		$textarea = $this->schema()->normalize(
			array(
				'type'            => 'textarea',
				'validationRules' => array( $this->rule( 'mandatory-email-format', 'email_format' ) ),
			)
		);
		$this->assertTrue( $textarea[0]['invalid'] );
		$this->assertSame( 'invalid', $textarea[0]['compiler'] );
	}

	public function test_singleton_dedup_mandatory_restoration_and_overflow_precedence(): void {
		$rules = $this->schema()->normalize(
			array(
				'inputType'       => 'text',
				'validationRules' => array(
					$this->rule( $this->uuid( 1 ), 'required' ),
					$this->rule( $this->uuid( 2 ), 'required' ),
					$this->rule( $this->uuid( 3 ), 'custom_formula', array( 'formula' => 'true' ) ),
					$this->rule( $this->uuid( 4 ), 'custom_formula', array( 'formula' => 'false' ) ),
				),
			)
		);
		$this->assertSame( array( 'required', 'custom_formula', 'custom_formula' ), array_column( $rules, 'type' ) );

		// Mandatory slots take precedence over optional overflow.
		$authored = array();
		for ( $i = 1; $i <= 20; ++$i ) {
			$authored[] = $this->rule( $this->uuid( $i ), 'custom_formula', array( 'formula' => 'true' ) );
		}
		$authored[] = array(
			'id'          => 'mandatory-email-format',
			'type'        => 'email_format',
			'parameters'  => array(),
			'messageMode' => 'custom',
			'message'     => 'Use a work address.',
		);
		$capped = $this->schema()->normalize( array( 'inputType' => 'email', 'validationRules' => $authored ) );
		$this->assertCount( 20, $capped );
		$this->assertSame( 'email_format', $capped[19]['type'] );
		$this->assertSame( 'Use a work address.', $capped[19]['message'] );

		$mandatory_by_type = array(
			'email'    => 'email_format',
			'tel'      => 'phone_format',
			'url'      => 'url_format',
			'number'   => 'integer_format',
			'date'     => 'date_format',
			'time'     => 'time_format',
			'decimal'  => 'decimal_format',
			'currency' => 'currency_format',
		);
		foreach ( $mandatory_by_type as $input_type => $rule_type ) {
			$restored = $this->schema()->normalize( array( 'inputType' => $input_type, 'validationRules' => array() ) );
			$this->assertCount( 1, $restored, $input_type );
			$this->assertSame( $rule_type, $restored[0]['type'], $input_type );
			$this->assertSame( 'mandatory-' . str_replace( '_', '-', $rule_type ), $restored[0]['id'], $input_type );
			$this->assertTrue( $restored[0]['mandatory'], $input_type );
		}
		$this->assertSame( array(), $this->schema()->normalize( array( 'inputType' => 'text' ) ) );
		$this->assertSame( array(), $this->schema()->normalize( array( 'inputType' => 'password' ) ) );
	}

	/**
	 * @dataProvider php_boolean_coercion_provider
	 *
	 * @param array<string, mixed> $case Fixture case.
	 */
	public function test_php_boolean_coercion_matches_shared_json_fixture( array $case ): void {
		$rules = $this->schema()->normalize(
			array(
				'inputType'       => 'text',
				'validationRules' => array(
					$this->rule(
						$this->uuid( 1 ),
						'equals_field',
						array(
							'fieldKey'        => 'other_field',
							'caseInsensitive' => $case['input'],
						)
					),
				),
			)
		);

		$this->assertSame( $case['expected'], $rules[0]['parameters']['caseInsensitive'], $case['name'] );
	}

	/**
	 * @dataProvider message_sanitization_provider
	 *
	 * @param array<string, mixed> $case Fixture case.
	 */
	public function test_message_sanitization_matches_shared_fixture( array $case ): void {
		if ( isset( $case['inputRepeat'] ) ) {
			$input    = str_repeat( $case['inputRepeat'], $case['repeat'] );
			$expected = str_repeat( $case['expectedRepeat'], $case['expectedCount'] );
		} else {
			$input    = (string) $case['input'];
			$expected = (string) $case['expected'];
		}

		$this->assertSame( $expected, Validation_Rule_Registry::sanitize_message( $input ), $case['name'] );
	}

	public function test_utf8_limits_apply_to_messages_and_sentinel_ids_without_breaking_code_points(): void {
		$overlong_msg = '<b>Hello</b> ' . str_repeat( 'é🙂', 300 );
		$overlong_id  = str_repeat( 'é🙂', 100 );
		$rules        = $this->schema()->normalize(
			array(
				'inputType'       => 'text',
				'validationRules' => array(
					array_merge( $this->rule( $this->uuid( 1 ), 'required' ), array( 'messageMode' => 'custom', 'message' => $overlong_msg ) ),
					$this->rule( $overlong_id, 'custom_formula', array( 'formula' => 'true' ) ),
				),
			)
		);

		$this->assertSame( 500, mb_strlen( $rules[0]['message'], 'UTF-8' ) );
		$this->assertStringNotContainsString( '<b>', $rules[0]['message'] );
		$this->assertSame( $rules[0]['message'], wp_check_invalid_utf8( $rules[0]['message'], true ) );

		// Invalid non-UUID multibyte ID is safely truncated to 100 UTF-8 code points.
		$this->assertTrue( $rules[1]['invalid'] );
		$this->assertSame( 100, mb_strlen( $rules[1]['id'], 'UTF-8' ) );
		$this->assertSame( str_repeat( 'é🙂', 50 ), $rules[1]['id'] );
	}

	public function test_extension_filtering_parameter_schema_replacement_and_mandatory_isolation(): void {
		$object_default_schema = array(
			'properties'           => array( 'value' => array( 'type' => 'boolean', 'coerce' => 'php_boolean', 'default' => new stdClass() ) ),
			'required'             => array(),
			'additionalProperties' => false,
		);
		$this->assertFalse( Validation_Parameter_Schema::is_valid( $object_default_schema ) );

		add_filter(
			'pwforms_validation_rule_definitions',
			function ( array $definitions ) use ( $object_default_schema ): array {
				$replacement                    = $definitions['minimum_length'];
				$replacement['parameterSchema'] = array(
					'properties'           => array( 'length' => array( 'type' => 'string', 'trim' => true, 'minCodePoints' => 1, 'maxCodePoints' => 20 ) ),
					'required'             => array( 'length' ),
					'additionalProperties' => false,
				);
				$replacement['editor']['parameters'] = array( array( 'key' => 'length', 'type' => 'text' ) );
				$definitions['minimum_length']       = $replacement;

				$definitions['foo_bar']              = $this->extension_definition( 'foo_bar', array( 'text' ), static fn(): bool => true );
				$definitions['foo-bar']              = $this->extension_definition( 'foo-bar', array( 'text' ), static fn(): bool => true );
				$definitions['email_only_mandatory'] = $this->extension_definition( 'email_only_mandatory', array( 'email' ), static fn(): bool => true );
				$definitions['repeatable_mandatory'] = $this->extension_definition( 'repeatable_mandatory', array( 'text' ), static fn(): bool => true, false );
				$definitions['long_default']         = array_replace(
					$this->extension_definition( 'long_default', array( 'text' ), static fn(): bool => false ),
					array( 'defaultMessage' => static fn(): string => '<b>' . str_repeat( 'é', 600 ) . '</b>' )
				);

				// Invalid definitions that must be isolated and omitted individually.
				$base = $definitions['foo_bar'];
				$definitions['wrong-key']                = array_replace( $base, array( 'type' => 'other-key' ) );
				$definitions['unsafe_metadata']          = array_replace( $base, array( 'type' => 'unsafe_metadata', 'editor' => array( 'callback' => static fn() => null ) ) );
				$definitions['bad_schema']               = array_replace( $base, array( 'type' => 'bad_schema', 'parameterSchema' => array( 'properties' => array() ) ) );
				$definitions['unsafe_integer_schema']    = array_replace( $base, array( 'type' => 'unsafe_integer_schema', 'parameterSchema' => array( 'properties' => array( 'value' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => PHP_INT_MAX ) ), 'required' => array( 'value' ), 'additionalProperties' => false ) ) );
				$definitions['bad_callback']             = array_replace( $base, array( 'type' => 'bad_callback', 'defaultMessage' => 'Not callable' ) );
				$definitions['bad_object_default']       = array_replace( $base, array( 'type' => 'bad_object_default', 'parameterSchema' => $object_default_schema ) );
				$definitions['bad_boolean_keyword']      = array_replace( $base, array( 'type' => 'bad_boolean_keyword', 'parameterSchema' => array( 'properties' => array( 'v' => array( 'type' => 'boolean', 'format' => 'date' ) ), 'required' => array( 'v' ), 'additionalProperties' => false ) ) );
				$definitions['bad_integer_keyword']      = array_replace( $base, array( 'type' => 'bad_integer_keyword', 'parameterSchema' => array( 'properties' => array( 'v' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 10, 'trim' => true ) ), 'required' => array( 'v' ), 'additionalProperties' => false ) ) );
				$definitions['bad_string_default']       = array_replace( $base, array( 'type' => 'bad_string_default', 'parameterSchema' => array( 'properties' => array( 'v' => array( 'type' => 'string', 'format' => 'date', 'default' => 'tomorrow' ) ), 'required' => array(), 'additionalProperties' => false ) ) );

				return $definitions;
			}
		);

		$registry = $this->registry();
		$all      = $registry->all();
		$editor   = $registry->editor_definitions();

		foreach ( array( 'repeatable_mandatory', 'wrong-key', 'unsafe_metadata', 'bad_schema', 'unsafe_integer_schema', 'bad_callback', 'bad_object_default', 'bad_boolean_keyword', 'bad_integer_keyword', 'bad_string_default' ) as $rejected ) {
			$this->assertArrayNotHasKey( $rejected, $all, $rejected );
		}

		// Replacement parameter schema drives both normalization and editor definitions.
		$schema = new Validation_Rule_Schema( $registry );
		$custom = $schema->normalize(
			array(
				'inputType'       => 'text',
				'validationRules' => array( $this->rule( $this->uuid( 1 ), 'minimum_length', array( 'length' => ' custom ' ) ) ),
			)
		);
		$by_type = array_column( $custom, null, 'type' );
		$this->assertSame( array( 'length' => 'custom' ), $by_type['minimum_length']['parameters'] );
		$this->assertSame( $all['minimum_length']['parameterSchema'], $editor['minimum_length']['parameterSchema'] );

		// Extension mandatory IDs are deterministic and collision-free across foo_bar vs foo-bar.
		$this->assertNotSame( $by_type['foo_bar']['id'], $by_type['foo-bar']['id'] );
		$this->assertSame( $by_type['foo_bar']['id'], $editor['foo_bar']['mandatoryId'] );
		$this->assertArrayNotHasKey( 'email_only_mandatory', $by_type );
		$this->assertSame( array( 'email_format', 'email_only_mandatory' ), array_column( $schema->normalize( array( 'inputType' => 'email' ) ), 'type' ) );

		// Editor definitions sanitize default messages to 500 chars and are immutable by copy.
		$this->assertSame( 500, mb_strlen( $editor['long_default']['defaultMessage'], 'UTF-8' ) );
		$this->assertNotFalse( wp_json_encode( $editor ) );
		$copy                               = $editor;
		$copy['required']['defaultMessage'] = 'Changed';
		$this->assertSame( 'This field is required.', $registry->editor_definitions()['required']['defaultMessage'] );
	}

	public function test_calculated_validation_dependencies_fixture_parity(): void {
		$fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 5 ) . '/tests/fixtures/calculated-validation-dependencies.json' ),
			true,
			512,
			JSON_THROW_ON_ERROR
		);

		$blocks = array();
		foreach ( $fixture['fields'] as $index => $field ) {
			$attrs = array(
				'fieldKey'     => $field['key'],
				'label'        => $field['label'],
				'defaultValue' => $field['authoredDefault'],
			);
			if ( is_array( $field['validation'] ) ) {
				$attrs['validationRules'] = array(
					array(
						'id'          => $this->uuid( $index + 1 ),
						'type'        => 'equals_field',
						'parameters'  => array(
							'fieldKey'        => $field['validation']['fieldKey'],
							'caseInsensitive' => false,
						),
						'messageMode' => 'custom',
						'message'     => $field['validation']['message'],
					),
				);
			}
			$blocks[] = array( 'blockName' => 'pwforms/textfield', 'attrs' => $attrs );
		}

		$schema     = ( new Form_Schema_Parser() )->parse_blocks( $blocks );
		$resolver   = new Field_Default_Resolver();
		$validation = new Field_Validation();

		// Compiled predicates match the shared fixture exactly.
		foreach ( $fixture['fields'] as $field ) {
			if ( is_array( $field['validation'] ) ) {
				$this->assertSame( $field['validation']['predicate'], $schema[ $field['key'] ]['compiledValidationRules'][0]['predicate'], $field['key'] );
			}
		}

		// Initial state: confirm-derived and confirm-transitive fail, dormant passes.
		$initial = $fixture['initialValues'];
		$this->assertSame(
			array( 'Must match Derived' ),
			$validation->validate( $schema['confirm-derived']['compiledValidationRules'], new Validation_Value( $initial['confirm-derived'], $initial['confirm-derived'], true, 'text' ), $initial )
		);
		$this->assertSame(
			array( 'Must match Transitive' ),
			$validation->validate( $schema['confirm-transitive']['compiledValidationRules'], new Validation_Value( $initial['confirm-transitive'], $initial['confirm-transitive'], true, 'text' ), $initial )
		);
		$this->assertSame(
			array(),
			$validation->validate( $schema['dormant']['compiledValidationRules'], new Validation_Value( $initial['dormant'], $initial['dormant'], true, 'text' ), $initial )
		);

		// Recompute transitive calculated values when source changes (ignoring tampered values).
		$updated               = array_merge( $initial, array( 'source' => $fixture['changedSource'], 'derived' => 'tampered', 'transitive' => 'tampered' ) );
		$labels                = array_column( $schema, 'label', 'key' );
		$updated['derived']    = $resolver->calculate_value( $schema['derived'], $updated, $labels );
		$updated['transitive'] = $resolver->calculate_value( $schema['transitive'], $updated, $labels );

		$this->assertSame( $fixture['changedSource'], $updated['derived'] );
		$this->assertSame( $fixture['changedSource'], $updated['transitive'] );
		$this->assertSame( array(), $validation->validate( $schema['confirm-derived']['compiledValidationRules'], new Validation_Value( $updated['confirm-derived'], $updated['confirm-derived'], true, 'text' ), $updated ) );
		$this->assertSame( array(), $validation->validate( $schema['confirm-transitive']['compiledValidationRules'], new Validation_Value( $updated['confirm-transitive'], $updated['confirm-transitive'], true, 'text' ), $updated ) );
		$this->assertSame(
			array( 'Dormant mismatch' ),
			$validation->validate( $schema['dormant']['compiledValidationRules'], new Validation_Value( $updated['dormant'], $updated['dormant'], true, 'text' ), $updated )
		);
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function php_boolean_coercion_provider(): iterable {
		foreach ( self::normalization_fixture()['parameterCases'] as $case ) {
			yield $case['name'] => array( $case );
		}
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function message_sanitization_provider(): iterable {
		foreach ( self::normalization_fixture()['messageCases'] as $case ) {
			yield $case['name'] => array( $case );
		}
	}

	/** @return array<string, array<int, array<string, mixed>>> */
	private static function normalization_fixture(): array {
		static $fixture;
		if ( is_array( $fixture ) ) {
			return $fixture;
		}
		$fixture = json_decode(
			(string) file_get_contents( dirname( __DIR__, 5 ) . '/tests/fixtures/validation-rule-normalization.json' ),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		return $fixture;
	}

	private function registry(): Validation_Rule_Registry {
		$registry = new Validation_Rule_Registry();
		$registry->freeze();
		return $registry;
	}

	private function schema(): Validation_Rule_Schema {
		return new Validation_Rule_Schema( $this->registry() );
	}

	/**
	 * @param array<int, string> $supported_fields Supported field types.
	 * @return array<string, mixed>
	 */
	private function extension_definition( string $type, array $supported_fields, callable $mandatory, bool $singleton = true ): array {
		return array(
			'type'            => $type,
			'label'           => $type,
			'description'     => 'Regression fixture.',
			'supportedFields' => $supported_fields,
			'singleton'       => $singleton,
			'mandatory'       => $mandatory,
			'parameterSchema' => array(
				'properties'           => array(),
				'required'             => array(),
				'additionalProperties' => false,
			),
			'compiler'        => $type,
			'defaultMessage'  => static fn(): string => 'Invalid.',
			'editor'          => array(
				'group'      => 'mandatory',
				'parameters' => array(),
			),
		);
	}

	/**
	 * @param array<string, mixed> $parameters Parameters.
	 * @return array<string, mixed>
	 */
	private function rule( string $id, string $type, array $parameters = array() ): array {
		return array(
			'id'          => $id,
			'type'        => $type,
			'parameters'  => $parameters,
			'messageMode' => 'default',
			'message'     => '',
		);
	}

	private function uuid( int $suffix ): string {
		return '00000000-0000-4000-8000-' . str_pad( dechex( $suffix ), 12, '0', STR_PAD_LEFT );
	}
}
