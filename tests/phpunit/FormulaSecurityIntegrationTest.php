<?php
/**
 * Formula security boundary integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Form_Renderer;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Formulas\Formula_Engine;
use PressWOW\Forms\Services\Formulas\Formula_Persistence_Validator;
use PressWOW\Forms\Services\Formulas\Formula_Source_Catalog;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;
use PressWOW\Forms\Services\Formulas\Template_Resolver;
use PressWOW\Forms\Services\Submission_Service;

final class FormulaSecurityIntegrationTest extends Integration_Test_Case {

	/** @dataProvider inert_payload_provider */
	public function test_formula_values_remain_inert_scalar_data( string $payload ): void {
		$result = ( new Formula_Engine() )->evaluate( '%payload%', array( 'payload' => $payload ) );

		$this->assertTrue( $result->success );
		$this->assertSame( $payload, $result->value );
		$this->assertSame( 'string', $result->type );
	}

	/** @return iterable<string, array{string}> */
	public static function inert_payload_provider(): iterable {
		yield 'script element' => array( '<script>alert(1)</script>' );
		yield 'closing script' => array( '</script><script>alert(1)</script>' );
		yield 'HTML entities' => array( '&lt;img src=x onerror=alert(1)&gt;' );
		yield 'attribute breakout' => array( '" autofocus onfocus="alert(1)' );
		yield 'header injection CRLF' => array( "safe\r\nBcc: attacker@example.org" );
		yield 'spreadsheet equals' => array( '=HYPERLINK("https://attacker.invalid")' );
		yield 'spreadsheet plus' => array( '+SUM(1,1)' );
		yield 'spreadsheet minus' => array( '-2+3' );
		yield 'spreadsheet at sign' => array( '@SUM(1,1)' );
	}

	public function test_source_validation_globals_and_resource_boundaries(): void {
		$validator = new Formula_Source_Validator();
		$this->assertSame( "1\r\n+\r\n2", $validator->validate_expression( "1\r\n+\r\n2" )->value );
		foreach ( array( "1\0+2", "1\x1F+2", "1\xC2\x9F+2", "\xED\xA0\x80" ) as $unsafe ) {
			$this->assertSame( 'formula_invalid_source', $validator->validate_expression( $unsafe )->error );
		}

		$engine = new Formula_Engine();
		foreach ( array( '__proto__', 'prototype', 'constructor', 'window', 'document', 'globalThis', 'GLOBALS', '_SERVER' ) as $id ) {
			$this->assertSame( 'formula_unknown_variable', $engine->evaluate( '%' . $id . '%', array() )->error, $id );
		}

		$this->assertSame( 'formula_source_too_long', $engine->evaluate( str_repeat( '1', 4097 ) )->error );
		$this->assertSame( 'formula_nesting_too_deep', $engine->evaluate( str_repeat( '(', 33 ) . '1' . str_repeat( ')', 33 ) )->error );
		$this->assertSame( 'formula_too_many_arguments', $engine->evaluate( 'sum(' . implode( ',', array_fill( 0, 51, '1' ) ) . ')' )->error );
		$this->assertSame( 'formula_output_too_long', $engine->evaluate( '%large% + %large%', array( 'large' => str_repeat( 'x', 60000 ) ) )->error );
	}

	public function test_schema_json_and_control_markup_escape_formula_results_and_drop_invalid_db_source(): void {
		global $wpdb;

		$form_id = $this->create_form( '' );
		$content = '<!-- wp:pwforms/textfield ' . wp_json_encode(
			array(
				'fieldKey'     => 'unsafe',
				'label'        => 'Unsafe',
				'defaultValue' => '="</script><img src=x onerror=alert(1)> & \'single\' \\"double\\""',
			)
		) . ' /-->';
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $form_id ), array( '%s' ), array( '%d' ) );
		clean_post_cache( $form_id );

		$html = ( new Form_Renderer( new Form_Schema_Parser() ) )->render( $form_id );
		$this->assertStringContainsString( '&lt;/script&gt;&lt;img src=x onerror=alert(1)&gt; &amp; &#039;single&#039; &quot;double&quot;', $html );
		$this->assertStringNotContainsString( '</script><img src=x onerror=alert(1)>', $html );
		$this->assertStringContainsString( '\\u003C\\/script\\u003E', $html );
		$this->assertSame( 1, substr_count( $html, 'data-pwforms-schema' ) );

		$invalid_content = '<!-- wp:pwforms/textfield ' . wp_json_encode(
			array(
				'fieldKey'     => 'invalid',
				'label'        => 'Invalid',
				'defaultValue' => "='safe\0unsafe'",
			)
		) . ' /-->';
		$wpdb->update( $wpdb->posts, array( 'post_content' => $invalid_content ), array( 'ID' => $form_id ), array( '%s' ), array( '%d' ) );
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

	/** @dataProvider unsafe_persistence_case_provider */
	public function test_rest_persistence_rejects_every_catalogued_unsafe_formula_source( array $params ): void {
		$definitions = array(
			'fixture' => array(
				'controls' => array(
					array( 'key' => 'template', 'type' => 'text', 'formulas' => true ),
					array( 'key' => 'rows', 'type' => 'key_value', 'formulas' => true ),
				),
			),
		);
		$validator   = new Formula_Persistence_Validator( catalog: new Formula_Source_Catalog( action_definitions: $definitions ) );
		$request     = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$result = $validator->validate_request( (object) array(), $request );
		$this->assertWPError( $result );
		$this->assertSame( 'formula_invalid_source', $result->get_error_code() );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function unsafe_persistence_case_provider(): array {
		$unsafe = '=true' . chr( 1 );
		$block  = static fn( string $name, array $attrs ): array => array(
			'content' => array(
				'raw' => serialize_block(
					array(
						'blockName'    => $name,
						'attrs'        => $attrs,
						'innerBlocks'  => array(),
						'innerHTML'    => '',
						'innerContent' => array(),
					)
				),
			),
		);

		return array(
			'defaultValue'          => array( $block( 'pwforms/textfield', array( 'defaultValue' => "='unsafe\0source'" ) ) ),
			'field visibility'      => array( $block( 'pwforms/textfield', array( 'visibilityCondition' => $unsafe ) ) ),
			'page visibility'       => array( $block( 'pwforms/page', array( 'visibilityCondition' => $unsafe ) ) ),
			'core block visibility' => array( $block( 'core/group', array( 'visibilityCondition' => $unsafe ) ) ),
			'custom validation'     => array( $block( 'pwforms/textfield', array( 'validationRules' => array( array( 'type' => 'custom_formula', 'parameters' => array( 'formula' => $unsafe ) ) ) ) ) ),
			'temporal validation'   => array( $block( 'pwforms/textfield', array( 'validationRules' => array( array( 'type' => 'minimum_date', 'parameters' => array( 'mode' => 'formula', 'formula' => $unsafe ) ) ) ) ) ),
			'webhook header'        => array( array( 'meta' => array( Meta_Keys::ACTIONS => array( array( 'type' => 'webhook', 'settings' => array( 'url' => 'https://hooks.example.org/(=%Name%)', 'headers' => array( array( 'key' => 'X-Test', 'value' => "(=%Name%)\0" ) ), 'body' => '' ) ) ) ) ) ),
			'action requirement'    => array( array( 'meta' => array( Meta_Keys::ACTIONS => array( array( 'type' => 'fixture', 'requirement' => $unsafe, 'settings' => array() ) ) ) ) ),
			'action text setting'   => array( array( 'meta' => array( Meta_Keys::ACTIONS => array( array( 'type' => 'fixture', 'requirement' => '', 'settings' => array( 'template' => 'Value: (=' . "true\x01" . ')' ) ) ) ) ) ),
			'action kv setting'     => array( array( 'meta' => array( Meta_Keys::ACTIONS => array( array( 'type' => 'fixture', 'requirement' => '', 'settings' => array( 'rows' => array( array( 'key' => 'H', 'value' => 'Value: (=' . "true\x01" . ')' ) ) ) ) ) ) ) ),
		);
	}

	public function test_content_only_rest_update_rejects_an_unsafe_stored_action_source(): void {
		global $wpdb;

		$form_id = $this->create_form( '<!-- wp:pwforms/textfield {"fieldKey":"message","label":"Message"} /-->' );
		$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $form_id, 'meta_key' => Meta_Keys::ACTIONS ), array( '%d', '%s' ) );
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $form_id,
				'meta_key'   => Meta_Keys::ACTIONS,
				'meta_value' => maybe_serialize( array( array( 'type' => 'email', 'requirement' => '=true' . chr( 1 ), 'settings' => array() ) ) ),
			),
			array( '%d', '%s', '%s' )
		);
		wp_cache_delete( $form_id, 'post_meta' );

		$request = new WP_REST_Request( 'POST', '/wp/v2/pwforms_form/' . $form_id );
		$request->set_param( 'id', $form_id );
		$request->set_param( 'content', array( 'raw' => '<!-- wp:pwforms/textfield {"fieldKey":"message","label":"Renamed"} /-->' ) );

		$result = ( new Formula_Persistence_Validator() )->validate_request( (object) array(), $request );
		$this->assertWPError( $result );
		$this->assertSame( 'formula_invalid_source', $result->get_error_code() );
	}

	public function test_submission_recalculates_choice_defaults_and_preserves_touched_visitor_choices(): void {
		$this->capture_wp_mail();
		$service = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );

		foreach ( array( 'pro', 'Professional' ) as $source ) {
			$form_id = $this->create_choice_form( false );
			$stored  = array();
			$this->track_filter(
				'pwforms_submission_stored',
				static function ( int $sub_id, int $fid, array $payload ) use ( $form_id, &$stored ): void {
					unset( $sub_id );
					if ( $fid === $form_id ) {
						$stored = $payload;
					}
				},
				10,
				3
			);

			$result = $service->submit(
				$form_id,
				array( 'source' => $source, 'radio' => 'attacker', 'dropdown' => 'attacker' ),
				'https://example.org/source/'
			);
			$this->assertIsArray( $result );
			$this->assertTrue( $result['success'] );
			$this->assertSame( 'pro', $stored['radio'] );
			$this->assertSame( 'pro', $stored['dropdown'] );
		}

		$req_form = $this->create_choice_form( true );
		$rejected = $service->submit( $req_form, array( 'source' => 'unmatched', 'radio' => 'attacker', 'dropdown' => 'attacker' ), 'https://example.org/source/' );
		$this->assertWPError( $rejected );
		$this->assertSame( 'pwforms_validation_failed', $rejected->get_error_code() );
		$this->assertArrayHasKey( 'radio', $rejected->get_error_data()['field_errors'] );
		$this->assertArrayHasKey( 'dropdown', $rejected->get_error_data()['field_errors'] );

		$touched_stored = array();
		$this->track_filter(
			'pwforms_submission_stored',
			static function ( int $sub_id, int $fid, array $payload ) use ( $req_form, &$touched_stored ): void {
				unset( $sub_id );
				if ( $fid === $req_form ) {
					$touched_stored = $payload;
				}
			},
			10,
			3
		);
		$accepted = $service->submit(
			$req_form,
			array( 'source' => 'unmatched', 'radio' => 'pro', 'dropdown' => 'pro' ),
			'https://example.org/source/',
			0,
			'',
			array( 'radio', 'dropdown' )
		);
		$this->assertIsArray( $accepted );
		$this->assertSame( 'pro', $touched_stored['radio'] );
		$this->assertSame( 'pro', $touched_stored['dropdown'] );
	}

	private function create_choice_form( bool $required ): int {
		$options = array( array( 'value' => 'pro', 'label' => 'Professional' ) );
		$content = '<!-- wp:pwforms/textfield ' . wp_json_encode( array( 'fieldKey' => 'source', 'label' => 'Source' ) ) . ' /-->';
		foreach ( array( 'radio-buttons' => 'radio', 'dropdown' => 'dropdown' ) as $block => $key ) {
			$attrs = array(
				'fieldKey'        => $key,
				'label'           => ucfirst( $key ),
				'defaultValue'    => '=%source%',
				'options'         => $options,
				'validationRules' => $required
					? array( array( 'id' => '00000000-0000-4000-8000-000000000301', 'type' => 'required', 'parameters' => array(), 'messageMode' => 'default', 'message' => '' ) )
					: array(),
			);
			$content .= '<!-- wp:pwforms/' . $block . ' ' . wp_json_encode( $attrs ) . ' /-->';
		}

		return $this->create_form( wp_slash( $content ), array(), array( 'post_title' => 'Formula choice security' ) );
	}
}
