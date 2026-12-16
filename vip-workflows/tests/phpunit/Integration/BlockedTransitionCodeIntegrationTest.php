<?php
/**
 * Integration coverage: a blocked-transition row says which refusal wrote it.
 *
 * Three refusals write a `transition_blocked` row: the user's role is not one
 * the transition allows, a required tool reports a hard failure, and a required
 * field is empty on the way to publication. Each answers the caller with its
 * own error code. The row carries that same code, so a reader of the Audit Log
 * can tell the three apart without reading the reason sentence.
 *
 * Driven through REST against real WordPress, so the code in the row is
 * compared with the code the caller was given.
 *
 * @package VIPWorkflows\Tests\Integration
 */

declare( strict_types=1 );

namespace VIPWorkflows\Tests\Integration;

use VIPWorkflows\Database\Schema;
use VIPWorkflows\Sequences\SequenceRepository;
use VIPWorkflows\Workflow\StatusManager;

/**
 * Real-WordPress tests for the refusal code on blocked-transition rows.
 */
class BlockedTransitionCodeIntegrationTest extends TestCase
{
	private const HARD_CHECK = 'vip-workflows/test-blocked-code-hard-check';

	/**
	 * Sequence ID.
	 *
	 * @var int
	 */
	private int $sequence_id;

	public function set_up(): void
	{
		parent::set_up();

		$this->register_hard_check();

		// One stage with three ways out, each refused for a different reason:
		// to the desk needs the editor role, to legal needs a tool that always
		// fails, and to live needs the required field.
		$this->sequence_id = (int) ( new SequenceRepository() )->create(
			'Blocked Code Flow',
			'blocked-code-flow',
			'',
			array(
				'post_types'      => array( 'post' ),
				'statuses'        => array(
					array(
						'key'         => 'drafting',
						'label'       => 'Drafting',
						'status'      => 'draft',
						'transitions' => array(
							array(
								'to'            => 'desk',
								'label'         => 'Send to desk',
								'allowed_roles' => array( 'editor' ),
							),
							array(
								'to'             => 'legal',
								'label'          => 'Send to legal',
								'required_tools' => array( self::HARD_CHECK ),
							),
							array(
								'to'    => 'live',
								'label' => 'Publish',
							),
						),
					),
					array(
						'key'         => 'desk',
						'label'       => 'Desk',
						'status'      => 'draft',
						'transitions' => array(),
					),
					array(
						'key'         => 'legal',
						'label'       => 'Legal',
						'status'      => 'draft',
						'transitions' => array(),
					),
					array(
						'key'         => 'live',
						'label'       => 'Live',
						'status'      => 'publish',
						'transitions' => array(),
					),
				),
				'metadata_fields' => array(
					array(
						'key'      => 'photo_brief',
						'label'    => 'Photo brief',
						'type'     => 'text',
						'required' => true,
					),
				),
			),
			self::factory()->user->create( array( 'role' => 'administrator' ) )
		);
	}

	/**
	 * Register a check ability that always reports one hard failure.
	 *
	 * Abilities can only be registered while `wp_abilities_api_init` is running, so
	 * the hook is fired again with every other listener detached; WP_UnitTestCase
	 * restores `$wp_filter` afterwards. Registration is global and outlives the
	 * test, hence the guard.
	 */
	private function register_hard_check(): void
	{
		if ( wp_has_ability( self::HARD_CHECK ) ) {
			return;
		}

		remove_all_actions( 'wp_abilities_api_init' );
		add_action(
			'wp_abilities_api_init',
			static function (): void {
				wp_register_ability(
					self::HARD_CHECK,
					array(
						'label'               => 'Blocked Code Check Fixture',
						'description'         => 'Test fixture that always reports one hard failure.',
						'category'            => 'vip-workflows',
						'input_schema'        => array(
							'type'       => 'object',
							'properties' => array(
								'post_id' => array( 'type' => 'integer' ),
							),
						),
						'output_schema'       => array(
							'type'       => 'object',
							'properties' => array(
								'issues' => array( 'type' => 'array' ),
							),
						),
						'execute_callback'    => static function (): array {
							return array(
								'issues' => array(
									array(
										'check_key' => 'fixture',
										'severity'  => 'error',
										'message'   => 'Fixture issue.',
									),
								),
							);
						},
						'permission_callback' => static function (): bool {
							return true;
						},
					)
				);
			}
		);
		do_action( 'wp_abilities_api_init' );
	}

	/**
	 * The decoded data of each blocked-transition row the post has.
	 *
	 * @param  int $post_id Post ID.
	 * @return array[]
	 */
	private function blocked_rows( int $post_id ): array
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT event_data FROM %i WHERE post_id = %d AND event_type = %s ORDER BY id ASC', Schema::get_table_name( 'workflows_events' ), $post_id, 'transition_blocked' ) );

		return array_map( static fn( string $json ): array => (array) json_decode( $json, true ), $rows );
	}

	/**
	 * The row's code is the code the caller was refused with.
	 *
	 * @dataProvider refusals
	 * @param string $role      The mover's role.
	 * @param string $to_status The stage they ask for.
	 * @param string $code      The refusal's error code.
	 */
	public function test_the_row_carries_the_code_of_the_refusal( string $role, string $to_status, string $code ): void
	{
		$user_id = (int) self::factory()->user->create( array( 'role' => $role ) );
		$post_id = (int) self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $user_id,
			)
		);
		update_post_meta( $post_id, StatusManager::SEQUENCE_META_KEY, $this->sequence_id );
		update_post_meta( $post_id, StatusManager::STAGE_META_KEY, 'drafting' );

		wp_set_current_user( $user_id );
		$request = new \WP_REST_Request( 'POST', "/vip-workflows/v1/workflow/post/{$post_id}/transition" );
		$request->set_param( 'to_status', $to_status );
		$response = rest_do_request( $request );

		$this->assertSame( $code, $response->get_data()['code'], 'The move was refused for the reason this case is about.' );
		$this->assertSame( 'drafting', get_post_meta( $post_id, StatusManager::STAGE_META_KEY, true ), 'The post did not move.' );

		$rows = $this->blocked_rows( $post_id );
		$this->assertCount( 1, $rows );
		$this->assertSame( $code, $rows[0]['code'] ?? null );
	}

	/**
	 * Each refusal that writes a blocked-transition row.
	 *
	 * An editor meets the tool and the field. An administrator meets neither:
	 * the default bypass lists skip tool checks and required fields for that
	 * role.
	 *
	 * @return array
	 */
	public static function refusals(): array
	{
		return array(
			'a role the transition does not allow' => array( 'author', 'desk', 'forbidden_transition' ),
			'a required tool that fails'           => array( 'editor', 'legal', 'tool_check_failed' ),
			'a required field that is empty'       => array( 'editor', 'live', 'required_fields_missing' ),
		);
	}
}
