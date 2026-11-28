<?php
/**
 * Test deleting sites.
 *
 * @package RapidCron
 */

namespace PWCC\RapidCron\Tests;

use PWCC\RapidCron\Job;

use function PWCC\RapidCron\Database\get_table_name;

/**
 * Test delete_site_jobs().
 *
 * Core stores a site's events in its options table, which is dropped with the
 * site, so this has no core equivalent.
 *
 * @group rapid-cron-internals
 */
class Test_Delete_Site extends TestCase {

	const HOOK = 'rapid_cron_test_hook';

	/**
	 * ID of the site to delete.
	 *
	 * @var int
	 */
	private $site_id;

	/**
	 * Set up the site to delete.
	 *
	 * On multisite a real site is created. On single site, a site ID that
	 * doesn't exist is used.
	 */
	public function set_up() {
		parent::set_up();

		$this->site_id = is_multisite() ? self::factory()->blog->create() : 999;
	}

	/**
	 * Insert a job for another site directly, as jobs are scheduled for the current site.
	 *
	 * @param string $status Job status.
	 * @return int Job ID.
	 */
	private function insert_site_job( $status ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			get_table_name( 'jobs' ),
			array(
				'site'     => $this->site_id,
				'hook'     => self::HOOK,
				'args'     => serialize( array( $status ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- matches stored format.
				'start'    => gmdate( 'Y-m-d H:i:s' ),
				'next_run' => gmdate( 'Y-m-d H:i:s' ),
				'status'   => $status,
			)
		);
		Job::flush_query_cache();

		return $wpdb->insert_id;
	}

	/**
	 * Delete the site.
	 *
	 * On single site, where WP_Site and wp_delete_site() aren't loaded, the
	 * wp_delete_site action is fired with a stand-in that has the same `id`
	 * property.
	 */
	private function delete_site() {
		if ( is_multisite() ) {
			$this->assertNotWPError( wp_delete_site( $this->site_id ), 'The site should be deleted.' );
			return;
		}

		do_action( 'wp_delete_site', (object) array( 'id' => $this->site_id ) );
	}

	/**
	 * Test deleting a site deletes its jobs, including running ones.
	 */
	public function test_deleting_site_deletes_its_jobs() {
		$waiting = $this->insert_site_job( 'waiting' );
		$running = $this->insert_site_job( 'running' );

		// Prime the caches.
		$this->assertInstanceOf( Job::class, Job::get( $waiting ), 'The waiting job should exist.' );
		$this->assertInstanceOf( Job::class, Job::get( $running ), 'The running job should exist.' );
		$this->assertCount( 2, Job::get_by_site( $this->site_id ), 'The site should have two jobs.' );

		$this->delete_site();

		$this->assertNull( Job::get( $waiting ), 'The waiting job should be deleted.' );
		$this->assertNull( Job::get( $running ), 'The running job should be deleted.' );
		$this->assertEmpty( Job::get_by_site( $this->site_id ), 'The site should have no jobs.' );
	}

	/**
	 * Test deleting a site leaves other sites' jobs alone.
	 */
	public function test_deleting_site_keeps_other_sites_jobs() {
		$this->insert_site_job( 'waiting' );
		wp_schedule_single_event( time(), self::HOOK );

		$this->delete_site();

		$this->assertNotFalse( wp_next_scheduled( self::HOOK ), 'The current site\'s event should remain.' );
	}
}
