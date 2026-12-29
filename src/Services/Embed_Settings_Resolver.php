<?php
/**
 * Tamper-safe per-embed setting override resolver.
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
 * Resolves effective settings for a submission from trusted host-post content,
 * failing safe to the form's own settings in every ambiguous or hostile case.
 */
final class Embed_Settings_Resolver {

	private const FORM_BLOCK = 'pwforms/form';

	/** @var array<int, array{hash: string, refs: array<int, string>, attrs: array<int, array<string, mixed>>}> */
	private array $host_blocks_cache = array();

	public function __construct(
		private ?Action_Resolver $action_resolver = null,
		private ?Multilingual_Provider $multilingual = null,
		private ?\Closure $snapshot_observer = null
	) {
		$this->action_resolver ??= new Action_Resolver();
		$this->multilingual    ??= new Multilingual_Facade();
	}

	/** Normalize a label position to the allowed set, defaulting to `left`. */
	public static function normalize_label_position( string $position ): string {
		return in_array( $position, array( 'left', 'top', 'inside' ), true ) ? $position : 'left';
	}

	/** @return array{actions: array<int, array<string, mixed>>, redirect_url: string, label_position: string} */
	public function resolve( int $form_id, int $source_id = 0, string $embed_id = '' ): array {
		return $this->resolve_placement( $form_id, $source_id, $embed_id )->effective_settings;
	}

	/** Return the validated public host post containing the form embed, or null. */
	public function source_post( int $form_id, int $source_id = 0, string $embed_id = '' ): ?\WP_Post {
		$embed_id = strtolower( $embed_id );
		if ( '' !== $embed_id ) {
			return $this->embed_context( $form_id, $source_id, $embed_id )['host'] ?? null;
		}
		$host = $this->authorized_host( $source_id );
		return null !== $host && $this->host_embeds_form( $host, $form_id ) ? $host : null;
	}

	/** Resolve provenance and effective settings from one immutable host read. */
	public function resolve_placement( int $form_id, int $source_id = 0, string $embed_id = '', string $reported_url = '', bool $allow_rendered_host = false ): Resolved_Embed_Placement {
		$embed_id     = strtolower( $embed_id );
		$reported_url = esc_url_raw( $reported_url );
		$placement    = null;

		if ( '' !== $embed_id ) {
			$context = $this->embed_context( $form_id, $source_id, $embed_id );
			if ( null !== $context ) {
				$attrs     = $context['attrs'];
				$effective = array(
					'actions'        => ! empty( $attrs['overrideActions'] )
						? $this->action_resolver->normalize_structure( $attrs['actions'] ?? array() )
						: $this->action_resolver->resolve_form_actions( $form_id ),
					'redirect_url'   => ! empty( $attrs['overrideRedirect'] )
						? esc_url_raw( (string) ( $attrs['redirectUrl'] ?? '' ) )
						: esc_url_raw( (string) get_post_meta( $form_id, Meta_Keys::REDIRECT_URL, true ) ),
					'label_position' => ! empty( $attrs['overrideLabelPosition'] )
						? self::normalize_label_position( (string) ( $attrs['labelPosition'] ?? 'left' ) )
						: self::normalize_label_position( (string) get_post_meta( $form_id, Meta_Keys::LABEL_POSITION, true ) ),
				);
				$placement = $this->host_placement( $form_id, $context['host'], $embed_id, $reported_url, $effective, false );
			}
		} elseif ( $source_id > 0 ) {
			$host = get_post( $source_id );
			if ( $host instanceof \WP_Post && '' === $host->post_password ) {
				if ( $this->is_authorized_host( $host ) && $this->host_embeds_form( $host, $form_id ) ) {
					$placement = $this->host_placement( $form_id, $host, '', $reported_url, $this->base_settings( $form_id ), false );
				} elseif ( $allow_rendered_host && is_post_publicly_viewable( $host ) ) {
					$placement = $this->host_placement( $form_id, $host, '', $reported_url, $this->base_settings( $form_id ), true );
				}
			}
		}

		$placement ??= new Resolved_Embed_Placement(
			new Source_Provenance( $form_id, 0, '', '', '', $reported_url ),
			$this->base_settings( $form_id )
		);

		if ( null !== $this->snapshot_observer ) {
			( $this->snapshot_observer )( $placement );
		}

		return $placement;
	}

	/** Whether a public host post is publicly viewable and has no password gate. */
	public function is_public_rendered_host( int $source_id ): bool {
		$host = $source_id > 0 ? get_post( $source_id ) : null;
		return $host instanceof \WP_Post && '' === $host->post_password && is_post_publicly_viewable( $host );
	}

	/** Count how many times a UUID v4 embedId appears in a host post's parsed content. */
	public function embed_id_count( int $source_id, string $embed_id ): int {
		$embed_id = strtolower( $embed_id );
		$host     = ( $source_id > 0 && ! str_contains( $embed_id, "\n" ) && wp_is_uuid( $embed_id, 4 ) ) ? get_post( $source_id ) : null;
		return $host instanceof \WP_Post ? count( $this->matching_embed_attrs( $host, $embed_id ) ) : 0;
	}

	/** Whether an authorized host post explicitly embeds the resolved form in saved content or synced patterns. */
	public function has_saved_host_embed( int $form_id, int $source_id ): bool {
		$host = $this->authorized_host( $source_id );
		return null !== $host && $this->host_embeds_form( $host, $form_id );
	}

	/** @return array{actions: array<int, array<string, mixed>>, redirect_url: string, label_position: string} */
	private function base_settings( int $form_id ): array {
		return array(
			'actions'        => $this->action_resolver->resolve_form_actions( $form_id ),
			'redirect_url'   => esc_url_raw( (string) get_post_meta( $form_id, Meta_Keys::REDIRECT_URL, true ) ),
			'label_position' => self::normalize_label_position( (string) get_post_meta( $form_id, Meta_Keys::LABEL_POSITION, true ) ),
		);
	}

	/** @param array{actions: array<int, array<string, mixed>>, redirect_url: string, label_position: string} $effective_settings Normalized settings. */
	private function host_placement( int $form_id, \WP_Post $host, string $embed_id, string $reported_url, array $effective_settings, bool $rendered_host ): Resolved_Embed_Placement {
		return new Resolved_Embed_Placement(
			new Source_Provenance(
				$form_id,
				(int) $host->ID,
				$embed_id,
				esc_url_raw( is_post_publicly_viewable( $host ) ? (string) get_permalink( $host ) : '' ),
				sanitize_text_field( get_the_title( $host ) ),
				$reported_url
			),
			$effective_settings,
			$rendered_host
		);
	}

	private function authorized_host( int $source_id ): ?\WP_Post {
		$host = $source_id > 0 ? get_post( $source_id ) : null;
		return ( $host instanceof \WP_Post && '' === $host->post_password && $this->is_authorized_host( $host ) ) ? $host : null;
	}

	private function is_authorized_host( \WP_Post $host ): bool {
		$is_public = is_post_publicly_viewable( $host );
		if ( ! $is_public && 'publish' !== $host->post_status ) {
			return false;
		}
		/**
		 * Authorize a public fragment owned by an optional integration.
		 *
		 * @param bool     $is_public Whether WordPress considers the host public.
		 * @param \WP_Post $host      Post containing the saved form embed.
		 */
		return (bool) apply_filters( 'pwforms_embed_source_is_public', $is_public, $host );
	}

	private function host_embeds_form( \WP_Post $host, int $form_id ): bool {
		if ( $form_id <= 0 ) {
			return false;
		}
		foreach ( $this->host_form_attrs( $host ) as $attrs ) {
			if ( $this->multilingual->resolve_form_id( absint( $attrs['formId'] ?? 0 ), (int) $host->ID ) === $form_id ) {
				return true;
			}
		}
		return false;
	}

	/** @return array<int, array<string, mixed>> */
	private function matching_embed_attrs( \WP_Post $host, string $embed_id ): array {
		$matches = array();
		foreach ( $this->host_form_attrs( $host ) as $attrs ) {
			if ( strtolower( (string) ( $attrs['embedId'] ?? '' ) ) === $embed_id ) {
				$matches[] = $attrs;
			}
		}
		return $matches;
	}

	/** @return array<int, array<string, mixed>> */
	private function host_form_attrs( \WP_Post $host ): array {
		$content = $host->post_content;
		if ( ! str_contains( $content, self::FORM_BLOCK ) && ! str_contains( $content, 'wp:block' ) ) {
			return array();
		}

		$post_id = (int) $host->ID;
		$hash    = hash( 'xxh3', $content );
		$cached  = $this->host_blocks_cache[ $post_id ] ?? null;
		if ( null !== $cached && $cached['hash'] === $hash && $this->pattern_refs_match( $cached['refs'] ) ) {
			return $cached['attrs'];
		}

		$found = array();
		$refs  = array();
		$this->collect_form_attrs( parse_blocks( $content ), $found, $refs );
		$this->host_blocks_cache[ $post_id ] = array(
			'hash'  => $hash,
			'refs'  => $refs,
			'attrs' => $found,
		);
		return $found;
	}

	/** @param array<int, string> $refs */
	private function pattern_refs_match( array $refs ): bool {
		foreach ( $refs as $ref_id => $expected_hash ) {
			$pattern = get_post( $ref_id );
			$current = ( $pattern instanceof \WP_Post && 'wp_block' === $pattern->post_type ) ? hash( 'xxh3', $pattern->post_content ) : '';
			if ( $current !== $expected_hash ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array<int, mixed>                $blocks       Parsed blocks.
	 * @param array<int, array<string, mixed>> $found        Collected form block attributes.
	 * @param array<int, string>               $refs         Referenced synced-pattern content hashes.
	 * @param array<int, true>                 $visited_refs Reusable-block IDs already traversed.
	 */
	private function collect_form_attrs( array $blocks, array &$found, array &$refs, array $visited_refs = array() ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$name = (string) ( $block['blockName'] ?? '' );
			if ( self::FORM_BLOCK === $name ) {
				/** @var array<string, mixed> $attrs */
				$attrs   = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				$found[] = $attrs;
			} elseif ( 'core/block' === $name ) {
				$ref = absint( $block['attrs']['ref'] ?? 0 );
				if ( 0 < $ref && ! isset( $visited_refs[ $ref ] ) ) {
					$pattern = get_post( $ref );
					if ( $pattern instanceof \WP_Post && 'wp_block' === $pattern->post_type ) {
						$pattern_content = $pattern->post_content;
						$refs[ $ref ]    = hash( 'xxh3', $pattern_content );
						if ( str_contains( $pattern_content, self::FORM_BLOCK ) || str_contains( $pattern_content, 'wp:block' ) ) {
							$this->collect_form_attrs( parse_blocks( $pattern_content ), $found, $refs, $visited_refs + array( $ref => true ) );
						}
					} else {
						$refs[ $ref ] = '';
					}
				}
			}
			if ( is_array( $block['innerBlocks'] ?? null ) && array() !== $block['innerBlocks'] ) {
				$this->collect_form_attrs( $block['innerBlocks'], $found, $refs, $visited_refs );
			}
		}
	}

	/** @return array{host: \WP_Post, attrs: array<string, mixed>}|null */
	private function embed_context( int $form_id, int $source_id, string $embed_id ): ?array {
		$embed_id = strtolower( $embed_id );
		if ( str_contains( $embed_id, "\n" ) || ! wp_is_uuid( $embed_id, 4 ) ) {
			return null;
		}
		$host = $this->authorized_host( $source_id );
		if ( null === $host ) {
			return null;
		}
		$matches = $this->matching_embed_attrs( $host, $embed_id );
		if ( 1 !== count( $matches ) || $this->multilingual->resolve_form_id( absint( $matches[0]['formId'] ?? 0 ), $source_id ) !== $form_id ) {
			return null;
		}
		return array(
			'host'  => $host,
			'attrs' => $matches[0],
		);
	}
}
