<?php
/**
 * MailerLite subscriber upsert action.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

use PressWOW\Forms\Options\Settings_Repository;
use PressWOW\Forms\Services\Field_Key;
use PressWOW\Forms\Services\Formulas\Formula_Source_Validator;

/**
 * Adds or updates one MailerLite subscriber after an accepted submission.
 */
final class MailerLite_Action extends Action_Type {

	public const TYPE = 'mailerlite';

	private const ENDPOINT          = 'https://connect.mailerlite.com/api/subscribers';
	private const MAX_ERROR_LENGTH  = 500;
	private const MAX_RESPONSE_SIZE = 20_000;

	private Settings_Repository $settings;
	private Formula_Source_Validator $source_validator;

	public function __construct(
		?Settings_Repository $settings = null,
		?Formula_Source_Validator $source_validator = null
	) {
		$this->settings         = $settings ?? new Settings_Repository();
		$this->source_validator = $source_validator ?? new Formula_Source_Validator();
	}

	/** {@inheritDoc} */
	public function type(): string {
		return self::TYPE;
	}

	/** {@inheritDoc} */
	public function settings_definition(): array {
		return array(
			'label'       => __( 'MailerLite', 'presswow-forms' ),
			'description' => __( 'Configure the MailerLite connection and the groups and subscriber fields available to form editors.', 'presswow-forms' ),
			'controls'    => array(
				array(
					'key'   => 'apiKey',
					'type'  => 'secret',
					'label' => __( 'API key', 'presswow-forms' ),
					'help'  => __( 'Create an API key in MailerLite under Integrations > API.', 'presswow-forms' ),
				),
				array(
					'key'     => 'groups',
					'type'    => 'repeater',
					'label'   => __( 'Groups', 'presswow-forms' ),
					'help'    => __( 'Define the MailerLite groups that form editors may select.', 'presswow-forms' ),
					'columns' => array(
						array(
							'key'   => 'name',
							'label' => __( 'Name', 'presswow-forms' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'id',
							'label' => __( 'Group ID', 'presswow-forms' ),
							'type'  => 'text',
						),
					),
				),
				array(
					'key'     => 'fields',
					'type'    => 'repeater',
					'label'   => __( 'Subscriber fields', 'presswow-forms' ),
					'help'    => __( 'Define MailerLite subscriber fields that form editors may fill with literals, form values, or formulas.', 'presswow-forms' ),
					'columns' => array(
						array(
							'key'   => 'name',
							'label' => __( 'Name', 'presswow-forms' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'key',
							'label' => __( 'Field key', 'presswow-forms' ),
							'type'  => 'text',
						),
					),
				),
			),
		);
	}

	/** {@inheritDoc} */
	public function sanitize_settings( array $settings, array $existing ): array {
		$api_key = trim( (string) ( $settings['apiKey'] ?? '' ) );
		if ( '' === $api_key && empty( $settings['clear_apiKey'] ) ) {
			$api_key = (string) ( $existing['apiKey'] ?? '' );
		}

		return array(
			'apiKey' => sanitize_text_field( $api_key ),
			'groups' => $this->sanitize_rows( $settings['groups'] ?? array(), 'id' ),
			'fields' => $this->sanitize_rows( $settings['fields'] ?? array(), 'key', true ),
		);
	}

	/** {@inheritDoc} */
	public function settings_configured(): bool {
		return '' !== trim( (string) $this->settings->action_value( self::TYPE, 'apiKey', '' ) );
	}

	/** {@inheritDoc} */
	public function definition(): array {
		$controls = array(
			array(
				'key'        => 'emailField',
				'type'       => 'field',
				'label'      => __( 'Email field', 'presswow-forms' ),
				'help'       => __( 'Required. Select the form email field used for the subscriber.', 'presswow-forms' ),
				'inputTypes' => array( 'email' ),
				'required'   => true,
			),
			array(
				'key'     => 'groupId',
				'type'    => 'select',
				'label'   => __( 'Group', 'presswow-forms' ),
				'options' => $this->group_options(),
			),
		);
		$defaults = array(
			'emailField' => '',
			'groupId'    => '',
		);

		$fields = $this->configured_fields();
		if ( array() !== $fields ) {
			$defaults['fieldMappings'] = array_map(
				static fn( array $field ): array => array(
					'key'   => $field['key'],
					'value' => '',
				),
				$fields
			);
			$controls[]                = array(
				'key'               => 'fieldMappings',
				'type'              => 'key_value',
				'label'             => __( 'Subscriber fields', 'presswow-forms' ),
				'help'              => __( 'Match configured MailerLite fields to literal values, form fields, or formulas. Empty values are omitted.', 'presswow-forms' ),
				'keyOptions'        => array_map(
					static fn( array $field ): array => array(
						'value' => $field['key'],
						'label' => $field['name'],
					),
					$fields
				),
				'valuePlaceholders' => true,
				'formulas'          => true,
				'reorderable'       => true,
			);
		}

		return array(
			'label'       => __( 'MailerLite Subscribe', 'presswow-forms' ),
			'description' => __( 'Adds or updates a MailerLite subscriber.', 'presswow-forms' ),
			'icon'        => 'groups',
			'defaults'    => $defaults,
			'controls'    => $controls,
			'outputs'     => array(),
		);
	}

	/** {@inheritDoc} */
	public function sanitize( array $config ): array {
		$clean        = array(
			'type'          => self::TYPE,
			'emailField'    => Field_Key::sanitize_reference( (string) ( $config['emailField'] ?? '' ) ),
			'groupId'       => sanitize_text_field( (string) ( $config['groupId'] ?? '' ) ),
			'fieldMappings' => array(),
		);
		$allowed      = array_fill_keys( array_column( $this->configured_fields(), 'key' ), true );
		$seen         = array();
		$raw_mappings = is_array( $config['fieldMappings'] ?? null ) ? $config['fieldMappings'] : array();

		foreach ( array_slice( $raw_mappings, 0, 100 ) as $mapping ) {
			if ( ! is_array( $mapping ) ) {
				continue;
			}

			$key = sanitize_key( (string) ( $mapping['key'] ?? '' ) );
			if ( ! isset( $allowed[ $key ] ) || isset( $seen[ $key ] ) ) {
				continue;
			}

			$template = $mapping['value'] ?? '';
			$result   = $this->source_validator->validate_template( is_string( $template ) ? $template : '' );
			if ( $result->success ) {
				$clean['fieldMappings'][] = array(
					'key'   => $key,
					'value' => (string) $result->value,
				);
				$seen[ $key ]             = true;
			}
		}

		return $clean;
	}

	/** {@inheritDoc} */
	public function run( array $config, Action_Context $context ): Action_Result {
		$settings = $this->settings->action( self::TYPE );
		$api_key  = trim( (string) ( $settings['apiKey'] ?? '' ) );
		if ( '' === $api_key ) {
			return Action_Result::fail( 'mailerlite_missing_api_key', __( 'MailerLite is not configured.', 'presswow-forms' ) );
		}

		$email_field = Field_Key::sanitize_reference( (string) ( $config['emailField'] ?? '' ) );
		$email_value = $context->payload[ $email_field ] ?? null;
		if ( '' === $email_field || ! is_scalar( $email_value ) || ! is_email( (string) $email_value ) ) {
			return Action_Result::fail( 'mailerlite_invalid_email', __( 'The configured MailerLite email field is missing or invalid.', 'presswow-forms' ) );
		}

		$group_id = sanitize_text_field( (string) ( $config['groupId'] ?? '' ) );
		if ( '' !== $group_id && ! in_array( $group_id, array_column( $this->configured_groups(), 'id' ), true ) ) {
			return Action_Result::fail( 'mailerlite_invalid_group', __( 'The configured MailerLite group is no longer available.', 'presswow-forms' ) );
		}

		$fields       = array();
		$allowed_keys = array_fill_keys( array_column( $this->configured_fields(), 'key' ), true );
		$mappings     = is_array( $config['fieldMappings'] ?? null ) ? $config['fieldMappings'] : array();
		foreach ( array_slice( $mappings, 0, 100 ) as $mapping ) {
			if ( ! is_array( $mapping ) ) {
				continue;
			}

			$field_key = sanitize_key( (string) ( $mapping['key'] ?? '' ) );
			if ( ! isset( $allowed_keys[ $field_key ] ) ) {
				continue;
			}

			$template = (string) ( $mapping['value'] ?? '' );
			if ( '' === $template ) {
				continue;
			}

			$resolved = $context->resolve_template( $template );
			if ( ! $resolved->success ) {
				return Action_Result::fail( (string) $resolved->code, $resolved->message );
			}

			$value = (string) $resolved->value;
			if ( '' !== $value ) {
				$fields[ $field_key ] = $value;
			}
		}

		$body = array( 'email' => (string) $email_value );
		if ( '' !== $group_id ) {
			$body['groups'] = array( $group_id );
		}
		if ( array() !== $fields ) {
			$body['fields'] = $fields;
		}

		$json = wp_json_encode( $body );
		if ( false === $json ) {
			return Action_Result::fail( 'mailerlite_json_error', __( 'The MailerLite request could not be encoded.', 'presswow-forms' ) );
		}

		$timeout  = max( 1, (int) ceil( min( 15.0, $context->remaining_time() ) ) );
		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => $json,
				'timeout' => $timeout,
			)
		);

		if ( is_wp_error( $response ) ) {
			return Action_Result::fail( 'mailerlite_request_failed', $this->bounded_message( $response->get_error_message() ) );
		}

		$status = wp_remote_retrieve_response_code( $response );
		$meta   = array( 'responseStatus' => $status );
		if ( '' !== $group_id ) {
			$meta['groupId'] = $group_id;
		}

		if ( in_array( $status, array( 200, 201 ), true ) ) {
			return Action_Result::ok( $meta );
		}

		$response_body = substr( wp_remote_retrieve_body( $response ), 0, self::MAX_RESPONSE_SIZE );
		$decoded       = json_decode( $response_body, true );
		$message       = is_array( $decoded ) && is_string( $decoded['message'] ?? null )
			? $decoded['message']
			: __( 'MailerLite rejected the subscription request.', 'presswow-forms' );

		return Action_Result::fail( 'mailerlite_http_error', $this->bounded_message( $message ), $meta );
	}

	/**
	 * @param mixed  $rows       Raw repeater rows.
	 * @param string $unique_key Unique row key.
	 * @param bool   $field_rows Whether rows describe subscriber fields.
	 * @return array<int, array<string, string>>
	 */
	private function sanitize_rows( mixed $rows, string $unique_key, bool $field_rows = false ): array {
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$clean = array();
		$seen  = array();
		foreach ( array_slice( $rows, 0, Action_Definition_Validator::MAX_REPEATER_ROWS ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$name  = trim( sanitize_text_field( (string) ( $row['name'] ?? '' ) ) );
			$value = $field_rows
				? sanitize_key( (string) ( $row[ $unique_key ] ?? '' ) )
				: trim( sanitize_text_field( (string) ( $row[ $unique_key ] ?? '' ) ) );
			if ( '' === $name || '' === $value || isset( $seen[ $value ] ) || ( $field_rows && 'email' === $value ) ) {
				continue;
			}

			$seen[ $value ] = true;
			$clean[]        = array(
				'name'      => $name,
				$unique_key => $value,
			);
		}

		return $clean;
	}

	/** @return array<int, array{name: string, id: string}> */
	private function configured_groups(): array {
		$settings = $this->settings->action( self::TYPE );

		return $this->sanitize_rows( $settings['groups'] ?? array(), 'id' );
	}

	/** @return array<int, array{name: string, key: string}> */
	private function configured_fields(): array {
		$settings = $this->settings->action( self::TYPE );

		return $this->sanitize_rows( $settings['fields'] ?? array(), 'key', true );
	}

	/** @return array<int, array{value: string, label: string}> */
	private function group_options(): array {
		$options = array(
			array(
				'value' => '',
				'label' => __( '— No group —', 'presswow-forms' ),
			),
		);
		foreach ( $this->configured_groups() as $group ) {
			$options[] = array(
				'value' => $group['id'],
				'label' => $group['name'],
			);
		}

		return $options;
	}

	private function bounded_message( string $message ): string {
		return mb_substr( sanitize_text_field( $message ), 0, self::MAX_ERROR_LENGTH, 'UTF-8' );
	}
}
