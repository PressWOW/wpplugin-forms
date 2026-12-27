<?php
/**
 * Draft lifetime and bounded cleanup policy.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Submission_Post_Type;

/**
 * Assigns response expiry and permanently erases expired draft aggregates.
 */
final class Draft_Retention {

	public const CRON_HOOK                = 'pwforms_cleanup_expired_drafts';
	public const MIGRATION_STARTED_OPTION = 'pwforms_draft_retention_migration_started_at';
	public const LAST_REPORT_OPTION       = 'pwforms_draft_retention_last_report';
	public const LEGACY_CURSOR_OPTION     = 'pwforms_draft_retention_legacy_cursor';
	public const EXPIRED_CURSOR_OPTION    = 'pwforms_draft_retention_expired_cursor';
	public const LEGACY_CEILING_OPTION    = 'pwforms_draft_retention_legacy_ceiling';
	public const EXPIRED_CEILING_OPTION   = 'pwforms_draft_retention_expired_ceiling';
	public const STATE_QUARANTINED        = 'quarantined';
	public const STATE_CREATION_FAILED    = 'creation_failed';

	private const DEFAULT_TTL        = 604800;
	private const DEFAULT_GRACE      = 604800;
	private const DEFAULT_BATCH_SIZE = 50;
	private const LOCK_NAME          = 'pwforms_draft_retention_cleanup';

	/** Register scheduling and cleanup hooks. */
	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'ensure_scheduled' ) );
		add_action( self::CRON_HOOK, array( $this, 'cleanup_expired' ) );
	}

	/** Initialize the one-time migration clock and cron schedule. */
	public static function activate( bool $network_wide = false ): void {
		self::for_each_site(
			$network_wide,
			static function (): void {
				$service = new self();
				$service->migration_started_at();
				$service->ensure_scheduled();
			}
		);
	}

	/** Remove only the scheduled job; stored form and response data is preserved. */
	public static function deactivate( bool $network_wide = false ): void {
		self::for_each_site(
			$network_wide,
			static function (): void {
				wp_clear_scheduled_hook( self::CRON_HOOK );
			}
		);
	}

	/** Run a lifecycle callback in the relevant site contexts. */
	private static function for_each_site( bool $network_wide, callable $callback ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			$callback();
			return;
		}

		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			switch_to_blog( (int) $site_id );
			try {
				$callback();
			} finally {
				restore_current_blog();
			}
		}
	}

	/** Ensure exactly one recurring cleanup event while cleanup is enabled. */
	public function ensure_scheduled(): void {
		$this->migration_started_at();
		if ( ! $this->cleanup_enabled() ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			return;
		}

		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON_HOOK );
		}
	}

	/** Absolute expiry for a newly created draft. */
	public function new_expiry(): int {
		return time() + $this->ttl();
	}

	/**
	 * Return a non-mutating governance inventory.
	 *
	 * @return array{active:int,expired:int,completed:int,revisions:int,quarantined:int,status:string}
	 */
	public function preflight(): array {
		global $wpdb;
		$now       = time();
		$post_type = Submission_Post_Type::POST_TYPE;
		$expiry    = Meta_Keys::EXPIRES_AT;
		$state     = Meta_Keys::RETENTION_STATE;

		$active      = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} e ON e.post_id=p.ID AND e.meta_key=%s WHERE p.post_type=%s AND p.post_status IN ('draft','pending') AND (e.post_id IS NULL OR e.meta_value NOT REGEXP '^[1-9][0-9]*$' OR CAST(e.meta_value AS DECIMAL(20,0)) > %d)",
				$expiry,
				$post_type,
				$now
			)
		);
		$expired     = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} e ON e.post_id=p.ID AND e.meta_key=%s WHERE p.post_type=%s AND p.post_status IN ('draft','pending') AND e.meta_value REGEXP '^[1-9][0-9]*$' AND CAST(e.meta_value AS DECIMAL(20,0)) <= %d",
				$expiry,
				$post_type,
				$now
			)
		);
		$completed   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type=%s AND post_status='publish'", $post_type ) );
		$revisions   = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} r INNER JOIN {$wpdb->posts} p ON p.ID=r.post_parent WHERE r.post_type='revision' AND p.post_type=%s",
				$post_type
			)
		);
		$quarantined = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} s ON s.post_id=p.ID AND s.meta_key=%s AND s.meta_value=%s WHERE p.post_type=%s AND p.post_status IN ('draft','pending')",
				$state,
				self::STATE_QUARANTINED,
				$post_type
			)
		);

		return compact( 'active', 'expired', 'completed', 'revisions', 'quarantined' ) + array( 'status' => 'dry-run' );
	}

	/**
	 * Return a typed authorization error when an existing response has expired.
	 * Legacy drafts are migrated once before the decision is made.
	 */
	public function expiry_error( int $response_id ): ?\WP_Error {
		$status = get_post_status( $response_id );
		if ( ! in_array( $status, array( 'draft', 'pending' ), true ) ) {
			return null;
		}

		$expires_at = $this->ensure_expiry( $response_id );
		if ( 0 >= $expires_at || $expires_at <= time() ) {
			return new \WP_Error(
				'pwforms_expired_response',
				__( 'This saved form response has expired. Start again to continue.', 'presswow-forms' ),
				array( 'status' => 403 )
			);
		}

		return null;
	}

	/**
	 * Backfill a missing legacy expiry and return the authoritative timestamp.
	 */
	public function ensure_expiry( int $response_id ): int {
		$raw_stored = (string) get_post_meta( $response_id, Meta_Keys::EXPIRES_AT, true );
		if ( 1 === preg_match( '/^[1-9][0-9]*$/D', $raw_stored ) ) {
			return (int) $raw_stored;
		}

		$started_at = $this->parse_started_at( (string) get_post_meta( $response_id, Meta_Keys::STARTED_AT, true ) );
		if ( null === $started_at ) {
			$post       = get_post( $response_id );
			$started_at = $post instanceof \WP_Post ? $this->parse_gmt_started_at( (string) $post->post_date_gmt ) : null;
		}
		$grace_end = $this->migration_started_at() + $this->legacy_grace();
		if ( null === $started_at ) {
			update_post_meta( $response_id, Meta_Keys::RETENTION_STATE, self::STATE_QUARANTINED );
			$expires_at = $grace_end;
		} else {
			delete_post_meta( $response_id, Meta_Keys::RETENTION_STATE );
			$expires_at = max( $started_at + $this->ttl(), $grace_end );
		}

		update_post_meta( $response_id, Meta_Keys::EXPIRES_AT, $expires_at );
		$stored = (int) get_post_meta( $response_id, Meta_Keys::EXPIRES_AT, true );
		if ( $stored !== $expires_at ) {
			return 0;
		}
		if ( null === $started_at ) {
			try {
				do_action( 'pwforms_draft_retention_quarantined', $response_id, 'missing_trustworthy_start' );
			} catch ( \Throwable $throwable ) {
				unset( $throwable );
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Counts/IDs only; observer failures cannot reopen expired credentials.
				error_log( sprintf( 'PressWOW Forms quarantined legacy response %d, but a retention observer failed.', $response_id ) );
			}
		}
		return $stored;
	}

	/**
	 * Migrate one bounded legacy batch, then erase one bounded expired batch.
	 *
	 * @return array{status:string,migrated:int,quarantined:int,deleted:int,retained:int,skipped:int,inventory:array{active:int,expired:int,completed:int,revisions:int,quarantined:int,status:string}}
	 */
	public function cleanup_expired(): array {
		$report = array(
			'status'      => 'completed',
			'migrated'    => 0,
			'quarantined' => 0,
			'deleted'     => 0,
			'retained'    => 0,
			'skipped'     => 0,
			'inventory'   => $this->empty_inventory( 'skipped' ),
		);
		if ( ! $this->cleanup_enabled() ) {
			$report['status'] = 'disabled';
			$this->record_report( $report );
			return $report;
		}

		if ( ! $this->acquire_lock() ) {
			$report['status'] = 'locked';
			$this->record_report( $report );
			return $report;
		}

		try {
			$report['inventory'] = $this->preflight();
			foreach ( $this->legacy_ids() as $response_id ) {
				try {
					if ( ! in_array( get_post_status( $response_id ), array( 'draft', 'pending' ), true ) ) {
						++$report['skipped'];
						continue;
					}
					if ( 0 >= $this->ensure_expiry( $response_id ) ) {
						++$report['skipped'];
						continue;
					}
					++$report['migrated'];
					if ( self::STATE_QUARANTINED === get_post_meta( $response_id, Meta_Keys::RETENTION_STATE, true ) ) {
						++$report['quarantined'];
					}
				} finally {
					$this->advance_cursor( self::LEGACY_CURSOR_OPTION, $response_id );
				}
			}

			foreach ( $this->expired_ids() as $response_id ) {
				try {
					$raw_expiry    = (string) get_post_meta( $response_id, Meta_Keys::EXPIRES_AT, true );
					$still_expired = in_array( get_post_status( $response_id ), array( 'draft', 'pending' ), true )
						&& 1 === preg_match( '/^[1-9][0-9]*$/D', $raw_expiry )
						&& (int) $raw_expiry <= time();
					if ( $still_expired && $this->erase_unaccepted_draft( $response_id ) ) {
						++$report['deleted'];
					} else {
						++$report['skipped'];
					}
				} finally {
					$this->advance_cursor( self::EXPIRED_CURSOR_OPTION, $response_id );
				}
			}
			$report['retained'] = $this->active_draft_count();
		} finally {
			$this->release_lock();
		}

		$this->record_report( $report );
		return $report;
	}

	/** @return array<int, int> */
	private function legacy_ids(): array {
		global $wpdb;
		$limit   = $this->batch_size();
		$cursor  = $this->read_int_option( self::LEGACY_CURSOR_OPTION );
		$ceiling = $this->scan_ceiling( self::LEGACY_CEILING_OPTION, true );
		if ( 0 >= $ceiling ) {
			return array();
		}

		$ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					LEFT JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = %s
					WHERE p.post_type = %s AND p.post_status IN ('draft','pending')
					AND p.ID > %d
					AND p.ID <= %d
					AND (e.post_id IS NULL OR e.meta_value NOT REGEXP '^[1-9][0-9]*$')
					ORDER BY p.ID ASC LIMIT %d",
					Meta_Keys::EXPIRES_AT,
					Submission_Post_Type::POST_TYPE,
					$cursor,
					$ceiling,
					$limit
				)
			)
		);
		if ( array() === $ids ) {
			$this->reset_scan_state( self::LEGACY_CURSOR_OPTION, self::LEGACY_CEILING_OPTION );
		}
		return $ids;
	}

	/** @return array<int, int> */
	private function expired_ids(): array {
		global $wpdb;
		$limit   = $this->batch_size();
		$cursor  = $this->read_int_option( self::EXPIRED_CURSOR_OPTION );
		$ceiling = $this->scan_ceiling( self::EXPIRED_CEILING_OPTION, false );
		if ( 0 >= $ceiling ) {
			return array();
		}

		$ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = %s
					WHERE p.post_type = %s AND p.post_status IN ('draft','pending')
					AND p.ID > %d
					AND p.ID <= %d
					AND e.meta_value REGEXP '^[1-9][0-9]*$'
					AND CAST(e.meta_value AS DECIMAL(20,0)) <= %d
					ORDER BY p.ID ASC LIMIT %d",
					Meta_Keys::EXPIRES_AT,
					Submission_Post_Type::POST_TYPE,
					$cursor,
					$ceiling,
					time(),
					$limit
				)
			)
		);
		if ( array() === $ids ) {
			$this->reset_scan_state( self::EXPIRED_CURSOR_OPTION, self::EXPIRED_CEILING_OPTION );
		}
		return $ids;
	}

	/** Freeze one finite scan cycle so later inserts cannot postpone wraparound. */
	private function scan_ceiling( string $option_name, bool $legacy ): int {
		$stored = $this->read_int_option( $option_name );
		if ( 0 < $stored ) {
			return $stored;
		}

		global $wpdb;
		if ( $legacy ) {
			$ceiling = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT MAX(p.ID) FROM {$wpdb->posts} p
					LEFT JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = %s
					WHERE p.post_type = %s AND p.post_status IN ('draft','pending')
					AND (e.post_id IS NULL OR e.meta_value NOT REGEXP '^[1-9][0-9]*$')",
					Meta_Keys::EXPIRES_AT,
					Submission_Post_Type::POST_TYPE
				)
			);
		} else {
			$ceiling = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT MAX(p.ID) FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = %s
					WHERE p.post_type = %s AND p.post_status IN ('draft','pending')
					AND e.meta_value REGEXP '^[1-9][0-9]*$'
					AND CAST(e.meta_value AS DECIMAL(20,0)) <= %d",
					Meta_Keys::EXPIRES_AT,
					Submission_Post_Type::POST_TYPE,
					time()
				)
			);
		}

		if ( 0 < $ceiling ) {
			$this->write_option( $option_name, $ceiling );
		}
		return $ceiling;
	}

	/** Permanently delete one aggregate and reconcile hook/cache exceptions. */
	private function delete_response( int $response_id ): bool {
		try {
			wp_delete_post( $response_id, true );
		} catch ( \Throwable $throwable ) {
			unset( $throwable );
		}
		try {
			clean_post_cache( $response_id );
		} catch ( \Throwable $throwable ) {
			unset( $throwable );
		}
		return null === get_post( $response_id );
	}

	/**
	 * Erase one draft through WordPress.
	 */
	public function erase_unaccepted_draft( int $response_id ): bool {
		return $this->delete_response( $response_id );
	}

	/** Reconcile a failed draft creation without leaving a usable token. */
	public function discard_failed_creation( int $response_id ): bool {
		if ( $this->erase_unaccepted_draft( $response_id ) ) {
			return true;
		}

		$expires_at = time() - 1;
		$post       = get_post( $response_id );
		if ( $post instanceof \WP_Post ) {
			foreach ( array_keys( get_post_meta( $response_id ) ) as $meta_key ) {
				delete_post_meta( $response_id, (string) $meta_key );
			}
			wp_update_post(
				array(
					'ID'                    => $response_id,
					'post_status'           => 'draft',
					'post_title'            => '',
					'post_content'          => '',
					'post_excerpt'          => '',
					'post_password'         => '',
					'post_content_filtered' => '',
					'to_ping'               => '',
					'pinged'                => '',
				),
				true
			);
			update_post_meta( $response_id, Meta_Keys::RETENTION_STATE, self::STATE_CREATION_FAILED );
			update_post_meta( $response_id, Meta_Keys::EXPIRES_AT, $expires_at );
		}
		if ( $this->failed_creation_quarantine_matches( $response_id, $expires_at ) ) {
			return false;
		}
		if ( $this->delete_response( $response_id ) ) {
			return true;
		}
		throw new \RuntimeException( 'Failed draft cleanup could not be reconciled.' );
	}

	private function failed_creation_quarantine_matches( int $response_id, int $expires_at ): bool {
		$post = get_post( $response_id );
		if (
			! $post instanceof \WP_Post
			|| Submission_Post_Type::POST_TYPE !== $post->post_type
			|| 'draft' !== $post->post_status
			|| '' !== $post->post_title
			|| '' !== $post->post_content
			|| '' !== $post->post_excerpt
			|| '' !== $post->post_password
			|| '' !== $post->post_content_filtered
			|| '' !== $post->to_ping
			|| '' !== $post->pinged
		) {
			return false;
		}
		return self::STATE_CREATION_FAILED === get_post_meta( $response_id, Meta_Keys::RETENTION_STATE, true )
			&& (int) get_post_meta( $response_id, Meta_Keys::EXPIRES_AT, true ) === $expires_at
			&& ! metadata_exists( 'post', $response_id, Meta_Keys::TOKEN )
			&& ! metadata_exists( 'post', $response_id, Meta_Keys::SUBMISSION_PAYLOAD );
	}

	private function active_draft_count(): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ('draft','pending')",
				Submission_Post_Type::POST_TYPE
			)
		);
	}

	private function advance_cursor( string $option_name, int $response_id ): void {
		$this->write_option( $option_name, $response_id );
	}

	private function read_int_option( string $option_name, int $default_value = 0 ): int {
		return (int) get_option( $option_name, $default_value );
	}

	private function write_option( string $option_name, mixed $value ): void {
		update_option( $option_name, $value, false );
	}

	private function reset_scan_state( string $cursor_option, string $ceiling_option ): void {
		$this->write_option( $cursor_option, 0 );
		delete_option( $ceiling_option );
	}

	private function parse_started_at( string $value ): ?int {
		return $this->parse_exact_timestamp( $value, wp_timezone() );
	}

	private function parse_gmt_started_at( string $value ): ?int {
		return $this->parse_exact_timestamp( $value, new \DateTimeZone( 'UTC' ) );
	}

	private function parse_exact_timestamp( string $value, \DateTimeZone $timezone ): ?int {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value ) || '0000-00-00 00:00:00' === $value ) {
			return null;
		}

		$date   = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, $timezone );
		$errors = \DateTimeImmutable::getLastErrors();
		if (
			false === $date
			|| ( is_array( $errors ) && ( 0 < $errors['warning_count'] || 0 < $errors['error_count'] ) )
			|| $date->format( 'Y-m-d H:i:s' ) !== $value
		) {
			return null;
		}

		$timestamp = $date->getTimestamp();
		return 0 >= $timestamp ? null : $timestamp;
	}

	private function migration_started_at(): int {
		$started = $this->read_int_option( self::MIGRATION_STARTED_OPTION );
		if ( 0 < $started ) {
			return $started;
		}
		$started = time();
		add_option( self::MIGRATION_STARTED_OPTION, $started, '', false );
		return $this->read_int_option( self::MIGRATION_STARTED_OPTION, $started );
	}

	private function ttl(): int {
		return max( 1, (int) apply_filters( 'pwforms_draft_retention_ttl', self::DEFAULT_TTL ) );
	}

	private function legacy_grace(): int {
		return max( 0, (int) apply_filters( 'pwforms_draft_retention_legacy_grace', self::DEFAULT_GRACE ) );
	}

	private function batch_size(): int {
		return min( 500, max( 1, (int) apply_filters( 'pwforms_draft_retention_batch_size', self::DEFAULT_BATCH_SIZE ) ) );
	}

	private function cleanup_enabled(): bool {
		return (bool) apply_filters( 'pwforms_draft_retention_cleanup_enabled', true );
	}

	/** Return the MySQL GET_LOCK identifier scoped to this database and table prefix. */
	public static function lock_name(): string {
		global $wpdb;

		$db_name = defined( 'DB_NAME' ) ? (string) DB_NAME : '';
		$prefix  = isset( $wpdb ) && is_object( $wpdb ) && is_string( $wpdb->prefix ) ? $wpdb->prefix : '';

		// Stay well under MySQL's 64-character GET_LOCK identifier limit.
		return 'pwforms_dr_' . substr( hash( 'sha256', $db_name . "\0" . $prefix . "\0" . self::LOCK_NAME ), 0, 40 );
	}

	/** @return array{active:int,expired:int,completed:int,revisions:int,quarantined:int,status:string} */
	private function empty_inventory( string $status ): array {
		return array(
			'active'      => 0,
			'expired'     => 0,
			'completed'   => 0,
			'revisions'   => 0,
			'quarantined' => 0,
			'status'      => $status,
		);
	}

	private function acquire_lock(): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', self::lock_name() ) );
	}

	private function release_lock(): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name() ) );
	}

	/** @param array<string, mixed> $report Counts and status only. */
	private function record_report( array $report ): void {
		try {
			$report['finished_at'] = time();
			$this->write_option( self::LAST_REPORT_OPTION, $report );
			do_action( 'pwforms_draft_retention_completed', $report );
		} catch ( \Throwable $throwable ) {
			unset( $throwable );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Report contains counts/status only and must not change confirmed erasure.
			error_log( 'PressWOW Forms could not persist the draft-retention counts report.' );
		}
	}
}
