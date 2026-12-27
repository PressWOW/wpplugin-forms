<?php
/**
 * Atomic embed-placement snapshot integration tests.
 *
 * @package PressWOW\Forms\Tests
 */

declare( strict_types=1 );

use PressWOW\Forms\Meta_Keys;
use PressWOW\Forms\PostTypes\Form_Post_Type;
use PressWOW\Forms\Services\Email_Service;
use PressWOW\Forms\Services\Embed_Settings_Resolver;
use PressWOW\Forms\Services\Field_Page_Validator;
use PressWOW\Forms\Services\Form_Schema_Parser;
use PressWOW\Forms\Services\Response_Service;
use PressWOW\Forms\Services\Submission_Service;

final class EmbedPlacementSnapshotIntegrationTest extends WP_UnitTestCase {
	private const EMBED_ID = '90000000-0000-4000-8000-000000000001';

	/** @var array<int, mixed> */
	private array $recipients = array();

	public function set_up(): void {
		parent::set_up();
		add_filter(
			'pre_wp_mail',
			function ( $short_circuit, array $attributes ) {
				unset( $short_circuit );
				$this->recipients = array_merge( $this->recipients, (array) $attributes['to'] );
				return true;
			},
			10,
			2
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_wp_mail' );
		parent::tear_down();
	}

	public function test_direct_submit_uses_one_placement_snapshot_when_host_changes_after_resolution(): void {
		$form_id  = $this->create_form();
		$host_id  = $this->create_host( $form_id, 'snapshot-a@example.org', '/thanks-a/' );
		$resolver = $this->mutating_resolver( $host_id, $form_id );
		$service  = new Submission_Service(
			new Form_Schema_Parser(),
			new Email_Service(),
			embed_resolver: $resolver
		);

		$result = $service->submit(
			$form_id,
			array( 'name' => 'Ada' ),
			'https://browser.example/form/',
			$host_id,
			self::EMBED_ID
		);

		$this->assertIsArray( $result );
		$this->assertSame( '/thanks-a/', $result['redirect_url'] );
		$this->assertContains( 'snapshot-a@example.org', $this->recipients );
		$this->assertNotContains( 'snapshot-b@example.org', $this->recipients );
	}

	public function test_draft_create_freezes_provenance_and_actions_from_one_placement_snapshot(): void {
		$form_id    = $this->create_form();
		$host_id    = $this->create_host( $form_id, 'snapshot-a@example.org', '/thanks-a/' );
		$resolver   = $this->mutating_resolver( $host_id, $form_id );
		$parser     = new Form_Schema_Parser();
		$email      = new Email_Service();
		$submission = new Submission_Service( $parser, $email, embed_resolver: $resolver );
		$service    = new Response_Service(
			$email,
			$submission,
			$parser,
			new Field_Page_Validator( $submission ),
			embed_resolver: $resolver
		);

		$draft    = $service->create_draft( $form_id, 'https://browser.example/form/', '', '', $host_id, self::EMBED_ID );
		$draft_id = (int) $draft['response_id'];
		$settings = get_post_meta( $draft_id, Meta_Keys::EFFECTIVE_SETTINGS, true );

		$this->assertSame( $host_id, (int) get_post_meta( $draft_id, Meta_Keys::SUBMISSION_SOURCE_ID, true ) );
		$this->assertSame( 'Snapshot host', get_post_meta( $draft_id, Meta_Keys::SUBMISSION_PAGE_TITLE, true ) );
		$this->assertSame( '/thanks-a/', $settings['redirect_url'] );
		$this->assertSame( 'snapshot-a@example.org', $settings['actions'][0]['settings']['to'] );
	}

	private function mutating_resolver( int $host_id, int $form_id ): Embed_Settings_Resolver {
		$mutated = false;
		return new Embed_Settings_Resolver(
			snapshot_observer: function () use ( &$mutated, $host_id, $form_id ): void {
				if ( $mutated ) {
					return;
				}
				$mutated = true;
				wp_update_post(
					array(
						'ID'           => $host_id,
						'post_title'   => 'Mutated host',
						'post_content' => serialize_block( $this->embed_block( $form_id, 'snapshot-b@example.org', '/thanks-b/' ) ),
					)
				);
			}
		);
	}

	private function create_form(): int {
		return self::factory()->post->create(
			array(
				'post_type'    => Form_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Snapshot form',
				'post_content' => '<!-- wp:pwforms/textfield {"fieldKey":"name","label":"Name"} /-->',
			)
		);
	}

	private function create_host( int $form_id, string $recipient, string $redirect ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Snapshot host',
				'post_content' => serialize_block( $this->embed_block( $form_id, $recipient, $redirect ) ),
			)
		);
	}

	/** @return array<string, mixed> */
	private function embed_block( int $form_id, string $recipient, string $redirect ): array {
		return array(
			'blockName'    => 'pwforms/form',
			'attrs'        => array(
				'formId'           => $form_id,
				'embedId'          => self::EMBED_ID,
				'overrideActions'  => true,
				'overrideRedirect' => true,
				'redirectUrl'      => $redirect,
				'actions'          => array(
					array(
						'id'          => '90000000-0000-4000-8000-000000000010',
						'type'        => 'email',
						'requirement' => '',
						'settings'    => array( 'to' => $recipient ),
					),
				),
			),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}
}
