<?php
/**
 * The Email channel is configured only when a recipient option is set.
 *
 * @package VIPWorkflows\Tests\Integration
 */

declare( strict_types=1 );

namespace VIPWorkflows\Tests\Integration;

use VIPWorkflows\Notifications\Channels\EmailChannel;

/**
 * Covers EmailChannel::is_configured() against stored settings.
 */
class EmailChannelConfiguredTest extends TestCase {

	public function test_a_channel_with_no_saved_settings_is_not_configured(): void {
		$channel = new EmailChannel();

		$this->assertSame( array(), $channel->get_settings() );
		$this->assertFalse( $channel->is_configured() );
	}

	/**
	 * Saved settings, and whether the channel then counts as configured.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: bool}>
	 */
	public function data_saved_settings(): array {
		return array(
			'author only'            => array( array( 'notify_author' => true ), true ),
			'administrators only'    => array( array( 'notify_admins' => true ), true ),
			'one extra address only' => array( array( 'additional_recipients' => 'desk@example.org' ), true ),
			'every option off'       => array(
				array(
					'notify_author'         => false,
					'notify_admins'         => false,
					'additional_recipients' => '',
				),
				false,
			),
		);
	}

	/**
	 * @dataProvider data_saved_settings
	 *
	 * @param array<string, mixed> $settings Saved settings.
	 * @param bool                 $expected Whether the channel is configured.
	 */
	public function test_saved_settings_decide_if_the_channel_is_configured( array $settings, bool $expected ): void {
		$channel = new EmailChannel();
		$channel->update_settings( $settings );

		$this->assertSame( $expected, $channel->is_configured() );
	}

	/**
	 * Save Email settings through the REST route, as an administrator.
	 *
	 * @param array<string, mixed> $settings Settings to post.
	 * @return \WP_REST_Response
	 */
	private function save_through_the_route( array $settings ): \WP_REST_Response {
		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new \WP_REST_Request( 'POST', '/vip-workflows/v1/notifications/email/settings' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $settings ) );

		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );

		return $response;
	}

	public function test_a_save_that_sets_a_recipient_answers_configured(): void {
		$data = $this->save_through_the_route( array( 'notify_admins' => true ) )->get_data();

		$this->assertArrayHasKey( 'configured', $data );
		$this->assertTrue( $data['configured'] );
	}

	public function test_a_save_with_every_option_off_answers_not_configured(): void {
		$data = $this->save_through_the_route( array( 'notify_admins' => false ) )->get_data();

		$this->assertArrayHasKey( 'configured', $data );
		$this->assertFalse( $data['configured'] );
	}
}
