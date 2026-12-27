<?php
/**
 * Plain-looking HTML and text notification email builder.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/**
 * Generates the HTML notification email and its plain-text alternative.
 *
 * All interpolated values are escaped here; callers pass raw data.
 */
final class Email_Template {

	/**
	 * Wrap content in a minimal white HTML document.
	 *
	 * @param string $content Already-escaped HTML body content.
	 * @param string $title   Document title (raw; escaped here).
	 * @return string Complete HTML email document.
	 */
	public function wrap( string $content, string $title, string $site_name = '' ): string {
		unset( $site_name );

		return '<!DOCTYPE html>
<html lang="' . esc_attr( get_locale() ) . '">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title>' . esc_html( $title ) . '</title>
</head>
<body style="margin:0;padding:24px;background:#ffffff;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;font-size:16px;line-height:1.5;color:#1e1e1e;">
' . $content . '
</body>
</html>';
	}

	/**
	 * Build one paragraph per field in the current action snapshot.
	 *
	 * @param array<string, mixed>  $payload Current action field values.
	 * @param array<string, string> $labels  Field labels keyed by field key.
	 * @return string Escaped HTML paragraphs.
	 */
	public function field_rows( array $payload, array $labels ): string {
		$paragraphs = '';
		foreach ( $payload as $key => $value ) {
			$label       = (string) ( $labels[ $key ] ?? $key );
			$display     = Field_Value_Formatter::format( $value );
			$paragraphs .= '<p><strong>' . esc_html( $label ) . ':</strong><br>' . nl2br( esc_html( $display ), false ) . '</p>';
		}

		return '<h2>' . esc_html__( 'Fields', 'presswow-forms' ) . '</h2>' . $paragraphs;
	}

	/**
	 * Build details from the legacy scalar helper signature.
	 *
	 * @param string $form_title    Form title.
	 * @param int    $submission_id Submission ID retained for API compatibility.
	 * @param string $source_url    Source URL.
	 * @param string $submitted_at  Captured submission timestamp.
	 * @return string Escaped HTML.
	 */
	public function meta_rows( string $form_title, int $submission_id, string $source_url, string $submitted_at ): string {
		return $this->details_rows(
			$form_title,
			$submission_id,
			new Submission_Details( $source_url, $submitted_at )
		);
	}

	/**
	 * Build the translated introduction and submission details from one DTO.
	 *
	 * @param string $form_title    Form title.
	 * @param int    $submission_id Submission ID retained for API compatibility.
	 * @param Submission_Details $details Captured submission details.
	 * @return string Escaped HTML.
	 */
	public function details_rows( string $form_title, int $submission_id, Submission_Details $details ): string {
		unset( $submission_id );
		$intro = sprintf(
			/* translators: %s: form title. */
			esc_html__( 'A new submission was received for %s.', 'presswow-forms' ),
			'<strong>' . esc_html( $form_title ) . '</strong>'
		);

		$rows = '';
		foreach ( $details->display_rows() as $row ) {
			$value = nl2br( esc_html( $row['value'] ), false );
			if ( '' !== $row['url'] ) {
				$value = '<a href="' . esc_url( $row['url'] ) . '">' . $value . '</a>';
			}
			$rows .= '<p><strong>' . esc_html( $row['label'] ) . ':</strong><br>' . $value . '</p>';
		}

		return '<p>' . $intro . '</p>'
			. '<h2>' . esc_html__( 'Details', 'presswow-forms' ) . '</h2>'
			. $rows;
	}

	/**
	 * Build plain text from the legacy scalar helper signature.
	 *
	 * @param string                $form_title    Form title.
	 * @param int                   $submission_id Submission ID retained for API compatibility.
	 * @param string                $source_url    Source URL.
	 * @param string                $submitted_at  Captured submission timestamp.
	 * @param array<string, mixed>  $payload       Current action field values.
	 * @param array<string, string> $labels        Field labels.
	 * @return string Plain-text body.
	 */
	public function plain_text(
		string $form_title,
		int $submission_id,
		string $source_url,
		string $submitted_at,
		array $payload,
		array $labels
	): string {
		return $this->plain_text_with_details(
			$form_title,
			$submission_id,
			new Submission_Details( $source_url, $submitted_at ),
			$payload,
			$labels
		);
	}

	/**
	 * Build the matching plain-text alternative body from one DTO.
	 *
	 * @param string                $form_title    Form title.
	 * @param int                   $submission_id Submission ID retained for API compatibility.
	 * @param Submission_Details    $details       Captured submission details.
	 * @param array<string, mixed>  $payload       Current action field values.
	 * @param array<string, string> $labels        Field labels.
	 * @return string Plain-text body.
	 */
	public function plain_text_with_details( string $form_title, int $submission_id, Submission_Details $details, array $payload, array $labels ): string {
		unset( $submission_id );
		$lines = array(
			sprintf(
				/* translators: %s: form title. */
				__( 'A new submission was received for %s.', 'presswow-forms' ),
				$form_title
			),
			'',
			__( 'Details', 'presswow-forms' ),
		);

		foreach ( $details->display_rows() as $row ) {
			$lines[] = $row['label'] . ':';
			$lines[] = $row['value'];
		}

		$lines[] = '';
		$lines[] = __( 'Fields', 'presswow-forms' );

		foreach ( $payload as $key => $value ) {
			$label   = (string) ( $labels[ $key ] ?? $key );
			$display = Field_Value_Formatter::format( $value );
			$lines[] = $label . ':';
			$lines[] = $display;
		}

		return implode( "\n", $lines );
	}
}
