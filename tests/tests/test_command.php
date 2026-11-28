<?php
/**
 * Test the WP-CLI command.
 *
 * @package RapidCron
 */

namespace PWCC\RapidCron\Tests;

use PWCC\RapidCron\Command;
use PWCC\RapidCron\Job;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use WP_CLI;
use WP_CLI\ExitException;
use WP_CLI\Loggers\Execution;

/**
 * Test the `wp rapid-cron` command.
 *
 * WP-CLI is loaded from its phar by the test bootstrap. These tests are
 * skipped if it can't be found.
 *
 * While testing, WP-CLI throws ExitException rather than exiting, and its
 * output is captured by an Execution logger.
 *
 * @group rapid-cron-internals
 * @group command
 */
class Test_Command extends TestCase {

	const HOOK = 'rapid_cron_command_test_hook';

	/**
	 * WP-CLI's output.
	 *
	 * @var Execution
	 */
	private $logger;

	/**
	 * WP-CLI's capture_exit property.
	 *
	 * @var ReflectionProperty
	 */
	private $capture_exit;

	/**
	 * WP-CLI's capture_exit value before the test.
	 *
	 * @var bool
	 */
	private $previous_capture_exit;

	/**
	 * Capture WP-CLI's output and exits.
	 */
	public function set_up() {
		parent::set_up();

		if ( ! class_exists( Command::class ) ) {
			$this->markTestSkipped( 'WP-CLI is not available.' );
		}

		$this->logger = new Execution();
		WP_CLI::set_logger( $this->logger );

		$this->capture_exit = new ReflectionProperty( WP_CLI::class, 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			$this->capture_exit->setAccessible( true );
		}
		$this->previous_capture_exit = $this->capture_exit->getValue();
		$this->capture_exit->setValue( null, true );
	}

	/**
	 * Restore WP-CLI's exits.
	 */
	public function tear_down() {
		if ( $this->capture_exit ) {
			$this->capture_exit->setValue( null, $this->previous_capture_exit );
		}

		// Running a job ignores SIGTERM.
		if ( function_exists( 'pcntl_signal' ) ) {
			pcntl_signal( SIGTERM, SIG_DFL );
		}

		parent::tear_down();
	}

	/**
	 * Schedule the test event and get its job.
	 *
	 * @param bool $recurring Whether the event is recurring.
	 * @param bool $running   Whether to lock the job as if it were running.
	 * @return Job The job.
	 */
	private function schedule_job( $recurring = false, $running = false ) {
		if ( $recurring ) {
			wp_schedule_event( time() - MINUTE_IN_SECONDS, 'hourly', self::HOOK, array( 'arg' ) );
		} else {
			wp_schedule_single_event( time() - MINUTE_IN_SECONDS, self::HOOK, array( 'arg' ) );
		}

		$jobs = Job::get_jobs_by_query(
			array(
				'hook' => self::HOOK,
				'args' => array( 'arg' ),
			)
		);
		$this->assertNotEmpty( $jobs, 'The test job should be scheduled.' );

		if ( $running ) {
			$this->assertTrue( $jobs[0]->lock(), 'The test job should lock.' );
		}

		return $this->get_fresh_job( $jobs[0]->id );
	}

	/**
	 * Get a job from the database, bypassing the job cache.
	 *
	 * @param int $id Job ID.
	 * @return Job|null The job, or null if it doesn't exist.
	 */
	private function get_fresh_job( $id ) {
		wp_cache_delete( "job::{$id}", 'rapid-cron-jobs' );
		return Job::get( $id );
	}

	/**
	 * Run a command method, returning the exit code if it exits.
	 *
	 * @param string $method     Command method.
	 * @param array  $args       Positional arguments.
	 * @param array  $assoc_args Associative arguments.
	 * @return int|null Exit code, or null if the command didn't exit.
	 */
	private function run_command( $method, $args, $assoc_args = array() ) {
		try {
			( new Command() )->$method( $args, $assoc_args );
		} catch ( ExitException $e ) {
			return $e->getCode();
		}

		return null;
	}

	/**
	 * Test running a job that doesn't exist fails.
	 */
	public function test_run_invalid_job() {
		$this->assertSame( 1, $this->run_command( 'run', array( '999999' ) ), 'The command should exit with an error.' );
		$this->assertStringContainsString( 'Invalid job ID', $this->logger->stderr, 'The error is incorrect.' );
	}

	/**
	 * Test running a job locked by another worker leaves it alone.
	 */
	public function test_run_locked_job() {
		$job = $this->schedule_job( false, true );
		$ran = false;
		add_action(
			self::HOOK,
			function () use ( &$ran ) {
				$ran = true;
			}
		);

		$this->assertNull( $this->run_command( 'run', array( $job->id ) ), 'The command should not exit.' );
		$this->assertStringContainsString( 'Job locked by another instance.', $this->logger->stderr, 'A warning should be shown.' );
		$this->assertFalse( $ran, 'The hook should not run.' );
		$this->assertSame( 'running', $this->get_fresh_job( $job->id )->status, 'The job should be left running.' );
	}

	/**
	 * Test running a job runs its hook and finishes it.
	 *
	 * Running a job defines `RAPID_CRON_JOB_ID` and `DOING_CRON` for the rest
	 * of the test run. SIGTERM, which it ignores, is restored after each test.
	 *
	 * @dataProvider data_run_job
	 *
	 * @param bool     $recurring         Whether the job is recurring.
	 * @param string   $outcome           How the hook ends: `return`, `error`, `halt` or `throw`.
	 * @param int|null $expected_exit     Expected exit code, null if the command doesn't exit.
	 * @param bool     $expected_throw    Whether the hook's exception should be rethrown.
	 * @param string   $expected_status   Expected job status.
	 */
	public function test_run_job( $recurring, $outcome, $expected_exit, $expected_throw, $expected_status ) {
		$job      = $this->schedule_job( $recurring );
		$next_run = $job->next_run;
		$hook_ran = false;

		add_action(
			self::HOOK,
			function ( $arg ) use ( $outcome, &$hook_ran ) {
				$hook_ran = $arg;
				switch ( $outcome ) {
					case 'error':
						WP_CLI::error( 'Hook failed.' );
						break;
					case 'halt':
						WP_CLI::halt( 0 );
						break;
					case 'throw':
						throw new RuntimeException( 'Hook threw.' );
				}
			}
		);

		$thrown = false;
		try {
			$exit = $this->run_command( 'run', array( $job->id ) );
		} catch ( RuntimeException $e ) {
			$thrown = true;
			$exit   = null;
		}

		$this->assertSame( 'arg', $hook_ran, 'The hook should run with the job\'s arguments.' );
		$this->assertSame( $expected_exit, $exit, 'The exit code is incorrect.' );
		$this->assertSame( $expected_throw, $thrown, 'Whether the hook\'s exception is rethrown is incorrect.' );
		$this->assertSame( $expected_status, $this->get_fresh_job( $job->id )->status, 'The job status is incorrect.' );
		$this->assertTrue( $this->capture_exit->getValue(), 'WP-CLI\'s capture_exit setting should be restored.' );

		if ( $recurring ) {
			$this->assertGreaterThan( $next_run, $this->get_fresh_job( $job->id )->next_run, 'The recurring job should be rescheduled.' );
		}
	}

	/**
	 * Data provider for test_run_job.
	 *
	 * @return array[] Test data.
	 */
	public function data_run_job() {
		return array(
			'single, returns'            => array( false, 'return', null, false, 'completed' ),
			'single, WP_CLI::error()'    => array( false, 'error', 1, false, 'failed' ),
			'single, WP_CLI::halt( 0 )'  => array( false, 'halt', 0, false, 'completed' ),
			'single, throws'             => array( false, 'throw', null, true, 'failed' ),
			'recurring, returns'         => array( true, 'return', null, false, 'waiting' ),
			'recurring, WP_CLI::error()' => array( true, 'error', 1, false, 'waiting' ),
		);
	}

	/**
	 * Test jobs whose process ends before the hook returns are finished or left for the runner.
	 *
	 * @dataProvider data_finish_on_shutdown
	 *
	 * @param bool   $recurring       Whether the job is recurring.
	 * @param int    $error_type      Type of the last error, 0 for none.
	 * @param string $expected_status Expected job status.
	 * @param bool   $expected_marker Whether the runner should be told to finish the job.
	 */
	public function test_finish_on_shutdown( $recurring, $error_type, $expected_status, $expected_marker ) {
		$job    = $this->schedule_job( $recurring, true );
		$error  = $error_type ? array( 'type' => $error_type ) : null;
		$stderr = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		$method = new ReflectionMethod( Command::class, 'finish_on_shutdown' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$method->invoke( null, $job, $error, $stderr );

		rewind( $stderr );
		$output = stream_get_contents( $stderr );

		$this->assertSame( $expected_status, $this->get_fresh_job( $job->id )->status, 'The job status is incorrect.' );
		if ( $expected_marker ) {
			$this->assertSame( sprintf( Command::EXIT_MARKER, $job->id ) . PHP_EOL, $output, 'The runner should be told to finish the job.' );
		} else {
			$this->assertSame( '', $output, 'The runner should not be told to finish the job.' );
		}
	}

	/**
	 * Data provider for test_finish_on_shutdown.
	 *
	 * @return array[] Test data.
	 */
	public function data_finish_on_shutdown() {
		return array(
			'single, exit()'              => array( false, 0, 'running', true ),
			'single, exit() after notice' => array( false, E_USER_NOTICE, 'running', true ),
			'single, fatal error'         => array( false, E_ERROR, 'failed', false ),
			'recurring, exit()'           => array( true, 0, 'waiting', false ),
			'recurring, fatal error'      => array( true, E_ERROR, 'waiting', false ),
		);
	}

	/**
	 * Test recovering a running job finishes it using the exit code.
	 *
	 * @dataProvider data_recover_running_job
	 *
	 * @param bool        $recurring        Whether the job is recurring.
	 * @param string|null $exit_code        The `--exit-code` option, null to leave it out.
	 * @param string      $expected_status  Expected job status.
	 * @param string      $expected_outcome Expected outcome in the success message.
	 */
	public function test_recover_running_job( $recurring, $exit_code, $expected_status, $expected_outcome ) {
		$job        = $this->schedule_job( $recurring, true );
		$assoc_args = null === $exit_code ? array() : array( 'exit-code' => $exit_code );

		$this->assertNull( $this->run_command( 'recover', array( $job->id ), $assoc_args ), 'The command should succeed.' );
		$this->assertSame( $expected_status, $this->get_fresh_job( $job->id )->status, 'The job status is incorrect.' );
		$this->assertStringContainsString( "Job {$job->id} recovered as {$expected_outcome}.", $this->logger->stdout, 'The success message is incorrect.' );
	}

	/**
	 * Data provider for test_recover_running_job.
	 *
	 * @return array[] Test data.
	 */
	public function data_recover_running_job() {
		return array(
			'single, no exit code'    => array( false, null, 'failed', 'failed' ),
			'single, exit code 0'     => array( false, '0', 'completed', 'completed' ),
			'single, exit code 1'     => array( false, '1', 'failed', 'failed' ),
			'single, exit code -1'    => array( false, '-1', 'failed', 'failed' ),
			'recurring, exit code 0'  => array( true, '0', 'waiting', 'rescheduled' ),
			'recurring, no exit code' => array( true, null, 'waiting', 'rescheduled' ),
		);
	}

	/**
	 * Test recovering a job that isn't running leaves it alone.
	 */
	public function test_recover_waiting_job() {
		$job = $this->schedule_job();

		$this->assertNull( $this->run_command( 'recover', array( $job->id ), array( 'exit-code' => '1' ) ), 'The command should succeed.' );
		$this->assertSame( 'waiting', $this->get_fresh_job( $job->id )->status, 'The job should be left waiting.' );
		$this->assertStringContainsString( "Job {$job->id} is waiting, nothing to recover.", $this->logger->stdout, 'The message is incorrect.' );
	}

	/**
	 * Test recovering a job that doesn't exist fails.
	 */
	public function test_recover_invalid_job() {
		$this->assertSame( 1, $this->run_command( 'recover', array( '999999' ) ), 'The command should exit with an error.' );
		$this->assertStringContainsString( 'Invalid job ID', $this->logger->stderr, 'The error is incorrect.' );
	}

	/**
	 * Test deleting a waiting job.
	 */
	public function test_delete_waiting_job() {
		$job = $this->schedule_job();

		$this->assertNull( $this->run_command( 'delete', array( $job->id ) ), 'The command should succeed.' );
		$this->assertNull( $this->get_fresh_job( $job->id ), 'The job should be deleted.' );
		$this->assertStringContainsString( "Job {$job->id} deleted.", $this->logger->stdout, 'The success message is incorrect.' );
	}

	/**
	 * Test running jobs aren't deleted.
	 */
	public function test_delete_running_job() {
		$job = $this->schedule_job( false, true );

		$this->assertSame( 1, $this->run_command( 'delete', array( $job->id ) ), 'The command should exit with an error.' );
		$this->assertSame( 'running', $this->get_fresh_job( $job->id )->status, 'The job should be kept.' );
		$this->assertStringContainsString( 'Cannot delete running jobs', $this->logger->stderr, 'The error is incorrect.' );
	}

	/**
	 * Test deleting a job that doesn't exist fails.
	 */
	public function test_delete_invalid_job() {
		$this->assertSame( 1, $this->run_command( 'delete', array( '999999' ) ), 'The command should exit with an error.' );
		$this->assertStringContainsString( 'Invalid job ID', $this->logger->stderr, 'The error is incorrect.' );
	}

	/**
	 * Test listing jobs a page at a time.
	 *
	 * @dataProvider data_jobs_pages
	 *
	 * @param string $page     The `--page` option.
	 * @param int[]  $expected Indexes of the expected jobs, newest first.
	 */
	public function test_jobs_pages( $page, $expected ) {
		$ids = array();
		for ( $i = 1; $i <= 3; $i++ ) {
			wp_schedule_single_event( time() + DAY_IN_SECONDS + $i, self::HOOK, array( $i ) );
			$jobs  = Job::get_jobs_by_query(
				array(
					'hook' => self::HOOK,
					'args' => array( $i ),
				)
			);
			$ids[] = (int) $jobs[0]->id;
		}

		ob_start();
		$exit   = $this->run_command(
			'jobs',
			array(),
			array(
				'hook'   => self::HOOK,
				'limit'  => '2',
				'page'   => $page,
				'format' => 'json',
			)
		);
		$output = ob_get_clean();

		$this->assertNull( $exit, 'The command should succeed.' );
		$listed = array_map( 'intval', wp_list_pluck( json_decode( $output, true ), 'id' ) );
		$this->assertSame(
			array_map(
				function ( $index ) use ( $ids ) {
					return $ids[ $index ];
				},
				$expected
			),
			$listed,
			'The listed jobs are incorrect.'
		);
	}

	/**
	 * Data provider for test_jobs_pages.
	 *
	 * @return array[] Test data.
	 */
	public function data_jobs_pages() {
		return array(
			'page 1'  => array( '1', array( 2, 1 ) ),
			'page 2'  => array( '2', array( 0 ) ),
			'page 0'  => array( '0', array( 2, 1 ) ),
			'page -1' => array( '-1', array( 2, 1 ) ),
		);
	}

	/**
	 * Test listing a page with no jobs fails.
	 */
	public function test_jobs_empty_page() {
		wp_schedule_single_event( time() + DAY_IN_SECONDS, self::HOOK );

		$exit = $this->run_command(
			'jobs',
			array(),
			array(
				'hook' => self::HOOK,
				'page' => '2',
			)
		);

		$this->assertSame( 1, $exit, 'The command should exit with an error.' );
		$this->assertStringContainsString( 'No Rapid Cron jobs found.', $this->logger->stderr, 'The error is incorrect.' );
	}
}
