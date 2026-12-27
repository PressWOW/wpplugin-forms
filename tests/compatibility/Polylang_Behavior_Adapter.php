<?php
/** Real Polylang setup adapter. */

declare( strict_types=1 );

final class PWForms_Polylang_Behavior_Adapter implements PWForms_Provider_Behavior_Adapter {
	public function provider_id(): string {
		return 'polylang';
	}

	public function begin_request(): void {
		// Polylang's compatibility path remains inside the ordinary PHPUnit transaction.
	}

	public function end_request(): void {
		// No request-boundary restoration is required for Polylang.
	}

	public function assert_isolated(): void {
		if ( ! function_exists( 'pll_current_language' ) || function_exists( 'pwmlang_get_current_language' ) ) {
			throw new RuntimeException( 'The Polylang behavior run must load Polylang and must not load Multi-Language.' );
		}
	}

	public function configure(): void {
		if ( ! function_exists( 'PLL' ) || ! isset( PLL()->model ) ) {
			$details = function_exists( 'PLL' )
				? get_debug_type( PLL() )
				: sprintf(
					'PLL function missing (version=%s active=%s)',
					defined( 'POLYLANG_VERSION' ) ? POLYLANG_VERSION : 'undefined',
					defined( 'POLYLANG_ACTIVE' ) ? 'yes' : 'no'
				);
			throw new RuntimeException( 'Polylang test model is unavailable: ' . $details );
		}
		foreach ( array( 'en' => 'English', 'de' => 'Deutsch' ) as $slug => $name ) {
			if ( ! PLL()->model->get_language( $slug ) ) {
				$result = PLL()->model->add_language(
					array(
						'locale'         => 'en' === $slug ? 'en_US' : 'de_DE',
						'name'           => $name,
						'slug'           => $slug,
						'flag_code'      => 'en' === $slug ? 'us' : 'de',
						'no_default_cat' => true,
					)
				);
				if ( is_wp_error( $result ) ) {
					throw new RuntimeException( $result->get_error_message() );
				}
			}
		}
		PLL()->model->update_default_lang( 'en' );
	}

	public function assign_language( int $post_id, string $language ): void {
		pll_set_post_language( $post_id, $language );
	}

	public function create_translation( int $source_id, string $language ): int {
		$source = get_post( $source_id );
		if ( ! $source instanceof WP_Post ) {
			throw new RuntimeException( 'Polylang translation source is missing.' );
		}
		$target_id = wp_insert_post(
			array(
				'post_type'    => $source->post_type,
				'post_status'  => 'draft',
				'post_title'   => $source->post_title,
				'post_content' => $source->post_content,
			)
		);
		if ( is_wp_error( $target_id ) ) {
			throw new RuntimeException( $target_id->get_error_message() );
		}
		pll_set_post_language( $target_id, $language );
		$source_language = pll_get_post_language( $source_id, 'slug' );
		pll_save_post_translations( array( $source_language => $source_id, $language => $target_id ) );

		// Polylang has no public translation-creation API. This test-only adapter
		// applies its documented copy-key filter and reproduces the creation copy.
		$meta_keys = apply_filters( 'pll_copy_post_metas', array(), false, $source_id, $target_id, $language );
		foreach ( array_filter( array_map( 'strval', is_array( $meta_keys ) ? $meta_keys : array() ) ) as $meta_key ) {
			if ( metadata_exists( 'post', $source_id, $meta_key ) ) {
				update_post_meta( $target_id, $meta_key, get_post_meta( $source_id, $meta_key, true ) );
			}
		}
		return $target_id;
	}

	public function with_language( string $language, callable $callback ): mixed {
		$previous = PLL()->curlang;
		$current  = PLL()->model->get_language( $language );
		if ( ! $current ) {
			throw new RuntimeException( 'Polylang test language is unavailable: ' . $language );
		}
		PLL()->curlang = $current;
		try {
			return $callback();
		} finally {
			PLL()->curlang = $previous;
		}
	}
}
