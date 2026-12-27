<?php
/**
 * Editable submission document formatter.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/**
 * Serializes safe core blocks from authoritative submission metadata.
 */
final class Submission_Summary {

	private const MAX_VALUE_LENGTH = 20000;

	/**
	 * Build the editable submission document.
	 *
	 * @param array<string, mixed>       $payload        Immutable submitted values.
	 * @param array<string, string>      $labels         Immutable submitted labels.
	 * @param Submission_Details|null    $details        Server-owned submission details.
	 * @param array<int, array<string, mixed>> $action_results Stored action results.
	 * @return string Serialized core blocks.
	 */
	public static function build(
		array $payload,
		array $labels,
		?Submission_Details $details = null,
		array $action_results = array()
	): string {
		$details   = $details ?? new Submission_Details( '', current_time( 'mysql' ) );
		$remaining = self::MAX_VALUE_LENGTH;
		$blocks    = array( self::heading( __( 'Details', 'presswow-forms' ) ) );

		foreach ( $details->display_rows() as $row ) {
			$display  = self::budget_value( sanitize_textarea_field( $row['value'] ), $remaining );
			$blocks[] = self::paragraph(
				$row['label'],
				$display,
				'' !== $row['url'] && __( 'Value omitted from details.', 'presswow-forms' ) !== $display
					? esc_url( $row['url'] )
					: ''
			);
		}

		$blocks[] = self::heading( __( 'Submission', 'presswow-forms' ) );
		foreach ( $payload as $key => $value ) {
			$display = sanitize_textarea_field( Field_Value_Formatter::format( $value ) );
			if ( '' === trim( $display ) ) {
				$display = __( 'Empty', 'presswow-forms' );
			}

			$blocks[] = self::paragraph(
				sanitize_text_field( (string) ( $labels[ $key ] ?? $key ) ),
				self::budget_value( $display, $remaining )
			);
		}

		$blocks[] = self::heading( __( 'Action Results', 'presswow-forms' ) );
		foreach ( $action_results as $result ) {
			$blocks[] = self::paragraph(
				self::action_label( $result ),
				self::budget_value( self::action_value( $result ), $remaining )
			);
		}

		// Canonicalize through wp_kses_post() so unfiltered_html and anonymous
		// wp_filter_post_kses() writes produce byte-identical post_content for
		// Terminal_Submission_Projection under WordPress 7.2's HTML-API KSES.
		return wp_kses_post( implode( '', $blocks ) );
	}

	/**
	 * Extract readable text from serialized block content.
	 *
	 * @param string $content Serialized block content.
	 * @return string Plain text in document order.
	 */
	public static function plain_text_from_content( string $content ): string {
		$lines = array();
		self::collect_plain_text( parse_blocks( $content ), $lines );

		return implode( "\n", $lines );
	}

	/**
	 * Serialize one level-two heading.
	 */
	private static function heading( string $text ): string {
		$html = '<h2 class="wp-block-heading">' . esc_html( $text ) . '</h2>';

		return get_comment_delimited_block_content( 'core/heading', array( 'level' => 2 ), $html );
	}

	/**
	 * Serialize one labelled paragraph.
	 */
	private static function paragraph( string $label, string $value, string $url = '' ): string {
		$value_html = nl2br( esc_html( $value ), false );
		if ( '' !== $url ) {
			$value_html = '<a href="' . esc_url( $url ) . '">' . $value_html . '</a>';
		}

		$html = '<p><strong>' . esc_html( $label ) . ':</strong><br>' . $value_html . '</p>';

		return get_comment_delimited_block_content( 'core/paragraph', array(), $html );
	}

	/**
	 * Spend the shared display-value budget in document order.
	 */
	private static function budget_value( string $value, int &$remaining ): string {
		if ( 0 >= $remaining ) {
			return __( 'Value omitted from details.', 'presswow-forms' );
		}

		$length = mb_strlen( $value );
		if ( $length <= $remaining ) {
			$remaining -= $length;
			return $value;
		}

		$value     = mb_substr( $value, 0, $remaining );
		$remaining = 0;

		return $value;
	}

	/**
	 * Resolve an action label from the currently stored result shape.
	 *
	 * @param array<string, mixed> $result Stored action result.
	 */
	private static function action_label( array $result ): string {
		$label = (string) ( $result['label'] ?? $result['type'] ?? __( 'Action', 'presswow-forms' ) );

		return sanitize_text_field( $label );
	}

	/**
	 * Format the useful portion of the currently stored action result shape.
	 *
	 * @param array<string, mixed> $result Stored action result.
	 */
	private static function action_value( array $result ): string {
		$status = (string) ( $result['status'] ?? ( ! empty( $result['success'] ) ? 'success' : 'failed' ) );
		$value  = match ( $status ) {
			'success' => __( 'Succeeded', 'presswow-forms' ),
			'skipped' => __( 'Skipped', 'presswow-forms' ),
			default   => __( 'Failed', 'presswow-forms' ),
		};

		$meta         = is_array( $result['meta'] ?? null ) ? $result['meta'] : array();
		$audit_labels = array(
			'recipients' => __( 'Recipients', 'presswow-forms' ),
			'subject'    => __( 'Subject', 'presswow-forms' ),
			'method'     => __( 'Method', 'presswow-forms' ),
			'url'        => __( 'URL', 'presswow-forms' ),
			'status'     => __( 'Status', 'presswow-forms' ),
		);
		foreach ( $audit_labels as $key => $label ) {
			if ( ! array_key_exists( $key, $meta ) ) {
				continue;
			}

			$formatted = sanitize_textarea_field( Field_Value_Formatter::format( $meta[ $key ] ) );
			if ( '' !== $formatted ) {
				$value .= '; ' . $label . ': ' . $formatted;
			}
		}

		$outputs = is_array( $result['outputs'] ?? null ) ? $result['outputs'] : array();
		foreach ( $outputs as $output ) {
			if ( ! is_array( $output ) ) {
				continue;
			}

			$label = sanitize_text_field( (string) ( $output['label'] ?? $output['key'] ?? '' ) );
			if ( '' === $label ) {
				continue;
			}

			$formatted = sanitize_textarea_field( Field_Value_Formatter::format( $output['value'] ?? '' ) );
			$value    .= '; ' . $label . ': ' . $formatted;
		}

		$message = sanitize_text_field( (string) ( $result['message'] ?? '' ) );
		if ( '' !== $message ) {
			$value .= '; ' . $message;
		}

		return $value;
	}

	/**
	 * Collect one plain-text line per block.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param array<int, string>               $lines  Collected lines.
	 */
	private static function collect_plain_text( array $blocks, array &$lines ): void {
		$charset = (string) get_bloginfo( 'charset' );
		if ( '' === $charset ) {
			$charset = 'UTF-8';
		}

		foreach ( $blocks as $block ) {
			$html = (string) ( $block['innerHTML'] ?? '' );
			$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $html ) ) ?? '' );
			if ( '' !== $text ) {
				$lines[] = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, $charset );
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				self::collect_plain_text( $block['innerBlocks'], $lines );
			}
		}
	}
}
