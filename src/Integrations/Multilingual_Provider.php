<?php
/** Multilingual provider contract. */

declare( strict_types=1 );

namespace PressWOW\Forms\Integrations;

/** Runtime-neutral form translation boundary. */
interface Multilingual_Provider {
	/** Register provider hooks. */
	public function register_hooks(): void;

	/** Resolve a saved form for the host or current language. */
	public function resolve_form_id( int $form_id, int $context_post_id = 0 ): int;

	/** @return list<int> IDs in the linked translation group. */
	public function get_form_translation_ids( int $form_id ): array;

	/** Return the exact raw or provider-projected serialized form block content. */
	public function get_form_content( int $form_id ): string;

	/**
	 * Add the provider's language constraint to a form query.
	 *
	 * @param array<string, mixed> $query_args Query arguments.
	 * @return array<string, mixed>
	 */
	public function add_language_query_arg( array $query_args, int $context_post_id = 0 ): array;
}
