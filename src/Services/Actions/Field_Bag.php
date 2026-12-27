<?php
/**
 * Ordered typed field collection used by the action pipeline.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

use PressWOW\Forms\Services\Field_Key;

/**
 * Keeps submitted fields and accepted action outputs in display order.
 */
final class Field_Bag {

	/**
	 * Ordered field entries.
	 *
	 * @var array<int, array{key: string, label: string, value: mixed, source: array<string, string>}>
	 */
	private array $entries;

	/**
	 * Constructor.
	 *
	 * @param array<int, array{key: string, label: string, value: mixed, source: array<string, string>}> $entries Ordered entries.
	 */
	private function __construct( array $entries ) {
		$this->entries = $entries;
	}

	/**
	 * Build a bag from the normalized submitted payload and labels.
	 *
	 * Payload order is authoritative. A missing label falls back to the field key.
	 *
	 * @param array<string, mixed>  $payload Normalized field key => typed value map.
	 * @param array<string, string> $labels  Field key => display label map.
	 * @return self
	 */
	public static function from_maps( array $payload, array $labels ): self {
		$entries = array();

		foreach ( $payload as $key => $value ) {
			$key       = (string) $key;
			$entries[] = array(
				'key'    => $key,
				'label'  => (string) ( $labels[ $key ] ?? $key ),
				'value'  => $value,
				'source' => array( 'kind' => 'submitted' ),
			);
		}

		return new self( $entries );
	}

	/**
	 * Return the current typed payload in field order.
	 *
	 * @return array<string, mixed>
	 */
	public function payload(): array {
		$payload = array();

		foreach ( $this->entries as $entry ) {
			$payload[ $entry['key'] ] = $entry['value'];
		}

		return $payload;
	}

	/**
	 * Return current labels keyed by field key in field order.
	 *
	 * @return array<string, string>
	 */
	public function labels(): array {
		$labels = array();

		foreach ( $this->entries as $entry ) {
			$labels[ $entry['key'] ] = $entry['label'];
		}

		return $labels;
	}

	/**
	 * Return ordered field entries.
	 *
	 * @return array<int, array{key: string, label: string, value: mixed, source: array<string, string>}>
	 */
	public function entries(): array {
		return $this->entries;
	}

	/**
	 * Merge one already-validated action output by configured display name.
	 *
	 * Candidate keys are matched before display labels. A match is replaced in
	 * place while retaining its key and position; otherwise the candidate key is
	 * appended. The returned record is the exact accepted-output storage shape.
	 *
	 * @param string $display_name Configured output field name.
	 * @param mixed  $value        Already-validated typed value.
	 * @param string $type         Declared output type.
	 * @param string $action_id    Producing action instance ID.
	 * @param string $action_type  Producing action type.
	 * @param string $slot         Producing output slot.
	 * @return array{slot: string, key: string, label: string, type: string, value: mixed, source: array{actionId: string, actionType: string}}|null
	 */
	public function put_output(
		string $display_name,
		mixed $value,
		string $type,
		string $action_id,
		string $action_type,
		string $slot
	): ?array {
		$label = trim( $display_name );
		if ( '' === $label ) {
			return null;
		}

		$candidate_key = Field_Key::base_from_label( $label );
		$match_index   = null;

		foreach ( $this->entries as $index => $entry ) {
			if ( $candidate_key === $entry['key'] ) {
				if ( 'submitted' === ( $entry['source']['kind'] ?? '' ) ) {
					return null;
				}
				$match_index = $index;
				break;
			}
		}

		if ( null === $match_index ) {
			$normalized_label = self::normalize_label( $label );
			foreach ( $this->entries as $index => $entry ) {
				if ( self::normalize_label( $entry['label'] ) === $normalized_label ) {
					if ( 'submitted' === ( $entry['source']['kind'] ?? '' ) ) {
						return null;
					}
					$match_index = $index;
					break;
				}
			}
		}

		$key    = null === $match_index ? $candidate_key : $this->entries[ $match_index ]['key'];
		$source = array(
			'kind'       => 'action',
			'actionId'   => $action_id,
			'actionType' => $action_type,
			'slot'       => $slot,
		);
		$entry  = array(
			'key'    => $key,
			'label'  => $label,
			'value'  => $value,
			'source' => $source,
		);

		if ( null === $match_index ) {
			$this->entries[] = $entry;
		} else {
			$this->entries[ $match_index ] = $entry;
		}

		return array(
			'slot'   => $slot,
			'key'    => $key,
			'label'  => $label,
			'type'   => $type,
			'value'  => $value,
			'source' => array(
				'actionId'   => $action_id,
				'actionType' => $action_type,
			),
		);
	}

	/**
	 * Normalize a display label for case-insensitive comparison.
	 *
	 * @param string $label Display label.
	 * @return string
	 */
	private static function normalize_label( string $label ): string {
		return mb_convert_case( trim( $label ), MB_CASE_FOLD, 'UTF-8' );
	}
}
