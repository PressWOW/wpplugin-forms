<?php
/**
 * Immutable result of one trusted embed-placement read.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/** Keeps provenance and effective settings on the same host-content snapshot. */
final readonly class Resolved_Embed_Placement {
	/**
	 * @param Source_Provenance $provenance Validated canonical provenance.
	 * @param array{actions: array<int, array<string, mixed>>, redirect_url: string, label_position: string} $effective_settings Normalized settings.
	 * @param bool              $rendered_host Whether provenance used the public rendered host fallback instead of saved post content.
	 */
	public function __construct(
		public Source_Provenance $provenance,
		public array $effective_settings,
		public bool $rendered_host = false
	) {}
}
