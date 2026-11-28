<?php
/**
 * Runner logger for testing.
 *
 * @package RapidCron
 */

namespace PWCC\RapidCron\Tests;

/**
 * Logger that records what it's asked to log.
 */
class Test_Runner_Logger {

	/**
	 * Logged jobs.
	 *
	 * @var array[] List of `array( $job_id, $status )`.
	 */
	private $logged;

	/**
	 * Set up the logger.
	 *
	 * @param array[] $logged Logged jobs, by reference.
	 */
	public function __construct( &$logged ) {
		$this->logged = &$logged;
	}

	/**
	 * Log a completed job.
	 *
	 * @param \PWCC\RapidCron\Runner\Job $job The job.
	 */
	public function log_job_completed( $job ) {
		$this->logged[] = array( (int) $job->id, 'completed' );
	}

	/**
	 * Log a failed job.
	 *
	 * @param \PWCC\RapidCron\Runner\Job $job The job.
	 */
	public function log_job_failed( $job ) {
		$this->logged[] = array( (int) $job->id, 'failed' );
	}
}
