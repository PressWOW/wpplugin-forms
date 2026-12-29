<?php
/**
 * Durable terminal submission projection.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Actions\Action_Results;

/** One immutable proof shared by direct and response completion. */
final readonly class Terminal_Submission_Projection {

	/**
	 * @param array<string, mixed>      $payload            Accepted payload.
	 * @param array<string, string>     $labels             Accepted labels.
	 * @param array<string, mixed>|null $effective_settings Frozen action/confirmation settings when persisted.
	 */
	public function __construct(
		private int $submission_id,
		private int $form_id,
		private Source_Provenance $provenance,
		private array $payload,
		private array $labels,
		private Submission_Details $details,
		private ?array $effective_settings,
		private string $title,
		private ?string $effective_settings_version = null
	) {}

	/** @phpstan-impure Prove the accepted aggregate before any action result exists. */
	public function matches_before_actions(): bool {
		return $this->matches_base( Submission_Summary::build( $this->payload, $this->labels, $this->details, array() ) )
			&& ! metadata_exists( 'post', $this->submission_id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD )
			&& ! metadata_exists( 'post', $this->submission_id, Meta_Keys::SUBMISSION_FINAL_LABELS )
			&& ! metadata_exists( 'post', $this->submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS );
	}

	/** @phpstan-impure Prove the accepted aggregate and the exact persisted action result boundary. */
	public function matches_after_actions( Action_Results $results ): bool {
		$stored_results = $results->to_storage();
		$final_fields   = $results->final_fields();
		return $this->matches_base( Submission_Summary::build( $this->payload, $this->labels, $this->details, $stored_results ) )
			&& $this->meta_matches( Meta_Keys::SUBMISSION_FINAL_PAYLOAD, $final_fields->payload() )
			&& $this->meta_matches( Meta_Keys::SUBMISSION_FINAL_LABELS, $final_fields->labels() )
			&& $this->meta_matches( Meta_Keys::SUBMISSION_ACTION_RESULTS, $stored_results );
	}

	private function meta_matches( string $key, mixed $expected ): bool {
		return metadata_exists( 'post', $this->submission_id, $key )
			&& get_post_meta( $this->submission_id, $key, true ) === $expected;
	}

	private function matches_base( string $summary ): bool {
		$post = get_post( $this->submission_id );
		if (
			! $post instanceof \WP_Post
			|| Submission_Post_Type::POST_TYPE !== $post->post_type
			|| 'publish' !== $post->post_status
			|| $this->title !== $post->post_title
			|| $summary !== $post->post_content
			|| '' !== $post->post_excerpt
		) {
			return false;
		}

		$required = array(
			Meta_Keys::SUBMISSION_FORM_ID      => (string) $this->form_id,
			Meta_Keys::SUBMISSION_SOURCE_ID    => (string) $this->provenance->source_id,
			Meta_Keys::SUBMISSION_EMBED_ID     => $this->provenance->embed_id,
			Meta_Keys::SUBMISSION_PAGE_URL     => $this->provenance->page_url,
			Meta_Keys::SUBMISSION_SOURCE_URL   => $this->provenance->reported_url,
			Meta_Keys::SUBMISSION_PAGE_TITLE   => $this->details->page_title,
			Meta_Keys::SUBMISSION_SUBMITTED_AT => $this->details->submitted_at,
			Meta_Keys::SUBMISSION_PAYLOAD      => $this->payload,
			Meta_Keys::SUBMISSION_LABELS       => $this->labels,
		);
		if ( null !== $this->effective_settings ) {
			$required[ Meta_Keys::EFFECTIVE_SETTINGS ] = $this->effective_settings;
			if ( null !== $this->effective_settings_version ) {
				$required[ Meta_Keys::EFFECTIVE_SETTINGS_VERSION ] = $this->effective_settings_version;
			}
		}

		foreach ( $required as $key => $value ) {
			$values = get_post_meta( $this->submission_id, $key, false );
			if ( 1 !== count( $values ) || $values[0] !== $value ) {
				return false;
			}
		}

		if ( metadata_exists( 'post', $this->submission_id, Meta_Keys::TOKEN ) && ! metadata_exists( 'post', $this->submission_id, Meta_Keys::SUBMISSION_ATTEMPT_ID ) ) {
			return false;
		}
		if ( null !== $this->effective_settings ) {
			return null !== $this->effective_settings_version
				|| ! metadata_exists( 'post', $this->submission_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION );
		}

		return ! metadata_exists( 'post', $this->submission_id, Meta_Keys::EFFECTIVE_SETTINGS )
			&& ! metadata_exists( 'post', $this->submission_id, Meta_Keys::EFFECTIVE_SETTINGS_VERSION );
	}
}
