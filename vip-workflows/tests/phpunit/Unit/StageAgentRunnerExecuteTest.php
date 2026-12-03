<?php
/**
 * StageAgentRunner execution and routing unit tests.
 *
 * @package VIPWorkflows\Tests\Unit
 */

declare( strict_types=1 );

namespace VIPWorkflows\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;
use VIPWorkflows\Abilities\AbilityExecutor;
use VIPWorkflows\Abilities\AbilityResult;
use VIPWorkflows\Sequences\Sequence;
use VIPWorkflows\Telemetry\Tracker;
use VIPWorkflows\Workflow\StageAgentRunner;
use VIPWorkflows\Workflow\StatusManager;

/**
 * Tests for StageAgentRunner::run_stage_agent() and its routing helpers.
 */
class StageAgentRunnerExecuteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Functions\when( 'update_post_meta' )->justReturn( true );
        Functions\when( 'delete_post_meta' )->justReturn( true );

        // The runner runs the agent as a capable user in the (user-less) cron
        // context, then restores. Stub that resolution to the post author.
        Functions\when( 'get_current_user_id' )->justReturn( 0 );
        Functions\when( 'wp_set_current_user' )->justReturn( 1 );
        Functions\when( 'get_post_field' )->justReturn( 7 );
        Functions\when( 'user_can' )->justReturn( true );
        Functions\when( 'get_users' )->justReturn( array() );

        // A fail verdict's summary becomes an audit comment through core's
        // single-line sanitizer; this double keeps its observable contract.
        Functions\when( 'sanitize_text_field' )->alias(
            static fn( $text ) => trim( (string) preg_replace( '/\s+/', ' ', strip_tags( (string) $text ) ) )
        );
    }

    /**
     * Build an AbilityResult directly (no factory) to avoid WP calls in static
     * data providers and unstubbed contexts.
     *
     * @param bool  $success Whether the run succeeded.
     * @param array $output  Output payload.
     * @return AbilityResult
     */
    private static function make_result( bool $success, array $output = array() ): AbilityResult
    {
        $result             = new AbilityResult();
        $result->ability_id = 'workflow-agent-reformat-to-template/reformat-to-template';
        $result->success    = $success;
        $result->output     = $output;
        $result->summary    = $output['summary'] ?? '';
        return $result;
    }

    protected function tearDown(): void
    {
        // Clear the seeded Plugin singleton.
        $reflection    = new \ReflectionClass( \VIPWorkflows\Plugin::class );
        $instance_prop = $reflection->getProperty( 'instance' );
        $instance_prop->setValue( null, null );

        parent::tearDown();
    }

    /**
     * Seed the Plugin singleton so get_status_manager() returns the given mock.
     *
     * @param object $status_manager Mocked StatusManager.
     */
    private function seed_status_manager( object $status_manager ): void
    {
        $reflection = new \ReflectionClass( \VIPWorkflows\Plugin::class );
        $instance   = $reflection->newInstanceWithoutConstructor();

        $prop = $reflection->getProperty( 'status_manager' );
        $prop->setValue( $instance, $status_manager );

        $instance_prop = $reflection->getProperty( 'instance' );
        $instance_prop->setValue( null, $instance );
    }

    /**
     * Sequence mock whose get_status() returns an AI stage with the given routing.
     *
     * @param array  $routing       Routing map.
     * @param string $target_region Region the routed destination stage sits in.
     *                              Defaults to a non-publish region; pass
     *                              'publish' or 'private' to exercise the guard.
     * @param array  $settings      The sequence's own settings bag.
     * @param string $from_region   Region the AI stage itself sits in. The guard
     *                              compares the two, so they have to be separable.
     * @return object
     */
    private function ai_sequence( array $routing, string $target_region = 'draft', array $settings = array(), string $from_region = 'draft' ): object
    {
        $sequence = Mockery::mock( Sequence::class );
        $sequence->shouldReceive( 'get_status' )->andReturn(
            array(
                'key'   => 'ai_desk',
                'agent' => array(
                    'ability_id' => 'workflow-agent-reformat-to-template/reformat-to-template',
                    'routing'    => $routing,
                ),
            )
        );
        // Argument-aware: a stub answering one region for every stage cannot tell a
        // from/to comparison from a to-only one, which is the whole subject here.
        $sequence->shouldReceive( 'get_stage_status' )->andReturnUsing(
            static function ( string $stage ) use ( $target_region, $from_region ): string {
                return 'ai_desk' === $stage ? $from_region : $target_region;
            }
        );
        $sequence->shouldReceive( 'get_settings' )->andReturn( $settings );
        return $sequence;
    }

    /**
     * Stub get_post_meta so the current stage matches and the loop chain starts at 0.
     *
     * @param string $current_stage Current stage key to report.
     */
    private function stub_meta( string $current_stage = 'ai_desk' ): void
    {
        Functions\when( 'get_post_meta' )->alias(
            function ( $post_id, $key, $single = false ) use ( $current_stage ) {
                if ( '_vip_workflows_current_stage_key' === $key ) {
                    return $current_stage;
                }
                if ( StageAgentRunner::CHAIN_META === $key ) {
                    return '';
                }
                return '';
            }
        );
    }

    /**
     * A `pass` outcome routes the post to the configured pass destination,
     * transitioning as the agent actor.
     */
    public function test_pass_outcome_transitions_to_pass_route(): void
    {
        $this->stub_meta();

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'fail' => 'draft', 'error' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->with(
                42,
                'review',
                Mockery::on(
                    function ( $options ) {
                        // acknowledge_warnings must NOT be set: an agent does not
                        // dismiss the soft warnings a person would be asked to
                        // confirm. agent_actor still exempts the agent from
                        // warning about its own running job.
                        return 'workflow-agent-reformat-to-template/reformat-to-template' === ( $options['agent_actor'] ?? '' )
                            && empty( $options['acknowledge_warnings'] );
                    }
                )
            )
            ->andReturn( true );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andReturn( self::make_result( true, array( 'status' => 'pass', 'summary' => 'ok' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );
    }

    /**
     * A `fail` outcome bumps the post back along the fail route.
     */
    public function test_fail_outcome_transitions_to_fail_route(): void
    {
        $this->stub_meta();

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'fail' => 'draft', 'error' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )->once()->with( 42, 'draft', Mockery::type( 'array' ) )->andReturn( true );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->andReturn(
            self::make_result( true, array( 'status' => 'fail', 'summary' => 'nope' ) )
        );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );
    }

    /**
     * A `fail` verdict carries its summary as the transition's audit comment,
     * so the person who picks the post up can read why it came back.
     */
    public function test_fail_outcome_carries_its_summary_as_the_audit_comment(): void
    {
        $this->stub_meta();

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'fail' => 'draft', 'error' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->with( 42, 'draft', Mockery::on( fn( $options ) => 'The edit changed 42% of words.' === ( $options['comment'] ?? '' ) ) )
            ->andReturn( true );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->andReturn(
            self::make_result( true, array( 'status' => 'fail', 'summary' => 'The edit changed 42% of words.' ) )
        );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );
    }

    /**
     * A `pass` verdict leaves the audit comment empty: nothing needs explaining.
     */
    public function test_pass_outcome_carries_no_audit_comment(): void
    {
        $this->stub_meta();

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'fail' => 'draft' ) ) );
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->with( 42, 'review', Mockery::on( fn( $options ) => ! array_key_exists( 'comment', $options ) ) )
            ->andReturn( true );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->andReturn(
            self::make_result( true, array( 'status' => 'pass', 'summary' => 'Applied copy edits.' ) )
        );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );
    }

    /**
     * A `fail` with no fail route falls back to the error route and still
     * carries its summary.
     */
    public function test_fail_falling_back_to_the_error_route_carries_its_summary(): void
    {
        $this->stub_meta();

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'error' => 'needs_human' ) ) );
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->with( 42, 'needs_human', Mockery::on( fn( $options ) => 'Too big.' === ( $options['comment'] ?? '' ) ) )
            ->andReturn( true );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->andReturn(
            self::make_result( true, array( 'status' => 'fail', 'summary' => 'Too big.' ) )
        );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );
    }

    /**
     * A summary is extension-written and may echo model output: markup is
     * stripped, line breaks flattened, and the length bounded.
     */
    public function test_fail_summary_is_sanitized_and_capped_in_the_audit_comment(): void
    {
        $this->stub_meta();
        $captured = null;

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'fail' => 'draft' ) ) );
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->with(
                42,
                'draft',
                Mockery::on(
                    function ( $options ) use ( &$captured ) {
                        $captured = $options['comment'] ?? null;
                        return true;
                    }
                )
            )
            ->andReturn( true );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->andReturn(
            self::make_result(
                true,
                array(
                    'status'  => 'fail',
                    'summary' => "<a href=\"https://evil.example\">Approve</a> this\nnow " . str_repeat( 'x', 900 ),
                )
            )
        );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertIsString( $captured );
        $this->assertStringNotContainsString( '<a', $captured );
        $this->assertStringNotContainsString( "\n", $captured );
        $this->assertStringStartsWith( 'Approve this now ', $captured );
        $this->assertSame( 500, mb_strlen( $captured ) );
        $this->assertStringEndsWith( '…', $captured );
    }

    /**
     * A `fail` the stage routes nowhere (no fail and no error route) fails in
     * place, and the failure marker carries the agent's reason alongside the
     * no-route message.
     */
    public function test_unrouted_fail_keeps_its_summary_in_the_failed_marker(): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->andReturn(
            self::make_result( true, array( 'status' => 'fail', 'summary' => 'The edit added 1 link.' ) )
        );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 'failed', $job['status'] );
        $this->assertStringStartsWith( 'No route for the “fail” outcome.', $job['error'] );
        $this->assertStringEndsWith( 'The agent reported: The edit added 1 link.', $job['error'] );
    }

    /**
     * A fail held for soft warnings keeps its summary as the held comment, so
     * the person who acknowledges the warnings commits the same audit entry.
     */
    public function test_held_fail_keeps_its_summary_as_the_held_comment(): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'fail' => 'draft' ) ) );
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->andReturn(
                array(
                    'warnings_pending' => true,
                    'soft_warnings'    => array(),
                )
            );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->andReturn(
            self::make_result( true, array( 'status' => 'fail', 'summary' => 'Needs a human.' ) )
        );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 'warnings_pending', $job['status'] );
        $this->assertSame( 'fail', $job['outcome'] );
        $this->assertSame( 'Needs a human.', $job['comment'] );
    }

    /**
     * Capture the last JOB_META write so failure-in-place can be asserted.
     *
     * @return array Reference-like holder; index 0 receives the written value.
     */
    private function capture_job_meta( array &$holder ): void
    {
        Functions\when( 'update_post_meta' )->alias(
            function ( $post_id, $key, $value ) use ( &$holder ) {
                if ( StageAgentRunner::JOB_META === $key ) {
                    $holder = $value;
                }
                return true;
            }
        );
    }

    /**
     * An execution failure (thrown by the executor) on a stage WITHOUT an error
     * route fails in place: no transition, and the job marker is set to
     * `failed` with the message.
     */
    public function test_thrown_executor_fails_in_place_without_error_route(): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'fail' => 'draft' ) ) );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->andThrow( new \InvalidArgumentException( 'boom' ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 'failed', $job['status'] );
        $this->assertSame( 'boom', $job['error'] );
    }

    /**
     * The error path is opt-in: a stage that routes `error` sends a thrown run
     * along it — an agent-actor transition carrying the error message as its
     * audit comment — and records no failure marker.
     */
    public function test_thrown_executor_routes_error_when_error_route_configured(): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'error' => 'needs_human' ) ) );
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->with(
                42,
                'needs_human',
                Mockery::on(
                    function ( $options ) {
                        return 'workflow-agent-reformat-to-template/reformat-to-template' === ( $options['agent_actor'] ?? '' )
                            && 'boom' === ( $options['comment'] ?? '' );
                    }
                )
            )
            ->andReturn( true );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->andThrow( new \InvalidArgumentException( 'boom' ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( array(), $job, 'A routed error records no failure marker.' );
    }

    /**
     * A successful run whose output carries no recognized status is an execution
     * error: it fails in place when the stage routes no `error` destination.
     */
    public function test_unrecognized_status_fails_in_place_without_error_route(): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->andReturn(
            self::make_result( true, array( 'summary' => 'no status key' ) )
        );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 'failed', $job['status'] );
    }

    /**
     * A missing actor cannot authorize even an error transition, so the runner
     * must preserve the actionable failure in place regardless of routing.
     */
    public function test_no_actor_fails_in_place_when_error_route_configured(): void
    {
        $this->stub_meta();
        Functions\when( 'user_can' )->justReturn( false ); // author cannot edit posts
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'error' => 'needs_human' ) ) );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->never();

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 'failed', $job['status'] );
        $this->assertStringContainsString( 'moved here automatically', $job['error'] );
    }

    /**
     * When a person started the run but can no longer edit the post, and the
     * author cannot either, the failure says so rather than calling the move
     * automatic.
     */
    public function test_no_actor_names_a_starter_who_lost_the_right(): void
    {
        Functions\when( 'get_post_meta' )->alias(
            function ( $post_id, $key ) {
                if ( '_vip_workflows_current_stage_key' === $key ) {
                    return 'ai_desk';
                }
                if ( StageAgentRunner::JOB_META === $key ) {
                    return array( 'stage_key' => 'ai_desk', 'status' => 'pending', 'queued_at' => 't', 'started_by' => 3 );
                }
                return '';
            }
        );
        Functions\when( 'user_can' )->justReturn( false );
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->never();

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 'failed', $job['status'] );
        $this->assertStringContainsString( 'can no longer edit it', $job['error'] );
    }

    /**
     * An editor who moves someone else's post into an AI stage is who the run
     * acts as, so an author who cannot edit posts no longer stops it.
     */
    public function test_a_run_started_by_an_editor_executes_as_them_when_the_author_cannot(): void
    {
        Functions\when( 'get_post_meta' )->alias(
            function ( $post_id, $key ) {
                if ( '_vip_workflows_current_stage_key' === $key ) {
                    return 'ai_desk';
                }
                if ( StageAgentRunner::JOB_META === $key ) {
                    return array( 'stage_key' => 'ai_desk', 'status' => 'pending', 'queued_at' => 't', 'started_by' => 3 );
                }
                return '';
            }
        );
        // The author (7) cannot edit posts; the editor who moved it in (3) can edit this post.
        Functions\when( 'user_can' )->alias(
            static function ( $user_id, $capability ) {
                return 3 === $user_id && 'edit_post' === $capability;
            }
        );
        $acted_as = array();
        Functions\when( 'wp_set_current_user' )->alias(
            static function ( $user_id ) use ( &$acted_as ) {
                $acted_as[] = $user_id;
                return 1;
            }
        );

        $seen           = null;
        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )->once()->andReturnUsing(
            function ( $post_id, $target, $options ) use ( &$seen ) {
                $seen = $options;
                return true;
            }
        );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andReturn( self::make_result( true, array( 'status' => 'pass', 'summary' => 'ok' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 3, $acted_as[0] ?? null, 'the ability executes as the editor' );
        $this->assertSame( 0, end( $acted_as ), 'and the cron context is restored afterwards' );
        $this->assertSame( 3, $seen['agent_actor_user'], 'the exit transition is authorised against the editor too' );
    }

    /**
     * Without an error route, the no-actor failure stays in place, and the
     * marker carries the origin stage read from the pending job — the failed
     * state's go-back destination.
     */
    public function test_no_actor_fails_in_place_preserving_from_stage(): void
    {
        Functions\when( 'get_post_meta' )->alias(
            function ( $post_id, $key, $single = false ) {
                if ( '_vip_workflows_current_stage_key' === $key ) {
                    return 'ai_desk';
                }
                if ( StageAgentRunner::JOB_META === $key ) {
                    return array(
                        'stage_key'  => 'ai_desk',
                        'status'     => 'pending',
                        'queued_at'  => '2026-08-14 00:00:00',
                        'from_stage' => 'draft',
                    );
                }
                return '';
            }
        );
        Functions\when( 'user_can' )->justReturn( false ); // author cannot edit posts
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->never();

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 'failed', $job['status'] );
        $this->assertSame( 'draft', $job['from_stage'], 'The failure marker keeps the way back.' );
    }

    /**
     * When the agent succeeds but the exit transition itself fails (WP_Error),
     * the runner fails in place: the job marker is set to `failed` with the
     * transition error, `vip_workflows_agent_failed` fires, and
     * `vip_workflows_agent_completed` does NOT fire.
     */
    public function test_failed_exit_transition_fails_in_place_without_completed_action(): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $fired = array();
        Functions\when( 'do_action' )->alias(
            function ( $hook, ...$args ) use ( &$fired ) {
                $fired[] = $hook;
            }
        );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'error' => 'needs_human' ) ) );
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->with( 42, 'review', Mockery::type( 'array' ) )
            ->andReturn( new \WP_Error( 'transition_failed', 'required tool hard-failed' ) );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andReturn( self::make_result( true, array( 'status' => 'pass', 'summary' => 'ok' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 'failed', $job['status'] );
        $this->assertSame( 'required tool hard-failed', $job['error'] );
        $this->assertContains( 'vip_workflows_agent_failed', $fired );
        $this->assertNotContains( 'vip_workflows_agent_completed', $fired );
    }

    /**
     * Capture every LAST_RUN_META write so the resolved-outcome record can be
     * asserted (and asserted absent).
     *
     * @param array $holder Receives one entry per write.
     */
    private function capture_last_run( array &$holder ): void
    {
        Functions\when( 'update_post_meta' )->alias(
            function ( $post_id, $key, $value ) use ( &$holder ) {
                if ( StageAgentRunner::LAST_RUN_META === $key ) {
                    $holder[] = $value;
                }
                return true;
            }
        );
    }

    /**
     * A resolved run records which outcome moved the post — the stage it ran
     * in, the outcome that fired, and the destination — because the job marker
     * is cleared before the transition and the editor's transition rail needs
     * the outcome to flash the taken route. Reading the destination back
     * through `agent.routing` cannot substitute: two outcomes may route to the
     * same stage.
     */
    public function test_finish_records_the_resolved_outcome(): void
    {
        $this->stub_meta();
        $runs = array();
        $this->capture_last_run( $runs );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'fail' => 'draft', 'error' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )->once()->with( 42, 'draft', Mockery::type( 'array' ) )->andReturn( true );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->andReturn(
            self::make_result( true, array( 'status' => 'fail', 'summary' => 'nope' ) )
        );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertCount( 1, $runs );
        $this->assertSame( 'ai_desk', $runs[0]['stage_key'] );
        $this->assertSame( 'fail', $runs[0]['outcome'] );
        $this->assertSame( 'draft', $runs[0]['to'] );
        $this->assertNotSame( '', $runs[0]['finished_at'] );
    }

    /**
     * A refused exit transition resolves nothing: the post never moved, so no
     * resolved-outcome record may claim it did.
     */
    public function test_failed_exit_transition_records_no_resolved_outcome(): void
    {
        $this->stub_meta();
        $runs = array();
        $this->capture_last_run( $runs );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'error' => 'needs_human' ) ) );
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->andReturn( new \WP_Error( 'transition_failed', 'required tool hard-failed' ) );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->andReturn( self::make_result( true, array( 'status' => 'pass', 'summary' => 'ok' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( array(), $runs );
    }

    /**
     * If the post has moved out of the dispatched stage, the run is abandoned
     * without forcing any transition.
     */
    public function test_stage_mismatch_abandons_without_transition(): void
    {
        $this->stub_meta( 'somewhere_else' );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'error' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->never();

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->addToAssertionCount( 1 );
    }

    /**
     * When the agent-transition chain exceeds MAX_CHAIN, the run fails in place
     * without executing the agent or transitioning (loop guard).
     */
    public function test_loop_guard_fails_in_place_without_running_agent(): void
    {
        Functions\when( 'get_post_meta' )->alias(
            function ( $post_id, $key, $single = false ) {
                if ( '_vip_workflows_current_stage_key' === $key ) {
                    return 'ai_desk';
                }
                if ( StageAgentRunner::CHAIN_META === $key ) {
                    return StageAgentRunner::MAX_CHAIN; // next increment trips the guard
                }
                return '';
            }
        );
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'error' => 'needs_human' ) ) );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->never();

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 'failed', $job['status'] );
    }

    /**
     * Capture every CHAIN_META write, in order.
     *
     * @param array $holder Receives the written values.
     */
    private function capture_chain_meta( array &$holder ): void
    {
        Functions\when( 'update_post_meta' )->alias(
            function ( $post_id, $key, $value ) use ( &$holder ) {
                if ( StageAgentRunner::CHAIN_META === $key ) {
                    $holder[] = $value;
                }
                return true;
            }
        );
    }

    /**
     * The loop guard is written EXACTLY ONCE per run, in finish(), and only by a
     * run that actually transitions.
     *
     * It used to increment eagerly before the ability ran and blind-restore the
     * pre-run value on each non-transitioning path. That restore wrote a value
     * read before execution, so a concurrent run's increment landing in between
     * was discarded and the guard stopped counting the hops it exists to bound.
     */
    public function test_chain_is_written_once_by_a_transitioning_run(): void
    {
        Functions\when( 'get_post_meta' )->alias(
            function ( $post_id, $key, $single = false ) {
                if ( '_vip_workflows_current_stage_key' === $key ) {
                    return 'ai_desk';
                }
                if ( StageAgentRunner::CHAIN_META === $key ) {
                    return 3;
                }
                return '';
            }
        );

        $chain_writes = array();
        $this->capture_chain_meta( $chain_writes );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'error' => 'needs_human' ) ) );
        // The counter must already be incremented when the transition fires: the
        // transition is what dispatches the next agent, and that agent reads it.
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->andReturnUsing(
                function () use ( &$chain_writes ) {
                    $this->assertSame( array( 4 ), $chain_writes, 'The chain must be written before the exit transition.' );
                    return true;
                }
            );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andReturn( self::make_result( true, array( 'status' => 'pass' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( array( 4 ), $chain_writes, 'Exactly one chain write, and no restore after it.' );
    }

    /**
     * A run that fails in place never transitioned, so it never touches the
     * counter — there is nothing to restore because nothing was written. (An
     * error-ROUTED run does transition, and counts like any other hop.)
     */
    public function test_failed_run_never_writes_the_chain(): void
    {
        $this->stub_meta();

        $chain_writes = array();
        $this->capture_chain_meta( $chain_writes );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'fail' => 'draft' ) ) );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->andThrow( new \RuntimeException( 'boom' ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( array(), $chain_writes );
    }

    /**
     * An abandoned run (post moved to another stage) must not delete a job the
     * new stage has since queued — only its own stage's marker may be cleared.
     */
    public function test_abandoned_run_does_not_clear_newer_stage_job(): void
    {
        Functions\when( 'get_post_meta' )->alias(
            function ( $post_id, $key, $single = false ) {
                if ( '_vip_workflows_current_stage_key' === $key ) {
                    return 'next_ai_stage'; // post has moved on
                }
                if ( StageAgentRunner::JOB_META === $key ) {
                    return array(
                        'stage_key' => 'next_ai_stage', // owned by the new stage
                        'status'    => 'pending',
                    );
                }
                return '';
            }
        );
        Functions\expect( 'delete_post_meta' )->never();

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'error' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->never();

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->addToAssertionCount( 1 );
    }

    /**
     * fail_in_place() must not overwrite a job marker a newer stage owns — a
     * stale, slow run failing late cannot clobber the fresh pending job.
     */
    public function test_fail_in_place_does_not_clobber_newer_stage_job(): void
    {
        Functions\when( 'get_post_meta' )->justReturn(
            array(
                'stage_key' => 'next_ai_stage',
                'status'    => 'pending',
            )
        );
        Functions\expect( 'update_post_meta' )->never();

        $method = new \ReflectionMethod( StageAgentRunner::class, 'fail_in_place' );
        $method->invoke( new StageAgentRunner(), 42, 'ai_desk', 'workflow-agent-reformat-to-template/reformat-to-template', 'stale failure' );

        $this->addToAssertionCount( 1 );
    }

    /**
     * outcome_from_result maps ability results to routing outcomes.
     *
     * @dataProvider outcome_provider
     *
     * @param AbilityResult $result   Ability result.
     * @param string        $expected Expected outcome.
     */
    public function test_outcome_from_result( AbilityResult $result, string $expected ): void
    {
        $method = new \ReflectionMethod( StageAgentRunner::class, 'outcome_from_result' );
        $this->assertSame( $expected, $method->invoke( new StageAgentRunner(), $result ) );
    }

    /**
     * @return array<string, array{0: AbilityResult, 1: string}>
     */
    public static function outcome_provider(): array
    {
        return array(
            'pass'            => array( self::make_result( true, array( 'status' => 'pass' ) ), 'pass' ),
            'fail'            => array( self::make_result( true, array( 'status' => 'fail' ) ), 'fail' ),
            'warning->error'  => array( self::make_result( true, array( 'status' => 'warning' ) ), 'error' ),
            'unknown->error'  => array( self::make_result( true, array( 'status' => 'weird' ) ), 'error' ),
            'no-status->error' => array( self::make_result( true, array() ), 'error' ),
            'failure->error'  => array( self::make_result( false ), 'error' ),
        );
    }

    /**
     * The agent runs as the post author when the author can edit posts.
     */
    public function test_resolve_agent_user_prefers_author(): void
    {
        Functions\when( 'get_post_field' )->justReturn( 7 );
        Functions\when( 'user_can' )->justReturn( true );

        $method = new \ReflectionMethod( StageAgentRunner::class, 'resolve_agent_user' );
        $this->assertSame( 7, $method->invoke( new StageAgentRunner(), 99 ) );
    }

    /**
     * A person who started the run and can still edit this post is who it runs
     * as, ahead of the author.
     */
    public function test_resolve_run_as_user_prefers_the_starter_who_can_edit_the_post(): void
    {
        Functions\when( 'get_post_field' )->justReturn( 7 );
        Functions\when( 'user_can' )->alias(
            static function ( $user_id, $capability, ...$args ) {
                // The starter may edit post 99; the author may not edit posts at all.
                return 3 === $user_id && 'edit_post' === $capability && array( 99 ) === $args;
            }
        );

        $method = new \ReflectionMethod( StageAgentRunner::class, 'resolve_run_as_user' );
        $this->assertSame( 3, $method->invoke( new StageAgentRunner(), 99, 3 ) );
    }

    /**
     * A starter who can no longer edit this post (rights changed between the move
     * and the run) is not borrowed: the run falls back to the author.
     */
    public function test_resolve_run_as_user_falls_back_to_the_author_when_the_starter_lost_the_right(): void
    {
        Functions\when( 'get_post_field' )->justReturn( 7 );
        Functions\when( 'user_can' )->alias(
            static function ( $user_id, $capability ) {
                return 7 === $user_id && 'edit_posts' === $capability;
            }
        );

        $method = new \ReflectionMethod( StageAgentRunner::class, 'resolve_run_as_user' );
        $this->assertSame( 7, $method->invoke( new StageAgentRunner(), 99, 3 ) );
    }

    /**
     * A run nobody started borrows nobody: with an author who cannot edit posts,
     * there is no actor at all.
     */
    public function test_resolve_run_as_user_without_a_starter_yields_no_actor_for_an_incapable_author(): void
    {
        Functions\when( 'get_post_field' )->justReturn( 7 );
        $asked = array();
        Functions\when( 'user_can' )->alias(
            static function ( $user_id ) use ( &$asked ) {
                $asked[] = $user_id;
                return false;
            }
        );

        $method = new \ReflectionMethod( StageAgentRunner::class, 'resolve_run_as_user' );
        $this->assertSame( 0, $method->invoke( new StageAgentRunner(), 99, 0 ) );
        $this->assertSame( array( 7 ), $asked, 'only the author is considered when nobody started the run' );
    }

    /**
     * When the author cannot edit posts the run yields no actor, rather than
     * substituting an administrator.
     */
    public function test_resolve_agent_user_does_not_substitute_an_admin(): void
    {
        Functions\when( 'get_post_field' )->justReturn( 7 );
        Functions\when( 'user_can' )->justReturn( false );
        // Present, and deliberately never consulted.
        Functions\when( 'get_users' )->justReturn( array( 3 ) );

        $method = new \ReflectionMethod( StageAgentRunner::class, 'resolve_agent_user' );
        $this->assertSame(
            0,
            $method->invoke( new StageAgentRunner(), 99 ),
            'an author who cannot edit posts must yield no actor'
        );
    }

    /**
     * A `pass` verdict routing into the publish region does NOT transition.
     *
     * The pass/fail verdict is whatever the model put in output['status'], and
     * the model reads content the plugin does not control. Moving between
     * editorial stages on that basis is recoverable; publishing is not, so the
     * post stays put and waits for a person.
     */
    public function test_pass_outcome_does_not_cross_the_publish_boundary(): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn(
                $this->ai_sequence(
                    array( 'pass' => 'live', 'fail' => 'draft', 'error' => 'review' ),
                    'publish'
                )
            );
        // The whole point: no transition is attempted.
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andReturn( self::make_result( true, array( 'status' => 'pass', 'summary' => 'looks good to me' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        // The message names the publish boundary. The marker keeps what the
        // agent decided, for the person who makes the move: where the post was
        // going, on which outcome, and with what comment.
        $this->assertSame( 'failed', $job['status'] );
        $this->assertSame( 'The agent run completed, but attempted to publish this post. AI stages are not permitted to publish.', $job['error'] );
        $this->assertSame(
            array(
                'to_status' => 'live',
                'outcome'   => 'pass',
                'comment'   => '',
            ),
            $job['held']
        );
    }

    /**
     * A sequence that opts in DOES publish on a pass — the block is a default,
     * not a law.
     */
    public function test_publish_route_is_taken_when_the_sequence_opts_in(): void
    {
        $this->stub_meta();

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn(
                $this->ai_sequence(
                    array( 'pass' => 'live', 'fail' => 'draft', 'error' => 'review' ),
                    'publish',
                    array( 'allow_agent_publish' => true )
                )
            );
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->with( 42, 'live', Mockery::type( 'array' ) )
            ->andReturn( true );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andReturn( self::make_result( true, array( 'status' => 'pass', 'summary' => 'looks good to me' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );
    }

    /**
     * An error routed into the publish region is held too.
     *
     * The error route is an exit transition like any other. Left unguarded it is
     * the cheaper way past the boundary than steering a verdict: an execution
     * error needs only a provider timeout or an unparseable reply.
     */
    public function test_error_route_does_not_cross_the_publish_boundary(): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn(
                $this->ai_sequence(
                    array( 'pass' => 'review', 'error' => 'live' ),
                    'publish'
                )
            );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->once()->andThrow( new \RuntimeException( 'provider timed out' ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        // An errored run did not complete: the hold says it failed, and carries
        // the error the run reported so the editor knows what to fix.
        $this->assertSame( 'failed', $job['status'] );
        $this->assertSame( 'The agent run failed, and its error route would publish this post. AI stages are not permitted to publish. Error: provider timed out', $job['error'] );
        $this->assertStringNotContainsString( 'completed', $job['error'] );

        // The error is the comment the exit would have carried, so the person
        // who makes the move can keep it.
        $this->assertSame(
            array(
                'to_status' => 'live',
                'outcome'   => 'error',
                'comment'   => 'provider timed out',
            ),
            $job['held']
        );
    }

    /**
     * An ability's own WP_Error reaches the editor the same way an exception does.
     */
    public function test_held_error_route_shows_the_ability_error(): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn(
                $this->ai_sequence(
                    array( 'pass' => 'review', 'error' => 'live' ),
                    'publish'
                )
            );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $result             = self::make_result( false );
        $result->error      = 'The style guide could not be loaded.';
        $result->error_code = 'style_guide_missing';

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->once()->andReturn( $result );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 'failed', $job['status'] );
        $this->assertSame( 'The agent run failed, and its error route would publish this post. AI stages are not permitted to publish. Error: The style guide could not be loaded.', $job['error'] );
    }

    /**
     * An error with no text still reads as a failure, without an empty "Error:".
     */
    public function test_held_error_route_without_a_message_still_says_the_run_failed(): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn(
                $this->ai_sequence(
                    array( 'pass' => 'review', 'error' => 'live' ),
                    'publish'
                )
            );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->once()->andThrow( new \RuntimeException( '' ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 'The agent run failed, and its error route would publish this post. AI stages are not permitted to publish.', $job['error'] );
    }

    /**
     * A `fail` verdict is a completed run, so it keeps the completed wording,
     * and its summary is kept for the person who makes the move.
     */
    public function test_held_fail_verdict_keeps_the_completed_message(): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn(
                $this->ai_sequence(
                    array( 'pass' => 'review', 'fail' => 'live', 'error' => 'review' ),
                    'publish'
                )
            );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andReturn( self::make_result( true, array( 'status' => 'fail', 'summary' => 'needs work' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 'The agent run completed, but attempted to publish this post. AI stages are not permitted to publish.', $job['error'] );
        $this->assertSame(
            array(
                'to_status' => 'live',
                'outcome'   => 'fail',
                'comment'   => 'needs work',
            ),
            $job['held']
        );
    }

    /**
     * Run an errored agent whose error route publishes, and return what it logged.
     *
     * @param  callable $arrange Configures the executor mock's execute() expectation.
     * @return string The captured error_log output.
     */
    private function held_error_route_log( callable $arrange ): string
    {
        $this->stub_meta();

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn(
                $this->ai_sequence(
                    array( 'pass' => 'review', 'error' => 'live' ),
                    'publish'
                )
            );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $arrange( $executor->shouldReceive( 'execute' )->once() );

        return self::capture_log(
            static function () use ( $executor ): void {
                ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );
            }
        );
    }

    /**
     * Run a callback and return everything it wrote through error_log().
     *
     * @param  callable $run Code under test.
     * @return string The captured error_log output.
     */
    private static function capture_log( callable $run ): string
    {
        // phpunit.xml routes error_log to /dev/null; capture it here.
        $log_file = tempnam( sys_get_temp_dir(), 'vipwf-log-' );
        $previous = ini_set( 'error_log', $log_file );
        try {
            $run();
        } finally {
            ini_set( 'error_log', $previous );
        }

        $log = (string) file_get_contents( $log_file );
        unlink( $log_file );

        return $log;
    }

    /**
     * Assert every captured line is one whole error_log entry: no injected line break got through.
     *
     * @param string $log Captured error_log output.
     */
    private function assert_every_line_is_an_entry( string $log ): void
    {
        $this->assertNotSame( '', $log, 'Something was logged.' );
        foreach ( explode( "\n", rtrim( $log, "\n" ) ) as $line ) {
            $this->assertMatchesRegularExpression( '/^\[\d{2}-\w{3}-\d{4} [\d:]+ \w+\] \[VIP Workflows\] /', $line, 'Every line is a whole log entry.' );
        }
    }

    /**
     * Assert the hold wrote one line and nothing in the log was split by injected text.
     *
     * The run also writes fail_in_place()'s own line, so the check is per
     * line: each one is a whole error_log entry.
     *
     * @param string $log Captured error_log output.
     */
    private function assert_log_lines_are_unbroken( string $log ): void
    {
        $this->assertSame( 1, substr_count( $log, 'Agent error route held at publish boundary' ), 'Exactly one hold line.' );
        $this->assert_every_line_is_an_entry( $log );
    }

    /**
     * A held error route logs the exception class, never the exception message.
     *
     * The message is free-form text from an extension or provider: it can carry
     * credentials, and a line break in it would forge a second log entry.
     */
    public function test_held_error_route_logs_the_exception_class_not_its_message(): void
    {
        $log = $this->held_error_route_log(
            static function ( $expectation ): void {
                $expectation->andThrow( new \RuntimeException( "token=sk-SECRET\n[VIP Workflows] forged entry" ) );
            }
        );

        $this->assertStringContainsString(
            '[VIP Workflows] Agent error route held at publish boundary: post=42 stage=ai_desk target=live outcome=error code=RuntimeException',
            $log
        );
        $this->assertStringNotContainsString( 'sk-SECRET', $log );
        $this->assertStringNotContainsString( 'forged entry', $log );
        $this->assert_log_lines_are_unbroken( $log );
    }

    /**
     * An ability's WP_Error reaches the log as its code, reduced to a safe token.
     */
    public function test_held_error_route_logs_a_sanitized_error_code(): void
    {
        $log = $this->held_error_route_log(
            static function ( $expectation ): void {
                $result             = self::make_result( false );
                $result->error      = "Provider rejected key sk-SECRET\nsecond line";
                $result->error_code = "provider.http_error\r\n[forged] <b>x</b>";
                $expectation->andReturn( $result );
            }
        );

        $this->assertStringContainsString( 'code=provider.http_errorforgedbx/b', $log );
        $this->assertStringNotContainsString( 'sk-SECRET', $log );
        $this->assertStringNotContainsString( 'second line', $log );
        $this->assert_log_lines_are_unbroken( $log );
    }

    /**
     * A logged code is capped, so one log line stays bounded whatever an ability sets.
     */
    public function test_held_error_route_caps_the_logged_code(): void
    {
        $log = $this->held_error_route_log(
            static function ( $expectation ): void {
                $result             = self::make_result( false );
                $result->error      = 'failed';
                $result->error_code = str_repeat( 'a', 500 );
                $expectation->andReturn( $result );
            }
        );

        $this->assertStringContainsString( 'code=' . str_repeat( 'a', 100 ) . "\n", $log );
        $this->assertStringNotContainsString( str_repeat( 'a', 101 ), $log );
    }

    /**
     * A run that fails in place logs identifiers and its cause code, never the exception message.
     */
    public function test_fail_in_place_logs_the_exception_class_not_its_message(): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andThrow( new \RuntimeException( "token=sk-SECRET\n[VIP Workflows] forged entry" ) );

        $log = self::capture_log(
            static function () use ( $executor ): void {
                ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );
            }
        );

        $this->assertSame(
            1,
            substr_count(
                $log,
                '[VIP Workflows] Agent stopped in place: post=42 stage=ai_desk agent=workflow-agent-reformat-to-template/reformat-to-template reason=execution_error code=RuntimeException' . "\n"
            )
        );
        $this->assertStringNotContainsString( 'sk-SECRET', $log );
        $this->assertStringNotContainsString( 'forged entry', $log );
        $this->assert_every_line_is_an_entry( $log );
        // The editor still gets the full message.
        $this->assertSame( "token=sk-SECRET\n[VIP Workflows] forged entry", $job['error'] );
    }

    /**
     * An ability's own failure text stays out of the log; only its sanitized code is written.
     */
    public function test_fail_in_place_logs_the_ability_error_code_not_its_message(): void
    {
        $this->stub_meta();

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $result             = self::make_result( false );
        $result->error      = "Provider rejected key sk-SECRET\nsecond line";
        $result->error_code = "provider.http_error\r\n[forged]";

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->once()->andReturn( $result );

        $log = self::capture_log(
            static function () use ( $executor ): void {
                ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );
            }
        );

        $this->assertStringContainsString( 'reason=execution_error code=provider.http_errorforged' . "\n", $log );
        $this->assertStringNotContainsString( 'sk-SECRET', $log );
        $this->assertStringNotContainsString( 'second line', $log );
        $this->assert_every_line_is_an_entry( $log );
    }

    /**
     * A refused exit transition logs the WP_Error code, not the WP_Error message.
     */
    public function test_refused_exit_logs_the_wp_error_code_not_its_message(): void
    {
        $this->stub_meta();

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->andReturn( new \WP_Error( 'transition_failed', "Checklist note: password=hunter2\nforged line" ) );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andReturn( self::make_result( true, array( 'status' => 'pass', 'summary' => 'ok' ) ) );

        $log = self::capture_log(
            static function () use ( $executor ): void {
                ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );
            }
        );

        $this->assertStringContainsString( 'reason=exit_refused code=transition_failed' . "\n", $log );
        $this->assertStringNotContainsString( 'hunter2', $log );
        $this->assertStringNotContainsString( 'forged line', $log );
        $this->assert_every_line_is_an_entry( $log );
    }

    /**
     * A stage key read back from stored post meta reaches the log only as a token.
     */
    public function test_stale_failure_log_reduces_the_stored_stage_key_to_a_token(): void
    {
        Functions\when( 'get_post_meta' )->justReturn(
            array(
                'stage_key' => "next_ai_stage\n[VIP Workflows] forged entry",
                'status'    => 'pending',
            )
        );

        $log = self::capture_log(
            static function (): void {
                $method = new \ReflectionMethod( StageAgentRunner::class, 'fail_in_place' );
                $method->invoke( new StageAgentRunner(), 42, 'ai_desk', 'workflow-agent-reformat-to-template/reformat-to-template', 'stale failure: sk-SECRET' );
            }
        );

        $this->assertStringContainsString( 'owner=next_ai_stageVIPWorkflowsforgedentry' . "\n", $log );
        $this->assertStringNotContainsString( 'sk-SECRET', $log );
        $this->assertStringNotContainsString( 'forged entry', $log );
        $this->assert_every_line_is_an_entry( $log );
    }

    /**
     * An opted-in sequence still takes its error route into publish.
     */
    public function test_error_route_publishes_when_the_sequence_opts_in(): void
    {
        $this->stub_meta();

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn(
                $this->ai_sequence(
                    array( 'pass' => 'review', 'error' => 'live' ),
                    'publish',
                    array( 'allow_agent_publish' => true )
                )
            );
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->with( 42, 'live', Mockery::type( 'array' ) )
            ->andReturn( true );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->once()->andThrow( new \RuntimeException( 'provider timed out' ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );
    }

    /**
     * The `private` region is the same boundary.
     *
     * StatusManager::region_crossing_cap() gates a crossing into `publish` OR
     * `private` on publish_posts, because both make the post readable by someone
     * who could not read it before.
     */
    public function test_pass_outcome_does_not_cross_into_the_private_region(): void
    {
        $this->stub_meta();

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn(
                $this->ai_sequence(
                    array( 'pass' => 'review', 'fail' => 'draft' ),
                    'private'
                )
            );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andReturn( self::make_result( true, array( 'status' => 'pass', 'summary' => 'ok' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );
    }

    /**
     * A move that starts on the published side publishes nothing new, so it runs.
     *
     * Without this the post-publish leg of a sequence is unusable: an agent seated
     * in a publish-region stage could not route anywhere in its own region.
     *
     * @dataProvider provide_moves_within_the_published_side
     *
     * @param string $from_region Region the AI stage sits in.
     * @param string $to_region   Region the routed destination sits in.
     */
    public function test_a_move_inside_the_published_side_is_not_held( string $from_region, string $to_region ): void
    {
        $this->stub_meta();

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn(
                $this->ai_sequence(
                    array( 'pass' => 'archive_ready', 'fail' => 'archive_fix' ),
                    $to_region,
                    array(),
                    $from_region
                )
            );
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->with( 42, 'archive_ready', Mockery::type( 'array' ) )
            ->andReturn( true );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andReturn( self::make_result( true, array( 'status' => 'pass', 'summary' => 'ok' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provide_moves_within_the_published_side(): array
    {
        return array(
            'publish to publish' => array( 'publish', 'publish' ),
            'publish to private' => array( 'publish', 'private' ),
            'private to publish' => array( 'private', 'publish' ),
        );
    }

    /**
     * A destination whose region cannot be read is held, not waved through.
     *
     * get_stage_status() throws for a stage the sequence does not define or stored
     * without a region. Treating that as "not publishing" would make a broken
     * config the way around the boundary.
     */
    public function test_a_target_with_no_readable_region_is_held(): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $sequence = Mockery::mock( Sequence::class );
        $sequence->shouldReceive( 'get_status' )->andReturn(
            array(
                'key'   => 'ai_desk',
                'agent' => array(
                    'ability_id' => 'workflow-agent-reformat-to-template/reformat-to-template',
                    'routing'    => array( 'pass' => 'nowhere' ),
                ),
            )
        );
        $sequence->shouldReceive( 'get_settings' )->andReturn( array() );
        $sequence->shouldReceive( 'get_stage_status' )->andThrow(
            new \InvalidArgumentException( 'Stage "nowhere" is not defined.' )
        );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )->andReturn( $sequence );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andReturn( self::make_result( true, array( 'status' => 'pass', 'summary' => 'ok' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        // Nothing a person could complete: the fix is in the sequence, so the
        // marker names no held route and the stage's exits stay the agent's.
        $this->assertSame( 'failed', $job['status'] );
        $this->assertArrayNotHasKey( 'held', $job );
    }

    /**
     * Only a real boolean true is consent. import_sequence() stores config
     * verbatim, and "false" is truthy in PHP.
     *
     * @dataProvider provide_values_that_are_not_consent
     *
     * @param mixed $value What the settings bag holds under the flag.
     */
    public function test_only_a_literal_true_counts_as_opting_in( $value ): void
    {
        $this->stub_meta();

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn(
                $this->ai_sequence(
                    array( 'pass' => 'live', 'fail' => 'draft', 'error' => 'review' ),
                    'publish',
                    array( 'allow_agent_publish' => $value )
                )
            );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andReturn( self::make_result( true, array( 'status' => 'pass', 'summary' => 'ok' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function provide_values_that_are_not_consent(): array
    {
        return array(
            'string one'         => array( '1' ),
            'integer one'        => array( 1 ),
            'the word true'      => array( 'true' ),
            'the word yes'       => array( 'yes' ),
            'the word false'     => array( 'false' ),
            'a non-empty string' => array( 'anything' ),
        );
    }

    /**
     * A held transition preserves the exact warning decision for a person.
     *
     * transition() returns run_transition_tools()'s payload verbatim, whose key
     * is `soft_warnings` and whose entries are arrays of tool/key/message — not
     * a flat list of strings. Asserting only that the run stopped in place would
     * pass against a marker that named no check at all.
     */
    public function test_held_transition_persists_the_warning_decision_for_a_person(): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $warnings = array(
            array(
                'tool'     => 'workflow-tool-checklist',
                'key'      => 'featured_image',
                'message'  => 'Add a featured image',
                'severity' => 'soft',
            ),
            array(
                'tool'     => 'workflow-tool-excerpt-generator',
                'key'      => 'excerpt',
                'message'  => 'Excerpt is empty',
                'severity' => 'soft',
            ),
        );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'fail' => 'draft', 'error' => 'needs_human' ) ) );
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->andReturn(
                array(
                    'warnings_pending' => true,
                    'soft_warnings'    => $warnings,
                )
            );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andReturn( self::make_result( true, array( 'status' => 'pass', 'summary' => 'ok' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 'warnings_pending', $job['status'], 'a warning decision is not a failed agent run' );
        $this->assertSame( 'review', $job['to_status'] );
        $this->assertSame( 'pass', $job['outcome'] );
        $this->assertSame( $warnings, $job['soft_warnings'] );
        $this->assertArrayNotHasKey( 'error', $job, 'the editor must show the standard warning modal, not the failed-run surface' );
    }

    /**
     * A soft check on an error-route exit must not erase why the agent routed
     * to human review. The person who acknowledges the warning needs the same
     * comment the agent transition would have committed to the audit trail.
     */
    public function test_held_error_route_preserves_the_error_outcome_and_comment(): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $warnings = array(
            array(
                'tool'     => 'workflow-tool-checklist',
                'key'      => 'featured_image',
                'message'  => 'Add a featured image',
                'severity' => 'soft',
            ),
        );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'error' => 'needs_human' ) ) );
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->with(
                42,
                'needs_human',
                Mockery::on( fn( $options ) => 'boom' === ( $options['comment'] ?? '' ) )
            )
            ->andReturn(
                array(
                    'warnings_pending' => true,
                    'soft_warnings'    => $warnings,
                )
            );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->andThrow( new \InvalidArgumentException( 'boom' ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 'warnings_pending', $job['status'] );
        $this->assertSame( 'needs_human', $job['to_status'] );
        $this->assertSame( 'error', $job['outcome'] );
        $this->assertSame( 'boom', $job['comment'] );
        $this->assertSame( $warnings, $job['soft_warnings'] );
    }

    /**
     * route() resolves outcomes, defaulting any unrouted outcome to the error route.
     */
    public function test_route_defaults_unrouted_outcome_to_error(): void
    {
        $method  = new \ReflectionMethod( StageAgentRunner::class, 'route' );
        $runner  = new StageAgentRunner();
        $routing = array( 'pass' => 'review', 'error' => 'needs_human' );

        $this->assertSame( 'review', $method->invoke( $runner, 'pass', $routing ) );
        $this->assertSame( 'needs_human', $method->invoke( $runner, 'error', $routing ) );
        $this->assertSame( 'needs_human', $method->invoke( $runner, 'fail', $routing ), 'an unrouted outcome falls back to error' );
    }

    /**
     * route() is total: an unrouted outcome on a map that also carries no `error`
     * destination resolves to null rather than reading a key that isn't there.
     * Every routing key is optional — error included — so this is an ordinary
     * authorable state, and the caller answers it by failing in place.
     */
    public function test_route_returns_null_when_no_route_and_no_error_destination(): void
    {
        $method = new \ReflectionMethod( StageAgentRunner::class, 'route' );
        $runner = new StageAgentRunner();

        $this->assertNull( $method->invoke( $runner, 'fail', array( 'pass' => 'review' ) ) );
        $this->assertNull( $method->invoke( $runner, 'fail', array( 'pass' => 'review', 'error' => '' ) ) );
    }

    /**
     * A `fail` verdict on a stage that routes only `pass`, with no `error`
     * destination, fails in place: the post is not moved anywhere the author
     * never configured, and the job marker carries the reason.
     */
    public function test_unrouted_outcome_fails_in_place_without_transition(): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andReturn( self::make_result( true, array( 'status' => 'fail', 'summary' => 'nope' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 'failed', $job['status'] );
        $this->assertStringContainsString( 'fail', $job['error'], 'The failure names the unrouted outcome.' );
        $this->assertStringContainsString( 'sequence editor', $job['error'], 'The failure points at the sequence config.' );
    }

    /**
     * A stage whose routing map is EMPTY is still AI-owned — every outcome is
     * optional, an empty map included. The run executes, and its verdict (which
     * necessarily has no route) fails in place with the go-back preserved.
     *
     * The pre-execution guard used to read empty routing as "the stage is no
     * longer AI-owned" and silently cleared the job: no run, no failure marker,
     * no exits (the routed-only filter offers nothing on a zero-route stage) —
     * a stranded post nothing surfaced. That read was sound only while the
     * validator made an empty map unwritable.
     */
    public function test_zero_route_stage_runs_and_fails_in_place_with_go_back(): void
    {
        Functions\when( 'get_post_meta' )->alias(
            function ( $post_id, $key, $single = false ) {
                if ( '_vip_workflows_current_stage_key' === $key ) {
                    return 'ai_desk';
                }
                if ( StageAgentRunner::JOB_META === $key ) {
                    return array(
                        'stage_key'  => 'ai_desk',
                        'status'     => 'pending',
                        'queued_at'  => '2026-08-14 00:00:00',
                        'from_stage' => 'draft',
                    );
                }
                return '';
            }
        );
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array() ) );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andReturn( self::make_result( true, array( 'status' => 'pass', 'summary' => 'ok' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( 'failed', $job['status'], 'The run fails loud, never silently cleared.' );
        $this->assertStringContainsString( 'pass', $job['error'], 'The failure names the unrouted verdict.' );
        $this->assertSame( 'draft', $job['from_stage'], 'The failed marker keeps the way back.' );
    }

    /**
     * Only a MISSING ability id means the config changed under the queued job —
     * the agent was removed from the stage — and only then is the job cleared
     * without running or recording anything.
     */
    public function test_agent_removed_mid_run_clears_the_job_silently(): void
    {
        $this->stub_meta();

        $cleared = array();
        Functions\when( 'delete_post_meta' )->alias(
            function ( $post_id, $key ) use ( &$cleared ) {
                $cleared[] = $key;
                return true;
            }
        );
        Functions\expect( 'update_post_meta' )->never();

        $status_manager = Mockery::mock( StatusManager::class );
        $sequence      = Mockery::mock( Sequence::class );
        $sequence->shouldReceive( 'get_status' )->andReturn( array( 'key' => 'ai_desk' ) );
        $status_manager->shouldReceive( 'get_sequence_for_post' )->andReturn( $sequence );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->never();

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->addToAssertionCount( 1 );
    }

    /**
     * The exit transition must name the user the run is acting for.
     *
     * The runner restores the previous user before finish(), so by the time the
     * state is written there is no current user under cron. StatusManager
     * therefore evaluates the agent's core capabilities against the actor named
     * in the options — if the runner does not pass it, the transition is
     * (correctly) refused and agents stop working. This pins the wiring.
     */
    public function test_exit_transition_names_the_resolved_actor(): void
    {
        $this->stub_meta();

        $seen = null;
        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )
            ->andReturn( $this->ai_sequence( array( 'pass' => 'review', 'fail' => 'draft', 'error' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )
            ->once()
            ->andReturnUsing(
                function ( $post_id, $target, $options ) use ( &$seen ) {
                    $seen = $options;
                    return true;
                }
            );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )
            ->once()
            ->andReturn( self::make_result( true, array( 'status' => 'pass', 'summary' => 'ok' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertIsArray( $seen, 'the exit transition ran' );
        $this->assertArrayHasKey(
            'agent_actor_user',
            $seen,
            'the runner must name the user it resolved, or the transition has no identity to authorise against'
        );
        $this->assertSame(
            7,
            $seen['agent_actor_user'],
            'the named actor is the post author the runner resolved and impersonated'
        );
    }

    // =========================================================================
    // Product telemetry
    // =========================================================================

    /**
     * Simulated current user id, for the telemetry tests.
     *
     * @var int
     */
    private int $telemetry_user = 0;

    /**
     * Install the recording double, and make the current user something a run can
     * change, since the library reads it when an event is recorded.
     *
     * @return RecordingTelemetry
     */
    private function install_telemetry(): RecordingTelemetry
    {
        $this->telemetry_user = 0; // Cron: nobody is logged in.
        Functions\when( 'get_current_user_id' )->alias( fn() => $this->telemetry_user );
        Functions\when( 'wp_set_current_user' )->alias(
            function ( int $id ) {
                $this->telemetry_user = $id;
            }
        );

        $telemetry = new RecordingTelemetry();
        Tracker::set_telemetry( $telemetry );

        return $telemetry;
    }

    /**
     * The single agent_run_finished event a run produced.
     *
     * @param RecordingTelemetry $telemetry The double.
     * @return array
     */
    private function run_event( RecordingTelemetry $telemetry ): array
    {
        $events = $telemetry->of( 'agent_run_finished' );
        $this->assertCount( 1, $events, 'A run that concludes is exactly one event.' );

        return $events[0];
    }

    /**
     * Drive one run through a status manager that answers `transition` with
     * $transition_returns.
     *
     * @param array                 $routing            Stage routing map.
     * @param AbilityResult|\Throwable $agent_returns   What the agent's ability does.
     * @param mixed                 $transition_returns What StatusManager::transition() returns.
     * @param string                $target_region      Region the routed destination sits in.
     */
    private function run_with( array $routing, $agent_returns, $transition_returns = true, string $target_region = 'draft' ): void
    {
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )->andReturn( $this->ai_sequence( $routing, $target_region ) );
        $status_manager->shouldReceive( 'transition' )->andReturn( $transition_returns );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        if ( $agent_returns instanceof \Throwable ) {
            $executor->shouldReceive( 'execute' )->andThrow( $agent_returns );
        } else {
            $executor->shouldReceive( 'execute' )->andReturn( $agent_returns );
        }

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );
    }

    public function test_a_routed_run_reports_its_verdict_duration_and_chain(): void
    {
        $telemetry = $this->install_telemetry();
        $result    = self::make_result( true, array( 'status' => 'pass', 'summary' => 'ok' ) );

        $result->duration_ms = 120;

        $this->run_with( array( 'pass' => 'review', 'fail' => 'draft' ), $result );

        $event = $this->run_event( $telemetry );

        // No ability id and no message: customers can create many agents whose
        // names mean nothing in aggregate, and a summary is content.
        $this->assertSame(
            array(
                'outcome'      => 'pass',
                'disposition'  => 'routed',
                'duration_ms'  => 120,
                'chain_length' => 1,
                'initiator'    => 'agent',
            ),
            $event['properties']
        );
        $this->assertSame( 7, $event['user'], 'recorded as the user the run acted for, not as nobody' );
        $this->assertSame( 0, $this->telemetry_user, 'and the cron context is restored afterwards' );
    }

    public function test_a_run_is_recorded_as_the_person_who_started_it_and_so_is_its_exit_gate(): void
    {
        $telemetry = $this->install_telemetry();
        Functions\when( 'get_post_meta' )->alias(
            function ( $post_id, $key ) {
                if ( '_vip_workflows_current_stage_key' === $key ) {
                    return 'ai_desk';
                }
                if ( StageAgentRunner::JOB_META === $key ) {
                    return array( 'stage_key' => 'ai_desk', 'status' => 'pending', 'queued_at' => 't', 'started_by' => 3 );
                }
                return '';
            }
        );
        Functions\when( 'update_post_meta' )->justReturn( true );

        $options        = null;
        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )->andReturn( $this->ai_sequence( array( 'pass' => 'review' ) ) );
        $status_manager->shouldReceive( 'transition' )->andReturnUsing(
            function ( $post_id, $target, $passed ) use ( &$options ) {
                $options = $passed;
                return true;
            }
        );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->andReturn( self::make_result( true, array( 'status' => 'pass' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        // Not the post author (7): Pendo would show the author doing something
        // they did not do.
        $this->assertSame( 3, $this->run_event( $telemetry )['user'] );
        $this->assertSame( 3, $options['agent_actor_user'], 'the agent acts as the person who moved the post in, who can edit it' );
        $this->assertSame( 3, $options['telemetry_user'] );
    }

    public function test_a_fail_verdict_that_routes_is_still_a_run_that_succeeded(): void
    {
        $telemetry = $this->install_telemetry();

        $this->run_with( array( 'pass' => 'review', 'fail' => 'draft' ), self::make_result( true, array( 'status' => 'fail' ) ) );

        $properties = $this->run_event( $telemetry )['properties'];
        $this->assertSame( 'fail', $properties['outcome'] );
        $this->assertSame( 'routed', $properties['disposition'] );
    }

    public function test_an_error_sent_down_the_error_route_is_reported_as_error_routed(): void
    {
        $telemetry = $this->install_telemetry();

        $this->run_with( array( 'pass' => 'review', 'error' => 'needs_human' ), new \InvalidArgumentException( 'boom' ) );

        $properties = $this->run_event( $telemetry )['properties'];
        $this->assertSame( 'error', $properties['outcome'] );
        $this->assertSame( 'error_routed', $properties['disposition'] );
        $this->assertArrayNotHasKey( 'stop_reason', $properties, 'it did not stop; it was routed' );
    }

    public function test_a_verdict_that_falls_back_to_the_error_route_is_reported_as_error_routed(): void
    {
        $telemetry = $this->install_telemetry();

        // No `fail` route, so route() sends a fail verdict down the error route.
        $this->run_with( array( 'pass' => 'review', 'error' => 'needs_human' ), self::make_result( true, array( 'status' => 'fail' ) ) );

        $properties = $this->run_event( $telemetry )['properties'];
        $this->assertSame( 'fail', $properties['outcome'] );
        $this->assertSame( 'error_routed', $properties['disposition'] );
    }

    public function test_a_route_held_at_the_publish_boundary_reports_publish_held(): void
    {
        $telemetry = $this->install_telemetry();

        $this->run_with( array( 'pass' => 'live' ), self::make_result( true, array( 'status' => 'pass' ) ), true, 'publish' );

        $properties = $this->run_event( $telemetry )['properties'];
        $this->assertSame( 'pass', $properties['outcome'] );
        $this->assertSame( 'stopped_in_place', $properties['disposition'] );
        $this->assertSame( 'publish_held', $properties['stop_reason'] );
    }

    public function test_a_post_that_left_the_workflow_mid_run_is_not_reported_as_publish_held(): void
    {
        $telemetry = $this->install_telemetry();
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        // The run starts against the sequence; by the time it moves the post, the post has none.
        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )->andReturn( $this->ai_sequence( array( 'pass' => 'review' ) ), null );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->andReturn( self::make_result( true, array( 'status' => 'pass' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $properties = $this->run_event( $telemetry )['properties'];
        $this->assertSame( 'stopped_in_place', $properties['disposition'] );
        $this->assertSame( 'left_workflow', $properties['stop_reason'] );
    }

    public function test_a_destination_with_no_readable_region_is_not_reported_as_publish_held(): void
    {
        $telemetry = $this->install_telemetry();
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $sequence = Mockery::mock( Sequence::class );
        $sequence->shouldReceive( 'get_status' )->andReturn(
            array(
                'key'   => 'ai_desk',
                'agent' => array(
                    'ability_id' => 'workflow-agent-reformat-to-template/reformat-to-template',
                    'routing'    => array( 'pass' => 'nowhere' ),
                ),
            )
        );
        $sequence->shouldReceive( 'get_stage_status' )->andReturnUsing(
            static function ( string $stage ): string {
                if ( 'ai_desk' !== $stage ) {
                    throw new \InvalidArgumentException( 'Stage "nowhere" has no status region.' );
                }
                return 'draft';
            }
        );
        $sequence->shouldReceive( 'get_settings' )->andReturn( array() );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )->andReturn( $sequence );
        $status_manager->shouldReceive( 'transition' )->never();
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->andReturn( self::make_result( true, array( 'status' => 'pass' ) ) );

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $properties = $this->run_event( $telemetry )['properties'];
        $this->assertSame( 'stopped_in_place', $properties['disposition'] );
        $this->assertSame( 'unreadable_region', $properties['stop_reason'] );
    }

    public function test_an_error_with_no_error_route_stops_in_place(): void
    {
        $telemetry = $this->install_telemetry();

        $this->run_with( array( 'pass' => 'review' ), new \InvalidArgumentException( 'boom' ) );

        $properties = $this->run_event( $telemetry )['properties'];
        $this->assertSame( 'error', $properties['outcome'] );
        $this->assertSame( 'stopped_in_place', $properties['disposition'] );
        $this->assertSame( 'execution_error', $properties['stop_reason'] );
    }

    public function test_a_verdict_the_stage_does_not_route_stops_in_place(): void
    {
        $telemetry = $this->install_telemetry();

        $this->run_with( array( 'pass' => 'review' ), self::make_result( true, array( 'status' => 'fail' ) ) );

        $properties = $this->run_event( $telemetry )['properties'];
        $this->assertSame( 'fail', $properties['outcome'] );
        $this->assertSame( 'stopped_in_place', $properties['disposition'] );
        $this->assertSame( 'unrouted_outcome', $properties['stop_reason'] );
    }

    public function test_a_run_held_for_warnings_reports_that_and_not_a_stop(): void
    {
        $telemetry = $this->install_telemetry();

        $this->run_with(
            array( 'pass' => 'review' ),
            self::make_result( true, array( 'status' => 'pass' ) ),
            array( 'warnings_pending' => true, 'soft_warnings' => array() )
        );

        $properties = $this->run_event( $telemetry )['properties'];
        $this->assertSame( 'pass', $properties['outcome'] );
        $this->assertSame( 'held_for_warnings', $properties['disposition'] );
        $this->assertArrayNotHasKey( 'stop_reason', $properties );
    }

    public function test_an_exit_transition_that_is_refused_stops_in_place(): void
    {
        $telemetry = $this->install_telemetry();

        $this->run_with(
            array( 'pass' => 'review' ),
            self::make_result( true, array( 'status' => 'pass' ) ),
            new \WP_Error( 'tool_check_failed', 'Blocked.' )
        );

        $properties = $this->run_event( $telemetry )['properties'];
        $this->assertSame( 'pass', $properties['outcome'] );
        $this->assertSame( 'stopped_in_place', $properties['disposition'] );
        $this->assertSame( 'exit_refused', $properties['stop_reason'] );
    }

    public function test_the_loop_guard_reports_the_chain_that_tripped_it_and_no_verdict(): void
    {
        $telemetry = $this->install_telemetry();
        Functions\when( 'get_post_meta' )->alias(
            function ( $post_id, $key ) {
                if ( '_vip_workflows_current_stage_key' === $key ) {
                    return 'ai_desk';
                }
                return StageAgentRunner::CHAIN_META === $key ? StageAgentRunner::MAX_CHAIN : '';
            }
        );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )->andReturn( $this->ai_sequence( array( 'pass' => 'review' ) ) );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->never();

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $event = $this->run_event( $telemetry );
        $this->assertSame(
            array(
                'disposition'  => 'stopped_in_place',
                'stop_reason'  => 'loop_guard',
                'chain_length' => StageAgentRunner::MAX_CHAIN + 1,
                'initiator'    => 'agent',
            ),
            $event['properties'],
            'the agent never ran, so there is no outcome and no duration'
        );
        // It stopped before an owner was resolved, so it falls back to the post's author.
        $this->assertSame( 7, $event['user'] );
    }

    public function test_a_post_whose_author_cannot_edit_reports_no_actor(): void
    {
        $telemetry = $this->install_telemetry();
        Functions\when( 'user_can' )->justReturn( false );

        $this->run_with( array( 'pass' => 'review' ), self::make_result( true, array( 'status' => 'pass' ) ) );

        $properties = $this->run_event( $telemetry )['properties'];
        $this->assertSame( 'stopped_in_place', $properties['disposition'] );
        $this->assertSame( 'no_actor', $properties['stop_reason'] );
        $this->assertArrayNotHasKey( 'outcome', $properties );
    }

    public function test_a_post_open_in_more_than_one_editor_is_not_run(): void
    {
        $telemetry = $this->install_telemetry();
        $this->stub_room_presence_users( 2 );
        $this->stub_meta();
        $job = array();
        $this->capture_job_meta( $job );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )->andReturn( $this->ai_sequence( array( 'pass' => 'review' ) ) );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->never();

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $properties = $this->run_event( $telemetry )['properties'];
        $this->assertSame( 'stopped_in_place', $properties['disposition'] );
        $this->assertSame( 'co_editing', $properties['stop_reason'] );
        $this->assertArrayNotHasKey( 'outcome', $properties );
    }

    public function test_an_ability_that_never_ran_reports_no_duration(): void
    {
        $telemetry = $this->install_telemetry();
        $result    = self::make_result( false );

        // An ability that was not configured comes back a failure with unmet
        // requirements and the default 0 for a duration it never had.
        $result->unmet_requirements = array( array( 'satisfy' => 'all', 'requirements' => array() ) );

        $this->run_with( array( 'pass' => 'review' ), $result );

        $properties = $this->run_event( $telemetry )['properties'];
        $this->assertSame( 'error', $properties['outcome'] );
        $this->assertArrayNotHasKey( 'duration_ms', $properties );
    }

    public function test_a_run_abandoned_because_the_post_moved_on_reports_nothing(): void
    {
        $telemetry = $this->install_telemetry();
        $this->stub_meta( 'somewhere_else' );

        $status_manager = Mockery::mock( StatusManager::class );
        $status_manager->shouldReceive( 'get_sequence_for_post' )->andReturn( $this->ai_sequence( array( 'pass' => 'review' ) ) );
        $this->seed_status_manager( $status_manager );

        $executor = Mockery::mock( AbilityExecutor::class );
        $executor->shouldReceive( 'execute' )->never();

        ( new StageAgentRunner( $executor ) )->run_stage_agent( 42, 'ai_desk' );

        $this->assertSame( array(), $telemetry->events, 'it was cancelled, not concluded' );
    }

    public function test_a_stale_failure_that_leaves_the_newer_job_alone_reports_nothing(): void
    {
        $telemetry = $this->install_telemetry();
        Functions\when( 'get_post_meta' )->justReturn( array( 'stage_key' => 'next_ai_stage', 'status' => 'pending' ) );

        $method = new \ReflectionMethod( StageAgentRunner::class, 'fail_in_place' );
        $method->invoke( new StageAgentRunner(), 42, 'ai_desk', 'test/agent', 'stale failure', '', array( 'stop_reason' => 'execution_error' ) );

        $this->assertSame( array(), $telemetry->events, 'nothing was recorded on the post, so nothing concluded' );
    }
}
