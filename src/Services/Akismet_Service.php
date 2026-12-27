<?php
/**
 * Akismet spam-checking service.
 *
 * @package PressWOW\Forms\Services
 */

declare( strict_types=1 );

namespace PressWOW\Forms\Services;

/**
 * Spam checking via the optional Akismet plugin.
 *
 * Adapted from presswow-questionnaire Akismet_Service. Differences: depends on
 * Client_IP instead of GeoIP_Service; the filter is renamed pwforms_akismet_data;
 * comment_type stays 'contact-form'. Never hard-requires Akismet — every call
 * path is guarded by class_exists( 'Akismet' ) in is_available().
 */
final class Akismet_Service {

	/**
	 * Explicit allowlist of non-credential request metadata forwarded to Akismet.
	 *
	 * @var list<string>
	 */
	private const ALLOWED_SERVER_KEYS = array(
		'HTTP_HOST',
		'HTTP_USER_AGENT',
		'HTTP_REFERER',
		'HTTP_ACCEPT',
		'HTTP_ACCEPT_LANGUAGE',
		'HTTP_ACCEPT_ENCODING',
		'HTTP_ORIGIN',
		'HTTP_SEC_CH_UA',
		'HTTP_SEC_CH_UA_MOBILE',
		'HTTP_SEC_CH_UA_PLATFORM',
		'HTTP_SEC_FETCH_DEST',
		'HTTP_SEC_FETCH_MODE',
		'HTTP_SEC_FETCH_SITE',
		'REMOTE_ADDR',
		'REMOTE_PORT',
		'REQUEST_METHOD',
		'SERVER_PROTOCOL',
	);

	/**
	 * Constructor.
	 *
	 * @param Client_IP $client_ip Client IP resolver.
	 */
	public function __construct(
		private Client_IP $client_ip
	) {}

	/**
	 * Whether Akismet is available and configured.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		if ( ! class_exists( 'Akismet' ) ) {
			return false;
		}

		$api_key = \Akismet::get_api_key();

		return ! empty( $api_key );
	}

	/**
	 * Check whether a submission is spam.
	 *
	 * @param array<string, string> $contact_data Contact info (name, email, phone, ...).
	 * @param array<string, string> $context      Context (ip_address, user_agent, referrer, permalink).
	 * @return bool True if spam, false if ham or on any error.
	 */
	public function is_spam( array $contact_data, array $context = array() ): bool {
		if ( ! $this->is_available() ) {
			return false;
		}

		$akismet_data = $this->build_akismet_data( $contact_data, $context );
		$response     = \Akismet::http_post( $this->build_query_string( $akismet_data ), 'comment-check' );

		if ( ! is_array( $response ) || ! isset( $response[1] ) ) {
			// On transport error, let the submission through (fail open).
			return false;
		}

		return 'true' === trim( $response[1] );
	}

	/**
	 * Build the Akismet request data.
	 *
	 * @param array<string, string> $contact_data Contact info.
	 * @param array<string, string> $context      Context.
	 * @return array<string, mixed>
	 */
	private function build_akismet_data( array $contact_data, array $context ): array {
		$data = array(
			'blog'                 => get_option( 'home' ),
			'blog_lang'            => get_locale(),
			'blog_charset'         => get_option( 'blog_charset' ),
			'user_ip'              => $context['ip_address'] ?? $this->client_ip->get(),
			'user_agent'           => $context['user_agent'] ?? ( isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '' ),
			'referrer'             => $context['referrer'] ?? ( isset( $_SERVER['HTTP_REFERER'] ) && is_string( $_SERVER['HTTP_REFERER'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '' ),
			'permalink'            => $context['permalink'] ?? get_home_url(),
			'comment_type'         => 'contact-form',
			'comment_author'       => $contact_data['name'] ?? '',
			'comment_author_email' => $contact_data['email'] ?? '',
			'comment_author_url'   => '',
		);

		$field_labels = array(
			'name'    => 'Name',
			'email'   => 'Email',
			'phone'   => 'Phone',
			'company' => 'Company',
			'message' => 'Message',
		);

		$content_parts = array();
		foreach ( $field_labels as $field => $label ) {
			if ( ! empty( $contact_data[ $field ] ) ) {
				$content_parts[] = sprintf( '%s: %s', $label, $contact_data[ $field ] );
			}
		}

		$data['comment_content'] = implode( "\n", $content_parts );

		foreach ( self::ALLOWED_SERVER_KEYS as $key ) {
			if ( ! isset( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) {
				continue;
			}

			$data[ $key ] = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
		}

		/**
		 * Filter the Akismet request data before it is sent.
		 *
		 * @param array<string, mixed>  $data         Akismet data array.
		 * @param array<string, string> $contact_data Original contact data.
		 * @param array<string, string> $context      Additional context.
		 */
		return apply_filters( 'pwforms_akismet_data', $data, $contact_data, $context );
	}

	/**
	 * Build the Akismet query string.
	 *
	 * @param array<string, mixed> $data Data array.
	 * @return string
	 */
	private function build_query_string( array $data ): string {
		$filtered = array_filter(
			$data,
			static fn( $value ) => is_string( $value ) || is_numeric( $value )
		);

		return http_build_query( $filtered, '', '&', PHP_QUERY_RFC3986 );
	}
}
