<?php
/** Pre-mutation validation for Form revision restoration. */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\PostTypes\Form_Post_Type;

/** Keeps invalid historical Form graphs out of the live parent post. */
final class Form_Revision_Restore_Guard {
	/** @var null|array{parent_id: int, revision_id: int, content: string} */
	private static ?array $active_restore = null;

	public function __construct(
		private Form_Document_Structure_Validator $validator = new Form_Document_Structure_Validator()
	) {}

	/**
	 * Restore one revision inside the exact request-scoped validation boundary.
	 *
	 * @param int|\WP_Post  $revision Revision ID or revision object.
	 * @param string[]|null $fields   Optional fields to restore.
	 * @return int|false|null|\WP_Error
	 */
	public function restore_revision( int|\WP_Post $revision, ?array $fields = null ): int|false|null|\WP_Error {
		$revision_post = wp_get_post_revision( $revision );
		if ( ! $revision_post ) {
			return new \WP_Error( 'pwforms_invalid_revision', __( 'The requested form revision does not exist.', 'presswow-forms' ) );
		}

		$restore_fields = $fields ?? array_keys( _wp_post_revision_fields( $revision_post ) );
		$parent         = get_post( $revision_post->post_parent );
		if ( ! $parent || Form_Post_Type::POST_TYPE !== $parent->post_type || ! in_array( 'post_content', $restore_fields, true ) ) {
			return wp_restore_post_revision( $revision_post, $restore_fields );
		}

		$previous             = self::$active_restore;
		self::$active_restore = array(
			'parent_id'   => (int) $parent->ID,
			'revision_id' => (int) $revision_post->ID,
			'content'     => (string) $revision_post->post_content,
		);

		try {
			return wp_restore_post_revision( $revision_post, $restore_fields );
		} finally {
			self::$active_restore = $previous;
		}
	}

	/** Veto an invalid Form write only while restore_revision() owns this pair. */
	public function prevent_invalid_restore( mixed $maybe_empty, mixed $postarr ): bool {
		$maybe_empty_bool = (bool) $maybe_empty;
		$intent           = self::$active_restore;
		if ( $maybe_empty_bool || null === $intent || ! is_array( $postarr ) ) {
			return $maybe_empty_bool;
		}

		$post_id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		if ( Form_Post_Type::POST_TYPE !== ( $postarr['post_type'] ?? '' ) || $intent['parent_id'] !== $post_id ) {
			return false;
		}

		$content = isset( $postarr['post_content'] ) ? wp_unslash( (string) $postarr['post_content'] ) : '';
		$error   = ! hash_equals( $intent['content'], $content )
			? new \WP_Error(
				'pwforms_revision_restore_changed',
				__( 'The form revision changed while it was being restored. Try again.', 'presswow-forms' ),
				array( 'status' => 409 )
			)
			: $this->validator->validate_content( $content );

		if ( null === $error ) {
			return false;
		}

		do_action( 'pwforms_form_revision_restore_rejected', $error, $post_id, $intent['revision_id'], $postarr );
		return true;
	}

	/** Own a valid Form restore from revision.php before core's switch runs. */
	public function guard_admin_restore(): void {
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified before mutation below.
			? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			: '';
		if ( 'restore' !== $action ) {
			return;
		}

		$revision_id = isset( $_REQUEST['revision'] ) && is_scalar( $_REQUEST['revision'] ) ? absint( $_REQUEST['revision'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$pair        = $this->form_revision_pair( $revision_id );
		if ( null === $pair ) {
			return;
		}

		[ $revision, $parent ] = $pair;
		if (
			! current_user_can( 'edit_post', $parent->ID )
			|| ( ! wp_revisions_enabled( $parent ) && ! wp_is_post_autosave( $revision ) )
			|| wp_check_post_lock( $parent->ID )
		) {
			return;
		}

		check_admin_referer( 'restore-post_' . $revision_id );
		$error = $this->validator->validate_content( (string) $revision->post_content );
		if ( null !== $error ) {
			$this->die_with_error( $error );
		}

		$result = $this->restore_revision( $revision_id );
		if ( is_wp_error( $result ) || ! $result ) {
			$this->die_with_error(
				is_wp_error( $result )
					? $result
					: new \WP_Error( 'pwforms_revision_restore_failed', __( 'The form revision could not be restored.', 'presswow-forms' ) )
			);
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'message'  => 5,
					'revision' => $revision_id,
				),
				get_edit_post_link( $parent->ID, 'url' )
			)
		);
		exit;
	}

	/** Validate a Form revision for diagnostics without entering restore scope. */
	public function validate_revision( int $revision_id, bool $require_capability = false ): ?\WP_Error {
		$pair = $this->form_revision_pair( $revision_id );
		if ( null === $pair || ( $require_capability && ! current_user_can( 'edit_post', $pair[1]->ID ) ) ) {
			return null;
		}

		return $this->validator->validate_content( (string) $pair[0]->post_content );
	}

	/** @return array{0: \WP_Post, 1: \WP_Post}|null */
	private function form_revision_pair( int $revision_id ): ?array {
		$revision = wp_get_post_revision( $revision_id );
		if ( ! $revision instanceof \WP_Post ) {
			return null;
		}

		$parent = get_post( $revision->post_parent );
		return $parent instanceof \WP_Post && Form_Post_Type::POST_TYPE === $parent->post_type
			? array( $revision, $parent )
			: null;
	}

	private function die_with_error( \WP_Error $error ): never {
		wp_die(
			esc_html( $error->get_error_message() ),
			esc_html__( 'This form revision cannot be restored', 'presswow-forms' ),
			array(
				'response'  => 400,
				'back_link' => true,
			)
		);
	}
}
