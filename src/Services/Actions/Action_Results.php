<?php
/**
 * Ordered aggregate of action results.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

/**
 * Ordered list of { type, Action_Result } entries produced by Action_Runner.
 */
final class Action_Results {

	/** @var array<int, array{type: string, label: string, id: string, result: Action_Result}> */
	private array $entries = array();

	private Field_Bag $final_fields;
	private ?\WP_Error $blocking_error = null;

	public function __construct( ?Field_Bag $final_fields = null ) {
		$this->final_fields = $final_fields ?? Field_Bag::from_maps( array(), array() );
	}

	/** Append a result for an action of the given type. */
	public function add( string $type, Action_Result $result, string $id = '', string $label = '' ): void {
		$label           = sanitize_text_field( $label );
		$this->entries[] = array(
			'type'   => $type,
			'label'  => '' !== $label ? $label : sanitize_text_field( $type ),
			'id'     => $id,
			'result' => $result,
		);
	}

	/** @return array<int, array{type: string, label: string, id: string, result: Action_Result}> */
	public function all(): array {
		return $this->entries;
	}

	/** Return the final accumulated field bag. */
	public function final_fields(): Field_Bag {
		return $this->final_fields;
	}

	/** Record the first visitor-facing blocking error. */
	public function set_blocking_error( \WP_Error $error ): void {
		$this->blocking_error ??= $error;
	}

	/** Return the first blocking error, when a blocking action failed. */
	public function blocking_error(): ?\WP_Error {
		return $this->blocking_error;
	}

	/**
	 * Serialize the whole list for storage in submission meta.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function to_storage(): array {
		return array_map(
			static fn( array $entry ): array => array(
				'type'  => $entry['type'],
				'label' => $entry['label'],
				'id'    => $entry['id'],
			) + $entry['result']->to_storage(),
			$this->entries
		);
	}
}
