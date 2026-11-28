<?php
/**
 * Runner for testing.
 *
 * @package RapidCron
 */

namespace PWCC\RapidCron\Tests;

use PWCC\RapidCron\Runner\Job;
use PWCC\RapidCron\Runner\Runner;
use PWCC\RapidCron\Runner\Worker;

/**
 * Runner that records WP-CLI commands rather than running them.
 *
 * The runner's database connection is separate from WordPress's, so it can't
 * see rows written in a test's transaction. Rows the runner needs must be
 * written with its connection, from get_db().
 */
class Test_Runner extends Runner {

	/**
	 * WP-CLI commands the runner would have run.
	 *
	 * @var array[] List of `array( $label, $command )`.
	 */
	public $commands = array();

	/**
	 * Connect to the test database.
	 *
	 * Runner::bootstrap() loads wp-config.php, so is replaced by this.
	 *
	 * @param string $table_prefix Table prefix.
	 */
	public function connect( $table_prefix ) {
		$this->table_prefix = $table_prefix;
		$this->connect_to_db();
	}

	/**
	 * Get the runner's database connection.
	 *
	 * @return \PDO Database connection.
	 */
	public function get_db() {
		return $this->db;
	}

	/**
	 * Get the table prefix.
	 *
	 * @return string Table prefix.
	 */
	public function get_table_prefix() {
		return $this->table_prefix;
	}

	/**
	 * Create a runner job for an ID and site.
	 *
	 * @param int $id   Job ID.
	 * @param int $site Site ID.
	 * @return Job The job.
	 */
	public function make_job( $id, $site = 1 ) {
		$job       = new Job( $this->db, $this->table_prefix );
		$job->id   = $id;
		$job->site = $site;

		return $job;
	}

	/**
	 * Record a WP-CLI command rather than running it.
	 *
	 * @param Job    $job     The job the command is for.
	 * @param string $command The command to run.
	 * @param string $label   Label for the command's output.
	 * @return int Exit code.
	 */
	protected function run_wp_cli_command( $job, $command, $label ) {
		$this->commands[] = array( $label, $command );
		return 0;
	}

	/**
	 * Add a worker.
	 *
	 * @param Worker|object $worker Worker.
	 */
	public function add_worker( $worker ) {
		$this->workers[] = $worker;
	}

	/**
	 * Count the workers.
	 *
	 * @return int Number of workers.
	 */
	public function count_workers() {
		return count( $this->workers );
	}

	/**
	 * Expose check_workers().
	 *
	 * @return mixed Result.
	 */
	public function public_check_workers() {
		return $this->check_workers();
	}

	/**
	 * Expose get_next_job().
	 *
	 * @return Job|false Next job, or false if none.
	 */
	public function public_get_next_job() {
		return $this->get_next_job();
	}

	/**
	 * Expose run_job().
	 *
	 * @param Job $job Job.
	 */
	public function public_run_job( $job ) {
		$this->run_job( $job );
	}

	/**
	 * Expose get_recover_command().
	 *
	 * @param Job $job       Job.
	 * @param int $exit_code Exit code.
	 * @return string Command.
	 */
	public function public_get_recover_command( $job, $exit_code ) {
		return $this->get_recover_command( $job, $exit_code );
	}

	/**
	 * Expose has_spare_worker().
	 *
	 * @return bool Whether another worker can start.
	 */
	public function public_has_spare_worker() {
		return $this->has_spare_worker();
	}
}
