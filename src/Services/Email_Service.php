<?php
/**
 * Email service.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/** Composes and sends form notification emails under the captured locale. */
final class Email_Service {

	private ?string $active_locale = null;

	public function __construct() {}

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
		return $this->with_locale(
			$details->locale,
			fn(): array|\WP_Error => $this->deliver_action( $config, $resolved_to, $resolved_subject, $form_id, $submission_id, $payload, $labels, $details )
		);
	}

	/**
	 * Run an email composition/delivery callback under a captured WordPress locale.
	 *
	 * @template T
	 * @param string       $locale   Captured WordPress locale (for example `de_DE`), or empty string.
	 * @param callable():T $callback Callback to execute.
	 * @return T
	 */
	public function with_locale( string $locale, callable $callback ): mixed {
		$target = sanitize_locale_name( $locale );
		if ( '' === $target || $this->active_locale === $target || ( get_locale() === $target && determine_locale() === $target ) ) {
			return $callback();
		}

		$previous_active     = $this->active_locale;
		$this->active_locale = $target;

		if ( switch_to_locale( $target ) ) {
			try {
				return $callback();
			} finally {
				$this->active_locale = $previous_active;
				restore_previous_locale();
			}
		}

		$filter                     = static fn(): string => $target;
		$controller                 = \WP_Translation_Controller::get_instance();
		$previous_controller_locale = $controller->get_locale();

		add_filter( 'locale', $filter, PHP_INT_MAX );
		add_filter( 'determine_locale', $filter, PHP_INT_MAX );
		$controller->set_locale( $target );
		unload_textdomain( 'presswow-forms', true );

		try {
			return $callback();
		} finally {
			$this->active_locale = $previous_active;
			remove_filter( 'locale', $filter, PHP_INT_MAX );
			remove_filter( 'determine_locale', $filter, PHP_INT_MAX );
			if ( '' !== $previous_controller_locale ) {
				$controller->set_locale( $previous_controller_locale );
			}
			unload_textdomain( 'presswow-forms', true );
		}
	}

	/**
	 * @param array<string, mixed>  $config           Email action config.
	 * @param array<string, mixed>  $payload          Current field values.
	 * @param array<string, string> $labels           Current field labels.
	 * @return array{recipients: array<int, string>, subject: string}|\WP_Error
	 */
	private function deliver_action(
		array $config,
		string $resolved_to,
		string $resolved_subject,
		int $form_id,
		int $submission_id,
		array $payload,
		array $labels,
		Submission_Details $details
	): array|\WP_Error {
		$recipients = $this->parse_recipients( $resolved_to );
		if ( array() === $recipients ) {
			return $this->missing_recipient_error();
		}

		$form_title = get_the_title( $form_id );
		$form_title = '' !== $form_title ? $form_title : __( 'Form', 'presswow-forms' );
		$bodies     = $this->build_bodies( $form_title, $details->display_rows(), $payload, $labels );

		/**
		 * Filter the form notification email before it is sent.
		 *
		 * @param array{to: array<int, string>, subject: string, body: string, text: string, headers: array<int, string>} $email         Email data.
		 * @param int                                                                                                     $form_id       Form ID.
		 * @param int                                                                                                     $submission_id Submission ID.
		 * @param array<string, mixed>                                                                                    $payload       Submitted values.
		 */
		$email = apply_filters(
			'pwforms_email_notification',
			array(
				'to'      => $recipients,
				'subject' => $this->normalize_subject( $resolved_subject, $form_title ),
				'body'    => $bodies['html'],
				'text'    => $bodies['text'],
				'headers' => $this->build_headers( (string) ( $config['fromName'] ?? '' ), (string) ( $config['replyToField'] ?? '' ), $payload ),
			),
			$form_id,
			$submission_id,
			$payload
		);

		$recipients = $this->parse_recipients( implode( ',', $email['to'] ) );
		if ( array() === $recipients ) {
			return $this->missing_recipient_error();
		}

		$subject          = $this->normalize_subject( (string) $email['subject'], $form_title );
		$email['to']      = $recipients;
		$email['subject'] = $subject;
		$delivery_body    = (string) $email['body'];
		$additional       = (string) ( $config['additionalContent'] ?? '' );
		if ( '' !== $additional ) {
			$snippet    = '<p>' . nl2br( esc_html( $additional ), false ) . '</p>';
			$close_body = strripos( $delivery_body, '</body>' );
			if ( false !== $close_body ) {
				$delivery_body = substr_replace( $delivery_body, $snippet, $close_body, 0 );
			} else {
				$delivery_body .= $snippet;
			}
		}

		if ( true !== wp_mail( $recipients, $subject, $delivery_body, $email['headers'] ) ) {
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
		 * @param array{to: array<int, string>, subject: string, body: string, text: string, headers: array<int, string>} $email         Email data after filtering.
		 */
		do_action( 'pwforms_email_sent', $form_id, $submission_id, $email );

		return array(
			'recipients' => $recipients,
			'subject'    => $subject,
		);
	}

	/**
	 * Build both the HTML document and plain-text alternative in a single pass.
	 *
	 * @param array<int, array{label: string, value: string, url: string}> $detail_rows Submission detail rows.
	 * @param array<string, mixed>                                         $payload     Current field values.
	 * @param array<string, string>                                        $labels      Field labels.
	 * @return array{html: string, text: string}
	 */
	private function build_bodies( string $form_title, array $detail_rows, array $payload, array $labels ): array {
		$details_heading = __( 'Details', 'presswow-forms' );
		$fields_heading  = __( 'Fields', 'presswow-forms' );
		$details_html    = '';
		$fields_html     = '';
		$text_lines      = array(
			/* translators: %s: form title. */
			sprintf( __( 'A new submission was received for %s.', 'presswow-forms' ), $form_title ),
			'',
			$details_heading,
		);

		foreach ( $detail_rows as $row ) {
			$value_html    = nl2br( esc_html( $row['value'] ), false );
			$value_html    = '' !== $row['url'] ? '<a href="' . esc_url( $row['url'] ) . '">' . $value_html . '</a>' : $value_html;
			$details_html .= '<p><strong>' . esc_html( $row['label'] ) . ':</strong><br>' . $value_html . '</p>';
			$text_lines[]  = $row['label'] . ':';
			$text_lines[]  = $row['value'];
		}

		$text_lines[] = '';
		$text_lines[] = $fields_heading;
		foreach ( $payload as $key => $value ) {
			$label        = (string) ( $labels[ $key ] ?? $key );
			$formatted    = Field_Value_Formatter::format( $value );
			$fields_html .= '<p><strong>' . esc_html( $label ) . ':</strong><br>' . nl2br( esc_html( $formatted ), false ) . '</p>';
			$text_lines[] = $label . ':';
			$text_lines[] = $formatted;
		}

		/* translators: %s: form title. */
		$intro   = sprintf( esc_html__( 'A new submission was received for %s.', 'presswow-forms' ), '<strong>' . esc_html( $form_title ) . '</strong>' );
		$content = '<p>' . $intro . '</p><h2>' . esc_html( $details_heading ) . '</h2>' . $details_html . '<h2>' . esc_html( $fields_heading ) . '</h2>' . $fields_html;
		$html    = '<!DOCTYPE html><html lang="' . esc_attr( get_locale() ) . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>'
			. esc_html( $form_title )
			. '</title></head><body style="margin:0;padding:24px;background:#ffffff;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;font-size:16px;line-height:1.5;color:#1e1e1e;">'
			. $content . '</body></html>';

		return array(
			'html' => $html,
			'text' => implode( "\n", $text_lines ),
		);
	}

	private function normalize_subject( string $raw_subject, string $form_title ): string {
		$subject = Placeholder_Resolver::sanitize_template( $this->sanitize_header_value( $raw_subject ) );
		/* translators: %s: Form title. */
		return '' !== $subject ? $subject : sprintf( __( 'New submission: %s', 'presswow-forms' ), $form_title );
	}

	/** @return array<int, string> Valid deduplicated recipient emails. */
	private function parse_recipients( string $raw ): array {
		$clean = array();
		foreach ( explode( ',', $raw ) as $part ) {
			// Single UTF-8 regex rejects both invalid UTF-8 (false) and header control characters (1).
			if ( 0 !== preg_match( '/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', $part ) ) {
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
	 * @param array<string, mixed> $payload Submitted values (for Reply-To lookup).
	 * @return array<int, string>
	 */
	private function build_headers( string $from_name, string $reply_to_field, array $payload ): array {
		$headers    = array( 'Content-Type: text/html; charset=UTF-8' );
		$from_name  = $this->sanitize_header_value( $from_name );
		$from_name  = '' !== $from_name ? $from_name : $this->sanitize_header_value( (string) get_bloginfo( 'name' ) );
		$from_email = sanitize_email( (string) get_option( 'admin_email' ) );
		if ( '' !== $from_email && is_email( $from_email ) ) {
			$headers[] = 'From: "' . str_replace( array( '"', '\\' ), array( '\\"', '\\\\' ), $from_name ) . '" <' . $from_email . '>';
		}

		$reply_field = Field_Key::sanitize_reference( $reply_to_field );
		if ( '' !== $reply_field && isset( $payload[ $reply_field ] ) && ! is_array( $payload[ $reply_field ] ) ) {
			$reply_email = sanitize_email( $this->sanitize_header_value( (string) $payload[ $reply_field ] ) );
			if ( '' !== $reply_email && is_email( $reply_email ) ) {
				$headers[] = 'Reply-To: ' . $reply_email;
			}
		}
		return $headers;
	}

	private function sanitize_header_value( string $value ): string {
		return str_replace( array( "\r", "\n", '%0a', '%0d', '%0A', '%0D' ), '', $value );
	}

	private function missing_recipient_error(): \WP_Error {
		return new \WP_Error(
			'pwforms_missing_recipient',
			__( 'No valid recipient email is configured for this form.', 'presswow-forms' )
		);
	}
}
