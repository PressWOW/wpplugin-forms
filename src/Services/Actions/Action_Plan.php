<?php
/**
 * Immutable preflighted action plan.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

/**
 * Carries the executable order and any failure that must stop all side effects.
 */
final class Action_Plan {

	/**
	 * @param array<int, array<string, mixed>> $actions Ordered executable actions.
	 * @param \WP_Error|null                    $blocking_error Canonical preflight failure.
	 * @param array<int, array<string, mixed>> $diagnostics Field-reference diagnostics retained for ordinary action skips.
	 */
	public function __construct(
		public readonly array $actions,
		public readonly ?\WP_Error $blocking_error = null,
		public readonly array $diagnostics = array()
	) {}
}
