<?php
/**
 * REST persistence boundary for exact formula source.
 *
 * @package PressWOW\Forms\Services\Formulas
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Formulas;

use PressWOW\Forms\Meta_Keys;

/**
 * Rejects unsafe formula-bearing source before WordPress sanitizers can rewrite it.
 */
final class Formula_Persistence_Validator {
	private Formula_Source_Validator $source_validator;
	private Formula_Source_Catalog $catalog;
	private Formula_Reference_Canonicalizer $canonicalizer;

	public function __construct(
		Formula_Source_Validator $source_validator = new Formula_Source_Validator(),
		?Formula_Source_Catalog $catalog = null,
		?Formula_Reference_Canonicalizer $canonicalizer = null
	) {
		$this->source_validator = $source_validator;
		$this->catalog          = $catalog ?? new Formula_Source_Catalog();
		$this->canonicalizer    = $canonicalizer ?? new Formula_Reference_Canonicalizer( $this->catalog );
	}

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

		$post_id  = absint( $request['id'] ?? 0 );
		$content  = $request->get_param( 'content' );
		$has_body = $request->has_param( 'content' );
		if ( ! $has_body && $post_id > 0 ) {
			$content = (string) get_post_field( 'post_content', $post_id, 'raw' );
		}
		if ( is_array( $content ) ) {
			$content = $content['raw'] ?? '';
		}
		$blocks = is_string( $content ) && '' !== $content ? parse_blocks( $content ) : array();

		$meta        = $request->get_param( 'meta' );
		$has_actions = is_array( $meta ) && array_key_exists( Meta_Keys::ACTIONS, $meta );
		$actions     = $has_actions ? $meta[ Meta_Keys::ACTIONS ] : array();
		if ( ! $has_actions && $post_id > 0 ) {
			$actions = get_post_meta( $post_id, Meta_Keys::ACTIONS, true );
		}
		$actions = is_array( $actions ) ? $actions : array();
		$error   = null;
		$this->catalog->transform(
			$blocks,
			$actions,
			function ( string $source, array $context ) use ( &$error ): string {
				if ( null !== $error ) {
					return $source;
				}
				$error = $this->validate_source( $source, (string) ( $context['kind'] ?? 'template' ) );
				return $source;
			}
		);
		if ( null !== $error ) {
			return $error;
		}

		$this->canonicalize_request( $prepared_post, $request );
		return $prepared_post;
	}

	/** Canonicalize exact sources after validation and before WordPress writes. */
	private function canonicalize_request( mixed $prepared_post, \WP_REST_Request $request ): void {
		$post_id           = absint( $request['id'] ?? 0 );
		$content_was_sent  = $request->has_param( 'content' );
		$meta              = $request->get_param( 'meta' );
		$actions_were_sent = is_array( $meta ) && array_key_exists( Meta_Keys::ACTIONS, $meta );
		$prepared_content  = is_object( $prepared_post ) && is_string( $prepared_post->post_content ?? null )
			? $prepared_post->post_content
			: $this->request_content( $request );
		$proposed_content  = $content_was_sent
			? $prepared_content
			: ( $post_id > 0 ? (string) get_post_field( 'post_content', $post_id, 'raw' ) : '' );
		$previous_content  = $post_id > 0 ? (string) get_post_field( 'post_content', $post_id, 'raw' ) : '';
		$previous_actions  = $post_id > 0 ? get_post_meta( $post_id, Meta_Keys::ACTIONS, true ) : array();
		$proposed_actions  = $actions_were_sent ? $meta[ Meta_Keys::ACTIONS ] : $previous_actions;
		$blocks            = '' !== $proposed_content ? parse_blocks( $proposed_content ) : array();
		$actions           = is_array( $proposed_actions ) ? $proposed_actions : array();
		$old_blocks        = '' !== $previous_content ? parse_blocks( $previous_content ) : array();
		$old_actions       = is_array( $previous_actions ) ? $previous_actions : array();

		$this->canonicalizer->canonicalize( $blocks, $actions, $old_blocks, $old_actions );

		if ( $content_was_sent ) {
			$content = serialize_blocks( $blocks );
			if ( is_object( $prepared_post ) ) {
				$prepared_post->post_content = $content;
			}
			$request->set_param( 'content', $content );
		}
		if ( $actions_were_sent || $content_was_sent ) {
			$meta                       = is_array( $meta ) ? $meta : array();
			$meta[ Meta_Keys::ACTIONS ] = $actions;
			$request->set_param( 'meta', $meta );
		}
	}

	private function request_content( \WP_REST_Request $request ): string {
		$content = $request->get_param( 'content' );
		if ( is_array( $content ) ) {
			$content = $content['raw'] ?? '';
		}
		return is_string( $content ) ? $content : '';
	}

	private function validate_source( string $source, string $kind ): ?\WP_Error {
		$result = 'expression' === $kind
			? $this->source_validator->validate_expression( $source )
			: $this->source_validator->validate_template( $source );
		if ( $result->success ) {
			return null;
		}
		return new \WP_Error(
			(string) $result->error,
			__( 'The form contains formula source that cannot be stored safely.', 'presswow-forms' ),
			array( 'status' => 400 )
		);
	}
}
