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

/** Assigns response expiry and permanently erases expired draft aggregates. */
final class Draft_Retention {

	public const CRON_HOOK              = 'pwforms_cleanup_expired_drafts';
	public const LAST_REPORT_OPTION     = 'pwforms_draft_retention_last_report';
	public const EXPIRED_CURSOR_OPTION  = 'pwforms_draft_retention_expired_cursor';
	public const EXPIRED_CEILING_OPTION = 'pwforms_draft_retention_expired_ceiling';
	public const STATE_CREATION_FAILED  = 'creation_failed';

	private const DEFAULT_TTL        = 604800;
	private const DEFAULT_BATCH_SIZE = 50;
	private const LOCK_NAME          = 'pwforms_draft_retention_cleanup';
	private const QUARANTINE_FIELDS  = array(
		'post_status'           => 'draft',
		'post_title'            => '',
		'post_content'          => '',
		'post_excerpt'          => '',
		'post_password'         => '',
		'post_content_filtered' => '',
		'to_ping'               => '',
		'pinged'                => '',
	);

	/** Register scheduling and cleanup hooks. */
	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'ensure_scheduled' ) );
		add_action( self::CRON_HOOK, array( $this, 'cleanup_expired' ) );
	}

	/** Initialize the cron schedule. */
	public static function activate( bool $network_wide = false ): void {
		self::for_each_site( $network_wide, static fn() => ( new self() )->ensure_scheduled() );
	}

	/** Remove only the scheduled job; stored form and response data is preserved. */
	public static function deactivate( bool $network_wide = false ): void {
		self::for_each_site( $network_wide, static fn() => wp_clear_scheduled_hook( self::CRON_HOOK ) );
	}

	/** Ensure exactly one recurring cleanup event while cleanup is enabled. */
	public function ensure_scheduled(): void {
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
		return time() + max( 1, (int) apply_filters( 'pwforms_draft_retention_ttl', self::DEFAULT_TTL ) );
	}

	/**
	 * Return a non-mutating governance inventory in one SQL query.
	 *
	 * @return array{active:int,expired:int,completed:int,revisions:int,status:string}
	 */
	public function preflight(): array {
		global $wpdb;
		$now       = time();
		$post_type = Submission_Post_Type::POST_TYPE;
		$row       = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COUNT(DISTINCT CASE WHEN p.post_status = 'draft' AND e.meta_value REGEXP '^[1-9][0-9]*$' AND CAST(e.meta_value AS DECIMAL(20,0)) > %d THEN p.ID END) AS active,
					COUNT(DISTINCT CASE WHEN p.post_status = 'draft' AND (e.post_id IS NULL OR e.meta_value NOT REGEXP '^[1-9][0-9]*$' OR CAST(e.meta_value AS DECIMAL(20,0)) <= %d) THEN p.ID END) AS expired,
					COUNT(DISTINCT CASE WHEN p.post_status = 'publish' THEN p.ID END) AS completed,
					(SELECT COUNT(*) FROM {$wpdb->posts} r INNER JOIN {$wpdb->posts} rp ON rp.ID = r.post_parent WHERE r.post_type = 'revision' AND rp.post_type = %s) AS revisions
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = %s
				WHERE p.post_type = %s AND p.post_status IN ('draft', 'publish')",
				$now,
				$now,
				$post_type,
				Meta_Keys::EXPIRES_AT,
				$post_type
			),
			'ARRAY_A'
		);
		$row       = is_array( $row ) ? $row : array();

		return array(
			'active'    => (int) ( $row['active'] ?? 0 ),
			'expired'   => (int) ( $row['expired'] ?? 0 ),
			'completed' => (int) ( $row['completed'] ?? 0 ),
			'revisions' => (int) ( $row['revisions'] ?? 0 ),
			'status'    => 'dry-run',
		);
	}

	/** Return a typed authorization error when a draft response has expired or lacks a valid expiry. */
	public function expiry_error( int $response_id ): ?\WP_Error {
		if ( 'draft' !== get_post_status( $response_id ) ) {
			return null;
		}
		$expires_at = $this->read_expiry( $response_id );
		return ( 0 >= $expires_at || $expires_at <= time() )
			? new \WP_Error(
				'pwforms_expired_response',
				__( 'This saved form response has expired. Start again to continue.', 'presswow-forms' ),
				array( 'status' => 403 )
			)
			: null;
	}

	/**
	 * Erase one bounded batch of expired (or missing/invalid-expiry) drafts.
	 *
	 * @return array{status:string,deleted:int,retained:int,skipped:int,inventory:array{active:int,expired:int,completed:int,revisions:int,status:string}}
	 */
	public function cleanup_expired(): array {
		global $wpdb;
		if ( ! $this->cleanup_enabled() ) {
			return $this->finalize_report( 'disabled' );
		}

		$lock_name = self::lock_name();
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock_name ) ) ) {
			return $this->finalize_report( 'locked' );
		}

		$deleted  = 0;
		$skipped  = 0;
		$retained = 0;
		try {
			$inventory = $this->preflight();
			if ( 0 === $inventory['expired'] ) {
				if ( 0 < (int) get_option( self::EXPIRED_CEILING_OPTION, 0 ) ) {
					update_option( self::EXPIRED_CURSOR_OPTION, 0, false );
					delete_option( self::EXPIRED_CEILING_OPTION );
				}
				$retained = $inventory['active'];
			} else {
				foreach ( $this->expired_ids() as $response_id ) {
					try {
						$expires_at    = $this->read_expiry( $response_id );
						$still_expired = 'draft' === get_post_status( $response_id ) && ( 0 >= $expires_at || $expires_at <= time() );
						if ( $still_expired && $this->erase_unaccepted_draft( $response_id ) ) {
							++$deleted;
						} else {
							++$skipped;
						}
					} finally {
						update_option( self::EXPIRED_CURSOR_OPTION, $response_id, false );
					}
				}
				$retained = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'draft'",
						Submission_Post_Type::POST_TYPE
					)
				);
			}
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) );
		}

		return $this->finalize_report( 'completed', $deleted, $retained, $skipped, $inventory );
	}

	/**
	 * Erase one draft through WordPress and reconcile hook/cache exceptions.
	 *
	 * @phpstan-impure
	 */
	public function erase_unaccepted_draft( int $response_id ): bool {
		try {
			wp_delete_post( $response_id, true );
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Reconciled by readback below.
		}
		try {
			clean_post_cache( $response_id );
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Reconciled by readback below.
		}
		return null === get_post( $response_id );
	}

	/** Reconcile a failed draft creation without leaving a usable token. */
	public function discard_failed_creation( int $response_id ): bool {
		if ( $this->erase_unaccepted_draft( $response_id ) ) {
			return true;
		}

		$expires_at = time() - 1;
		if ( get_post( $response_id ) instanceof \WP_Post ) {
			foreach ( array_keys( get_post_meta( $response_id ) ) as $meta_key ) {
				delete_post_meta( $response_id, (string) $meta_key );
			}
			wp_update_post( array( 'ID' => $response_id ) + self::QUARANTINE_FIELDS, true );
			update_post_meta( $response_id, Meta_Keys::RETENTION_STATE, self::STATE_CREATION_FAILED );
			update_post_meta( $response_id, Meta_Keys::EXPIRES_AT, $expires_at );
		}
		if ( $this->quarantine_matches( $response_id, $expires_at ) ) {
			return false;
		}
		if ( $this->erase_unaccepted_draft( $response_id ) ) {
			return true;
		}
		throw new \RuntimeException( 'Failed draft cleanup could not be reconciled.' );
	}

	/** Return the MySQL GET_LOCK identifier scoped to this database and table prefix. */
	public static function lock_name(): string {
		global $wpdb;
		$db_name = defined( 'DB_NAME' ) ? (string) DB_NAME : '';
		$prefix  = isset( $wpdb ) && is_object( $wpdb ) && is_string( $wpdb->prefix ) ? $wpdb->prefix : '';

		return 'pwforms_dr_' . substr( hash( 'sha256', $db_name . "\0" . $prefix . "\0" . self::LOCK_NAME ), 0, 40 );
	}

	private static function for_each_site( bool $network_wide, callable $callback ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			$callback();
			return;
		}
		foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			switch_to_blog( (int) $site_id );
			try {
				$callback();
			} finally {
				restore_current_blog();
			}
		}
	}

	private function read_expiry( int $response_id ): int {
		$raw = (string) get_post_meta( $response_id, Meta_Keys::EXPIRES_AT, true );
		return 1 === preg_match( '/^[1-9][0-9]*$/D', $raw ) ? (int) $raw : 0;
	}

	/** @return array<int, int> */
	private function expired_ids(): array {
		global $wpdb;
		$limit   = min( 500, max( 1, (int) apply_filters( 'pwforms_draft_retention_batch_size', self::DEFAULT_BATCH_SIZE ) ) );
		$cursor  = (int) get_option( self::EXPIRED_CURSOR_OPTION, 0 );
		$ceiling = (int) get_option( self::EXPIRED_CEILING_OPTION, 0 );
		$now     = time();

		if ( 0 >= $ceiling ) {
			$ceiling = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT MAX(p.ID) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = %s WHERE p.post_type = %s AND p.post_status = 'draft' AND (e.post_id IS NULL OR e.meta_value NOT REGEXP '^[1-9][0-9]*$' OR CAST(e.meta_value AS DECIMAL(20,0)) <= %d)",
					Meta_Keys::EXPIRES_AT,
					Submission_Post_Type::POST_TYPE,
					$now
				)
			);
			if ( 0 >= $ceiling ) {
				return array();
			}
			update_option( self::EXPIRED_CEILING_OPTION, $ceiling, false );
		}

		$ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = %s WHERE p.post_type = %s AND p.post_status = 'draft' AND p.ID > %d AND p.ID <= %d AND (e.post_id IS NULL OR e.meta_value NOT REGEXP '^[1-9][0-9]*$' OR CAST(e.meta_value AS DECIMAL(20,0)) <= %d) ORDER BY p.ID ASC LIMIT %d",
					Meta_Keys::EXPIRES_AT,
					Submission_Post_Type::POST_TYPE,
					$cursor,
					$ceiling,
					$now,
					$limit
				)
			)
		);
		if ( array() === $ids ) {
			update_option( self::EXPIRED_CURSOR_OPTION, 0, false );
			delete_option( self::EXPIRED_CEILING_OPTION );
		}
		return $ids;
	}

	private function quarantine_matches( int $response_id, int $expires_at ): bool {
		$post = get_post( $response_id );
		if ( ! $post instanceof \WP_Post || Submission_Post_Type::POST_TYPE !== $post->post_type ) {
			return false;
		}
		foreach ( self::QUARANTINE_FIELDS as $field => $expected ) {
			if ( $post->$field !== $expected ) {
				return false;
			}
		}

		return self::STATE_CREATION_FAILED === get_post_meta( $response_id, Meta_Keys::RETENTION_STATE, true )
			&& (int) get_post_meta( $response_id, Meta_Keys::EXPIRES_AT, true ) === $expires_at
			&& ! metadata_exists( 'post', $response_id, Meta_Keys::TOKEN )
			&& ! metadata_exists( 'post', $response_id, Meta_Keys::SUBMISSION_PAYLOAD );
	}

	private function cleanup_enabled(): bool {
		return (bool) apply_filters( 'pwforms_draft_retention_cleanup_enabled', true );
	}

	/**
	 * @param array{active:int,expired:int,completed:int,revisions:int,status:string}|null $inventory Governance inventory.
	 * @return array{status:string,deleted:int,retained:int,skipped:int,inventory:array{active:int,expired:int,completed:int,revisions:int,status:string}}
	 */
	private function finalize_report( string $status, int $deleted = 0, int $retained = 0, int $skipped = 0, ?array $inventory = null ): array {
		$report = array(
			'status'    => $status,
			'deleted'   => $deleted,
			'retained'  => $retained,
			'skipped'   => $skipped,
			'inventory' => $inventory ?? array(
				'active'    => 0,
				'expired'   => 0,
				'completed' => 0,
				'revisions' => 0,
				'status'    => 'skipped',
			),
		);
		try {
			$persisted = $report + array( 'finished_at' => time() );
			update_option( self::LAST_REPORT_OPTION, $persisted, false );
			do_action( 'pwforms_draft_retention_completed', $persisted );
		} catch ( \Throwable ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Report contains counts/status only and must not change confirmed erasure.
			error_log( 'PressWOW Forms could not persist the draft-retention counts report.' );
		}
		return $report;
	}
}
