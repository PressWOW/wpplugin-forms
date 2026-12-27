<?php
/** Real PressWOW Multi-Language setup adapter. */

declare( strict_types=1 );

use PressWOW\Forms\PostTypes\Form_Post_Type;

final class PWForms_MultiLanguage_Behavior_Adapter implements PWForms_Provider_Behavior_Adapter {
	private bool $request_started = false;

	public function provider_id(): string {
		return 'presswow-multilanguage';
	}

	public function begin_request(): void {
		global $wpdb;
		if ( $this->request_started ) {
			return;
		}
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit=1' );
		$this->request_started = true;
	}

	public function end_request(): void {
		global $wpdb;
		if ( ! $this->request_started ) {
			return;
		}
		$wpdb->query( 'SET autocommit=0' );
		$wpdb->query( 'START TRANSACTION' );
		$this->request_started = false;
	}

	public function assert_isolated(): void {
		if ( ! function_exists( 'pwmlang_get_current_language' ) || function_exists( 'pll_current_language' ) ) {
			throw new RuntimeException( 'The Multi-Language behavior run must load Multi-Language and must not load Polylang.' );
		}
	}

	public function configure(): void {
		foreach ( array( 'en' => 'English', 'de' => 'Deutsch' ) as $code => $name ) {
			if ( null === pwmlang_get_language( $code ) ) {
				$this->settings_action(
					array(
						'action'   => 'add_language',
						'language' => $this->language( $code, $name, 'en' === $code ? 0 : 1 ),
					)
				);
			}
		}
		$this->settings_action( array( 'action' => 'set_default', 'code' => 'en' ) );
		$this->settings_action( array( 'action' => 'set_post_type_mode', 'object_type' => Form_Post_Type::POST_TYPE, 'mode' => 'linked' ) );
		$this->settings_action( array( 'action' => 'set_post_type_mode', 'object_type' => 'page', 'mode' => 'linked' ) );
	}

	public function assign_language( int $post_id, string $language ): void {
		$result = pwmlang_set_post_language( $post_id, $language );
		if ( true !== $result ) {
			$details = $result instanceof WP_Error
				? $result->get_error_code() . ': ' . $result->get_error_message()
				: get_debug_type( $result );
			throw new RuntimeException( 'Multi-Language could not assign the test post language: ' . $details );
		}
	}

	public function create_translation( int $source_id, string $language ): int {
		if ( ! $this->has_forms_lifecycle_callback() ) {
			throw new RuntimeException( 'Forms did not register its Multi-Language translation lifecycle callback.' );
		}
		$observer_failure = null;
		$created_event    = null;
		$failure_listener = static function ( string $hook, Throwable $error ) use ( &$observer_failure ): void {
			if ( 'pwmlang_translation_created' === $hook ) {
				$observer_failure = $error;
			}
		};
		$created_listener = static function ( string $kind, int $source, int $target, string $code ) use ( &$created_event ): void {
			$created_event = array( $kind, $source, $target, $code );
		};
		add_action( 'pwmlang_lifecycle_observer_failed', $failure_listener, 10, 2 );
		add_action( 'pwmlang_translation_created', $created_listener, PHP_INT_MAX, 4 );
		try {
			$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/posts/' . $source_id . '/create' );
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
			$request->set_body_params( array( 'language' => $language ) );
			$response = rest_do_request( $request );
			if ( $observer_failure instanceof Throwable ) {
				throw new RuntimeException( 'Forms lifecycle callback failed: ' . $observer_failure->getMessage(), 0, $observer_failure );
			}
			if ( 201 !== $response->get_status() ) {
				throw new RuntimeException( wp_json_encode( $response->get_data() ) ?: 'Multi-Language translation creation failed.' );
			}
			$target_id = (int) $response->get_data()['id'];
			if ( array( 'post', $source_id, $target_id, $language ) !== $created_event ) {
				throw new RuntimeException( 'Multi-Language did not publish pwmlang_translation_created during the documented REST creation mutation.' );
			}
			if ( metadata_exists( 'post', $source_id, \PressWOW\Forms\Meta_Keys::REDIRECT_URL ) && get_post_meta( $source_id, \PressWOW\Forms\Meta_Keys::REDIRECT_URL, true ) !== get_post_meta( $target_id, \PressWOW\Forms\Meta_Keys::REDIRECT_URL, true ) ) {
				throw new RuntimeException( 'Multi-Language did not copy the registered Forms redirect field during translation creation.' );
			}
			return $target_id;
		} finally {
			remove_action( 'pwmlang_lifecycle_observer_failed', $failure_listener, 10 );
			remove_action( 'pwmlang_translation_created', $created_listener, PHP_INT_MAX );
		}
	}

	public function with_language( string $language, callable $callback ): mixed {
		return pwmlang_with_language( $language, $callback );
	}

	private function has_forms_lifecycle_callback(): bool {
		global $wp_filter;
		$hook = $wp_filter['pwmlang_translation_created'] ?? null;
		if ( ! $hook instanceof WP_Hook ) {
			return false;
		}
		foreach ( $hook->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'] ?? null;
				if ( is_array( $function ) && isset( $function[0] ) && $function[0] instanceof \PressWOW\Forms\Integrations\Multi_Language_Integration ) {
					return true;
				}
			}
		}
		return false;
	}

	/** @return array<string, mixed> */
	private function language( string $code, string $name, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => $code . '_' . strtoupper( $code ),
			'name'        => $name,
			'native_name' => $name,
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => true,
			'flag'        => $code,
		);
	}

	/** @param array<string, mixed> $parameters */
	private function settings_action( array $parameters ): void {
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/settings' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params( $parameters );
		$response = rest_do_request( $request );
		if ( 200 !== $response->get_status() ) {
			throw new RuntimeException( wp_json_encode( $response->get_data() ) ?: 'Multi-Language settings setup failed.' );
		}
	}
}
