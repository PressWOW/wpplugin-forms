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
use PressWOW\Forms\Services\Actions\Action_Field_Reference_Integrity;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Actions\Action_Type_Registry;
use PressWOW\Forms\Services\Field_Key;
use PressWOW\Forms\Services\Form_Schema_Parser;

/**
 * Registers REST-visible meta fields.
 */
final class Meta_Registrar {

	/**
	 * Constructor.
	 *
	 * @param Action_Resolver|null       $action_resolver Single action sanitize gate.
	 * @param Action_Type_Registry|null  $action_registry Frozen action definitions.
	 * @param Form_Schema_Parser|null    $schema_parser Authoritative field descriptors.
	 * @param Multilingual_Provider|null $multilingual Effective reusable-form resolver.
	 */
	public function __construct(
		private ?Action_Resolver $action_resolver = null,
		private ?Action_Type_Registry $action_registry = null,
		private ?Form_Schema_Parser $schema_parser = null,
		private ?Multilingual_Provider $multilingual = null
	) {
		$this->action_registry = $this->action_registry ?? Action_Type_Registry::default_frozen();
		$this->action_resolver = $this->action_resolver ?? new Action_Resolver( $this->action_registry );
		$this->schema_parser   = $this->schema_parser ?? new Form_Schema_Parser();
		$this->multilingual    = $this->multilingual ?? new Multilingual_Facade();
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_meta' ), 20 );
		add_action( 'rest_api_init', array( $this, 'register_rest_persistence_guards' ), 20 );
		add_filter( 'pre_update_post_metadata', array( $this, 'guard_direct_action_meta_update' ), 10, 5 );
		add_filter( 'add_post_metadata', array( $this, 'guard_direct_action_meta_add' ), 10, 5 );
	}

	/** Register REST pre-insert guards for every block-editor post type. */
	public function register_rest_persistence_guards(): void {
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $post_type ) {
			add_filter( 'rest_pre_insert_' . $post_type, array( $this, 'authorize_rest_persistence' ), 10, 2 );
		}
	}

	/**
	 * Reject forged form actions and embed overrides before WordPress writes them.
	 *
	 * @param mixed $prepared_post Prepared post object or a prior error.
	 * @param mixed $request       REST write request.
	 * @return mixed
	 */
	public function authorize_rest_persistence( mixed $prepared_post, mixed $request ): mixed {
		if ( is_wp_error( $prepared_post ) || ! $request instanceof \WP_REST_Request ) {
			return $prepared_post;
		}

		$post_id   = absint( $request['id'] ?? 0 );
		$post_type = is_object( $prepared_post ) && isset( $prepared_post->post_type ) && is_string( $prepared_post->post_type )
			? $prepared_post->post_type
			: (string) get_post_type( $post_id );
		$content   = $this->request_content( $request );
		$meta      = $request->get_param( 'meta' );

		if ( Form_Post_Type::POST_TYPE !== $post_type ) {
			if ( null === $content || ! str_contains( $content, 'pwforms/form' ) ) {
				return $prepared_post;
			}

			$blocks           = parse_blocks( $content );
			$previous_content = $post_id > 0 ? (string) get_post_field( 'post_content', $post_id, 'raw' ) : '';
			$previous_blocks  = str_contains( $previous_content, 'pwforms/form' ) ? parse_blocks( $previous_content ) : array();
			if ( ! $this->authorize_embed_blocks( $blocks, $previous_blocks ) ) {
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

		if ( is_array( $meta ) && array_key_exists( Meta_Keys::ACTIONS, $meta ) ) {
			$previous = $post_id > 0 ? get_post_meta( $post_id, Meta_Keys::ACTIONS, true ) : array();
			if ( ! $this->action_resolver->is_persistence_authorized( $meta[ Meta_Keys::ACTIONS ], $previous, 'form' ) ) {
				return $this->forbidden_action_settings_error();
			}
		}

		$blocks = null !== $content ? parse_blocks( $content ) : null;
		if ( null !== $blocks && str_contains( (string) $content, 'pwforms/form' ) ) {
			$previous_content = $post_id > 0 ? (string) get_post_field( 'post_content', $post_id, 'raw' ) : '';
			$previous_blocks  = str_contains( $previous_content, 'pwforms/form' ) ? parse_blocks( $previous_content ) : array();
			if ( ! $this->authorize_embed_blocks( $blocks, $previous_blocks ) ) {
				return $this->forbidden_action_settings_error();
			}
		}

		if ( null !== $blocks || ( is_array( $meta ) && array_key_exists( Meta_Keys::ACTIONS, $meta ) ) ) {
			if ( null === $blocks ) {
				$authoritative_content = $post_id > 0 ? (string) get_post_field( 'post_content', $post_id, 'raw' ) : '';
				$blocks                = '' !== $authoritative_content ? parse_blocks( $authoritative_content ) : array();
			}
			$proposed_actions = is_array( $meta ) && array_key_exists( Meta_Keys::ACTIONS, $meta )
				? $meta[ Meta_Keys::ACTIONS ]
				: ( $post_id > 0 ? get_post_meta( $post_id, Meta_Keys::ACTIONS, true ) : array() );
			$clean_actions    = $this->action_resolver->sanitize_for_persistence( $proposed_actions, 'form' );
			$integrity        = ( new Action_Field_Reference_Integrity() )->reconcile(
				$clean_actions,
				$this->action_registry->editor_definitions(),
				$this->schema_parser->describe_blocks( $blocks )
			);
			if ( array() !== $integrity['diagnostics'] ) {
				return $this->invalid_action_references_error( $integrity['diagnostics'] );
			}
			if ( array() !== $integrity['repairs'] || ( is_array( $meta ) && array_key_exists( Meta_Keys::ACTIONS, $meta ) ) ) {
				$meta                       = is_array( $meta ) ? $meta : array();
				$meta[ Meta_Keys::ACTIONS ] = $integrity['actions'];
				$request->set_param( 'meta', $meta );
			}
		}

		return $prepared_post;
	}

	/**
	 * Reconcile enabled embed overrides against the referenced form schema.
	 *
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
				$actions   = $this->action_resolver->sanitize_for_persistence( $attrs['actions'] ?? array(), 'embed' );
				$integrity = ( new Action_Field_Reference_Integrity() )->reconcile(
					$actions,
					$this->action_registry->editor_definitions(),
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

	/** Fail-closed backstop for non-REST updates to existing form action meta. */
	public function guard_direct_action_meta_update( mixed $check, mixed $object_id, mixed $meta_key, mixed $value, mixed $previous = null ): mixed {
		unset( $previous );
		$post_id = is_numeric( $object_id ) ? (int) $object_id : 0;
		if ( null !== $check || Meta_Keys::ACTIONS !== $meta_key || Form_Post_Type::POST_TYPE !== get_post_type( $post_id ) ) {
			return $check;
		}

		$stored = get_post_meta( $post_id, Meta_Keys::ACTIONS, true );
		return $this->action_resolver->is_persistence_authorized( $value, $stored, 'form' ) ? null : false;
	}

	/** Fail-closed backstop for non-REST additions of form action meta. */
	public function guard_direct_action_meta_add( mixed $check, mixed $object_id, mixed $meta_key, mixed $value, mixed $unique = false ): mixed {
		unset( $unique );
		$post_id = is_numeric( $object_id ) ? (int) $object_id : 0;
		if ( null !== $check || Meta_Keys::ACTIONS !== $meta_key || Form_Post_Type::POST_TYPE !== get_post_type( $post_id ) ) {
			return $check;
		}

		return $this->action_resolver->is_persistence_authorized( $value, array(), 'form' ) ? null : false;
	}

	/** Extract a raw REST content value when the request edits post content. */
	private function request_content( \WP_REST_Request $request ): ?string {
		if ( ! $request->has_param( 'content' ) ) {
			return null;
		}

		$content = $request->get_param( 'content' );
		if ( is_string( $content ) ) {
			return $content;
		}
		if ( is_array( $content ) && is_string( $content['raw'] ?? null ) ) {
			return $content['raw'];
		}

		return null;
	}

	/**
	 * Authorize enabled embed action overrides against the same prior placement.
	 *
	 * The immutable embed UUID and referenced form ID identify the placement. Stable
	 * action IDs then allow the provider contract to preserve only an unchanged
	 * protected setting inside that placement; copying an envelope elsewhere has
	 * no previous configuration and is rejected.
	 *
	 * @param array<int, mixed> $blocks          Proposed parsed blocks.
	 * @param array<int, mixed> $previous_blocks Previously persisted parsed blocks.
	 */
	private function authorize_embed_blocks( array $blocks, array $previous_blocks ): bool {
		$proposed = $this->embed_action_placements( $blocks );
		$previous = $this->embed_action_placements( $previous_blocks, true );
		if ( null === $proposed ) {
			return false;
		}
		$previous = $previous ?? array();

		foreach ( $proposed as $embed_id => $placement ) {
			$prior            = $previous[ $embed_id ] ?? $previous[ 'legacy:' . $placement['path'] ] ?? null;
			$previous_actions = is_array( $prior ) && $prior['form_id'] === $placement['form_id']
				? $prior['actions']
				: array();
			if ( ! $this->action_resolver->is_persistence_authorized( $placement['actions'], $previous_actions, 'embed' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Index enabled embed action overrides by immutable placement identity.
	 *
	 * @param array<int, mixed> $blocks Parsed blocks.
	 * @param bool              $allow_legacy_path Permit a previous persisted embed
	 *                                             without an identity to migrate at
	 *                                             the unchanged tree path.
	 * @return array<string, array{form_id: int, actions: mixed, path: string}>|null
	 *                                                        Null for an invalid or
	 *                                                        duplicate identity.
	 */
	private function embed_action_placements( array $blocks, bool $allow_legacy_path = false ): ?array {
		$placements = array();
		$seen       = array();
		$valid      = true;
		$walk       = function ( array $block_list, string $parent_path = '' ) use ( &$walk, &$placements, &$seen, &$valid, $allow_legacy_path ): void {
			foreach ( $block_list as $index => $block ) {
				if ( ! is_array( $block ) ) {
					continue;
				}
				$path  = '' === $parent_path ? (string) $index : $parent_path . '.' . $index;
				$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				if ( 'pwforms/form' === (string) ( $block['blockName'] ?? '' ) ) {
					$embed_id     = strtolower( (string) ( $attrs['embedId'] ?? '' ) );
					$has_override = ! empty( $attrs['overrideActions'] ) || ! empty( $attrs['overrideRedirect'] ) || ! empty( $attrs['overrideLabelPosition'] );
					if ( '' === $embed_id && ! $has_override ) {
						continue;
					}
					if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $embed_id ) ) {
						if ( $allow_legacy_path && $has_override ) {
							$placements[ 'legacy:' . $path ] = array(
								'form_id' => absint( $attrs['formId'] ?? 0 ),
								'actions' => $attrs['actions'] ?? array(),
								'path'    => $path,
							);
							continue;
						}
						$valid = false;
						continue;
					}
					if ( isset( $seen[ $embed_id ] ) ) {
						if ( $allow_legacy_path ) {
							// The editor retains the first previous owner of a duplicated
							// UUID and assigns new UUIDs to copies. Keep authority only for
							// that first owner; a repaired copy must not inherit it by path.
							continue;
						}
						$valid = false;
						continue;
					}
					$seen[ $embed_id ] = true;
					if ( ! empty( $attrs['overrideActions'] ) ) {
						$placements[ $embed_id ] = array(
							'form_id' => absint( $attrs['formId'] ?? 0 ),
							'actions' => $attrs['actions'] ?? array(),
							'path'    => $path,
						);
					}
				}
				$inner = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
				if ( array() !== $inner ) {
					$walk( $inner, $path );
				}
			}
		};
		$walk( $blocks );

		return $valid ? $placements : null;
	}

	/** Return the canonical REST error for a forged protected action save. */
	private function forbidden_action_settings_error(): \WP_Error {
		return new \WP_Error(
			'pwforms_action_settings_forbidden',
			__( 'You are not allowed to save one or more action settings.', 'presswow-forms' ),
			array( 'status' => 403 )
		);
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

	/**
	 * Register all plugin meta.
	 *
	 * @return void
	 */
	public function register_meta(): void {
		$this->register_form_meta();
		$this->register_submission_meta();
	}

	/**
	 * Register form settings meta.
	 *
	 * @return void
	 */
	private function register_form_meta(): void {
		register_post_meta(
			Form_Post_Type::POST_TYPE,
			Meta_Keys::REDIRECT_URL,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => 'esc_url_raw',
				'auth_callback'     => array( $this, 'can_edit_post_meta' ),
				'show_in_rest'      => true,
			)
		);

		// _pwforms_recipient_email: now allows a comma-separated list.
		register_post_meta(
			Form_Post_Type::POST_TYPE,
			Meta_Keys::RECIPIENT_EMAIL,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => array( $this, 'sanitize_recipient_emails' ),
				'auth_callback'     => array( $this, 'can_edit_post_meta' ),
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			Form_Post_Type::POST_TYPE,
			Meta_Keys::EMAIL_SUBJECT,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => array( $this, 'can_edit_post_meta' ),
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			Form_Post_Type::POST_TYPE,
			Meta_Keys::LABEL_POSITION,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => 'left',
				'sanitize_callback' => array( $this, 'sanitize_label_position' ),
				'auth_callback'     => array( $this, 'can_edit_post_meta' ),
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			Form_Post_Type::POST_TYPE,
			Meta_Keys::FROM_NAME,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => array( $this, 'can_edit_post_meta' ),
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			Form_Post_Type::POST_TYPE,
			Meta_Keys::REPLY_TO_FIELD,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => array( $this, 'sanitize_field_key_reference' ),
				'auth_callback'     => array( $this, 'can_edit_post_meta' ),
				'show_in_rest'      => true,
			)
		);

		// _pwforms_actions: ordered submission-action list. When present +
		// non-empty it overrides the legacy recipient/subject/from/reply-to meta
		// (resolved by Action_Resolver). Sanitized by the single action gate.
		//
		// The item schema exposes only the Forms-owned envelope. Provider-owned
		// values live below settings, where arbitrary property names may round-trip
		// through WordPress REST before the authoritative sanitize_actions() gate.
		register_post_meta(
			Form_Post_Type::POST_TYPE,
			Meta_Keys::ACTIONS,
			array(
				'type'              => 'array',
				'single'            => true,
				'default'           => array(),
				'sanitize_callback' => array( $this, 'sanitize_actions' ),
				'auth_callback'     => array( $this, 'can_edit_post_meta' ),
				'show_in_rest'      => array(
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
				),
			)
		);
	}

	/**
	 * Register submission meta.
	 *
	 * @return void
	 */
	private function register_submission_meta(): void {
		$array_schema = array(
			'schema' => array(
				'type'                 => 'object',
				'additionalProperties' => true,
			),
		);

		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::SUBMISSION_FORM_ID,
			array(
				'type'              => 'integer',
				'single'            => true,
				'default'           => 0,
				'description'       => __( 'Validated published form ID.', 'presswow-forms' ),
				'sanitize_callback' => 'absint',
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::SUBMISSION_SOURCE_ID,
			array(
				'type'              => 'integer',
				'single'            => true,
				'default'           => 0,
				'description'       => __( 'Server-validated public host post ID.', 'presswow-forms' ),
				'sanitize_callback' => 'absint',
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::SUBMISSION_EMBED_KEY,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'description'       => __( 'Server-validated embed identity within the public host post.', 'presswow-forms' ),
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::SUBMISSION_PAGE_URL,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'description'       => __( 'Canonical server-derived permalink for the validated public host post.', 'presswow-forms' ),
				'sanitize_callback' => 'esc_url_raw',
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::SUBMISSION_SOURCE_URL,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'description'       => __( 'Legacy browser-reported URL. This value is untrusted context.', 'presswow-forms' ),
				'sanitize_callback' => 'esc_url_raw',
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::SUBMISSION_PAGE_TITLE,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'description'       => __( 'Server-derived title for the validated public host post.', 'presswow-forms' ),
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::SUBMISSION_PAYLOAD,
			array(
				'type'              => 'object',
				'single'            => true,
				'default'           => array(),
				'sanitize_callback' => array( $this, 'sanitize_field_payload_meta' ),
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => $array_schema,
			)
		);

		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::SUBMISSION_LABELS,
			array(
				'type'              => 'object',
				'single'            => true,
				'default'           => array(),
				'sanitize_callback' => array( $this, 'sanitize_field_labels_meta' ),
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => $array_schema,
			)
		);

		// Final accumulated fields are server-owned action output. Keep them
		// separate from the immutable submitted payload and outside the public REST
		// meta surface. Values have already passed the action pipeline's typed
		// validation, so this boundary only enforces the registered object shape.
		foreach ( array( Meta_Keys::SUBMISSION_FINAL_PAYLOAD, Meta_Keys::SUBMISSION_FINAL_LABELS ) as $meta_key ) {
			register_post_meta(
				Submission_Post_Type::POST_TYPE,
				$meta_key,
				array(
					'type'              => 'object',
					'single'            => true,
					'default'           => array(),
					'sanitize_callback' => static fn( mixed $value ): array => is_array( $value ) ? $value : array(),
					'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
					'show_in_rest'      => false,
				)
			);
		}

		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::SUBMISSION_EMAIL_SENT,
			array(
				'type'              => 'boolean',
				'single'            => true,
				'default'           => false,
				'sanitize_callback' => static fn( mixed $value ): bool => (bool) $value,
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::SUBMISSION_EMAIL_ERROR,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::SUBMISSION_SUBMITTED_AT,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::SUBMISSION_LOCALE,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => 'sanitize_locale_name',
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => false,
			)
		);

		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::SUBMISSION_CLIENT_ID,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'description'       => __( 'Private salted client identity used for short-lived abuse control.', 'presswow-forms' ),
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => false,
			)
		);

		// _pwforms_action_results: ordered audit log of the actions that ran.
		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::SUBMISSION_ACTION_RESULTS,
			array(
				'type'              => 'array',
				'single'            => true,
				'default'           => array(),
				'sanitize_callback' => static fn( mixed $value ): array => is_array( $value ) ? $value : array(),
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array(
							'type'                 => 'object',
							'additionalProperties' => true,
						),
					),
				),
			)
		);

		// _pwforms_effective_settings: the tamper-safe effective settings (actions
		// + redirect + label position) FROZEN onto a multi-page draft at create
		// time from trusted post content (WX-3 §7.6). Deliberately NOT REST-visible
		// (show_in_rest omitted), mirroring the draft TOKEN — it is server-only
		// state a public client must not read or write. The token-guarded complete
		// reads it back so a replayed completion cannot swap in different settings.
		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::EFFECTIVE_SETTINGS,
			array(
				'type'              => 'array',
				'single'            => true,
				'default'           => array(),
				'sanitize_callback' => array( $this, 'sanitize_effective_settings_meta' ),
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
			)
		);

		// Immutable response-generation authority. The snapshot is written only by
		// draft creation, verified by version/size/digest on every read, and never
		// exposed through REST or writable through ordinary post-meta APIs.
		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::RESPONSE_SCHEMA_SNAPSHOT,
			array(
				'type'              => 'object',
				'single'            => true,
				'default'           => array(),
				'sanitize_callback' => static fn( mixed $value ): array => is_array( $value ) ? $value : array(),
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => false,
			)
		);

		// Attempt replay belongs to the submission post. These values are protected,
		// server-owned, bounded, and deliberately absent from REST responses.
		foreach ( array( Meta_Keys::SUBMISSION_ATTEMPT_ID, Meta_Keys::SUBMISSION_PAYLOAD_HASH, Meta_Keys::SUBMISSION_LIFECYCLE_STATE ) as $meta_key ) {
			register_post_meta(
				Submission_Post_Type::POST_TYPE,
				$meta_key,
				array(
					'type'              => 'string',
					'single'            => true,
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
					'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
					'show_in_rest'      => false,
				)
			);
		}

		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::SUBMISSION_PUBLIC_RESPONSE,
			array(
				'type'              => 'object',
				'single'            => true,
				'default'           => array(),
				'sanitize_callback' => static fn( mixed $value ): array => is_array( $value ) ? $value : array(),
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => false,
			)
		);

		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::TOUCHED_FIELDS,
			array(
				'type'              => 'object',
				'single'            => true,
				'default'           => array(),
				'sanitize_callback' => array( $this, 'sanitize_touched_fields_meta' ),
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => false,
			)
		);

		// Draft/response (multi-page) lifecycle meta. The token is deliberately
		// NOT REST-visible (show_in_rest omitted): it is a secret validated only
		// server-side via hash_equals. The resume-point meta are exposed so admin
		// tooling and tests can read draft progress.
		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::STARTED_AT,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => true,
			)
		);

		register_post_meta(
			Submission_Post_Type::POST_TYPE,
			Meta_Keys::CURRENT_PAGE,
			array(
				'type'              => 'integer',
				'single'            => true,
				'default'           => 0,
				'sanitize_callback' => 'absint',
				'auth_callback'     => array( $this, 'can_inspect_submission_meta' ),
				'show_in_rest'      => true,
			)
		);
	}

	/**
	 * Sanitize object meta recursively.
	 *
	 * @param mixed $value Raw value.
	 * @return array<string, mixed>
	 */
	public function sanitize_object_meta( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		return $this->sanitize_array( $value );
	}

	/**
	 * Preserve provider-owned case-sensitive keys in frozen effective actions.
	 *
	 * @param mixed $value Trusted effective settings resolved from form/embed state.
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

	/**
	 * Sanitize a field-keyed submitted payload without changing encoded keys.
	 *
	 * @param mixed $value Raw payload map.
	 * @return array<string, mixed>
	 */
	public function sanitize_field_payload_meta( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$clean = array();
		foreach ( $value as $key => $item ) {
			$clean_key = $this->sanitize_field_meta_key( $key );
			if ( '' === $clean_key ) {
				continue;
			}
			$clean[ $clean_key ] = $this->sanitize_payload_value( $item );
		}

		return $clean;
	}

	/**
	 * Sanitize field labels while preserving their percent-encoded field keys.
	 *
	 * @param mixed $value Raw label map.
	 * @return array<string, string>
	 */
	public function sanitize_field_labels_meta( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$clean = array();
		foreach ( $value as $key => $label ) {
			$clean_key = $this->sanitize_field_meta_key( $key );
			if ( '' === $clean_key || is_array( $label ) || is_object( $label ) ) {
				continue;
			}
			$clean[ $clean_key ] = sanitize_text_field( (string) $label );
		}

		return $clean;
	}

	/**
	 * Sanitize the private calculated-field touched map.
	 *
	 * @param mixed $value Raw touched map.
	 * @return array<string, bool>
	 */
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

	/**
	 * Authorize post meta writes.
	 *
	 * @param mixed $allowed   Whether access is allowed.
	 * @param mixed $meta_key  Meta key.
	 * @param mixed $object_id Object ID.
	 * @return bool
	 */
	public function can_edit_post_meta( mixed $allowed, mixed $meta_key, mixed $object_id ): bool {
		unset( $allowed, $meta_key );

		return is_numeric( $object_id ) && current_user_can( 'edit_post', (int) $object_id );
	}

	/**
	 * Deny standard human writes to server-owned submission meta.
	 *
	 * The immutable submission controller owns the separate administrator read
	 * projection. WordPress otherwise conflates meta reads and writes behind this
	 * callback, so granting it would reopen non-REST mutation surfaces.
	 *
	 * @param mixed $allowed   Whether access is allowed.
	 * @param mixed $meta_key  Meta key.
	 * @param mixed $object_id Object ID.
	 * @return bool
	 */
	public function can_inspect_submission_meta( mixed $allowed, mixed $meta_key, mixed $object_id ): bool {
		unset( $allowed, $meta_key, $object_id );

		return false;
	}

	/**
	 * Sanitize a label-position setting.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public function sanitize_label_position( mixed $value ): string {
		$value = sanitize_key( (string) $value );

		return in_array( $value, array( 'left', 'top', 'inside' ), true ) ? $value : 'left';
	}

	/**
	 * Sanitize a field-key reference while preserving encoded UTF-8 slugs.
	 *
	 * @param mixed $value Raw field-key reference.
	 * @return string
	 */
	public function sanitize_field_key_reference( mixed $value ): string {
		return Field_Key::sanitize_reference( (string) $value );
	}

	/**
	 * Sanitize the ordered submission-action list (the single save-time gate).
	 *
	 * Delegates to {@see Action_Resolver::sanitize_for_persistence()} so active
	 * provider settings use their handler sanitizer while unavailable providers
	 * retain structurally bounded settings. Runtime resolution remains structural;
	 * the runner applies the provider gate after its deadline check.
	 *
	 * @param mixed $value Raw actions value.
	 * @return array<int, array<string, mixed>>
	 */
	public function sanitize_actions( mixed $value ): array {
		return $this->action_resolver->sanitize_for_persistence( $value );
	}

	/**
	 * Sanitize a comma-separated recipient list, dropping invalid addresses.
	 *
	 * @param mixed $value Raw value.
	 * @return string Comma-joined valid emails.
	 */
	public function sanitize_recipient_emails( mixed $value ): string {
		$parts = explode( ',', (string) $value );
		$clean = array();

		foreach ( $parts as $part ) {
			$email = sanitize_email( trim( $part ) );
			if ( '' !== $email && is_email( $email ) ) {
				$clean[ strtolower( $email ) ] = $email;
			}
		}

		return implode( ', ', array_values( $clean ) );
	}

	/**
	 * Canonicalize one top-level field-map key.
	 *
	 * Malformed percent sequences are rejected instead of being collapsed into a
	 * different ordinary key. Valid encoded slugs and legacy keys use the shared
	 * Field_Key reference contract.
	 *
	 * @param int|string $key Raw map key.
	 * @return string Canonical key, or an empty string when invalid.
	 */
	private function sanitize_field_meta_key( int|string $key ): string {
		$raw       = (string) $key;
		$canonical = Field_Key::sanitize_reference( $raw );
		if ( '' === $canonical ) {
			return '';
		}
		if ( str_contains( $raw, '%' ) && ! str_contains( $canonical, '%' ) ) {
			return '';
		}

		return $canonical;
	}

	/**
	 * Sanitize a submitted payload value using the existing inert-data rules.
	 *
	 * @param mixed $value Raw field value.
	 * @return mixed Sanitized scalar or nested list/map.
	 */
	private function sanitize_payload_value( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			return $this->sanitize_array( $value );
		}
		if ( is_bool( $value ) ) {
			return $value;
		}

		return sanitize_textarea_field( (string) $value );
	}

	/**
	 * Recursively sanitize arrays.
	 *
	 * @param array<mixed> $value Raw array.
	 * @return array<string, mixed>
	 */
	private function sanitize_array( array $value ): array {
		$clean = array();

		foreach ( $value as $key => $item ) {
			$clean_key = sanitize_key( (string) $key );
			if ( '' === $clean_key ) {
				continue;
			}

			if ( is_array( $item ) ) {
				$clean[ $clean_key ] = $this->sanitize_array( $item );
				continue;
			}

			if ( is_bool( $item ) ) {
				$clean[ $clean_key ] = $item;
				continue;
			}

			$clean[ $clean_key ] = sanitize_textarea_field( (string) $item );
		}

		return $clean;
	}
}
