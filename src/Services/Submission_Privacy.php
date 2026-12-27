<?php
/**
 * WordPress personal data export and erasure for Forms submissions.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Submission_Post_Type;

/**
 * Finds request email addresses in stored fields and masks them on erasure.
 */
final class Submission_Privacy {

	public const BATCH_SIZE = 20;

	private const DELETED_EMAIL = 'xxxxx@deleted';

	/** Register the WordPress personal data callbacks. */
	public function register_hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * @param mixed $exporters Registered exporters.
	 * @return array<string, mixed>
	 */
	public function register_exporter( mixed $exporters ): array {
		$exporters                   = is_array( $exporters ) ? $exporters : array();
		$exporters['presswow-forms'] = array(
			'exporter_friendly_name' => __( 'PressWOW Forms submissions', 'presswow-forms' ),
			'callback'               => array( $this, 'export_personal_data' ),
		);

		return $exporters;
	}

	/**
	 * @param mixed $erasers Registered erasers.
	 * @return array<string, mixed>
	 */
	public function register_eraser( mixed $erasers ): array {
		$erasers                   = is_array( $erasers ) ? $erasers : array();
		$erasers['presswow-forms'] = array(
			'eraser_friendly_name' => __( 'PressWOW Forms submissions', 'presswow-forms' ),
			'callback'             => array( $this, 'erase_personal_data' ),
		);

		return $erasers;
	}

	/**
	 * Export one bounded page of submissions whose stored fields contain the address.
	 *
	 * @param mixed $email_address Requested email address.
	 * @param mixed $page          One-based page number.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public function export_personal_data( mixed $email_address, mixed $page = 1 ): array {
		$email = is_string( $email_address ) ? $this->normalize_email( $email_address ) : '';
		$page  = is_numeric( $page ) ? (int) $page : 1;
		if ( '' === $email ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$pattern = $this->email_pattern( $email );
		$ids     = $this->submission_ids( $page );
		if ( array() !== $ids ) {
			_prime_post_caches( $ids, false, true );
		}
		$data = array();
		foreach ( $ids as $submission_id ) {
			if ( $this->submission_contains_email( $submission_id, $pattern ) ) {
				$data[] = $this->export_item( $submission_id );
			}
		}

		return array(
			'data' => $data,
			'done' => count( $ids ) < self::BATCH_SIZE,
		);
	}

	/**
	 * Mask one bounded page of matching submissions without deleting records.
	 *
	 * @param mixed $email_address Requested email address.
	 * @param mixed $page          One-based page number.
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 */
	public function erase_personal_data( mixed $email_address, mixed $page = 1 ): array {
		$email = is_string( $email_address ) ? $this->normalize_email( $email_address ) : '';
		$page  = is_numeric( $page ) ? (int) $page : 1;
		if ( '' === $email ) {
			return $this->erasure_result( false, false, array(), true );
		}

		$pattern = $this->email_pattern( $email );
		$ids     = $this->submission_ids( $page );
		if ( array() !== $ids ) {
			_prime_post_caches( $ids, false, true );
		}
		$items_removed  = false;
		$items_retained = false;
		foreach ( $ids as $submission_id ) {
			if ( ! $this->submission_contains_email( $submission_id, $pattern ) ) {
				continue;
			}

			$outcome        = $this->erase_submission_email( $submission_id, $pattern );
			$items_removed  = $items_removed || $outcome['removed'];
			$items_retained = $items_retained || $outcome['retained'];
		}

		$messages = $items_retained
			? array( __( 'One or more Forms submissions could not be fully updated.', 'presswow-forms' ) )
			: array();

		return $this->erasure_result(
			$items_removed,
			$items_retained,
			$messages,
			count( $ids ) < self::BATCH_SIZE
		);
	}

	/**
	 * @return list<int>
	 */
	private function submission_ids( int $page ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => Submission_Post_Type::POST_TYPE,
					'post_status'    => array( 'draft', 'pending', 'publish', 'private', 'trash' ),
					'fields'         => 'ids',
					'posts_per_page' => self::BATCH_SIZE,
					'paged'          => max( 1, $page ),
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'no_found_rows'  => true,
				)
			)
		);
	}

	private function normalize_email( string $email ): string {
		$email = sanitize_email( trim( $email ) );
		return is_email( $email ) ? strtolower( $email ) : '';
	}

	private function email_pattern( string $email ): string {
		$email_character = 'A-Z0-9.!#$%&\'*+/=?^_`{|}\x7E-';
		return '~(?<![' . $email_character . '])' . preg_quote( $email, '~' ) . '(?![' . $email_character . '])~iu';
	}

	private function submission_contains_email( int $submission_id, string $pattern ): bool {
		foreach ( array( Meta_Keys::SUBMISSION_PAYLOAD, Meta_Keys::SUBMISSION_FINAL_PAYLOAD ) as $meta_key ) {
			$payload = get_post_meta( $submission_id, $meta_key, true );
			if ( is_array( $payload ) && $this->value_contains_email( $payload, $pattern ) ) {
				return true;
			}
		}

		return false;
	}

	private function value_contains_email( mixed $value, string $pattern ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( $this->value_contains_email( $item, $pattern ) ) {
					return true;
				}
			}
			return false;
		}

		return is_string( $value ) && 1 === preg_match( $pattern, $value );
	}

	/**
	 * @return array{removed: bool, retained: bool}
	 */
	private function erase_submission_email( int $submission_id, string $pattern ): array {
		$removed  = false;
		$retained = false;

		foreach ( array( Meta_Keys::SUBMISSION_PAYLOAD, Meta_Keys::SUBMISSION_FINAL_PAYLOAD ) as $meta_key ) {
			$outcome  = $this->replace_payload_email( $submission_id, $meta_key, $pattern );
			$removed  = $removed || $outcome['removed'];
			$retained = $retained || $outcome['retained'];
		}

		$outcome  = $this->replace_post_content_email( $submission_id, $pattern );
		$removed  = $removed || $outcome['removed'];
		$retained = $retained || $outcome['retained'];

		return compact( 'removed', 'retained' );
	}

	/**
	 * @return array{removed: bool, retained: bool}
	 */
	private function replace_payload_email( int $submission_id, string $meta_key, string $pattern ): array {
		$payload = get_post_meta( $submission_id, $meta_key, true );
		if ( ! is_array( $payload ) ) {
			return array(
				'removed'  => false,
				'retained' => false,
			);
		}

		$changed = false;
		$updated = $this->replace_email( $payload, $pattern, $changed );
		if ( ! $changed || ! is_array( $updated ) ) {
			return array(
				'removed'  => false,
				'retained' => false,
			);
		}

		update_post_meta( $submission_id, $meta_key, wp_slash( $updated ) );
		$stored = get_post_meta( $submission_id, $meta_key, true );
		return array(
			'removed'  => $stored === $updated,
			'retained' => $stored !== $updated,
		);
	}

	/**
	 * @return array{removed: bool, retained: bool}
	 */
	private function replace_post_content_email( int $submission_id, string $pattern ): array {
		$content = (string) get_post_field( 'post_content', $submission_id );
		$changed = false;
		$updated = $this->replace_email( $content, $pattern, $changed );
		if ( ! $changed || ! is_string( $updated ) ) {
			return array(
				'removed'  => false,
				'retained' => false,
			);
		}

		$result = wp_update_post(
			array(
				'ID'           => $submission_id,
				'post_content' => wp_slash( $updated ),
			),
			true
		);
		$stored = (string) get_post_field( 'post_content', $submission_id );
		$clean  = ! is_wp_error( $result ) && $stored === $updated;
		return array(
			'removed'  => $clean,
			'retained' => ! $clean,
		);
	}

	private function replace_email( mixed $value, string $pattern, bool &$changed ): mixed {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = $this->replace_email( $item, $pattern, $changed );
			}
			return $value;
		}
		if ( ! is_string( $value ) ) {
			return $value;
		}

		$count    = 0;
		$replaced = preg_replace( $pattern, self::DELETED_EMAIL, $value, -1, $count );
		$changed  = $changed || 0 < $count;
		return is_string( $replaced ) ? $replaced : $value;
	}

	/** @return array<string, mixed> */
	private function export_item( int $submission_id ): array {
		$report = Submission_Summary::plain_text_from_content(
			(string) get_post_field( 'post_content', $submission_id )
		);

		return array(
			'group_id'    => 'presswow-forms-submissions',
			'group_label' => __( 'PressWOW Forms submissions', 'presswow-forms' ),
			'item_id'     => 'pwforms-submission-' . $submission_id,
			'data'        => array(
				array(
					'name'  => __( 'Submission report', 'presswow-forms' ),
					'value' => $report,
				),
			),
		);
	}

	/**
	 * @param array<int, string> $messages Privacy API messages.
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 */
	private function erasure_result( bool $removed, bool $retained, array $messages, bool $done ): array {
		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => $done,
		);
	}
}
