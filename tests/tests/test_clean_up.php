<?php
/**
 * Test cleaning up old jobs and logs.
 *
 * @package RapidCron
 */

namespace PWCC\RapidCron\Tests;

use PWCC\RapidCron\Job;

use function PWCC\RapidCron\Database\get_table_name;

/**
 * Test the clean up of completed and failed jobs.
 *
 * Core has no job table to clean up.
 *
 * @group rapid-cron-internals
 */
class Test_Clean_Up extends TestCase {

	const HOOK = 'rapid_cron_test_hook';

	/**
	 * MySQL session time zone before the test.
	 *
	 * @var string
	 */
	private $time_zone;

	/**
	 * Set MySQL's session time zone ahead of UTC.
	 *
	 * Job and log times are stored in UTC, so the clean up must compare them
	 * with UTC rather than MySQL's time zone.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->time_zone = $wpdb->get_var( 'SELECT @@session.time_zone' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "SET time_zone = '+10:00'" );
	}

	/**
	 * Restore MySQL's session time zone.
	 */
	public function tear_down() {
		global $wpdb;

		if ( $this->time_zone ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'SET time_zone = %s', $this->time_zone ) );
		}

		parent::tear_down();
	}

	/**
	 * Insert a job and a log entry dated relative to the UTC cut off.
	 *
	 * @param string $status   Job status.
	 * @param string $interval Age of the cut off, eg `3 DAY`.
	 * @param int    $hours    Hours after the cut off to date the job and log.
	 * @return int Job ID.
	 */
	private function insert_job_and_log( $status, $interval, $hours ) {
		global $wpdb;

		$date = "UTC_TIMESTAMP() - INTERVAL {$interval} + INTERVAL %d HOUR";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the interval is from the data provider, and the date's placeholder is interpolated.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (site, hook, args, start, next_run, status) VALUES (%d, %s, %s, {$date}, {$date}, %s)",
				get_table_name( 'jobs' ),
				get_current_blog_id(),
				self::HOOK,
				serialize( array( $hours ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- matches stored format.
				$hours,
				$hours,
				$status
			)
		);
		$id = (int) $wpdb->insert_id;

		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (job, status, timestamp, content) VALUES (%d, %s, {$date}, '')",
				get_table_name( 'logs' ),
				$id,
				$status,
				$hours
			)
		);
		// phpcs:enable

		Job::flush_query_cache();

		return $id;
	}

	/**
	 * Count a job's rows in the job and log tables.
	 *
	 * @param int $id Job ID.
	 * @return int[] Number of job rows and log rows.
	 */
	private function count_rows( $id ) {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		return array(
			(int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id = %d', get_table_name( 'jobs' ), $id ) ),
			(int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE job = %d', get_table_name( 'logs' ), $id ) ),
		);
		// phpcs:enable
	}

	/**
	 * Test the clean up uses UTC to decide what is old enough to delete.
	 *
	 * @dataProvider data_clean_up_uses_utc
	 *
	 * @param string   $status   Job status.
	 * @param string   $interval How old jobs must be to be deleted.
	 * @param callable $clean_up Clean up function.
	 */
	public function test_clean_up_uses_utc( $status, $interval, $clean_up ) {
		// Younger than the cut off in UTC, but older in MySQL's time zone.
		$keep = $this->insert_job_and_log( $status, $interval, 5 );
		// Older than the cut off.
		$delete = $this->insert_job_and_log( $status, $interval, -1 );

		$clean_up();

		$this->assertSame( array( 1, 1 ), $this->count_rows( $keep ), 'A job and log younger than the cut off should be kept.' );
		$this->assertSame( array( 0, 0 ), $this->count_rows( $delete ), 'A job and log older than the cut off should be deleted.' );
	}

	/**
	 * Data provider for test_clean_up_uses_utc.
	 *
	 * @return array[] Test data.
	 */
	public function data_clean_up_uses_utc() {
		return array(
			'completed jobs' => array( 'completed', '3 DAY', 'PWCC\RapidCron\CleanUp\cleanup_completed_jobs' ),
			'failed jobs'    => array( 'failed', '3 MONTH', 'PWCC\RapidCron\CleanUp\cleanup_failed_jobs' ),
		);
	}
}
