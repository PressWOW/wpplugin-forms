<?php
/**
 * WordPress user registration submission action.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

use PressWOW\Forms\Services\Field_Key;

/**
 * Creates one active single-site WordPress account from mapped form fields.
 *
 * Edge-whitespace passwords are rejected before creation; transient values are
 * never normalized or copied into persisted data.
 */
final class Register_User_Action extends Action_Type implements Sensitive_Action_Type {

	public const TYPE = 'register_user';

	private const FIELD_KEYS = array( 'emailField', 'usernameField', 'passwordField', 'firstNameField', 'lastNameField', 'displayNameField', 'websiteField' );

	private const OPTIONAL_PROFILE_MAP = array(
		'first_name'   => 'firstNameField',
		'last_name'    => 'lastNameField',
		'display_name' => 'displayNameField',
		'user_url'     => 'websiteField',
	);

	public function __construct() {}

	/** {@inheritDoc} */
	public function type(): string {
		return self::TYPE;
	}

	/** {@inheritDoc} */
	public function is_singleton(): bool {
		return true;
	}

	/** {@inheritDoc} */
	public function is_blocking(): bool {
		return true;
	}

	/** {@inheritDoc} */
	public function definition(): array {
		$profile_types = array( 'text', 'email', 'tel', 'url' );
		$defaults      = array_fill_keys( self::FIELD_KEYS, '' ) + array(
			'role'         => get_option( 'default_role', 'subscriber' ),
			'notifyUser'   => true,
			'notifyAdmin'  => false,
			'userIdOutput' => __( 'User ID', 'presswow-forms' ),
		);

		return array(
			'label'       => __( 'Register User', 'presswow-forms' ),
			'description' => __( 'Creates a WordPress user from mapped form fields.', 'presswow-forms' ),
			'icon'        => 'admin-users',
			'defaults'    => $defaults,
			'controls'    => array(
				self::field_control( 'emailField', __( 'Email field', 'presswow-forms' ), array( 'email' ), true ),
				self::field_control( 'usernameField', __( 'Username field', 'presswow-forms' ), array( 'text', 'email' ) ),
				self::field_control( 'passwordField', __( 'Password field', 'presswow-forms' ), array( 'password' ), true ),
				self::field_control( 'firstNameField', __( 'First name field', 'presswow-forms' ), $profile_types ),
				self::field_control( 'lastNameField', __( 'Last name field', 'presswow-forms' ), $profile_types ),
				self::field_control( 'displayNameField', __( 'Display name field', 'presswow-forms' ), $profile_types ),
				self::field_control( 'websiteField', __( 'Website field', 'presswow-forms' ), array( 'url', 'text' ) ),
				array(
					'key'     => 'role',
					'type'    => 'select',
					'label'   => __( 'Role', 'presswow-forms' ),
					'options' => $this->role_choices(),
				),
				array(
					'key'   => 'notifyUser',
					'type'  => 'toggle',
					'label' => __( 'Notify user', 'presswow-forms' ),
				),
				array(
					'key'   => 'notifyAdmin',
					'type'  => 'toggle',
					'label' => __( 'Notify administrator', 'presswow-forms' ),
				),
				array(
					'key'   => 'userIdOutput',
					'type'  => 'output_name',
					'label' => __( 'User ID output', 'presswow-forms' ),
				),
			),
			'outputs'     => array(
				'userId' => array(
					'nameSetting' => 'userIdOutput',
					'type'        => 'number',
					'min'         => 1,
				),
			),
		);
	}

	/** {@inheritDoc} */
	public function sanitize( array $config ): array {
		$clean = array( 'type' => self::TYPE );
		foreach ( self::FIELD_KEYS as $key ) {
			$clean[ $key ] = Field_Key::sanitize_reference( (string) ( $config[ $key ] ?? '' ) );
		}
		$clean['role']         = sanitize_key( (string) ( $config['role'] ?? '' ) );
		$clean['notifyUser']   = self::sanitize_boolean( $config['notifyUser'] ?? true );
		$clean['notifyAdmin']  = self::sanitize_boolean( $config['notifyAdmin'] ?? false );
		$clean['userIdOutput'] = sanitize_text_field( (string) ( $config['userIdOutput'] ?? __( 'User ID', 'presswow-forms' ) ) );
		return $clean;
	}

	/** {@inheritDoc} */
	public function authorize_persistence( array $config, ?array $previous_config ): bool {
		$role = sanitize_key( (string) ( $config['role'] ?? '' ) );
		return $this->is_role_authorized( $role )
			|| ( null !== $previous_config && sanitize_key( (string) ( $previous_config['role'] ?? '' ) ) === $role );
	}

	/**
	 * Return every current single-site role with its editor disabled state.
	 *
	 * @return array<int, array{value: string, label: string, disabled: bool}>
	 */
	public function role_choices(): array {
		if ( is_multisite() ) {
			return array();
		}
		$user_caps = wp_get_current_user()->allcaps;
		$choices   = array();
		foreach ( wp_roles()->roles as $slug => $role ) {
			$caps      = is_array( $role['capabilities'] ?? null ) ? $role['capabilities'] : array();
			$choices[] = array(
				'value'    => (string) $slug,
				'label'    => translate_user_role( (string) ( $role['name'] ?? $slug ) ),
				'disabled' => ! self::has_role_capabilities( $caps, $user_caps ),
			);
		}
		return $choices;
	}

	/** Whether every true capability granted by a role belongs to the current editor. */
	public function is_role_authorized( string $role_slug ): bool {
		if ( is_multisite() ) {
			return false;
		}
		$role = get_role( $role_slug );
		return null !== $role && self::has_role_capabilities( $role->capabilities, wp_get_current_user()->allcaps );
	}

	/** {@inheritDoc} */
	public function sensitive_field_references( array $config ): array {
		$field = Field_Key::sanitize_reference( (string) ( $config['passwordField'] ?? '' ) );
		return '' === $field ? array() : array( $field );
	}

	/** {@inheritDoc} */
	public function run( array $config, Action_Context $context ): Action_Result {
		unset( $context );
		return self::failure(
			'register_user_password_required',
			__( 'A password is required to create the account.', 'presswow-forms' ),
			Field_Key::sanitize_reference( (string) ( $config['passwordField'] ?? '' ) )
		);
	}

	/** {@inheritDoc} */
	public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $scoped_context ): Action_Result {
		if ( is_multisite() ) {
			return self::failure( 'register_user_unavailable', __( 'User registration is not available on this site.', 'presswow-forms' ) );
		}

		$email_field    = (string) ( $config['emailField'] ?? '' );
		$username_field = (string) ( $config['usernameField'] ?? '' );
		$password_field = (string) ( $config['passwordField'] ?? '' );
		$email          = trim( self::mapped_string( $safe_context, $email_field ) );
		$username       = '' === $username_field ? $email : trim( self::mapped_string( $safe_context, $username_field ) );
		$username_error = '' === $username_field ? $email_field : $username_field;
		$password       = $scoped_context->get( $password_field );
		$role           = (string) ( $config['role'] ?? '' );

		$error = match ( true ) {
			'' === $email || ! is_email( $email )             => self::failure( 'register_user_invalid_email', __( 'Enter a valid email address.', 'presswow-forms' ), $email_field ),
			false !== email_exists( $email )                  => self::failure( 'register_user_email_exists', __( 'A user with this email address already exists.', 'presswow-forms' ), $email_field ),
			'' === $username || ! validate_username( $username ) => self::failure( 'register_user_invalid_username', __( 'Enter a valid WordPress username.', 'presswow-forms' ), $username_error ),
			false !== username_exists( $username )            => self::failure( 'register_user_username_exists', __( 'This WordPress username is already in use.', 'presswow-forms' ), $username_error ),
			! is_string( $password ) || '' === $password      => self::failure( 'register_user_password_required', __( 'A password is required to create the account.', 'presswow-forms' ), $password_field ),
			trim( $password ) !== $password                   => self::failure( 'register_user_password_edge_whitespace', __( 'The password cannot begin or end with whitespace.', 'presswow-forms' ), $password_field ),
			'' === $role || null === get_role( $role )        => self::failure( 'register_user_role_unavailable', __( 'The selected WordPress role is no longer available.', 'presswow-forms' ) ),
			default                                           => null,
		};
		if ( null !== $error ) {
			return $error;
		}

		// wp_insert_user() calls wp_unslash() on profile fields, while user_pass goes
		// straight to wp_hash_password() without unslashing; keep user_pass unslashed.
		$userdata = array(
			'user_login' => wp_slash( $username ),
			'user_email' => wp_slash( $email ),
			'user_pass'  => $password,
			'role'       => wp_slash( $role ),
		);
		foreach ( self::OPTIONAL_PROFILE_MAP as $user_key => $config_key ) {
			$field = (string) ( $config[ $config_key ] ?? '' );
			$value = '' !== $field ? trim( self::mapped_string( $safe_context, $field ) ) : '';
			if ( '' !== $value ) {
				$userdata[ $user_key ] = wp_slash( 'user_url' === $user_key ? esc_url_raw( $value ) : sanitize_text_field( $value ) );
			}
		}

		$user_id = wp_insert_user( $userdata );
		if ( is_wp_error( $user_id ) ) {
			$code  = sanitize_key( $user_id->get_error_code() );
			$field = match ( $code ) {
				'existing_user_email', 'invalid_email' => $email_field,
				'existing_user_login', 'invalid_username', 'empty_user_login', 'user_login_too_long' => $username_error,
				'empty_user_pass' => $password_field,
				default => '',
			};
			return self::failure(
				'register_user_' . ( '' !== $code ? $code : 'insert_failed' ),
				'' !== $user_id->get_error_message() ? sanitize_text_field( $user_id->get_error_message() ) : __( 'The account could not be created.', 'presswow-forms' ),
				$field
			);
		}

		$notify_user  = true === ( $config['notifyUser'] ?? true );
		$notify_admin = true === ( $config['notifyAdmin'] ?? false );
		$notify       = $notify_user && $notify_admin ? 'both' : ( $notify_user ? 'user' : ( $notify_admin ? 'admin' : '' ) );
		if ( '' !== $notify ) {
			try {
				wp_new_user_notification( $user_id, null, $notify );
			} catch ( \Throwable $ignored ) {
				unset( $ignored );
			}
		}

		return Action_Result::ok(
			array(
				'userId'      => $user_id,
				'username'    => $username,
				'role'        => $role,
				'notifyUser'  => $notify_user,
				'notifyAdmin' => $notify_admin,
			),
			array( 'userId' => $user_id )
		);
	}

	/** {@inheritDoc} */
	public function blocking_error( Action_Result $result ): \WP_Error {
		$message = '' !== trim( $result->message )
			? sanitize_text_field( $result->message )
			: __( 'The account could not be created.', 'presswow-forms' );
		$field   = Field_Key::sanitize_reference( (string) ( $result->meta['field'] ?? '' ) );
		$data    = array( 'status' => 400 );
		if ( '' !== $field ) {
			$data['field_errors'] = array( $field => array( $message ) );
		}
		return new \WP_Error( 'pwforms_validation_failed', '' !== $field ? __( 'Please correct the highlighted fields.', 'presswow-forms' ) : $message, $data );
	}

	/**
	 * @param array<string, mixed> $role_caps Role capabilities.
	 * @param array<string, mixed> $user_caps Current user effective capabilities.
	 */
	private static function has_role_capabilities( array $role_caps, array $user_caps ): bool {
		foreach ( $role_caps as $capability => $granted ) {
			if ( $granted && empty( $user_caps[ $capability ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array<int, string> $input_types Supported form input types.
	 * @return array<string, mixed>
	 */
	private static function field_control( string $key, string $label, array $input_types, bool $required = false ): array {
		return array(
			'key'        => $key,
			'type'       => 'field',
			'label'      => $label,
			'inputTypes' => $input_types,
			'required'   => $required,
		);
	}

	private static function sanitize_boolean( mixed $value ): bool {
		return is_bool( $value ) || is_int( $value ) || is_string( $value ) ? rest_sanitize_boolean( $value ) : (bool) $value;
	}

	private static function mapped_string( Action_Context $context, string $field ): string {
		$value = $context->payload[ $field ] ?? '';
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function failure( string $code, string $message, string $field = '' ): Action_Result {
		return Action_Result::fail( $code, $message, '' === $field ? array() : array( 'field' => $field ) );
	}
}
