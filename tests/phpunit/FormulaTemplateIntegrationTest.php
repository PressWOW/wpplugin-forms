<?php
/**
 * WordPress REST persistence integration tests for formula templates and canonicalization.
 *
 * Pure template resolution and shared formulas.json parity tests live in
 * qa/phpunittests/Unit/features/formulas/FormulaTemplateUnitTest.php.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Formulas\Formula_Persistence_Validator;

final class FormulaTemplateIntegrationTest extends Integration_Test_Case {

	public function test_rest_boundary_rejects_unsafe_action_formula_source_without_rewriting(): void {
		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Form_Post_Type::POST_TYPE );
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

	public function test_rest_update_persists_canonical_keys_across_label_rename_and_duplicate_insertion(): void {
		$this->as_user( $this->create_user_with_role( 'administrator' ) );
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

		$rename_id                 = $this->create_form( serialize_blocks( array( $original, $dependent ) ) );
		$renamed                   = $original;
		$renamed['attrs']['label'] = 'Renamed amount';
		$response                  = $this->dispatch_rest(
			'POST',
			'/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $rename_id,
			array( 'content' => serialize_blocks( array( $renamed, $dependent ) ) )
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertStringContainsString( '=%original-amount% + 1', (string) get_post_field( 'post_content', $rename_id, 'raw' ) );

		$duplicate_id = $this->create_form( serialize_blocks( array( $original, $dependent ) ) );
		$duplicate    = $this->parsed_leaf(
			'pwforms/textfield',
			array(
				'fieldKey' => 'duplicate-amount',
				'label'    => 'Amount',
			)
		);
		$response     = $this->dispatch_rest(
			'POST',
			'/wp/v2/' . Form_Post_Type::POST_TYPE . '/' . $duplicate_id,
			array( 'content' => serialize_blocks( array( $original, $duplicate, $dependent ) ) )
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertStringContainsString( '=%original-amount% + 1', (string) get_post_field( 'post_content', $duplicate_id, 'raw' ) );
	}

	/**
	 * @param array<string, mixed> $attrs
	 * @return array<string, mixed>
	 */
	private function parsed_leaf( string $name, array $attrs ): array {
		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}
}
