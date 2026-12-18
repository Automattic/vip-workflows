<?php
/**
 * Scheduled data cleanup.
 *
 * @package VIPWorkflows
 */

declare( strict_types=1 );

namespace VIPWorkflows\Maintenance;

use VIPWorkflows\Database\Schema;
use VIPWorkflows\ModuleInterface;

/**
 * Prunes the two tables that grow without bound.
 *
 * Ability results and workflow events accumulate one row per tool run and per
 * workflow event forever; nothing else deletes from either. This runs nightly
 * on Action Scheduler and is the only reason the plugin schedules recurring
 * work at all.
 *
 * It deletes a batch at a time. Every workflow move writes to the events
 * table, so one DELETE over a year's backlog would hold that table for as long
 * as the backlog took. A run stops at a budget of batches, and a follow-up
 * action continues with what is left, so a backlog is cleared within the hour
 * rather than a night at a time.
 *
 * It reports through the audit log rather than a screen of its own. A run
 * writes one `maintenance.cleanup` event carrying what it deleted, or what
 * went wrong — so "did cleanup run, and did it work" is answered in the same
 * place as every other question about what this plugin did, and by the same
 * filters. There is no job registry, no per-job settings and no Jobs tab: this
 * is one routine, and the abstraction around it described an extension point
 * nothing used.
 */
class Cleanup implements ModuleInterface {


	/**
	 * Action Scheduler hook this runs on.
	 */
	public const HOOK = 'vip_workflows_cleanup';

	/**
	 * Action Scheduler hook a run queues when it stops with rows left.
	 *
	 * Its own hook rather than the nightly one, so schedule() can still tell
	 * whether the recurring action exists while a follow-up is waiting.
	 */
	public const CONTINUE_HOOK = 'vip_workflows_cleanup_continue';

	/**
	 * Action Scheduler group, so the plugin's actions are identifiable.
	 */
	private const GROUP = 'vip-workflows';

	/**
	 * The most rows one DELETE removes.
	 */
	private const BATCH_SIZE = 1000;

	/**
	 * The most DELETEs one run sends, across both tables.
	 */
	private const MAX_BATCHES = 50;

	/**
	 * How long after a run its follow-up starts, in seconds.
	 *
	 * A pause, so a long backlog leaves the events table to the site's own
	 * writes between runs.
	 */
	private const CONTINUE_DELAY = 60;

	/**
	 * The event type a run records in the audit log.
	 */
	public const EVENT_TYPE = 'maintenance.cleanup';

	/**
	 * Ability results older than this are deleted.
	 */
	private const ABILITY_RESULT_RETENTION = '-90 days';

	/**
	 * Workflow events older than this are deleted.
	 */
	private const EVENT_RETENTION = '-1 year';

	/**
	 * Rows per DELETE.
	 *
	 * @var int
	 */
	private int $batch_size;

	/**
	 * DELETEs per run.
	 *
	 * @var int
	 */
	private int $max_batches;

	/**
	 * Constructor.
	 *
	 * @param int $batch_size  The most rows one DELETE removes.
	 * @param int $max_batches The most DELETEs one run sends, across both tables.
	 */
	public function __construct( int $batch_size = self::BATCH_SIZE, int $max_batches = self::MAX_BATCHES ) {
		$this->batch_size  = max( 1, $batch_size );
		$this->max_batches = max( 1, $max_batches );
	}

	/**
	 * Get the identifier.
	 *
	 * @inheritDoc
	 */
	public function get_id(): string {
		return 'cleanup';
	}

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( self::CONTINUE_HOOK, array( $this, 'run' ) );

		add_action( 'admin_init', array( $this, 'schedule' ) );
	}

	/**
	 * Schedule the nightly run, unless it is already scheduled.
	 *
	 * The plugin's activation calls this (`activate()` in vip-workflows.php),
	 * and so does each admin request (`init()`).
	 */
	public function schedule(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return; // Action Scheduler not available.
		}

		if ( as_has_scheduled_action( self::HOOK ) ) {
			return;
		}

		as_schedule_recurring_action( $this->first_run_time(), DAY_IN_SECONDS, self::HOOK, array(), self::GROUP );
	}

	/**
	 * Unschedule the run, and any follow-up one has queued.
	 *
	 * The plugin's deactivation calls this (`deactivate()` in vip-workflows.php).
	 */
	public function unschedule(): void {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		as_unschedule_all_actions( self::HOOK );
		as_unschedule_all_actions( self::CONTINUE_HOOK );
	}

	/**
	 * Delete aged rows, a batch at a time, and record the outcome.
	 *
	 * Both the nightly action and the follow-up run this. Each run records its
	 * own entry, so a backlog cleared over several runs reads as that many
	 * entries, each with what it deleted.
	 */
	public function run(): void {
		$budget = $this->max_batches;

		$ability_results = $this->delete_expired( 'ability_results', self::ABILITY_RESULT_RETENTION, $budget );
		$events          = $this->delete_expired( 'workflows_events', self::EVENT_RETENTION, $budget );

		$more = $ability_results['more'] || $events['more'];
		if ( $more ) {
			$this->schedule_follow_up();
		}

		$this->record(
			array(
				'ability_results_deleted' => $ability_results['deleted'],
				'events_deleted'          => $events['deleted'],
				'errors'                  => array_values( array_filter( array( $ability_results['error'], $events['error'] ) ) ),
				'more_remaining'          => $more,
			)
		);
	}

	/**
	 * Delete one table's expired rows in batches, until none are left or the
	 * run's budget is spent.
	 *
	 * Oldest first, along the `created_at` index both tables carry, so each
	 * statement is a short range delete. A batch that comes back short was the
	 * last one. A full batch that spends the budget leaves the question open,
	 * and is answered as "more": the follow-up finds out.
	 *
	 * @param  string $table     Table suffix: ability_results or workflows_events.
	 * @param  string $retention A strtotime() offset; rows older than it are deleted.
	 * @param  int    $budget    Batches the run has left. Counted down as they are used.
	 * @return array{deleted: int|null, error: string, more: bool} Rows deleted, or null when
	 *               the first DELETE failed; the database error, if any; and whether
	 *               expired rows may be left.
	 */
	private function delete_expired( string $table, string $retention, int &$budget ): array {
		global $wpdb;

		$table_name = Schema::get_table_name( $table );
		$cutoff     = wp_date( 'Y-m-d H:i:s', strtotime( $retention ) );
		$deleted    = 0;

		while ( $budget > 0 ) {
			--$budget;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin tables vip_ability_results and vip_workflows_events; write, no cached copy to invalidate
			$rows = $wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE created_at < %s ORDER BY created_at ASC, id ASC LIMIT %d',
					$table_name,
					$cutoff,
					$this->batch_size
				)
			);

			// A failed DELETE returns false, which is not zero rows: report it as
			// the error it is rather than letting it read as a clean run that
			// found nothing. This table asks for no follow-up either: it would
			// only fail again, once a minute. A follow-up the other table asks
			// for still comes back to this one.
			if ( false === $rows ) {
				return array(
					'deleted' => $deleted > 0 ? $deleted : null,
					'error'   => (string) $wpdb->last_error,
					'more'    => false,
				);
			}

			$deleted += (int) $rows;

			if ( (int) $rows < $this->batch_size ) {
				return array(
					'deleted' => $deleted,
					'error'   => '',
					'more'    => false,
				);
			}
		}

		return array(
			'deleted' => $deleted,
			'error'   => '',
			'more'    => true,
		);
	}

	/**
	 * Queue one follow-up run, unless one is already waiting.
	 *
	 * Waiting means pending, and only that. as_has_scheduled_action() also
	 * counts an action in progress, and a follow-up that asks it from inside
	 * its own run finds itself, queues nothing, and ends the chain with rows
	 * still left.
	 */
	private function schedule_follow_up(): void {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return; // Action Scheduler not available.
		}

		$waiting = as_get_scheduled_actions(
			array(
				'hook'     => self::CONTINUE_HOOK,
				// ActionScheduler_Store::STATUS_PENDING.
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		);
		if ( ! empty( $waiting ) ) {
			return;
		}

		as_schedule_single_action( time() + self::CONTINUE_DELAY, self::CONTINUE_HOOK, array(), self::GROUP );
	}

	/**
	 * Write the run to the audit log.
	 *
	 * Inserted directly rather than emitted on the event bus: the bus defaults
	 * an absent actor to get_current_user_id(), which on a cron request is
	 * whoever happens to be logged in, and this run belongs to no one. The row
	 * carries no post — the audit log already serves post-less events, which is
	 * how configuration events appear.
	 *
	 * @param array $data What the run deleted, anything that failed, and whether more is left.
	 */
	private function record( array $data ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- plugin table vip_workflows_events; write, nothing to cache
		$wpdb->insert(
			Schema::get_table_name( 'workflows_events' ),
			array(
				'post_id'    => null,
				'event_type' => self::EVENT_TYPE,
				'event_data' => wp_json_encode( $data ),
				'actor_id'   => 0,
				'actor_type' => 'system',
				'created_at' => current_time( 'mysql' ),
			)
		);
	}

	/**
	 * When the first run should happen: 2am site time, tonight or tomorrow.
	 *
	 * @return int Unix timestamp.
	 */
	private function first_run_time(): int {
		$today = strtotime( wp_date( 'Y-m-d' ) . ' 02:00:00' );

		if ( false === $today ) {
			return time() + HOUR_IN_SECONDS;
		}

		return $today < time() ? strtotime( '+1 day', $today ) : $today;
	}
}
