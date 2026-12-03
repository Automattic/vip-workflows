<?php
/**
 * Integration coverage: a person completes a move the publication policy held.
 *
 * An agent's route into `publish` or `private` is held unless the sequence opts
 * in (StageAgentRunner::holds_publication()). The run then stops in place, and
 * the decision it could not take is a person's: the stage's routed moves are
 * offered again, the held one included, and each is an ordinary transition by
 * that person, with every check an ordinary transition runs.
 *
 * Driven through REST against real WordPress, so the capability and role
 * answers are core's own and the audit rows are the ones the history shows.
 *
 * @package VIPWorkflows\Tests\Integration
 */

declare( strict_types=1 );

namespace VIPWorkflows\Tests\Integration;

use VIPWorkflows\Abilities\AbilityExecutor;
use VIPWorkflows\Abilities\AbilityResult;
use VIPWorkflows\Database\Schema;
use VIPWorkflows\Sequences\SequenceRepository;
use VIPWorkflows\Workflow\StageAgentRunner;
use VIPWorkflows\Workflow\StatusManager;

/**
 * Real-WordPress tests for the human path out of a publication hold.
 */
class AgentPublicationHoldIntegrationTest extends TestCase
{
	/**
	 * Sequence ID.
	 *
	 * @var int
	 */
	private int $sequence_id;

	/**
	 * An editor: holds publish_posts, and is not on the workflow bypass list.
	 *
	 * @var int
	 */
	private int $editor_id;

	public function set_up(): void
	{
		parent::set_up();

		$this->editor_id = (int) self::factory()->user->create( array( 'role' => 'editor' ) );

		// The AI stage sits on the draft side. Its pass and error routes publish,
		// and its fail route does not. Only editors may take the publishing move.
		$this->sequence_id = (int) ( new SequenceRepository() )->create(
			'Agent Publication Hold Flow',
			'agent-publication-hold-flow',
			'',
			array(
				'post_types' => array( 'post' ),
				'statuses'   => array(
					array(
						'key'         => 'drafting',
						'label'       => 'Drafting',
						'status'      => 'draft',
						'transitions' => array(
							array(
								'to'    => 'ai_desk',
								'label' => 'Send to agent',
							),
						),
					),
					array(
						'key'         => 'ai_desk',
						'label'       => 'AI Desk',
						'status'      => 'draft',
						'agent'       => array(
							'ability_id' => 'test/desk-agent',
							'routing'    => array(
								'pass'  => 'live',
								'fail'  => 'review',
								'error' => 'live',
							),
						),
						'transitions' => array(
							array(
								'to'            => 'live',
								'label'         => 'Publish',
								'allowed_roles' => array( 'editor' ),
							),
							array(
								'to'    => 'review',
								'label' => 'Send to review',
							),
						),
					),
					array(
						'key'         => 'review',
						'label'       => 'Review',
						'status'      => 'pending',
						'transitions' => array(),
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

	public function tear_down(): void
	{
		wp_clear_scheduled_hook( StageAgentRunner::RUN_HOOK );
		parent::tear_down();
	}

	/**
	 * A post the agent has just been stopped on: it entered the AI stage from
	 * Drafting, the run finished under cron, and the policy held its route.
	 *
	 * @param  AbilityExecutor $executor  How the agent's ability answers.
	 * @param  int             $author_id Post author. Default the editor.
	 * @return int Post ID.
	 */
	private function make_held_post( AbilityExecutor $executor, int $author_id = 0 ): int
	{
		$post_id = (int) self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $author_id ? $author_id : $this->editor_id,
			)
		);

		update_post_meta( $post_id, StatusManager::SEQUENCE_META_KEY, $this->sequence_id );
		update_post_meta( $post_id, StatusManager::STAGE_META_KEY, 'ai_desk' );
		update_post_meta(
			$post_id,
			StageAgentRunner::JOB_META,
			array(
				'stage_key'  => 'ai_desk',
				'ability_id' => 'test/desk-agent',
				'status'     => 'pending',
				'queued_at'  => current_time( 'mysql' ),
				'cause'      => 'workflow',
				'from_stage' => 'drafting',
				'started_by' => $this->editor_id,
			)
		);

		// Cron: nobody is logged in while the agent runs.
		wp_set_current_user( 0 );
		( new StageAgentRunner( $executor ) )->run_stage_agent( $post_id, 'ai_desk' );

		return $post_id;
	}

	/**
	 * An executor whose ability returns the given verdict.
	 *
	 * @param  string $verdict pass | fail.
	 * @param  string $summary The verdict's summary.
	 * @return AbilityExecutor
	 */
	private function verdict_executor( string $verdict, string $summary = '' ): AbilityExecutor
	{
		return new class( $verdict, $summary ) extends AbilityExecutor {
			/**
			 * Keep the verdict to answer with.
			 *
			 * @param string $verdict pass | fail.
			 * @param string $summary The verdict's summary.
			 */
			public function __construct( private string $verdict, private string $summary ) {
			}

			/**
			 * Answer with the verdict, without touching the registry.
			 *
			 * @param  string $ability_name Ability name.
			 * @param  array  $input        Input.
			 * @param  string $context      Context.
			 * @param  string $source       Source.
			 * @return AbilityResult
			 */
			public function execute( string $ability_name, array $input = array(), string $context = '', string $source = 'rest' ): AbilityResult {
				return AbilityResult::success(
					$ability_name,
					array(
						'status'  => $this->verdict,
						'summary' => $this->summary,
					)
				);
			}
		};
	}

	/**
	 * An executor whose ability throws, so the run takes the error route.
	 *
	 * @param  string $message The error the run reports.
	 * @return AbilityExecutor
	 */
	private function throwing_executor( string $message ): AbilityExecutor
	{
		return new class( $message ) extends AbilityExecutor {
			/**
			 * Keep the message to throw.
			 *
			 * @param string $message The error the run reports.
			 */
			public function __construct( private string $message ) {
			}

			/**
			 * Throw, as a provider failure would.
			 *
			 * @param  string $ability_name Ability name.
			 * @param  array  $input        Input.
			 * @param  string $context      Context.
			 * @param  string $source       Source.
			 * @return AbilityResult
			 * @throws \RuntimeException Always.
			 */
			public function execute( string $ability_name, array $input = array(), string $context = '', string $source = 'rest' ): AbilityResult {
				throw new \RuntimeException( $this->message );
			}
		};
	}

	/**
	 * Ask REST for the post's workflow status as the given user.
	 *
	 * @param  int $post_id Post ID.
	 * @param  int $user_id User to ask as.
	 * @return array The payload.
	 */
	private function status_as( int $post_id, int $user_id ): array
	{
		wp_set_current_user( $user_id );

		$response = rest_do_request( new \WP_REST_Request( 'GET', "/vip-workflows/v1/workflow/post/{$post_id}/status" ) );
		$this->assertSame( 200, $response->get_status() );

		return $response->get_data();
	}

	/**
	 * Ask REST to move the post as the given user.
	 *
	 * @param  int    $post_id   Post ID.
	 * @param  int    $user_id   User to ask as.
	 * @param  string $to_status Destination stage.
	 * @param  string $comment   The person's own comment, if any.
	 * @return \WP_REST_Response
	 */
	private function transition_as( int $post_id, int $user_id, string $to_status, string $comment = '' ): \WP_REST_Response
	{
		wp_set_current_user( $user_id );

		$request = new \WP_REST_Request( 'POST', "/vip-workflows/v1/workflow/post/{$post_id}/transition" );
		$request->set_param( 'to_status', $to_status );
		if ( '' !== $comment ) {
			$request->set_param( 'comment', $comment );
		}

		return rest_do_request( $request );
	}

	/**
	 * The post's latest stage change, as the audit table holds it.
	 *
	 * @param  int $post_id Post ID.
	 * @return array{actor_id:int,actor_type:string,data:array}
	 */
	private function last_transition( int $post_id ): array
	{
		global $wpdb;
		$table = Schema::get_table_name( 'workflows_events' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT actor_id, actor_type, event_data FROM {$table} WHERE post_id = %d AND event_type = 'status_transition' ORDER BY id DESC LIMIT 1", $post_id ), ARRAY_A );
		$this->assertNotNull( $row, 'The move was logged.' );

		return array(
			'actor_id'   => (int) $row['actor_id'],
			'actor_type' => (string) $row['actor_type'],
			'data'       => (array) json_decode( (string) $row['event_data'], true ),
		);
	}

	/**
	 * The hold does not publish, and it hands the stage's routed moves to a
	 * person: the held one, the other route, and the way back.
	 */
	public function test_a_held_move_is_not_published_and_is_offered_to_a_person(): void
	{
		$post_id = $this->make_held_post( $this->verdict_executor( 'pass' ) );

		$this->assertSame( 'draft', get_post_status( $post_id ), 'The agent published nothing.' );
		$this->assertSame( 'ai_desk', get_post_meta( $post_id, StatusManager::STAGE_META_KEY, true ) );

		$status = $this->status_as( $post_id, $this->editor_id );

		$this->assertSame( array( 'live', 'review' ), array_column( $status['transitions'], 'to' ) );
		$this->assertSame( 'failed', $status['agent_job']['status'] );
		$this->assertSame(
			array(
				'to'      => 'live',
				'label'   => 'Live',
				'outcome' => 'pass',
			),
			$status['agent_job']['held']
		);
		$this->assertSame( 'drafting', $status['agent_job']['revert_to']['key'], 'Go back is still offered.' );
	}

	/**
	 * A person who may publish completes the held move without leaving the AI
	 * stage first, and the move is recorded as theirs.
	 */
	public function test_a_person_who_may_publish_completes_the_held_move(): void
	{
		$post_id = $this->make_held_post( $this->verdict_executor( 'pass' ) );

		$response = $this->transition_as( $post_id, $this->editor_id, 'live' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'live', get_post_meta( $post_id, StatusManager::STAGE_META_KEY, true ) );
		$this->assertSame( 'publish', get_post_status( $post_id ) );

		$logged = $this->last_transition( $post_id );
		$this->assertSame( 'user', $logged['actor_type'], 'A person made the move, not the agent.' );
		$this->assertSame( $this->editor_id, $logged['actor_id'] );
		$this->assertNull( $logged['data']['agent_actor'] );
		$this->assertSame( 'ai_desk', $logged['data']['from_status'] );
		$this->assertSame( 'live', $logged['data']['to_status'] );

		// The run is resolved: nothing is left held, and the record of the last
		// run names the outcome whose route the person completed.
		$this->assertSame( '', get_post_meta( $post_id, StageAgentRunner::JOB_META, true ) );
		$last_run = get_post_meta( $post_id, StageAgentRunner::LAST_RUN_META, true );
		$this->assertSame( 'ai_desk', $last_run['stage_key'] );
		$this->assertSame( 'pass', $last_run['outcome'] );
		$this->assertSame( 'live', $last_run['to'] );
	}

	/**
	 * The hold releases the move, not the right to publish.
	 */
	public function test_a_person_who_may_not_publish_cannot_complete_the_held_move(): void
	{
		$contributor_id = (int) self::factory()->user->create( array( 'role' => 'contributor' ) );
		$post_id        = $this->make_held_post( $this->verdict_executor( 'pass' ), $contributor_id );

		$status = $this->status_as( $post_id, $contributor_id );
		$this->assertSame( array( 'review' ), array_column( $status['transitions'], 'to' ), 'The publishing move is not offered.' );

		$response = $this->transition_as( $post_id, $contributor_id, 'live' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'forbidden_region_crossing', $response->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$this->assertSame( 'ai_desk', get_post_meta( $post_id, StatusManager::STAGE_META_KEY, true ) );
	}

	/**
	 * Nor does it release the sequence's role rule on the move: an author can
	 * publish their own post, but only editors may take this transition.
	 */
	public function test_the_held_move_keeps_its_role_rule(): void
	{
		$author_id = (int) self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id   = $this->make_held_post( $this->verdict_executor( 'pass' ), $author_id );

		$response = $this->transition_as( $post_id, $author_id, 'live' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'forbidden_transition', $response->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
	}

	/**
	 * The reviewer can decline the held move and take the stage's other route.
	 */
	public function test_a_person_can_decline_the_held_move_for_another_route(): void
	{
		$post_id = $this->make_held_post( $this->verdict_executor( 'pass' ) );

		$response = $this->transition_as( $post_id, $this->editor_id, 'review' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'review', get_post_meta( $post_id, StatusManager::STAGE_META_KEY, true ) );
		$this->assertSame( 'pending', get_post_status( $post_id ) );

		// The agent's route was not the one taken, so no run is recorded as
		// having resolved along it.
		$this->assertSame( '', get_post_meta( $post_id, StageAgentRunner::LAST_RUN_META, true ) );
	}

	/**
	 * Go back still returns the post to the stage it came from.
	 */
	public function test_go_back_still_works_on_a_held_move(): void
	{
		$post_id = $this->make_held_post( $this->verdict_executor( 'pass' ) );

		wp_set_current_user( $this->editor_id );
		$response = rest_do_request( new \WP_REST_Request( 'POST', "/vip-workflows/v1/workflow/post/{$post_id}/agent-revert" ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'drafting', get_post_meta( $post_id, StatusManager::STAGE_META_KEY, true ) );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
	}

	/**
	 * A held error route keeps the error as the move's comment when the person
	 * who completes it brings none, so the history still says why.
	 */
	public function test_a_held_error_route_keeps_its_error_as_the_comment(): void
	{
		$post_id = $this->make_held_post( $this->throwing_executor( 'The provider timed out.' ) );

		$this->assertSame( 'error', $this->status_as( $post_id, $this->editor_id )['agent_job']['held']['outcome'] );

		$response = $this->transition_as( $post_id, $this->editor_id, 'live' );

		$this->assertSame( 200, $response->get_status() );
		$logged = $this->last_transition( $post_id );
		$this->assertSame( 'The provider timed out.', $logged['data']['comment'] );
		$this->assertSame( 'user', $logged['actor_type'] );
	}

	/**
	 * A comment the person gives with the move is the one kept.
	 */
	public function test_a_comment_given_with_the_held_move_is_kept(): void
	{
		$post_id = $this->make_held_post( $this->throwing_executor( 'The provider timed out.' ) );

		$response = $this->transition_as( $post_id, $this->editor_id, 'live', 'Checked by hand. Good to go.' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Checked by hand. Good to go.', $this->last_transition( $post_id )['data']['comment'] );
	}

	/**
	 * The agent's comment belongs to the route it chose. Another route does not
	 * carry it.
	 */
	public function test_another_route_does_not_carry_the_held_comment(): void
	{
		$post_id = $this->make_held_post( $this->throwing_executor( 'The provider timed out.' ) );

		$this->assertSame( 200, $this->transition_as( $post_id, $this->editor_id, 'review' )->get_status() );

		$this->assertEmpty( $this->last_transition( $post_id )['data']['comment'] );
	}

	/**
	 * A run that failed for a reason of its own is not a held decision: its
	 * publishing route stays withheld, as before, and Go back is the way out.
	 */
	public function test_an_ordinary_failure_does_not_release_the_publishing_route(): void
	{
		$post_id = (int) self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $this->editor_id,
			)
		);
		update_post_meta( $post_id, StatusManager::SEQUENCE_META_KEY, $this->sequence_id );
		update_post_meta( $post_id, StatusManager::STAGE_META_KEY, 'ai_desk' );
		update_post_meta(
			$post_id,
			StageAgentRunner::JOB_META,
			array(
				'stage_key'  => 'ai_desk',
				'ability_id' => 'test/desk-agent',
				'status'     => 'failed',
				'error'      => 'Agent run timed out.',
				'failed_at'  => current_time( 'mysql' ),
				'from_stage' => 'drafting',
			)
		);

		$status = $this->status_as( $post_id, $this->editor_id );
		$this->assertSame( array(), $status['transitions'] );
		$this->assertArrayNotHasKey( 'held', $status['agent_job'] );

		$response = $this->transition_as( $post_id, $this->editor_id, 'live' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'unrouted_agent_exit', $response->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
	}
}
