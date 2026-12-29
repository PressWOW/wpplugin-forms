<?php
/**
 * WordPress-native submission attempt helpers.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Submission_Post_Type;

/** Finds and reconciles attempt UUIDs stored on submission posts. */
final class Submission_Attempt_Meta {

	private const MAX_PUBLIC_RESPONSE_BYTES = 65536;

	/** Return a canonical UUID v4 or a typed validation error. */
	public function validate( string $attempt_id ): string|\WP_Error {
		$attempt_id = strtolower( trim( $attempt_id ) );
		return wp_is_uuid( $attempt_id, 4 )
			? $attempt_id
			: new \WP_Error( 'pwforms_invalid_attempt_id', __( 'The submission attempt identifier is invalid.', 'presswow-forms' ), array( 'status' => 400 ) );
	}

	/** Find the one submission post identified by an attempt UUID. */
	public function find( string $attempt_id ): \WP_Post|\WP_Error|null {
		$ids = get_posts(
			array(
				'post_type'              => Submission_Post_Type::POST_TYPE,
				'post_status'            => array( 'draft', 'publish', 'private', 'trash' ),
				'posts_per_page'         => 2,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'meta_key'               => Meta_Keys::SUBMISSION_ATTEMPT_ID,
				'meta_value'             => $attempt_id,
			)
		);
		if ( 1 < count( $ids ) ) {
			$this->diagnose( 'duplicate', $attempt_id, array_map( 'intval', array_slice( $ids, 0, 2 ) ) );
			return $this->inconsistent_error();
		}
		if ( array() === $ids ) {
			return null;
		}

		$post = get_post( (int) $ids[0] );
		if ( ! $post instanceof \WP_Post ) {
			return $this->inconsistent_error();
		}
		if ( 'trash' === $post->post_status ) {
			$this->diagnose( 'trashed', $attempt_id, array( $post->ID ) );
			return $this->inconsistent_error();
		}
		return $post;
	}

	/** Persist the attempt identity immediately after post creation. */
	public function attach( int $submission_id, string $attempt_id, string $payload_hash, string $state ): bool {
		$ok   = true;
		$meta = array(
			Meta_Keys::SUBMISSION_ATTEMPT_ID      => $attempt_id,
			Meta_Keys::SUBMISSION_PAYLOAD_HASH    => $payload_hash,
			Meta_Keys::SUBMISSION_LIFECYCLE_STATE => $state,
		);
		foreach ( $meta as $key => $expected ) {
			$stored = add_post_meta( $submission_id, $key, wp_slash( $expected ), true )
				|| hash_equals( $expected, (string) get_post_meta( $submission_id, $key, true ) );
			$ok     = $ok && $stored;
		}
		return $ok;
	}

	/**
	 * Build an HMAC of the canonical normalized payload and sensitive values.
	 *
	 * @param array<string, mixed> $payload   Canonical ordinary values.
	 * @param array<string, mixed> $sensitive Canonical sensitive values.
	 */
	public function payload_hash( array $payload, array $sensitive = array() ): string {
		$encoded = wp_json_encode(
			Schema_Value_Guard::canonicalize(
				array(
					'payload'   => $payload,
					'sensitive' => $sensitive,
				)
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		return hash_hmac( 'sha256', is_string( $encoded ) ? $encoded : '', wp_salt( 'auth' ) );
	}

	/** Confirm immutable request ownership for one submission post. */
	public function matches( int $submission_id, string $payload_hash, int $form_id, int $source_id, string $embed_id ): bool {
		$stored_hash = (string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD_HASH, true );
		return '' !== $stored_hash
			&& hash_equals( $stored_hash, $payload_hash )
			&& (int) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FORM_ID, true ) === $form_id
			&& (int) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ) === $source_id
			&& hash_equals( $embed_id, (string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_EMBED_ID, true ) );
	}

	/** Store a bounded lifecycle state on the authoritative post. */
	public function set_state( int $submission_id, string $state ): bool {
		if ( ! in_array( $state, array( 'draft', 'stored', 'hooked', 'actions_completed', 'completed' ), true ) ) {
			return false;
		}
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_LIFECYCLE_STATE, wp_slash( $state ) );
		return hash_equals( $state, (string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_LIFECYCLE_STATE, true ) );
	}

	/** Replace the draft's empty-payload hash with its terminal canonical hash. */
	public function finalize_payload_hash( int $submission_id, string $payload_hash ): bool {
		if ( in_array( (string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_LIFECYCLE_STATE, true ), array( 'draft', 'stored' ), true ) ) {
			update_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD_HASH, wp_slash( $payload_hash ) );
		}
		return hash_equals( $payload_hash, (string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD_HASH, true ) );
	}

	/** @return array<string, mixed>|\WP_Error|null */
	public function public_result( int $submission_id ): array|\WP_Error|null {
		$stored = get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PUBLIC_RESPONSE, true );
		if ( ! is_array( $stored ) || array() === $stored ) {
			return null;
		}
		if ( is_array( $stored['error'] ?? null ) ) {
			$error = $stored['error'];
			return new \WP_Error(
				(string) ( $error['code'] ?? 'pwforms_submission_persistence_failed' ),
				(string) ( $error['message'] ?? '' ),
				is_array( $error['data'] ?? null ) ? $error['data'] : array( 'status' => 500 )
			);
		}
		return is_array( $stored['response'] ?? null ) ? $stored['response'] : null;
	}

	/** @param array<string, mixed>|\WP_Error $result Public result. */
	public function store_public_result( int $submission_id, array|\WP_Error $result ): bool {
		$stored  = $result instanceof \WP_Error
			? array(
				'error' => array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
					'data'    => $result->get_error_data(),
				),
			)
			: array( 'response' => $result );
		$encoded = wp_json_encode( $stored );
		if ( ! is_string( $encoded ) || self::MAX_PUBLIC_RESPONSE_BYTES < strlen( $encoded ) ) {
			$this->diagnose( 'response_too_large', (string) get_post_meta( $submission_id, Meta_Keys::SUBMISSION_ATTEMPT_ID, true ), array( $submission_id ) );
			return false;
		}
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_PUBLIC_RESPONSE, wp_slash( $stored ) );
		return get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PUBLIC_RESPONSE, true ) === $stored;
	}

	/** Remove frozen action settings after a terminal result makes them unnecessary. */
	public function scrub_terminal_settings( int $submission_id ): bool {
		delete_post_meta( $submission_id, Meta_Keys::EFFECTIVE_SETTINGS );
		delete_post_meta( $submission_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION );
		return ! metadata_exists( 'post', $submission_id, Meta_Keys::EFFECTIVE_SETTINGS )
			&& ! metadata_exists( 'post', $submission_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION );
	}

	/** Deterministically reproduce a draft bearer after a lost create response. */
	public function token( string $attempt_id ): string {
		return hash_hmac( 'sha256', "pwforms-response-token\n" . $attempt_id, wp_salt( 'auth' ) );
	}

	public function conflict_error(): \WP_Error {
		return new \WP_Error( 'pwforms_attempt_payload_conflict', __( 'This submission attempt was already used with different form data.', 'presswow-forms' ), array( 'status' => 409 ) );
	}

	public function inconsistent_error(): \WP_Error {
		return new \WP_Error( 'pwforms_attempt_inconsistent', __( 'This submission attempt could not be resumed safely. Please retry or contact support.', 'presswow-forms' ), array( 'status' => 409 ) );
	}

	/** @param array<int, int> $submission_ids Matching submission IDs. */
	private function diagnose( string $reason, string $attempt_id, array $submission_ids ): void {
		$diagnostic = array(
			'reason'         => sanitize_key( $reason ),
			'attempt_prefix' => substr( $attempt_id, 0, 8 ),
			'submission_ids' => array_slice( array_map( 'absint', $submission_ids ), 0, 2 ),
		);
		do_action( 'pwforms_submission_attempt_diagnostic', $diagnostic );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Bounded lifecycle corruption diagnostic without submitted values.
		error_log( 'PressWOW Forms submission attempt inconsistency: ' . wp_json_encode( $diagnostic ) );
	}
}
