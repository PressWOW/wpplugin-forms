<?php
/**
 * Semantic validation rule contract tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Validation\Validation_Rule_Registry;
use PressWOW\Forms\Services\Validation\Validation_Rule_Schema;
use PressWOW\Forms\Services\Validation\Validation_Parameter_Schema;

final class ValidationRuleSchemaTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( 'pwforms_validation_rule_definitions' );

		parent::tear_down();
	}

	public function test_registry_contains_every_approved_rule_type(): void {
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

	public function test_registry_applies_filter_once_and_rejects_reads_before_freeze(): void {
		$calls    = 0;
		$registry = new Validation_Rule_Registry();

		add_filter(
			'pwforms_validation_rule_definitions',
			static function ( array $definitions ) use ( &$calls ): array {
				++$calls;
				return $definitions;
			}
		);

		try {
			$registry->all();
			$this->fail( 'Reading an unfrozen registry should throw.' );
		} catch ( \LogicException ) {
			$this->assertSame( 0, $calls );
		}

		$registry->freeze();
		$registry->freeze();

		$this->assertSame( 1, $calls );

		$hooked = new Validation_Rule_Registry();
		$hooked->register_hooks();
		$this->assertSame( 5, has_action( 'init', array( $hooked, 'freeze' ) ) );
		remove_action( 'init', array( $hooked, 'freeze' ), 5 );
	}

	public function test_schema_preserves_stable_authored_uuid_and_order(): void {
		$first  = 'C24675D8-DC4D-41AB-A6BA-BB083F340F59';
		$second = '81aa0be1-8a0c-4e56-b628-4bc9ecf47848';
		$rules  = $this->schema()->normalize(
			array(
				'inputType'       => 'text',
				'validationRules' => array(
					$this->rule( $first, 'maximum_length', array( 'length' => 20 ) ),
					$this->rule( $second, 'minimum_length', array( 'length' => 2 ) ),
				),
			)
		);

		$this->assertSame( array( $first, $second ), array_column( $rules, 'id' ) );
		$this->assertSame( array( 'maximum_length', 'minimum_length' ), array_column( $rules, 'type' ) );
	}

	public function test_missing_invalid_and_duplicate_authored_ids_fail_closed(): void {
		$duplicate = 'c24675d8-dc4d-41ab-a6ba-bb083f340f59';
		$rules     = $this->schema()->normalize(
			array(
				'inputType'       => 'text',
				'validationRules' => array(
					array(
						'type'       => 'custom_formula',
						'parameters' => array( 'formula' => 'true' ),
					),
					$this->rule( 'not-a-uuid', 'custom_formula', array( 'formula' => 'true' ) ),
					$this->rule( $duplicate, 'custom_formula', array( 'formula' => 'true' ) ),
					$this->rule( strtoupper( $duplicate ), 'custom_formula', array( 'formula' => 'true' ) ),
				),
			)
		);

		$this->assertCount( 4, $rules );
		$this->assertSame( array( '', 'not-a-uuid', $duplicate, strtoupper( $duplicate ) ), array_column( $rules, 'id' ) );
		$this->assertTrue( $rules[0]['invalid'] );
		$this->assertTrue( $rules[1]['invalid'] );
		$this->assertArrayNotHasKey( 'invalid', $rules[2] );
		$this->assertTrue( $rules[3]['invalid'] );
		$this->assertSame( 'invalid', $rules[3]['compiler'] );
		$this->assertSame( 'This validation rule is invalid.', $rules[3]['error'] );
	}

	public function test_invalid_entries_unknown_types_and_parameters_become_sentinels(): void {
		$rules = $this->schema()->normalize(
			array(
				'inputType'       => 'text',
				'validationRules' => array(
					'broken',
					$this->rule( $this->uuid( 1 ), 'unknown_rule' ),
					$this->rule( $this->uuid( 2 ), 'minimum_length', array( 'length' => 'many' ) ),
					$this->rule( $this->uuid( 3 ), 'minimum_value', array( 'value' => '1.5' ) ),
				),
			)
		);

		$this->assertCount( 4, $rules );
		$this->assertSame( '', $rules[0]['type'] );
		$this->assertSame( 'unknown_rule', $rules[1]['type'] );
		$this->assertTrue( $rules[2]['invalid'] );
		$this->assertTrue( $rules[3]['invalid'], 'A numeric rule is unsupported on plain text.' );
	}

	public function test_legacy_email_format_rule_on_textarea_remains_invalid_fail_closed(): void {
		$rules = $this->schema()->normalize(
			array(
				'type'            => 'textarea',
				'validationRules' => array(
					$this->rule( 'mandatory-email-format', 'email_format' ),
				),
			)
		);

		$this->assertCount( 1, $rules );
		$this->assertSame( 'email_format', $rules[0]['type'] );
		$this->assertTrue( $rules[0]['invalid'] );
		$this->assertSame( 'invalid', $rules[0]['compiler'] );
	}

	public function test_parameters_are_sanitized_by_the_definition_contract(): void {
		$rules = $this->schema()->normalize(
			array(
				'inputType'       => 'text',
				'validationRules' => array(
					$this->rule(
						$this->uuid( 1 ),
						'minimum_length',
						array(
							'length'  => '12',
							'ignored' => true,
						)
					),
					$this->rule(
						$this->uuid( 2 ),
						'equals_field',
						array(
							'fieldKey'        => ' Other_Field ',
							'caseInsensitive' => 1,
							'ignored'         => true,
						)
					),
					$this->rule( $this->uuid( 3 ), 'custom_formula', array( 'formula' => "  =%value% == 'yes'  " ) ),
				),
			)
		);

		$this->assertSame( array( 'length' => 12 ), $rules[0]['parameters'] );
		$this->assertSame(
			array(
				'fieldKey'        => 'other_field',
				'caseInsensitive' => true,
			),
			$rules[1]['parameters']
		);
		$this->assertSame( array( 'formula' => "=%value% == 'yes'" ), $rules[2]['parameters'] );
	}

	public function test_parameter_schema_is_the_shared_server_and_editor_contract(): void {
		$registry    = $this->registry();
		$definitions = $registry->editor_definitions();

		$this->assertArrayHasKey( 'parameterSchema', $registry->all()['minimum_length'] );
		$this->assertSame(
			$registry->all()['minimum_length']['parameterSchema'],
			$definitions['minimum_length']['parameterSchema']
		);
		$this->assertArrayNotHasKey( 'sanitizeParameters', $registry->all()['minimum_length'] );
		$this->assertNotFalse( wp_json_encode( $definitions['minimum_length']['parameterSchema'] ) );
	}

	public function test_filtered_replacement_uses_its_exported_parameter_schema(): void {
		add_filter(
			'pwforms_validation_rule_definitions',
			static function ( array $definitions ): array {
				$replacement                    = $definitions['minimum_length'];
				$replacement['parameterSchema'] = array(
					'properties'           => array(
						'length' => array(
							'type'          => 'string',
							'trim'          => true,
							'minCodePoints' => 1,
							'maxCodePoints' => 20,
						),
					),
					'required'             => array( 'length' ),
					'additionalProperties' => false,
				);
				$replacement['editor']['parameters'] = array(
					array(
						'key'  => 'length',
						'type' => 'text',
					),
				);
				$definitions['minimum_length'] = $replacement;

				return $definitions;
			}
		);

		$registry = $this->registry();
		$rules    = ( new Validation_Rule_Schema( $registry ) )->normalize(
			array(
				'inputType'       => 'text',
				'validationRules' => array(
					$this->rule( $this->uuid( 1 ), 'minimum_length', array( 'length' => ' custom ' ) ),
				),
			)
		);

		$this->assertSame( array( 'length' => 'custom' ), $rules[0]['parameters'] );
		$this->assertSame(
			$registry->all()['minimum_length']['parameterSchema'],
			$registry->editor_definitions()['minimum_length']['parameterSchema']
		);
	}

	public function test_php_boolean_coercion_matches_shared_json_fixture(): void {
		$fixture = $this->normalization_fixture();

		foreach ( $fixture['parameterCases'] as $index => $case ) {
			$rules = $this->schema()->normalize(
				array(
					'inputType'       => 'text',
					'validationRules' => array(
						$this->rule(
							$this->uuid( $index + 1 ),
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
	}

	public function test_singleton_duplicates_are_removed_but_custom_rules_repeat(): void {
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
	}

	public function test_mandatory_slots_take_precedence_over_optional_overflow(): void {
		$authored = array();
		for ( $index = 1; $index <= 20; ++$index ) {
			$authored[] = $this->rule( $this->uuid( $index ), 'custom_formula', array( 'formula' => 'true' ) );
		}
		$authored[] = array(
			'id'          => 'mandatory-email-format',
			'type'        => 'email_format',
			'parameters'  => array(),
			'messageMode' => 'custom',
			'message'     => 'Use a work address.',
		);

		$rules = $this->schema()->normalize(
			array(
				'inputType'       => 'email',
				'validationRules' => $authored,
			)
		);

		$this->assertCount( 20, $rules );
		$this->assertSame( array_merge( array_fill( 0, 19, 'custom_formula' ), array( 'email_format' ) ), array_column( $rules, 'type' ) );
		$this->assertSame( 'Use a work address.', $rules[19]['message'] );
	}

	public function test_missing_mandatory_rules_are_restored_by_input_type_with_deterministic_ids(): void {
		$expected = array(
			'email'    => 'email_format',
			'tel'      => 'phone_format',
			'url'      => 'url_format',
			'number'   => 'integer_format',
			'date'     => 'date_format',
			'time'     => 'time_format',
			'decimal'  => 'decimal_format',
			'currency' => 'currency_format',
		);

		foreach ( $expected as $input_type => $rule_type ) {
			$rules = $this->schema()->normalize(
				array(
					'inputType'       => $input_type,
					'validationRules' => array(),
				)
			);

			$this->assertCount( 1, $rules, $input_type );
			$this->assertSame( $rule_type, $rules[0]['type'], $input_type );
			$this->assertSame( 'mandatory-' . str_replace( '_', '-', $rule_type ), $rules[0]['id'], $input_type );
			$this->assertTrue( $rules[0]['mandatory'], $input_type );
		}

		$this->assertSame( array(), $this->schema()->normalize( array( 'inputType' => 'text' ) ) );
		$this->assertSame( array(), $this->schema()->normalize( array( 'inputType' => 'password' ) ) );
	}

	public function test_mandatory_extension_is_restored_only_on_a_supported_field(): void {
		add_filter(
			'pwforms_validation_rule_definitions',
			function ( array $definitions ): array {
				$definitions['email_only_mandatory'] = $this->extension_definition(
					'email_only_mandatory',
					array( 'email' ),
					static fn(): bool => true
				);

				return $definitions;
			}
		);

		$schema = $this->schema();

		$this->assertSame( array(), $schema->normalize( array( 'inputType' => 'text' ) ) );
		$this->assertSame(
			array( 'email_format', 'email_only_mandatory' ),
			array_column( $schema->normalize( array( 'inputType' => 'email' ) ), 'type' )
		);
	}

	public function test_extension_mandatory_ids_are_deterministic_and_collision_free(): void {
		add_filter(
			'pwforms_validation_rule_definitions',
			function ( array $definitions ): array {
				$definitions['foo_bar'] = $this->extension_definition( 'foo_bar', array( 'text' ), static fn(): bool => true );
				$definitions['foo-bar'] = $this->extension_definition( 'foo-bar', array( 'text' ), static fn(): bool => true );

				return $definitions;
			}
		);

		$schema    = $this->schema();
		$first_ids = array_column( $schema->normalize( array( 'inputType' => 'text' ) ), 'id' );
		$next_ids  = array_column( $schema->normalize( array( 'inputType' => 'text' ) ), 'id' );

		$this->assertCount( 2, $first_ids );
		$this->assertNotSame( $first_ids[0], $first_ids[1] );
		$this->assertSame( $first_ids, $next_ids );
	}

	public function test_non_singleton_mandatory_extension_cannot_displace_another_mandatory_rule(): void {
		add_filter(
			'pwforms_validation_rule_definitions',
			function ( array $definitions ): array {
				$definitions['repeatable_mandatory'] = $this->extension_definition(
					'repeatable_mandatory',
					array( 'text' ),
					static fn(): bool => true,
					false
				);
				$definitions['protected_mandatory']  = $this->extension_definition(
					'protected_mandatory',
					array( 'text' ),
					static fn(): bool => true
				);

				return $definitions;
			}
		);

		$registry = $this->registry();
		$authored = array();
		for ( $index = 1; $index <= 20; ++$index ) {
			$authored[] = $this->rule( $this->uuid( $index ), 'repeatable_mandatory' );
		}
		$authored[] = array(
			'id'          => 'mandatory-protected-mandatory',
			'type'        => 'protected_mandatory',
			'parameters'  => array(),
			'messageMode' => 'default',
			'message'     => '',
		);

		$rules = ( new Validation_Rule_Schema( $registry ) )->normalize(
			array(
				'inputType'       => 'text',
				'validationRules' => $authored,
			)
		);

		$this->assertArrayNotHasKey( 'repeatable_mandatory', $registry->all() );
		$this->assertContains( 'protected_mandatory', array_column( $rules, 'type' ) );
		$this->assertCount( 20, $rules );
	}

	public function test_messages_are_plain_text_and_limited_to_500_unicode_code_points(): void {
		$message = '<b>Hello</b> ' . str_repeat( 'é', 600 );
		$rules   = $this->schema()->normalize(
			array(
				'inputType'       => 'text',
				'validationRules' => array(
					array_merge(
						$this->rule( $this->uuid( 1 ), 'required' ),
						array(
							'messageMode' => 'custom',
							'message'     => $message,
						)
					),
					array_merge(
						$this->rule( $this->uuid( 2 ), 'minimum_length', array( 'length' => 1 ) ),
						array(
							'messageMode' => 'default',
							'message'     => $message,
						)
					),
				),
			)
		);

		$this->assertSame( 'custom', $rules[0]['messageMode'] );
		$this->assertStringNotContainsString( '<b>', $rules[0]['message'] );
		$this->assertSame( 500, mb_strlen( $rules[0]['message'], 'UTF-8' ) );
		$this->assertSame( 'default', $rules[1]['messageMode'] );
		$this->assertSame( 500, mb_strlen( $rules[1]['message'], 'UTF-8' ) );
	}

	public function test_message_sanitization_matches_shared_wordpress_fixture(): void {
		$fixture = $this->normalization_fixture();

		foreach ( $fixture['messageCases'] as $case ) {
			if ( isset( $case['inputRepeat'] ) ) {
				$input    = str_repeat( $case['inputRepeat'], $case['repeat'] );
				$expected = str_repeat( $case['expectedRepeat'], $case['expectedCount'] );
			} else {
				$input    = $case['input'];
				$expected = $case['expected'];
			}

			$this->assertSame( $expected, Validation_Rule_Registry::sanitize_message( $input ), $case['name'] );
		}
	}

	public function test_message_limit_fallback_preserves_utf8_code_points_without_mbstring(): void {
		$message = str_repeat( 'é🙂', 300 );
		$result  = Validation_Rule_Registry::limit_code_points( $message, 500 );

		$this->assertSame( 500, mb_strlen( $result, 'UTF-8' ) );
		$this->assertSame( _mb_substr( $message, 0, 500, 'UTF-8' ), $result );
		$this->assertSame( $result, wp_check_invalid_utf8( $result, true ) );
		$this->assertSame( str_repeat( 'é🙂', 250 ), $result );
	}

	public function test_invalid_sentinel_text_fallback_preserves_utf8_without_mbstring(): void {
		$method = new ReflectionMethod( Validation_Rule_Schema::class, 'limit_plain_text' );

		$schema = $this->schema();
		$result = $method->invoke( $schema, str_repeat( 'é🙂', 100 ), 101 );

		$this->assertSame( str_repeat( 'é🙂', 50 ) . 'é', $result );
		$this->assertSame( $result, wp_check_invalid_utf8( $result, true ) );
	}

	public function test_invalid_extension_definitions_are_omitted_individually(): void {
		add_filter(
			'pwforms_validation_rule_definitions',
			static function ( array $definitions ): array {
				$definitions['valid_extension'] = array(
					'type'               => 'valid_extension',
					'label'              => 'Valid extension',
					'description'        => 'A test rule.',
					'supportedFields'    => array( 'text' ),
					'singleton'          => false,
					'mandatory'          => static fn(): bool => false,
					'parameterSchema'    => array(
						'properties'           => array(),
						'required'             => array(),
						'additionalProperties' => false,
					),
					'compiler'           => 'valid_extension',
					'defaultMessage'     => static fn(): string => 'Extension failed.',
					'editor'             => array(
						'group'      => 'custom',
						'parameters' => array(),
					),
				);
				$definitions['wrong-key']       = array_replace( $definitions['valid_extension'], array( 'type' => 'other-key' ) );
				$definitions['unsafe_metadata'] = array_replace(
					$definitions['valid_extension'],
					array(
						'type'   => 'unsafe_metadata',
						'editor' => array( 'callback' => static fn() => null ),
					)
				);
				$definitions['bad_schema'] = array_replace(
					$definitions['valid_extension'],
					array(
						'type'            => 'bad_schema',
						'parameterSchema' => array( 'properties' => array() ),
					)
				);
				$definitions['unsafe_integer_schema'] = array_replace(
					$definitions['valid_extension'],
					array(
						'type'            => 'unsafe_integer_schema',
						'parameterSchema' => array(
							'properties'           => array(
								'value' => array(
									'type'    => 'integer',
									'minimum' => 0,
									'maximum' => PHP_INT_MAX,
								),
							),
							'required'             => array( 'value' ),
							'additionalProperties' => false,
						),
					)
				);
				$definitions['bad_discriminator_schema'] = array_replace(
					$definitions['valid_extension'],
					array(
						'type'            => 'bad_discriminator_schema',
						'parameterSchema' => array(
							'properties'           => array(
								'mode' => array(
									'type'   => 'boolean',
									'coerce' => 'php_boolean',
									'enum'   => array( 'false', 'true' ),
								),
							),
							'required'             => array( 'mode' ),
							'additionalProperties' => false,
							'discriminator'        => array(
								'property' => 'mode',
								'mapping'  => array(
									'false' => array(
										'properties' => array(),
										'required'   => array(),
									),
									'true'  => array(
										'properties' => array(),
										'required'   => array(),
									),
								),
							),
						),
					)
				);
				$definitions['bad_callback'] = array_replace(
					$definitions['valid_extension'],
					array(
						'type'           => 'bad_callback',
						'defaultMessage' => 'Not callable',
					)
				);

				return $definitions;
			}
		);

		$registry = $this->registry();

		$this->assertArrayHasKey( 'valid_extension', $registry->all() );
		$this->assertArrayNotHasKey( 'wrong-key', $registry->all() );
		$this->assertArrayNotHasKey( 'unsafe_metadata', $registry->all() );
		$this->assertArrayNotHasKey( 'bad_schema', $registry->all() );
		$this->assertArrayNotHasKey( 'unsafe_integer_schema', $registry->all() );
		$this->assertArrayNotHasKey( 'bad_discriminator_schema', $registry->all() );
		$this->assertArrayNotHasKey( 'bad_callback', $registry->all() );
	}

	public function test_malformed_parameter_schemas_are_omitted_without_throwing(): void {
		$object_default_schema = array(
			'properties'           => array(
				'value' => array(
					'type'    => 'boolean',
					'coerce'  => 'php_boolean',
					'default' => new stdClass(),
				),
			),
			'required'             => array(),
			'additionalProperties' => false,
		);
		$this->assertFalse( Validation_Parameter_Schema::is_valid( $object_default_schema ) );

		add_filter(
			'pwforms_validation_rule_definitions',
			static function ( array $definitions ) use ( $object_default_schema ): array {
				$template = $definitions['required'];
				$schemas  = array(
					'bad_top_required'    => array(
						'properties'           => array(),
						'required'             => array( new stdClass() ),
						'additionalProperties' => false,
					),
					'bad_branch_required' => array(
						'properties'           => array(
							'mode' => array(
								'type'    => 'string',
								'enum'    => array( 'fixed' ),
								'default' => 'fixed',
							),
						),
						'required'             => array(),
						'additionalProperties' => false,
						'discriminator'        => array(
							'property' => 'mode',
							'mapping'  => array(
								'fixed' => array(
									'properties' => array(),
									'required'   => array( new stdClass() ),
								),
							),
						),
					),
					'bad_boolean_keyword' => array(
						'properties'           => array(
							'value' => array(
								'type'   => 'boolean',
								'format' => 'date',
							),
						),
						'required'             => array( 'value' ),
						'additionalProperties' => false,
					),
					'bad_integer_keyword' => array(
						'properties'           => array(
							'value' => array(
								'type'    => 'integer',
								'minimum' => 0,
								'maximum' => 10,
								'trim'    => true,
							),
						),
						'required'             => array( 'value' ),
						'additionalProperties' => false,
					),
					'bad_string_keyword'  => array(
						'properties'           => array(
							'value' => array(
								'type'   => 'string',
								'coerce' => 'digit_string',
							),
						),
						'required'             => array( 'value' ),
						'additionalProperties' => false,
					),
					'bad_default'         => array(
						'properties'           => array(
							'value' => array(
								'type'    => 'integer',
								'minimum' => 0,
								'maximum' => 10,
								'default' => 11,
							),
						),
						'required'             => array(),
						'additionalProperties' => false,
					),
					'bad_string_default'  => array(
						'properties'           => array(
							'value' => array(
								'type'    => 'string',
								'format'  => 'date',
								'default' => 'tomorrow',
							),
						),
						'required'             => array(),
						'additionalProperties' => false,
					),
					'bad_object_default'  => $object_default_schema,
				);

				foreach ( $schemas as $type => $schema ) {
					$definition                    = $template;
					$definition['type']            = $type;
					$definition['label']           = $type;
					$definition['compiler']        = $type;
					$definition['parameterSchema'] = $schema;
					$definitions[ $type ]          = $definition;
				}

				return $definitions;
			}
		);

		$definitions = $this->registry()->all();

		$this->assertArrayHasKey( 'required', $definitions );
		$this->assertArrayNotHasKey( 'bad_top_required', $definitions );
		$this->assertArrayNotHasKey( 'bad_branch_required', $definitions );
		$this->assertArrayNotHasKey( 'bad_boolean_keyword', $definitions );
		$this->assertArrayNotHasKey( 'bad_integer_keyword', $definitions );
		$this->assertArrayNotHasKey( 'bad_string_keyword', $definitions );
		$this->assertArrayNotHasKey( 'bad_default', $definitions );
		$this->assertArrayNotHasKey( 'bad_string_default', $definitions );
		$this->assertArrayNotHasKey( 'bad_object_default', $definitions );
	}

	public function test_editor_definitions_are_frozen_and_json_safe(): void {
		add_filter(
			'pwforms_validation_rule_definitions',
			static function ( array $definitions ): array {
				$definitions['long_default'] = array(
					'type'               => 'long_default',
					'label'              => 'Long default',
					'description'        => 'Tests the localized default-message limit.',
					'supportedFields'    => array( 'text' ),
					'singleton'          => true,
					'mandatory'          => static fn(): bool => false,
					'parameterSchema'    => array(
						'properties'           => array(),
						'required'             => array(),
						'additionalProperties' => false,
					),
					'compiler'           => 'long_default',
					'defaultMessage'     => static fn(): string => '<b>' . str_repeat( 'é', 600 ) . '</b>',
					'editor'             => array(
						'group'      => 'standard',
						'parameters' => array(),
					),
				);

				return $definitions;
			}
		);

		$registry    = $this->registry();
		$definitions = $registry->editor_definitions();

		$this->assertSame( 'required', $definitions['required']['type'] );
		$this->assertSame( 'required', $definitions['required']['compiler'] );
		$this->assertSame( 'This field is required.', $definitions['required']['defaultMessage'] );
		$this->assertArrayNotHasKey( 'sanitizeParameters', $definitions['required'] );
		$this->assertNotFalse( wp_json_encode( $definitions ) );
		$this->assertSame( 500, mb_strlen( $definitions['long_default']['defaultMessage'], 'UTF-8' ) );
		$this->assertStringNotContainsString( '<b>', $definitions['long_default']['defaultMessage'] );

		$copy                               = $definitions;
		$copy['required']['defaultMessage'] = 'Changed';
		$this->assertSame( 'This field is required.', $registry->editor_definitions()['required']['defaultMessage'] );
	}

	public function test_freeze_defers_editor_definitions_until_requested(): void {
		$default_message_calls = 0;
		$mandatory_calls       = 0;

		add_filter(
			'pwforms_validation_rule_definitions',
			static function ( array $definitions ) use ( &$default_message_calls, &$mandatory_calls ): array {
				$definitions['lazy_singleton'] = array(
					'type'               => 'lazy_singleton',
					'label'              => 'Lazy Singleton',
					'description'        => 'Checks deferred editor definition compilation.',
					'supportedFields'    => array( 'text', 'email' ),
					'singleton'          => true,
					'mandatory'          => static function () use ( &$mandatory_calls ): bool {
						++$mandatory_calls;
						return false;
					},
					'parameterSchema'    => array(
						'properties'           => array(),
						'required'             => array(),
						'additionalProperties' => false,
					),
					'compiler'           => 'lazy_singleton',
					'defaultMessage'     => static function () use ( &$default_message_calls ): string {
						++$default_message_calls;
						return 'Lazy default message.';
					},
					'editor'             => array(
						'group'      => 'custom',
						'parameters' => array(),
					),
				);

				return $definitions;
			}
		);

		$registry = $this->registry();
		$this->assertSame( 0, $default_message_calls );
		$this->assertSame( 0, $mandatory_calls );
		$this->assertArrayHasKey( 'lazy_singleton', $registry->all() );

		$defs = $registry->editor_definitions();
		$this->assertArrayHasKey( 'lazy_singleton', $defs );
		$this->assertSame( 1, $default_message_calls );
		$this->assertSame( 2, $mandatory_calls );

		$registry->editor_definitions();
		$this->assertSame( 1, $default_message_calls );
	}

	private function registry(): Validation_Rule_Registry {
		$registry = new Validation_Rule_Registry();
		$registry->freeze();

		return $registry;
	}

	private function schema(): Validation_Rule_Schema {
		return new Validation_Rule_Schema( $this->registry() );
	}

	/** @return array<string, array<int, array<string, mixed>>> */
	private function normalization_fixture(): array {
		$fixture = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/validation-rule-normalization.json' ), true );
		$this->assertIsArray( $fixture );

		return $fixture;
	}

	/**
	 * @param array<int, string> $supported_fields Supported field types.
	 * @return array<string, mixed>
	 */
	private function extension_definition( string $type, array $supported_fields, callable $mandatory, bool $singleton = true ): array {
		return array(
			'type'               => $type,
			'label'              => $type,
			'description'        => 'Regression fixture.',
			'supportedFields'    => $supported_fields,
			'singleton'          => $singleton,
			'mandatory'          => $mandatory,
			'parameterSchema'    => array(
				'properties'           => array(),
				'required'             => array(),
				'additionalProperties' => false,
			),
			'compiler'           => $type,
			'defaultMessage'     => static fn(): string => 'Invalid.',
			'editor'             => array(
				'group'      => 'mandatory',
				'parameters' => array(),
			),
		);
	}

	/** @return array<string, mixed> */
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
