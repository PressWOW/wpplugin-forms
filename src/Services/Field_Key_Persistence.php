<?php
/**
 * Stable field-key persistence.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/** Persists resolved keys into form block attributes. */
final class Field_Key_Persistence {

	/** Register the REST save boundary before formula validation. */
	public function register_hooks(): void {
		add_filter( 'rest_pre_insert_pwforms_form', array( $this, 'persist_keys' ), 5, 2 );
	}

	/**
	 * Persist missing or duplicated keys in prepared post content.
	 *
	 * @param mixed $prepared_post Prepared post object or prior error.
	 * @param mixed $request       Request.
	 */
	public function persist_keys( mixed $prepared_post, mixed $request ): mixed {
		unset( $request );
		if ( ! is_object( $prepared_post ) || ! isset( $prepared_post->post_content ) || ! is_string( $prepared_post->post_content ) ) {
			return $prepared_post;
		}

		$blocks = parse_blocks( $prepared_post->post_content );
		$fields = array();
		$this->collect_fields( $blocks, $fields );
		$keys   = Field_Key::assign( $fields );
		$cursor = 0;
		$this->write_keys( $blocks, $keys, $cursor );
		$this->write_page_indexes( $blocks );

		$prepared_post->post_content = serialize_blocks( $blocks );
		return $prepared_post;
	}

	/**
	 * Write contiguous indexes to root Form Pages in document order.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed root blocks.
	 */
	private function write_page_indexes( array &$blocks ): void {
		$page_index = 0;
		foreach ( $blocks as &$block ) {
			if ( 'pwforms/page' !== (string) ( $block['blockName'] ?? '' ) ) {
				continue;
			}
			$block['attrs']              = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$block['attrs']['pageIndex'] = $page_index;
			++$page_index;
		}
		unset( $block );
	}

	/**
	 * Collect field descriptors in document order.
	 *
	 * @param array<int, array<string, mixed>>                           $blocks Parsed blocks.
	 * @param array<int, array{label: string, fieldKey: string}>         $fields Field descriptors.
	 */
	private function collect_fields( array $blocks, array &$fields ): void {
		foreach ( $blocks as $block ) {
			if ( $this->is_field( (string) ( $block['blockName'] ?? '' ) ) ) {
				$attrs    = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				$fields[] = array(
					'label'    => (string) ( $attrs['label'] ?? '' ),
					'fieldKey' => (string) ( $attrs['fieldKey'] ?? '' ),
				);
			}
			$this->collect_fields( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array(), $fields );
		}
	}

	/**
	 * Write resolved keys back to parsed blocks.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param list<string>                     $keys Resolved keys.
	 */
	private function write_keys( array &$blocks, array $keys, int &$cursor ): void {
		foreach ( $blocks as &$block ) {
			if ( $this->is_field( (string) ( $block['blockName'] ?? '' ) ) ) {
				$block['attrs']             = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				$block['attrs']['fieldKey'] = $keys[ $cursor ] ?? Field_Key::EMPTY_LABEL_KEY;
				++$cursor;
			}
			if ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$this->write_keys( $block['innerBlocks'], $keys, $cursor );
			}
		}
		unset( $block );
	}

	private function is_field( string $name ): bool {
		return in_array( $name, array( 'pwforms/textfield', 'pwforms/textarea', 'pwforms/single-checkbox', 'pwforms/multiple-checkboxes', 'pwforms/radio-buttons', 'pwforms/dropdown' ), true );
	}
}
