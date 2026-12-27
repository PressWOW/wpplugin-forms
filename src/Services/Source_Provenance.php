<?php
/**
 * Validated submission source provenance.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/**
 * Keeps server-derived placement identity separate from browser-reported context.
 */
final readonly class Source_Provenance {

	public function __construct(
		public int $form_id,
		public int $source_id,
		public string $embed_id,
		public string $page_url,
		public string $page_title,
		public string $reported_url
	) {}

	/** Build the immutable details passed to summaries and actions. */
	public function details( string $submitted_at, string $locale = '' ): Submission_Details {
		return new Submission_Details(
			$this->page_url,
			$submitted_at,
			$this->page_title,
			$this->reported_url,
			$locale
		);
	}
}
