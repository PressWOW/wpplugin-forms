<?php
/**
 * Authoritative choice-option identity validation.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/** Rejects ambiguous submitted values before a form document is persisted. */
final class Choice_Option_Persistence_Validator {

	/**
	 * Validate one Forms REST create/update request.
	 *
	 * @param mixed $prepared_post Prepared post or prior WP_Error.
	 * @param mixed $request       REST request.
	 * @return mixed
	 */
	public function validate_request( mixed $prepared_post, mixed $request ): mixed {
		if ( is_wp_error( $prepared_post ) || ! $request instanceof \WP_REST_Request ) {
			return $prepared_post;
		}

		$content = $request->get_param( 'content' );
		if ( is_array( $content ) ) {
			$content = $content['raw'] ?? '';
		}
		if ( ! is_string( $content ) || '' === $content ) {
			return $prepared_post;
		}

		return $this->validate_blocks( parse_blocks( $content ) ) ?? $prepared_post;
	}

	/**
	 * Reject invalid choice rows before the core autosave controller mutates a revision.
	 *
	 * Core autosaves do not propagate a WP_Error returned by their parent post
	 * controller's preparation method. This mirrors the document-structure
	 * preflight at the dispatch boundary, after permissions and before mutation.
	 *
	 * @param mixed $dispatch_result Existing dispatch override.
	 * @param mixed $request         Matched request.
	 * @return mixed
	 */
	public function validate_autosave_dispatch( mixed $dispatch_result, mixed $request ): mixed {
		if ( null !== $dispatch_result || ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() ) {
			return $dispatch_result;
		}

		if ( 1 !== preg_match( '#^/wp/v2/pwforms_form/\d+/autosaves/?$#', $request->get_route() ) ) {
			return $dispatch_result;
		}

		$result = $this->validate_request( (object) array(), $request );
		return is_wp_error( $result ) ? $result : $dispatch_result;
	}

	/** @param array<int, mixed> $blocks Parsed blocks. */
	private function validate_blocks( array $blocks ): ?\WP_Error {
		$choice_blocks = array( 'pwforms/dropdown', 'pwforms/multiple-checkboxes', 'pwforms/radio-buttons' );
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			if ( in_array( $block['blockName'] ?? '', $choice_blocks, true ) ) {
				$error = $this->validate_options(
					is_array( $block['attrs']['options'] ?? null ) ? $block['attrs']['options'] : array(),
					(string) ( $block['attrs']['label'] ?? __( 'Untitled choice field', 'presswow-forms' ) )
				);
				if ( null !== $error ) {
					return $error;
				}
			}

			$error = $this->validate_blocks( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() );
			if ( null !== $error ) {
				return $error;
			}
		}

		return null;
	}

	/** @param array<int, mixed> $options Raw choice options. */
	private function validate_options( array $options, string $field_label ): ?\WP_Error {
		$positions = array();
		foreach ( $options as $index => $option ) {
			if ( ! is_array( $option ) ) {
				return $this->incomplete_option_error( $field_label, $index, 'row' );
			}
			$label = Choice_Option_Normalizer::normalize_text( $option['label'] ?? '' );
			$value = Choice_Option_Normalizer::normalize_text( $option['value'] ?? '' );
			if ( '' === $label ) {
				return $this->incomplete_option_error( $field_label, $index, 'label' );
			}
			if ( '' === $value ) {
				return $this->incomplete_option_error( $field_label, $index, 'value' );
			}
			$positions[ $value ][] = $index + 1;
		}

		foreach ( $positions as $value => $rows ) {
			if ( count( $rows ) < 2 ) {
				continue;
			}
			return new \WP_Error(
				'pwforms_duplicate_choice_value',
				sprintf(
					/* translators: 1: field label, 2: duplicate submitted value, 3: option positions. */
					__( '%1$s uses the submitted value “%2$s” more than once (options %3$s). Enter a unique value for each option.', 'presswow-forms' ),
					sanitize_text_field( $field_label ),
					$value,
					implode( ', ', $rows )
				),
				array( 'status' => 400 )
			);
		}

		return null;
	}

	/** Build the stable REST error for an incomplete authored option row. */
	private function incomplete_option_error( string $field_label, int $index, string $field ): \WP_Error {
		$requirement = match ( $field ) {
			'label' => __( 'a visible label', 'presswow-forms' ),
			'value' => __( 'a submitted value', 'presswow-forms' ),
			default => __( 'a label and submitted value', 'presswow-forms' ),
		};

		return new \WP_Error(
			'pwforms_incomplete_choice_option',
			sprintf(
				/* translators: 1: field label, 2: option position, 3: missing requirement. */
				__( '%1$s option %2$d needs %3$s. Complete or remove the option before saving.', 'presswow-forms' ),
				sanitize_text_field( $field_label ),
				$index + 1,
				$requirement
			),
			array( 'status' => 400 )
		);
	}
}
