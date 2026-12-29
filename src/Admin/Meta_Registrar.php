<?php
/**
 * Registered post meta.
 *
 * @package PressWOW\Forms\Admin
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Admin;

use PressWOW\Forms\Integrations\Multilingual_Facade;
use PressWOW\Forms\Integrations\Multilingual_Provider;
use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Planner;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Field_Key;
use PressWOW\Forms\Services\Form_Document_Structure_Validator;
use PressWOW\Forms\Services\Form_Schema_Parser;

/** Registers REST-visible meta fields and action persistence guards. */
final class Meta_Registrar {

	private const OBJECT_REST_SCHEMA = array(
		'schema' => array(
			'type'                 => 'object',
			'additionalProperties' => true,
		),
	);

	private const ACTIONS_REST_SCHEMA = array(
		'schema' => array(
			'type'  => 'array',
			'items' => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'id', 'type', 'settings' ),
				'properties'           => array(
					'id'          => array( 'type' => 'string' ),
					'type'        => array( 'type' => 'string' ),
					'requirement' => array(
						'type'    => 'string',
						'default' => '',
					),
					'settings'    => array(
						'type'                 => 'object',
						'additionalProperties' => true,
					),
				),
			),
		),
	);

	private const ACTION_RESULTS_REST_SCHEMA = array(
		'schema' => array(
			'type'  => 'array',
			'items' => array(
				'type'                 => 'object',
				'additionalProperties' => true,
			),
		),
	);

	/** @var array<string, array{0: string, 1: mixed, 2: string, 3: bool|array<string, mixed>}> */
	private const FORM_META_SCHEMA = array(
		Meta_Keys::REDIRECT_URL   => array( 'string', '', 'esc_url_raw', true ),
		Meta_Keys::LABEL_POSITION => array( 'string', 'left', 'sanitize_label_position', true ),
		Meta_Keys::ACTIONS        => array( 'array', array(), 'sanitize_actions', self::ACTIONS_REST_SCHEMA ),
	);

	/** @var array<string, array{0: string, 1: mixed, 2: string, 3: bool|array<string, mixed>}> */
	private const SUBMISSION_META_SCHEMA = array(
		Meta_Keys::SUBMISSION_FORM_ID         => array( 'integer', 0, 'absint', true ),
		Meta_Keys::SUBMISSION_SOURCE_ID       => array( 'integer', 0, 'absint', true ),
		Meta_Keys::SUBMISSION_EMBED_ID        => array( 'string', '', 'sanitize_text_field', true ),
		Meta_Keys::SUBMISSION_PAGE_URL        => array( 'string', '', 'esc_url_raw', true ),
		Meta_Keys::SUBMISSION_SOURCE_URL      => array( 'string', '', 'esc_url_raw', true ),
		Meta_Keys::SUBMISSION_PAGE_TITLE      => array( 'string', '', 'sanitize_text_field', true ),
		Meta_Keys::SUBMISSION_PAYLOAD         => array( 'object', array(), 'sanitize_field_payload_meta', self::OBJECT_REST_SCHEMA ),
		Meta_Keys::SUBMISSION_LABELS          => array( 'object', array(), 'sanitize_field_labels_meta', self::OBJECT_REST_SCHEMA ),
		Meta_Keys::SUBMISSION_FINAL_PAYLOAD   => array( 'object', array(), 'array', false ),
		Meta_Keys::SUBMISSION_FINAL_LABELS    => array( 'object', array(), 'array', false ),
		Meta_Keys::SUBMISSION_SUBMITTED_AT    => array( 'string', '', 'sanitize_text_field', true ),
		Meta_Keys::SUBMISSION_LOCALE          => array( 'string', '', 'sanitize_locale_name', false ),
		Meta_Keys::SUBMISSION_CLIENT_ID       => array( 'string', '', 'sanitize_text_field', false ),
		Meta_Keys::SUBMISSION_ACTION_RESULTS  => array( 'array', array(), 'array', self::ACTION_RESULTS_REST_SCHEMA ),
		Meta_Keys::EFFECTIVE_SETTINGS         => array( 'array', array(), 'sanitize_effective_settings_meta', false ),
		Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT   => array( 'object', array(), 'array', false ),
		Meta_Keys::SUBMISSION_ATTEMPT_ID      => array( 'string', '', 'sanitize_text_field', false ),
		Meta_Keys::SUBMISSION_PAYLOAD_HASH    => array( 'string', '', 'sanitize_text_field', false ),
		Meta_Keys::SUBMISSION_LIFECYCLE_STATE => array( 'string', '', 'sanitize_text_field', false ),
		Meta_Keys::SUBMISSION_PUBLIC_RESPONSE => array( 'object', array(), 'array', false ),
		Meta_Keys::TOUCHED_FIELDS             => array( 'object', array(), 'sanitize_touched_fields_meta', false ),
		Meta_Keys::STARTED_AT                 => array( 'string', '', 'sanitize_text_field', true ),
		Meta_Keys::CURRENT_PAGE               => array( 'integer', 0, 'absint', true ),
	);

	private Action_Type_Registry $action_registry;
	private Action_Resolver $action_resolver;
	private Action_Planner $action_planner;
	private Form_Schema_Parser $schema_parser;
	private Multilingual_Provider $multilingual;

	public function __construct(
		?Action_Resolver $action_resolver = null,
		?Action_Type_Registry $action_registry = null,
		?Form_Schema_Parser $schema_parser = null,
		?Multilingual_Provider $multilingual = null,
		?Action_Planner $action_planner = null
	) {
		$this->action_registry = $action_registry ?? Action_Type_Registry::default_frozen();
		$this->action_resolver = $action_resolver ?? new Action_Resolver( $this->action_registry );
		$this->action_planner  = $action_planner ?? new Action_Planner( $this->action_registry );
		$this->schema_parser   = $schema_parser ?? new Form_Schema_Parser();
		$this->multilingual    = $multilingual ?? new Multilingual_Facade();
	}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_meta' ), 20 );
		add_action( 'rest_api_init', array( $this, 'register_rest_persistence_guards' ), 20 );
		add_filter( 'pre_update_post_metadata', array( $this, 'guard_direct_action_meta_update' ), 10, 5 );
		add_filter( 'add_post_metadata', array( $this, 'guard_direct_action_meta_add' ), 10, 5 );
	}

	public function register_rest_persistence_guards(): void {
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $post_type ) {
			add_filter( 'rest_pre_insert_' . $post_type, array( $this, 'authorize_rest_persistence' ), 10, 2 );
		}
	}

	/** Reject forged form actions and embed overrides before WordPress writes them. */
	public function authorize_rest_persistence( mixed $prepared_post, mixed $request ): mixed {
		if ( is_wp_error( $prepared_post ) || ! $request instanceof \WP_REST_Request ) {
			return $prepared_post;
		}

		$post_id   = absint( $request['id'] ?? 0 );
		$post_type = is_object( $prepared_post ) && isset( $prepared_post->post_type ) && is_string( $prepared_post->post_type )
			? $prepared_post->post_type
			: (string) get_post_type( $post_id );
		$content   = Form_Document_Structure_Validator::extract_rest_content( $request );
		$meta      = $request->get_param( 'meta' );

		if ( Form_Post_Type::POST_TYPE !== $post_type ) {
			if ( null === $content || ! str_contains( $content, 'pwforms/form' ) ) {
				return $prepared_post;
			}

			$blocks = Form_Document_Structure_Validator::parse_blocks_cached( $content );
			if ( ! $this->authorize_embed_blocks_against_post( $blocks, $post_id ) ) {
				return $this->forbidden_action_settings_error();
			}

			$reconciled = $this->reconcile_embed_blocks( $blocks, $post_id );
			if ( is_wp_error( $reconciled ) ) {
				return $reconciled;
			}
			if ( $reconciled['changed'] ) {
				$healed_content = serialize_blocks( $reconciled['blocks'] );
				if ( is_object( $prepared_post ) ) {
					$prepared_post->post_content = $healed_content;
				}
				$request->set_param( 'content', $healed_content );
			}

			return $prepared_post;
		}

		$has_actions_meta = is_array( $meta ) && array_key_exists( Meta_Keys::ACTIONS, $meta );
		if ( $has_actions_meta ) {
			$previous = $post_id > 0 ? get_post_meta( $post_id, Meta_Keys::ACTIONS, true ) : array();
			if ( ! $this->action_resolver->is_persistence_authorized( $meta[ Meta_Keys::ACTIONS ], $previous, 'form' ) ) {
				return $this->forbidden_action_settings_error();
			}
		}

		$blocks = null !== $content ? Form_Document_Structure_Validator::parse_blocks_cached( $content ) : null;
		if ( null !== $blocks && str_contains( (string) $content, 'pwforms/form' ) && ! $this->authorize_embed_blocks_against_post( $blocks, $post_id ) ) {
			return $this->forbidden_action_settings_error();
		}

		if ( null !== $blocks || $has_actions_meta ) {
			if ( null === $blocks ) {
				$authoritative = $post_id > 0 ? (string) get_post_field( 'post_content', $post_id, 'raw' ) : '';
				$blocks        = '' !== $authoritative ? Form_Document_Structure_Validator::parse_blocks_cached( $authoritative ) : array();
			}
			$proposed  = $has_actions_meta ? $meta[ Meta_Keys::ACTIONS ] : ( $post_id > 0 ? get_post_meta( $post_id, Meta_Keys::ACTIONS, true ) : array() );
			$integrity = $this->action_planner->reconcile_field_references(
				$this->action_resolver->sanitize_for_persistence( $proposed, 'form' ),
				$this->schema_parser->describe_blocks( $blocks )
			);
			if ( array() !== $integrity['diagnostics'] ) {
				return $this->invalid_action_references_error( $integrity['diagnostics'] );
			}
			if ( array() !== $integrity['repairs'] || $has_actions_meta ) {
				$meta                       = is_array( $meta ) ? $meta : array();
				$meta[ Meta_Keys::ACTIONS ] = $integrity['actions'];
				$request->set_param( 'meta', $meta );
			}
		}

		return $prepared_post;
	}

	/** Fail-closed backstop for non-REST updates to existing form action meta. */
	public function guard_direct_action_meta_update( mixed $check, mixed $object_id, mixed $meta_key, mixed $value, mixed $previous = null ): mixed {
		unset( $previous );
		return $this->guard_direct_action_meta( $check, $object_id, $meta_key, $value, true );
	}

	/** Fail-closed backstop for non-REST additions of form action meta. */
	public function guard_direct_action_meta_add( mixed $check, mixed $object_id, mixed $meta_key, mixed $value, mixed $unique = false ): mixed {
		unset( $unique );
		return $this->guard_direct_action_meta( $check, $object_id, $meta_key, $value, false );
	}

	/** Register all plugin meta from declarative schema tables. */
	public function register_meta(): void {
		$this->register_meta_table( Form_Post_Type::POST_TYPE, self::FORM_META_SCHEMA, array( $this, 'can_edit_post_meta' ) );
		$this->register_meta_table( Submission_Post_Type::POST_TYPE, self::SUBMISSION_META_SCHEMA, '__return_false' );
	}

	/**
	 * Preserve provider-owned case-sensitive keys in frozen effective actions.
	 *
	 * @return array{actions: array<int, array<string, mixed>>, redirect_url: string, label_position: string}
	 */
	public function sanitize_effective_settings_meta( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array(
				'actions'        => array(),
				'redirect_url'   => '',
				'label_position' => 'left',
			);
		}

		return array(
			'actions'        => $this->action_resolver->normalize_structure( $value['actions'] ?? array() ),
			'redirect_url'   => esc_url_raw( (string) ( $value['redirect_url'] ?? '' ) ),
			'label_position' => $this->sanitize_label_position( $value['label_position'] ?? 'left' ),
		);
	}

	/** @return array<string, mixed> */
	public function sanitize_field_payload_meta( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$clean = array();
		foreach ( $value as $key => $item ) {
			$clean_key = $this->sanitize_field_meta_key( $key );
			if ( '' !== $clean_key ) {
				$clean[ $clean_key ] = $this->sanitize_payload_value( $item );
			}
		}

		return $clean;
	}

	/** @return array<string, string> */
	public function sanitize_field_labels_meta( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$clean = array();
		foreach ( $value as $key => $label ) {
			$clean_key = $this->sanitize_field_meta_key( $key );
			if ( '' !== $clean_key && ! is_array( $label ) && ! is_object( $label ) ) {
				$clean[ $clean_key ] = sanitize_text_field( (string) $label );
			}
		}

		return $clean;
	}

	/** @return array<string, bool> */
	public function sanitize_touched_fields_meta( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$clean = array();
		foreach ( $value as $key => $touched ) {
			$clean_key = $this->sanitize_field_meta_key( $key );
			if ( '' !== $clean_key && ( true === $touched || 1 === $touched || '1' === $touched ) ) {
				$clean[ $clean_key ] = true;
			}
		}

		return $clean;
	}

	public function can_edit_post_meta( mixed $allowed, mixed $meta_key, mixed $object_id ): bool {
		unset( $allowed, $meta_key );
		return is_numeric( $object_id ) && current_user_can( 'edit_post', (int) $object_id );
	}

	public function sanitize_label_position( mixed $value ): string {
		$value = sanitize_key( (string) $value );
		return in_array( $value, array( 'left', 'top', 'inside' ), true ) ? $value : 'left';
	}

	/** @return array<int, array<string, mixed>> */
	public function sanitize_actions( mixed $value ): array {
		return $this->action_resolver->sanitize_for_persistence( $value );
	}

	private function guard_direct_action_meta( mixed $check, mixed $object_id, mixed $meta_key, mixed $value, bool $is_update ): mixed {
		$post_id = is_numeric( $object_id ) ? (int) $object_id : 0;
		if ( null !== $check || Meta_Keys::ACTIONS !== $meta_key || Form_Post_Type::POST_TYPE !== get_post_type( $post_id ) ) {
			return $check;
		}

		$previous = $is_update ? get_post_meta( $post_id, Meta_Keys::ACTIONS, true ) : array();
		return $this->action_resolver->is_persistence_authorized( $value, $previous, 'form' ) ? null : false;
	}

	/** @param array<int, mixed> $blocks Proposed parsed blocks. */
	private function authorize_embed_blocks_against_post( array $blocks, int $post_id ): bool {
		$previous_content = $post_id > 0 ? (string) get_post_field( 'post_content', $post_id, 'raw' ) : '';
		$previous_blocks  = str_contains( $previous_content, 'pwforms/form' )
			? Form_Document_Structure_Validator::parse_blocks_cached( $previous_content )
			: array();

		$proposed = $this->embed_action_placements( $blocks, false );
		if ( null === $proposed ) {
			return false;
		}
		$previous = $this->embed_action_placements( $previous_blocks, true ) ?? array();

		foreach ( $proposed as $embed_id => $placement ) {
			$prior            = $previous[ $embed_id ] ?? null;
			$previous_actions = is_array( $prior ) && $prior['form_id'] === $placement['form_id'] ? $prior['actions'] : array();
			if ( ! $this->action_resolver->is_persistence_authorized( $placement['actions'], $previous_actions, 'embed' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<int, mixed> $blocks Host blocks.
	 * @return array{blocks: array<int, mixed>, changed: bool}|\WP_Error
	 */
	private function reconcile_embed_blocks( array $blocks, int $source_id ): array|\WP_Error {
		$changed = false;
		foreach ( $blocks as &$block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			if ( 'pwforms/form' === (string) ( $block['blockName'] ?? '' ) && ! empty( $attrs['overrideActions'] ) ) {
				$form_id   = $this->multilingual->resolve_form_id( absint( $attrs['formId'] ?? 0 ), $source_id );
				$integrity = $this->action_planner->reconcile_field_references(
					$this->action_resolver->sanitize_for_persistence( $attrs['actions'] ?? array(), 'embed' ),
					$form_id > 0 ? $this->schema_parser->describe_form( $form_id ) : array()
				);
				if ( array() !== $integrity['diagnostics'] ) {
					return $this->invalid_action_references_error( $integrity['diagnostics'] );
				}
				if ( array() !== $integrity['repairs'] ) {
					$attrs['actions'] = $integrity['actions'];
					$block['attrs']   = $attrs;
					$changed          = true;
				}
			}
			$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
			if ( array() !== $inner ) {
				$nested = $this->reconcile_embed_blocks( $inner, $source_id );
				if ( is_wp_error( $nested ) ) {
					return $nested;
				}
				if ( $nested['changed'] ) {
					$block['innerBlocks'] = $nested['blocks'];
					$changed              = true;
				}
			}
		}
		unset( $block );

		return array(
			'blocks'  => $blocks,
			'changed' => $changed,
		);
	}

	/**
	 * @param array<int, mixed> $blocks Parsed blocks.
	 * @return array<string, array{form_id: int, actions: mixed}>|null
	 */
	private function embed_action_placements( array $blocks, bool $is_prior ): ?array {
		$placements = array();
		$seen       = array();
		$valid      = true;
		$walk       = static function ( array $block_list ) use ( &$walk, &$placements, &$seen, &$valid, $is_prior ): void {
			foreach ( $block_list as $block ) {
				if ( ! is_array( $block ) ) {
					continue;
				}
				$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				if ( 'pwforms/form' === (string) ( $block['blockName'] ?? '' ) ) {
					$embed_id     = strtolower( (string) ( $attrs['embedId'] ?? '' ) );
					$has_override = ! empty( $attrs['overrideActions'] ) || ! empty( $attrs['overrideRedirect'] ) || ! empty( $attrs['overrideLabelPosition'] );
					if ( '' === $embed_id && ! $has_override ) {
						continue;
					}
					if ( ! wp_is_uuid( $embed_id, 4 ) || isset( $seen[ $embed_id ] ) ) {
						if ( ! $is_prior ) {
							$valid = false;
						}
						continue;
					}
					$seen[ $embed_id ] = true;
					if ( ! empty( $attrs['overrideActions'] ) ) {
						$placements[ $embed_id ] = array(
							'form_id' => absint( $attrs['formId'] ?? 0 ),
							'actions' => $attrs['actions'] ?? array(),
						);
					}
				}
				$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
				if ( array() !== $inner ) {
					$walk( $inner );
				}
			}
		};
		$walk( $blocks );

		return $valid ? $placements : null;
	}

	private function forbidden_action_settings_error(): \WP_Error {
		return new \WP_Error( 'pwforms_action_settings_forbidden', __( 'You are not allowed to save one or more action settings.', 'presswow-forms' ), array( 'status' => 403 ) );
	}

	/** @param array<int, array<string, mixed>> $diagnostics */
	private function invalid_action_references_error( array $diagnostics ): \WP_Error {
		$first = $diagnostics[0];
		return new \WP_Error(
			'pwforms_action_references_invalid',
			__( 'One or more action references no longer match the form fields.', 'presswow-forms' ),
			array(
				'status'      => 400,
				'action_id'   => (string) ( $first['actionId'] ?? '' ),
				'control_key' => (string) ( $first['controlKey'] ?? '' ),
				'reference'   => (string) ( $first['reference'] ?? '' ),
			)
		);
	}

	/** @param array<string, array{0: string, 1: mixed, 2: string, 3: bool|array<string, mixed>}> $schema */
	private function register_meta_table( string $post_type, array $schema, callable $auth_callback ): void {
		foreach ( $schema as $meta_key => [ $type, $default, $sanitizer, $show_in_rest ] ) {
			register_post_meta(
				$post_type,
				$meta_key,
				array(
					'type'              => $type,
					'single'            => true,
					'default'           => $default,
					'sanitize_callback' => $this->resolve_sanitizer( $sanitizer ),
					'auth_callback'     => $auth_callback,
					'show_in_rest'      => $show_in_rest,
				)
			);
		}
	}

	private function resolve_sanitizer( string $sanitizer ): callable {
		return match ( $sanitizer ) {
			'array'                            => static fn( mixed $value ): array => is_array( $value ) ? $value : array(),
			'absint', 'esc_url_raw', 'sanitize_text_field', 'sanitize_locale_name' => $sanitizer,
			'sanitize_label_position', 'sanitize_actions', 'sanitize_effective_settings_meta',
			'sanitize_field_payload_meta', 'sanitize_field_labels_meta', 'sanitize_touched_fields_meta' => array( $this, $sanitizer ),
			default                            => 'sanitize_text_field',
		};
	}

	private function sanitize_field_meta_key( int|string $key ): string {
		$raw       = (string) $key;
		$canonical = Field_Key::sanitize_reference( $raw );
		return '' === $canonical || ( str_contains( $raw, '%' ) && ! str_contains( $canonical, '%' ) ) ? '' : $canonical;
	}

	private function sanitize_payload_value( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return is_bool( $value ) ? $value : sanitize_textarea_field( (string) $value );
		}

		$clean = array();
		foreach ( $value as $key => $item ) {
			$clean_key = sanitize_key( (string) $key );
			if ( '' !== $clean_key ) {
				$clean[ $clean_key ] = $this->sanitize_payload_value( $item );
			}
		}

		return $clean;
	}
}
