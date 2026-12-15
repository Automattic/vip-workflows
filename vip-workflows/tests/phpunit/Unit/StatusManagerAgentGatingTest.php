<?php
/**
 * StatusManager agent-gating unit tests.
 *
 * @package VIPWorkflows\Tests\Unit
 */

declare( strict_types=1 );

namespace VIPWorkflows\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;
use VIPWorkflows\Sequences\Sequence;
use VIPWorkflows\Sequences\SequenceRepository;
use VIPWorkflows\Workflow\PostTypeManager;
use VIPWorkflows\Workflow\StageAgentRunner;
use VIPWorkflows\Workflow\StatusManager;

/**
 * Tests for StatusManager::has_pending_agent_job() and its consumers.
 *
 * Two different questions, deliberately answered differently:
 *
 * - get_available_transitions() WITHHOLDS an AI stage's edges while its agent is
 *   working. The agent moves the post on along one of its outcome routes, so the
 *   stage's transitions are not anyone else's to take. States the agent will not
 *   resolve — a failed run, or a stage that gained its agent while posts sat in
 *   it — hand the edges back rather than strand the post.
 *
 * - transition() warns rather than blocks on interruption: a caller that means
 *   it (an admin tool, the Kanban board acting on a stuck post) gets the
 *   warn/confirm through warnings_pending.
 *   What it DOES refuse, for every human caller in every job state, is an
 *   AI stage exit no agent outcome routes — the server half of the sequence
 *   editor's disabled-transition contract.
 *
 * That confirm is issued by transition() itself rather than by each surface:
 * every surface that can move a post goes through this one method, and only one
 * of them (the block editor panel) ever implemented the confirm on its own.
 */
class StatusManagerAgentGatingTest extends TestCase
{
    /**
     * Stub get_gmt_from_date() for a UTC site.
     *
     * has_pending_agent_job() converts the site-local queued_at to a UTC
     * timestamp with get_gmt_from_date(). The base TestCase stamps
     * current_time( 'mysql' ) with gmdate(), i.e. a UTC site, so local and
     * GMT coincide here. This mirrors core: parse in the site timezone, and
     * for an unparseable string return the epoch in the requested format
     * (gmdate( $format, 0 ), so '0' for 'U'). The non-UTC case is covered
     * by the SiteTimezoneTimestampsIntegrationTest integration test.
     */
    protected function set_up()
    {
        parent::set_up();

        Functions\when( 'get_gmt_from_date' )->alias(
            function ( $date, $format = 'Y-m-d H:i:s' ) {
                $datetime = date_create( (string) $date, new \DateTimeZone( 'UTC' ) );
                return false === $datetime ? gmdate( $format, 0 ) : $datetime->format( $format );
            }
        );
    }

    /**
     * Build a StatusManager without running its constructor (avoids DB wiring).
     *
     * @return StatusManager
     */
    private function status_manager(): StatusManager
    {
        return ( new \ReflectionClass( StatusManager::class ) )->newInstanceWithoutConstructor();
    }

    /**
     * A pending agent job payload with a fresh queued_at timestamp.
     *
     * @param string $stage_key Stage owning the job.
     * @return array
     */
    private static function fresh_pending_job( string $stage_key = 'ai_desk' ): array
    {
        return array(
            'stage_key'  => $stage_key,
            'status'     => 'pending',
            'ability_id' => 'x',
            'queued_at'  => gmdate( 'Y-m-d H:i:s' ),
        );
    }

    /**
     * A fresh pending job for the current stage reports as pending.
     */
    public function test_reports_pending_for_matching_stage(): void
    {
        Functions\when( 'get_post_meta' )->justReturn( self::fresh_pending_job() );

        $this->assertTrue( $this->status_manager()->has_pending_agent_job( 42, 'ai_desk' ) );
    }

    /**
     * A pending job for a different stage does not gate the current stage.
     */
    public function test_not_pending_for_other_stage(): void
    {
        Functions\when( 'get_post_meta' )->justReturn( self::fresh_pending_job( 'other' ) );

        $this->assertFalse( $this->status_manager()->has_pending_agent_job( 42, 'ai_desk' ) );
    }

    /**
     * A non-pending job status (e.g. cleared) does not gate.
     */
    public function test_not_pending_when_status_not_pending(): void
    {
        Functions\when( 'get_post_meta' )->justReturn(
            array( 'stage_key' => 'ai_desk', 'status' => 'done', 'ability_id' => 'x' )
        );

        $this->assertFalse( $this->status_manager()->has_pending_agent_job( 42, 'ai_desk' ) );
    }

    /**
     * No marker at all means no pending job.
     */
    public function test_not_pending_when_no_marker(): void
    {
        Functions\when( 'get_post_meta' )->justReturn( '' );

        $this->assertFalse( $this->status_manager()->has_pending_agent_job( 42, 'ai_desk' ) );
    }

    /**
     * A pending job older than PENDING_TTL is stale: it stops gating and the
     * marker is converted to a failure so the editor surfaces it. The origin
     * stage survives the conversion — a timed-out run's failed state offers the
     * same go-back a failed run's does.
     */
    public function test_stale_pending_job_converts_to_failed_and_stops_gating(): void
    {
        Functions\when( 'get_post_meta' )->justReturn(
            array(
                'stage_key'  => 'ai_desk',
                'status'     => 'pending',
                'ability_id' => 'x',
                'queued_at'  => gmdate( 'Y-m-d H:i:s', time() - StageAgentRunner::PENDING_TTL - 60 ),
                'from_stage' => 'draft',
            )
        );

        $written = null;
        Functions\when( 'update_post_meta' )->alias(
            function ( $post_id, $key, $value ) use ( &$written ) {
                if ( StageAgentRunner::JOB_META === $key ) {
                    $written = $value;
                }
                return true;
            }
        );

        $this->assertFalse( $this->status_manager()->has_pending_agent_job( 42, 'ai_desk' ) );
        $this->assertSame( 'failed', $written['status'] );
        $this->assertSame( 'Agent run timed out.', $written['error'] );
        $this->assertSame( 'draft', $written['from_stage'] );
    }

    /**
     * An unparseable queued_at is treated as stale, as it was when strtotime()
     * failed: get_gmt_from_date() returns the epoch, '0' for 'U', which casts to 0.
     */
    public function test_unparseable_queued_at_is_stale(): void
    {
        Functions\when( 'get_post_meta' )->justReturn(
            array(
                'stage_key'  => 'ai_desk',
                'status'     => 'pending',
                'ability_id' => 'x',
                'queued_at'  => 'not a date',
            )
        );
        Functions\when( 'update_post_meta' )->justReturn( true );

        $this->assertFalse( $this->status_manager()->has_pending_agent_job( 42, 'ai_desk' ) );
    }

    /**
     * The helper reads the shared StageAgentRunner marker meta key.
     */
    public function test_reads_the_shared_job_meta_key(): void
    {
        $seen_key = null;
        Functions\when( 'get_post_meta' )->alias(
            function ( $post_id, $key, $single = false ) use ( &$seen_key ) {
                $seen_key = $key;
                return '';
            }
        );

        $this->status_manager()->has_pending_agent_job( 42, 'ai_desk' );

        $this->assertSame( StageAgentRunner::JOB_META, $seen_key );
    }

    // =========================================================================
    // transition() / get_available_transitions() consumers
    // =========================================================================

    /**
     * Build a StatusManager wired with mocked repository + post type manager.
     *
     * @param object $sequence Sequence mock the repository returns.
     * @return StatusManager
     */
    private function gated_status_manager( object $sequence ): StatusManager
    {
        $repository = Mockery::mock( SequenceRepository::class );
        $repository->shouldReceive( 'find' )->andReturn( $sequence );

        $post_type_manager = Mockery::mock( PostTypeManager::class );
        $post_type_manager->shouldReceive( 'get_unprefixed_status' )->andReturnUsing( fn( $s ) => $s );
        $post_type_manager->shouldReceive( 'get_prefixed_status' )->andReturnUsing( fn( $s ) => 'wf_test_' . $s );

        return new StatusManager( $repository, $post_type_manager );
    }

    /**
     * Stub post + meta for a post sitting in ai_desk with the given job marker,
     * including the stage and status a crossing reads from the database.
     *
     * @param mixed $job JOB_META value.
     */
    private function stub_post_in_ai_stage( $job ): void
    {
        global $wpdb;
        $wpdb = Mockery::mock( 'wpdb' );
        $this->answer_pre_write_reads( $wpdb );

        Functions\when( 'get_post' )->justReturn( $this->create_mock_post( array( 'ID' => 42 ) ) );
        Functions\when( 'get_post_meta' )->alias(
            function ( $post_id, $key, $single = false ) use ( $job ) {
                if ( '_vip_workflows_sequence_id' === $key ) {
                    return 7;
                }
                if ( '_vip_workflows_current_stage_key' === $key ) {
                    return 'ai_desk';
                }
                if ( StageAgentRunner::JOB_META === $key ) {
                    return $job;
                }
                return '';
            }
        );
    }

    /**
     * Stub the current user with the given roles (drives Settings bypass checks,
     * which default the bypass role lists to ['administrator']).
     *
     * @param string[] $roles Role slugs.
     */
    private function stub_current_user_roles( array $roles ): void
    {
        Functions\when( 'get_current_user_id' )->justReturn( 5 );
        Functions\when( 'get_userdata' )->justReturn( (object) array( 'roles' => $roles, 'display_name' => 'Test' ) );
        Functions\when( 'get_option' )->justReturn( array() );
    }

    /**
     * Sequence mock that allows the ai_desk → review transition.
     *
     * @return object
     */
    private function permissive_sequence(): object
    {
        $sequence = Mockery::mock( Sequence::class );
        $sequence->shouldReceive( 'is_transition_allowed' )->andReturn( true );
        $sequence->shouldReceive( 'get_transition' )->andReturn( array() );
        $sequence->shouldReceive( 'can_user_transition' )->andReturn( true );
        // The target resolves to a defined stage (transition() rejects undefined targets).
        $sequence->shouldReceive( 'get_status' )->andReturn( array( 'key' => 'review' ) );
        // ai_desk (draft region) → review (publish region): a region crossing, so
        // the tests reach wp_update_post (stubbed to fail after the agent gate).
        $sequence->shouldReceive( 'get_stage_status' )->with( 'ai_desk' )->andReturn( 'draft' );
        $sequence->shouldReceive( 'get_stage_status' )->with( 'review' )->andReturn( 'publish' );
        // ...and a crossing INTO publish, which is the one shape the
        // required-field gate covers, so it applies here rather than being out
        // of scope. No missing required fields, so the gate that does apply has
        // nothing to hold — these tests are about the agent gate, not that one.
        $sequence->shouldReceive( 'get_missing_required_metadata' )->andReturn( array() );
        return $sequence;
    }

    /**
     * Stub the core capability surface (edit_post baseline + region-crossing
     * caps granted).
     */
    private function stub_granted_caps(): void
    {
        Functions\when( 'current_user_can' )->justReturn( true );
        Functions\when( 'get_post_type_object' )->justReturn(
            (object) array(
                'cap' => (object) array(
                    'publish_posts'        => 'publish_posts',
                    'edit_published_posts' => 'edit_published_posts',
                ),
            )
        );
    }

    /**
     * A pending agent job does not BLOCK a non-bypass human's transition — it
     * asks. transition() answers warnings_pending, the shape every surface
     * already understands for "confirm before I do this".
     *
     * The confirm used to live only in the block editor panel, which left the
     * Kanban board, My Queue, the Quick Edit buttons and the transition-post
     * ability all killing a running agent silently. It is here now because this
     * is the one method all five go through.
     */
    public function test_transition_warns_before_interrupting_a_pending_agent(): void
    {
        $this->stub_post_in_ai_stage( self::fresh_pending_job() );
        $this->stub_current_user_roles( array( 'editor' ) );
        $this->stub_granted_caps();
        Functions\when( 'get_post_status' )->justReturn( 'draft' );
        Functions\when( 'wp_update_post' )->justReturn( new \WP_Error( 'update_failed', 'stop here' ) );

        $manager = $this->gated_status_manager( $this->permissive_sequence() );
        $result  = $manager->transition( 42, 'review' );

        $this->assertIsArray( $result );
        $this->assertTrue( $result['warnings_pending'] );
        $this->assertSame( 'agent_in_progress', $result['soft_warnings'][0]['type'] );
        // Same sentence the JS getAgentInterruptWarning() returns, so the two
        // share one translation entry rather than drifting into two.
        $this->assertSame(
            'An AI agent is working on this post — continuing will stop it.',
            $result['soft_warnings'][0]['message']
        );
    }

    /**
     * Acknowledging the warning proceeds: the interruption is the user's call to
     * make, they just have to make it. wp_update_post is stubbed to fail so the
     * test stops at the region-crossing commit — reaching it proves the
     * transition ran rather than warning a second time.
     */
    public function test_acknowledged_transition_proceeds_while_agent_pending(): void
    {
        $this->stub_post_in_ai_stage( self::fresh_pending_job() );
        $this->stub_current_user_roles( array( 'editor' ) );
        $this->stub_granted_caps();
        Functions\when( 'get_post_status' )->justReturn( 'draft' );
        Functions\when( 'wp_update_post' )->justReturn( new \WP_Error( 'update_failed', 'stop here' ) );

        $manager = $this->gated_status_manager( $this->permissive_sequence() );
        $result  = $manager->transition( 42, 'review', array( 'acknowledge_warnings' => true ) );

        $this->assertInstanceOf( 'WP_Error', $result );
        $this->assertSame( 'update_failed', $result->get_error_code() );
    }

    /**
     * A post with NO agent running is never warned — the ordinary path is
     * untouched.
     */
    public function test_transition_does_not_warn_without_a_pending_agent(): void
    {
        $this->stub_post_in_ai_stage( '' );
        $this->stub_current_user_roles( array( 'editor' ) );
        $this->stub_granted_caps();
        Functions\when( 'get_post_status' )->justReturn( 'draft' );
        Functions\when( 'wp_update_post' )->justReturn( new \WP_Error( 'update_failed', 'stop here' ) );

        $manager = $this->gated_status_manager( $this->permissive_sequence() );
        $result  = $manager->transition( 42, 'review' );

        $this->assertInstanceOf( 'WP_Error', $result );
        $this->assertSame( 'update_failed', $result->get_error_code() );
    }

    /**
     * Sequence mock whose ai_desk → review edge leads INTO an AI stage.
     *
     * @return object
     */
    private function sequence_into_an_ai_stage(): object
    {
        $sequence = Mockery::mock( Sequence::class );
        $sequence->shouldReceive( 'is_transition_allowed' )->andReturn( true );
        $sequence->shouldReceive( 'get_transition' )->andReturn( array() );
        $sequence->shouldReceive( 'can_user_transition' )->andReturn( true );
        $sequence->shouldReceive( 'get_status' )->with( 'ai_desk' )->andReturn( array( 'key' => 'ai_desk' ) );
        $sequence->shouldReceive( 'get_status' )->with( 'review' )->andReturn(
            array(
                'key'   => 'review',
                'agent' => array( 'ability_id' => 'test/agent' ),
            )
        );
        $sequence->shouldReceive( 'get_stage_status' )->with( 'ai_desk' )->andReturn( 'draft' );
        $sequence->shouldReceive( 'get_stage_status' )->with( 'review' )->andReturn( 'publish' );
        $sequence->shouldReceive( 'get_missing_required_metadata' )->andReturn( array() );
        return $sequence;
    }

    /**
     * A person cannot move a post into an AI stage while someone else has it
     * open: the agent's server-side write and the shared editing session would
     * overwrite each other.
     */
    public function test_transition_into_an_ai_stage_is_refused_while_the_post_is_shared(): void
    {
        $this->stub_post_in_ai_stage( '' );
        $this->stub_current_user_roles( array( 'editor' ) );
        $this->stub_granted_caps();
        Functions\when( 'get_post_status' )->justReturn( 'draft' );
        $this->stub_room_presence_users( 2 );

        $manager = $this->gated_status_manager( $this->sequence_into_an_ai_stage() );
        $result  = $manager->transition( 42, 'review' );

        $this->assertInstanceOf( 'WP_Error', $result );
        $this->assertSame( 'co_editing', $result->get_error_code() );
    }

    /**
     * One editor is the ordinary case and proceeds. wp_update_post is stubbed
     * to fail so reaching it proves the co-editing check let it through.
     */
    public function test_transition_into_an_ai_stage_proceeds_with_one_editor(): void
    {
        $this->stub_post_in_ai_stage( '' );
        $this->stub_current_user_roles( array( 'editor' ) );
        $this->stub_granted_caps();
        Functions\when( 'get_post_status' )->justReturn( 'draft' );
        Functions\when( 'wp_update_post' )->justReturn( new \WP_Error( 'update_failed', 'stop here' ) );
        $this->stub_room_presence_users( 1 );

        $manager = $this->gated_status_manager( $this->sequence_into_an_ai_stage() );
        $result  = $manager->transition( 42, 'review' );

        $this->assertInstanceOf( 'WP_Error', $result );
        $this->assertSame( 'update_failed', $result->get_error_code() );
    }

    /**
     * The agent's own hop into the next AI stage is not refused here: the
     * runner checks again when that stage's run starts, and stops it in place,
     * where Re-run can pick it up.
     */
    public function test_agent_hop_into_an_ai_stage_is_not_refused_while_shared(): void
    {
        $this->stub_post_in_ai_stage( '' );
        $this->stub_granted_caps();
        Functions\when( 'get_current_user_id' )->justReturn( 0 );
        Functions\when( 'get_option' )->justReturn( array() );
        Functions\when( 'user_can' )->justReturn( true );
        Functions\when( 'get_post_status' )->justReturn( 'draft' );
        Functions\when( 'wp_update_post' )->justReturn( new \WP_Error( 'update_failed', 'stop here' ) );
        $this->stub_room_presence_users( 2 );

        $manager = $this->gated_status_manager( $this->sequence_into_an_ai_stage() );
        $result  = $manager->transition(
            42,
            'review',
            array(
                'agent_actor'      => true,
                'agent_actor_user' => 5,
            )
        );

        $this->assertInstanceOf( 'WP_Error', $result );
        $this->assertNotSame( 'co_editing', $result->get_error_code() );
        $this->assertSame(
            0,
            \VIPRealTimeCollaboration\Presence\RoomPresence::$asked,
            'an agent hop is checked by the runner, not here'
        );
    }

    /**
     * The agent's own exit transition (agent_actor) skips the human ROLE check
     * and the required-field gate — those describe which person may push a
     * button, and no person is pushing one. It remains bound by the core
     * capabilities of the actor it names: `user_can` is stubbed true here for a
     * named actor, and wp_update_post is stubbed to fail so the test stops at
     * the region-crossing commit, proving the workflow-configuration checks did
     * not block it.
     */
    public function test_agent_actor_transition_skips_the_workflow_rules_but_not_capabilities(): void
    {
        $this->stub_post_in_ai_stage( self::fresh_pending_job() );
        $this->stub_current_user_roles( array( 'editor' ) );
        Functions\when( 'user_can' )->justReturn( true );
        // The agent path now resolves the crossing capability from the post
        // type, which the old unconditional bypass never reached.
        Functions\when( 'get_post_type_object' )->justReturn(
            (object) array(
                'cap' => (object) array(
                    'publish_posts'        => 'publish_posts',
                    'edit_published_posts' => 'edit_published_posts',
                ),
            )
        );
        Functions\when( 'get_post_status' )->justReturn( 'draft' );
        Functions\when( 'wp_update_post' )->justReturn( new \WP_Error( 'update_failed', 'stop here' ) );

        $manager = $this->gated_status_manager( $this->permissive_sequence() );
        $result  = $manager->transition(
            42,
            'review',
            array(
                'agent_actor'      => 'workflow-agent-reformat-to-template/reformat-to-template',
                'agent_actor_user' => 7,
            )
        );

        $this->assertInstanceOf( 'WP_Error', $result );
        $this->assertSame( 'update_failed', $result->get_error_code() );
    }

    /**
     * The same run for an actor who cannot edit the post is refused before any
     * write — the agent has no authority its actor does not have.
     */
    public function test_agent_actor_transition_is_refused_for_an_incapable_actor(): void
    {
        $this->stub_post_in_ai_stage( self::fresh_pending_job() );
        $this->stub_current_user_roles( array( 'editor' ) );
        Functions\when( 'user_can' )->justReturn( false );
        Functions\when( 'get_post_status' )->justReturn( 'draft' );

        $wrote = false;
        Functions\when( 'wp_update_post' )->alias(
            function () use ( &$wrote ) {
                $wrote = true;
                return 42;
            }
        );

        $manager = $this->gated_status_manager( $this->permissive_sequence() );
        $result  = $manager->transition(
            42,
            'review',
            array(
                'agent_actor'      => 'workflow-agent-reformat-to-template/reformat-to-template',
                'agent_actor_user' => 9,
            )
        );

        $this->assertInstanceOf( 'WP_Error', $result );
        $this->assertSame( 'cannot_edit_post', $result->get_error_code() );
        $this->assertFalse( $wrote, 'nothing is written when the actor cannot edit the post' );
    }

    /**
     * A bypass-capable user is warned too. Bypassing the WORKFLOW is not the
     * same as being told an agent is mid-run: the warning is information, not a
     * permission, and an administrator has no more reason to destroy a run
     * unknowingly than anyone else. (The separate tool-check bypass does not
     * cover it either — that is why the check sits outside that block.)
     */
    public function test_bypass_user_is_also_warned_about_a_pending_agent(): void
    {
        $this->stub_post_in_ai_stage( self::fresh_pending_job() );
        $this->stub_current_user_roles( array( 'administrator' ) );
        $this->stub_granted_caps();
        Functions\when( 'get_post_status' )->justReturn( 'draft' );
        Functions\when( 'wp_update_post' )->justReturn( new \WP_Error( 'update_failed', 'stop here' ) );

        $manager = $this->gated_status_manager( $this->permissive_sequence() );
        $result  = $manager->transition( 42, 'review' );

        $this->assertIsArray( $result );
        $this->assertTrue( $result['warnings_pending'] );
    }

    /**
     * Sequence mock offering one ai_desk → review edge, where ai_desk carries
     * the given agent config.
     *
     * @param array $agent Agent config for the ai_desk stage ([] for none).
     * @return object
     */
    private function sequence_offering_one_edge( array $agent = array() ): object
    {
        $ai_desk = array( 'key' => 'ai_desk', 'label' => 'AI Desk' );
        if ( $agent ) {
            $ai_desk['agent'] = $agent;
        }

        $sequence = Mockery::mock( Sequence::class );
        $sequence->shouldReceive( 'get_transitions_for_user' )
            ->andReturn( array( array( 'to' => 'review', 'label' => 'Advance' ) ) );
        $sequence->shouldReceive( 'get_status' )
            ->with( 'ai_desk' )
            ->andReturn( $ai_desk );
        $sequence->shouldReceive( 'get_status' )
            ->with( 'review' )
            ->andReturn( array( 'key' => 'review', 'label' => 'Review' ) );
        $sequence->shouldReceive( 'get_settings' )->andReturn( array() );
        $sequence->shouldReceive( 'get_stage_status' )->andReturn( 'draft' );
        return $sequence;
    }

    /** An ai_desk agent config. */
    private const AI_DESK_AGENT = array(
        'ability_id' => 'workflow-agent-fact-check/fact-check',
        'routing'    => array( 'error' => 'review' ),
    );

    /**
     * A working agent owns the way out: the stage offers nobody its edges.
     *
     * The agent moves the post on along one of its outcome routes, so the
     * stage's transitions are not anyone else's to take — the Sequence editor
     * greys the unrouted ones out for the same reason.
     */
    public function test_available_transitions_withheld_while_agent_is_working(): void
    {
        $this->stub_post_in_ai_stage( self::fresh_pending_job() );
        $this->stub_current_user_roles( array( 'editor' ) );

        $manager = $this->gated_status_manager(
            $this->sequence_offering_one_edge( self::AI_DESK_AGENT )
        );

        $this->assertSame( array(), $manager->get_available_transitions( 42 ) );
    }

    /**
     * A bypass-capable user is treated identically — the edges are withheld
     * because the agent owns them, not because of what anyone may do.
     */
    public function test_available_transitions_withheld_from_bypass_user_too(): void
    {
        $this->stub_post_in_ai_stage( self::fresh_pending_job() );
        $this->stub_current_user_roles( array( 'administrator' ) );

        $manager = $this->gated_status_manager(
            $this->sequence_offering_one_edge( self::AI_DESK_AGENT )
        );

        $this->assertSame( array(), $manager->get_available_transitions( 42 ) );
    }

    /**
     * A FAILED run with no recorded origin hands the stage's ROUTED edges back.
     * fail_in_place() schedules nothing further and the go-back cannot be
     * honored (this marker predates `from_stage`), so withholding would strand
     * the post. The offered edge here is the error route's destination — a
     * routed target — which is why it survives the routed-only filter.
     */
    public function test_available_transitions_return_after_an_origin_less_failure(): void
    {
        $this->stub_post_in_ai_stage(
            array(
                'stage_key'  => 'ai_desk',
                'status'     => 'failed',
                'ability_id' => 'x',
                'error'      => 'boom',
            )
        );
        $this->stub_current_user_roles( array( 'editor' ) );

        $manager     = $this->gated_status_manager(
            $this->sequence_offering_one_edge( self::AI_DESK_AGENT )
        );
        $transitions = $manager->get_available_transitions( 42 );

        $this->assertCount( 1, $transitions );
        $this->assertSame( 'review', $transitions[0]['to'] );
    }

    /**
     * A post already sitting in a stage when it gained its agent has no job
     * marker, and nothing will dispatch one. It keeps its edges rather than
     * being stranded waiting for a run that is never coming.
     */
    public function test_available_transitions_offered_when_no_run_was_ever_dispatched(): void
    {
        $this->stub_post_in_ai_stage( '' );
        $this->stub_current_user_roles( array( 'editor' ) );

        $manager     = $this->gated_status_manager(
            $this->sequence_offering_one_edge( self::AI_DESK_AGENT )
        );
        $transitions = $manager->get_available_transitions( 42 );

        $this->assertCount( 1, $transitions );
        $this->assertSame( 'review', $transitions[0]['to'] );
    }

    /**
     * A stage with no agent is untouched by any of this, pending marker or not.
     */
    public function test_available_transitions_untouched_on_a_stage_without_an_agent(): void
    {
        $this->stub_post_in_ai_stage( self::fresh_pending_job() );
        $this->stub_current_user_roles( array( 'editor' ) );

        $manager     = $this->gated_status_manager(
            $this->sequence_offering_one_edge()
        );
        $transitions = $manager->get_available_transitions( 42 );

        $this->assertCount( 1, $transitions );
        $this->assertSame( 'review', $transitions[0]['to'] );
    }

    // =========================================================================
    // Routed-only exits and the failed state's go-back
    // =========================================================================

    /**
     * Sequence mock for an AI stage with two authored edges (review, approve)
     * of which only `review` is routed, plus a defined `draft` origin stage.
     *
     * @param  string $review_region Region the routed `review` stage sits in.
     * @param  array  $settings      The sequence's settings bag.
     * @return object
     */
    private function sequence_with_unrouted_edge( string $review_region = 'pending', array $settings = array() ): object
    {
        $ai_desk = array(
            'key'   => 'ai_desk',
            'label' => 'AI Desk',
            'agent' => array(
                'ability_id' => 'workflow-agent-fact-check/fact-check',
                'routing'    => array( 'pass' => 'review' ),
            ),
        );

        $sequence = Mockery::mock( Sequence::class );
        $sequence->shouldReceive( 'get_transitions_for_user' )->andReturn(
            array(
                array( 'to' => 'review', 'label' => 'Advance' ),
                array( 'to' => 'approve', 'label' => 'Approve' ),
            )
        );
        $sequence->shouldReceive( 'get_status' )->with( 'ai_desk' )->andReturn( $ai_desk );
        $sequence->shouldReceive( 'get_status' )->with( 'review' )->andReturn( array( 'key' => 'review', 'label' => 'Review' ) );
        $sequence->shouldReceive( 'get_status' )->with( 'approve' )->andReturn( array( 'key' => 'approve', 'label' => 'Approve' ) );
        $sequence->shouldReceive( 'get_status' )->with( 'draft' )->andReturn( array( 'key' => 'draft', 'label' => 'Draft' ) );
        $sequence->shouldReceive( 'get_settings' )->andReturn( $settings );
        $sequence->shouldReceive( 'get_stage_status' )->andReturnUsing(
            static fn( string $stage ): string => 'review' === $stage ? $review_region : 'draft'
        );
        return $sequence;
    }

    /**
     * An AI stage's unrouted transition is never offered — in any job state.
     * The sequence editor draws it disabled and promises it "is not offered to
     * anyone in the post editor"; this filter is that promise's server half.
     */
    public function test_unrouted_transition_is_never_offered(): void
    {
        $this->stub_post_in_ai_stage( '' ); // no job at all — the released state
        $this->stub_current_user_roles( array( 'editor' ) );

        $manager     = $this->gated_status_manager( $this->sequence_with_unrouted_edge() );
        $transitions = $manager->get_available_transitions( 42 );

        $this->assertCount( 1, $transitions );
        $this->assertSame( 'review', $transitions[0]['to'] );
    }

    /**
     * A failed run WITH a resolvable origin withholds the stage's transitions:
     * the one human exit is the go-back (revert_failed_agent_stage), offered by
     * the editor panel, not the transition list.
     */
    public function test_available_transitions_withheld_when_failure_offers_a_go_back(): void
    {
        $this->stub_post_in_ai_stage(
            array(
                'stage_key'  => 'ai_desk',
                'status'     => 'failed',
                'ability_id' => 'x',
                'error'      => 'boom',
                'from_stage' => 'draft',
            )
        );
        $this->stub_current_user_roles( array( 'editor' ) );

        $manager = $this->gated_status_manager( $this->sequence_with_unrouted_edge() );

        $this->assertSame( array(), $manager->get_available_transitions( 42 ) );
    }

    /**
     * transition() refuses an AI stage exit no outcome routes, for a human, in
     * every job state — a hand-built REST call cannot take an edge no surface
     * shows. 403, not a warning.
     */
    public function test_transition_refuses_unrouted_agent_exit(): void
    {
        $this->stub_post_in_ai_stage( '' );
        $this->stub_current_user_roles( array( 'editor' ) );
        $this->stub_granted_caps();

        $sequence = $this->sequence_with_unrouted_edge();
        $sequence->shouldReceive( 'is_transition_allowed' )->andReturn( true );

        $manager = $this->gated_status_manager( $sequence );
        $result  = $manager->transition( 42, 'approve' );

        $this->assertInstanceOf( 'WP_Error', $result );
        $this->assertSame( 'unrouted_agent_exit', $result->get_error_code() );
    }

    /**
     * A route into a publishing stage the sequence has not opted into is held
     * for the agent (StageAgentRunner::holds_publication), and the editor draws
     * it disabled. While the agent owns the stage it is withheld from people
     * too — here a run that failed for a reason of its own, whose go-back is the
     * one exit — and transition() refuses it. Only a run the publication policy
     * stopped hands the route to a person (see released_agent_jobs()).
     */
    public function test_publish_held_route_is_refused_while_the_agent_owns_the_stage(): void
    {
        $this->stub_post_in_ai_stage(
            array(
                'stage_key'  => 'ai_desk',
                'status'     => 'failed',
                'ability_id' => 'x',
                'error'      => 'held',
                'from_stage' => 'draft',
            )
        );
        $this->stub_current_user_roles( array( 'editor' ) );
        $this->stub_granted_caps();

        $sequence = $this->sequence_with_unrouted_edge( 'publish' );
        $sequence->shouldReceive( 'is_transition_allowed' )->andReturn( true );
        $manager = $this->gated_status_manager( $sequence );

        $this->assertSame( array(), $manager->agent_routed_targets( $sequence, $sequence->get_status( 'ai_desk' ), 42 ) );

        $result = $manager->transition( 42, 'review' );
        $this->assertInstanceOf( 'WP_Error', $result );
        $this->assertSame( 'unrouted_agent_exit', $result->get_error_code() );
        // The destination IS routed, so the refusal names the setting holding it
        // rather than calling it unrouted.
        $this->assertSame( 'This stage is run by an agent, and Sequence settings don’t allow AI stages to publish. Move the post to another stage first.', $result->get_error_message() );
        $this->assertStringNotContainsString( 'only the destinations its outcomes route to', $result->get_error_message() );
    }

    /** A warning acknowledgement cannot open a publishing route owned by a running agent. */
    public function test_pending_agent_publish_route_cannot_be_forced_by_acknowledging_warnings(): void
    {
        $this->stub_post_in_ai_stage( self::fresh_pending_job() );
        $this->stub_current_user_roles( array( 'administrator' ) );
        $this->stub_granted_caps();
        Functions\expect( 'wp_update_post' )->never();
        Functions\expect( 'update_post_meta' )->never();

        $sequence = $this->sequence_with_unrouted_edge( 'publish' );
        $sequence->shouldReceive( 'is_transition_allowed' )->andReturn( true );

        $result = $this->gated_status_manager( $sequence )->transition( 42, 'review', array( 'acknowledge_warnings' => true ) );

        $this->assertInstanceOf( 'WP_Error', $result );
        $this->assertSame( 'unrouted_agent_exit', $result->get_error_code() );
    }

    /**
     * A released stage hands a held route back: no run is coming, so withholding
     * it would leave a post whose only routes publish with no way out. That
     * includes a move the agent paused on soft warnings — confirming it is a
     * person's decision, and must still work after the setting is turned off.
     */
    public function test_publish_held_route_is_offered_once_the_stage_is_released(): void
    {
        foreach ( self::released_agent_jobs() as $state => $data ) {
            $job = $data[0];
            $this->stub_post_in_ai_stage( $job );
            $this->stub_current_user_roles( array( 'editor' ) );

            $sequence    = $this->sequence_with_unrouted_edge( 'publish' );
            $transitions = $this->gated_status_manager( $sequence )->get_available_transitions( 42 );

            $this->assertSame( array( 'review' ), array_column( $transitions, 'to' ), $state );
        }
    }

    /** Released job states must permit a human to take a held publishing route. */
    public static function released_agent_jobs(): array
    {
        return array(
            'no run' => array( '' ),
            'originless failure' => array(
                array(
                    'stage_key' => 'ai_desk',
                    'status'    => 'failed',
                    'error'     => 'The publishing route was held.',
                ),
            ),
            'warnings pending' => array(
                array(
                    'stage_key' => 'ai_desk',
                    'status'    => 'warnings_pending',
                    'to_status' => 'review',
                ),
            ),
            // The run finished and the policy stopped its move. The origin is
            // known, so Go back is offered too, but the decision the agent
            // could not take is a person's now.
            'publication hold' => array(
                array(
                    'stage_key'  => 'ai_desk',
                    'status'     => 'failed',
                    'ability_id' => 'x',
                    'error'      => 'The publishing route was held.',
                    'from_stage' => 'draft',
                    'held'       => array(
                        'to_status' => 'review',
                        'outcome'   => 'pass',
                        'comment'   => '',
                    ),
                ),
            ),
        );
    }

    /**
     * Handback must permit the actual transition, including a confirmation of
     * an agent's warning decision after automatic publication was switched off.
     *
     * @dataProvider released_agent_jobs
     * @param mixed $job Released job marker.
     */
    public function test_released_publish_route_reaches_the_human_status_write( $job ): void
    {
        $this->stub_post_in_ai_stage( $job );
        $this->stub_current_user_roles( array( 'editor' ) );
        $this->stub_granted_caps();
        Functions\when( 'get_post_status' )->justReturn( 'draft' );
        Functions\expect( 'wp_update_post' )->once()->andReturn( new \WP_Error( 'update_failed', 'Reached the status write.' ) );

        $sequence = $this->sequence_with_unrouted_edge( 'publish' );
        $sequence->shouldReceive( 'is_transition_allowed' )->andReturn( true );
        $sequence->shouldReceive( 'get_transition' )->andReturn( array() );
        $sequence->shouldReceive( 'can_user_transition' )->andReturn( true );
        $sequence->shouldReceive( 'get_missing_required_metadata' )->andReturn( array() );

        $result = $this->gated_status_manager( $sequence )->transition( 42, 'review', array( 'acknowledge_warnings' => true ) );

        $this->assertInstanceOf( 'WP_Error', $result );
        $this->assertSame( 'update_failed', $result->get_error_code() );
    }

    /**
     * A route released by the agent does not grant the person publish_posts.
     *
     * @dataProvider released_agent_jobs
     * @param mixed $job Released job marker.
     */
    public function test_released_publish_route_still_requires_publication_capability( $job ): void
    {
        $this->stub_post_in_ai_stage( $job );
        $this->stub_current_user_roles( array( 'editor' ) );
        $this->stub_granted_caps();
        Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'publish_posts' !== $cap );
        Functions\expect( 'wp_update_post' )->never();
        Functions\expect( 'update_post_meta' )->never();

        $sequence = $this->sequence_with_unrouted_edge( 'publish' );
        $sequence->shouldReceive( 'is_transition_allowed' )->andReturn( true );
        $sequence->shouldReceive( 'get_transition' )->andReturn( array() );

        $result = $this->gated_status_manager( $sequence )->transition( 42, 'review', array( 'acknowledge_warnings' => true ) );

        $this->assertInstanceOf( 'WP_Error', $result );
        $this->assertSame( 'forbidden_region_crossing', $result->get_error_code() );
    }

    /**
     * Handback does not waive the role permission on the authored edge.
     *
     * @dataProvider released_agent_jobs
     * @param mixed $job Released job marker.
     */
    public function test_released_publish_route_still_requires_transition_permission( $job ): void
    {
        $this->stub_post_in_ai_stage( $job );
        $this->stub_current_user_roles( array( 'editor' ) );
        $this->stub_granted_caps();
        Functions\expect( 'wp_update_post' )->never();
        Functions\expect( 'update_post_meta' )->never();

        // The refusal is the workflow's own rule, so it is written to the audit
        // trail: one blocked-transition row, with the roles on both sides.
        Functions\when( 'wp_roles' )->justReturn(
            (object) array(
                'role_names' => array(
                    'editor' => 'Editor',
                    'legal'  => 'Legal',
                ),
            )
        );
        Functions\when( 'translate_user_role' )->returnArg();

        $logged = array();
        global $wpdb;
        $wpdb = Mockery::mock( 'wpdb' );
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive( 'insert' )
            ->once()
            ->andReturnUsing(
                function ( $table, $row ) use ( &$logged ) {
                    $logged = $row;
                    return true;
                }
            );

        $sequence = $this->sequence_with_unrouted_edge( 'publish' );
        $sequence->shouldReceive( 'is_transition_allowed' )->andReturn( true );
        $sequence->shouldReceive( 'get_transition' )->andReturn( array( 'allowed_roles' => array( 'legal' ) ) );
        $sequence->shouldReceive( 'can_user_transition' )->andReturn( false );

        $result = $this->gated_status_manager( $sequence )->transition( 42, 'review' );

        $this->assertInstanceOf( 'WP_Error', $result );
        $this->assertSame( 'forbidden_transition', $result->get_error_code() );

        $this->assertSame( 'transition_blocked', $logged['event_type'] );
        $this->assertSame( 42, $logged['post_id'] );
        $this->assertSame( 5, $logged['actor_id'] );

        $data = json_decode( $logged['event_data'], true );
        $this->assertSame( 'forbidden_transition', $data['code'] );
        $this->assertSame( 'ai_desk', $data['from_status'] );
        $this->assertSame( 'review', $data['to_status'] );
        $this->assertSame( array( 'editor' ), $data['actor_roles'] );
        $this->assertSame( array( 'legal' ), $data['allowed_roles'] );
        $this->assertSame(
            array(
                'editor' => 'Editor',
                'legal'  => 'Legal',
            ),
            $data['role_names']
        );
    }

    /** A move an agent left for a person, and how the person asks for it. */
    public static function agent_moves_left_for_a_person(): array
    {
        return array(
            'warnings pending, confirmed' => array( self::released_agent_jobs()['warnings pending'][0], array( 'acknowledge_warnings' => true ) ),
            'publication hold'            => array( self::released_agent_jobs()['publication hold'][0], array() ),
        );
    }

    /**
     * Taking a move an agent left for a person cannot waive a required check.
     *
     * @dataProvider agent_moves_left_for_a_person
     * @param array $job     Job marker.
     * @param array $options Transition options the person sends.
     */
    public function test_released_publish_route_still_runs_required_checks( array $job, array $options ): void
    {
        $this->stub_post_in_ai_stage( $job );
        $this->stub_current_user_roles( array( 'editor' ) );
        $this->stub_granted_caps();
        Functions\when( 'get_option' )->alias(
            static fn( string $key ): array => 'vip_workflows_ability_settings' === $key
                ? array( 'test/required-check' => array( 'enabled' => false ) )
                : array()
        );
        Functions\expect( 'wp_update_post' )->never();
        Functions\expect( 'update_post_meta' )->never();

        global $wpdb;
        $wpdb = Mockery::mock( 'wpdb' );
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive( 'insert' )->once()->andReturn( true );

        $plugin = ( new \ReflectionClass( \VIPWorkflows\Plugin::class ) )->newInstanceWithoutConstructor();
        ( new \ReflectionProperty( \VIPWorkflows\Plugin::class, 'event_bus' ) )
            ->setValue( $plugin, Mockery::mock( \VIPWorkflows\Automation\EventBus::class ) );
        ( new \ReflectionProperty( \VIPWorkflows\Plugin::class, 'instance' ) )->setValue( null, $plugin );

        $sequence = $this->sequence_with_unrouted_edge( 'publish' );
        $sequence->shouldReceive( 'is_transition_allowed' )->andReturn( true );
        $sequence->shouldReceive( 'get_transition' )->andReturn( array( 'required_tools' => array( 'test/required-check' ) ) );
        $sequence->shouldReceive( 'can_user_transition' )->andReturn( true );
        $sequence->shouldReceive( 'get_missing_required_metadata' )->andReturn( array() );

        $result = $this->gated_status_manager( $sequence )->transition( 42, 'review', $options );

        $this->assertInstanceOf( 'WP_Error', $result );
        $this->assertSame( 'tool_check_failed', $result->get_error_code() );
        $this->assertSame( 'tool_disabled', $result->get_error_data()['hard_failures'][0]['key'] );
    }

    /**
     * A region that cannot be read, at either end of a route, is not the routed-
     * exit gate's to judge. The target stays in the list and transition() refuses
     * it on its own terms (stage_region_missing) — rather than the gate throwing
     * out of every surface that lists transitions, or withholding a route as
     * "held" because an unreadable AI stage was taken for an unpublished one.
     */
    public function test_routed_targets_leave_unreadable_regions_to_transition(): void
    {
        $agent_stage = static fn( array $routing ): array => array(
            'key'   => 'ai_desk',
            'agent' => array(
                'ability_id' => 'workflow-agent-fact-check/fact-check',
                'routing'    => $routing,
            ),
        );
        $sequence_with_regions = static function ( array $regions ): object {
            $sequence = Mockery::mock( Sequence::class );
            $sequence->shouldReceive( 'get_settings' )->andReturn( array() );
            $sequence->shouldReceive( 'get_stage_status' )->andReturnUsing(
                static function ( string $stage ) use ( $regions ): string {
                    if ( ! isset( $regions[ $stage ] ) ) {
                        throw new \InvalidArgumentException( "Stage \"{$stage}\" has no status region." );
                    }
                    return $regions[ $stage ];
                }
            );
            return $sequence;
        };

        // A sibling route whose destination has no region: the sound route
        // survives and nothing throws.
        $this->assertSame(
            array( 'review', 'legacy' ),
            $this->status_manager()->agent_routed_targets(
                $sequence_with_regions( array( 'ai_desk' => 'draft', 'review' => 'pending' ) ),
                $agent_stage( array( 'pass' => 'review', 'fail' => 'legacy' ) )
            )
        );

        // The AI stage itself has no region: its publishing route is not
        // withheld as held.
        $this->assertSame(
            array( 'live' ),
            $this->status_manager()->agent_routed_targets(
                $sequence_with_regions( array( 'live' => 'publish' ) ),
                $agent_stage( array( 'pass' => 'live' ) )
            )
        );
    }

    /** Invalid regions produce an actionable transition error, never a fatal or a publishing-policy error. */
    public function test_held_route_with_unreadable_region_returns_the_region_error(): void
    {
        $this->stub_post_in_ai_stage( self::fresh_pending_job() );
        Functions\expect( 'wp_update_post' )->never();
        Functions\expect( 'update_post_meta' )->never();

        foreach ( array( 'ai_desk', 'review' ) as $missing_region ) {
            $sequence = Mockery::mock( Sequence::class );
            $sequence->shouldReceive( 'is_transition_allowed' )->andReturn( true );
            $sequence->shouldReceive( 'get_settings' )->andReturn( array() );
            $sequence->shouldReceive( 'get_status' )->with( 'ai_desk' )->andReturn(
                array( 'key' => 'ai_desk', 'agent' => self::AI_DESK_AGENT )
            );
            $sequence->shouldReceive( 'get_status' )->with( 'review' )->andReturn( array( 'key' => 'review' ) );
            $sequence->shouldReceive( 'get_stage_status' )->andReturnUsing(
                static function ( string $stage ) use ( $missing_region ): string {
                    if ( $stage === $missing_region ) {
                        throw new \InvalidArgumentException( "Stage \"{$stage}\" has no status region." );
                    }
                    return 'ai_desk' === $stage ? 'draft' : 'publish';
                }
            );

            $result = $this->gated_status_manager( $sequence )->transition( 42, 'review' );

            $this->assertInstanceOf( 'WP_Error', $result );
            $this->assertSame( 'stage_region_missing', $result->get_error_code(), $missing_region );
            $this->assertStringContainsString( $missing_region, $result->get_error_message() );
        }
    }

    /**
     * An opted-in sequence releases the route: it is an ordinary routed exit.
     */
    public function test_publish_route_is_offered_when_the_sequence_opts_in(): void
    {
        $this->stub_post_in_ai_stage( '' );
        $this->stub_current_user_roles( array( 'editor' ) );

        $manager     = $this->gated_status_manager(
            $this->sequence_with_unrouted_edge( 'publish', array( 'allow_agent_publish' => true ) )
        );
        $transitions = $manager->get_available_transitions( 42 );

        $this->assertCount( 1, $transitions );
        $this->assertSame( 'review', $transitions[0]['to'] );
    }

    /**
     * get_agent_revert_stage() resolves only for a failed job, on the AI stage
     * it failed at, whose recorded origin the sequence still defines.
     */
    public function test_get_agent_revert_stage_resolves_the_recorded_origin(): void
    {
        $this->stub_post_in_ai_stage(
            array(
                'stage_key'  => 'ai_desk',
                'status'     => 'failed',
                'ability_id' => 'x',
                'error'      => 'boom',
                'from_stage' => 'draft',
            )
        );

        $manager = $this->gated_status_manager( $this->sequence_with_unrouted_edge() );

        $this->assertSame( 'draft', $manager->get_agent_revert_stage( 42 ) );
    }

    /**
     * No origin recorded (a marker predating from_stage) resolves nothing.
     */
    public function test_get_agent_revert_stage_null_without_recorded_origin(): void
    {
        $this->stub_post_in_ai_stage(
            array(
                'stage_key'  => 'ai_desk',
                'status'     => 'failed',
                'ability_id' => 'x',
                'error'      => 'boom',
            )
        );

        $manager = $this->gated_status_manager( $this->sequence_with_unrouted_edge() );

        $this->assertNull( $manager->get_agent_revert_stage( 42 ) );
    }

    /**
     * An origin the sequence no longer defines resolves nothing — the go-back
     * is only offered where transition() could honor it.
     */
    public function test_get_agent_revert_stage_null_when_origin_no_longer_defined(): void
    {
        $this->stub_post_in_ai_stage(
            array(
                'stage_key'  => 'ai_desk',
                'status'     => 'failed',
                'ability_id' => 'x',
                'error'      => 'boom',
                'from_stage' => 'retired_stage',
            )
        );

        $sequence = $this->sequence_with_unrouted_edge();
        $sequence->shouldReceive( 'get_status' )->with( 'retired_stage' )->andReturn( null );

        $manager = $this->gated_status_manager( $sequence );

        $this->assertNull( $manager->get_agent_revert_stage( 42 ) );
    }

    /**
     * A pending (not failed) job resolves nothing — the agent still owns the
     * stage and go-back is not on offer mid-run.
     */
    public function test_get_agent_revert_stage_null_while_job_pending(): void
    {
        $this->stub_post_in_ai_stage( self::fresh_pending_job() );

        $manager = $this->gated_status_manager( $this->sequence_with_unrouted_edge() );

        $this->assertNull( $manager->get_agent_revert_stage( 42 ) );
    }

    /**
     * revert_failed_agent_stage() performs the go-back as an internal
     * agent_revert transition, resets the loop guard first (human intervention,
     * like any human transition into an AI stage), and clears the failed marker
     * compare-and-delete after the move.
     */
    public function test_revert_failed_agent_stage_transitions_back_and_clears_state(): void
    {
        $failed_job = $this->failed_job();
        $this->stub_post_in_ai_stage( $failed_job );

        $deleted = array();
        Functions\when( 'delete_post_meta' )->alias(
            function ( $post_id, $key, $value = '' ) use ( &$deleted ) {
                $deleted[] = array( $key, $value );
                return true;
            }
        );
        $calls = $this->wpdb_taking( 1 );

        $manager = Mockery::mock( StatusManager::class )->makePartial();
        $manager->shouldReceive( 'get_agent_revert_stage' )->with( 42 )->andReturn( 'draft' );
        $manager->shouldReceive( 'transition' )
            ->once()
            ->with( 42, 'draft', array( 'agent_revert' => true ) )
            ->andReturn( true );

        $this->assertTrue( $manager->revert_failed_agent_stage( 42 ) );

        $this->assertContains( array( StageAgentRunner::CHAIN_META, '' ), $deleted, 'The loop guard resets before the move.' );
        $reverting = $this->reverting_marker_written( $calls, $failed_job );
        $this->assertSame(
            array(
                array( 'update', serialize( $failed_job ), serialize( $reverting ) ),
                array( 'delete', serialize( $reverting ), null ),
            ),
            $calls->log,
            'The failed marker is swapped for a reverting one before the move, and cleared after it.'
        );
    }

    /**
     * Go back loses to a Run again that already replaced the failed marker:
     * the compare-and-swap matches nothing, so the post doesn't move.
     */
    public function test_revert_failed_agent_stage_refuses_when_the_marker_was_taken(): void
    {
        $this->stub_post_in_ai_stage( $this->failed_job() );
        $this->wpdb_taking( 0 );

        $manager = Mockery::mock( StatusManager::class )->makePartial();
        $manager->shouldReceive( 'get_agent_revert_stage' )->with( 42 )->andReturn( 'draft' );
        $manager->shouldReceive( 'transition' )->never();

        $result = $manager->revert_failed_agent_stage( 42 );

        $this->assertInstanceOf( 'WP_Error', $result );
        $this->assertSame( 'agent_revert_conflict', $result->get_error_code() );
        $this->assertSame( 409, $result->get_error_data()['status'] );
    }

    /**
     * A Go back that doesn't happen, refused or held for soft warnings, puts
     * the failed state back.
     *
     * @dataProvider provide_unfinished_moves
     *
     * @param mixed $outcome What transition() answers.
     */
    public function test_revert_failed_agent_stage_restores_the_marker_when_the_move_does_not_happen( $outcome ): void
    {
        $failed_job = $this->failed_job();
        $this->stub_post_in_ai_stage( $failed_job );
        Functions\when( 'delete_post_meta' )->justReturn( true );
        $calls = $this->wpdb_taking( 1 );

        $manager = Mockery::mock( StatusManager::class )->makePartial();
        $manager->shouldReceive( 'get_agent_revert_stage' )->with( 42 )->andReturn( 'draft' );
        $manager->shouldReceive( 'transition' )->once()->andReturn( $outcome );

        $this->assertSame( $outcome, $manager->revert_failed_agent_stage( 42 ) );

        $reverting = $this->reverting_marker_written( $calls, $failed_job );
        $this->assertSame( array( 'update', serialize( $reverting ), serialize( $failed_job ) ), end( $calls->log ) );
    }

    /**
     * A confirmed Go back passes the acknowledgement on to transition(), and
     * nothing else: options such as `agent_actor` never reach the move.
     *
     * @dataProvider provide_revert_options
     *
     * @param array $options            What the caller passes.
     * @param array $transition_options What transition() must receive.
     */
    public function test_revert_failed_agent_stage_forwards_only_the_acknowledgement( array $options, array $transition_options ): void
    {
        $this->stub_post_in_ai_stage( $this->failed_job() );
        Functions\when( 'delete_post_meta' )->justReturn( true );
        $this->wpdb_taking( 1 );

        $manager = Mockery::mock( StatusManager::class )->makePartial();
        $manager->shouldReceive( 'get_agent_revert_stage' )->with( 42 )->andReturn( 'draft' );
        $manager->shouldReceive( 'transition' )
            ->once()
            ->with( 42, 'draft', $transition_options )
            ->andReturn( true );

        $this->assertTrue( $manager->revert_failed_agent_stage( 42, $options ) );
    }

    /**
     * @return array<string, array{0: array, 1: array}>
     */
    public function provide_revert_options(): array
    {
        return array(
            'no options'             => array( array(), array( 'agent_revert' => true ) ),
            'acknowledged'           => array(
                array( 'acknowledge_warnings' => true ),
                array( 'agent_revert' => true, 'acknowledge_warnings' => true ),
            ),
            'not acknowledged'       => array( array( 'acknowledge_warnings' => false ), array( 'agent_revert' => true ) ),
            'other keys are dropped' => array(
                array(
                    'acknowledge_warnings' => true,
                    'agent_actor'          => 7,
                    'comment'              => 'x',
                    'input_data'           => array( 'a' => 'b' ),
                ),
                array( 'agent_revert' => true, 'acknowledge_warnings' => true ),
            ),
        );
    }

    /**
     * A Go back whose move throws puts the failed state back before the error
     * goes on, so Run again and Go back are still on offer afterwards.
     */
    public function test_revert_failed_agent_stage_restores_the_marker_when_the_move_throws(): void
    {
        $failed_job = $this->failed_job();
        $this->stub_post_in_ai_stage( $failed_job );
        Functions\when( 'delete_post_meta' )->justReturn( true );
        $calls = $this->wpdb_taking( 1 );

        $manager = Mockery::mock( StatusManager::class )->makePartial();
        $manager->shouldReceive( 'get_agent_revert_stage' )->with( 42 )->andReturn( 'draft' );
        $manager->shouldReceive( 'transition' )->once()->andThrow( new \RuntimeException( 'a hooked callback blew up' ) );

        try {
            $manager->revert_failed_agent_stage( 42 );
            $this->fail( 'The exception should reach the caller.' );
        } catch ( \RuntimeException $e ) {
            $this->assertSame( 'a hooked callback blew up', $e->getMessage() );
        }

        $reverting = $this->reverting_marker_written( $calls, $failed_job );
        $this->assertSame( array( 'update', serialize( $reverting ), serialize( $failed_job ) ), end( $calls->log ) );
    }

    /**
     * A `reverting` marker left by a Go back whose request died reads as the
     * failure it was once it is old enough, so Go back is offered again.
     *
     * @dataProvider provide_abandoned_reverting_markers
     *
     * @param array $extra Fields the abandoned marker carries beyond the failed one.
     */
    public function test_get_agent_revert_stage_recovers_an_abandoned_go_back( array $extra ): void
    {
        $failed_job = $this->failed_job();
        $abandoned  = array_merge( $failed_job, array( 'status' => 'reverting' ), $extra );
        $this->stub_post_in_ai_stage( $abandoned );
        $calls = $this->wpdb_taking( 1 );

        $manager = $this->gated_status_manager( $this->sequence_with_unrouted_edge() );

        $this->assertSame( 'draft', $manager->get_agent_revert_stage( 42 ) );
        $this->assertSame(
            array( array( 'update', serialize( $abandoned ), serialize( $failed_job ) ) ),
            $calls->log,
            'The abandoned marker is swapped back to the failed one, by compare-and-swap.'
        );
    }

    /**
     * @return array<string, array{0: array}>
     */
    public function provide_abandoned_reverting_markers(): array
    {
        return array(
            'stamped long ago' => array( array( 'reverting_at' => time() - StageAgentRunner::REVERTING_TTL - 1 ) ),
            'never stamped'    => array( array() ),
        );
    }

    /**
     * A fresh `reverting` marker is a Go back still in flight: nothing is
     * offered and nothing is written over it.
     */
    public function test_get_agent_revert_stage_leaves_a_go_back_in_flight_alone(): void
    {
        $this->stub_post_in_ai_stage( array_merge( $this->failed_job(), array( 'status' => 'reverting', 'reverting_at' => time() ) ) );
        $calls = $this->wpdb_taking( 1 );

        $manager = $this->gated_status_manager( $this->sequence_with_unrouted_edge() );

        $this->assertNull( $manager->get_agent_revert_stage( 42 ) );
        $this->assertSame( array(), $calls->log );
    }

    /**
     * The reverting marker Go back wrote: the failed one, marked reverting and
     * stamped with when.
     *
     * @param  object $calls      The wpdb call log.
     * @param  array  $failed_job The failed marker it replaced.
     * @return array
     */
    private function reverting_marker_written( object $calls, array $failed_job ): array
    {
        $this->assertSame( 'update', $calls->log[0][0] );
        $this->assertSame( serialize( $failed_job ), $calls->log[0][1] );

        $reverting = unserialize( $calls->log[0][2] );
        $this->assertIsInt( $reverting['reverting_at'] ?? null );
        $this->assertEqualsWithDelta( time(), $reverting['reverting_at'], 5 );
        $this->assertSame(
            array_merge( $failed_job, array( 'status' => 'reverting', 'reverting_at' => $reverting['reverting_at'] ) ),
            $reverting
        );

        return $reverting;
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public function provide_unfinished_moves(): array
    {
        return array(
            'refused'                  => array( new \WP_Error( 'forbidden', 'no' ) ),
            'held for soft warnings'   => array( array( 'warnings_pending' => true, 'soft_warnings' => array() ) ),
        );
    }

    /**
     * A failed job marker for the AI stage.
     *
     * @return array
     */
    private function failed_job(): array
    {
        return array(
            'stage_key'  => 'ai_desk',
            'status'     => 'failed',
            'ability_id' => 'x',
            'error'      => 'boom',
            'from_stage' => 'draft',
        );
    }

    /**
     * Mock $wpdb for Go back's compare-and-swap.
     *
     * @param  int|false $rows Rows each conditional write reports changed.
     * @return object Its `log` lists each write as [kind, expected value, new value].
     */
    private function wpdb_taking( $rows ): object
    {
        global $wpdb;
        $calls          = new \stdClass();
        $calls->log     = array();
        $wpdb           = Mockery::mock( 'wpdb' );
        $wpdb->postmeta = 'wp_postmeta';
        $wpdb->shouldReceive( 'update' )->andReturnUsing(
            function ( $table, $data, $where ) use ( $rows, $calls ) {
                $calls->log[] = array( 'update', $where['meta_value'], $data['meta_value'] );
                return $rows;
            }
        );
        $wpdb->shouldReceive( 'delete' )->andReturnUsing(
            function ( $table, $where ) use ( $rows, $calls ) {
                $calls->log[] = array( 'delete', $where['meta_value'], null );
                return $rows;
            }
        );
        Functions\when( 'wp_cache_delete' )->justReturn( true );
        Functions\when( 'maybe_serialize' )->alias( 'serialize' );
        return $calls;
    }

    /**
     * With no go-back to honor, revert refuses rather than guessing a
     * destination.
     */
    public function test_revert_failed_agent_stage_refuses_without_a_resolvable_origin(): void
    {
        $manager = Mockery::mock( StatusManager::class )->makePartial();
        $manager->shouldReceive( 'get_agent_revert_stage' )->with( 42 )->andReturn( null );
        $manager->shouldReceive( 'transition' )->never();

        $result = $manager->revert_failed_agent_stage( 42 );

        $this->assertInstanceOf( 'WP_Error', $result );
        $this->assertSame( 'no_agent_revert', $result->get_error_code() );
    }
}
