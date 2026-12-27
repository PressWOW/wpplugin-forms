<?php
/**
 * Form REST controller.
 *
 * @package PressWOW\Forms\REST
 */

declare( strict_types=1 );

namespace PressWOW\Forms\REST;

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Resolver;
use PressWOW\Forms\Services\Form_Query_Service;
use PressWOW\Forms\Services\Form_Schema_Parser;

/**
 * Provides form editor endpoints.
 */
final class Form_Controller {
	use REST_Controller_Trait;

	public const MAX_FIELD_DESCRIPTORS = 100;

	private const FIELD_BLOCKS = array(
		'pwforms/textfield',
		'pwforms/textarea',
		'pwforms/single-checkbox',
		'pwforms/multiple-checkboxes',
		'pwforms/radio-buttons',
		'pwforms/dropdown',
	);

	private const INPUT_TYPES = array( '', 'text', 'email', 'tel', 'url', 'number', 'password', 'date', 'time', 'decimal', 'currency' );

	/**
	 * Constructor.
	 *
	 * @param Form_Query_Service   $form_query      Form query service.
	 * @param Action_Resolver|null $action_resolver Effective-actions resolver, used to
	 *                                              expose a form's resolved actions so the
	 *                                              embed "Override actions" toggle can seed a
	 *                                              copy (WX-3). Lazily built when omitted.
	 */
	public function __construct(
		private Form_Query_Service $form_query,
		private ?Action_Resolver $action_resolver = null,
		private ?Form_Schema_Parser $schema_parser = null
	) {
		$this->action_resolver = $this->action_resolver ?? new Action_Resolver();
		$this->schema_parser   = $this->schema_parser ?? new Form_Schema_Parser();
	}

	/**
	 * Register REST routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			'pwforms/v1',
			'/forms',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_forms' ),
				'permission_callback' => array( $this, 'can_read_forms' ),
				'args'                => array(
					'context_post_id'  => array(
						'type'              => 'integer',
						'minimum'           => 0,
						'sanitize_callback' => 'absint',
					),
					'selected_form_id' => array(
						'type'              => 'integer',
						'minimum'           => 0,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			'pwforms/v1',
			'/forms/field-descriptors',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'get_field_descriptors' ),
				'permission_callback' => array( $this, 'can_read_forms' ),
				'args'                => array(
					'fields' => array(
						'type'     => 'array',
						'required' => true,
						'maxItems' => self::MAX_FIELD_DESCRIPTORS,
						'items'    => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'required'             => array( 'name', 'label', 'inputType', 'fieldKey' ),
							'properties'           => array(
								'name'      => array(
									'type' => 'string',
									'enum' => self::FIELD_BLOCKS,
								),
								'label'     => array( 'type' => 'string' ),
								'inputType' => array(
									'type' => 'string',
									'enum' => self::INPUT_TYPES,
								),
								'fieldKey'  => array( 'type' => 'string' ),
							),
						),
					),
				),
			)
		);

		// Single-form read used by the embed "Override actions" toggle to seed a
		// copy of the form's CURRENT resolved actions. The `actions` payload is
		// author-only data (recipients / webhook URLs), so it is gated per-form by
		// the edit_post capability on the specific form.
		register_rest_route(
			'pwforms/v1',
			'/forms/(?P<id>[\d]+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_form' ),
				'permission_callback' => array( $this, 'can_edit_form' ),
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Authorize form list reads.
	 *
	 * @return bool
	 */
	public function can_read_forms(): bool {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Authorize a single-form read (author-only actions data).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return bool
	 */
	public function can_edit_form( \WP_REST_Request $request ): bool {
		return current_user_can( 'edit_post', absint( $request->get_param( 'id' ) ) );
	}

	/**
	 * Get published forms.
	 *
	 * @param \WP_REST_Request<array<string, mixed>>|null $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_forms( ?\WP_REST_Request $request = null ): \WP_REST_Response|\WP_Error {
		try {
			return new \WP_REST_Response(
				$this->form_query->get_published_forms(
					absint( $request?->get_param( 'context_post_id' ) ),
					absint( $request?->get_param( 'selected_form_id' ) )
				)
			);
		} catch ( \Throwable $throwable ) {
			return $this->handle_exception( $throwable );
		}
	}

	/**
	 * Assign authoritative keys to unsaved editor fields.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_field_descriptors( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$fields = $request->get_param( 'fields' );
			if ( ! is_array( $fields ) || count( $fields ) > self::MAX_FIELD_DESCRIPTORS ) {
				return $this->error( 'pwforms_invalid_field_descriptors', __( 'The field descriptor list is invalid.', 'presswow-forms' ), 400 );
			}

			$clean = array();
			foreach ( $fields as $field ) {
				if ( ! is_array( $field ) ) {
					return $this->error( 'pwforms_invalid_field_descriptor', __( 'A field descriptor is invalid.', 'presswow-forms' ), 400 );
				}

				$name       = (string) ( $field['name'] ?? '' );
				$input_type = (string) ( $field['inputType'] ?? '' );
				if ( ! in_array( $name, self::FIELD_BLOCKS, true ) || ! in_array( $input_type, self::INPUT_TYPES, true ) ) {
					return $this->error( 'pwforms_invalid_field_descriptor', __( 'A field descriptor is invalid.', 'presswow-forms' ), 400 );
				}

				$clean[] = array(
					'name'      => $name,
					'label'     => sanitize_text_field( (string) ( $field['label'] ?? '' ) ),
					'inputType' => $input_type,
					'fieldKey'  => sanitize_key( (string) ( $field['fieldKey'] ?? '' ) ),
				);
			}

			return new \WP_REST_Response( array( 'fields' => $this->schema_parser->describe_fields( $clean ) ) );
		} catch ( \Throwable $throwable ) {
			return $this->handle_exception( $throwable );
		}
	}

	/**
	 * Get one form's effective settings (embed override seed source).
	 *
	 * Returns the form's CURRENT effective values so the embed override modal can
	 * SEED each control with the form's real value when its "Override form default"
	 * toggle is turned on (never a blank default):
	 *
	 *   - `actions`        = Action_Resolver::resolve_form_actions(), so a legacy form
	 *                        returns its seeded single email action.
	 *   - `labelPosition`  = the form's `_pwforms_label_position` meta, normalized to
	 *                        the allowed set (default `left`) — mirrors the base value
	 *                        computed by Embed_Settings_Resolver.
	 *   - `redirectUrl`    = the form's `_pwforms_redirect_url` meta, escaped as a URL.
	 *
	 * The embed override UI copies these verbatim into the block attributes
	 * (`actions` / `labelPosition` / `redirectUrl`) when each toggle is turned on.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_form( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$form_id = absint( $request->get_param( 'id' ) );
			$form    = get_post( $form_id );

			if ( ! $form instanceof \WP_Post || Form_Post_Type::POST_TYPE !== $form->post_type ) {
				return $this->error( 'pwforms_invalid_form', __( 'The requested form is not available.', 'presswow-forms' ), 404 );
			}

			$title = get_the_title( $form );

			return new \WP_REST_Response(
				array(
					'id'            => $form_id,
					'title'         => '' !== $title ? $title : __( '(no title)', 'presswow-forms' ),
					'actions'       => $this->action_resolver->resolve_form_actions( $form_id ),
					'labelPosition' => $this->normalize_label_position(
						(string) get_post_meta( $form_id, Meta_Keys::LABEL_POSITION, true )
					),
					'redirectUrl'   => esc_url_raw(
						(string) get_post_meta( $form_id, Meta_Keys::REDIRECT_URL, true )
					),
					'fields'        => $this->schema_parser->describe_form( $form_id ),
				)
			);
		} catch ( \Throwable $throwable ) {
			return $this->handle_exception( $throwable );
		}
	}

	/**
	 * Normalize a label position to the allowed set, defaulting to `left`.
	 *
	 * Mirrors Embed_Settings_Resolver::normalize_label_position() so the seed value
	 * the override modal receives matches the value the server resolves at submit.
	 *
	 * @param string $position Raw stored position.
	 * @return string
	 */
	private function normalize_label_position( string $position ): string {
		return in_array( $position, array( 'left', 'top', 'inside' ), true ) ? $position : 'left';
	}
}
