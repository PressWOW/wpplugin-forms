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

	/**
	 * Ordered entries.
	 *
	 * @var array<int, array{type: string, label: string, id: string, result: Action_Result}>
	 */
	private array $entries = array();

	/**
	 * Final accumulated fields.
	 */
	private Field_Bag $final_fields;

	private ?\WP_Error $blocking_error = null;

	/**
	 * Constructor.
	 *
	 * The empty default keeps legacy runners safe until they provide a bag.
	 *
	 * @param Field_Bag|null $final_fields Final accumulated fields.
	 */
	public function __construct( ?Field_Bag $final_fields = null ) {
		$this->final_fields = $final_fields ?? Field_Bag::from_maps( array(), array() );
	}

	/**
	 * Append a result for an action of the given type.
	 *
	 * @param string        $type   Action type.
	 * @param Action_Result $result Run result.
	 * @param string        $id     Stable action instance ID.
	 * @param string        $label  Registered action label or type fallback.
	 * @return void
	 */
	public function add( string $type, Action_Result $result, string $id = '', string $label = '' ): void {
		$label = sanitize_text_field( $label );
		if ( '' === $label ) {
			$label = sanitize_text_field( $type );
		}

		$this->entries[] = array(
			'type'   => $type,
			'label'  => $label,
			'id'     => $id,
			'result' => $result,
		);
	}

	/**
	 * All entries in run order.
	 *
	 * @return array<int, array{type: string, label: string, id: string, result: Action_Result}>
	 */
	public function all(): array {
		return $this->entries;
	}

	/**
	 * The first entry of the given type, or null.
	 *
	 * Used to mirror the first email action's outcome into the legacy
	 * `_pwforms_email_sent` / `_pwforms_email_error` meta for back-compat.
	 *
	 * @param string $type Action type.
	 * @return Action_Result|null
	 */
	public function first_of( string $type ): ?Action_Result {
		foreach ( $this->entries as $entry ) {
			if ( $entry['type'] === $type ) {
				return $entry['result'];
			}
		}

		return null;
	}

	/**
	 * Return the final accumulated field bag.
	 *
	 * @return Field_Bag
	 */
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
		$out = array();
		foreach ( $this->entries as $entry ) {
			$out[] = array(
				'type'  => $entry['type'],
				'label' => $entry['label'],
				'id'    => $entry['id'],
			) + $entry['result']->to_storage();
		}

		return $out;
	}
}
