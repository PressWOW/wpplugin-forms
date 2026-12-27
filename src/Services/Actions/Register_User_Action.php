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
 * WordPress 7 trims inside wp_hash_password() but verifies login passwords
 * unchanged. Edge-whitespace passwords are therefore rejected before creation;
 * the transient value itself is never normalized or copied into persisted data.
 */
final class Register_User_Action extends Action_Type implements Sensitive_Action_Type {

	public const TYPE = 'register_user';

	private Role_Authorization $role_authorization;

	public function __construct( ?Role_Authorization $role_authorization = null ) {
		$this->role_authorization = $role_authorization ?? new Role_Authorization();
	}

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
		return array(
			'label'       => __( 'Register User', 'presswow-forms' ),
			'description' => __( 'Creates a WordPress user from mapped form fields.', 'presswow-forms' ),
			'icon'        => 'admin-users',
			'defaults'    => array(
				'emailField'       => '',
				'usernameField'    => '',
				'passwordField'    => '',
				'firstNameField'   => '',
				'lastNameField'    => '',
				'displayNameField' => '',
				'websiteField'     => '',
				'role'             => get_option( 'default_role', 'subscriber' ),
				'notifyUser'       => true,
				'notifyAdmin'      => false,
				'userIdOutput'     => __( 'User ID', 'presswow-forms' ),
			),
			'controls'    => array(
				$this->field_control( 'emailField', __( 'Email field', 'presswow-forms' ), array( 'email' ), true ),
				$this->field_control( 'usernameField', __( 'Username field', 'presswow-forms' ), array( 'text', 'email' ) ),
				$this->field_control( 'passwordField', __( 'Password field', 'presswow-forms' ), array( 'password' ), true ),
				$this->field_control( 'firstNameField', __( 'First name field', 'presswow-forms' ), array( 'text', 'email', 'tel', 'url' ) ),
				$this->field_control( 'lastNameField', __( 'Last name field', 'presswow-forms' ), array( 'text', 'email', 'tel', 'url' ) ),
				$this->field_control( 'displayNameField', __( 'Display name field', 'presswow-forms' ), array( 'text', 'email', 'tel', 'url' ) ),
				$this->field_control( 'websiteField', __( 'Website field', 'presswow-forms' ), array( 'url', 'text' ) ),
				array(
					'key'     => 'role',
					'type'    => 'select',
					'label'   => __( 'Role', 'presswow-forms' ),
					'options' => $this->role_authorization->choices(),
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
		return array(
			'type'             => self::TYPE,
			'emailField'       => Field_Key::sanitize_reference( (string) ( $config['emailField'] ?? '' ) ),
			'usernameField'    => Field_Key::sanitize_reference( (string) ( $config['usernameField'] ?? '' ) ),
			'passwordField'    => Field_Key::sanitize_reference( (string) ( $config['passwordField'] ?? '' ) ),
			'firstNameField'   => Field_Key::sanitize_reference( (string) ( $config['firstNameField'] ?? '' ) ),
			'lastNameField'    => Field_Key::sanitize_reference( (string) ( $config['lastNameField'] ?? '' ) ),
			'displayNameField' => Field_Key::sanitize_reference( (string) ( $config['displayNameField'] ?? '' ) ),
			'websiteField'     => Field_Key::sanitize_reference( (string) ( $config['websiteField'] ?? '' ) ),
			'role'             => sanitize_key( (string) ( $config['role'] ?? '' ) ),
			'notifyUser'       => $this->sanitize_boolean( $config['notifyUser'] ?? true ),
			'notifyAdmin'      => $this->sanitize_boolean( $config['notifyAdmin'] ?? false ),
			'userIdOutput'     => sanitize_text_field( (string) ( $config['userIdOutput'] ?? __( 'User ID', 'presswow-forms' ) ) ),
		);
	}

	/** {@inheritDoc} */
	public function authorize_persistence( array $config, ?array $previous_config ): bool {
		$role = sanitize_key( (string) ( $config['role'] ?? '' ) );

		return $this->role_authorization->is_authorized( $role )
			|| ( null !== $previous_config && sanitize_key( (string) ( $previous_config['role'] ?? '' ) ) === $role );
	}

	/** {@inheritDoc} */
	public function sensitive_field_references( array $config ): array {
		$field = Field_Key::sanitize_reference( (string) ( $config['passwordField'] ?? '' ) );

		return '' === $field ? array() : array( $field );
	}

	/** {@inheritDoc} */
	public function run( array $config, Action_Context $context ): Action_Result {
		unset( $context );
		$password_field = Field_Key::sanitize_reference( (string) ( $config['passwordField'] ?? '' ) );

		return Action_Result::fail(
			'register_user_password_required',
			__( 'A password is required to create the account.', 'presswow-forms' ),
			'' === $password_field ? array() : array( 'field' => $password_field )
		);
	}

	/** {@inheritDoc} */
	public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $scoped_context ): Action_Result {
		if ( is_multisite() ) {
			return $this->failure( 'register_user_unavailable', __( 'User registration is not available on this site.', 'presswow-forms' ) );
		}

		$email_field    = (string) ( $config['emailField'] ?? '' );
		$username_field = (string) ( $config['usernameField'] ?? '' );
		$password_field = (string) ( $config['passwordField'] ?? '' );
		$email          = trim( $this->mapped_string( $safe_context, $email_field ) );
		$username       = '' === $username_field ? $email : trim( $this->mapped_string( $safe_context, $username_field ) );
		$password       = $scoped_context->get( $password_field );
		$role           = (string) ( $config['role'] ?? '' );

		if ( '' === $email || ! is_email( $email ) ) {
			return $this->failure( 'register_user_invalid_email', __( 'Enter a valid email address.', 'presswow-forms' ), $email_field );
		}
		if ( email_exists( $email ) ) {
			return $this->failure( 'register_user_email_exists', __( 'A user with this email address already exists.', 'presswow-forms' ), $email_field );
		}
		if ( '' === $username || ! validate_username( $username ) ) {
			return $this->failure( 'register_user_invalid_username', __( 'Enter a valid WordPress username.', 'presswow-forms' ), '' === $username_field ? $email_field : $username_field );
		}
		if ( username_exists( $username ) ) {
			return $this->failure( 'register_user_username_exists', __( 'This WordPress username is already in use.', 'presswow-forms' ), '' === $username_field ? $email_field : $username_field );
		}
		if ( ! is_string( $password ) || '' === $password ) {
			return $this->failure( 'register_user_password_required', __( 'A password is required to create the account.', 'presswow-forms' ), $password_field );
		}
		if ( trim( $password ) !== $password ) {
			return $this->failure( 'register_user_password_edge_whitespace', __( 'The password cannot begin or end with whitespace.', 'presswow-forms' ), $password_field );
		}
		if ( '' === $role || null === get_role( $role ) ) {
			return $this->failure( 'register_user_role_unavailable', __( 'The selected WordPress role is no longer available.', 'presswow-forms' ) );
		}

		$userdata = array(
			'user_login' => $username,
			'user_email' => $email,
			'user_pass'  => $password,
			'role'       => $role,
		);
		$this->copy_optional_profile_value( $userdata, 'first_name', $safe_context, (string) ( $config['firstNameField'] ?? '' ) );
		$this->copy_optional_profile_value( $userdata, 'last_name', $safe_context, (string) ( $config['lastNameField'] ?? '' ) );
		$this->copy_optional_profile_value( $userdata, 'display_name', $safe_context, (string) ( $config['displayNameField'] ?? '' ) );
		$this->copy_optional_profile_value( $userdata, 'user_url', $safe_context, (string) ( $config['websiteField'] ?? '' ), true );

		// WordPress wp_insert_user() calls wp_unslash() on profile fields, whereas
		// user_pass is passed straight to wp_hash_password() without unslashing
		// (matching core wp_create_user()). Keep user_pass unslashed so backslashes
		// and quotes in passwords survive verification.
		$slashed_userdata              = wp_slash( $userdata );
		$slashed_userdata['user_pass'] = $password;
		$user_id                       = wp_insert_user( $slashed_userdata );
		if ( is_wp_error( $user_id ) ) {
			return $this->wordpress_failure( $user_id, $email_field, $username_field, $password_field );
		}

		$notify_user  = true === ( $config['notifyUser'] ?? true );
		$notify_admin = true === ( $config['notifyAdmin'] ?? false );
		$notify       = $notify_user && $notify_admin ? 'both' : ( $notify_user ? 'user' : ( $notify_admin ? 'admin' : '' ) );
		if ( '' !== $notify ) {
			try {
				wp_new_user_notification( $user_id, null, $notify );
			} catch ( \Throwable $notification_error ) {
				// Account creation remains successful when notification transport fails.
				unset( $notification_error );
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

		return new \WP_Error(
			'pwforms_validation_failed',
			'' !== $field ? __( 'Please correct the highlighted fields.', 'presswow-forms' ) : $message,
			$data
		);
	}

	/**
	 * @param array<int, string> $input_types Supported form input types.
	 * @return array<string, mixed>
	 */
	private function field_control( string $key, string $label, array $input_types, bool $required = false ): array {
		$control             = array(
			'key'        => $key,
			'type'       => 'field',
			'label'      => $label,
			'inputTypes' => $input_types,
		);
		$control['required'] = $required;

		return $control;
	}

	private function sanitize_boolean( mixed $value ): bool {
		if ( is_bool( $value ) || is_int( $value ) || is_string( $value ) ) {
			return rest_sanitize_boolean( $value );
		}

		return (bool) $value;
	}

	private function mapped_string( Action_Context $context, string $field ): string {
		$value = $context->payload[ $field ] ?? '';

		return is_scalar( $value ) ? (string) $value : '';
	}

	/** @param array<string, mixed> $userdata */
	private function copy_optional_profile_value( array &$userdata, string $key, Action_Context $context, string $field, bool $url = false ): void {
		if ( '' === $field ) {
			return;
		}

		$value = trim( $this->mapped_string( $context, $field ) );
		if ( '' !== $value ) {
			$userdata[ $key ] = $url ? esc_url_raw( $value ) : sanitize_text_field( $value );
		}
	}

	private function failure( string $code, string $message, string $field = '' ): Action_Result {
		return Action_Result::fail( $code, $message, '' === $field ? array() : array( 'field' => $field ) );
	}

	private function wordpress_failure( \WP_Error $error, string $email_field, string $username_field, string $password_field ): Action_Result {
		$code  = sanitize_key( $error->get_error_code() );
		$field = match ( $code ) {
			'existing_user_email', 'invalid_email' => $email_field,
			'existing_user_login', 'invalid_username', 'empty_user_login', 'user_login_too_long' => '' === $username_field ? $email_field : $username_field,
			'empty_user_pass' => $password_field,
			default => '',
		};

		return $this->failure(
			'register_user_' . ( '' !== $code ? $code : 'insert_failed' ),
			'' !== $error->get_error_message() ? sanitize_text_field( $error->get_error_message() ) : __( 'The account could not be created.', 'presswow-forms' ),
			$field
		);
	}
}
