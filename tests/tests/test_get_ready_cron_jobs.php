<?php
/**
 * Test getting cron jobs that are ready to run.
 *
 * @package RapidCron
 */

namespace PWCC\RapidCron\Tests;

/**
 * Test pre_get_ready_cron_jobs().
 */
class Test_Get_Ready_Cron_Jobs extends TestCase {

	const HOOK = 'rapid_cron_test_hook';

	/**
	 * Count the ready events for a hook.
	 *
	 * @param string $hook Hook to count.
	 * @return int Number of ready events.
	 */
	private function count_ready_events( $hook ) {
		$count = 0;

		foreach ( wp_get_ready_cron_jobs() as $hooks ) {
			if ( isset( $hooks[ $hook ] ) ) {
				$count += count( $hooks[ $hook ] );
			}
		}

		return $count;
	}

	/**
	 * Test events that are due are ready, whatever their arguments.
	 */
	public function test_due_events_are_ready() {
		wp_schedule_single_event( time() - MINUTE_IN_SECONDS, self::HOOK );
		wp_schedule_single_event( time() - MINUTE_IN_SECONDS, self::HOOK, array( 'with-args' ) );
		wp_schedule_event( time() - MINUTE_IN_SECONDS, 'hourly', self::HOOK, array( 'recurring' ) );

		$this->assertSame( 3, $this->count_ready_events( self::HOOK ), 'Every due event should be ready.' );
	}

	/**
	 * Test events that aren't due aren't ready.
	 */
	public function test_future_events_are_not_ready() {
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::HOOK );

		$this->assertSame( 0, $this->count_ready_events( self::HOOK ), 'A future event should not be ready.' );
	}

	/**
	 * Test running events aren't ready.
	 *
	 * Core removes events before running them, so they aren't run again by a
	 * second request.
	 *
	 * @dataProvider data_running_events_are_not_ready
	 *
	 * @param bool $recurring Whether the event is recurring.
	 */
	public function test_running_events_are_not_ready( $recurring ) {
		if ( $recurring ) {
			wp_schedule_event( time() - MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		} else {
			wp_schedule_single_event( time() - MINUTE_IN_SECONDS, self::HOOK );
		}
		$this->assertSame( 1, $this->count_ready_events( self::HOOK ), 'The event should be ready before it runs.' );

		$ready_while_running = null;
		$this->run_next_event(
			self::HOOK,
			function () use ( &$ready_while_running ) {
				$ready_while_running = $this->count_ready_events( self::HOOK );
			}
		);

		$this->assertSame( 0, $ready_while_running, 'The running event should not be ready.' );
	}

	/**
	 * Data provider for test_running_events_are_not_ready.
	 *
	 * @return array[] Test data.
	 */
	public function data_running_events_are_not_ready() {
		return array(
			'single event'    => array( false ),
			'recurring event' => array( true ),
		);
	}
}
