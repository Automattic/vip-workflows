<?php
/**
 * Integration coverage: the status payload says why a stage agent moved a post.
 *
 * An agent's exit carries its reason as the move's comment: a `fail` verdict's
 * summary, or an errored run's error. That lands in the post's history, which
 * the next person has to open to find. The post looks the same as before, so
 * they send it again and get the same answer. The status payload now serves
 * that reason for as long as the agent's move is the last move the post made.
 *
 * Driven through the real runner and REST, so the row read is the one the
 * runner's own exit transition wrote.
 *
 * @package VIPWorkflows\Tests\Integration
 */

declare( strict_types=1 );

namespace VIPWorkflows\Tests\Integration;

use VIPWorkflows\Abilities\AbilityExecutor;
use VIPWorkflows\Abilities\AbilityResult;
use VIPWorkflows\Sequences\SequenceRepository;
use VIPWorkflows\Workflow\StageAgentRunner;
use VIPWorkflows\Workflow\StatusManager;

/**
 * Real-WordPress tests for the agent's exit reason in the status payload.
 */
class AgentExitReasonStatusIntegrationTest extends TestCase
{
	/**
	 * Sequence ID.
	 *
	 * @var int
	 */
	private int $sequence_id;

	/**
	 * An editor: not on the workflow bypass list.
	 *
	 * @var int
	 */
	private int $editor_id;

	public function set_up(): void
	{
		parent::set_up();

		$this->editor_id = (int) self::factory()->user->create( array( 'role' => 'editor' ) );

		// Every stage on the draft side: fail sends the post back to Drafting,
		// pass sends it on to Review, and an error goes to Review too.
		$this->sequence_id = (int) ( new SequenceRepository() )->create(
			'Agent Exit Reason Flow',
			'agent-exit-reason-flow',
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
								'to'    => 'copy_desk',
								'label' => 'Send to copy desk',
							),
						),
					),
					array(
						'key'         => 'copy_desk',
						'label'       => 'Copy desk',
						'status'      => 'draft',
						'agent'       => array(
							'ability_id' => 'test/desk-agent',
							'routing'    => array(
								'pass'  => 'review',
								'fail'  => 'drafting',
								'error' => 'review',
							),
						),
						'transitions' => array(
							array(
								'to'    => 'review',
								'label' => 'Advance',
							),
							array(
								'to'    => 'drafting',
								'label' => 'Send back',
							),
						),
					),
					array(
						'key'         => 'review',
						'label'       => 'Review',
						'status'      => 'draft',
						'transitions' => array(
							array(
								'to'    => 'drafting',
								'label' => 'Request changes',
							),
						),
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
	 * A post the agent has just finished with: it sat at the AI stage, the run
	 * ended under cron, and the agent's exit transition moved it.
	 *
	 * @param  AbilityExecutor $executor How the agent's ability answers.
	 * @return int Post ID.
	 */
	private function make_post_the_agent_moved( AbilityExecutor $executor ): int
	{
		$post_id = (int) self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $this->editor_id,
			)
		);

		update_post_meta( $post_id, StatusManager::SEQUENCE_META_KEY, $this->sequence_id );
		update_post_meta( $post_id, StatusManager::STAGE_META_KEY, 'copy_desk' );
		update_post_meta(
			$post_id,
			StageAgentRunner::JOB_META,
			array(
				'stage_key'  => 'copy_desk',
				'ability_id' => 'test/desk-agent',
				'status'     => 'pending',
				'queued_at'  => current_time( 'mysql' ),
				'cause'      => 'workflow',
				'from_stage' => 'drafting',
				'started_by' => $this->editor_id,
			)
		);

		wp_set_current_user( 0 );
		( new StageAgentRunner( $executor ) )->run_stage_agent( $post_id, 'copy_desk' );

		return $post_id;
	}

	/**
	 * An executor whose ability returns the given verdict.
	 *
	 * @param  string $verdict pass | fail. Any other status is one the runner
	 *                         does not recognize, which is an error.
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
	 * The status payload, as the given user reads it.
	 *
	 * @param  int $post_id Post ID.
	 * @param  int $user_id User to ask as.
	 * @return array
	 */
	private function status_as( int $post_id, int $user_id ): array
	{
		wp_set_current_user( $user_id );

		$response = rest_do_request( new \WP_REST_Request( 'GET', "/vip-workflows/v1/workflow/post/{$post_id}/status" ) );
		$this->assertSame( 200, $response->get_status() );

		return $response->get_data();
	}

	/**
	 * The agent refused its own edit and sent the post back. The next person
	 * to open the post is served the agent's reason with the post's status.
	 */
	public function test_the_status_carries_why_the_agent_sent_the_post_back(): void
	{
		$reason  = 'The edit was larger than a copy edit: it changed 19% of the words (limit 15%). Nothing was written; review the post and copy-edit it by hand.';
		$post_id = $this->make_post_the_agent_moved( $this->verdict_executor( 'fail', $reason ) );

		$this->assertSame( 'drafting', get_post_meta( $post_id, StatusManager::STAGE_META_KEY, true ) );

		$exit_reason = $this->status_as( $post_id, $this->editor_id )['agent_exit_reason'];

		$this->assertSame( $reason, $exit_reason['comment'] );
		$this->assertSame( 'test/desk-agent', $exit_reason['ability_id'] );
		$this->assertNotEmpty( $exit_reason['created_at'] );

		// Who moved the post, why and when: what the editor reads, and no more.
		$this->assertSame( array( 'ability_id', 'label', 'comment', 'created_at' ), array_keys( $exit_reason ) );
	}

	/**
	 * A run that ends in an error takes the stage's error route, and the error
	 * is the reason the post arrived. Here the agent answers with a status the
	 * runner does not recognize.
	 */
	public function test_the_status_carries_the_error_that_moved_the_post(): void
	{
		$post_id = $this->make_post_the_agent_moved( $this->verdict_executor( 'unsure', 'Not a verdict.' ) );

		$this->assertSame( 'review', get_post_meta( $post_id, StatusManager::STAGE_META_KEY, true ), 'The error route moved the post.' );

		$exit_reason = $this->status_as( $post_id, $this->editor_id )['agent_exit_reason'];

		$this->assertSame( 'The agent returned an unrecognized result.', $exit_reason['comment'] );
		$this->assertSame( 'test/desk-agent', $exit_reason['ability_id'] );
	}

	/**
	 * A pass carries no reason, so there is nothing to say.
	 */
	public function test_a_move_with_no_reason_carries_no_exit_reason(): void
	{
		$post_id = $this->make_post_the_agent_moved( $this->verdict_executor( 'pass', 'Looks fine.' ) );

		$this->assertSame( 'review', get_post_meta( $post_id, StatusManager::STAGE_META_KEY, true ) );
		$this->assertNull( $this->status_as( $post_id, $this->editor_id )['agent_exit_reason'] );
	}

	/**
	 * The exit reason is about the move that brought the post here. Once a person
	 * moves the post, it is gone.
	 */
	public function test_the_exit_reason_goes_once_a_person_moves_the_post(): void
	{
		$post_id = $this->make_post_the_agent_moved( $this->verdict_executor( 'fail', 'Two quotes are unattributed.' ) );
		$this->assertNotNull( $this->status_as( $post_id, $this->editor_id )['agent_exit_reason'] );

		// The editor sends it to the copy desk again: the agent is pending, and
		// the last move is the editor's.
		$request = new \WP_REST_Request( 'POST', "/vip-workflows/v1/workflow/post/{$post_id}/transition" );
		$request->set_param( 'to_status', 'copy_desk' );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );

		$this->assertNull( $this->status_as( $post_id, $this->editor_id )['agent_exit_reason'] );
	}

	/**
	 * An old exit reason does not come back when a person's move returns the post to
	 * the stage the agent once sent it to. The agent sends the post back to
	 * Drafting, the editor sends it on, the agent passes it to Review, and the
	 * editor asks for changes: the post is at Drafting again, by the editor.
	 */
	public function test_an_old_exit_reason_does_not_come_back_when_a_person_returns_the_post(): void
	{
		$post_id = $this->make_post_the_agent_moved( $this->verdict_executor( 'fail', 'Two quotes are unattributed.' ) );
		$this->assertNotNull( $this->status_as( $post_id, $this->editor_id )['agent_exit_reason'] );

		$request = new \WP_REST_Request( 'POST', "/vip-workflows/v1/workflow/post/{$post_id}/transition" );
		$request->set_param( 'to_status', 'copy_desk' );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );

		wp_set_current_user( 0 );
		( new StageAgentRunner( $this->verdict_executor( 'pass', 'Looks fine.' ) ) )->run_stage_agent( $post_id, 'copy_desk' );
		$this->assertSame( 'review', get_post_meta( $post_id, StatusManager::STAGE_META_KEY, true ) );

		wp_set_current_user( $this->editor_id );
		$request = new \WP_REST_Request( 'POST', "/vip-workflows/v1/workflow/post/{$post_id}/transition" );
		$request->set_param( 'to_status', 'drafting' );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( 'drafting', get_post_meta( $post_id, StatusManager::STAGE_META_KEY, true ) );

		$this->assertNull( $this->status_as( $post_id, $this->editor_id )['agent_exit_reason'] );
	}

	/**
	 * Take the post out of its workflow and put it back, as an administrator.
	 *
	 * An assignment seats the post at the entry stage of its status region,
	 * which is Drafting here, and writes no transition. So the agent's move is
	 * still the post's latest one.
	 *
	 * @param int $post_id Post ID.
	 */
	private function remove_the_workflow_and_add_it_again( int $post_id ): void
	{
		// The post type's sequences are read on `init`, before this test made
		// its own, so the manager is given a mapping that has it.
		$post_types = new \VIPWorkflows\Workflow\PostTypeManager();
		$post_types->register_post_types();
		$manager = new StatusManager( null, $post_types );

		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( $manager->remove_sequence( $post_id ) );
		$this->assertTrue( $manager->assign_sequence( $post_id, $this->sequence_id ) );
		$this->assertSame( 'drafting', get_post_meta( $post_id, StatusManager::STAGE_META_KEY, true ) );
	}

	/**
	 * The agent sent the post back to Drafting, and the workflow that is added
	 * again seats it at Drafting. The post is where the agent sent it, so the
	 * exit reason is still there.
	 */
	public function test_the_exit_reason_stays_when_the_workflow_is_added_again_at_the_same_stage(): void
	{
		$post_id = $this->make_post_the_agent_moved( $this->verdict_executor( 'fail', 'Two quotes are unattributed.' ) );

		$this->remove_the_workflow_and_add_it_again( $post_id );

		$exit_reason = $this->status_as( $post_id, $this->editor_id )['agent_exit_reason'];

		$this->assertSame( 'Two quotes are unattributed.', $exit_reason['comment'] );
	}

	/**
	 * The agent's error route sent the post to Review, and the workflow that is
	 * added again seats it at Drafting. The agent did not send the post there,
	 * so the exit reason is gone.
	 */
	public function test_the_exit_reason_goes_when_the_workflow_is_added_again_at_another_stage(): void
	{
		$post_id = $this->make_post_the_agent_moved( $this->verdict_executor( 'unsure', 'Not a verdict.' ) );

		$this->assertSame( 'review', get_post_meta( $post_id, StatusManager::STAGE_META_KEY, true ) );
		$this->assertNotNull( $this->status_as( $post_id, $this->editor_id )['agent_exit_reason'] );

		$this->remove_the_workflow_and_add_it_again( $post_id );

		$this->assertNull( $this->status_as( $post_id, $this->editor_id )['agent_exit_reason'] );
	}

	/**
	 * A person's comment on their own move is theirs, and is not shown as an
	 * agent's exit reason.
	 */
	public function test_a_persons_comment_is_not_an_agents_exit_reason(): void
	{
		$post_id = (int) self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $this->editor_id,
			)
		);
		update_post_meta( $post_id, StatusManager::SEQUENCE_META_KEY, $this->sequence_id );
		update_post_meta( $post_id, StatusManager::STAGE_META_KEY, 'review' );

		wp_set_current_user( $this->editor_id );
		$request = new \WP_REST_Request( 'POST', "/vip-workflows/v1/workflow/post/{$post_id}/transition" );
		$request->set_param( 'to_status', 'drafting' );
		$request->set_param( 'comment', 'Please check the second quote.' );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );

		$this->assertNull( $this->status_as( $post_id, $this->editor_id )['agent_exit_reason'] );
	}
}
