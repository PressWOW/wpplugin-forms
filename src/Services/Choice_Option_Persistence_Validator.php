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

	private const CHOICE_BLOCKS = array(
		'pwforms/dropdown'            => true,
		'pwforms/multiple-checkboxes' => true,
		'pwforms/radio-buttons'       => true,
	);

	/** Validate one Forms REST create/update request. */
	public function validate_request( mixed $prepared_post, mixed $request ): mixed {
		if ( is_wp_error( $prepared_post ) || ! $request instanceof \WP_REST_Request ) {
			return $prepared_post;
		}

		$content = Form_Document_Structure_Validator::extract_rest_content( $request );
		if ( null === $content || '' === $content ) {
			return $prepared_post;
		}

		return $this->validate_blocks( Form_Document_Structure_Validator::parse_blocks_cached( $content ) ) ?? $prepared_post;
	}

	/** Reject invalid choice rows before the core autosave controller mutates a revision. */
	public function validate_autosave_dispatch( mixed $dispatch_result, mixed $request ): mixed {
		return Form_Document_Structure_Validator::autosave_dispatch_preflight( $dispatch_result, $request, array( $this, 'validate_request' ) );
	}

	/** @param array<int, mixed> $blocks Parsed blocks. */
	private function validate_blocks( array $blocks ): ?\WP_Error {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$name = (string) ( $block['blockName'] ?? '' );
			if ( isset( self::CHOICE_BLOCKS[ $name ] ) ) {
				$error = $this->validate_options(
					is_array( $block['attrs']['options'] ?? null ) ? $block['attrs']['options'] : array(),
					(string) ( $block['attrs']['label'] ?? __( 'Untitled choice field', 'presswow-forms' ) )
				);
				if ( null !== $error ) {
					return $error;
				}
			}

			$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			if ( array() !== $inner ) {
				$error = $this->validate_blocks( $inner );
				if ( null !== $error ) {
					return $error;
				}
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
			if ( '' === $label || '' === $value ) {
				return $this->incomplete_option_error( $field_label, $index, '' === $label ? 'label' : 'value' );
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
