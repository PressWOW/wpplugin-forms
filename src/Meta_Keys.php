<?php
/**
 * Plugin meta key constants.
 *
 * @package PressWOW\Forms
 */

declare( strict_types=1 );

namespace PressWOW\Forms;

/**
 * Centralized post meta keys.
 */
final class Meta_Keys {

	public const REDIRECT_URL   = '_pwforms_redirect_url';
	public const LABEL_POSITION = '_pwforms_label_position';
	public const ACTIONS        = '_pwforms_actions';

	public const SUBMISSION_FORM_ID        = '_pwforms_form_id';
	public const SUBMISSION_SOURCE_ID      = '_pwforms_source_id';
	public const SUBMISSION_EMBED_ID       = '_pwforms_embed_key';
	public const SUBMISSION_PAGE_URL       = '_pwforms_page_url';
	public const SUBMISSION_SOURCE_URL     = '_pwforms_source_url';
	public const SUBMISSION_PAGE_TITLE     = '_pwforms_page_title';
	public const SUBMISSION_PAYLOAD        = '_pwforms_payload';
	public const SUBMISSION_LABELS         = '_pwforms_labels';
	public const SUBMISSION_FINAL_PAYLOAD  = '_pwforms_final_payload';
	public const SUBMISSION_FINAL_LABELS   = '_pwforms_final_labels';
	public const SUBMISSION_SUBMITTED_AT   = '_pwforms_submitted_at';
	public const SUBMISSION_LOCALE         = '_pwforms_locale';
	public const SUBMISSION_CLIENT_ID      = '_pwforms_client_id';
	public const SUBMISSION_ACTION_RESULTS = '_pwforms_action_results';

	public const EFFECTIVE_SETTINGS         = '_pwforms_effective_settings';
	public const EFFECTIVE_SETTINGS_VERSION = '_pwforms_effective_settings_version';
	public const RESPONSE_SCHEMA_SNAPSHOT   = '_pwforms_response_schema_snapshot';

	public const TOKEN                      = '_pwforms_token';
	public const STARTED_AT                 = '_pwforms_started_at';
	public const EXPIRES_AT                 = '_pwforms_expires_at';
	public const RETENTION_STATE            = '_pwforms_retention_state';
	public const USER_AGENT                 = '_pwforms_user_agent';
	public const IP_HASH                    = '_pwforms_ip_hash';
	public const SUBMISSION_ATTEMPT_ID      = '_pwforms_attempt_id';
	public const SUBMISSION_PAYLOAD_HASH    = '_pwforms_payload_hash';
	public const SUBMISSION_LIFECYCLE_STATE = '_pwforms_lifecycle_state';
	public const SUBMISSION_PUBLIC_RESPONSE = '_pwforms_public_response';
	public const CURRENT_PAGE               = '_pwforms_current_page';
	public const PAGE_HISTORY               = '_pwforms_page_history';
	public const TOUCHED_FIELDS             = '_pwforms_touched_fields';
}
