<?php
/**
 * WordPress personal data export and GDPR erasure integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Submission_Post_Type;
use PressWOW\Forms\Services\Submission_Privacy;

/** @covers \PressWOW\Forms\Services\Submission_Privacy */
final class SubmissionPrivacyIntegrationTest extends Integration_Test_Case {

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

	public function test_registers_standard_wordpress_privacy_callbacks_only(): void {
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

	public function test_export_matches_payload_and_final_payload_with_exact_address_boundaries(): void {
		$match_primary = $this->seed_submission(
			'publish',
			array( 'email' => 'Alice@Example.com', 'nested' => array( 'Contact (alice@example.com), please.' ) ),
			'<!-- wp:paragraph --><p>Email: Alice@Example.com</p><!-- /wp:paragraph -->'
		);
		$match_final   = $this->seed_submission(
			'private',
			array( 'email' => 'initial@example.com' ),
			'Final: alice@example.com',
			array( 'email' => 'alice@example.com' )
		);
		// Must not match substrings or content-only occurrences.
		$this->seed_submission(
			'publish',
			array( 'leading' => 'other-alice@example.com', 'trailing' => 'alice@example.com.uk' ),
			'Contains alice@example.com in content only'
		);

		$result = $this->privacy->export_personal_data( ' ALICE@example.com ', 1 );
		$ids    = wp_list_pluck( $result['data'], 'item_id' );

		$this->assertTrue( $result['done'] );
		$this->assertSame( array( 'pwforms-submission-' . $match_primary, 'pwforms-submission-' . $match_final ), $ids );
		$this->assertSame( 'Email: Alice@Example.com', $result['data'][0]['data'][0]['value'] );
		$this->assertStringNotContainsString( '<!--', $result['data'][0]['data'][0]['value'] );
	}

	public function test_gdpr_erasure_completeness_across_statuses_nested_slashed_values_and_subsequent_export(): void {
		$statuses = array( 'publish', 'draft', 'private', 'trash' );
		$slashed  = 'C:\\Users\\Alice "quote" alice@example.com \\u00fc';
		$ids      = array();

		foreach ( $statuses as $status ) {
			$ids[ $status ] = $this->seed_submission(
				$status,
				array(
					'email'   => 'Alice@Example.com',
					'note'    => 'Keep other-alice@example.com and alice@example.com.uk; erase alice@example.com (ok)',
					'nested'  => array( 'deep' => array( 'ALICE@EXAMPLE.COM', $slashed ) ),
				),
				'Email: Alice@Example.com; keep other-alice@example.com; path: ' . $slashed,
				array(
					'email'  => 'alice@example.com',
					'nested' => array( $slashed ),
				)
			);
		}
		$content_only = $this->seed_submission( 'publish', array( 'email' => 'other@example.com' ), 'Mention alice@example.com' );

		$result = $this->privacy->erase_personal_data( 'alice@example.com', 1 );

		$this->assertTrue( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertSame( array(), $result['messages'] );
		$this->assertTrue( $result['done'] );

		$expected_slashed = 'C:\\Users\\Alice "quote" xxxxx@deleted \\u00fc';
		foreach ( $ids as $status => $id ) {
			$payload = get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true );
			$final   = get_post_meta( $id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, true );
			$content = (string) get_post_field( 'post_content', $id );

			$this->assertSame( $status, get_post_status( $id ), 'Erasure must preserve record status.' );
			$this->assertSame( 'xxxxx@deleted', $payload['email'] );
			$this->assertSame( 'Keep other-alice@example.com and alice@example.com.uk; erase xxxxx@deleted (ok)', $payload['note'] );
			$this->assertSame( array( 'deep' => array( 'xxxxx@deleted', $expected_slashed ) ), $payload['nested'] );
			$this->assertSame( 'xxxxx@deleted', $final['email'] );
			$this->assertSame( array( $expected_slashed ), $final['nested'] );
			$this->assertStringContainsString( 'Email: xxxxx@deleted; keep other-alice@example.com; path: ' . $expected_slashed, $content );
		}

		// Post content alone must not trigger erasure.
		$this->assertSame( 'Mention alice@example.com', (string) get_post_field( 'post_content', $content_only ) );

		// Subsequent export must return 0 items for the erased email.
		$after_export = $this->privacy->export_personal_data( 'alice@example.com', 1 );
		$this->assertSame( array(), $after_export['data'] );
		$this->assertTrue( $after_export['done'] );
	}

	public function test_export_and_erasure_paginate_all_primary_statuses_without_revisions(): void {
		$statuses = array( 'draft', 'publish', 'private', 'trash' );
		$expected = array();
		for ( $i = 0; $i < Submission_Privacy::BATCH_SIZE + 3; ++$i ) {
			$expected[] = $this->seed_submission( $statuses[ $i % count( $statuses ) ], array( 'email' => 'paged@example.org' ), 'Report ' . $i );
		}
		$revision = (int) self::factory()->post->create( array( 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => $expected[0] ) );
		update_post_meta( $revision, Meta_Keys::SUBMISSION_PAYLOAD, array( 'email' => 'paged@example.org' ) );

		$exp1 = $this->privacy->export_personal_data( 'paged@example.org', 1 );
		$exp2 = $this->privacy->export_personal_data( 'paged@example.org', 2 );
		$ids  = array_merge( wp_list_pluck( $exp1['data'], 'item_id' ), wp_list_pluck( $exp2['data'], 'item_id' ) );
		$this->assertFalse( $exp1['done'] );
		$this->assertTrue( $exp2['done'] );
		$this->assertCount( count( $expected ), array_unique( $ids ) );
		$this->assertNotContains( 'pwforms-submission-' . $revision, $ids );

		$er1 = $this->privacy->erase_personal_data( 'paged@example.org', 1 );
		$er2 = $this->privacy->erase_personal_data( 'paged@example.org', 2 );
		$this->assertFalse( $er1['done'] );
		$this->assertTrue( $er2['done'] );
		foreach ( $expected as $id ) {
			$this->assertSame( 'xxxxx@deleted', get_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, true )['email'] );
		}
	}

	public function test_partial_failures_and_invalid_emails_are_reported_cleanly(): void {
		$failed = $this->seed_submission( 'publish', array( 'email' => 'fail@example.org' ), 'Email: fail@example.org' );
		$later  = $this->seed_submission( 'publish', array( 'email' => 'fail@example.org' ), 'Email: fail@example.org' );
		$block  = static fn( mixed $check, int $id, string $key ): mixed => $failed === $id && Meta_Keys::SUBMISSION_PAYLOAD === $key ? false : $check;
		add_filter( 'update_post_metadata', $block, 10, 3 );
		try {
			$res = $this->privacy->erase_personal_data( 'fail@example.org', 1 );
		} finally {
			remove_filter( 'update_post_metadata', $block, 10 );
		}
		$this->assertTrue( $res['items_removed'] );
		$this->assertTrue( $res['items_retained'] );
		$this->assertCount( 1, $res['messages'] );
		$this->assertSame( 'fail@example.org', get_post_meta( $failed, Meta_Keys::SUBMISSION_PAYLOAD, true )['email'] );
		$this->assertSame( 'xxxxx@deleted', get_post_meta( $later, Meta_Keys::SUBMISSION_PAYLOAD, true )['email'] );

		// Post content failure reported after metadata update.
		$cf_id    = $this->seed_submission( 'publish', array( 'email' => 'cf@example.org' ), 'Email: cf@example.org' );
		$original = (string) get_post_field( 'post_content', $cf_id );
		$block_c  = static function ( array $data, array $postarr ) use ( $cf_id, $original ): array {
			if ( (int) ( $postarr['ID'] ?? 0 ) === $cf_id ) {
				$data['post_content'] = $original;
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $block_c, 10, 2 );
		try {
			$cf = $this->privacy->erase_personal_data( 'cf@example.org', 1 );
		} finally {
			remove_filter( 'wp_insert_post_data', $block_c, 10 );
		}
		$this->assertTrue( $cf['items_removed'] );
		$this->assertTrue( $cf['items_retained'] );

		$this->assertSame( array( 'data' => array(), 'done' => true ), $this->privacy->export_personal_data( 'not an email', 1 ) );
		$this->assertSame( array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true ), $this->privacy->erase_personal_data( 'not an email', 1 ) );
	}

	public function test_n_plus_one_query_budget_guard_for_batch_export_and_erasure(): void {
		global $wpdb;

		for ( $i = 0; $i < 15; ++$i ) {
			$email = $i < 8 ? 'budget@example.org' : 'other-' . $i . '@example.org';
			$this->seed_submission( 'publish', array( 'email' => $email ), 'Contact: ' . $email );
		}

		// Measure export over 15 submissions (8 matching + 7 non-matching) from a cold cache.
		wp_cache_flush();
		$export_run = $this->count_db_queries( fn(): array => $this->privacy->export_personal_data( 'budget@example.org', 1 ) );
		$this->assertCount( 8, $export_run['result']['data'] );
		$this->assert_bounded_primed_reads( $export_run['queries'], $wpdb, 'export' );
		$this->assertLessThanOrEqual( 8, $export_run['count'], 'Batch export read queries must stay constant and not scale per submission.' );

		// Measure erasure over the same 15 submissions from a cold cache: reads stay primed; only the 8 modified posts incur post-write readback verification.
		wp_cache_flush();
		$erase_run = $this->count_db_queries( fn(): array => $this->privacy->erase_personal_data( 'budget@example.org', 1 ) );
		$this->assertTrue( $erase_run['result']['items_removed'] );
		$this->assertFalse( $erase_run['result']['items_retained'] );
		$this->assert_bounded_primed_reads( $erase_run['queries'], $wpdb, 'erase', 8 );
	}

	/** @param list<string> $queries */
	private function assert_bounded_primed_reads( array $queries, wpdb $wpdb, string $phase, int $max_single_reads = 0 ): void {
		$bulk_primes   = 0;
		$single_select = 0;
		foreach ( $queries as $sql ) {
			if (
				1 === preg_match( '/FROM ' . preg_quote( $wpdb->posts, '/' ) . ' WHERE ID IN \(/i', $sql )
				|| 1 === preg_match( '/FROM ' . preg_quote( $wpdb->postmeta, '/' ) . ' WHERE post_id IN \(/i', $sql )
			) {
				++$bulk_primes;
			}
			if (
				1 === preg_match( '/SELECT \* FROM ' . preg_quote( $wpdb->posts, '/' ) . ' WHERE ID = /i', $sql )
				|| 1 === preg_match( '/FROM ' . preg_quote( $wpdb->postmeta, '/' ) . ' WHERE post_id = /i', $sql )
			) {
				++$single_select;
			}
		}

		$this->assertGreaterThanOrEqual( 1, $bulk_primes, "Batch {$phase} must bulk-prime post/meta caches." );
		$this->assertLessThanOrEqual( $max_single_reads, $single_select, "Batch {$phase} must not execute per-submission N+1 SELECTs." );
	}

	/** @param array<string, mixed> $payload @param array<string, mixed>|null $final_payload */
	private function seed_submission( string $status, array $payload, string $content, ?array $final_payload = null ): int {
		$id = (int) self::factory()->post->create(
			array(
				'post_type'    => Submission_Post_Type::POST_TYPE,
				'post_status'  => $status,
				'post_title'   => 'Submission report',
				'post_content' => wp_slash( $content ),
			)
		);
		update_post_meta( $id, Meta_Keys::SUBMISSION_PAYLOAD, wp_slash( $payload ) );
		update_post_meta( $id, Meta_Keys::SUBMISSION_LABELS, array_fill_keys( array_keys( $payload ), 'Field' ) );
		if ( null !== $final_payload ) {
			update_post_meta( $id, Meta_Keys::SUBMISSION_FINAL_PAYLOAD, wp_slash( $final_payload ) );
			update_post_meta( $id, Meta_Keys::SUBMISSION_FINAL_LABELS, array_fill_keys( array_keys( $final_payload ), 'Field' ) );
		}
		return $id;
	}
}
