<?php
/**
 * Immutable visibility metadata for a parsed form block tree.
 *
 * @package PressWOW\Forms\Services\Visibility
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Visibility;

use PressWOW\Forms\Services\Formulas\Formula_Source_Catalog;

/** Builds ordered visibility descriptors and an annotated rendering tree. */
final class Visibility_Schema {

	private const CORE_BLOCKS = array( 'core/paragraph', 'core/heading', 'core/image', 'core/list', 'core/list-item', 'core/quote', 'core/separator', 'core/spacer', 'core/columns', 'core/column', 'core/group' );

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
	private int $page_index     = 0;

	/**
	 * @param array<int, mixed>                                     $blocks          Parsed blocks.
	 * @param array<string, array<string, mixed>>|array<int, mixed> $resolved_fields Ordered resolved schema or keys.
	 */
	public function __construct( array $blocks, array $resolved_fields = array() ) {
		$this->resolved_field_keys = array_is_list( $resolved_fields )
			? array_values( array_filter( $resolved_fields, 'is_string' ) )
			: array_map( 'strval', array_keys( $resolved_fields ) );
		$this->blocks              = $this->walk( $blocks );
	}

	/** @return array<int, mixed> */
	public function blocks(): array {
		return $this->blocks;
	}

	/** @return array<int, array<string, mixed>> */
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
	 * @param array<int, mixed>  $blocks    Parsed blocks.
	 * @param array<int, string> $ancestors Condition-bearing ancestor IDs.
	 * @return array<int, mixed>
	 */
	private function walk( array $blocks, string $parent_path = '', array $ancestors = array(), ?int $page_context = null ): array {
		foreach ( $blocks as $index => $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$name = (string) ( $block['blockName'] ?? '' );
			$path = '' === $parent_path ? (string) $index : $parent_path . '.' . $index;
			$attr = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			if ( array_key_exists( 'pwformsConditionId', $attr ) ) {
				unset( $attr['pwformsConditionId'] );
				$blocks[ $index ]['attrs'] = $attr;
			}

			$is_page      = 'pwforms/page' === $name;
			$current_page = $is_page ? $this->page_index++ : $page_context;
			$page_key     = '';
			if ( $is_page ) {
				$attr['pageIndex']         = $current_page;
				$blocks[ $index ]['attrs'] = $attr;
				$page_key                  = sanitize_key( (string) ( $attr['pageKey'] ?? '' ) );
				$page_key                  = '' !== $page_key ? $page_key : 'page-' . (string) $current_page;
			}

			$is_field    = Formula_Source_Catalog::is_field_block( $name );
			$field_key   = $is_field ? ( $this->resolved_field_keys[ $this->field_boundary ] ?? (string) ( $attr['fieldKey'] ?? '' ) ) : '';
			$source      = is_string( $attr['visibilityCondition'] ?? null ) ? $attr['visibilityCondition'] : '';
			$child_chain = array_values( $ancestors );

			if ( '' !== $source && ( $is_page || $is_field || in_array( $name, self::CORE_BLOCKS, true ) ) ) {
				$id         = 'pwforms-condition-' . str_replace( '.', '-', $path ) . '-' . str_replace( '/', '-', $name );
				$descriptor = array(
					'id'            => $id,
					'source'        => $source,
					'blockName'     => $name,
					'path'          => $path,
					'fieldBoundary' => $this->field_boundary,
					'ancestorIds'   => $child_chain,
				);
				if ( $is_field ) {
					$descriptor['fieldKey'] = $field_key;
				}
				if ( $is_page ) {
					$descriptor['pageIndex'] = $current_page;
					$descriptor['pageKey']   = $page_key;
				}
				$this->descriptors[]        = $descriptor;
				$attr['pwformsConditionId'] = $id;
				$blocks[ $index ]['attrs']  = $attr;
				$child_chain[]              = $id;
			}

			if ( $is_page ) {
				$this->pages[] = array(
					'index'        => $current_page,
					'key'          => $page_key,
					'path'         => $path,
					'conditionIds' => $child_chain,
				);
			}
			if ( $is_field ) {
				$this->fields[] = array(
					'key'          => $field_key,
					'position'     => $this->field_boundary,
					'path'         => $path,
					'pageIndex'    => $current_page,
					'conditionIds' => $child_chain,
				);
				++$this->field_boundary;
			}

			if ( is_array( $block['innerBlocks'] ?? null ) && array() !== $block['innerBlocks'] ) {
				$blocks[ $index ]['innerBlocks'] = $this->walk( $block['innerBlocks'], $path, $child_chain, $current_page );
			}
		}
		return $blocks;
	}
}
