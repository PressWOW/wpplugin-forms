<?php
/**
 * REST persistence boundary for exact formula source.
 *
 * @package PressWOW\Forms\Services\Formulas
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Formulas;

use PressWOW\Forms\Meta_Keys;

/** Rejects unsafe formula-bearing source before WordPress sanitizers can rewrite it. */
final class Formula_Persistence_Validator {
	private Formula_Source_Catalog $catalog;
	private Formula_Reference_Canonicalizer $canonicalizer;

	public function __construct(
		private Formula_Source_Validator $source_validator = new Formula_Source_Validator(),
		?Formula_Source_Catalog $catalog = null,
		?Formula_Reference_Canonicalizer $canonicalizer = null
	) {
		$this->catalog       = $catalog ?? new Formula_Source_Catalog();
		$this->canonicalizer = $canonicalizer ?? new Formula_Reference_Canonicalizer( $this->catalog );
	}

	/** Validate and canonicalize one Forms REST create/update request. */
	public function validate_request( mixed $prepared_post, mixed $request ): mixed {
		if ( is_wp_error( $prepared_post ) || ! $request instanceof \WP_REST_Request ) {
			return $prepared_post;
		}

		$post_id           = absint( $request['id'] ?? 0 );
		$content_was_sent  = $request->has_param( 'content' );
		$stored_content    = $post_id > 0 ? (string) get_post_field( 'post_content', $post_id, 'raw' ) : '';
		$param_content     = $request->get_param( 'content' );
		$sent_content      = is_array( $param_content ) ? (string) ( $param_content['raw'] ?? '' ) : ( is_string( $param_content ) ? $param_content : '' );
		$raw_content       = $content_was_sent ? $sent_content : $stored_content;
		$blocks            = '' !== $raw_content ? parse_blocks( $raw_content ) : array();
		$meta              = $request->get_param( 'meta' );
		$actions_were_sent = is_array( $meta ) && array_key_exists( Meta_Keys::ACTIONS, $meta );
		$stored_actions    = $post_id > 0 ? get_post_meta( $post_id, Meta_Keys::ACTIONS, true ) : array();
		$raw_actions       = $actions_were_sent ? $meta[ Meta_Keys::ACTIONS ] : $stored_actions;
		$actions           = is_array( $raw_actions ) ? $raw_actions : array();

		$error = null;
		$this->catalog->transform(
			$blocks,
			$actions,
			function ( string $source, array $context ) use ( &$error ): string {
				if ( null === $error ) {
					$result = 'expression' === ( $context['kind'] ?? 'template' )
						? $this->source_validator->validate_expression( $source )
						: $this->source_validator->validate_template( $source );
					if ( ! $result->success ) {
						$error = new \WP_Error( (string) $result->error, __( 'The form contains formula source that cannot be stored safely.', 'presswow-forms' ), array( 'status' => 400 ) );
					}
				}
				return $source;
			}
		);
		if ( null !== $error ) {
			return $error;
		}

		$proposed_content = $content_was_sent && is_object( $prepared_post ) && is_string( $prepared_post->post_content ?? null ) ? $prepared_post->post_content : $raw_content;
		if ( $proposed_content !== $raw_content ) {
			$blocks = '' !== $proposed_content ? parse_blocks( $proposed_content ) : array();
		}

		$previous_content = $content_was_sent ? $stored_content : $raw_content;
		$old_blocks       = $previous_content === $proposed_content ? $blocks : ( '' !== $previous_content ? parse_blocks( $previous_content ) : array() );
		$old_actions      = $actions_were_sent ? ( is_array( $stored_actions ) ? $stored_actions : array() ) : $actions;
		$original_actions = $actions;
		$this->canonicalizer->canonicalize( $blocks, $actions, $old_blocks, $old_actions );

		if ( $content_was_sent ) {
			$content = serialize_blocks( $blocks );
			if ( is_object( $prepared_post ) ) {
				$prepared_post->post_content = $content;
			}
			$request->set_param( 'content', $content );
		}
		if ( $actions_were_sent || ( $post_id > 0 && $actions !== $original_actions ) ) {
			$meta                       = is_array( $meta ) ? $meta : array();
			$meta[ Meta_Keys::ACTIONS ] = $actions;
			$request->set_param( 'meta', $meta );
		}

		return $prepared_post;
	}
}
