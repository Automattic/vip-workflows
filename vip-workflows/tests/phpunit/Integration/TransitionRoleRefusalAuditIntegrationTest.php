<?php
/**
 * Integration coverage: a transition refused for the user's role is audited.
 *
 * A move blocked by a required tool or a missing required field has always
 * written a `transition_blocked` row. A move refused because the user's role is
 * not one the transition allows wrote nothing, and for an approval workflow
 * that is the refusal worth having on record: someone outside the approving
 * role tried to take the approval.
 *
 * Driven through REST and the transition-post ability against real WordPress,
 * so the roles and capabilities are core's own and the rows are the ones the
 * Audit Log reads.
 *
 * @package VIPWorkflows\Tests\Integration
 */

declare( strict_types=1 );

namespace VIPWorkflows\Tests\Integration;

use VIPWorkflows\Database\Schema;
use VIPWorkflows\Sequences\SequenceRepository;
use VIPWorkflows\Workflow\StatusManager;

require_once dirname( __DIR__, 3 ) . '/includes/abilities/tools/helpers.php';
require_once dirname( __DIR__, 3 ) . '/includes/abilities/tools/transition-post.php';

/**
 * Real-WordPress tests for the role-refusal audit event.
 */
class TransitionRoleRefusalAuditIntegrationTest extends TestCase
{
	/**
	 * Sequence ID.
	 *
	 * @var int
	 */
	private int $sequence_id;

	/**
	 * An author: can edit and publish their own posts, and is not an editor.
	 *
	 * @var int
	 */
	private int $author_id;

	public function set_up(): void
	{
		parent::set_up();

		$this->author_id = (int) self::factory()->user->create( array( 'role' => 'author' ) );

		// Legal sign-off: only editors may approve. Every stage but the last
		// sits on the draft side, so the role rule is the only thing between an
		// author and the approval.
		$this->sequence_id = (int) ( new SequenceRepository() )->create(
			'Legal Sign-off Flow',
			'legal-sign-off-flow',
			'',
			array(
				'post_types' => array( 'post' ),
				'statuses'   => array(
					array(
						'key'         => 'legal',
						'label'       => 'Legal review',
						'status'      => 'draft',
						'transitions' => array(
							array(
								'to'            => 'approved',
								'label'         => 'Approve',
								'allowed_roles' => array( 'editor' ),
							),
						),
					),
					array(
						'key'         => 'approved',
						'label'       => 'Approved',
						'status'      => 'draft',
						'transitions' => array(
							array(
								'to'    => 'live',
								'label' => 'Publish',
							),
						),
					),
					array(
						'key'         => 'live',
						'label'       => 'Live',
						'status'      => 'publish',
						'transitions' => array(),
					),
				),
			),
			self::factory()->user->create( array( 'role' => 'administrator' ) )
		);
	}

	/**
	 * A draft post at the given stage.
	 *
	 * @param  int    $author_id Post author.
	 * @param  string $stage     Stage key.
	 * @return int Post ID.
	 */
	private function make_post( int $author_id, string $stage = 'legal' ): int
	{
		$post_id = (int) self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $author_id,
			)
		);

		update_post_meta( $post_id, StatusManager::SEQUENCE_META_KEY, $this->sequence_id );
		update_post_meta( $post_id, StatusManager::STAGE_META_KEY, $stage );

		return $post_id;
	}

	/**
	 * Ask REST to move the post as the given user.
	 *
	 * @param  int    $post_id   Post ID.
	 * @param  int    $user_id   User to ask as.
	 * @param  string $to_status Destination stage.
	 * @return \WP_REST_Response
	 */
	private function transition_as( int $post_id, int $user_id, string $to_status ): \WP_REST_Response
	{
		wp_set_current_user( $user_id );

		$request = new \WP_REST_Request( 'POST', "/vip-workflows/v1/workflow/post/{$post_id}/transition" );
		$request->set_param( 'to_status', $to_status );

		return rest_do_request( $request );
	}

	/**
	 * The blocked-transition rows the post has, oldest first.
	 *
	 * @param  int $post_id Post ID.
	 * @return array[] Each row's actor and decoded data.
	 */
	private function blocked_rows( int $post_id ): array
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT actor_id, actor_type, event_data FROM %i WHERE post_id = %d AND event_type = %s ORDER BY id ASC', Schema::get_table_name( 'workflows_events' ), $post_id, 'transition_blocked' ), ARRAY_A );

		return array_map(
			static fn( array $row ): array => array(
				'actor_id'   => (int) $row['actor_id'],
				'actor_type' => (string) $row['actor_type'],
				'data'       => (array) json_decode( (string) $row['event_data'], true ),
			),
			$rows
		);
	}

	/**
	 * The refusal is recorded once, with who tried, what they tried, the roles
	 * they hold and the roles the move allows. The move is still refused.
	 */
	public function test_a_move_refused_for_the_users_role_is_recorded(): void
	{
		$post_id = $this->make_post( $this->author_id );

		$response = $this->transition_as( $post_id, $this->author_id, 'approved' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'forbidden_transition', $response->get_data()['code'] );
		$this->assertSame( 'legal', get_post_meta( $post_id, StatusManager::STAGE_META_KEY, true ), 'The post did not move.' );

		$rows = $this->blocked_rows( $post_id );
		$this->assertCount( 1, $rows );
		$this->assertSame( $this->author_id, $rows[0]['actor_id'] );
		$this->assertSame( 'user', $rows[0]['actor_type'] );

		$data = $rows[0]['data'];
		$this->assertSame( 'forbidden_transition', $data['code'] );
		$this->assertSame( 'legal', $data['from_status'] );
		$this->assertSame( 'approved', $data['to_status'] );
		$this->assertSame( 'Legal review', $data['from_label'] );
		$this->assertSame( 'Approved', $data['to_label'] );
		$this->assertSame( array( 'author' ), $data['actor_roles'] );
		$this->assertSame( array( 'editor' ), $data['allowed_roles'] );
		// The names as they read when it happened, so a role renamed or removed
		// later does not rewrite the record.
		$this->assertSame(
			array(
				'author' => 'Author',
				'editor' => 'Editor',
			),
			$data['role_names']
		);
		$this->assertSame( 'Sorry, you are not allowed to make this transition.', $data['reason'] );
	}

	/**
	 * The same refusal through the transition-post ability, which is how an
	 * agent or an MCP client asks for a move.
	 */
	public function test_the_refusal_is_recorded_through_the_ability_too(): void
	{
		$post_id = $this->make_post( $this->author_id );
		wp_set_current_user( $this->author_id );

		$result = \VIPWorkflows\Abilities\Tools\execute_transition_post(
			array(
				'post_id'   => $post_id,
				'to_status' => 'approved',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'forbidden_transition', $result->get_error_code() );

		$rows = $this->blocked_rows( $post_id );
		$this->assertCount( 1, $rows );
		$this->assertSame( $this->author_id, $rows[0]['actor_id'] );
		$this->assertSame( 'forbidden_transition', $rows[0]['data']['code'] );
	}

	/**
	 * Each attempt is its own row: three tries are three rows.
	 */
	public function test_each_refused_attempt_is_its_own_row(): void
	{
		$post_id = $this->make_post( $this->author_id );

		$this->transition_as( $post_id, $this->author_id, 'approved' );
		$this->transition_as( $post_id, $this->author_id, 'approved' );
		$this->transition_as( $post_id, $this->author_id, 'approved' );

		$this->assertCount( 3, $this->blocked_rows( $post_id ) );
	}

	/**
	 * A person the role rule lets through is not refused, so nothing is
	 * recorded as blocked: an allowed role, and a workflow override role.
	 *
	 * @dataProvider roles_that_are_not_refused
	 * @param string $role The mover's role.
	 */
	public function test_a_move_that_is_not_refused_records_no_refusal( string $role ): void
	{
		$post_id = $this->make_post( $this->author_id );
		$mover   = (int) self::factory()->user->create( array( 'role' => $role ) );

		$response = $this->transition_as( $post_id, $mover, 'approved' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'approved', get_post_meta( $post_id, StatusManager::STAGE_META_KEY, true ) );
		$this->assertSame( array(), $this->blocked_rows( $post_id ) );
	}

	/**
	 * Roles the Approve transition lets through.
	 *
	 * @return array
	 */
	public static function roles_that_are_not_refused(): array
	{
		return array(
			'an allowed role'          => array( 'editor' ),
			'a workflow override role' => array( 'administrator' ),
		);
	}

	/**
	 * A refusal that comes from a WordPress capability is the site's
	 * permissions at work, not the workflow's, and is not recorded here.
	 */
	public function test_a_refusal_for_a_missing_capability_is_not_recorded(): void
	{
		// A contributor may not publish. Publish has no role rule, so the only
		// thing refusing this move is `publish_posts`.
		$contributor_id = (int) self::factory()->user->create( array( 'role' => 'contributor' ) );
		$post_id        = $this->make_post( $contributor_id, 'approved' );

		$response = $this->transition_as( $post_id, $contributor_id, 'live' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'forbidden_region_crossing', $response->get_data()['code'] );
		$this->assertSame( array(), $this->blocked_rows( $post_id ) );

		// Nor one who cannot edit the post at all.
		$other_post = $this->make_post( $this->author_id );
		$response   = $this->transition_as( $other_post, $contributor_id, 'approved' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( array(), $this->blocked_rows( $other_post ) );
	}

	/**
	 * The Audit Log serves the row, with the roles, to someone with full access.
	 */
	public function test_the_audit_log_serves_the_refusal(): void
	{
		$post_id = $this->make_post( $this->author_id );
		$this->transition_as( $post_id, $this->author_id, 'approved' );

		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new \WP_REST_Request( 'GET', '/vip-workflows/v1/audit-log' );
		$request->set_param( 'event_type', 'transition_blocked' );
		$request->set_param( 'post_id', $post_id );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );

		$events = $response->get_data()['events'];
		$this->assertCount( 1, $events );
		$this->assertSame( 'forbidden_transition', $events[0]['event_data']['code'] );
		$this->assertSame( array( 'author' ), $events[0]['event_data']['actor_roles'] );
		$this->assertSame( array( 'editor' ), $events[0]['event_data']['allowed_roles'] );
	}
}
