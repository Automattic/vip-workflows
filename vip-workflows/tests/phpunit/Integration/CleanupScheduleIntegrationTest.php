<?php
/**
 * Integration coverage: activation puts the cleanup in the queue, and
 * deactivation takes it out.
 *
 * The nightly cleanup and its follow-up are Action Scheduler actions. Action
 * Scheduler keeps running on a site where another plugin loads it too, so an
 * action this plugin leaves behind is run with nothing to call: it is marked
 * as failed, and the nightly one is scheduled again to fail the next day.
 *
 * Driven through the plugin's own activation and deactivation functions
 * against the real Action Scheduler tables.
 *
 * @package VIPWorkflows\Tests\Integration
 */

declare( strict_types=1 );

namespace VIPWorkflows\Tests\Integration;

use VIPWorkflows\Maintenance\Cleanup;

/**
 * Real-WordPress tests for the cleanup schedule on activation and deactivation.
 */
class CleanupScheduleIntegrationTest extends TestCase
{
	public function set_up(): void
	{
		parent::set_up();

		as_unschedule_all_actions( Cleanup::HOOK );
		as_unschedule_all_actions( Cleanup::CONTINUE_HOOK );

		// Both functions flush the rewrite rules. Do not write server
		// configuration during the test.
		add_filter( 'flush_rewrite_rules_hard', '__return_false' );
	}

	public function tear_down(): void
	{
		as_unschedule_all_actions( Cleanup::HOOK );
		as_unschedule_all_actions( Cleanup::CONTINUE_HOOK );

		parent::tear_down();
	}

	/**
	 * An activation from WP-CLI or from a deploy script has no admin request
	 * after it, so activation schedules the nightly action itself.
	 */
	public function test_activation_schedules_the_nightly_cleanup(): void
	{
		$this->assertFalse( as_has_scheduled_action( Cleanup::HOOK ), 'Nothing is scheduled before activation.' );

		\VIPWorkflows\activate();

		$this->assertTrue( as_has_scheduled_action( Cleanup::HOOK ), 'Activation scheduled the nightly action.' );
	}

	/**
	 * A site with the nightly action scheduled and a follow-up waiting, which
	 * is what a large backlog leaves between two runs.
	 */
	public function test_deactivation_leaves_no_cleanup_action_in_the_queue(): void
	{
		( new Cleanup() )->schedule();
		as_schedule_single_action( time() + HOUR_IN_SECONDS, Cleanup::CONTINUE_HOOK, array(), 'vip-workflows' );

		$this->assertTrue( as_has_scheduled_action( Cleanup::HOOK ), 'The nightly action is scheduled.' );
		$this->assertTrue( as_has_scheduled_action( Cleanup::CONTINUE_HOOK ), 'A follow-up is waiting.' );

		\VIPWorkflows\deactivate();

		$this->assertFalse( as_has_scheduled_action( Cleanup::HOOK ), 'The nightly action is gone.' );
		$this->assertFalse( as_has_scheduled_action( Cleanup::CONTINUE_HOOK ), 'The follow-up is gone.' );
	}
}
