<?php
/**
 * Email submission action.
 *
 * @package PressWOW\Forms\Services\Actions
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services\Actions;

use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Field_Key;
use PressWOW\Forms\Services\Placeholder_Resolver;

/**
 * Sends one notification email per action, reusing Email_Service's shared body.
 */
final class Email_Action extends Action_Type implements Sensitive_Action_Type {

	public function __construct(
		private Email_Service $email_service
	) {}

	/** {@inheritDoc} */
	public function type(): string {
		return 'email';
	}

	/** {@inheritDoc} */
	public function definition(): array {
		return array(
			'label'       => __( 'Email', 'presswow-forms' ),
			'description' => __( 'Sends the current form fields by email.', 'presswow-forms' ),
			'icon'        => 'email-alt',
			'defaults'    => array(
				'to'                => '',
				'subject'           => '',
				'fromName'          => '',
				'replyToField'      => '',
				'additionalContent' => '',
			),
			'controls'    => array(
				array(
					'key'          => 'to',
					'type'         => 'text',
					'label'        => __( 'Recipient email', 'presswow-forms' ),
					'help'         => __( 'Separate multiple recipients with commas.', 'presswow-forms' ),
					'placeholders' => true,
					'formulas'     => true,
				),
				array(
					'key'          => 'subject',
					'type'         => 'text',
					'label'        => __( 'Subject', 'presswow-forms' ),
					'placeholders' => true,
					'formulas'     => true,
				),
				array(
					'key'          => 'fromName',
					'type'         => 'text',
					'label'        => __( 'From name', 'presswow-forms' ),
					'placeholders' => true,
				),
				array(
					'key'        => 'replyToField',
					'type'       => 'field',
					'label'      => __( 'Reply-to field', 'presswow-forms' ),
					'inputTypes' => array( 'email' ),
					'required'   => false,
				),
				array(
					'key'                   => 'additionalContent',
					'type'                  => 'textarea',
					'label'                 => __( 'Additional content', 'presswow-forms' ),
					'help'                  => __( 'Password values are sent only when explicitly inserted here.', 'presswow-forms' ),
					'placeholders'          => true,
					'sensitivePlaceholders' => true,
				),
			),
			'outputs'     => array(),
		);
	}

	/** {@inheritDoc} */
	public function sanitize( array $config ): array {
		$to      = (string) ( $config['to'] ?? '' );
		$subject = (string) ( $config['subject'] ?? '' );

		return array(
			'type'              => 'email',
			'to'                => str_contains( $to, '(=' ) ? $to : Placeholder_Resolver::sanitize_template( $to ),
			'subject'           => str_contains( $subject, '(=' ) ? $subject : Placeholder_Resolver::sanitize_template( $subject ),
			'fromName'          => Placeholder_Resolver::sanitize_template( (string) ( $config['fromName'] ?? '' ) ),
			'replyToField'      => Field_Key::sanitize_reference( (string) ( $config['replyToField'] ?? '' ) ),
			'additionalContent' => mb_substr( Placeholder_Resolver::sanitize_raw_template( (string) ( $config['additionalContent'] ?? '' ) ), 0, 20_000, 'UTF-8' ),
		);
	}

	/** {@inheritDoc} */
	public function run( array $config, Action_Context $context ): Action_Result {
		return $this->deliver_with_locale( $config, $context, null );
	}

	/** {@inheritDoc} */
	public function sensitive_field_references( array $config ): array {
		preg_match_all( '/%([^%]+)%/u', (string) ( $config['additionalContent'] ?? '' ), $matches );
		return array_values( array_unique( array_map( 'trim', $matches[1] ) ) );
	}

	/** {@inheritDoc} */
	public function run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $scoped_context ): Action_Result {
		return $this->deliver_with_locale( $config, $safe_context, $scoped_context );
	}

	/** @param array<string, mixed> $config Sanitized configuration. */
	private function deliver_with_locale( array $config, Action_Context $context, ?Sensitive_Action_Context $scoped_context ): Action_Result {
		return $this->email_service->with_locale(
			$context->details->locale,
			function () use ( $config, $context, $scoped_context ): Action_Result {
				$additional                  = (string) ( $config['additionalContent'] ?? '' );
				$config['additionalContent'] = null === $scoped_context
					? $context->resolve_placeholders( $additional )
					: $scoped_context->resolve_placeholders( $additional, $context->payload, $context->labels, $context->details->variables() );

				$to = $context->resolve_template( (string) ( $config['to'] ?? '' ) );
				if ( ! $to->success ) {
					return Action_Result::fail( (string) $to->code, $to->message );
				}

				$subject = $context->resolve_template( (string) ( $config['subject'] ?? '' ) );
				if ( ! $subject->success ) {
					return Action_Result::fail( (string) $subject->code, $subject->message );
				}

				$config['fromName'] = $context->resolve_placeholders( (string) ( $config['fromName'] ?? '' ) );
				$result             = $this->email_service->send_action( $config, (string) $to->value, (string) $subject->value, $context->form_id, $context->submission_id, $context->payload, $context->labels, $context->details );
				if ( is_wp_error( $result ) ) {
					$code = $result->get_error_code();
					return Action_Result::fail( 'pwforms_missing_recipient' === $code ? 'email_missing_recipient' : $code, $result->get_error_message() );
				}

				return Action_Result::ok( $result );
			}
		);
	}
}
