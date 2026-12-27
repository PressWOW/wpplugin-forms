<?php
/** Runtime multilingual provider selection. */

declare( strict_types=1 );

namespace PressWOW\Forms\Integrations;

/** Selects exactly one provider, with PressWOW Multi-Language taking precedence. */
final class Multilingual_Facade implements Multilingual_Provider {
	private ?Multilingual_Provider $provider;
	private \Closure $multi_language_available;
	private \Closure $multi_language_factory;
	private \Closure $polylang_factory;
	private bool $hooks_registered = false;

	public function __construct(
		?Multilingual_Provider $provider = null,
		?callable $multi_language_available = null,
		?callable $multi_language_factory = null,
		?callable $polylang_factory = null,
		private string $selection_hook = 'plugins_loaded'
	) {
		$this->provider                 = $provider;
		$this->multi_language_available = \Closure::fromCallable(
			$multi_language_available ?? static fn(): bool => function_exists( 'pwmlang_get_current_language' ) && function_exists( 'pwmlang_get_post_language' )
		);
		$this->multi_language_factory   = \Closure::fromCallable( $multi_language_factory ?? static fn(): Multilingual_Provider => new Multi_Language_Integration() );
		$this->polylang_factory         = \Closure::fromCallable( $polylang_factory ?? static fn(): Polylang_Integration => new Polylang_Integration() );
	}

	public function register_hooks(): void {
		if ( $this->hooks_registered ) {
			return;
		}

		if ( null !== $this->provider || ( did_action( $this->selection_hook ) > 0 && ! doing_action( $this->selection_hook ) ) ) {
			$this->register_selected_hooks();
			return;
		}

		add_action( $this->selection_hook, array( $this, 'register_selected_hooks' ), PHP_INT_MAX );
	}

	/** Select and register once, after every ordinary provider bootstrap callback. */
	public function register_selected_hooks(): void {
		if ( $this->hooks_registered ) {
			return;
		}
		$this->hooks_registered = true;
		$this->provider()->register_hooks();
	}

	public function resolve_form_id( int $form_id, int $context_post_id = 0 ): int {
		return $this->provider()->resolve_form_id( $form_id, $context_post_id );
	}

	public function get_form_translation_ids( int $form_id ): array {
		return $this->provider()->get_form_translation_ids( $form_id );
	}

	public function get_form_content( int $form_id ): string {
		return $this->provider()->get_form_content( $form_id );
	}

	public function add_language_query_arg( array $query_args, int $context_post_id = 0 ): array {
		return $this->provider()->add_language_query_arg( $query_args, $context_post_id );
	}

	private function provider(): Multilingual_Provider {
		if ( null !== $this->provider ) {
			return $this->provider;
		}

		if ( ( $this->multi_language_available )() ) {
			$provider       = ( $this->multi_language_factory )();
			$this->provider = $provider;
			return $provider;
		}

		$polylang = ( $this->polylang_factory )();
		if ( $polylang->is_active() ) {
			$this->provider = $polylang;
			return $polylang;
		}

		$this->provider = new Neutral_Multilingual_Provider();
		return $this->provider;
	}
}
