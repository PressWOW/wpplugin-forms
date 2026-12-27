<?php
/**
 * WordPress personal data integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Submission_Privacy;

/** @covers \PressWOW\Forms\Services\Submission_Privacy */
final class SubmissionPrivacyIntegrationTest extends WP_UnitTestCase {

	private Submission_Privacy $privacy;

	public function set_up(): void {
		parent::set_up();
		$this->privacy = new Submission_Privacy();
	}

	public function tear_down(): void {
		remove_filter( 'wp_privacy_personal_data_exporters', array( $this->privacy, 'register_exporter' ) );
		remove_filter( 'wp_privacy_personal_data_erasers', array( $this->privacy, 'register_eraser' ) );
		parent::tear_down();
	}

	public function test_registers_standard_wordpress_privacy_callbacks(): void {
		$this->privacy->register_hooks();

		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );

		$this->assertArrayHasKey( 'presswow-forms', $exporters );
		$this->assertArrayHasKey( 'presswow-forms', $erasers );
		$this->assertIsCallable( $exporters['presswow-forms']['callback'] );
		$this->assertIsCallable( $erasers['presswow-forms']['callback'] );

		foreach ( array( 'added_post_meta', 'updated_post_meta', 'pwforms_submission_stored', 'admin_init' ) as $hook_name ) {
			$hook = $GLOBALS['wp_filter'][ $hook_name ] ?? null;
			if ( ! $hook instanceof WP_Hook ) {
				continue;
			}
			foreach ( $hook->callbacks as $callbacks ) {
				foreach ( $callbacks as $entry ) {
					$fn = $entry['function'] ?? null;
					if ( is_array( $fn ) && isset( $fn[0] ) ) {
						$this->assertNotSame( $this->privacy, $fn[0], "Privacy service must not attach to {$hook_name}." );
					}
				}
			}
		}
	}

	public function test_export_matches_stored_fields_and_returns_the_readable_submission_report(): void {
		$report = '<!-- wp:paragraph --><p>Email: Person@Example.org</p><!-- /wp:paragraph -->';
		$match  = $this->seed_submission(
			'publish',
			array(
				'email'  => 'Person@Example.org',
				'nested' => array( 'Contact person@example.org, please.' ),
			),
			$report,
			array(
				'email' => 'person@example.org',
				'note'  => 'Also person@example.org.',
			)
		);
		$this->seed_submission(
			'publish',
			array( 'message' => 'The stored fields do not contain the address.' ),
			$report
		);

		$result = $this->privacy->export_personal_data( ' PERSON@example.org ', 1 );

		$this->assertTrue( $result['done'] );
		$this->assertCount( 1, $result['data'] );
		$this->assertSame( 'pwforms-submission-' . $match, $result['data'][0]['item_id'] );
		$this->assertSame( 'Submission report', $result['data'][0]['data'][0]['name'] );
		$this->assertSame( 'Email: Person@Example.org', $result['data'][0]['data'][0]['value'] );
		$this->assertStringNotContainsString( '<!--', $result['data'][0]['data'][0]['value'] );
	}

	public function test_export_matches_the_final_payload_when_the_ordinary_payload_does_not(): void {
		$match = $this->seed_submission(
			'private',
			array( 'email' => 'first@example.org' ),
			'Final email: final@example.org',
			array( 'email' => 'final@example.org' )
		);

		$result = $this->privacy->export_personal_data( 'final@example.org', 1 );

		$this->assertCount( 1, $result['data'] );
		$this->assertSame( 'pwforms-submission-' . $match, $result['data'][0]['item_id'] );
	}

	public function test_matching_requires_the_complete_address_and_accepts_punctuation(): void {
		$this->seed_submission(
			'publish',
			array(
				'leading'  => 'otherperson@example.org',
				'trailing' => 'person@example.org.uk',
			),
			'No match'
		);
		$match = $this->seed_submission(
			'publish',
			array( 'message' => 'Write to (Person@Example.org), please.' ),
			'Punctuation match'
		);

		$result = $this->privacy->export_personal_data( 'person@example.org', 1 );

		$this->assertCount( 1, $result['data'] );
		$this->assertSame( 'pwforms-submission-' . $match, $result['data'][0]['item_id'] );
	}

	public function test_export_pages_all_primary_submission_statuses_without_including_revisions(): void {
		$expected = array();
		$statuses = array( 'draft', 'pending', 'publish', 'private', 'trash' );
		for ( $index = 0; $index < Submission_Privacy::BATCH_SIZE + 3; ++$index ) {
			$expected[] = $this->seed_submission(
				$statuses[ $index % count( $statuses ) ],
				array( 'email' => 'pages@example.org' ),
				'Report ' . $index
			);
		}
		$revision = (int) self::factory()->post->create(
			array(
				'post_type'   => 'revision',
				'post_status' => 'inherit',
				'post_parent' => $expected[0],
			)
		);
		update_post_meta( $revision, Meta_Keys::SUBMISSION_PAYLOAD, array( 'email' => 'pages@example.org' ) );

		$first  = $this->privacy->export_personal_data( 'pages@example.org', 1 );
		$second = $this->privacy->export_personal_data( 'pages@example.org', 2 );
		$ids    = array_merge( wp_list_pluck( $first['data'], 'item_id' ), wp_list_pluck( $second['data'], 'item_id' ) );

		$this->assertFalse( $first['done'] );
		$this->assertTrue( $second['done'] );
		$this->assertCount( count( $expected ), $ids );
		$this->assertCount( count( $expected ), array_unique( $ids ) );
		$this->assertNotContains( 'pwforms-submission-' . $revision, $ids );
	}

	public function test_erasure_replaces_every_complete_occurrence_without_deleting_the_submission(): void {
		$action_results = array(
			array(
				'type' => 'email',
				'meta' => array( 'recipient' => 'Person@Example.org' ),
			),
		);
		$unrelated_meta = hash( 'sha256', 'privacy-unrelated-meta' );
		$submission_id  = $this->seed_submission(
			'draft',
			array(
				'email'   => 'Person@Example.org',
				'message' => 'Person@Example.org and person@example.org; keep otherperson@example.org.',
				'nested'  => array( 'person@example.org' ),
			),
			'Email: Person@Example.org; otherperson@example.org stays.',
			array(
				'email' => 'person@example.org',
				'note'  => 'Keep this note.',
			)
		);
		update_post_meta( $submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, $action_results );
		update_post_meta( $submission_id, '_pwforms_privacy_unrelated_test', $unrelated_meta );

		$result  = $this->privacy->erase_personal_data( 'person@example.org', 1 );
		$payload = get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true );
		$final   = get_post_meta( $submission_id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true );
		$content = (string) get_post_field( 'post_content', $submission_id );

		$this->assertTrue( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertTrue( $result['done'] );
		$this->assertSame( 'xxxxx@deleted', $payload['email'] );
		$this->assertSame( 'xxxxx@deleted and xxxxx@deleted; keep otherperson@example.org.', $payload['message'] );
		$this->assertSame( array( 'xxxxx@deleted' ), $payload['nested'] );
		$this->assertSame( 'xxxxx@deleted', $final['email'] );
		$this->assertStringContainsString( 'Email: xxxxx@deleted; otherperson@example.org stays.', $content );
		$this->assertInstanceOf( WP_Post::class, get_post( $submission_id ) );
		$this->assertSame( 'draft', get_post_status( $submission_id ) );
		$this->assertSame( $action_results, get_post_meta( $submission_id, Meta_Keys::SUBMISSION_ACTION_RESULTS, true ) );
		$this->assertSame( $unrelated_meta, get_post_meta( $submission_id, '_pwforms_privacy_unrelated_test', true ) );
	}

	public function test_erasure_does_not_use_post_content_to_discover_a_submission(): void {
		$submission_id = $this->seed_submission(
			'publish',
			array( 'email' => 'other@example.org' ),
			'Report mentions person@example.org'
		);

		$result = $this->privacy->erase_personal_data( 'person@example.org', 1 );

		$this->assertFalse( $result['items_removed'] );
		$this->assertSame( 'Report mentions person@example.org', get_post_field( 'post_content', $submission_id ) );
	}

	public function test_erasure_pages_every_matching_submission_without_skips(): void {
		$ids = array();
		for ( $index = 0; $index < Submission_Privacy::BATCH_SIZE + 1; ++$index ) {
			$ids[] = $this->seed_submission(
				'publish',
				array( 'email' => 'erase-pages@example.org' ),
				'Email: erase-pages@example.org'
			);
		}

		$first  = $this->privacy->erase_personal_data( 'erase-pages@example.org', 1 );
		$second = $this->privacy->erase_personal_data( 'erase-pages@example.org', 2 );

		$this->assertTrue( $first['items_removed'] );
		$this->assertFalse( $first['done'] );
		$this->assertTrue( $second['items_removed'] );
		$this->assertTrue( $second['done'] );
		foreach ( $ids as $id ) {
			$this->assertSame( 'xxxxx@deleted', get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )['email'] );
		}
	}

	public function test_metadata_failure_is_reported_and_later_records_still_change(): void {
		$failed = $this->seed_submission(
			'publish',
			array( 'email' => 'failure@example.org' ),
			'Email: failure@example.org'
		);
		$later  = $this->seed_submission(
			'publish',
			array( 'email' => 'failure@example.org' ),
			'Email: failure@example.org'
		);
		$block  = static function ( mixed $check, int $object_id, string $meta_key ) use ( $failed ): mixed {
			return $failed === $object_id && Meta_Keys::SUBMISSION_PAYLOAD === $meta_key ? false : $check;
		};
		add_filter( 'update_post_metadata', $block, 10, 3 );

		$result = $this->privacy->erase_personal_data( 'failure@example.org', 1 );

		remove_filter( 'update_post_metadata', $block, 10 );
		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertCount( 1, $result['messages'] );
		$this->assertSame( 'failure@example.org', get_post_meta( $failed, Meta_Keys::SUBMISSION_PAYLOAD, true )['email'] );
		$this->assertSame( 'xxxxx@deleted', get_post_meta( $later, Meta_Keys::SUBMISSION_PAYLOAD, true )['email'] );
		$this->assertInstanceOf( WP_Post::class, get_post( $failed ) );
	}

	public function test_post_content_failure_is_reported_after_field_replacement(): void {
		$submission_id = $this->seed_submission(
			'publish',
			array( 'email' => 'content-failure@example.org' ),
			'Email: content-failure@example.org'
		);
		$original      = (string) get_post_field( 'post_content', $submission_id );
		$block         = static function ( array $data, array $postarr ) use ( $submission_id, $original ): array {
			if ( (int) ( $postarr['ID'] ?? 0 ) === $submission_id ) {
				$data['post_content'] = $original;
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $block, 10, 2 );

		$result = $this->privacy->erase_personal_data( 'content-failure@example.org', 1 );

		remove_filter( 'wp_insert_post_data', $block, 10 );
		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertCount( 1, $result['messages'] );
		$this->assertSame( 'xxxxx@deleted', get_post_meta( $submission_id, Meta_Keys::SUBMISSION_PAYLOAD, true )['email'] );
		$this->assertSame( $original, get_post_field( 'post_content', $submission_id ) );
	}

	public function test_invalid_email_addresses_return_completed_empty_results(): void {
		$export = $this->privacy->export_personal_data( 'not an email', 1 );
		$erase  = $this->privacy->erase_personal_data( 'not an email', 1 );

		$this->assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			$export
		);
		$this->assertSame(
			array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			),
			$erase
		);
	}

	public function test_export_and_erase_prime_post_and_meta_caches_without_per_submission_queries(): void {
		global $wpdb;

		for ( $index = 0; $index < 6; ++$index ) {
			$this->seed_submission(
				'publish',
				array( 'email' => 'none@example.org' ),
				'No match ' . $index
			);
		}
		wp_cache_flush();

		$single_post_selects = 0;
		$single_meta_selects = 0;
		$bulk_post_primes    = 0;
		$bulk_meta_primes    = 0;
		$counter             = static function ( string $sql ) use ( &$single_post_selects, &$single_meta_selects, &$bulk_post_primes, &$bulk_meta_primes, $wpdb ): string {
			if ( 1 === preg_match( '/SELECT \* FROM ' . preg_quote( $wpdb->posts, '/' ) . ' WHERE ID IN \(/i', $sql ) ) {
				++$bulk_post_primes;
			}
			if ( 1 === preg_match( '/SELECT \* FROM ' . preg_quote( $wpdb->posts, '/' ) . ' WHERE ID = /i', $sql ) ) {
				++$single_post_selects;
			}
			if ( 1 === preg_match( '/FROM ' . preg_quote( $wpdb->postmeta, '/' ) . ' WHERE post_id IN \(/i', $sql ) ) {
				++$bulk_meta_primes;
			}
			if ( 1 === preg_match( '/FROM ' . preg_quote( $wpdb->postmeta, '/' ) . ' WHERE post_id = /i', $sql ) ) {
				++$single_meta_selects;
			}
			return $sql;
		};

		add_filter( 'query', $counter );
		try {
			$this->privacy->export_personal_data( 'primed@example.org', 1 );
		} finally {
			remove_filter( 'query', $counter );
		}

		$this->assertGreaterThanOrEqual( 1, $bulk_post_primes + $bulk_meta_primes, 'Batch privacy scan should prime post/meta caches in bulk.' );
		$this->assertSame( 0, $single_post_selects );
		$this->assertSame( 0, $single_meta_selects );
	}

	/**
	 * @param array<string, mixed>      $payload       Stored submission payload.
	 * @param array<string, mixed>|null $final_payload Stored final payload.
	 */
	private function seed_submission( string $status, array $payload, string $content, ?array $final_payload = null ): int {
		$id = (int) self::factory()->post->create(
			array(
				'post_type'    => Submission_Post_Type::POST_TYPE,
				'post_status'  => $status,
				'post_title'   => 'Submission report',
				'post_content' => $content,
			)
		);
		update_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, $payload );
		update_post_meta( $id, Meta_Keys::SUBMISSION_LABELS, array_fill_keys( array_keys( $payload ), 'Field' ) );
		if ( null !== $final_payload ) {
			update_post_meta( $id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, $final_payload );
			update_post_meta( $id, Meta_Keys::SUBMISSION_FINAL_LABELS, array_fill_keys( array_keys( $final_payload ), 'Field' ) );
		}

		return $id;
	}
}
