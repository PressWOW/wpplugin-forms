<?php
/**
 * Visibility schema integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Services\Visibility\Visibility_Schema;

final class VisibilitySchemaIntegrationTest extends WP_UnitTestCase {

	public function test_schema_is_deterministic_ordered_and_ancestor_aware(): void {
		$blocks = array(
			array(
				'blockName'   => 'pwforms/page',
				'attrs'       => array(
					'pageKey'            => 'contact',
					'visibilityCondition' => '=%earlier% == "yes"',
				),
				'innerBlocks' => array(
					array(
						'blockName' => 'pwforms/textfield',
						'attrs'     => array(
							'fieldKey'           => 'name',
							'visibilityCondition' => '=true',
						),
					),
					array(
						'blockName'   => 'core/group',
						'attrs'       => array( 'visibilityCondition' => '=true' ),
						'innerBlocks' => array(
							array(
								'blockName' => 'core/paragraph',
								'attrs'     => array( 'visibilityCondition' => '=false' ),
							),
						),
					),
				),
			),
			array(
				'blockName' => 'pwforms/page',
				'attrs'     => array( 'visibilityCondition' => '=false' ),
			),
			array(
				'blockName' => 'core/heading',
				'attrs'     => array( 'visibilityCondition' => '=true' ),
			),
			array(
				'blockName' => 'pwforms/textarea',
				'attrs'     => array(
					'fieldKey'           => 'notes',
					'visibilityCondition' => array( '=true' ),
				),
			),
		);

		$schema      = new Visibility_Schema( $blocks );
		$descriptors = $schema->descriptors();

		$this->assertSame( $descriptors, ( new Visibility_Schema( $blocks ) )->descriptors() );
		$this->assertSame(
			array(
				'pwforms-condition-0-pwforms-page',
				'pwforms-condition-0-0-pwforms-textfield',
				'pwforms-condition-0-1-core-group',
				'pwforms-condition-0-1-0-core-paragraph',
				'pwforms-condition-1-pwforms-page',
				'pwforms-condition-2-core-heading',
			),
			array_column( $descriptors, 'id' )
		);
		$this->assertSame( array( 0, 0, 1, 1, 1, 1 ), array_column( $descriptors, 'fieldBoundary' ) );
		$this->assertSame( 'name', $descriptors[1]['fieldKey'] );
		$this->assertSame( 1, $descriptors[4]['pageIndex'] );
		$this->assertSame( 'page-1', $descriptors[4]['pageKey'] );
		$this->assertSame(
			array(
				'pwforms-condition-0-pwforms-page',
				'pwforms-condition-0-1-core-group',
			),
			$descriptors[3]['ancestorIds']
		);
		$this->assertSame( 'pwforms-condition-2-core-heading', $schema->blocks()[2]['attrs']['pwformsConditionId'] );
		$this->assertArrayNotHasKey( 'pwformsConditionId', $schema->blocks()[3]['attrs'] );
	}

	public function test_rendering_tree_repairs_stale_page_indexes_from_structure(): void {
		$schema = new Visibility_Schema(
			array(
				array(
					'blockName' => 'pwforms/page',
					'attrs'     => array( 'pageIndex' => 8 ),
				),
				array(
					'blockName' => 'core/paragraph',
					'attrs'     => array(),
				),
				array(
					'blockName' => 'pwforms/page',
					'attrs'     => array( 'pageIndex' => 3 ),
				),
			)
		);
		$blocks = $schema->blocks();

		$this->assertSame( 0, $blocks[0]['attrs']['pageIndex'] );
		$this->assertArrayNotHasKey( 'pageIndex', $blocks[1]['attrs'] );
		$this->assertSame( 1, $blocks[2]['attrs']['pageIndex'] );
	}

	public function test_unpaged_conditioned_core_parent_contributes_to_field_ancestor_chain(): void {
		$schema = new Visibility_Schema(
			array(
				array(
					'blockName'   => 'core/group',
					'attrs'       => array( 'visibilityCondition' => '=true' ),
					'innerBlocks' => array(
						array(
							'blockName' => 'pwforms/textfield',
							'attrs'     => array(
								'fieldKey'           => 'name',
								'visibilityCondition' => '=false',
							),
						),
					),
				),
			)
		);

		$this->assertSame(
			array( 'pwforms-condition-0-core-group' ),
			$schema->descriptors()[1]['ancestorIds']
		);
		$this->assertSame( 0, $schema->descriptors()[1]['fieldBoundary'] );
	}

	public function test_saved_runtime_ids_are_cleared_from_conditionless_and_unsupported_blocks(): void {
		$forged_id = 'pwforms-condition-0-pwforms-textfield';
		$schema    = new Visibility_Schema(
			array(
				array(
					'blockName' => 'pwforms/textfield',
					'attrs'     => array(
						'fieldKey'           => 'name',
						'visibilityCondition' => '=true',
					),
				),
				array(
					'blockName' => 'core/paragraph',
					'attrs'     => array( 'pwformsConditionId' => $forged_id ),
				),
				array(
					'blockName' => 'core/code',
					'attrs'     => array(
						'visibilityCondition' => '=true',
						'pwformsConditionId'   => $forged_id,
					),
				),
			)
		);

		$this->assertCount( 1, $schema->descriptors() );
		$this->assertSame( $forged_id, $schema->descriptors()[0]['id'] );
		$this->assertArrayNotHasKey( 'pwformsConditionId', $schema->blocks()[1]['attrs'] );
		$this->assertArrayNotHasKey( 'pwformsConditionId', $schema->blocks()[2]['attrs'] );
	}
}
