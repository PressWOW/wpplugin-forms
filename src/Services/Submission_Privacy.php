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

/** Finds request email addresses in stored fields and masks them on erasure. */
final class Submission_Privacy {

	public const BATCH_SIZE = 20;

	private const DELETED_EMAIL = 'xxxxx@deleted';
	private const PAYLOAD_KEYS  = array(
		Meta_Keys::SUBMISSION_PAYLOAD,
		Meta_Keys::SUBMISSION_FINAL_PAYLOAD,
	);

	/** Register the WordPress personal data callbacks. */
	public function register_hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/** @return array<string, mixed> */
	public function register_exporter( mixed $exporters ): array {
		$exporters                   = is_array( $exporters ) ? $exporters : array();
		$exporters['presswow-forms'] = array(
			'exporter_friendly_name' => __( 'PressWOW Forms submissions', 'presswow-forms' ),
			'callback'               => array( $this, 'export_personal_data' ),
		);
		return $exporters;
	}

	/** @return array<string, mixed> */
	public function register_eraser( mixed $erasers ): array {
		$erasers                   = is_array( $erasers ) ? $erasers : array();
		$erasers['presswow-forms'] = array(
			'eraser_friendly_name' => __( 'PressWOW Forms submissions', 'presswow-forms' ),
			'callback'             => array( $this, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/** @return array{data: array<int, array<string, mixed>>, done: bool} */
	public function export_personal_data( mixed $email_address, mixed $page = 1 ): array {
		$batch = $this->prepare_batch( $email_address, $page );
		if ( null === $batch ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$data        = array();
		$group_label = __( 'PressWOW Forms submissions', 'presswow-forms' );
		$field_label = __( 'Submission report', 'presswow-forms' );
		foreach ( $batch['ids'] as $submission_id ) {
			$matched = false;
			foreach ( self::PAYLOAD_KEYS as $meta_key ) {
				$payload = get_post_meta( $submission_id, $meta_key, true );
				if ( is_array( $payload ) && $this->contains_email( $payload, $batch['pattern'] ) ) {
					$matched = true;
					break;
				}
			}
			if ( ! $matched ) {
				continue;
			}
			$data[] = array(
				'group_id'    => 'presswow-forms-submissions',
				'group_label' => $group_label,
				'item_id'     => 'pwforms-submission-' . $submission_id,
				'data'        => array(
					array(
						'name'  => $field_label,
						'value' => Submission_Summary::plain_text_from_content( (string) get_post_field( 'post_content', $submission_id ) ),
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => count( $batch['ids'] ) < self::BATCH_SIZE,
		);
	}

	/** @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool} */
	public function erase_personal_data( mixed $email_address, mixed $page = 1 ): array {
		$batch = $this->prepare_batch( $email_address, $page );
		if ( null === $batch ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		$items_removed  = false;
		$items_retained = false;
		foreach ( $batch['ids'] as $submission_id ) {
			$matched = false;
			foreach ( self::PAYLOAD_KEYS as $meta_key ) {
				$payload = get_post_meta( $submission_id, $meta_key, true );
				$changed = false;
				$updated = is_array( $payload ) ? $this->replace_email( $payload, $batch['pattern'], $changed ) : null;
				if ( ! $changed || ! is_array( $updated ) ) {
					continue;
				}
				$matched = true;
				update_post_meta( $submission_id, $meta_key, wp_slash( $updated ) );
				$ok             = get_post_meta( $submission_id, $meta_key, true ) === $updated;
				$items_removed  = $items_removed || $ok;
				$items_retained = $items_retained || ! $ok;
			}
			if ( ! $matched ) {
				continue;
			}

			$changed = false;
			$updated = $this->replace_email( (string) get_post_field( 'post_content', $submission_id ), $batch['pattern'], $changed );
			if ( ! $changed || ! is_string( $updated ) ) {
				continue;
			}
			$result         = wp_update_post(
				array(
					'ID'           => $submission_id,
					'post_content' => wp_slash( $updated ),
				),
				true
			);
			$clean          = ! is_wp_error( $result ) && (string) get_post_field( 'post_content', $submission_id ) === $updated;
			$items_removed  = $items_removed || $clean;
			$items_retained = $items_retained || ! $clean;
		}

		return array(
			'items_removed'  => $items_removed,
			'items_retained' => $items_retained,
			'messages'       => $items_retained
				? array( __( 'One or more Forms submissions could not be fully updated.', 'presswow-forms' ) )
				: array(),
			'done'           => count( $batch['ids'] ) < self::BATCH_SIZE,
		);
	}

	/** @return array{pattern: string, ids: list<int>}|null */
	private function prepare_batch( mixed $email_address, mixed $page ): ?array {
		$email = is_string( $email_address ) ? sanitize_email( trim( $email_address ) ) : '';
		if ( '' === $email || ! is_email( $email ) ) {
			return null;
		}

		$ids = array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => Submission_Post_Type::POST_TYPE,
					'post_status'    => array( 'draft', 'publish', 'private', 'trash' ),
					'fields'         => 'ids',
					'posts_per_page' => self::BATCH_SIZE,
					'paged'          => max( 1, is_numeric( $page ) ? (int) $page : 1 ),
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'no_found_rows'  => true,
				)
			)
		);
		if ( array() !== $ids ) {
			_prime_post_caches( $ids, false, true );
		}

		$chars = 'A-Z0-9.!#$%&\'*+/=?^_`{|}\x7E-';
		return array(
			'pattern' => '~(?<![' . $chars . '])' . preg_quote( strtolower( $email ), '~' ) . '(?![' . $chars . '])~iu',
			'ids'     => $ids,
		);
	}

	private function contains_email( mixed $value, string $pattern ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( $this->contains_email( $item, $pattern ) ) {
					return true;
				}
			}
			return false;
		}
		return is_string( $value ) && 1 === preg_match( $pattern, $value );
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
}
