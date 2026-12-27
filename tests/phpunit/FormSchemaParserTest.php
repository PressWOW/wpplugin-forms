<?php
/**
 * Form schema parser tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Formulas\Field_Default_Resolver;

/**
 * @covers \PressWOW\Forms\Services\Form_Schema_Parser
 */
final class FormSchemaParserTest extends WP_UnitTestCase {
	public function test_single_checkbox_repairs_blank_authored_values_to_the_checked_default(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName' => 'pwforms/single-checkbox',
					'attrs'     => array(
						'fieldKey' => 'missing',
						'label'    => 'Missing',
					),
				),
				array(
					'blockName' => 'pwforms/single-checkbox',
					'attrs'     => array(
						'fieldKey' => 'empty',
						'label'    => 'Empty',
						'value'    => '',
					),
				),
				array(
					'blockName' => 'pwforms/single-checkbox',
					'attrs'     => array(
						'fieldKey' => 'whitespace',
						'label'    => 'Whitespace',
						'value'    => " \t ",
					),
				),
				array(
					'blockName' => 'pwforms/single-checkbox',
					'attrs'     => array(
						'fieldKey' => 'custom',
						'label'    => 'Custom',
						'value'    => 'accepted',
					),
				),
			)
		);

		$this->assertSame( 'yes', $schema['missing']['value'] );
		$this->assertSame( 'yes', $schema['empty']['value'] );
		$this->assertSame( 'yes', $schema['whitespace']['value'] );
		$this->assertSame( 'accepted', $schema['custom']['value'] );
	}

	public function test_default_formulas_reject_validation_clock_functions_during_inspection(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array(
						'fieldKey'     => 'clock',
						'label'        => 'Clock',
						'defaultValue' => '=today()',
					),
				),
			)
		);

		$this->assertSame( 'formula_unknown_function', $schema['clock']['formulaError'] );
		$this->assertSame( '', $schema['clock']['defaultValue'] );
	}

	public function test_parser_resolves_ordered_formula_defaults_and_preserves_metadata(): void {
		$blocks = array(
			array(
				'blockName'   => 'pwforms/page',
				'attrs'       => array( 'pageIndex' => 0 ),
				'innerBlocks' => array(
					array(
						'blockName' => 'pwforms/textfield',
						'attrs'     => array(
							'fieldKey'     => 'quantity',
							'label'        => 'Quantity',
							'defaultValue' => '2',
						),
					),
					array(
						'blockName' => 'pwforms/textfield',
						'attrs'     => array(
							'fieldKey'     => 'double',
							'label'        => 'Double',
							'defaultValue' => '=%quantity% * 2',
						),
					),
				),
			),
			array(
				'blockName'   => 'pwforms/page',
				'attrs'       => array( 'pageIndex' => 1 ),
				'innerBlocks' => array(
					array(
						'blockName' => 'pwforms/textarea',
						'attrs'     => array(
							'fieldKey'     => 'summary',
							'label'        => 'Summary',
							'defaultValue' => 'Total: (=%double% + 1)',
						),
					),
					array(
						'blockName' => 'pwforms/radio-buttons',
						'attrs'     => array(
							'fieldKey'     => 'plan',
							'label'        => 'Plan',
							'defaultValue' => 'Pro',
							'options'      => array(
								array(
									'value' => 'pro',
									'label' => 'Pro',
								),
							),
						),
					),
					array(
						'blockName' => 'pwforms/dropdown',
						'attrs'     => array(
							'fieldKey'     => 'copy',
							'label'        => 'Copy',
							'defaultValue' => '%plan%',
							'options'      => array(
								array(
									'value' => 'pro',
									'label' => 'Professional',
								),
							),
						),
					),
				),
			),
		);

		$schema = ( new Form_Schema_Parser() )->parse_blocks( $blocks );

		$this->assertSame( '4', $schema['double']['defaultValue'] );
		$this->assertSame( 'Total: 5', $schema['summary']['defaultValue'] );
		$this->assertSame( 'pro', $schema['plan']['defaultValue'] );
		$this->assertSame( 'pro', $schema['copy']['defaultValue'] );
		$this->assertSame( '=%quantity% * 2', $schema['double']['authoredDefault'] );
		$this->assertSame( array( 'quantity' ), $schema['double']['dependencies'] );
		$this->assertTrue( $schema['double']['calculated'] );
		$this->assertSame( 1, $schema['double']['position'] );
		$this->assertSame( 1, $schema['summary']['page'] );
	}

	public function test_parser_keeps_forward_unknown_and_unsafe_sources_inert(): void {
		$blocks = array(
			array(
				'blockName' => 'pwforms/textfield',
				'attrs'     => array(
					'fieldKey'     => 'forward',
					'label'        => 'Forward',
					'defaultValue' => '=%later%',
				),
			),
			array(
				'blockName' => 'pwforms/textfield',
				'attrs'     => array(
					'fieldKey'     => 'unknown',
					'label'        => 'Unknown',
					'defaultValue' => '=(%missing%)',
				),
			),
			array(
				'blockName' => 'pwforms/textfield',
				'attrs'     => array(
					'fieldKey'     => 'later',
					'label'        => 'Later',
					'defaultValue' => '7',
				),
			),
			array(
				'blockName' => 'pwforms/textarea',
				'attrs'     => array(
					'fieldKey'     => 'nul',
					'label'        => 'Nul',
					'defaultValue' => "=\"bad\0source\"",
				),
			),
			array(
				'blockName' => 'pwforms/textfield',
				'attrs'     => array(
					'fieldKey'     => 'legacy-invalid',
					'label'        => 'Legacy Invalid',
					'defaultValue' => "%later%\0",
				),
			),
			array(
				'blockName' => 'pwforms/textfield',
				'attrs'     => array(
					'fieldKey'     => 'utf8',
					'label'        => 'UTF8',
					'defaultValue' => "=\"\xC3\x28\"",
				),
			),
			array(
				'blockName' => 'pwforms/textfield',
				'attrs'     => array(
					'fieldKey'     => 'invalid-literal',
					'label'        => 'Invalid Literal',
					'defaultValue' => "literal\0source",
				),
			),
		);

		$schema = ( new Form_Schema_Parser() )->parse_blocks( $blocks );

		$this->assertSame( '', $schema['forward']['defaultValue'] );
		$this->assertSame( 'formula_forward_reference', $schema['forward']['referenceError'] );
		$this->assertNull( $schema['forward']['formulaError'] );
		$this->assertSame( '', $schema['unknown']['defaultValue'] );
		$this->assertSame( 'formula_unknown_variable', $schema['unknown']['referenceError'] );
		$this->assertNull( $schema['unknown']['formulaError'] );
		foreach ( array( 'nul', 'utf8', 'legacy-invalid' ) as $key ) {
			$this->assertTrue( $schema[ $key ]['calculated'] );
			$this->assertSame( '', $schema[ $key ]['authoredDefault'] );
			$this->assertSame( '', $schema[ $key ]['defaultValue'] );
			$this->assertSame( 'formula_invalid_source', $schema[ $key ]['formulaError'] );
		}
		$this->assertFalse( $schema['invalid-literal']['calculated'] );
		$this->assertSame( 'formula_invalid_source', $schema['invalid-literal']['formulaError'] );
	}

	public function test_parser_keeps_self_references_inert(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array(
						'fieldKey'     => 'total',
						'label'        => 'Total',
						'defaultValue' => '=%total% + 1',
					),
				),
			)
		);

		$this->assertTrue( $schema['total']['calculated'] );
		$this->assertSame( '', $schema['total']['defaultValue'] );
		$this->assertSame( 'formula_self_reference', $schema['total']['referenceError'] );
		$this->assertNull( $schema['total']['formulaError'] );
		$this->assertSame( array(), $schema['total']['dependencies'] );
	}

	public function test_resolver_rejects_static_references_in_every_lazy_branch_but_keeps_runtime_errors_lazy(): void {
		$blocks = array(
			array(
				'blockName' => 'pwforms/textfield',
				'attrs'     => array(
					'fieldKey'     => 'unknown-selected',
					'defaultValue' => '=if(true, %missing%, 7)',
				),
			),
			array(
				'blockName' => 'pwforms/textfield',
				'attrs'     => array(
					'fieldKey'     => 'unknown-unselected',
					'defaultValue' => '=if(true, 7, %missing%)',
				),
			),
			array(
				'blockName' => 'pwforms/textfield',
				'attrs'     => array(
					'fieldKey'     => 'self-unselected',
					'defaultValue' => '=if(true, 8, %self-unselected%)',
				),
			),
			array(
				'blockName' => 'pwforms/textfield',
				'attrs'     => array(
					'fieldKey'     => 'forward-unselected',
					'defaultValue' => '=if(true, 9, %later%)',
				),
			),
			array(
				'blockName' => 'pwforms/textfield',
				'attrs'     => array(
					'fieldKey'     => 'lazy-runtime',
					'defaultValue' => '=if(true, 7, 1 / 0)',
				),
			),
			array(
				'blockName' => 'pwforms/textfield',
				'attrs'     => array(
					'fieldKey'     => 'later',
					'defaultValue' => '10',
				),
			),
		);
		$schema = ( new Form_Schema_Parser() )->parse_blocks( $blocks );

		$this->assertSame( 'formula_unknown_variable', $schema['unknown-selected']['referenceError'] );
		$this->assertSame( 'formula_unknown_variable', $schema['unknown-unselected']['referenceError'] );
		$this->assertSame( 'formula_self_reference', $schema['self-unselected']['referenceError'] );
		$this->assertSame( 'formula_forward_reference', $schema['forward-unselected']['referenceError'] );
		foreach ( array( 'unknown-selected', 'unknown-unselected', 'self-unselected', 'forward-unselected' ) as $key ) {
			$this->assertSame( '', $schema[ $key ]['defaultValue'] );
			$this->assertSame( '', ( new Field_Default_Resolver() )->calculate_value( $schema[ $key ], array(), array() ) );
		}
		$this->assertNull( $schema['lazy-runtime']['referenceError'] );
		$this->assertSame( '7', $schema['lazy-runtime']['defaultValue'] );
		$this->assertSame( '7', ( new Field_Default_Resolver() )->calculate_value( $schema['lazy-runtime'], array(), array() ) );
	}

	public function test_parser_uses_percent_octet_aware_placeholder_detection(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array(
						'fieldKey'     => 'name',
						'label'        => 'Name',
						'defaultValue' => 'Ada',
					),
				),
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array(
						'fieldKey'     => 'path',
						'label'        => 'Path',
						'defaultValue' => 'fixed%2Fpath?name=%name%',
					),
				),
			)
		);

		$this->assertTrue( $schema['path']['calculated'] );
		$this->assertSame( 'fixed%2Fpath?name=Ada', $schema['path']['defaultValue'] );
		$this->assertSame( array( 'name' ), $schema['path']['dependencies'] );
	}

	public function test_parser_preserves_invalid_choice_default_state_without_exposing_source(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName' => 'pwforms/dropdown',
					'attrs'     => array(
						'fieldKey'     => 'country',
						'label'        => 'Country',
						'defaultValue' => "=\"bad\0source\"",
						'options'      => array(
							array(
								'value' => 'ch',
								'label' => 'Switzerland',
							),
						),
					),
				),
			)
		);

		$this->assertTrue( $schema['country']['hasAuthoredDefault'] );
		$this->assertTrue( $schema['country']['calculated'] );
		$this->assertTrue( $schema['country']['defaultUnmatched'] );
		$this->assertSame( '', $schema['country']['authoredDefault'] );
		$this->assertSame( '', $schema['country']['defaultValue'] );
		$this->assertSame( 'formula_invalid_source', $schema['country']['formulaError'] );
	}

	public function test_parser_extracts_nested_field_blocks(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Parser Form',
				'post_content' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name","placeholder":"Your name","defaultValue":"Ada"} /--><!-- wp:pwforms/multiple-checkboxes {"fieldKey":"topics","label":"Topics","options":[{"value":"alpha","label":"Alpha","defaultChecked":true},{"value":"beta","label":"Beta","defaultChecked":false}]} /--><!-- wp:pwforms/radio-buttons {"fieldKey":"plan","label":"Plan","defaultValue":"pro","options":[{"value":"basic","label":"Basic"},{"value":"pro","label":"Pro"}]} /--><!-- wp:pwforms/dropdown {"fieldKey":"country","label":"Country","placeholder":"Choose","defaultValue":"ch","options":[{"value":"ch","label":"Switzerland"}]} /--><!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons --></div><!-- /wp:group -->',
			)
		);

		$schema = ( new Form_Schema_Parser() )->parse_form( $form_id );

		$this->assertArrayHasKey( 'name', $schema );
		$this->assertSame( 'textfield', $schema['name']['type'] );
		$this->assertSame( 'Name', $schema['name']['label'] );
		$this->assertArrayHasKey( 'topics', $schema );
		$this->assertSame( 'multiple-checkboxes', $schema['topics']['type'] );
		$this->assertCount( 2, $schema['topics']['options'] );
		$this->assertSame( 'radio-buttons', $schema['plan']['type'] );
		$this->assertSame( 'dropdown', $schema['country']['type'] );
	}

	public function test_parser_compiles_semantic_validation_after_field_resolution(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Constraint Form',
				// Slash so block-comment JSON survives wp_insert_post's wp_unslash().
				'post_content' => wp_slash( '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email","inputType":"email","validationRules":[{"id":"00000000-0000-4000-8000-000000000001","type":"required","parameters":[],"messageMode":"custom","message":"Email required"}]} /--><!-- wp:pwforms/textfield {"fieldKey":"confirm","label":"Confirm","validationRules":[{"id":"00000000-0000-4000-8000-000000000003","type":"equals_field","parameters":{"fieldKey":"email","caseInsensitive":false},"messageMode":"custom","message":"Must match"}]} /-->' ),
			)
		);

		$schema = ( new Form_Schema_Parser() )->parse_form( $form_id );

		$this->assertSame( 'email', $schema['email']['inputType'] );
		$this->assertSame( array( 'email_format', 'required' ), array_column( $schema['email']['validationRules'], 'type' ) );
		foreach ( $schema['email']['validationRules'] as $rule ) {
			$this->assertArrayHasKey( 'compiler', $rule );
		}
		$this->assertSame( array( 'email_format', 'required' ), array_column( $schema['email']['compiledValidationRules'], 'type' ) );
		$this->assertSame( array( 'email' ), $schema['confirm']['compiledValidationRules'][0]['dependencies'] );
	}

	/**
	 * Point 13: the dropdown schema carries `showPlaceholder`. A missing
	 * attribute defaults to true; an explicit false is honoured; the toggle is
	 * independent of the default value (which still parses through).
	 */
	public function test_parser_carries_dropdown_show_placeholder(): void {
		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Dropdown Placeholder Form',
				'post_content' => wp_slash(
					'<!-- wp:pwforms/dropdown {"fieldKey":"a","label":"A","options":[{"value":"x","label":"X"}]} /-->'
					. '<!-- wp:pwforms/dropdown {"fieldKey":"b","label":"B","showPlaceholder":false,"defaultValue":"y","options":[{"value":"y","label":"Y"}]} /-->'
					. '<!-- wp:pwforms/dropdown {"fieldKey":"c","label":"C","showPlaceholder":true,"options":[{"value":"z","label":"Z"}]} /-->'
				),
			)
		);

		$schema = ( new Form_Schema_Parser() )->parse_form( $form_id );

		// Missing → true.
		$this->assertTrue( $schema['a']['showPlaceholder'] );
		// Explicit false → false; the default value is still carried independently.
		$this->assertFalse( $schema['b']['showPlaceholder'] );
		$this->assertSame( 'y', $schema['b']['defaultValue'] );
		// Explicit true → true.
		$this->assertTrue( $schema['c']['showPlaceholder'] );
	}

	public function test_parse_pages_returns_one_page_per_page_block_in_document_order(): void {
		// The H2 heading (the visible page title) and any core paragraphs are not
		// fields, so the parser ignores them: only `pwforms/*` field blocks become
		// field keys. Legacy page-button attributes are dropped from the descriptor.
		$content = '<!-- wp:pwforms/page {"pageIndex":0,"visibilityCondition":"=true"} -->'
			. '<!-- wp:core/heading {"level":2} --><h2>Contact</h2><!-- /wp:core/heading -->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1,"pageKey":"details"} -->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->'
			. '<!-- wp:pwforms/buttons --><!-- wp:pwforms/button {"text":"Send","action":"submit"} /--><!-- /wp:pwforms/buttons -->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Two Page Form',
				'post_content' => $content,
			)
		);

		$pages = ( new Form_Schema_Parser() )->parse_pages( $form_id );

		$this->assertCount( 2, $pages );

		$this->assertSame( 0, $pages[0]['index'] );
		$this->assertSame( 'page-0', $pages[0]['page_key'] );
		$this->assertSame( '=true', $pages[0]['visibilityCondition'] );
		// The H2 heading is not a field; only the two text fields are collected.
		$this->assertSame( array( 'name', 'email' ), $pages[0]['field_keys'] );

		$this->assertSame( 1, $pages[1]['index'] );
		$this->assertSame( 'details', $pages[1]['page_key'] );
		$this->assertSame( array( 'message' ), $pages[1]['field_keys'] );

		// A non-empty condition extends the otherwise trimmed descriptor.
		$this->assertSame(
			array( 'index', 'page_key', 'branching_rules', 'field_keys', 'visibilityCondition' ),
			array_keys( $pages[0] )
		);
		$this->assertArrayNotHasKey( 'visibilityCondition', $pages[1] );
		$this->assertArrayNotHasKey( 'title', $pages[0] );
		$this->assertArrayNotHasKey( 'submit_button_text', $pages[0] );
		$this->assertArrayNotHasKey( 'show_back_button', $pages[1] );
	}

	public function test_parse_pages_synthesizes_one_implicit_page_for_unpaged_form(): void {
		$content = '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->'
			. '<!-- wp:pwforms/textfield {"fieldKey":"email","label":"Email"} /-->'
			. '<!-- wp:pwforms/textarea {"fieldKey":"message","label":"Message"} /-->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Legacy Unpaged Form',
				'post_content' => $content,
			)
		);

		$pages = ( new Form_Schema_Parser() )->parse_pages( $form_id );

		$this->assertCount( 1, $pages );
		$this->assertSame( 0, $pages[0]['index'] );
		$this->assertSame( 'page-0', $pages[0]['page_key'] );
		// The implicit page contains every field in document order.
		$this->assertSame( array( 'name', 'email', 'message' ), $pages[0]['field_keys'] );
		// The implicit descriptor matches the trimmed shape (no title/button keys).
		$this->assertSame(
			array( 'index', 'page_key', 'branching_rules', 'field_keys' ),
			array_keys( $pages[0] )
		);
	}

	public function test_field_keys_are_identical_paged_vs_unpaged(): void {
		// Same five fields, same labels, same document order — once flat, once
		// wrapped in two pages. The derived keys MUST match exactly so paging a
		// form never shifts a field's submission key.
		$fields = '<!-- wp:pwforms/textfield {"label":"Email"} /-->'
			. '<!-- wp:pwforms/textfield {"label":"Email"} /-->'
			. '<!-- wp:pwforms/textfield {"label":"Name"} /-->'
			. '<!-- wp:pwforms/textarea {"label":"Message"} /-->'
			. '<!-- wp:pwforms/dropdown {"label":"Country","options":[{"value":"ch","label":"Switzerland"}]} /-->';

		$flat_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Flat Form',
				'post_content' => $fields,
			)
		);

		$paged_content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"label":"Email"} /-->'
			. '<!-- wp:pwforms/textfield {"label":"Email"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textfield {"label":"Name"} /-->'
			. '<!-- wp:pwforms/textarea {"label":"Message"} /-->'
			. '<!-- wp:pwforms/dropdown {"label":"Country","options":[{"value":"ch","label":"Switzerland"}]} /-->'
			. '<!-- /wp:pwforms/page -->';

		$paged_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Paged Form',
				'post_content' => $paged_content,
			)
		);

		$parser = new Form_Schema_Parser();

		// The flat schema keys (document order) are the source of truth.
		$flat_keys  = array_keys( $parser->parse_form( $flat_id ) );
		$paged_keys = array_keys( $parser->parse_form( $paged_id ) );
		$this->assertSame( array( 'email', 'email-2', 'name', 'message', 'country' ), $flat_keys );
		$this->assertSame( $flat_keys, $paged_keys );

		// The page-view concatenated keys equal the flat document-order keys.
		$pages          = $parser->parse_pages( $paged_id );
		$page_keys_flat = array_merge( ...array_map( static fn( array $p ): array => $p['field_keys'], $pages ) );
		$this->assertSame( $flat_keys, $page_keys_flat );
	}

	public function test_parse_pages_preserves_stored_derived_collision_and_unicode_keys_across_pages(): void {
		$content = '<!-- wp:pwforms/page {"pageIndex":0} -->'
			. '<!-- wp:pwforms/textfield {"label":"Stored root","fieldKey":"legacy-root"} /-->'
			. '<!-- wp:pwforms/textfield {"label":"Email"} /-->'
			. '<!-- wp:pwforms/textfield {"label":"Stored email","fieldKey":"legacy-email"} /-->'
			. '<!-- /wp:pwforms/page -->'
			. '<!-- wp:pwforms/page {"pageIndex":1} -->'
			. '<!-- wp:pwforms/textarea {"label":"Derived between"} /-->'
			. '<!-- wp:pwforms/textfield {"label":"Email"} /-->'
			. '<!-- wp:pwforms/textfield {"label":"名前"} /-->'
			. '<!-- /wp:pwforms/page -->';

		$form_id = self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Mixed Root And Page Form',
				'post_content' => wp_slash( $content ),
			)
		);

		$parser = new Form_Schema_Parser();
		$pages  = $parser->parse_pages( $form_id );

		$this->assertSame( array( 'legacy-root', 'email', 'legacy-email' ), $pages[0]['field_keys'] );
		$this->assertSame( array( 'derived-between', 'email-2', '%e5%90%8d%e5%89%8d' ), $pages[1]['field_keys'] );
		$this->assertSame(
			array( 'legacy-root', 'email', 'legacy-email', 'derived-between', 'email-2', '%e5%90%8d%e5%89%8d' ),
			array_keys( $parser->parse_form( $form_id ) )
		);
	}

	public function test_parser_preserves_only_non_empty_string_visibility_conditions(): void {
		$blocks = array(
			array(
				'blockName'   => 'pwforms/page',
				'attrs'       => array( 'visibilityCondition' => '=%prior% == "yes"' ),
				'innerBlocks' => array(
					array(
						'blockName' => 'pwforms/textfield',
						'attrs'     => array(
							'fieldKey'           => 'name',
							'label'              => 'Name',
							'visibilityCondition' => '=true',
						),
					),
					array(
						'blockName' => 'pwforms/textarea',
						'attrs'     => array(
							'fieldKey'           => 'notes',
							'label'              => 'Notes',
							'visibilityCondition' => '',
						),
					),
				),
			),
		);

		$schema = ( new Form_Schema_Parser() )->parse_blocks( $blocks );

		$this->assertSame( '=true', $schema['name']['visibilityCondition'] );
		$this->assertArrayNotHasKey( 'visibilityCondition', $schema['notes'] );
	}

	public function test_password_schema_forces_defaults_off_and_normalizes_autocomplete(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array(
						'fieldKey'     => 'password',
						'label'        => 'Password',
						'inputType'    => 'password',
						'defaultValue' => '=%other%',
						'autocomplete' => 'hostile-token',
					),
				),
			)
		);

		$this->assertSame( '', $schema['password']['defaultValue'] );
		$this->assertSame( '', $schema['password']['authoredDefault'] );
		$this->assertFalse( $schema['password']['hasAuthoredDefault'] );
		$this->assertFalse( $schema['password']['calculated'] );
		$this->assertSame( 'off', $schema['password']['autocomplete'] );
	}

	public function test_structured_literal_defaults_are_canonical_before_dependent_formulas(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array( 'fieldKey' => 'amount', 'label' => 'Amount', 'inputType' => 'decimal', 'decimalSeparator' => ',', 'defaultValue' => '1,5' ),
				),
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array( 'fieldKey' => 'total', 'label' => 'Total', 'inputType' => 'decimal', 'defaultValue' => '=%Amount% + 1' ),
				),
			)
		);

		$this->assertSame( '1.5', $schema['amount']['defaultValue'] );
		$this->assertSame( '2.5', $schema['total']['defaultValue'] );
	}

	/** @dataProvider structured_dependency_provider */
	public function test_structured_dependencies_receive_canonical_values( array $source, array $target, string $expected ): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array( 'blockName' => 'pwforms/textfield', 'attrs' => array_merge( array( 'fieldKey' => 'source', 'label' => 'Source' ), $source ) ),
				array( 'blockName' => 'pwforms/textfield', 'attrs' => array_merge( array( 'fieldKey' => 'copy', 'label' => 'Copy', 'defaultValue' => '=(%Source%)' ), $target ) ),
			)
		);

		$this->assertSame( $expected, $schema['source']['defaultValue'] );
		$this->assertSame( $expected, $schema['copy']['defaultValue'] );
	}

	public static function structured_dependency_provider(): array {
		return array(
			'currency' => array(
				array( 'inputType' => 'currency', 'decimalSeparator' => ',', 'groupingSeparator' => ' ', 'currencySymbol' => 'CHF', 'defaultValue' => 'CHF 1 234,50' ),
				array( 'inputType' => 'currency', 'decimalSeparator' => ',', 'groupingSeparator' => ' ', 'currencySymbol' => 'CHF' ),
				'1234.5',
			),
			'date' => array(
				array( 'inputType' => 'date', 'formatPattern' => 'DD.MM.YYYY', 'defaultValue' => '29.02.2024' ),
				array( 'inputType' => 'date', 'formatPattern' => 'DD/MM/YYYY' ),
				'2024-02-29',
			),
			'time' => array(
				array( 'inputType' => 'time', 'formatPattern' => 'HH:MM AM/PM', 'defaultValue' => '0930PM' ),
				array( 'inputType' => 'time', 'formatPattern' => 'HH.MM' ),
				'21:30',
			),
		);
	}

	public function test_invalid_structured_defaults_preserve_sanitized_format_evidence(): void {
		$schema = ( new Form_Schema_Parser() )->parse_blocks(
			array(
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array( 'fieldKey' => 'ordinary', 'label' => 'Ordinary', 'inputType' => 'decimal', 'decimalPlaces' => 2, 'defaultValue' => '<b>1.234</b>' ),
				),
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array( 'fieldKey' => 'calculated', 'label' => 'Calculated', 'inputType' => 'date', 'formatPattern' => 'YYYY-MM-DD', 'defaultValue' => '="not-a-date"' ),
				),
			)
		);

		$this->assertSame( '1.234', $schema['ordinary']['defaultValue'] );
		$this->assertSame( 'not-a-date', $schema['calculated']['defaultValue'] );
	}
}
