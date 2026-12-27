<?php
/**
 * Formula-template and persistence-boundary tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Field_Bag;
use PressWOW\Forms\Services\Actions\Action_Definition_Validator;
use PressWOW\Forms\Services\Formulas\Formula_Engine;
use PressWOW\Forms\Services\Formulas\Formula_Persistence_Validator;
use PressWOW\Forms\Services\Formulas\Formula_Reference_Canonicalizer;
use PressWOW\Forms\Services\Formulas\Formula_Source_Catalog;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;
use PressWOW\Forms\Services\Formulas\Template_Resolver;
use PressWOW\Forms\Services\Submission_Details;

final class FormulaTemplateIntegrationTest extends WP_UnitTestCase {

	/**
	 * @dataProvider shared_template_provider
	 *
	 * @param array<string, mixed> $fixture Shared fixture.
	 */
	public function test_shared_template_fixture( array $fixture ): void {
		$encode = true === ( $fixture['options']['encode'] ?? false );
		$strict = true === ( $fixture['options']['strictReferences'] ?? false );
		$result = ( new Template_Resolver() )->resolve(
			self::fixture_source( $fixture ),
			self::fixture_variables( $fixture ),
			array(),
			$encode,
			$encode,
			true,
			$strict
		);
		$this->assertSame( $fixture['expected']['success'], $result->success, $fixture['name'] );
		$this->assertSame( $fixture['expected']['value'], $result->value, $fixture['name'] );
		$this->assertSame( $fixture['expected']['error'], $result->code, $fixture['name'] );
		$this->assertSame( $fixture['expected']['dependencies'], $result->dependencies, $fixture['name'] );
	}

	public function test_resolves_literal_placeholders_and_multiple_formula_segments_once(): void {
		$result = ( new Template_Resolver() )->resolve(
			'Hello %Name%: (=toUpper(%Company%)) (=round(%Amount%, 1))',
			array(
				'name'    => 'Ada',
				'company' => 'Acme',
				'amount'  => '2.25',
			),
			array(
				'name'    => 'Name',
				'company' => 'Company',
				'amount'  => 'Amount',
			)
		);

		$this->assertTrue( $result->success );
		$this->assertSame( 'Hello Ada: ACME 2.3', $result->value );
		$this->assertSame( array( 'name', 'company', 'amount' ), $result->dependencies );
	}

	public function test_formula_output_is_not_reparsed_and_percent_octets_remain_literal(): void {
		$result = ( new Template_Resolver() )->resolve(
			'https://example.test/a%20b?q=(=%payload%)',
			array(
				'payload' => '%name% (=1 + 2)',
				'name'    => 'Ada',
			),
			array(),
			true,
			true
		);

		$this->assertTrue( $result->success );
		$this->assertSame( 'https://example.test/a%20b?q=%25name%25%20%28%3D1%20%2B%202%29', $result->value );
	}

	public function test_action_templates_treat_leading_equals_as_literal_text(): void {
		$result = ( new Action_Context( 1, 2, array( 'quantity' => '3' ), array(), '' ) )->resolve_template( '=%quantity% * 2' );
		$this->assertTrue( $result->success );
		$this->assertSame( '=3 * 2', $result->value );
	}

	public function test_action_context_reuses_its_injected_template_runtime_across_field_snapshots(): void {
		$engine   = new Formula_Engine();
		$resolver = new Template_Resolver( $engine, new Formula_Source_Validator() );
		$context  = new Action_Context( 1, 2, array( 'quantity' => '3' ), array(), '', null, $resolver );

		$this->assertSame( 'Double: 6', $context->resolve_template( 'Double: (=%quantity% * 2)' )->value );
		$updated = $context->with_fields( Field_Bag::from_maps( array( 'quantity' => '4' ), array() ) );
		$this->assertSame( 'Double: 8', $updated->resolve_template( 'Double: (=%quantity% * 2)' )->value );

		$property = new ReflectionProperty( $engine, 'parse_cache' );
		$this->assertCount( 1, $property->getValue( $engine ) );
	}

	public function test_hex_leading_known_placeholder_is_not_misclassified_as_percent_octet(): void {
		$result = ( new Template_Resolver() )->resolve( '%Ada%', array( 'ada' => 'Lovelace' ) );
		$this->assertTrue( $result->success );
		$this->assertSame( 'Lovelace', $result->value );
		$this->assertSame( array( 'ada' ), $result->dependencies );
	}

	public function test_plain_duplicate_label_uses_legacy_first_match_and_canonical_dependency(): void {
		$result = ( new Template_Resolver() )->resolve(
			'%Price%',
			array(
				'first-price'  => '10',
				'second-price' => '20',
			),
			array(
				'first-price'  => 'Price',
				'second-price' => 'Price',
			)
		);
		$this->assertTrue( $result->success );
		$this->assertSame( '10', $result->value );
		$this->assertSame( array( 'first-price' ), $result->dependencies );
	}

	public function test_action_context_resolves_submission_details_with_reserved_precedence(): void {
		update_option( 'date_format', 'j F Y' );
		update_option( 'time_format', 'H:i' );
		$details = new Submission_Details( 'https://example.org/contact/', '2026-07-18 14:35:00', 'Contact' );
		$context = new Action_Context(
			1,
			2,
			array(
				'source-url' => 'Submitted source field',
				'name'       => 'Ada',
			),
			array(
				'source-url' => 'Source URL',
				'name'       => 'Name',
			),
			$details->source_url,
			$details
		);

		$plain = $context->resolve_template( '%source-url%|%Page Title%|%page URL%|%Source URL%|%Submission Date%|%Submission Time%' );
		$this->assertTrue( $plain->success );
		$this->assertSame( 'Submitted source field|Contact|https://example.org/contact/|https://example.org/contact/|18 July 2026|14:35', $plain->value );
		$this->assertSame( array( 'source-url', 'Page Title', 'Page URL', 'Source URL', 'Submission Date', 'Submission Time' ), $plain->dependencies );
		$this->assertSame(
			array( 'Page Title', 'Page URL', 'Source URL', 'Submission Date', 'Submission Time' ),
			array_keys( $details->variables() )
		);
		$this->assertSame( '18 July 2026 14:35', $details->display_rows()[2]['value'] );
		$this->assertSame( $details->source_url, $details->display_rows()[1]['url'] );

		$formula = $context->resolve_template( '(=%source-url%)|Companion: (=toUpper(%Source URL%))|Date: (=%Submission Date%)|Time: (=%Submission Time%)' );
		$this->assertTrue( $formula->success );
		$this->assertSame( 'Submitted source field|Companion: HTTPS://EXAMPLE.ORG/CONTACT/|Date: 18 July 2026|Time: 14:35', $formula->value );
		$this->assertSame( array( 'source-url', 'Source URL', 'Submission Date', 'Submission Time' ), $formula->dependencies );
		$this->assertSame( array( 'source-url', 'name' ), array_keys( $context->payload ) );
	}

	public function test_exact_submitted_key_wins_over_reserved_submission_detail_identifier(): void {
		$details = new Submission_Details( 'https://example.org/detail/', '2026-07-18 14:35:00' );
		$context = new Action_Context(
			1,
			2,
			array( 'Source URL' => 'Exact submitted key' ),
			array( 'Source URL' => 'Anything' ),
			$details->source_url,
			$details
		);

		$result = $context->resolve_template( '%Source URL%|(=%Source URL%)' );
		$this->assertTrue( $result->success );
		$this->assertSame( 'Exact submitted key|Exact submitted key', $result->value );
		$this->assertSame( array( 'Source URL' ), $result->dependencies );
	}

	public function test_plain_nbsp_wrapped_identifier_keeps_legacy_ascii_trim_behavior(): void {
		$identifier = "\u{00A0}Name\u{00A0}";
		$result     = ( new Template_Resolver() )->resolve(
			'%' . $identifier . '%',
			array( 'name' => 'Ada' ),
			array( 'name' => 'Name' )
		);
		$this->assertTrue( $result->success );
		$this->assertSame( '', $result->value );
		$this->assertSame( array( $identifier ), $result->dependencies );
		$this->assertNotContains( 'name', $result->dependencies );
	}

	public function test_invalid_formula_fails_with_stable_code(): void {
		$result = ( new Action_Context( 1, 2, array(), array(), '' ) )->resolve_template( 'Value: (=unknown(1))' );

		$this->assertFalse( $result->success );
		$this->assertSame( 'formula_unknown_function', $result->code );
	}

	public function test_templates_reject_validation_clock_functions_during_inspection(): void {
		$result = ( new Template_Resolver() )->resolve( 'Sent: (=today())', array() );

		$this->assertFalse( $result->success );
		$this->assertSame( 'formula_unknown_function', $result->code );
	}

	public function test_formula_numbers_use_shared_canonical_serialization(): void {
		$result = ( new Template_Resolver() )->resolve( 'Value: (=1 / 10000000)', array() );
		$this->assertTrue( $result->success );
		$this->assertSame( 'Value: 1e-7', $result->value );
	}

	public function test_definition_allows_formulas_only_on_supported_value_controls(): void {
		$valid = Action_Definition_Validator::normalize(
			array(
				'label'    => 'Fixture',
				'controls' => array(
					array(
						'key'      => 'text',
						'type'     => 'text',
						'label'    => 'Text',
						'formulas' => true,
					),
					array(
						'key'      => 'rows',
						'type'     => 'key_value',
						'label'    => 'Rows',
						'formulas' => true,
					),
				),
			)
		);
		$this->assertIsArray( $valid );

		$invalid = Action_Definition_Validator::normalize(
			array(
				'label'    => 'Fixture',
				'controls' => array(
					array(
						'key'      => 'toggle',
						'type'     => 'toggle',
						'label'    => 'Toggle',
						'formulas' => true,
					),
				),
			)
		);
		$this->assertNull( $invalid );
	}

	public function test_rest_boundary_rejects_unsafe_action_formula_source_without_rewriting(): void {
		$request = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form' );
		$request->set_param(
			'meta',
			array(
				Meta_Keys::ACTIONS => array(
					array(
						'type'     => 'email',
						'settings' => array(
							'to'      => "(=%Email%)\0",
							'subject' => '',
						),
					),
				),
			)
		);

		$result = ( new Formula_Persistence_Validator() )->validate_request( (object) array(), $request );
		$this->assertWPError( $result );
		$this->assertSame( 'formula_invalid_source', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	public function test_reference_canonicalizer_rewrites_every_catalogued_label_and_preserves_unknown_text(): void {
		$catalog = new Formula_Source_Catalog(
			action_definitions: array(
				'fixture' => array(
					'controls' => array(
						array(
							'key'      => 'template',
							'type'     => 'text',
							'formulas' => true,
						),
					),
				),
			)
		);
		$blocks  = array(
			$this->parsed_leaf(
				'pwforms/textfield',
				array(
					'fieldKey' => 'source-amount',
					'label'    => 'Source amount',
				)
			),
			$this->parsed_leaf(
				'pwforms/textfield',
				array(
					'fieldKey'            => 'total',
					'label'               => 'Total',
					'defaultValue'        => '=%Source amount% + %Unknown literal%',
					'visibilityCondition' => '=%Source amount% > 0',
					'validationRules'     => array(
						array(
							'type'       => 'custom_formula',
							'parameters' => array( 'formula' => '=%Source amount% > 0' ),
						),
					),
				)
			),
		);
		$actions = array(
			array(
				'type'        => 'fixture',
				'requirement' => '=%Source amount% > 0',
				'settings'    => array( 'template' => 'Amount: (=%Source amount%) / %Unknown literal%' ),
			),
		);

		( new Formula_Reference_Canonicalizer( $catalog ) )->canonicalize( $blocks, $actions );

		$this->assertSame( '=%source-amount% + %Unknown literal%', $blocks[1]['attrs']['defaultValue'] );
		$this->assertSame( '=%source-amount% > 0', $blocks[1]['attrs']['visibilityCondition'] );
		$this->assertSame( '=%source-amount% > 0', $blocks[1]['attrs']['validationRules'][0]['parameters']['formula'] );
		$this->assertSame( '=%source-amount% > 0', $actions[0]['requirement'] );
		$this->assertSame( 'Amount: (=%source-amount%) / %Unknown literal%', $actions[0]['settings']['template'] );
	}

	public function test_update_canonicalization_uses_previous_schema_before_rename_or_duplicate_insertion(): void {
		$catalog   = new Formula_Source_Catalog();
		$previous  = array(
			$this->parsed_leaf(
				'pwforms/textfield',
				array(
					'fieldKey' => 'original-amount',
					'label'    => 'Amount',
				)
			),
			$this->parsed_leaf(
				'pwforms/textfield',
				array(
					'fieldKey'     => 'total',
					'label'        => 'Total',
					'defaultValue' => '=%Amount% + 1',
				)
			),
		);
		$renamed   = array(
			$this->parsed_leaf(
				'pwforms/textfield',
				array(
					'fieldKey' => 'original-amount',
					'label'    => 'Renamed amount',
				)
			),
			$this->parsed_leaf(
				'pwforms/textfield',
				array(
					'fieldKey'     => 'total',
					'label'        => 'Total',
					'defaultValue' => '=%Amount% + 1',
				)
			),
		);
		$duplicate = array(
			$this->parsed_leaf(
				'pwforms/textfield',
				array(
					'fieldKey' => 'original-amount',
					'label'    => 'Amount',
				)
			),
			$this->parsed_leaf(
				'pwforms/textfield',
				array(
					'fieldKey' => 'duplicate-amount',
					'label'    => 'Amount',
				)
			),
			$this->parsed_leaf(
				'pwforms/textfield',
				array(
					'fieldKey'     => 'total',
					'label'        => 'Total',
					'defaultValue' => '=%Amount% + 1',
				)
			),
		);
		$actions   = array();

		$canonicalizer = new Formula_Reference_Canonicalizer( $catalog );
		$canonicalizer->canonicalize( $renamed, $actions, $previous );
		$this->assertSame( '=%original-amount% + 1', $renamed[1]['attrs']['defaultValue'] );

		$canonicalizer->canonicalize( $duplicate, $actions, $previous );
		$this->assertSame( '=%original-amount% + 1', $duplicate[2]['attrs']['defaultValue'] );

		$old_label_collision = array(
			$this->parsed_leaf(
				'pwforms/textfield',
				array(
					'fieldKey' => 'legacy-target',
					'label'    => 'new-key',
				)
			),
			$this->parsed_leaf(
				'pwforms/textfield',
				array(
					'fieldKey'     => 'dependent',
					'label'        => 'Dependent',
					'defaultValue' => '=%new-key%',
				)
			),
		);
		$new_key_reference   = array(
			$old_label_collision[0],
			$this->parsed_leaf(
				'pwforms/textfield',
				array(
					'fieldKey' => 'new-key',
					'label'    => 'New field',
				)
			),
			$old_label_collision[1],
		);
		$canonicalizer->canonicalize( $new_key_reference, $actions, $old_label_collision );
		$this->assertSame( '=%new-key%', $new_key_reference[2]['attrs']['defaultValue'] );
	}

	public function test_rest_update_persists_canonical_keys_across_label_rename_and_duplicate_insertion(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$original  = $this->parsed_leaf(
			'pwforms/textfield',
			array(
				'fieldKey' => 'original-amount',
				'label'    => 'Amount',
			)
		);
		$dependent = $this->parsed_leaf(
			'pwforms/textfield',
			array(
				'fieldKey'     => 'total',
				'label'        => 'Total',
				'defaultValue' => '=%Amount% + 1',
			)
		);

		$rename_id                 = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => serialize_blocks( array( $original, $dependent ) ),
			)
		);
		$renamed                   = $original;
		$renamed['attrs']['label'] = 'Renamed amount';
		$response                  = $this->rest_update_content( $rename_id, serialize_blocks( array( $renamed, $dependent ) ) );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertStringContainsString( '=%original-amount% + 1', (string) get_post_field( 'post_content', $rename_id, 'raw' ) );

		$duplicate_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => serialize_blocks( array( $original, $dependent ) ),
			)
		);
		$duplicate    = $this->parsed_leaf(
			'pwforms/textfield',
			array(
				'fieldKey' => 'duplicate-amount',
				'label'    => 'Amount',
			)
		);
		$response     = $this->rest_update_content( $duplicate_id, serialize_blocks( array( $original, $duplicate, $dependent ) ) );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertStringContainsString( '=%original-amount% + 1', (string) get_post_field( 'post_content', $duplicate_id, 'raw' ) );
	}

	/** @param array<string, mixed> $attrs */
	private function parsed_leaf( string $name, array $attrs ): array {
		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}

	private function rest_update_content( int $post_id, string $content ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $post_id );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'content' => $content ) ) );
		return rest_do_request( $request );
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public function shared_template_provider(): iterable {
		foreach ( self::fixture()['templates'] as $case ) {
			if ( str_contains( $case['name'], 'malformed Unicode' ) ) {
				continue;
			}
			yield $case['name'] => array( $case );
		}
	}

	/** @return array<string, mixed> */
	private static function fixture(): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local committed fixture.
		$json = file_get_contents( dirname( __DIR__ ) . '/fixtures/formulas.json' );
		if ( false === $json ) {
			throw new RuntimeException( 'Unable to read formula fixture.' );
		}
		$json = str_replace( '"\\ud800"', '"__PWFORMS_UNPAIRED_SURROGATE__"', $json );
		return json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
	}

	/** @param array<string, mixed> $fixture Fixture case. */
	private static function fixture_source( array $fixture ): string {
		return (string) ( $fixture['source'] ?? '' );
	}

	/**
	 * @param array<string, mixed> $fixture Fixture case.
	 * @return array<string, mixed>
	 */
	private static function fixture_variables( array $fixture ): array {
		return is_array( $fixture['variables'] ?? null ) ? $fixture['variables'] : array();
	}
}
