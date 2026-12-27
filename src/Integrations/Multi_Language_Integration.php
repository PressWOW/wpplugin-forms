<?php
/** Optional PressWOW Multi-Language integration. */

declare( strict_types=1 );

namespace PressWOW\Forms\Integrations;

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;

/** Provides linked and integrated form behavior through public pwmlang APIs. */
final class Multi_Language_Integration implements Multilingual_Provider {
	public const LANGUAGE_MAP_META = '_pwforms_pwmlang_language_map';
	/** @var array<int, int> Exact form IDs currently requesting projected content. */
	private static array $projected_form_scopes = array();

	/** @var array<string, string> Public field key => storage meta key. */
	private const SETTINGS_FIELDS = array(
		'pwforms.redirect_url'    => Meta_Keys::REDIRECT_URL,
		'pwforms.recipient_email' => Meta_Keys::RECIPIENT_EMAIL,
		'pwforms.email_subject'   => Meta_Keys::EMAIL_SUBJECT,
		'pwforms.label_position'  => Meta_Keys::LABEL_POSITION,
		'pwforms.from_name'       => Meta_Keys::FROM_NAME,
		'pwforms.reply_to_field'  => Meta_Keys::REPLY_TO_FIELD,
		'pwforms.actions'         => Meta_Keys::ACTIONS,
	);

	public function register_hooks(): void {
		add_filter( 'pwmlang_supported_post_types', array( $this, 'register_supported_post_type' ), 10, 2 );
		add_filter( 'pwmlang_post_fields', array( $this, 'register_post_fields' ), 10, 2 );
		add_filter( 'pwmlang_can_read_projected_post_content', array( $this, 'can_read_projected_form_content' ), 10, 4 );
		add_action( 'pwmlang_translation_created', array( $this, 'translation_created' ), 10, 5 );
		add_action( 'pwmlang_translation_linked', array( $this, 'translation_linked' ), 10, 5 );
		add_action( 'pwmlang_translation_unlinked', array( $this, 'translation_unlinked' ), 10, 5 );
		add_action( 'pwmlang_language_changed', array( $this, 'language_changed' ), 10, 5 );
	}

	/**
	 * Advertise Forms in Multi-Language configuration without opting it into linked mode.
	 *
	 * @param mixed $post_types   Supported post types.
	 * @param mixed $for_settings Whether queried for settings UI.
	 * @return list<string>
	 */
	public function register_supported_post_type( mixed $post_types, mixed $for_settings = false ): array {
		$post_types = is_array( $post_types ) ? array_values( array_filter( $post_types, 'is_string' ) ) : array();
		if ( (bool) $for_settings && ! in_array( Form_Post_Type::POST_TYPE, $post_types, true ) ) {
			$post_types[] = Form_Post_Type::POST_TYPE;
		}
		return $post_types;
	}

	/**
	 * Register form setting meta for initial copying and linked synchronization.
	 *
	 * @param mixed $fields    Fields.
	 * @param mixed $post_type Post type slug.
	 * @return array<string, mixed>
	 */
	public function register_post_fields( mixed $fields, mixed $post_type = '' ): array {
		$fields = is_array( $fields ) ? $fields : array();
		if ( Form_Post_Type::POST_TYPE !== $post_type ) {
			return $fields;
		}

		foreach ( self::SETTINGS_FIELDS as $field_key => $meta_key ) {
			$fields[ $field_key ] = array(
				'key'      => $field_key,
				'label'    => $this->field_label( $meta_key ),
				'storage'  => 'post_meta',
				'meta_key' => $meta_key,
				'copy'     => true,
				'link'     => true,
			);
		}

		return $fields;
	}

	public function resolve_form_id( int $form_id, int $context_post_id = 0 ): int {
		if ( $form_id <= 0 || 'linked' !== $this->post_type_mode() || '' === $this->post_language( $form_id ) ) {
			return $form_id;
		}
		$language = $context_post_id > 0 ? $this->post_language( $context_post_id ) : '';
		$language = '' !== $language ? $language : $this->current_language();
		if ( '' === $language ) {
			return $form_id;
		}

		$map           = $this->readable_map( $form_id );
		$translated_id = absint( $map[ $language ] ?? 0 );
		if ( ! $this->is_published_form( $translated_id ) ) {
			return $form_id;
		}

		return $translated_id;
	}

	public function get_form_translation_ids( int $form_id ): array {
		if ( $form_id <= 0 || 'linked' !== $this->post_type_mode() || '' === $this->post_language( $form_id ) ) {
			return array();
		}
		$ids = array_map( 'absint', array_values( $this->readable_map( $form_id ) ) );
		$ids = array_values(
			array_unique(
				array_filter( $ids, fn( int $post_id ): bool => Form_Post_Type::POST_TYPE === get_post_type( $post_id ) )
			)
		);
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	public function get_form_content( int $form_id ): string {
		$content = (string) get_post_field( 'post_content', $form_id, 'raw' );
		if ( 'integrated' !== $this->post_type_mode() || ! function_exists( 'pwmlang_get_projected_post_content' ) ) {
			return $content;
		}

		self::$projected_form_scopes[ $form_id ] = ( self::$projected_form_scopes[ $form_id ] ?? 0 ) + 1;
		try {
			return pwmlang_get_projected_post_content( $form_id );
		} finally {
			--self::$projected_form_scopes[ $form_id ];
			if ( self::$projected_form_scopes[ $form_id ] <= 0 ) {
				unset( self::$projected_form_scopes[ $form_id ] );
			}
		}
	}

	/** Narrowly authorize one published private form while its content is requested. */
	public function can_read_projected_form_content( mixed $allowed, mixed $post = null, mixed $post_id = 0, mixed $language = '' ): bool {
		unset( $language );
		if ( (bool) $allowed ) {
			return true;
		}
		$id = is_numeric( $post_id ) ? (int) $post_id : 0;
		return $id > 0
			&& $post instanceof \WP_Post
			&& isset( self::$projected_form_scopes[ $id ] )
			&& $post->ID === $id
			&& Form_Post_Type::POST_TYPE === $post->post_type
			&& 'publish' === $post->post_status;
	}

	public function add_language_query_arg( array $query_args, int $context_post_id = 0 ): array {
		$language = $context_post_id > 0 ? $this->post_language( $context_post_id ) : '';
		$language = '' !== $language ? $language : $this->current_language();
		if ( '' !== $language ) {
			$query_args['language'] = $language;
		}
		return $query_args;
	}

	/** Cache the linked group while the authorized creation mutation runs. */
	public function translation_created( mixed $kind, mixed $source = 0, mixed $target = 0, mixed $target_code = '', mixed $taxonomy = '' ): void {
		unset( $taxonomy );
		$source_id = is_numeric( $source ) ? (int) $source : 0;
		$target_id = is_numeric( $target ) ? (int) $target : 0;
		$code      = is_string( $target_code ) ? $target_code : '';
		if ( 'post' !== $kind || Form_Post_Type::POST_TYPE !== get_post_type( $source_id ) || Form_Post_Type::POST_TYPE !== get_post_type( $target_id ) ) {
			return;
		}

		$this->rebuild_group_map( array( $source_id, $target_id ), array( $code => $target_id ) );
	}

	/** Refresh a group cache after a linked mutation. */
	public function translation_linked( mixed $kind, mixed $group_id = '', mixed $object_id = 0, mixed $code = '', mixed $taxonomy = '' ): void {
		unset( $group_id, $taxonomy );
		$id        = is_numeric( $object_id ) ? (int) $object_id : 0;
		$lang_code = is_string( $code ) ? $code : '';
		if ( 'post' === $kind && Form_Post_Type::POST_TYPE === get_post_type( $id ) ) {
			$this->rebuild_group_map( array( $id ), array( $lang_code => $id ) );
		}
	}

	/** Remove stale sibling maps after an unlink mutation. */
	public function translation_unlinked( mixed $kind, mixed $group_id = '', mixed $object_id = 0, mixed $code = '', mixed $taxonomy = '' ): void {
		unset( $group_id, $code, $taxonomy );
		$id = is_numeric( $object_id ) ? (int) $object_id : 0;
		if ( 'post' !== $kind || Form_Post_Type::POST_TYPE !== get_post_type( $id ) ) {
			return;
		}

		$old_ids = array_map( 'absint', array_values( $this->stored_map( $id ) ) );
		delete_post_meta( $id, self::LANGUAGE_MAP_META );
		$sibling_ids = array_values( array_filter( $old_ids, static fn( int $post_id ): bool => $post_id !== $id ) );
		if ( ! empty( $sibling_ids ) ) {
			$this->rebuild_group_map( $sibling_ids, array(), array( $id ) );
		}
	}

	/** Refresh a group cache when a linked object's language changes. */
	public function language_changed( mixed $kind, mixed $object_id = 0, mixed $old_code = '', mixed $new_code = '', mixed $taxonomy = '' ): void {
		unset( $old_code, $taxonomy );
		$id        = is_numeric( $object_id ) ? (int) $object_id : 0;
		$lang_code = is_string( $new_code ) ? $new_code : '';
		if ( 'post' === $kind && Form_Post_Type::POST_TYPE === get_post_type( $id ) ) {
			$this->rebuild_group_map( array( $id ), array( $lang_code => $id ) );
		}
	}

	/**
	 * @param list<int>          $seed_ids IDs known to belong to the group.
	 * @param array<string, int> $seed_map Language mappings known from the lifecycle event.
	 * @param list<int>          $excluded_ids IDs explicitly removed by the lifecycle event.
	 * @return array<string, int>
	 */
	private function rebuild_group_map( array $seed_ids, array $seed_map = array(), array $excluded_ids = array() ): array {
		if ( $this->has_complete_group_visibility() ) {
			$authoritative = $this->authoritative_lifecycle_result( $seed_ids, $seed_map, $excluded_ids );
			if ( 'unavailable' !== $authoritative['status'] ) {
				return $authoritative['map'];
			}
		}

		$excluded = array_fill_keys( array_map( 'absint', $excluded_ids ), true );
		$map      = $this->normalize_map( $seed_map );
		$queue    = array_values( array_unique( array_merge( array_map( 'absint', $seed_ids ), array_values( $map ) ) ) );
		$seen     = array();

		while ( ! empty( $queue ) ) {
			$post_id = absint( array_shift( $queue ) );
			if ( $post_id <= 0 || isset( $seen[ $post_id ] ) || isset( $excluded[ $post_id ] ) ) {
				continue;
			}
			$seen[ $post_id ] = true;

			$known_maps = array( $this->stored_map( $post_id ) );
			if ( function_exists( 'pwmlang_get_post_translations' ) ) {
				$translations = pwmlang_get_post_translations( $post_id );
				if ( is_array( $translations ) ) {
					$known_maps[] = $translations;
				}
			}

			foreach ( $known_maps as $known_map ) {
				foreach ( $this->normalize_map( $known_map ) as $code => $translated_id ) {
					if ( ! isset( $excluded[ $translated_id ] ) ) {
						$map[ $code ] = $translated_id;
						$queue[]      = $translated_id;
					}
				}
			}

			$language = $this->post_language( $post_id );
			if ( '' !== $language ) {
				$map[ $language ] = $post_id;
			}
		}

		$map = array_filter(
			$map,
			fn( int $post_id, string $code ): bool => Form_Post_Type::POST_TYPE === get_post_type( $post_id ) && $code === $this->post_language( $post_id ),
			ARRAY_FILTER_USE_BOTH
		);
		ksort( $map );
		$group_ids = array_values( array_unique( array_merge( array_keys( $seen ), array_values( $map ) ) ) );
		foreach ( $group_ids as $post_id ) {
			if ( ! isset( $excluded[ $post_id ] ) && '' !== $this->post_language( $post_id ) ) {
				update_post_meta( $post_id, self::LANGUAGE_MAP_META, $map );
			} else {
				delete_post_meta( $post_id, self::LANGUAGE_MAP_META );
			}
		}

		return $map;
	}

	/**
	 * Return caller-visible membership and persist repairs only with complete group visibility.
	 *
	 * @return array<string, int>
	 */
	private function readable_map( int $form_id ): array {
		if (
			'linked' === $this->post_type_mode()
			&& current_user_can( 'edit_post', $form_id )
			&& function_exists( 'pwmlang_get_post_translations' )
		) {
			$map = $this->public_map( $form_id );
			if ( null !== $map ) {
				if ( $this->has_complete_group_visibility() ) {
					$authoritative = $this->authoritative_map( $form_id );
					if ( null !== $authoritative ) {
						$this->persist_authoritative_map( $form_id, $authoritative );
					}
				}
				return $map;
			}
		}
		return $this->stored_map( $form_id );
	}

	/** @return array<string, int>|null */
	private function public_map( int $form_id ): ?array {
		if ( ! function_exists( 'pwmlang_get_post_translations' ) ) {
			return null;
		}
		$translations = pwmlang_get_post_translations( $form_id );
		if ( ! is_array( $translations ) ) {
			return null;
		}

		$map = array_filter(
			$this->normalize_map( $translations ),
			fn( int $post_id, string $code ): bool => Form_Post_Type::POST_TYPE === get_post_type( $post_id ) && $code === $this->post_language( $post_id ),
			ARRAY_FILTER_USE_BOTH
		);
		ksort( $map );
		return $map;
	}

	/**
	 * Rebuild from exact membership during a complete-visibility mutation.
	 *
	 * @param list<int>          $seed_ids IDs known from the lifecycle event.
	 * @param array<string, int> $seed_map Language mappings known from the event.
	 * @param list<int>          $excluded_ids IDs explicitly removed by the event.
	 * @return array{status: 'applied'|'postponed'|'unavailable', map: array<string, int>}
	 */
	private function authoritative_lifecycle_result( array $seed_ids, array $seed_map, array $excluded_ids ): array {
		if ( ! function_exists( 'pwmlang_get_authoritative_post_translations' ) ) {
			return array(
				'status' => 'unavailable',
				'map'    => array(),
			);
		}

		$excluded   = array_fill_keys( array_map( 'absint', $excluded_ids ), true );
		$event_map  = $this->normalize_map( $seed_map );
		$event_ids  = array_values( $event_map );
		$object_ids = array_values( array_unique( array_merge( array_map( 'absint', $seed_ids ), $event_ids ) ) );
		$stored     = array();
		/** @var array<string, array{map: array<string, int>, event_overlap: int, seed_overlap: int}> $candidates */
		$candidates = array();

		foreach ( $object_ids as $post_id ) {
			if ( $post_id <= 0 || isset( $excluded[ $post_id ] ) || Form_Post_Type::POST_TYPE !== get_post_type( $post_id ) ) {
				continue;
			}
			$stored[]  = $this->stored_map( $post_id );
			$exact_map = $this->authoritative_map( $post_id );
			if ( null === $exact_map ) {
				continue;
			}
			$exact_map = array_filter(
				$exact_map,
				static fn( int $translated_id ): bool => ! isset( $excluded[ $translated_id ] )
			);
			if ( empty( $exact_map ) ) {
				continue;
			}
			$signature = wp_json_encode( $exact_map );
			if ( ! is_string( $signature ) ) {
				continue;
			}
			if ( isset( $candidates[ $signature ] ) ) {
				continue;
			}
			$translated_ids           = array_values( $exact_map );
			$candidates[ $signature ] = array(
				'map'           => $exact_map,
				'event_overlap' => count( array_intersect( $translated_ids, $event_ids ) ),
				'seed_overlap'  => count( array_intersect( $translated_ids, $object_ids ) ),
			);
		}

		$map = $this->select_authoritative_candidate( array_values( $candidates ), ! empty( $event_ids ) );
		if ( null === $map ) {
			return array(
				'status' => 'postponed',
				'map'    => array(),
			);
		}

		$map = array_filter(
			$map,
			fn( int $post_id, string $code ): bool => ! isset( $excluded[ $post_id ] )
				&& Form_Post_Type::POST_TYPE === get_post_type( $post_id )
				&& $code === $this->post_language( $post_id ),
			ARRAY_FILTER_USE_BOTH
		);
		ksort( $map );

		$former_ids = array();
		foreach ( $stored as $stored_map ) {
			$former_ids = array_merge( $former_ids, array_map( 'absint', array_values( $stored_map ) ) );
		}
		$anchor = absint( reset( $map ) );
		$this->persist_authoritative_map( $anchor, $map, array_merge( $former_ids, $excluded_ids ), false );
		return array(
			'status' => 'applied',
			'map'    => $map,
		);
	}

	/**
	 * Select one unique strongest exact group without trusting seed order.
	 *
	 * @param list<array{map: array<string, int>, event_overlap: int, seed_overlap: int}> $candidates Exact group candidates.
	 * @return array<string, int>|null
	 */
	private function select_authoritative_candidate( array $candidates, bool $requires_event_overlap ): ?array {
		$best = null;
		$tied = false;
		foreach ( $candidates as $candidate ) {
			if (
				null === $best
				|| $candidate['event_overlap'] > $best['event_overlap']
				|| (
					$candidate['event_overlap'] === $best['event_overlap']
					&& $candidate['seed_overlap'] > $best['seed_overlap']
				)
			) {
				$best = $candidate;
				$tied = false;
				continue;
			}
			if (
				$candidate['event_overlap'] === $best['event_overlap']
				&& $candidate['seed_overlap'] === $best['seed_overlap']
			) {
				$tied = true;
			}
		}

		if ( null === $best || $tied || ( $requires_event_overlap && 0 === $best['event_overlap'] ) ) {
			return null;
		}
		return $best['map'];
	}

	/** @return array<string, int>|null */
	private function authoritative_map( int $form_id ): ?array {
		if ( ! $this->has_complete_group_visibility() || ! function_exists( 'pwmlang_get_authoritative_post_translations' ) ) {
			return null;
		}
		$translations = pwmlang_get_authoritative_post_translations( $form_id );
		if ( ! is_array( $translations ) || empty( $translations ) ) {
			return null;
		}

		$map = array_filter(
			$this->normalize_map( $translations ),
			fn( int $post_id, string $code ): bool => Form_Post_Type::POST_TYPE === get_post_type( $post_id )
				&& $code === $this->post_language( $post_id ),
			ARRAY_FILTER_USE_BOTH
		);
		if ( empty( $map ) || ! in_array( $form_id, $map, true ) ) {
			return null;
		}
		ksort( $map );
		return $map;
	}

	private function has_complete_group_visibility(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Replace cached membership from a complete authoritative public read.
	 *
	 * @param array<string, int> $map Authoritative language map.
	 * @param list<int>          $former_ids Additional cached or excluded IDs to remove.
	 * @param bool               $include_anchor_cache Whether to include the anchor's current cache as former membership.
	 */
	private function persist_authoritative_map( int $form_id, array $map, array $former_ids = array(), bool $include_anchor_cache = true ): void {
		$old_ids = $former_ids;
		if ( $include_anchor_cache ) {
			$old_ids = array_merge( $old_ids, array_map( 'absint', array_values( $this->stored_map( $form_id ) ) ) );
		}
		$new_ids = array_values( array_unique( array_map( 'absint', array_values( $map ) ) ) );
		foreach ( $new_ids as $post_id ) {
			update_post_meta( $post_id, self::LANGUAGE_MAP_META, $map );
		}
		foreach ( array_diff( array_unique( $old_ids ), $new_ids ) as $former_id ) {
			if (
				Form_Post_Type::POST_TYPE === get_post_type( $former_id )
				&& $this->former_cache_belongs_to_repaired_group( $former_id, $new_ids )
			) {
				delete_post_meta( $former_id, self::LANGUAGE_MAP_META );
			}
		}
	}

	/**
	 * Avoid erasing a former post's self-consistent cache for another exact group.
	 *
	 * @param list<int> $new_ids Repaired group IDs.
	 */
	private function former_cache_belongs_to_repaired_group( int $former_id, array $new_ids ): bool {
		$former_map = $this->normalize_map( $this->stored_map( $former_id ) );
		return empty( $former_map ) || ! empty( array_intersect( array_values( $former_map ), $new_ids ) );
	}

	/**
	 * @param array<mixed, mixed> $map Raw map.
	 * @return array<string, int>
	 */
	private function normalize_map( array $map ): array {
		$normalized = array();
		foreach ( $map as $code => $post_id ) {
			$code    = sanitize_key( (string) $code );
			$post_id = absint( $post_id );
			if ( '' !== $code && $post_id > 0 ) {
				$normalized[ $code ] = $post_id;
			}
		}
		return $normalized;
	}

	/** @return array<string, int> */
	private function stored_map( int $form_id ): array {
		$value = get_post_meta( $form_id, self::LANGUAGE_MAP_META, true );
		return is_array( $value ) ? $value : array();
	}

	private function post_language( int $post_id ): string {
		if ( ! function_exists( 'pwmlang_get_post_language' ) ) {
			return '';
		}
		$value = pwmlang_get_post_language( $post_id );
		return is_string( $value ) ? sanitize_key( $value ) : '';
	}

	private function current_language(): string {
		if ( ! function_exists( 'pwmlang_get_current_language' ) ) {
			return '';
		}
		$value = pwmlang_get_current_language();
		return is_string( $value ) ? sanitize_key( $value ) : '';
	}

	private function post_type_mode(): string {
		if ( ! function_exists( 'pwmlang_get_post_type_mode' ) ) {
			return 'off';
		}
		$value = pwmlang_get_post_type_mode( Form_Post_Type::POST_TYPE );
		return is_string( $value ) ? $value : 'off';
	}

	private function is_published_form( int $post_id ): bool {
		return $post_id > 0 && Form_Post_Type::POST_TYPE === get_post_type( $post_id ) && 'publish' === get_post_status( $post_id );
	}

	private function field_label( string $meta_key ): string {
		$labels = array(
			Meta_Keys::REDIRECT_URL    => __( 'Redirect URL', 'presswow-forms' ),
			Meta_Keys::RECIPIENT_EMAIL => __( 'Recipient email', 'presswow-forms' ),
			Meta_Keys::EMAIL_SUBJECT   => __( 'Email subject', 'presswow-forms' ),
			Meta_Keys::LABEL_POSITION  => __( 'Label position', 'presswow-forms' ),
			Meta_Keys::FROM_NAME       => __( 'From name', 'presswow-forms' ),
			Meta_Keys::REPLY_TO_FIELD  => __( 'Reply-to field', 'presswow-forms' ),
			Meta_Keys::ACTIONS         => __( 'Actions', 'presswow-forms' ),
		);
		return $labels[ $meta_key ];
	}
}
