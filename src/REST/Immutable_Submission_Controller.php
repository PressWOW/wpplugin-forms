<?php
/**
 * Read-only REST controller for accepted and in-progress submissions.
 *
 * @package PressWOW\Forms\REST
 */

declare( strict_types=1 );

namespace PressWOW\Forms\REST;

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Submission_Post_Type;

/**
 * Keeps the administrative submission read model separate from lifecycle writes.
 *
 * The Forms lifecycle writes through its server-side services. The core post
 * endpoint exists only so administrators and test/operations tooling can inspect
 * and erase records. Authentication method does not change that contract.
 */
final class Immutable_Submission_Controller extends \WP_REST_Posts_Controller {
	/** @var array<int, string> Forms-owned keys in the administrator read projection. */
	private const READABLE_META_KEYS = array(
		Meta_Keys::SUBMISSION_FORM_ID,
		Meta_Keys::SUBMISSION_SOURCE_ID,
		Meta_Keys::SUBMISSION_EMBED_KEY,
		Meta_Keys::SUBMISSION_PAGE_URL,
		Meta_Keys::SUBMISSION_SOURCE_URL,
		Meta_Keys::SUBMISSION_PAGE_TITLE,
		Meta_Keys::SUBMISSION_PAYLOAD,
		Meta_Keys::SUBMISSION_LABELS,
		Meta_Keys::SUBMISSION_EMAIL_SENT,
		Meta_Keys::SUBMISSION_EMAIL_ERROR,
		Meta_Keys::SUBMISSION_SUBMITTED_AT,
		Meta_Keys::SUBMISSION_ACTION_RESULTS,
		Meta_Keys::STARTED_AT,
		Meta_Keys::CURRENT_PAGE,
	);
	/**
	 * Add the administrator-only metadata projection to a REST response.
	 *
	 * Core's post-meta field uses `edit_post_meta` for both reads and writes. An
	 * immutable record cannot grant that capability, so this controller assembles
	 * the read model from only metadata explicitly registered with `show_in_rest`.
	 *
	 * @param \WP_Post         $item    Submission post.
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function prepare_item_for_response( $item, $request ) {
		$response = parent::prepare_item_for_response( $item, $request );
		$data     = $response->get_data();

		if ( array_key_exists( 'meta', $data ) ) {
			$data['meta'] = $this->rest_visible_meta( $item->ID, $request );
			$response->set_data( $data );
		}

		return $response;
	}

	/**
	 * Require the administrator inspection capability for a collection.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return true|\WP_Error
	 */
	public function get_items_permissions_check( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		return $this->can_inspect();
	}

	/**
	 * Require the administrator inspection capability for one record.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return true|\WP_Error
	 */
	public function get_item_permissions_check( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		return $this->can_inspect();
	}

	/**
	 * Human and authenticated API callers cannot create lifecycle records.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_Error
	 */
	public function create_item_permissions_check( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		return $this->immutable_error();
	}

	/**
	 * Accepted and draft lifecycle records cannot be rewritten through core REST.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_Error
	 */
	public function update_item_permissions_check( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		return $this->immutable_error();
	}

	/**
	 * Permit the administrator read projection in core's `context=edit` list.
	 *
	 * WordPress filters every item in an edit-context collection through this
	 * method even after the collection permission callback has succeeded. Actual
	 * update requests remain categorically denied above.
	 *
	 * @param \WP_Post $post Submission post.
	 * @return bool
	 */
	protected function check_update_permission( $post ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		return current_user_can( 'manage_options' );
	}

	/**
	 * Preserve the explicit administrator erasure/delete operation.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return true|\WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		$permission = $this->can_inspect();
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		return parent::delete_item_permissions_check( $request );
	}

	/**
	 * Check the single administrative read/erase boundary.
	 *
	 * @return true|\WP_Error
	 */
	private function can_inspect() {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		return new \WP_Error(
			'rest_cannot_inspect_submissions',
			__( 'Sorry, you are not allowed to inspect form submissions.', 'presswow-forms' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Build the stable immutable-resource error.
	 *
	 * @return \WP_Error
	 */
	private function immutable_error(): \WP_Error {
		return new \WP_Error(
			'rest_submission_immutable',
			__( 'Form submissions can only be written by the Forms lifecycle.', 'presswow-forms' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Read the explicit Forms-owned administrative metadata projection.
	 *
	 * Never enumerate registered keys here. Another plugin may attach a
	 * REST-visible key to the submission type with a denying authorization
	 * callback; this controller must not bypass that foreign boundary.
	 *
	 * @param int              $post_id Submission ID.
	 * @param \WP_REST_Request $request Request object.
	 * @return array<string, mixed>
	 */
	private function rest_visible_meta( int $post_id, \WP_REST_Request $request ): array {
		$meta_fields = new \WP_REST_Post_Meta_Fields( Submission_Post_Type::POST_TYPE );
		$properties  = $meta_fields->get_field_schema()['properties'];
		$values      = array();

		foreach ( self::READABLE_META_KEYS as $key ) {
			if ( ! isset( $properties[ $key ] ) ) {
				continue;
			}

			$stored = get_post_meta( $post_id, $key, false );
			$value  = empty( $stored ) ? $properties[ $key ]['default'] : $stored[0];

			$values[ $key ] = \WP_REST_Meta_Fields::prepare_value(
				$value,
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
