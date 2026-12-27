<?php
/**
 * Tamper-safe per-embed setting override resolver (WX-3, security core).
 *
 * The `pwforms/form` embed block can override a form's label position, redirect
 * URL, and action list for ONE placement. Those overrides are stored as block
 * attributes in the host post's content. Because the submission endpoints are
 * public (`__return_true`), the EFFECTIVE settings — recipients, webhook URLs,
 * and redirect — MUST be resolved entirely server-side from TRUSTED post content,
 * never from the request body. A visitor sends only a small, non-secret
 * `source_id` + immutable `embed_id` pair that NAMES a location in already-public content;
 * the server re-reads and structurally normalizes the override attributes from
 * there. Active provider settings are sanitized exactly once by the runner.
 *
 * Any ambiguous or hostile input FAILS SAFE to the form's own settings (which are
 * themselves safe: the admin recipient + the configured redirect). There is no
 * code path where a request-body value becomes a recipient, URL, or redirect.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Integrations\Multilingual_Facade;
use PressWOW\Forms\Integrations\Multilingual_Provider;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\Services\Actions\Action_Resolver;

/**
 * Resolves the effective settings for a submission, honoring trusted per-embed
 * overrides and failing safe to the form's own settings in every other case.
 */
final class Embed_Settings_Resolver {

	/**
	 * The embed block name whose placements may carry overrides.
	 */
	private const FORM_BLOCK = 'pwforms/form';

	/**
	 * Constructor.
	 *
	 * @param Action_Resolver|null $action_resolver Effective-actions resolver AND
	 *                                              the single action sanitize gate.
	 *                                              Lazily built when omitted so the
	 *                                              service stays trivially
	 *                                              constructable in isolation.
	 */
	public function __construct(
		private ?Action_Resolver $action_resolver = null,
		private ?Multilingual_Provider $multilingual = null,
		private ?\Closure $snapshot_observer = null
	) {
		$this->action_resolver = $this->action_resolver ?? new Action_Resolver();
		$this->multilingual    = $this->multilingual ?? new Multilingual_Facade();
	}

	/**
	 * Resolve the effective settings for a submission.
	 *
	 * The base settings are always the form's own. When an authorized public
	 * host post + one unique embed UUID whose `formId` matches the submitted form
	 * is found, that embed's enabled overrides REPLACE the corresponding base
	 * value (structurally normalized before the runner applies its provider gate).
	 * See the class docblock for the fail-safe contract.
	 *
	 * @param int    $form_id   Form post ID being submitted.
	 * @param int    $source_id Host post ID the embed lives on (non-secret), 0 = none.
	 * @param string $embed_id Persisted embed UUID. '' = none.
	 * @return array{actions: array<int, array<string, mixed>>, redirect_url: string, label_position: string}
	 */
	public function resolve( int $form_id, int $source_id = 0, string $embed_id = '' ): array {
		return $this->resolve_placement( $form_id, $source_id, $embed_id )->effective_settings;
	}

	/** Resolve provenance and effective settings from one immutable host read. */
	public function resolve_placement( int $form_id, int $source_id = 0, string $embed_id = '', string $reported_url = '', bool $allow_rendered_host = false ): Resolved_Embed_Placement {
		$base = array(
			'actions'        => $this->action_resolver->resolve_form_actions( $form_id ),
			'redirect_url'   => esc_url_raw( (string) get_post_meta( $form_id, Meta_Keys::REDIRECT_URL, true ) ),
			'label_position' => $this->normalize_label_position( (string) get_post_meta( $form_id, Meta_Keys::LABEL_POSITION, true ) ),
		);

		$normalized_embed_id = strtolower( $embed_id );
		$reported_url        = esc_url_raw( $reported_url );

		if ( '' !== $normalized_embed_id ) {
			$context = $this->embed_context( $form_id, $source_id, $normalized_embed_id );
			if ( null === $context ) {
				return $this->observe_placement(
					new Resolved_Embed_Placement(
						new Source_Provenance( $form_id, 0, '', '', '', $reported_url ),
						$base
					)
				);
			}

			$attrs = is_array( $context['block']['attrs'] ?? null ) ? $context['block']['attrs'] : array();

			// Each override is independent and gated by its own toggle; an un-toggled
			// setting keeps the form (base) value. Every value below is sourced from
			// $host->post_content — content only an edit_post-capable user could author.
			if ( ! empty( $attrs['overrideActions'] ) ) {
				// The embed's actions FULLY REPLACE the form's. Structural normalization
				// preserves unavailable types and caps the list without running providers.
				$base['actions'] = $this->action_resolver->normalize_structure( $attrs['actions'] ?? array() );
			}

			if ( ! empty( $attrs['overrideRedirect'] ) ) {
				$base['redirect_url'] = esc_url_raw( (string) ( $attrs['redirectUrl'] ?? '' ) );
			}

			if ( ! empty( $attrs['overrideLabelPosition'] ) ) {
				$base['label_position'] = $this->normalize_label_position( (string) ( $attrs['labelPosition'] ?? 'left' ) );
			}

			$host = $context['host'];
			return $this->observe_placement(
				$this->host_placement( $form_id, $host, $normalized_embed_id, $reported_url, $base, false )
			);
		}

		if ( $source_id > 0 ) {
			// Without a persisted embed UUID, per-embed overrides never apply:
			// effective settings always stay at the form's own defaults, while
			// server-owned host provenance still resolves when authorized.
			$host = $this->authorized_host( $source_id );
			if ( null !== $host && $this->host_embeds_form( $host, $form_id ) ) {
				return $this->observe_placement(
					$this->host_placement( $form_id, $host, '', $reported_url, $base, false )
				);
			}

			if ( $allow_rendered_host && $this->is_public_rendered_host( $source_id ) ) {
				$rendered_post = get_post( $source_id );
				if ( $rendered_post instanceof \WP_Post ) {
					return $this->observe_placement(
						$this->host_placement( $form_id, $rendered_post, '', $reported_url, $base, true )
					);
				}
			}
		}

		return $this->observe_placement(
			new Resolved_Embed_Placement(
				new Source_Provenance( $form_id, 0, '', '', '', $reported_url ),
				$base
			)
		);
	}

	/**
	 * Return the public host post after validating the named form embed.
	 *
	 * @param int    $form_id   Submitted form post ID.
	 * @param int    $source_id Named host post ID.
	 * @param string $embed_id Persisted embed UUID.
	 */
	public function source_post( int $form_id, int $source_id = 0, string $embed_id = '' ): ?\WP_Post {
		$embed_id = strtolower( $embed_id );
		if ( '' !== $embed_id ) {
			$context = $this->embed_context( $form_id, $source_id, $embed_id );
			return null === $context ? null : $context['host'];
		}

		if ( $source_id <= 0 ) {
			return null;
		}

		$host = $this->authorized_host( $source_id );
		if ( null === $host || ! $this->host_embeds_form( $host, $form_id ) ) {
			return null;
		}

		return $host;
	}

	/** Whether a public host post is publicly viewable and has no password gate. */
	public function is_public_rendered_host( int $source_id ): bool {
		if ( $source_id <= 0 ) {
			return false;
		}

		$host = get_post( $source_id );
		return $host instanceof \WP_Post
			&& is_post_publicly_viewable( $host )
			&& '' === $host->post_password;
	}

	/** Count how many times a UUID v4 embedId appears in a host post's parsed content. */
	public function embed_id_count( int $source_id, string $embed_id ): int {
		$embed_id = strtolower( $embed_id );
		if ( $source_id <= 0 || ! $this->is_embed_id( $embed_id ) ) {
			return 0;
		}

		$host = get_post( $source_id );
		if ( ! $host instanceof \WP_Post ) {
			return 0;
		}

		$count = 0;
		foreach ( $this->flatten_form_blocks( parse_blocks( $host->post_content ) ) as $block ) {
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			if ( strtolower( (string) ( $attrs['embedId'] ?? '' ) ) === $embed_id ) {
				++$count;
			}
		}

		return $count;
	}

	/** Whether an authorized host post explicitly embeds the resolved form in saved content or synced patterns. */
	public function has_saved_host_embed( int $form_id, int $source_id ): bool {
		$host = $this->authorized_host( $source_id );
		return null !== $host && $this->host_embeds_form( $host, $form_id );
	}

	/**
	 * Build a resolved placement from a validated host post without re-filtering overrides.
	 *
	 * @param array{actions: array<int, array<string, mixed>>, redirect_url: string, label_position: string} $effective_settings Normalized settings.
	 */
	private function host_placement(
		int $form_id,
		\WP_Post $host,
		string $embed_id,
		string $reported_url,
		array $effective_settings,
		bool $rendered_host
	): Resolved_Embed_Placement {
		$permalink = is_post_publicly_viewable( $host ) ? (string) get_permalink( $host ) : '';

		return new Resolved_Embed_Placement(
			new Source_Provenance(
				$form_id,
				(int) $host->ID,
				$embed_id,
				esc_url_raw( $permalink ),
				sanitize_text_field( get_the_title( $host ) ),
				$reported_url
			),
			$effective_settings,
			$rendered_host
		);
	}

	private function observe_placement( Resolved_Embed_Placement $placement ): Resolved_Embed_Placement {
		if ( null !== $this->snapshot_observer ) {
			( $this->snapshot_observer )( $placement );
		}

		return $placement;
	}

	private function authorized_host( int $source_id ): ?\WP_Post {
		if ( $source_id <= 0 ) {
			return null;
		}

		$host = get_post( $source_id );
		if ( ! $host instanceof \WP_Post ) {
			return null;
		}

		$is_public = is_post_publicly_viewable( $host );
		if ( ! $is_public && ( 'publish' !== $host->post_status || '' !== $host->post_password ) ) {
			return null;
		}
		// Keep explicit password check even when WordPress says publicly viewable.
		if ( $is_public && '' !== $host->post_password ) {
			return null;
		}
		/**
		 * Authorize a public fragment owned by an optional integration.
		 *
		 * Non-public hosts must be published and passwordless. Consumers must
		 * apply the same policy during rendering and REST token verification.
		 *
		 * @param bool     $is_public Whether WordPress considers the host public.
		 * @param \WP_Post $host      Post containing the saved form embed.
		 */
		if ( ! apply_filters( 'pwforms_embed_source_is_public', $is_public, $host ) ) {
			return null;
		}

		return $host;
	}

	private function host_embeds_form( \WP_Post $host, int $form_id ): bool {
		if ( $form_id <= 0 ) {
			return false;
		}

		foreach ( $this->flatten_form_blocks( parse_blocks( $host->post_content ) ) as $block ) {
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			if ( $this->multilingual->resolve_form_id( absint( $attrs['formId'] ?? 0 ), (int) $host->ID ) === $form_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Flatten a parsed block tree into all `pwforms/form` blocks in document order.
	 *
	 * Recurses innerBlocks (mirroring Form_Renderer / Form_Schema_Parser traversals)
	 * so an embed nested inside a core/group or core/columns is still found, in the
	 * same order both render and resolution see it.
	 *
	 * @param array<int, mixed> $blocks Parsed blocks (entries are normally arrays,
	 *                                  but the guard tolerates stray scalar values).
	 * @param array<int, true>  $visited_refs Reusable-block IDs already traversed.
	 * @return array<int, array<string, mixed>> Ordered `pwforms/form` blocks.
	 */
	private function flatten_form_blocks( array $blocks, array $visited_refs = array() ): array {
		$found = array();

		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			if ( self::FORM_BLOCK === (string) ( $block['blockName'] ?? '' ) ) {
				$found[] = $block;
			}

			if ( 'core/block' === (string) ( $block['blockName'] ?? '' ) ) {
				$ref = absint( $block['attrs']['ref'] ?? 0 );
				if ( 0 < $ref && ! isset( $visited_refs[ $ref ] ) ) {
					$pattern = get_post( $ref );
					if ( $pattern instanceof \WP_Post && 'wp_block' === $pattern->post_type ) {
						$next_refs         = $visited_refs;
						$next_refs[ $ref ] = true;
						$found             = array_merge(
							$found,
							$this->flatten_form_blocks( parse_blocks( $pattern->post_content ), $next_refs )
						);
					}
				}
			}

			$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			if ( ! empty( $inner ) ) {
				$found = array_merge( $found, $this->flatten_form_blocks( $inner, $visited_refs ) );
			}
		}

		return $found;
	}

	/**
	 * Resolve a validated public host post and its named form block.
	 *
	 * @param int    $form_id   Submitted form post ID.
	 * @param int    $source_id Named host post ID.
	 * @param string $embed_id Persisted embed UUID.
	 * @return array{host: \WP_Post, block: array<string, mixed>}|null
	 */
	private function embed_context( int $form_id, int $source_id, string $embed_id ): ?array {
		$embed_id = strtolower( $embed_id );
		if ( ! $this->is_embed_id( $embed_id ) ) {
			return null;
		}

		$host = $this->authorized_host( $source_id );
		if ( null === $host ) {
			return null;
		}

		$matches = array_values(
			array_filter(
				$this->flatten_form_blocks( parse_blocks( $host->post_content ) ),
				static function ( array $block ) use ( $embed_id ): bool {
					$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
					return strtolower( (string) ( $attrs['embedId'] ?? '' ) ) === $embed_id;
				}
			)
		);
		if ( 1 !== count( $matches ) ) {
			return null;
		}
		$block = $matches[0];

		$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		if ( $this->multilingual->resolve_form_id( absint( $attrs['formId'] ?? 0 ), $source_id ) !== $form_id ) {
			return null;
		}

		return array(
			'host'  => $host,
			'block' => $block,
		);
	}

	/** Validate a persisted UUID v4 embed identity. */
	private function is_embed_id( string $embed_id ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $embed_id );
	}

	/**
	 * Normalize a label position to the allowed set, defaulting to `left`.
	 *
	 * Mirrors Form_Renderer::normalize_label_position() / Meta_Registrar so the
	 * override re-runs through the same clamp as the form-level value.
	 *
	 * @param string $position Raw position.
	 * @return string
	 */
	private function normalize_label_position( string $position ): string {
		return in_array( $position, array( 'left', 'top', 'inside' ), true ) ? $position : 'left';
	}
}
