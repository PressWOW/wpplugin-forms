<?php
/**
 * Server visibility evaluator integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Submission_Service;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Visibility\Visibility_Evaluator;

final class VisibilityEvaluatorIntegrationTest extends WP_UnitTestCase {

	public function test_conditions_are_ordered_ancestor_aware_and_fail_closed(): void {
		$blocks = array(
			$this->field( 'gate', 'Gate' ),
			array(
				'blockName'   => 'core/group',
				'attrs'       => array( 'visibilityCondition' => '=(%gate% == "yes" && toLower("OK") == "ok")' ),
				'innerBlocks' => array(
					$this->field( 'child', 'Child', '=true' ),
				),
			),
			$this->field( 'invalid', 'Invalid', '=%invalid% == "x"' ),
		);
		$schema = ( new Form_Schema_Parser() )->parse_blocks( $blocks );
		$result = ( new Visibility_Evaluator() )->evaluate_blocks(
			$blocks,
			$schema,
			array( 'gate' => 'no', 'child' => 'forged', 'invalid' => 'forged' ),
			array(),
			$this->normalizer()
		);

		$this->assertTrue( $result->is_field_visible( 'gate' ) );
		$this->assertFalse( $result->is_field_visible( 'child' ) );
		$this->assertFalse( $result->is_field_visible( 'invalid' ) );
		$this->assertSame( '', $result->expression_values()['child'] );
		$this->assertContains( 'formula_self_reference', array_filter( $result->errors() ) );

		$restored = ( new Visibility_Evaluator() )->evaluate_blocks(
			$blocks,
			$schema,
			array( 'gate' => 'yes', 'child' => 'kept' ),
			array(),
			$this->normalizer()
		);
		$this->assertTrue( $restored->is_field_visible( 'child' ) );
		$this->assertSame( 'kept', $restored->expression_values()['child'] );
	}

	public function test_lists_pages_empty_pages_and_legacy_forms_are_deterministic(): void {
		$blocks = array(
			array(
				'blockName'   => 'pwforms/page',
				'attrs'       => array( 'pageKey' => 'first' ),
				'innerBlocks' => array(
					array(
						'blockName' => 'pwforms/multiple-checkboxes',
						'attrs'     => array(
							'fieldKey' => 'topics',
							'label'    => 'Topics',
							'options'  => array(
								array( 'label' => 'Events', 'value' => 'events' ),
								array( 'label' => 'News', 'value' => 'news' ),
							),
						),
					),
				),
			),
			array(
				'blockName' => 'pwforms/page',
				'attrs'     => array(
					'pageKey'            => 'empty',
					'visibilityCondition' => '=contains(%topics%, "events")',
				),
			),
		);
		$schema    = ( new Form_Schema_Parser() )->parse_blocks( $blocks );
		$evaluator = new Visibility_Evaluator();
		$result    = $evaluator->evaluate_blocks( $blocks, $schema, array( 'topics' => array( 'events' ) ), array(), $this->normalizer() );

		$this->assertSame( array( 0 => true, 1 => true ), $result->pages() );
		$this->assertSame( $result->pages(), $evaluator->evaluate_blocks( $blocks, $schema, array( 'topics' => array( 'events' ) ), array(), $this->normalizer() )->pages() );

		$hidden = $evaluator->evaluate_blocks( $blocks, $schema, array( 'topics' => array( 'news' ) ), array(), $this->normalizer() );
		$this->assertFalse( $hidden->is_page_visible( 1 ) );

		$legacy_blocks = array( $this->field( 'name', 'Name' ) );
		$legacy_schema = ( new Form_Schema_Parser() )->parse_blocks( $legacy_blocks );
		$this->assertSame( array( 0 => true ), $evaluator->evaluate_blocks( $legacy_blocks, $legacy_schema )->pages() );
	}

	public function test_hidden_field_is_empty_for_a_later_condition(): void {
		$blocks = array(
			$this->field( 'gate', 'Gate' ),
			$this->field( 'secret', 'Secret', '=%gate% == "yes"' ),
			$this->field( 'later', 'Later', '=isEmpty(%secret%)' ),
		);
		$schema = ( new Form_Schema_Parser() )->parse_blocks( $blocks );
		$result = ( new Visibility_Evaluator() )->evaluate_blocks(
			$blocks,
			$schema,
			array( 'gate' => 'no', 'secret' => 'tampered' ),
			array(),
			$this->normalizer()
		);

		$this->assertFalse( $result->is_field_visible( 'secret' ) );
		$this->assertTrue( $result->is_field_visible( 'later' ) );
		$this->assertSame( array( 'gate' => 'no', 'secret' => '', 'later' => '' ), $result->expression_values() );
	}

	public function test_unknown_forward_non_boolean_and_choice_label_conditions_fail_closed(): void {
		$blocks = array(
			array(
				'blockName' => 'pwforms/radio-buttons',
				'attrs'     => array(
					'fieldKey' => 'country',
					'label'    => 'Country',
					'options'  => array( array( 'label' => 'Switzerland', 'value' => 'ch' ) ),
				),
			),
			$this->field( 'stored-value', 'Stored value', '=%country% == "ch"' ),
			$this->field( 'display-label', 'Display label', '=%country% == "Switzerland"' ),
			$this->field( 'unknown', 'Unknown', '=%missing% == "x"' ),
			$this->field( 'forward', 'Forward', '=%later% == "x"' ),
			$this->field( 'non-boolean', 'Non boolean', '=1' ),
			$this->field( 'later', 'Later' ),
		);
		$schema = ( new Form_Schema_Parser() )->parse_blocks( $blocks );
		$result = ( new Visibility_Evaluator() )->evaluate_blocks(
			$blocks,
			$schema,
			array( 'country' => 'ch' ),
			array(),
			$this->normalizer()
		);

		$this->assertTrue( $result->is_field_visible( 'stored-value' ) );
		$this->assertFalse( $result->is_field_visible( 'display-label' ) );
		$this->assertFalse( $result->is_field_visible( 'unknown' ) );
		$this->assertFalse( $result->is_field_visible( 'forward' ) );
		$this->assertFalse( $result->is_field_visible( 'non-boolean' ) );
		$this->assertContains( 'formula_unknown_variable', array_filter( $result->errors() ) );
		$this->assertContains( 'formula_forward_reference', array_filter( $result->errors() ) );
		$this->assertContains( 'formula_invalid_result_type', array_filter( $result->errors() ) );
	}

	public function test_visibility_rejects_validation_clock_functions_before_evaluation(): void {
		$blocks = array( $this->field( 'clock', 'Clock', '=today() == "2026-01-01"' ) );
		$schema = ( new Form_Schema_Parser() )->parse_blocks( $blocks );
		$result = ( new Visibility_Evaluator() )->evaluate_blocks( $blocks, $schema );

		$this->assertFalse( $result->is_field_visible( 'clock' ) );
		$this->assertContains( 'formula_unknown_function', array_filter( $result->errors() ) );
	}

	public function test_submission_mode_does_not_resurrect_unchecked_authored_checkbox_defaults(): void {
		$blocks = array(
			array(
				'blockName' => 'pwforms/single-checkbox',
				'attrs'     => array(
					'fieldKey'      => 'consent',
					'label'         => 'Consent',
					'value'         => 'yes',
					'defaultChecked' => true,
				),
			),
			$this->field( 'single-dependent', 'Single dependent', '=%consent% == "yes"' ),
			array(
				'blockName' => 'pwforms/multiple-checkboxes',
				'attrs'     => array(
					'fieldKey' => 'topics',
					'label'    => 'Topics',
					'options'  => array(
						array( 'label' => 'Events', 'value' => 'events', 'defaultChecked' => true ),
					),
				),
			),
			$this->field( 'multiple-dependent', 'Multiple dependent', '=contains(%topics%, "events")' ),
		);
		$schema    = ( new Form_Schema_Parser() )->parse_blocks( $blocks );
		$evaluator = new Visibility_Evaluator();
		$initial   = $evaluator->evaluate_blocks( $blocks, $schema, array(), array(), $this->normalizer() );
		$submitted = $evaluator->evaluate_blocks( $blocks, $schema, array(), array(), $this->normalizer(), false );

		$this->assertTrue( $initial->is_field_visible( 'single-dependent' ) );
		$this->assertTrue( $initial->is_field_visible( 'multiple-dependent' ) );
		$this->assertFalse( $submitted->is_field_visible( 'single-dependent' ) );
		$this->assertFalse( $submitted->is_field_visible( 'multiple-dependent' ) );
		$this->assertSame( '', $submitted->expression_values()['consent'] );
		$this->assertSame( array(), $submitted->expression_values()['topics'] );
	}

	public function test_evaluate_form_resolves_synced_pattern_visibility_conditions(): void {
		$pattern_id = (int) self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_title'   => 'Conditional Synced Pattern',
				'post_content' => wp_slash(
					'<!-- wp:pwforms/textfield {"fieldKey":"toggle","label":"Toggle"} /-->'
					. '<!-- wp:group {"visibilityCondition":"=%toggle% == \"show\""} -->'
					. '<div class="wp-block-group"><!-- wp:pwforms/textfield {"fieldKey":"secret","label":"Secret"} /--></div>'
					. '<!-- /wp:group -->'
				),
			)
		);
		$form_id = (int) self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Form With Synced Pattern Visibility',
				'post_content' => sprintf( '<!-- wp:block {"ref":%d} /-->', $pattern_id ),
			)
		);

		$evaluator = new Visibility_Evaluator();
		$hidden    = $evaluator->evaluate_form( $form_id, array( 'toggle' => 'hide', 'secret' => 'dropped' ), array(), $this->normalizer(), false );
		$shown     = $evaluator->evaluate_form( $form_id, array( 'toggle' => 'show', 'secret' => 'visible' ), array(), $this->normalizer(), false );

		$this->assertTrue( $hidden->is_field_visible( 'toggle' ) );
		$this->assertFalse( $hidden->is_field_visible( 'secret' ) );
		$this->assertSame( '', $hidden->expression_values()['secret'] );

		$this->assertTrue( $shown->is_field_visible( 'toggle' ) );
		$this->assertTrue( $shown->is_field_visible( 'secret' ) );
		$this->assertSame( 'visible', $shown->expression_values()['secret'] );
	}

	/** @return callable */
	private function normalizer(): callable {
		$submission = new Submission_Service( new Form_Schema_Parser(), new Email_Service() );
		return array( $submission, 'normalize_field_value' );
	}

	/** @return array<string, mixed> */
	private function field( string $key, string $label, string $condition = '' ): array {
		$attrs = array( 'fieldKey' => $key, 'label' => $label );
		if ( '' !== $condition ) {
			$attrs['visibilityCondition'] = $condition;
		}
		return array( 'blockName' => 'pwforms/textfield', 'attrs' => $attrs );
	}
}
