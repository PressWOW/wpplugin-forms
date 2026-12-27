<?php
/**
 * Immutable visibility metadata for a parsed form block tree.
 *
 * @package PressWOW\Forms\Services\Visibility
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Visibility;

/**
 * Builds ordered visibility descriptors and an annotated rendering tree.
 */
final class Visibility_Schema {

	private const FIELD_BLOCKS = array(
		'pwforms/textfield',
		'pwforms/textarea',
		'pwforms/single-checkbox',
		'pwforms/multiple-checkboxes',
		'pwforms/radio-buttons',
		'pwforms/dropdown',
	);

	private const CORE_BLOCKS = array(
		'core/paragraph',
		'core/heading',
		'core/image',
		'core/list',
		'core/list-item',
		'core/quote',
		'core/separator',
		'core/spacer',
		'core/columns',
		'core/column',
		'core/group',
	);

	/** @var array<int, mixed> */
	private array $blocks;

	/** @var array<int, array<string, mixed>> */
	private array $descriptors = array();

	/** @var array<int, array<string, mixed>> */
	private array $fields = array();

	/** @var array<int, array<string, mixed>> */
	private array $pages = array();

	/** @var array<int, string> */
	private array $resolved_field_keys;

	private int $field_boundary = 0;

	private int $page_index = 0;

	/**
	 * Build a schema from a tree whose field keys have already been resolved.
	 *
	 * @param array<int, mixed>                                      $blocks Parsed blocks.
	 * @param array<string, array<string, mixed>>|array<int, mixed> $resolved_fields Ordered resolved schema or keys.
	 */
	public function __construct( array $blocks, array $resolved_fields = array() ) {
		$this->resolved_field_keys = array_is_list( $resolved_fields )
			? array_values( array_filter( $resolved_fields, 'is_string' ) )
			: array_map( 'strval', array_keys( $resolved_fields ) );
		$this->blocks              = $this->walk( $blocks );
	}

	/**
	 * Return a copy of the annotated tree used only for rendering.
	 *
	 * @return array<int, mixed>
	 */
	public function blocks(): array {
		return $this->blocks;
	}

	/**
	 * Return ordered condition descriptors.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function descriptors(): array {
		return $this->descriptors;
	}

	/** @return array<int, array<string, mixed>> */
	public function fields(): array {
		return $this->fields;
	}

	/** @return array<int, array<string, mixed>> */
	public function pages(): array {
		return $this->pages;
	}

	/**
	 * Walk a sibling list in depth-first document order.
	 *
	 * @param array<int, mixed>  $blocks       Parsed blocks.
	 * @param string             $parent_path  Parent document path.
	 * @param array<int, string> $ancestors   Condition-bearing ancestor IDs.
	 * @return array<int, mixed>
	 */
	private function walk( array $blocks, string $parent_path = '', array $ancestors = array(), ?int $page_context = null ): array {
		foreach ( $blocks as $index => $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$name           = (string) ( $block['blockName'] ?? '' );
			$path           = '' === $parent_path ? (string) $index : $parent_path . '.' . $index;
			$attr           = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$had_runtime_id = array_key_exists( 'pwformsConditionId', $attr );
			unset( $attr['pwformsConditionId'] );
			if ( $had_runtime_id ) {
				$blocks[ $index ]['attrs'] = $attr;
			}
			$is_page      = 'pwforms/page' === $name;
			$current_page = $is_page ? $this->page_index++ : $page_context;
			if ( $is_page ) {
				$attr['pageIndex']         = $current_page;
				$blocks[ $index ]['attrs'] = $attr;
			}
			$is_field    = in_array( $name, self::FIELD_BLOCKS, true );
			$is_eligible = $is_page || $is_field || in_array( $name, self::CORE_BLOCKS, true );
			$source      = is_string( $attr['visibilityCondition'] ?? null ) ? $attr['visibilityCondition'] : '';
			$child_chain = $ancestors;
			$own_id      = null;

			if ( $is_eligible && '' !== $source ) {
				$id     = $this->condition_id( $path, $name );
				$own_id = $id;

				$descriptor = array(
					'id'            => $id,
					'source'        => $source,
					'blockName'     => $name,
					'path'          => $path,
					'fieldBoundary' => $this->field_boundary,
					'ancestorIds'   => array_values( $ancestors ),
				);

				if ( $is_field ) {
					$descriptor['fieldKey'] = $this->resolved_field_keys[ $this->field_boundary ] ?? (string) ( $attr['fieldKey'] ?? '' );
				}

				if ( $is_page ) {
					$page_key = sanitize_key( (string) ( $attr['pageKey'] ?? '' ) );
					if ( '' === $page_key ) {
						$page_key = 'page-' . (string) $current_page;
					}
					$descriptor['pageIndex'] = $current_page;
					$descriptor['pageKey']   = $page_key;
				}

				$this->descriptors[]        = $descriptor;
				$attr['pwformsConditionId'] = $id;
				$blocks[ $index ]['attrs']  = $attr;
				$child_chain[]              = $id;
			}

			if ( $is_page ) {
				$page_key = sanitize_key( (string) ( $attr['pageKey'] ?? '' ) );
				if ( '' === $page_key ) {
					$page_key = 'page-' . (string) $current_page;
				}
				$this->pages[] = array(
					'index'        => $current_page,
					'key'          => $page_key,
					'path'         => $path,
					'conditionIds' => array_values( null === $own_id ? $ancestors : array_merge( $ancestors, array( $own_id ) ) ),
				);
			}

			if ( $is_field ) {
				$field_key = $this->resolved_field_keys[ $this->field_boundary ] ?? (string) ( $attr['fieldKey'] ?? '' );

				$this->fields[] = array(
					'key'          => $field_key,
					'position'     => $this->field_boundary,
					'path'         => $path,
					'pageIndex'    => $current_page,
					'conditionIds' => array_values( null === $own_id ? $ancestors : array_merge( $ancestors, array( $own_id ) ) ),
				);
			}

			// A field itself is at the current exclusive boundary. Its descendants,
			// if malformed saved content supplies any, occur after that field.
			if ( $is_field ) {
				++$this->field_boundary;
			}

			$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			if ( array() !== $inner ) {
				$blocks[ $index ]['innerBlocks'] = $this->walk(
					$inner,
					$path,
					$child_chain,
					$current_page
				);
			}
		}

		return $blocks;
	}

	/**
	 * Derive a stable, HTML-safe runtime ID from document position and name.
	 */
	private function condition_id( string $path, string $name ): string {
		return 'pwforms-condition-' . str_replace( '.', '-', $path ) . '-' . str_replace( '/', '-', $name );
	}
}
