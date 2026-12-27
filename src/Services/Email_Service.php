<?php
/**
 * Email service.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Meta_Keys;

/**
 * Sends form notification emails.
 */
final class Email_Service {

	/**
	 * Constructor.
	 *
	 * A default Email_Template is provided so existing `new Email_Service()`
	 * call sites and tests continue to work without passing a template.
	 *
	 * @param Email_Template $template Email template builder.
	 */
	public function __construct(
		private Email_Template $template = new Email_Template()
	) {}

	/**
	 * Send the form notification using the form's legacy recipient/subject meta.
	 *
	 * Back-compat wrapper: builds an email-action config from the legacy form
	 * meta and delegates to {@see send()}. Kept so any external caller/test that
	 * used `send_notification()` directly keeps working. The action layer
	 * (`Email_Action`) calls `send()` with per-action config instead.
	 *
	 * @param int                  $form_id       Form ID.
	 * @param int                  $submission_id Submission ID.
	 * @param array<string, mixed> $payload       Submitted values.
	 * @param array<string, mixed> $labels        Submitted labels.
	 * @param string               $source_url    Source URL.
	 * @return true|\WP_Error
	 */
	public function send_notification( int $form_id, int $submission_id, array $payload, array $labels, string $source_url ): true|\WP_Error {
		$recipients = $this->parse_recipients( (string) get_post_meta( $form_id, Meta_Keys::RECIPIENT_EMAIL, true ) );

		$config = array(
			'to'           => implode( ', ', $recipients ),
			'subject'      => (string) get_post_meta( $form_id, Meta_Keys::EMAIL_SUBJECT, true ),
			'fromName'     => (string) get_post_meta( $form_id, Meta_Keys::FROM_NAME, true ),
			'replyToField' => (string) get_post_meta( $form_id, Meta_Keys::REPLY_TO_FIELD, true ),
		);

		return $this->send( $config, $form_id, $submission_id, $payload, $labels, $source_url );
	}

	/**
	 * Send one notification email from a per-action config.
	 *
	 * The shared sender for every email action. The HTML/plain body is the
	 * SAME for all email actions (built from `Email_Template`). Only the `to`,
	 * `subject`, `fromName`, and `replyToField` come from the action config.
	 *
	 * The `to` value may contain `%Label%` placeholders that resolve against the
	 * submission (see {@see Placeholder_Resolver}); a comma-separated list is
	 * supported and each address is re-validated. The CRLF header-injection
	 * guard is retained for the From/Reply-To headers.
	 *
	 * @param array<string, mixed> $config        Email action config (to/subject/fromName/replyToField).
	 * @param int                  $form_id       Form ID.
	 * @param int                  $submission_id Submission ID.
	 * @param array<string, mixed> $payload       Submitted values.
	 * @param array<string, mixed> $labels        Submitted labels.
	 * @param string               $source_url    Source URL.
	 * @return true|\WP_Error
	 */
	public function send( array $config, int $form_id, int $submission_id, array $payload, array $labels, string $source_url ): true|\WP_Error {
		$to_template = (string) ( $config['to'] ?? '' );
		$resolved_to = Placeholder_Resolver::resolve( $to_template, $payload, $labels, false );
		$subject     = Placeholder_Resolver::resolve( (string) ( $config['subject'] ?? '' ), $payload, $labels, false );

		return $this->send_resolved( $config, $resolved_to, $subject, $form_id, $submission_id, $payload, $labels, $source_url );
	}

	/**
	 * Send an email after the action layer has resolved formula templates.
	 *
	 * Formula results remain untrusted data. Recipients and header-bound subject
	 * text are validated here immediately before wp_mail().
	 *
	 * @param array<string, mixed> $config        Email action config.
	 * @param string               $resolved_to   Resolved recipient list.
	 * @param string               $resolved_subject Resolved subject.
	 * @param int                  $form_id       Form ID.
	 * @param int                  $submission_id Submission ID.
	 * @param array<string, mixed> $payload       Submitted values.
	 * @param array<string, mixed> $labels        Submitted labels.
	 * @param string               $source_url    Source URL.
	 * @return true|\WP_Error
	 */
	public function send_resolved(
		array $config,
		string $resolved_to,
		string $resolved_subject,
		int $form_id,
		int $submission_id,
		array $payload,
		array $labels,
		string $source_url
	): true|\WP_Error {
		$result = $this->deliver(
			$config,
			$resolved_to,
			$resolved_subject,
			$form_id,
			$submission_id,
			$payload,
			$labels,
			new Submission_Details( $source_url, current_time( 'mysql' ) )
		);

		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Send an action email and return its safe delivery audit.
	 *
	 * @param array<string, mixed>  $config           Email action config.
	 * @param string                $resolved_to      Resolved recipient list.
	 * @param string                $resolved_subject Resolved subject.
	 * @param int                   $form_id          Form ID.
	 * @param int                   $submission_id    Submission ID.
	 * @param array<string, mixed>  $payload          Current field values.
	 * @param array<string, string> $labels           Current field labels.
	 * @param Submission_Details    $details          Captured submission details.
	 * @return array{recipients: array<int, string>, subject: string}|\WP_Error
	 */
	public function send_action(
		array $config,
		string $resolved_to,
		string $resolved_subject,
		int $form_id,
		int $submission_id,
		array $payload,
		array $labels,
		Submission_Details $details
	): array|\WP_Error {
		return $this->deliver( $config, $resolved_to, $resolved_subject, $form_id, $submission_id, $payload, $labels, $details );
	}

	/**
	 * Run an email composition/delivery callback under a captured WordPress locale.
	 *
	 * Uses core locale switching when the language pack is installed and falls back
	 * to scoped locale filtering plus JIT domain unloading when core has no language
	 * pack for the target locale (e.g. plugin-only translations or regional locales).
	 *
	 * @template T
	 * @param string       $locale   Captured WordPress locale (for example `de_DE`), or empty string.
	 * @param callable():T $callback Callback to execute.
	 * @return T
	 */
	public function with_locale( string $locale, callable $callback ): mixed {
		$target = sanitize_locale_name( $locale );
		if ( '' === $target || ( get_locale() === $target && determine_locale() === $target ) ) {
			return $callback();
		}

		if ( switch_to_locale( $target ) ) {
			try {
				return $callback();
			} finally {
				restore_previous_locale();
			}
		}

		$filter                     = static fn(): string => $target;
		$controller                 = class_exists( \WP_Translation_Controller::class ) ? \WP_Translation_Controller::get_instance() : null;
		$previous_controller_locale = null !== $controller ? $controller->get_locale() : '';

		add_filter( 'locale', $filter, PHP_INT_MAX );
		add_filter( 'determine_locale', $filter, PHP_INT_MAX );
		if ( null !== $controller ) {
			$controller->set_locale( $target );
		}
		unload_textdomain( 'presswow-forms', true );

		try {
			return $callback();
		} finally {
			remove_filter( 'locale', $filter, PHP_INT_MAX );
			remove_filter( 'determine_locale', $filter, PHP_INT_MAX );
			if ( null !== $controller && '' !== $previous_controller_locale ) {
				$controller->set_locale( $previous_controller_locale );
			}
			unload_textdomain( 'presswow-forms', true );
		}
	}

	/**
	 * Deliver one email and return only safe high-level audit data.
	 *
	 * @param array<string, mixed>  $config           Email action config.
	 * @param string                $resolved_to      Resolved recipient list.
	 * @param string                $resolved_subject Resolved subject.
	 * @param int                   $form_id          Form ID.
	 * @param int                   $submission_id    Submission ID.
	 * @param array<string, mixed>  $payload          Current field values.
	 * @param array<string, string> $labels           Current field labels.
	 * @param Submission_Details    $details          Captured submission details.
	 * @return array{recipients: array<int, string>, subject: string}|\WP_Error
	 */
	private function deliver(
		array $config,
		string $resolved_to,
		string $resolved_subject,
		int $form_id,
		int $submission_id,
		array $payload,
		array $labels,
		Submission_Details $details
	): array|\WP_Error {
		return $this->with_locale(
			$details->locale,
			function () use ( $config, $resolved_to, $resolved_subject, $form_id, $submission_id, $payload, $labels, $details ): array|\WP_Error {
				$recipients = $this->parse_recipients( $resolved_to );

				if ( empty( $recipients ) ) {
					return new \WP_Error(
						'pwforms_missing_recipient',
						__( 'No valid recipient email is configured for this form.', 'presswow-forms' )
					);
				}

				$form_title = get_the_title( $form_id );
				if ( '' === $form_title ) {
					$form_title = __( 'Form', 'presswow-forms' );
				}

				$subject = Placeholder_Resolver::sanitize_template( $this->sanitize_header_value( $resolved_subject ) );
				if ( '' === $subject ) {
					$subject = sprintf(
						/* translators: %s: Form title. */
						__( 'New submission: %s', 'presswow-forms' ),
						$form_title
					);
				}

				$content = $this->template->details_rows( $form_title, $submission_id, $details )
					. $this->template->field_rows( $payload, $labels );
				$html    = $this->template->wrap( $content, $form_title, (string) get_bloginfo( 'name' ) );
				$text    = $this->template->plain_text_with_details( $form_title, $submission_id, $details, $payload, $labels );

				/**
				 * Filter the form notification email before it is sent.
				 *
				 * @param array{to: array<int, string>, subject: string, body: string, text: string, headers: array<int, string>} $email Email data.
				 * @param int                  $form_id       Form ID.
				 * @param int                  $submission_id Submission ID.
				 * @param array<string, mixed> $payload       Submitted values.
				 */
				$email = apply_filters(
					'pwforms_email_notification',
					array(
						'to'      => $recipients,
						'subject' => $subject,
						'body'    => $html,
						'text'    => $text,
						'headers' => $this->build_headers( (string) ( $config['fromName'] ?? '' ), (string) ( $config['replyToField'] ?? '' ), $payload ),
					),
					$form_id,
					$submission_id,
					$payload
				);

				$recipients = $this->parse_recipients( implode( ',', $email['to'] ) );
				if ( empty( $recipients ) ) {
					return new \WP_Error(
						'pwforms_missing_recipient',
						__( 'No valid recipient email is configured for this form.', 'presswow-forms' )
					);
				}

				$subject = Placeholder_Resolver::sanitize_template(
					$this->sanitize_header_value( $email['subject'] )
				);
				if ( '' === $subject ) {
					$subject = sprintf(
						/* translators: %s: Form title. */
						__( 'New submission: %s', 'presswow-forms' ),
						$form_title
					);
				}
				$email['to']      = $recipients;
				$email['subject'] = $subject;

				$delivery_body = (string) $email['body'];
				$additional    = (string) ( $config['additionalContent'] ?? '' );
				if ( '' !== $additional ) {
					$delivery_body .= '<p>' . nl2br( esc_html( $additional ), false ) . '</p>';
				}

				$sent = wp_mail(
					$email['to'],
					(string) $email['subject'],
					$delivery_body,
					$email['headers']
				);

				if ( true !== $sent ) {
					return new \WP_Error(
						'pwforms_email_failed',
						__( 'WordPress could not send the notification email.', 'presswow-forms' )
					);
				}

				/**
				 * Fires after a notification email was sent successfully.
				 *
				 * @param int                                                                                                     $form_id       Form ID.
				 * @param int                                                                                                     $submission_id Submission ID.
				 * @param array{to: array<int, string>, subject: string, body: string, text: string, headers: array<int, string>} $email Email data after filtering.
				 */
				do_action( 'pwforms_email_sent', $form_id, $submission_id, $email );

				return array(
					'recipients' => $recipients,
					'subject'    => $subject,
				);
			}
		);
	}

	/**
	 * Parse a comma-separated recipient string into a clean list of emails.
	 *
	 * @param string $raw Comma-separated address string (already placeholder-resolved).
	 * @return array<int, string> Valid recipient emails (possibly empty).
	 */
	private function parse_recipients( string $raw ): array {
		$parts = explode( ',', $raw );
		$clean = array();

		foreach ( $parts as $part ) {
			// Reject header controls before sanitize_email() can remove them and
			// accidentally turn the remaining bytes into a different valid address.
			if (
				1 !== preg_match( '//u', $part )
				|| 1 === preg_match( '/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', $part )
			) {
				continue;
			}
			$email = sanitize_email( trim( $part ) );
			if ( '' !== $email && is_email( $email ) ) {
				$clean[ strtolower( $email ) ] = $email;
			}
		}

		return array_values( $clean );
	}

	/**
	 * Build the email headers (Content-Type, From, optional Reply-To).
	 *
	 * @param string               $from_name      Configured From display name ('' falls back to site name).
	 * @param string               $reply_to_field Derived field key whose value (when a valid email) is the Reply-To.
	 * @param array<string, mixed> $payload        Submitted values (for Reply-To lookup).
	 * @return array<int, string>
	 */
	private function build_headers( string $from_name, string $reply_to_field, array $payload ): array {
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );

		$site_name    = $this->sanitize_header_value( (string) get_bloginfo( 'name' ) );
		$from_name    = $this->sanitize_header_value( $from_name );
		$from_name    = '' !== $from_name ? $from_name : $site_name;
		$from_email   = sanitize_email( (string) get_option( 'admin_email' ) );
		$from_escaped = str_replace( array( '"', '\\' ), array( '\\"', '\\\\' ), $from_name );

		if ( '' !== $from_email && is_email( $from_email ) ) {
			$headers[] = 'From: "' . $from_escaped . '" <' . $from_email . '>';
		}

		$reply_field = sanitize_key( $reply_to_field );
		if ( '' !== $reply_field && isset( $payload[ $reply_field ] ) && ! is_array( $payload[ $reply_field ] ) ) {
			$reply_value = $this->sanitize_header_value( (string) $payload[ $reply_field ] );
			$reply_email = sanitize_email( $reply_value );
			if ( '' !== $reply_email && is_email( $reply_email ) ) {
				$headers[] = 'Reply-To: ' . $reply_email;
			}
		}

		return $headers;
	}

	/**
	 * Strip CR/LF to prevent email header injection.
	 *
	 * @param string $value Raw header-bound value.
	 * @return string Sanitized single-line value.
	 */
	private function sanitize_header_value( string $value ): string {
		return str_replace( array( "\r", "\n", '%0a', '%0d', '%0A', '%0D' ), '', $value );
	}
}
