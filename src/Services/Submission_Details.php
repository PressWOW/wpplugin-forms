<?php
/**
 * Immutable server-owned submission details.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/** Holds the source and one captured submission timestamp. */
final readonly class Submission_Details {

	public function __construct(
		public string $source_url,
		public string $submitted_at,
		public string $page_title = '',
		public string $reported_url = '',
		public string $locale = ''
	) {}

	/** @return array<string, string> */
	public function variables(): array {
		return array(
			'Page Title'      => $this->page_title,
			'Page URL'        => $this->source_url,
			'Source URL'      => $this->source_url,
			'Submission Date' => (string) mysql2date( (string) get_option( 'date_format' ), $this->submitted_at ),
			'Submission Time' => (string) mysql2date( (string) get_option( 'time_format' ), $this->submitted_at ),
		);
	}

	/** @return array<int, array{label: string, value: string, url: string}> */
	public function display_rows(): array {
		$format = trim( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ) );
		$rows   = array(
			array(
				'label' => __( 'Page Title', 'presswow-forms' ),
				'value' => $this->page_title,
				'url'   => '',
			),
			array(
				'label' => __( 'Page URL', 'presswow-forms' ),
				'value' => $this->source_url,
				'url'   => $this->source_url,
			),
		);

		if ( '' !== $this->reported_url ) {
			$rows[] = array(
				'label' => __( 'Browser-reported URL (untrusted)', 'presswow-forms' ),
				'value' => $this->reported_url,
				'url'   => '',
			);
		}

		$rows[] = array(
			'label' => __( 'Submission Date', 'presswow-forms' ),
			'value' => (string) mysql2date( $format, $this->submitted_at ),
			'url'   => '',
		);

		return $rows;
	}
}
