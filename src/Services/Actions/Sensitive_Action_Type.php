<?php
/**
 * Explicit opt-in contract for actions that require Password values.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

interface Sensitive_Action_Type {

	/**
	 * @param array<string, mixed> $config Sanitized action configuration.
	 * @return array<int, string> Explicit Password field references.
	 */
	public function sensitive_field_references( array $config ): array;

	/** @param array<string, mixed> $config Sanitized action configuration. */
	public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $scoped_context ): Action_Result;
}
