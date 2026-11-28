<?php
/**
 * Test the runner.
 *
 * @package RapidCron
 *
 * phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open, WordPress.WP.AlternativeFunctions
 */

namespace PWCC\RapidCron\Tests;

use PWCC\RapidCron\Runner\Worker;

/**
 * Test the runner, which runs without WordPress.
 *
 * WP-CLI commands are recorded rather than run, and workers are stand-in PHP
 * processes.
 *
 * @group rapid-cron-internals
 * @group runner
 */
class Test_Runner_Daemon extends TestCase {

	const HOOK = 'rapid_cron_runner_test_hook';

	/**
	 * IDs of jobs inserted with the runner's connection, to delete afterwards.
	 *
	 * @var int[]
	 */
	private $job_ids = array();

	/**
	 * Runners created by the test.
	 *
	 * @var Test_Runner[]
	 */
	private $runners = array();

	/**
	 * Delete the rows written with the runner's connection, which are committed.
	 */
	public function tear_down() {
		if ( $this->job_ids && $this->runners ) {
			$db     = $this->runners[0]->get_db();
			$prefix = $this->runners[0]->get_table_prefix();
			$ids    = implode( ',', array_map( 'intval', $this->job_ids ) );

			$db->exec( "DELETE FROM {$prefix}rapid_cron_logs WHERE job IN ({$ids})" );
			$db->exec( "DELETE FROM {$prefix}rapid_cron_jobs WHERE id IN ({$ids})" );
		}

		$this->job_ids = array();
		$this->runners = array();

		parent::tear_down();
	}

	/**
	 * Get a runner connected to the test database.
	 *
	 * @param array       $options   Runner options.
	 * @param string|null $time_zone MySQL session time zone to use after connecting, null for the runner's.
	 * @return Test_Runner Runner.
	 */
	private function get_runner( $options = array(), $time_zone = null ) {
		global $wpdb;

		$runner = new Test_Runner( $options );

		if ( $time_zone ) {
			$runner->hooks->register(
				'Runner.connect_to_db.connected',
				function ( $db ) use ( $time_zone ) {
					$db->exec( "SET time_zone = '{$time_zone}'" );
					return $db;
				}
			);
		}

		$runner->connect( $wpdb->base_prefix );
		$this->runners[] = $runner;

		return $runner;
	}

	/**
	 * Insert a waiting job with the runner's connection.
	 *
	 * @param Test_Runner $runner   Runner.
	 * @param string      $next_run Next run, as SQL relative to UTC_TIMESTAMP(), eg `- INTERVAL 1 MINUTE`.
	 * @param int         $site     Site ID.
	 * @return int Job ID.
	 */
	private function insert_job( $runner, $next_run, $site = 1 ) {
		$table = $runner->get_table_prefix() . 'rapid_cron_jobs';
		$db    = $runner->get_db();

		$statement = $db->prepare(
			"INSERT INTO {$table} (site, hook, args, start, next_run, status)
			VALUES (:site, :hook, 'a:0:{}', UTC_TIMESTAMP() {$next_run}, UTC_TIMESTAMP() {$next_run}, 'waiting')"
		);
		$statement->execute(
			array(
				':site' => $site,
				':hook' => self::HOOK,
			)
		);

		$id              = (int) $db->lastInsertId();
		$this->job_ids[] = $id;

		return $id;
	}

	/**
	 * Limit the runner's next job query to the test hook.
	 *
	 * @param Test_Runner $runner Runner.
	 */
	private function limit_next_job_to_test_hook( $runner ) {
		$runner->hooks->register(
			'Runner.get_next_job.query',
			function ( $query ) {
				return str_replace( ' WHERE ', " WHERE hook = '" . self::HOOK . "' AND ", $query );
			}
		);
	}

	/**
	 * Test the runner only starts workers up to the maximum.
	 *
	 * @dataProvider data_has_spare_worker
	 *
	 * @param mixed $max_workers      Maximum workers option.
	 * @param int   $workers          Number of running workers.
	 * @param int   $expected_maximum Expected maximum workers.
	 * @param bool  $expected         Whether another worker can start.
	 */
	public function test_has_spare_worker( $max_workers, $workers, $expected_maximum, $expected ) {
		$runner = new Test_Runner( array( 'max_workers' => $max_workers ) );
		for ( $i = 0; $i < $workers; $i++ ) {
			$runner->add_worker( new \stdClass() );
		}

		$this->assertSame( $expected_maximum, $runner->options['max_workers'], 'The maximum should be an integer of at least 1.' );
		$this->assertSame( $expected, $runner->public_has_spare_worker(), 'Whether a worker can start is incorrect.' );
	}

	/**
	 * Data provider for test_has_spare_worker.
	 *
	 * @return array[] Test data.
	 */
	public function data_has_spare_worker() {
		return array(
			'integer, below maximum' => array( 2, 1, 2, true ),
			'integer, at maximum'    => array( 2, 2, 2, false ),
			'string, below maximum'  => array( '2', 1, 2, true ),
			'string, at maximum'     => array( '2', 2, 2, false ),
			'zero, uses one'         => array( 0, 0, 1, true ),
			'zero, at one'           => array( 0, 1, 1, false ),
		);
	}

	/**
	 * Test finished workers' jobs are recovered and logged using the exit code.
	 *
	 * @dataProvider data_check_workers
	 *
	 * @param int      $exit_code         Worker's exit code.
	 * @param int|null $marker_job        Job ID the worker says exited before finishing, null for none.
	 * @param int|null $expected_recovery Exit code passed to recovery, null for no recovery.
	 * @param string   $expected_log      Expected log status.
	 */
	public function test_check_workers( $exit_code, $marker_job, $expected_recovery, $expected_log ) {
		// Connected, as the recovery command looks up the site's URL.
		$runner = $this->get_runner();
		$logged = array();
		$runner->hooks->register(
			'Runner.check_workers.logger',
			function () use ( &$logged ) {
				return new Test_Runner_Logger( $logged );
			}
		);

		// A stand-in worker for job 123, which writes its message, if any, then exits.
		$message = $marker_job ? sprintf( Worker::EXIT_MARKER, $marker_job ) : '';
		$code    = sprintf( 'if ( $argv[1] ) { fwrite( STDERR, $argv[1] . PHP_EOL ); } exit( %d );', $exit_code );
		$process = proc_open(
			escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) . ' -- ' . escapeshellarg( $message ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		$this->assertIsResource( $process, 'The worker process should start.' );
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );
		$runner->add_worker( new Worker( $process, $pipes, $runner->make_job( 123 ) ) );

		// The runner prints progress, which isn't under test.
		ob_start();
		$timeout = microtime( true ) + 10;
		while ( $runner->count_workers() && microtime( true ) < $timeout ) {
			$runner->public_check_workers();
			usleep( 50000 );
		}
		ob_end_clean();

		$this->assertSame( 0, $runner->count_workers(), 'The worker should be cleaned up.' );

		$recoveries = array_values(
			array_filter(
				$runner->commands,
				function ( $command ) {
					return 'Recovery' === $command[0];
				}
			)
		);
		if ( null === $expected_recovery ) {
			$this->assertEmpty( $recoveries, 'The job should not be recovered.' );
		} else {
			$this->assertCount( 1, $recoveries, 'The job should be recovered once.' );
			$this->assertStringStartsWith( "wp rapid-cron recover 123 --exit-code={$expected_recovery}", $recoveries[0][1], 'The recovery command is incorrect.' );
		}

		$this->assertSame( array( array( 123, $expected_log ) ), $logged, 'The job should be logged once with the correct status.' );
	}

	/**
	 * Data provider for test_check_workers.
	 *
	 * @return array[] Test data.
	 */
	public function data_check_workers() {
		return array(
			'finished job'                     => array( 0, null, null, 'completed' ),
			'exit( 0 ) before finishing'       => array( 0, 123, 0, 'completed' ),
			'exit( 1 ) before finishing'       => array( 1, 123, 1, 'failed' ),
			'failed without finishing message' => array( 1, null, 1, 'failed' ),
			'another job\'s message'           => array( 0, 456, null, 'completed' ),
		);
	}

	/**
	 * Test the recovery command passes the exit code, and the site's URL on multisite.
	 */
	public function test_get_recover_command() {
		$runner  = $this->get_runner();
		$command = $runner->public_get_recover_command( $runner->make_job( 5 ), 3 );

		if ( is_multisite() ) {
			$site = get_site( 1 );
			$this->assertSame( 'wp rapid-cron recover 5 --exit-code=3 --url=' . escapeshellarg( $site->domain . $site->path ), $command );
		} else {
			$this->assertSame( 'wp rapid-cron recover 5 --exit-code=3', $command );
		}
	}

	/**
	 * Test the next job is chosen using UTC, whatever MySQL's time zone.
	 *
	 * Job times are stored in UTC.
	 */
	public function test_get_next_job_uses_utc() {
		$runner = $this->get_runner( array(), '+10:00' );
		$this->limit_next_job_to_test_hook( $runner );

		// Due in UTC. Not due in MySQL's time zone either way, so checks the query runs.
		$due = $this->insert_job( $runner, '- INTERVAL 1 MINUTE' );
		// Not due in UTC, but due in MySQL's time zone.
		$this->insert_job( $runner, '+ INTERVAL 1 HOUR' );

		$job = $runner->public_get_next_job();
		$this->assertNotFalse( $job, 'The due job should be next.' );
		$this->assertSame( $due, (int) $job->id, 'The due job should be next.' );

		$runner->get_db()->exec( "UPDATE {$runner->get_table_prefix()}rapid_cron_jobs SET status = 'completed' WHERE id = {$due}" );
		$this->assertFalse( $runner->public_get_next_job(), 'A job that is not due in UTC should not be next.' );
	}

	/**
	 * Test logs are timestamped in UTC, whatever MySQL's time zone.
	 */
	public function test_logger_uses_utc() {
		$runner = $this->get_runner( array(), '+10:00' );
		$id     = $this->insert_job( $runner, '- INTERVAL 1 MINUTE' );

		$logger = new \PWCC\RapidCron\Runner\Logger( $runner->get_db(), $runner->get_table_prefix() );
		$logger->log_job_completed( $runner->make_job( $id ) );

		$timestamp = $runner->get_db()->query( "SELECT timestamp FROM {$runner->get_table_prefix()}rapid_cron_logs WHERE job = {$id}" )->fetchColumn();
		$this->assertNotFalse( $timestamp, 'The job should be logged.' );
		$this->assertEqualsWithDelta( time(), strtotime( $timestamp . ' UTC' ), 5, 'The log should be timestamped in UTC.' );
	}

	/**
	 * Test jobs for sites that don't exist are deleted rather than run.
	 */
	public function test_run_job_deletes_job_for_missing_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Every job belongs to the site on single site.' );
		}

		$runner = $this->get_runner();
		$id     = $this->insert_job( $runner, '- INTERVAL 1 MINUTE', 999 );

		ob_start();
		$runner->public_run_job( $runner->make_job( $id, 999 ) );
		ob_end_clean();

		$this->assertSame( array( array( 'Delete', "wp rapid-cron delete {$id}" ) ), $runner->commands, 'The job should be deleted through WP-CLI.' );
		$this->assertSame( 0, $runner->count_workers(), 'No worker should start.' );
	}
}
