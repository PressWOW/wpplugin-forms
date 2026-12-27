<?php
/**
 * Submission action type contract.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

/**
 * Base contract for one submission action type (email, webhook, …).
 *
 * Third-party action types register through the `pwforms_action_types` filter
 * (loose coupling — no hard cross-plugin dependency).
 */
abstract class Action_Type {

	/**
	 * The stable type slug ('email' | 'webhook' | custom).
	 *
	 * @return string
	 */
	abstract public function type(): string;

	/**
	 * Server-side allow-list of this type's config keys.
	 *
	 * The provider sanitize gate, used at save time and once again immediately
	 * before an active action executes.
	 *
	 * @param array<string, mixed> $config Raw config.
	 * @return array<string, mixed> Sanitized config.
	 */
	abstract public function sanitize( array $config ): array;

	/**
	 * Run the action against a submission context.
	 *
	 * Implementations MUST NOT throw for expected failures; return a failed
	 * `Action_Result` instead. The runner additionally try/catches.
	 *
	 * @param array<string, mixed> $config  Sanitized config.
	 * @param Action_Context       $context Submission context.
	 * @return Action_Result
	 */
	abstract public function run( array $config, Action_Context $context ): Action_Result;

	/**
	 * Get the JSON-safe editor definition, or null when not configurable in the editor.
	 *
	 * @return array<string, mixed>|null
	 */
	public function definition(): ?array {
		return null;
	}

	/**
	 * Whether this action type may appear at most once in one form action plan.
	 *
	 * @return bool
	 */
	public function is_singleton(): bool {
		return false;
	}

	/**
	 * Whether a failure of this action halts remaining actions and blocks visitor confirmation.
	 *
	 * @return bool
	 */
	public function is_blocking(): bool {
		return false;
	}

	/**
	 * Project one safe failed result into the canonical public error shape.
	 *
	 * @param Action_Result $result Failed action result.
	 * @return \WP_Error
	 */
	public function blocking_error( Action_Result $result ): \WP_Error {
		$message = '' !== trim( $result->message )
			? sanitize_text_field( $result->message )
			: __( 'The submission could not be completed.', 'presswow-forms' );

		return new \WP_Error(
			'pwforms_validation_failed',
			$message,
			array( 'status' => 400 )
		);
	}

	/**
	 * Authorize one sanitized action configuration for persistence.
	 *
	 * The previous configuration is supplied only when the proposed envelope has
	 * the same stable action ID and immutable type. Implementations may use it to
	 * preserve an unchanged protected setting while rejecting a newly selected one.
	 *
	 * @param array<string, mixed>      $config          Proposed sanitized config, including type.
	 * @param array<string, mixed>|null $previous_config Prior sanitized config with the same ID and type.
	 * @return bool
	 */
	public function authorize_persistence( array $config, ?array $previous_config ): bool {
		unset( $config, $previous_config );

		return true;
	}

	/**
	 * Get the declarative Forms settings-page section, or null when no global settings exist.
	 *
	 * @return array<string, mixed>|null
	 */
	public function settings_definition(): ?array {
		return null;
	}

	/**
	 * Sanitize one submitted global settings namespace.
	 *
	 * @param array<string, mixed> $settings Submitted settings.
	 * @param array<string, mixed> $existing Existing saved settings.
	 * @return array<string, mixed>
	 */
	public function sanitize_settings( array $settings, array $existing ): array {
		unset( $settings );

		return $existing;
	}

	/**
	 * Whether the minimum runtime configuration is present.
	 *
	 * @return bool
	 */
	public function settings_configured(): bool {
		return true;
	}
}
