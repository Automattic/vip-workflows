<?php
/**
 * Integration coverage: the nightly cleanup deletes in batches.
 *
 * One unbounded DELETE per table locks the audit table for as long as the
 * backlog takes, and every workflow move writes to that table. The cleanup
 * deletes a batch at a time instead, stops at a budget, and hands what is left
 * to a follow-up action. These run against real tables and real Action
 * Scheduler, so the statements counted are the ones MySQL was sent.
 *
 * @package VIPWorkflows\Tests\Integration
 */

declare( strict_types=1 );

namespace VIPWorkflows\Tests\Integration;

use VIPWorkflows\Database\Schema;
use VIPWorkflows\Maintenance\Cleanup;

/**
 * Real-WordPress tests for the batched cleanup.
 */
class CleanupBatchesIntegrationTest extends TestCase
{
	/**
	 * The DELETE statements the cleanup sent, as MySQL received them.
	 *
	 * @var string[]
	 */
	private array $deletes = array();

	public function set_up(): void
	{
		parent::set_up();

		// The suite's other tests leave rows in both tables. Start from none,
		// so every count below is this test's own.
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Schema::get_table_name( 'workflows_events' ) ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Schema::get_table_name( 'ability_results' ) ) );
		// phpcs:enable

		as_unschedule_all_actions( Cleanup::CONTINUE_HOOK );

		$this->deletes = array();
		add_filter( 'query', array( $this, 'record_delete' ) );
	}

	public function tear_down(): void
	{
		remove_filter( 'query', array( $this, 'record_delete' ) );
		as_unschedule_all_actions( Cleanup::CONTINUE_HOOK );
		parent::tear_down();
	}

	/**
	 * Keep each DELETE the cleanup sends to one of its two tables.
	 *
	 * @param  string $query The statement about to run.
	 * @return string The statement, unchanged.
	 */
	public function record_delete( string $query ): string
	{
		if ( str_starts_with( $query, 'DELETE FROM' ) && str_contains( $query, 'created_at <' ) ) {
			$this->deletes[] = $query;
		}

		return $query;
	}

	/**
	 * Insert audit events with one timestamp.
	 *
	 * @param int    $count      How many rows.
	 * @param string $created_at Their created_at, as MySQL datetime.
	 */
	private function seed_events( int $count, string $created_at ): void
	{
		global $wpdb;

		$rows = array_fill( 0, $count, $wpdb->prepare( "(NULL, 'test.seeded', '{}', 0, 'system', %s)", $created_at ) );
		foreach ( array_chunk( $rows, 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( 'INSERT INTO ' . Schema::get_table_name( 'workflows_events' ) . ' (post_id, event_type, event_data, actor_id, actor_type, created_at) VALUES ' . implode( ',', $chunk ) );
		}
	}

	/**
	 * Insert tool results with one timestamp.
	 *
	 * @param int    $count      How many rows.
	 * @param string $created_at Their created_at, as MySQL datetime.
	 */
	private function seed_ability_results( int $count, string $created_at ): void
	{
		global $wpdb;

		for ( $i = 0; $i < $count; $i++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert(
				Schema::get_table_name( 'ability_results' ),
				array(
					'ability_id' => 'test/seeded',
					'created_by' => 0,
					'created_at' => $created_at,
				)
			);
			$this->assertSame( '', $wpdb->last_error );
		}
	}

	/**
	 * How many rows a table holds on one side of a moment.
	 *
	 * @param  string $table    Table suffix: workflows_events or ability_results.
	 * @param  string $operator < or >=.
	 * @param  string $moment   MySQL datetime.
	 * @param  string $type     Event type to count, or '' for every row.
	 * @return int
	 */
	private function count_rows( string $table, string $operator, string $moment, string $type = '' ): int
	{
		global $wpdb;

		$where = 'workflows_events' === $table && '' !== $type ? $wpdb->prepare( ' AND event_type = %s', $type ) : '';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE created_at {$operator} %s", Schema::get_table_name( $table ), $moment ) . $where );
	}

	/**
	 * The cleanup runs this suite has recorded, oldest first.
	 *
	 * @return array[] Each run's decoded event data.
	 */
	private function recorded_runs(): array
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT event_data FROM %i WHERE event_type = %s ORDER BY id ASC', Schema::get_table_name( 'workflows_events' ), Cleanup::EVENT_TYPE ) );

		return array_map( static fn( $row ) => json_decode( (string) $row, true ), $rows );
	}

	/**
	 * The follow-up actions waiting to run.
	 *
	 * @return int[] Action IDs.
	 */
	private function pending_follow_ups(): array
	{
		return array_map(
			'intval',
			as_get_scheduled_actions(
				array(
					'hook'   => Cleanup::CONTINUE_HOOK,
					'status' => \ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			)
		);
	}

	/**
	 * A MySQL datetime this far from now, in the site's time.
	 *
	 * @param  string $offset A strtotime() offset.
	 * @return string
	 */
	private function moment( string $offset ): string
	{
		return wp_date( 'Y-m-d H:i:s', strtotime( $offset ) );
	}

	/**
	 * With the shipped batch size, a backlog larger than one batch is removed
	 * whole, newer rows stay, and no statement asks for more than one batch.
	 */
	public function test_a_backlog_larger_than_one_batch_is_removed_in_batches(): void
	{
		$this->seed_events( 2100, $this->moment( '-2 years' ) );
		$this->seed_events( 7, $this->moment( '-11 months' ) );
		$this->seed_ability_results( 4, $this->moment( '-120 days' ) );
		$this->seed_ability_results( 3, $this->moment( '-80 days' ) );

		( new Cleanup() )->run();

		$this->assertSame( 0, $this->count_rows( 'workflows_events', '<', $this->moment( '-1 year' ) ), 'Every expired event is gone.' );
		$this->assertSame( 7, $this->count_rows( 'workflows_events', '>=', $this->moment( '-1 year' ), 'test.seeded' ), 'Events inside the year are kept.' );
		$this->assertSame( 0, $this->count_rows( 'ability_results', '<', $this->moment( '-90 days' ) ), 'Every expired tool result is gone.' );
		$this->assertSame( 3, $this->count_rows( 'ability_results', '>=', $this->moment( '-90 days' ) ), 'Tool results inside 90 days are kept.' );

		// One short batch for tool results, then two full batches and a short
		// one for events. Each is limited to the batch size.
		$this->assertCount( 4, $this->deletes );
		foreach ( $this->deletes as $delete ) {
			$this->assertStringEndsWith( 'LIMIT 1000', $delete );
		}

		$runs = $this->recorded_runs();
		$this->assertCount( 1, $runs );
		$this->assertSame( 4, $runs[0]['ability_results_deleted'] );
		$this->assertSame( 2100, $runs[0]['events_deleted'] );
		$this->assertSame( array(), $runs[0]['errors'] );
		$this->assertFalse( $runs[0]['more_remaining'] );
		$this->assertFalse( as_has_scheduled_action( Cleanup::CONTINUE_HOOK ), 'Nothing is left, so no follow-up is queued.' );
	}

	/**
	 * A backlog larger than one run's budget is not left for the next night:
	 * each run queues a follow-up until nothing expired is left.
	 */
	public function test_a_backlog_larger_than_one_run_is_cleared_by_follow_ups(): void
	{
		$this->seed_events( 45, $this->moment( '-2 years' ) );
		$this->seed_events( 5, $this->moment( '-1 month' ) );

		// Ten rows a batch and three batches a run. The first batch of each run
		// finds no expired tool results, which leaves two batches for events.
		// This instance answers the follow-up hook in place of the plugin's own,
		// whose budget this backlog would not reach.
		$cleanup = new Cleanup( 10, 3 );
		remove_all_actions( Cleanup::CONTINUE_HOOK );
		add_action( Cleanup::CONTINUE_HOOK, array( $cleanup, 'run' ) );

		$cleanup->run();

		$this->assertSame( 25, $this->count_rows( 'workflows_events', '<', $this->moment( '-1 year' ) ), 'The first run stops at its budget.' );
		$this->assertCount( 1, $this->pending_follow_ups(), 'A follow-up is queued for the rest.' );

		// Run the follow-ups through Action Scheduler's own runner. That matters:
		// a follow-up is in progress while it runs, and it still has to queue the
		// next one.
		$follow_ups = 0;
		while ( array() !== $this->pending_follow_ups() ) {
			foreach ( $this->pending_follow_ups() as $action_id ) {
				\ActionScheduler::runner()->process_action( $action_id, 'test' );
				++$follow_ups;
			}
			$this->assertLessThan( 10, $follow_ups, 'The follow-ups end.' );
		}

		$this->assertSame( 2, $follow_ups );
		$this->assertSame( 0, $this->count_rows( 'workflows_events', '<', $this->moment( '-1 year' ) ) );
		$this->assertSame( 5, $this->count_rows( 'workflows_events', '>=', $this->moment( '-1 year' ), 'test.seeded' ), 'Newer events are kept.' );

		$runs = $this->recorded_runs();
		$this->assertSame( array( 20, 20, 5 ), array_column( $runs, 'events_deleted' ), 'Each run records what it deleted.' );
		$this->assertSame( array( true, true, false ), array_column( $runs, 'more_remaining' ) );

		foreach ( $this->deletes as $delete ) {
			$this->assertStringEndsWith( 'LIMIT 10', $delete );
		}
	}

	/**
	 * The plugin's own cleanup answers the follow-up hook, and `unschedule()`
	 * clears a follow-up that is still queued.
	 */
	public function test_the_follow_up_hook_runs_the_cleanup_and_is_unscheduled_with_it(): void
	{
		$this->seed_events( 3, $this->moment( '-2 years' ) );

		do_action( Cleanup::CONTINUE_HOOK );

		$this->assertSame( 0, $this->count_rows( 'workflows_events', '<', $this->moment( '-1 year' ) ) );
		$this->assertCount( 1, $this->recorded_runs() );

		as_schedule_single_action( time() + HOUR_IN_SECONDS, Cleanup::CONTINUE_HOOK, array(), 'vip-workflows' );
		( new Cleanup() )->unschedule();

		$this->assertFalse( as_has_scheduled_action( Cleanup::CONTINUE_HOOK ) );
	}
}
