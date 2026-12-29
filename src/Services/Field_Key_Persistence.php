<?php
/**
 * Stable field-key persistence.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Blocks\Field_Markup;

/** Persists resolved keys into form block attributes. */
final class Field_Key_Persistence {

	/** Register the REST save boundary before formula validation. */
	public function register_hooks(): void {
		add_filter( 'rest_pre_insert_pwforms_form', array( $this, 'persist_keys' ), 5, 2 );
	}

	/** Persist missing or duplicated keys in prepared post content. */
	public function persist_keys( mixed $prepared_post, mixed $request ): mixed {
		unset( $request );
		if ( ! is_object( $prepared_post ) || ! isset( $prepared_post->post_content ) || ! is_string( $prepared_post->post_content ) ) {
			return $prepared_post;
		}

		$blocks = Form_Document_Structure_Validator::parse_blocks_cached( $prepared_post->post_content );
		$fields = array();
		$this->collect_fields( $blocks, $fields );
		$keys       = Field_Key::assign( $fields );
		$cursor     = 0;
		$page_index = 0;

		$this->write_keys( $blocks, $keys, $cursor );
		foreach ( $blocks as &$block ) {
			if ( 'pwforms/page' !== (string) ( $block['blockName'] ?? '' ) ) {
				continue;
			}
			$block['attrs']              = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$block['attrs']['pageIndex'] = $page_index++;
		}
		unset( $block );

		$prepared_post->post_content = serialize_blocks( $blocks );
		return $prepared_post;
	}

	/**
	 * @param array<int, array<string, mixed>>                   $blocks Parsed blocks.
	 * @param array<int, array{label: string, fieldKey: string}> $fields Field descriptors.
	 */
	private function collect_fields( array $blocks, array &$fields ): void {
		foreach ( $blocks as $block ) {
			if ( Field_Markup::is_field_block( (string) ( $block['blockName'] ?? '' ) ) ) {
				$attrs    = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				$fields[] = array(
					'label'    => (string) ( $attrs['label'] ?? '' ),
					'fieldKey' => (string) ( $attrs['fieldKey'] ?? '' ),
				);
			}
			$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			if ( array() !== $inner ) {
				$this->collect_fields( $inner, $fields );
			}
		}
	}

	/**
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param array<int, string>               $keys   Resolved keys.
	 */
	private function write_keys( array &$blocks, array $keys, int &$cursor ): void {
		foreach ( $blocks as &$block ) {
			if ( Field_Markup::is_field_block( (string) ( $block['blockName'] ?? '' ) ) ) {
				$block['attrs']             = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				$block['attrs']['fieldKey'] = $keys[ $cursor++ ] ?? Field_Key::EMPTY_LABEL_KEY;
			}
			if ( is_array( $block['innerBlocks'] ?? null ) && array() !== $block['innerBlocks'] ) {
				$this->write_keys( $block['innerBlocks'], $keys, $cursor );
			}
		}
		unset( $block );
	}
}
