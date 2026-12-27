<?php
/** Neutral multilingual fallback. */

declare( strict_types=1 );

namespace PressWOW\Forms\Integrations;

/** No-op provider used when no supported multilingual plugin is active. */
final class Neutral_Multilingual_Provider implements Multilingual_Provider {
	public function register_hooks(): void {}

	public function resolve_form_id( int $form_id, int $context_post_id = 0 ): int {
		unset( $context_post_id );
		return $form_id;
	}

	public function get_form_translation_ids( int $form_id ): array {
		unset( $form_id );
		return array();
	}

	public function get_form_content( int $form_id ): string {
		return (string) get_post_field( 'post_content', $form_id, 'raw' );
	}

	public function add_language_query_arg( array $query_args, int $context_post_id = 0 ): array {
		unset( $context_post_id );
		return $query_args;
	}
}
