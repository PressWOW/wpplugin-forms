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

	/** @var array<string, int>|null */
	private ?array $label_index = null;

	/**
	 * @param array<int, array{key: string, label: string, value: mixed, source: array<string, string>}> $entries   Ordered entries.
	 * @param array<string, int>                                                                         $key_index Key-to-position map.
	 * @param array<string, mixed>                                                                       $payload   Ordered payload map.
	 * @param array<string, string>                                                                      $labels    Ordered labels map.
	 */
	private function __construct(
		private array $entries,
		private array $key_index,
		private array $payload,
		private array $labels
	) {}

	/**
	 * Build a bag from the normalized submitted payload and labels.
	 *
	 * @param array<string, mixed>  $payload Normalized field key => typed value map.
	 * @param array<string, string> $labels  Field key => display label map.
	 */
	public static function from_maps( array $payload, array $labels ): self {
		$entries       = array();
		$key_index     = array();
		$clean_payload = array();
		$clean_labels  = array();

		foreach ( $payload as $key => $value ) {
			$key                   = (string) $key;
			$label                 = (string) ( $labels[ $key ] ?? $key );
			$key_index[ $key ]   ??= count( $entries );
			$entries[]             = array(
				'key'    => $key,
				'label'  => $label,
				'value'  => $value,
				'source' => array( 'kind' => 'submitted' ),
			);
			$clean_payload[ $key ] = $value;
			$clean_labels[ $key ]  = $label;
		}

		return new self( $entries, $key_index, $clean_payload, $clean_labels );
	}

	/** @return array<string, mixed> */
	public function payload(): array {
		return $this->payload;
	}

	/** @return array<string, string> */
	public function labels(): array {
		return $this->labels;
	}

	/** @return array<int, array{key: string, label: string, value: mixed, source: array<string, string>}> */
	public function entries(): array {
		return $this->entries;
	}

	/**
	 * Merge one already-validated action output by configured display name.
	 *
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
		$match_index   = $this->key_index[ $candidate_key ] ?? $this->label_index()[ self::normalize_label( $label ) ] ?? null;
		if ( null !== $match_index && 'submitted' === ( $this->entries[ $match_index ]['source']['kind'] ?? '' ) ) {
			return null;
		}

		$key   = null === $match_index ? $candidate_key : $this->entries[ $match_index ]['key'];
		$entry = array(
			'key'    => $key,
			'label'  => $label,
			'value'  => $value,
			'source' => array(
				'kind'       => 'action',
				'actionId'   => $action_id,
				'actionType' => $action_type,
				'slot'       => $slot,
			),
		);

		if ( null === $match_index ) {
			$index                   = count( $this->entries );
			$this->entries[]         = $entry;
			$this->key_index[ $key ] = $index;
			if ( null !== $this->label_index ) {
				$folded                         = self::normalize_label( $label );
				$this->label_index[ $folded ] ??= $index;
			}
		} else {
			$this->entries[ $match_index ] = $entry;
			$this->label_index             = null;
		}

		$this->payload[ $key ] = $value;
		$this->labels[ $key ]  = $label;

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

	/** @return array<string, int> */
	private function label_index(): array {
		if ( null === $this->label_index ) {
			$index = array();
			foreach ( $this->entries as $pos => $entry ) {
				$index[ self::normalize_label( $entry['label'] ) ] ??= $pos;
			}
			$this->label_index = $index;
		}
		return $this->label_index;
	}

	private static function normalize_label( string $label ): string {
		return mb_convert_case( trim( $label ), MB_CASE_FOLD, 'UTF-8' );
	}
}
