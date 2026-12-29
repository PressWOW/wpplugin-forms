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
 */
final class Akismet_Service {

	/** @var list<string> Explicit allowlist of non-credential request metadata forwarded to Akismet. */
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

	private const CONTENT_FIELDS = array(
		'name'    => 'Name',
		'email'   => 'Email',
		'phone'   => 'Phone',
		'company' => 'Company',
		'message' => 'Message',
	);

	public function __construct( private Client_IP $client_ip ) {}

	/** Whether Akismet is available and configured. */
	public function is_available(): bool {
		return class_exists( 'Akismet' ) && ! empty( \Akismet::get_api_key() );
	}

	/**
	 * Check whether a submission is spam.
	 *
	 * @param array<string, string> $contact_data Contact info (name, email, phone, ...).
	 * @param array<string, string> $context      Context (ip_address, user_agent, referrer, permalink).
	 */
	public function is_spam( array $contact_data, array $context = array() ): bool {
		if ( ! $this->is_available() ) {
			return false;
		}

		$query    = http_build_query(
			array_filter(
				$this->build_akismet_data( $contact_data, $context ),
				static fn( mixed $value ): bool => is_string( $value ) || is_numeric( $value )
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
		$response = \Akismet::http_post( $query, 'comment-check' );

		return is_array( $response ) && isset( $response[1] ) && 'true' === trim( $response[1] );
	}

	/**
	 * Build the Akismet request data.
	 *
	 * @param array<string, string> $contact_data Contact info.
	 * @param array<string, string> $context      Context.
	 * @return array<string, mixed>
	 */
	private function build_akismet_data( array $contact_data, array $context ): array {
		$server = array();
		foreach ( self::ALLOWED_SERVER_KEYS as $key ) {
			if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ) {
				$server[ $key ] = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
			}
		}

		$content_parts = array();
		foreach ( self::CONTENT_FIELDS as $field => $label ) {
			if ( ! empty( $contact_data[ $field ] ) ) {
				$content_parts[] = $label . ': ' . $contact_data[ $field ];
			}
		}

		$data = array(
			'blog'                 => get_option( 'home' ),
			'blog_lang'            => get_locale(),
			'blog_charset'         => get_option( 'blog_charset' ),
			'user_ip'              => $context['ip_address'] ?? $this->client_ip->get(),
			'user_agent'           => $context['user_agent'] ?? $server['HTTP_USER_AGENT'] ?? '',
			'referrer'             => $context['referrer'] ?? $server['HTTP_REFERER'] ?? '',
			'permalink'            => $context['permalink'] ?? get_home_url(),
			'comment_type'         => 'contact-form',
			'comment_author'       => $contact_data['name'] ?? '',
			'comment_author_email' => $contact_data['email'] ?? '',
			'comment_author_url'   => '',
			'comment_content'      => implode( "\n", $content_parts ),
		) + $server;

		/**
		 * Filter the Akismet request data before it is sent.
		 *
		 * @param array<string, mixed>  $data         Akismet data array.
		 * @param array<string, string> $contact_data Original contact data.
		 * @param array<string, string> $context      Additional context.
		 */
		return apply_filters( 'pwforms_akismet_data', $data, $contact_data, $context );
	}
}
