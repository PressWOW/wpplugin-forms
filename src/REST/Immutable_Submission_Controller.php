<?php
/**
 * Read-only REST controller for accepted and in-progress submissions.
 *
 * @package PressWOW\Forms\REST
 */

declare( strict_types=1 );

namespace PressWOW\Forms\REST;

use PressWOW\Forms\Meta_Keys;

/**
 * Keeps the administrative submission read model separate from lifecycle writes.
 */
final class Immutable_Submission_Controller extends \WP_REST_Posts_Controller {

	/** @var array<int, string> Forms-owned keys in the administrator read projection. */
	private const READABLE_META_KEYS = array(
		Meta_Keys::SUBMISSION_FORM_ID,
		Meta_Keys::SUBMISSION_SOURCE_ID,
		Meta_Keys::SUBMISSION_EMBED_ID,
		Meta_Keys::SUBMISSION_PAGE_URL,
		Meta_Keys::SUBMISSION_SOURCE_URL,
		Meta_Keys::SUBMISSION_PAGE_TITLE,
		Meta_Keys::SUBMISSION_PAYLOAD,
		Meta_Keys::SUBMISSION_LABELS,
		Meta_Keys::SUBMISSION_SUBMITTED_AT,
		Meta_Keys::SUBMISSION_ACTION_RESULTS,
		Meta_Keys::STARTED_AT,
		Meta_Keys::CURRENT_PAGE,
	);

	/** @inheritDoc */
	public function prepare_item_for_response( $item, $request ) {
		$response = parent::prepare_item_for_response( $item, $request );
		$data     = $response->get_data();
		if ( array_key_exists( 'meta', $data ) ) {
			$data['meta'] = $this->rest_visible_meta( $item->ID, $request );
			$response->set_data( $data );
		}

		return $response;
	}

	/** @inheritDoc */
	public function get_items_permissions_check( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		return $this->can_inspect();
	}

	/** @inheritDoc */
	public function get_item_permissions_check( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		return $this->can_inspect();
	}

	/**
	 * Block REST creation of submissions.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_Error
	 */
	public function create_item_permissions_check( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		return $this->immutable_error();
	}

	/**
	 * Block REST updates to submissions.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_Error
	 */
	public function update_item_permissions_check( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		return $this->immutable_error();
	}

	/** @inheritDoc */
	protected function check_update_permission( $post ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		return current_user_can( 'manage_options' );
	}

	/** @inheritDoc */
	public function delete_item_permissions_check( $request ) {
		$permission = $this->can_inspect();

		return is_wp_error( $permission ) ? $permission : parent::delete_item_permissions_check( $request );
	}

	/** @return true|\WP_Error */
	private function can_inspect() {
		return current_user_can( 'manage_options' )
			? true
			: new \WP_Error( 'rest_cannot_inspect_submissions', __( 'Sorry, you are not allowed to inspect form submissions.', 'presswow-forms' ), array( 'status' => rest_authorization_required_code() ) );
	}

	private function immutable_error(): \WP_Error {
		return new \WP_Error( 'rest_submission_immutable', __( 'Form submissions can only be written by the Forms lifecycle.', 'presswow-forms' ), array( 'status' => 403 ) );
	}

	/**
	 * @param \WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	private function rest_visible_meta( int $post_id, \WP_REST_Request $request ): array {
		$properties = $this->meta->get_field_schema()['properties'];
		$values     = array();
		foreach ( self::READABLE_META_KEYS as $key ) {
			if ( ! isset( $properties[ $key ] ) ) {
				continue;
			}
			$stored         = get_post_meta( $post_id, $key, false );
			$values[ $key ] = \WP_REST_Meta_Fields::prepare_value(
				empty( $stored ) ? $properties[ $key ]['default'] : $stored[0],
				$request,
				array(
					'single' => true,
					'schema' => $properties[ $key ],
				)
			);
		}

		return $values;
	}
}
