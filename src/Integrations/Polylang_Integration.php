<?php
/**
 * Optional Polylang integration.
 *
 * @package PressWOW\Forms\Integrations
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Integrations;

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;

/**
 * Keeps reusable forms language-aware when Polylang is present.
 */
final class Polylang_Integration implements Multilingual_Provider {

	/** Register optional integration hooks. */
	public function register_hooks(): void {
		add_filter( 'pll_get_post_types', array( $this, 'register_translatable_post_type' ), 10, 2 );
		add_filter( 'pll_copy_post_metas', array( $this, 'copy_form_metas' ), 10, 5 );
	}

	/** Whether the public resolution API is available. */
	public function is_active(): bool {
		return $this->has_function( 'pll_get_post' )
			&& ( $this->has_function( 'pll_get_post_language' ) || $this->has_function( 'pll_current_language' ) );
	}

	/**
	 * Force the private form post type to be translatable.
	 *
	 * @param mixed $post_types  Post types.
	 * @param mixed $is_settings Settings-list request.
	 * @return array<int|string, mixed>
	 */
	public function register_translatable_post_type( mixed $post_types, mixed $is_settings = false ): array {
		$post_types = is_array( $post_types ) ? $post_types : array();
		if ( (bool) $is_settings ) {
			unset( $post_types[ Form_Post_Type::POST_TYPE ] );
			return $post_types;
		}

		$post_types[ Form_Post_Type::POST_TYPE ] = Form_Post_Type::POST_TYPE;
		return $post_types;
	}

	/** Resolve a saved form to a published translation for the relevant language. */
	public function resolve_form_id( int $form_id, int $context_post_id = 0 ): int {
		if ( $form_id <= 0 || ! $this->is_active() ) {
			return $form_id;
		}

		$language = $context_post_id > 0 ? $this->get_post_language( $context_post_id ) : '';
		$language = '' !== $language ? $language : $this->get_current_language();
		if ( '' === $language ) {
			return $form_id;
		}

		$translated_id = absint( $this->call_function( 'pll_get_post', $form_id, $language ) );
		if (
			$translated_id <= 0
			|| Form_Post_Type::POST_TYPE !== get_post_type( $translated_id )
			|| 'publish' !== get_post_status( $translated_id )
		) {
			return $form_id;
		}

		return $translated_id;
	}

	/**
	 * Get every post ID in a form's translation group.
	 *
	 * @return list<int>
	 */
	public function get_form_translation_ids( int $form_id ): array {
		if ( $form_id <= 0 || ! $this->is_active() || ! $this->has_function( 'pll_get_post_translations' ) ) {
			return array();
		}

		$translations = $this->call_function( 'pll_get_post_translations', $form_id );
		$ids          = is_array( $translations ) ? array_map( 'absint', array_values( $translations ) ) : array();
		$ids[]        = $form_id;

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	public function get_form_content( int $form_id ): string {
		return (string) get_post_field( 'post_content', $form_id, 'raw' );
	}

	/**
	 * Add an explicit Polylang language to a form query.
	 *
	 * @param array<string, mixed> $query_args Query arguments.
	 * @return array<string, mixed>
	 */
	public function add_language_query_arg( array $query_args, int $context_post_id = 0 ): array {
		if ( ! $this->is_active() ) {
			return $query_args;
		}

		$language = $context_post_id > 0 ? $this->get_post_language( $context_post_id ) : '';
		$language = '' !== $language ? $language : $this->get_current_language();
		if ( '' !== $language ) {
			$query_args['lang'] = $language;
		}

		return $query_args;
	}

	/**
	 * Copy form settings once when Polylang creates a translation.
	 *
	 * @param mixed $metas    Meta keys.
	 * @param mixed $sync     Whether synchronizing metas.
	 * @param mixed $from     Source post ID.
	 * @param mixed $to       Target post ID.
	 * @param mixed $language Target language slug.
	 * @return list<string>
	 */
	public function copy_form_metas( mixed $metas, mixed $sync = false, mixed $from = 0, mixed $to = 0, mixed $language = '' ): array {
		unset( $to, $language );
		$metas   = is_array( $metas ) ? array_values( array_filter( $metas, 'is_string' ) ) : array();
		$from_id = is_numeric( $from ) ? (int) $from : 0;
		if ( (bool) $sync || Form_Post_Type::POST_TYPE !== get_post_type( $from_id ) ) {
			return $metas;
		}

		return array_values(
			array_unique(
				array_merge(
					$metas,
					array(
						Meta_Keys::REDIRECT_URL,
						Meta_Keys::RECIPIENT_EMAIL,
						Meta_Keys::EMAIL_SUBJECT,
						Meta_Keys::LABEL_POSITION,
						Meta_Keys::FROM_NAME,
						Meta_Keys::REPLY_TO_FIELD,
						Meta_Keys::ACTIONS,
					)
				)
			)
		);
	}

	private function get_post_language( int $post_id ): string {
		if ( ! $this->has_function( 'pll_get_post_language' ) ) {
			return '';
		}
		$value = $this->call_function( 'pll_get_post_language', $post_id, 'slug' );
		return is_string( $value ) ? sanitize_key( $value ) : '';
	}

	private function get_current_language(): string {
		if ( ! $this->has_function( 'pll_current_language' ) ) {
			return '';
		}
		$value = $this->call_function( 'pll_current_language', 'slug' );
		return is_string( $value ) ? sanitize_key( $value ) : '';
	}

	private function has_function( string $function_name ): bool {
		return function_exists( $function_name );
	}

	private function call_function( string $function_name, mixed ...$args ): mixed {
		return $function_name( ...$args );
	}
}
