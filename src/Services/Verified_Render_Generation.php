<?php
/**
 * Verified authority carried from a public render into initial persistence.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/** Immutable compiled generation and placement proven by a signed render token. */
final readonly class Verified_Render_Generation {
	/**
	 * @param array{version:int,digest:string,size:int,schema:array<string,array<string,mixed>>,pages:array<int,array<string,mixed>>,blocks:array<int,array<string,mixed>>} $snapshot Compiled form generation.
	 * @param Resolved_Embed_Placement $placement Validated placement and settings.
	 * @param string                   $locale    Captured WordPress locale at render time.
	 */
	public function __construct(
		public array $snapshot,
		public Resolved_Embed_Placement $placement,
		public string $locale = ''
	) {}
}
