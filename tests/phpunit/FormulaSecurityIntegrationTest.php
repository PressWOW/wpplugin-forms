<?php
/**
 * Formula security boundary integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Formulas\Formula_Engine;
use PressWOW\Forms\Services\Formulas\Formula_Persistence_Validator;
use PressWOW\Forms\Services\Formulas\Formula_Source_Catalog;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;
use PressWOW\Forms\Services\Formulas\Template_Resolver;
use PressWOW\Forms\Services\Submission_Service;

final class FormulaSecurityIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( 'pre_wp_mail' );
		remove_all_actions( 'pwforms_submission_stored' );
		parent::tear_down();
	}

	/**
	 * @dataProvider inert_payload_provider
	 */
	public function test_formula_values_remain_inert_scalar_data( string $payload ): void {
		$result = ( new Formula_Engine() )->evaluate( '%payload%', array( 'payload' => $payload ) );

		$this->assertTrue( $result->success );
		$this->assertSame( $payload, $result->value );
		$this->assertSame( 'string', $result->type );
	}

	/** @return iterable<string, array{string}> */
	public function inert_payload_provider(): iterable {
		yield 'script element' => array( '<script>alert(1)</script>' );
		yield 'closing script' => array( '</script><script>alert(1)</script>' );
		yield 'HTML entities' => array( '&lt;img src=x onerror=alert(1)&gt;' );
		yield 'attribute and event text' => array( '" autofocus onfocus="alert(1)' );
		yield 'carriage return and line feed data' => array( "safe\r\nBcc: attacker@example.org" );
		yield 'spreadsheet equals' => array( '=HYPERLINK("https://attacker.invalid")' );
		yield 'spreadsheet plus' => array( '+SUM(1,1)' );
		yield 'spreadsheet minus' => array( '-2+3' );
		yield 'spreadsheet at sign' => array( '@SUM(1,1)' );
	}

	public function test_source_validation_rejects_exact_unsafe_bytes_and_accepts_whitespace(): void {
		$validator = new Formula_Source_Validator();

		$this->assertSame( "1\r\n+\r\n2", $validator->validate_expression( "1\r\n+\r\n2" )->value );
		$this->assertSame( 'formula_invalid_source', $validator->validate_expression( "1\0+2" )->error );
		$this->assertSame( 'formula_invalid_source', $validator->validate_expression( "1\x1F+2" )->error );
		$this->assertSame( 'formula_invalid_source', $validator->validate_expression( "1\xC2\x9F+2" )->error );
		$this->assertSame( 'formula_invalid_source', $validator->validate_expression( "\xED\xA0\x80" )->error );
	}

	public function test_prototype_browser_and_php_global_names_are_not_ambient_variables(): void {
		$engine = new Formula_Engine();

		foreach ( array( '__proto__', 'prototype', 'constructor', 'window', 'document', 'globalThis', 'GLOBALS', '_SERVER' ) as $identifier ) {
			$this->assertSame(
				'formula_unknown_variable',
				$engine->evaluate( '%' . $identifier . '%', array() )->error,
				$identifier
			);
		}
	}

	public function test_parser_and_evaluator_enforce_all_resource_boundaries(): void {
		$engine = new Formula_Engine();

		$this->assertSame( 'formula_source_too_long', $engine->evaluate( str_repeat( '1', 4097 ) )->error );
		$this->assertSame(
			'formula_nesting_too_deep',
			$engine->evaluate( str_repeat( '(', 33 ) . '1' . str_repeat( ')', 33 ) )->error
		);
		$this->assertSame(
			'formula_too_many_arguments',
			$engine->evaluate( 'sum(' . implode( ',', array_fill( 0, 51, '1' ) ) . ')' )->error
		);
		$this->assertSame(
			'formula_output_too_long',
			$engine->evaluate( '%large% + %large%', array( 'large' => str_repeat( 'x', 60000 ) ) )->error
		);
	}

	public function test_schema_json_and_control_markup_escape_formula_results_for_their_contexts(): void {
		global $wpdb;

		$source  = '="</script><img src=x onerror=alert(1)> & \'single\' \\"double\\""';
		$content = '<!-- wp:pwforms/textfield ' . wp_json_encode(
			array(
				'fieldKey'     => 'unsafe',
				'label'        => 'Unsafe',
				'defaultValue' => $source,
			)
		) . ' /-->';
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $form_id ), array( '%s' ), array( '%d' ) );
		clean_post_cache( $form_id );

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );

		$this->assertStringContainsString( '&lt;/script&gt;&lt;img src=x onerror=alert(1)&gt; &amp; &#039;single&#039; &quot;double&quot;', $html );
		$this->assertStringNotContainsString( '</script><img src=x onerror=alert(1)>', $html );
		$this->assertStringContainsString( '\\u003C\\/script\\u003E', $html );
		$this->assertStringContainsString( '\\u0026', $html );
		$this->assertStringContainsString( '\\u0027single\\u0027', $html );
		$this->assertStringContainsString( '\\u0022double\\u0022', $html );
		$this->assertSame( 1, substr_count( $html, 'data-pwforms-schema' ) );
	}

	public function test_direct_database_invalid_source_is_blank_at_runtime_not_rewritten_into_markup(): void {
		global $wpdb;

		$content = '<!-- wp:pwforms/textfield ' . wp_json_encode(
			array(
				'fieldKey'     => 'invalid',
				'label'        => 'Invalid',
				'defaultValue' => "='safe\0unsafe'",
			)
		) . ' /-->';
		$form_id = self::factory()->post->create(
			array(
				'post_type'   => Form_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $form_id ), array( '%s' ), array( '%d' ) );
		clean_post_cache( $form_id );

		$parser = new Form_Schema_Parser();
		$schema = $parser->parse_form( $form_id );
		$html   = ( new Form_Renderer( $parser ) )->render( $form_id );

		$this->assertSame( 'formula_invalid_source', $schema['invalid']['formulaError'] );
		$this->assertSame( '', $schema['invalid']['defaultValue'] );
		$this->assertStringNotContainsString( "\0", $html );
		$this->assertStringNotContainsString( 'safeunsafe', $html );
		$this->assertSame( 'formula_invalid_source', ( new Template_Resolver() )->resolve( "Value: (='safe\0unsafe')", array() )->code );
	}

	public function test_rest_persistence_rejects_invalid_field_and_action_sources(): void {
		$validator = new Formula_Persistence_Validator();
		$request   = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form' );
		$request->set_param(
			'content',
			array(
				'raw' => '<!-- wp:pwforms/textfield ' . wp_json_encode(
					array(
						'defaultValue' => "='unsafe\0source'",
					)
				) . ' /-->',
			)
		);
		$result = $validator->validate_request( (object) array(), $request );
		$this->assertWPError( $result );
		$this->assertSame( 'formula_invalid_source', $result->get_error_code() );

		$request = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form' );
		$request->set_param(
			'meta',
			array(
				Meta_Keys::ACTIONS => array(
					array(
						'type'     => 'webhook',
						'settings' => array(
							'url'     => 'https://hooks.example.org/(=%Name%)',
							'headers' => array(
								array(
									'key'   => 'X-Test',
									'value' => "(=%Name%)\0",
								),
							),
							'body'    => '',
						),
					),
				),
			)
		);
		$result = $validator->validate_request( (object) array(), $request );
		$this->assertWPError( $result );
		$this->assertSame( 'formula_invalid_source', $result->get_error_code() );
	}

	public function test_content_only_rest_update_rejects_an_unsafe_stored_action_source(): void {
		global $wpdb;

		$form_id        = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"message","label":"Message"} /-->',
			)
		);
		$unsafe_actions = array(
			array(
				'type'        => 'email',
				'requirement' => '=true' . chr( 1 ),
				'settings'    => array(),
			),
		);
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $form_id,
				'meta_key'   => Meta_Keys::ACTIONS,
				'meta_value' => maybe_serialize( $unsafe_actions ),
			),
			array( '%d', '%s', '%s' )
		);
		wp_cache_delete( $form_id, 'post_meta' );

		$request = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form/' . $form_id );
		$request->set_param( 'id', $form_id );
		$request->set_param(
			'content',
			array( 'raw' => '<!-- wp:pwforms/textfield {"fieldKey":"message","label":"Renamed"} /-->' )
		);
		$stored_actions = get_post_meta( $form_id, Meta_Keys::ACTIONS, true );
		$this->assertSame( $form_id, absint( $request['id'] ?? 0 ) );
		$this->assertSame( '=true' . chr( 1 ), $stored_actions[0]['requirement'] );

		$result = ( new Formula_Persistence_Validator() )->validate_request( (object) array(), $request );

		$this->assertWPError( $result );
		$this->assertSame( 'formula_invalid_source', $result->get_error_code() );
	}

	public function test_rest_persistence_rejects_every_catalogued_formula_source(): void {
		$definitions = array(
			'fixture' => array(
				'controls' => array(
					array(
						'key'      => 'template',
						'type'     => 'text',
						'formulas' => true,
					),
					array(
						'key'      => 'rows',
						'type'     => 'key_value',
						'formulas' => true,
					),
				),
			),
		);
		$validator   = new Formula_Persistence_Validator(
			catalog: new Formula_Source_Catalog( action_definitions: $definitions )
		);
		$unsafe      = '=true' . chr( 1 );
		$block_cases = array(
			'field visibility'           => array(
				'blockName'    => 'pwforms/textfield',
				'attrs'        => array( 'visibilityCondition' => $unsafe ),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			),
			'page visibility'            => array(
				'blockName'    => 'pwforms/page',
				'attrs'        => array( 'visibilityCondition' => $unsafe ),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			),
			'Core block visibility'      => array(
				'blockName'    => 'core/group',
				'attrs'        => array( 'visibilityCondition' => $unsafe ),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			),
			'custom validation'          => array(
				'blockName'    => 'pwforms/textfield',
				'attrs'        => array(
					'validationRules' => array(
						array(
							'type'       => 'custom_formula',
							'parameters' => array( 'formula' => $unsafe ),
						),
					),
				),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			),
			'nested temporal validation' => array(
				'blockName'    => 'pwforms/textfield',
				'attrs'        => array(
					'validationRules' => array(
						array(
							'type'       => 'minimum_date',
							'parameters' => array(
								'mode'    => 'formula',
								'formula' => $unsafe,
							),
						),
					),
				),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			),
		);

		foreach ( $block_cases as $label => $block ) {
			$request = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form' );
			$request->set_param( 'content', array( 'raw' => serialize_block( $block ) ) );
			$result = $validator->validate_request( (object) array(), $request );
			$this->assertWPError( $result, $label );
			$this->assertSame( 'formula_invalid_source', $result->get_error_code(), $label );
		}

		$action_cases = array(
			'requirement'                => array(
				'type'        => 'fixture',
				'requirement' => $unsafe,
				'settings'    => array(),
			),
			'declared text setting'      => array(
				'type'        => 'fixture',
				'requirement' => '',
				'settings'    => array( 'template' => 'Value: (=' . "true\x01" . ')' ),
			),
			'declared key/value setting' => array(
				'type'        => 'fixture',
				'requirement' => '',
				'settings'    => array(
					'rows' => array(
						array(
							'key'   => 'Header',
							'value' => 'Value: (=' . "true\x01" . ')',
						),
					),
				),
			),
		);

		foreach ( $action_cases as $label => $action ) {
			$request = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form' );
			$request->set_param( 'meta', array( Meta_Keys::ACTIONS => array( $action ) ) );
			$result = $validator->validate_request( (object) array(), $request );
			$this->assertWPError( $result, $label );
			$this->assertSame( 'formula_invalid_source', $result->get_error_code(), $label );
		}
	}

	public function test_submission_recalculates_choice_defaults_by_value_then_label_and_rejects_unmatched_required_results(): void {
		foreach ( array( 'pro', 'Professional' ) as $source ) {
			$form_id = $this->create_choice_form( false );
			$stored  = array();
			add_action(
				'pwforms_submission_stored',
				static function ( int $submission_id, int $stored_form_id, array $payload ) use ( $form_id, &$stored ): void {
					unset( $submission_id );
					if ( $stored_form_id === $form_id ) {
						$stored = $payload;
					}
				},
				10,
				3
			);
			add_filter( 'pre_wp_mail', '__return_true' );

			$result = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
				$form_id,
				array(
					'source'   => $source,
					'radio'    => 'attacker-controlled',
					'dropdown' => 'attacker-controlled',
				),
				'https://example.org/source/'
			);

			$this->assertIsArray( $result );
			$this->assertTrue( $result['success'] );
			$this->assertSame( 'pro', $stored['radio'] );
			$this->assertSame( 'pro', $stored['dropdown'] );
			remove_all_actions( 'pwforms_submission_stored' );
			remove_all_filters( 'pre_wp_mail' );
		}

		$form_id = $this->create_choice_form( true );
		$result  = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array(
				'source'   => 'unmatched',
				'radio'    => 'attacker-controlled',
				'dropdown' => 'attacker-controlled',
			),
			'https://example.org/source/'
		);

		$this->assertWPError( $result );
		$this->assertSame( 'pwforms_validation_failed', $result->get_error_code() );
		$this->assertArrayHasKey( 'radio', $result->get_error_data()['field_errors'] );
		$this->assertArrayHasKey( 'dropdown', $result->get_error_data()['field_errors'] );
	}

	public function test_touched_calculated_choices_preserve_normalized_visitor_values(): void {
		$form_id = $this->create_choice_form( true );
		$stored  = array();
		add_action(
			'pwforms_submission_stored',
			static function ( int $submission_id, int $stored_form_id, array $payload ) use ( $form_id, &$stored ): void {
				unset( $submission_id );
				if ( $stored_form_id === $form_id ) {
					$stored = $payload;
				}
			},
			10,
			3
		);
		add_filter( 'pre_wp_mail', '__return_true' );

		$result  = ( new Submission_Service( new Form_Schema_Parser(), new Email_Service() ) )->submit(
			$form_id,
			array(
				// The formulas would resolve to an invalid choice. Touched calculated
				// fields instead preserve valid, normalized visitor selections.
				'source'   => 'unmatched',
				'radio'    => 'pro',
				'dropdown' => 'pro',
			),
			'https://example.org/source/',
			0,
			'',
			array( 'radio', 'dropdown' )
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'pro', $stored['radio'] );
		$this->assertSame( 'pro', $stored['dropdown'] );
		remove_all_actions( 'pwforms_submission_stored' );
		remove_all_filters( 'pre_wp_mail' );
	}

	private function create_choice_form( bool $required ): int {
		$options = array(
			array(
				'value' => 'pro',
				'label' => 'Professional',
			),
		);
		$content = '<!-- wp:pwforms/textfield ' . wp_json_encode(
			array(
				'fieldKey' => 'source',
				'label'    => 'Source',
			)
		) . ' /-->';
		foreach ( array(
			'radio-buttons' => 'radio',
			'dropdown'      => 'dropdown',
		) as $block => $key ) {
			$content .= '<!-- wp:pwforms/' . $block . ' ' . wp_json_encode(
				array(
					'fieldKey'        => $key,
					'label'           => ucfirst( $key ),
					'defaultValue'    => '=%source%',
					'options'         => $options,
					'validationRules' => $required
						? array(
							array(
								'id'          => '00000000-0000-4000-8000-000000000301',
								'type'        => 'required',
								'parameters'  => array(),
								'messageMode' => 'default',
								'message'     => '',
							),
						)
						: array(),
				)
			) . ' /-->';
		}
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Formula choice security',
				'post_content' => wp_slash( $content ),
			)
		);
		update_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, 'editor@example.org' );
		return $form_id;
	}
}
