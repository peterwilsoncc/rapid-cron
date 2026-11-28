<?php
/**
 * Rapid Cron job storage
 *
 * @package           RapidCron
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, Squiz.Commenting.FunctionComment.ParamCommentFullStop
 */

namespace PWCC\RapidCron\JobStorage;

use PWCC\RapidCron\Job;
use WP_Error;

/**
 * Register hooks for WordPress.
 */
function bootstrap() {
	add_filter( 'pre_update_option_cron', __NAMESPACE__ . '\\update_cron_array', 10, 2 );
	add_filter( 'pre_option_cron', __NAMESPACE__ . '\\get_cron_array' );

	// Filters introduced in WP 5.1.
	add_filter( 'pre_schedule_event', __NAMESPACE__ . '\\pre_schedule_event', 10, 3 );
	add_filter( 'pre_reschedule_event', __NAMESPACE__ . '\\pre_reschedule_event', 10, 3 );
	add_filter( 'pre_unschedule_event', __NAMESPACE__ . '\\pre_unschedule_event', 10, 5 );
	add_filter( 'pre_clear_scheduled_hook', __NAMESPACE__ . '\\pre_clear_scheduled_hook', 10, 4 );
	add_filter( 'pre_unschedule_hook', __NAMESPACE__ . '\\pre_unschedule_hook', 10, 3 );
	add_filter( 'pre_get_scheduled_event', __NAMESPACE__ . '\\pre_get_scheduled_event', 10, 4 );
	add_filter( 'pre_get_ready_cron_jobs', __NAMESPACE__ . '\\pre_get_ready_cron_jobs' );

	add_action( 'wp_delete_site', __NAMESPACE__ . '\\delete_site_jobs' );
}

/**
 * Delete the jobs of a site that has been deleted.
 *
 * Core stores a site's events in its options table, which is dropped with the
 * site, so its events go with it. Running jobs are deleted too. Their worker
 * finds the job missing when it finishes, so leaves it alone.
 *
 * The runner also deletes jobs for missing sites, as a backstop for sites
 * deleted without this hook firing.
 *
 * @param \WP_Site $site The deleted site.
 * @return int|false Number of jobs deleted, or false on failure.
 */
function delete_site_jobs( $site ) {
	global $wpdb;

	// Get the IDs first so the job caches can be cleared.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- must not be cached.
	$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE site = %d', Job::get_job_table(), $site->id ) );

	if ( empty( $ids ) ) {
		return 0;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- deleting.
	$result = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE site = %d', Job::get_job_table(), $site->id ) );

	// Flush the caches.
	Job::flush_query_cache();
	wp_cache_delete_multiple(
		array_map(
			function ( $id ) {
				return "job::{$id}";
			},
			$ids
		),
		'rapid-cron-jobs'
	);

	return $result;
}

/**
 * Get jobs for the specified site.
 *
 * @param int|\stdClass $site Site ID or object (from {@see get_blog_details}) to get jobs for. Null for current site.
 * @return Job[] List of jobs on the site.
 */
function get_jobs( $site = null ) {
	global $wpdb;

	if ( empty( $site ) ) {
		$site = get_current_blog_id();
	}

	return Job::get_by_site( $site );
}

/**
 * Schedule an event with Rapid Cron.
 *
 * @param null|bool|WP_Error $pre Value to return instead. Default null to continue adding the event.
 * @param \stdClass          $event {
 *              An object containing an event's data.
 *
 *     @type string       $hook      Action hook to execute when the event is run.
 *     @type int          $timestamp Unix timestamp (UTC) for when to next run the event.
 *     @type string|false $schedule  How often the event should subsequently recur.
 *     @type array        $args      Array containing each separate argument to pass to the hook's callback function.
 *     @type int          $interval  The interval time in seconds for the schedule. Only present for recurring events.
 * }
 * @param bool               $wp_error If true returns a WP_Error instead of false.
 * @return null|bool|WP_Error True if event successfully scheduled. False or WP_Error for failure.
 */
function pre_schedule_event( $pre, $event, $wp_error = false ) {
	// Allow other filters to do their thing.
	if ( null !== $pre ) {
		return $pre;
	}

	if ( $event->timestamp < time() ) {
		$event->timestamp = time();
	}

	// First check if the job exists already.
	$query = array(
		'hook'      => $event->hook,
		'timestamp' => $event->timestamp,
		'args'      => $event->args,
	);

	if ( false === $event->schedule ) {
		// Search ten minute range to test for duplicate events.
		if ( $event->timestamp < time() + 10 * MINUTE_IN_SECONDS ) {
			$min_timestamp = 0;
		} else {
			$min_timestamp = $event->timestamp - 10 * MINUTE_IN_SECONDS;
		}

		if ( $event->timestamp < time() ) {
			$max_timestamp = time() + 10 * MINUTE_IN_SECONDS;
		} else {
			$max_timestamp = $event->timestamp + 10 * MINUTE_IN_SECONDS;
		}

		$query['timestamp'] = array(
			$min_timestamp,
			$max_timestamp,
		);
	}

	$jobs = Job::get_jobs_by_query( $query );
	if ( is_wp_error( $jobs ) ) {
		if ( $wp_error ) {
			return $jobs;
		}

		return false;
	}

	// The job does not exist.
	if ( empty( $jobs ) ) {
		/** This filter is documented in wordpress/wp-includes/cron.php */
		$event = apply_filters( 'schedule_event', $event );

		// A plugin disallowed this event.
		if ( ! $event ) {
			if ( $wp_error ) {
				return new WP_Error(
					'schedule_event_false',
					__( 'A plugin disallowed this event.', 'rapid-cron' )
				);
			}
			return false;
		}

		return schedule_event( $event, $wp_error );
	}

	// The job exists.
	$existing = $jobs[0];

	$schedule_match = $existing->schedule === $event->schedule;

	if ( false === $event->schedule ) {
		/*
		 * Duplicate single event. Matching core, a single event duplicates any
		 * event, single or recurring, with the same hook and arguments within
		 * the ten minute window. Recurring events are left unchanged.
		 */
		if ( $wp_error ) {
			return new WP_Error(
				'duplicate_event',
				__( 'A duplicate event already exists.', 'rapid-cron' )
			);
		}
		return false;
	} elseif ( $schedule_match && $existing->interval === $event->interval ) {
		/*
		 * Unchanged recurring event. Core has no duplicate check for recurring
		 * events, but saving the unchanged cron array fails, so match its error.
		 */
		if ( $wp_error ) {
			return new WP_Error(
				'could_not_set',
				__( 'The cron event list could not be saved.', 'rapid-cron' )
			);
		}
		return false;
	} else {
		/*
		 * Recurring event has changed. Update it.
		 *
		 * Only recurring events reach this point, so a single event becomes
		 * recurring but a recurring event never becomes single, matching core.
		 */
		$existing->schedule = $event->schedule;
		$existing->interval = $event->interval;
		$existing->save();
		return true;
	}
}

/**
 * Reschedules a recurring event.
 *
 * @param null|bool|WP_Error $pre Value to return instead. Default null to continue adding the event.
 * @param \stdClass          $event {
 *             An object containing an event's data.
 *
 *     @type string       $hook      Action hook to execute when the event is run.
 *     @type int          $timestamp Unix timestamp (UTC) for when to next run the event.
 *     @type string|false $schedule  How often the event should subsequently recur.
 *     @type array        $args      Array containing each separate argument to pass to the hook's callback function.
 *     @type int          $interval  The interval time in seconds for the schedule. Only present for recurring events.
 * }
 * @param bool               $wp_error Optional. Whether to return a WP_Error on failure. Default false.
 * @return bool|WP_Error True if event successfully rescheduled. False or WP_Error for failure.
 */
function pre_reschedule_event( $pre, $event, $wp_error = false ) {
	// Allow other filters to do their thing.
	if ( null !== $pre ) {
		return $pre;
	}

	/*
	 * Match core, which only reschedules events with a registered schedule.
	 * An event whose schedule has been removed is dropped by core, so its
	 * job is marked failed when it finishes.
	 */
	$schedules = wp_get_schedules();

	if ( ! isset( $schedules[ $event->schedule ] ) ) {
		if ( $wp_error ) {
			return new WP_Error(
				'invalid_schedule',
				__( 'Event schedule does not exist.', 'rapid-cron' )
			);
		}

		return false;
	}

	// Match core: use the registered schedule's interval.
	$interval = (int) $schedules[ $event->schedule ]['interval'];

	$now = time();
	if ( $event->timestamp >= $now ) {
		$timestamp = $now + $interval;
	} else {
		$timestamp = $now + ( $interval - ( ( $now - $event->timestamp ) % $interval ) );
	}

	// First check if the job exists already.
	$jobs = Job::get_jobs_by_query(
		array(
			'hook'      => $event->hook,
			'timestamp' => $event->timestamp,
			'args'      => $event->args,
		)
	);

	if ( is_wp_error( $jobs ) ) {
		return $wp_error ? $jobs : false;
	}

	if ( empty( $jobs ) ) {
		/*
		 * The job does not exist. Match core, which doesn't check the event
		 * exists, by scheduling a new event.
		 */
		return wp_schedule_event( $timestamp, $event->schedule, $event->hook, $event->args, $wp_error );
	}

	$job = $jobs[0];

	$job->next_run = $timestamp;
	$job->interval = $interval;
	$job->schedule = $event->schedule;
	$job->save( 'waiting' );

	// Rescheduled.
	return true;
}

/**
 * Unschedule a previously scheduled event.
 *
 * The $timestamp and $hook parameters are required so that the event can be
 * identified.
 *
 * @param null|bool|WP_Error $pre Value to return instead. Default null to continue unscheduling the event.
 * @param int                $timestamp Timestamp for when to run the event.
 * @param string             $hook      Action hook, the execution of which will be unscheduled.
 * @param array              $args      Arguments to pass to the hook's callback function.
 * @param bool               $wp_error Optional. Whether to return a WP_Error on failure. Default false.
 * @return null|bool|WP_Error True if event successfully unscheduled. False or WP_Error for failure.
 */
function pre_unschedule_event( $pre, $timestamp, $hook, $args, $wp_error = false ) {
	// Allow other filters to do their thing.
	if ( null !== $pre ) {
		return $pre;
	}

	// First check if the job exists already.
	$jobs = Job::get_jobs_by_query(
		array(
			'hook'      => $hook,
			'timestamp' => $timestamp,
			'args'      => $args,
		)
	);

	if ( is_wp_error( $jobs ) || empty( $jobs ) ) {
		// The job does not exist.
		if ( $wp_error ) {
			if ( ! is_wp_error( $jobs ) ) {
				$jobs = new WP_Error(
					'invalid_event',
					__( 'Event does not exist.', 'rapid-cron' )
				);
			}
			return $jobs;
		}
		return false;
	}

	$job = $jobs[0];

	/*
	 * Delete it, including running jobs, so a job that unschedules itself
	 * isn't rescheduled when it finishes. This matches core, which
	 * reschedules recurring events before running them so unscheduling the
	 * next event stops them.
	 */
	if ( true !== $job->delete( array( 'delete_running' => true ) ) ) {
		if ( $wp_error ) {
			return new WP_Error(
				'could_not_set',
				__( 'The cron event list could not be saved.', 'rapid-cron' )
			);
		}
		return false;
	}

	return true;
}

/**
 * Unschedules all events attached to the hook with the specified arguments.
 *
 * Warning: This function may return Boolean FALSE, but may also return a non-Boolean
 * value which evaluates to FALSE. For information about casting to booleans see the
 * {@link https://php.net/manual/en/language.types.boolean.php PHP documentation}. Use
 * the `===` operator for testing the return value of this function.
 *
 * @param null|array|WP_Error $pre Value to return instead. Default null to continue unscheduling the event.
 * @param string              $hook Action hook, the execution of which will be unscheduled.
 * @param array|null          $args Arguments to pass to the hook's callback function, null to clear all
 *                                  events regardless of arugments.
 * @param bool                $wp_error Optional. Whether to return a WP_Error on failure. Default false.
 * @return bool|int|WP_Error On success an integer indicating number of events unscheduled (0 indicates no
 *                   events were registered with the hook and arguments combination), false or WP_Error if
 *                   unscheduling one or more events fail.
 */
function pre_clear_scheduled_hook( $pre, $hook, $args, $wp_error = false ) {
	// Allow other filters to do their thing.
	if ( null !== $pre ) {
		return $pre;
	}

	global $wpdb;

	// Validate as Job::get_jobs_by_query() does.
	$error = null;
	if ( ! is_string( $hook ) ) {
		$error = new WP_Error( 'rapid_cron.job.invalid_hook_name' );
	} elseif ( ! is_array( $args ) && ! is_null( $args ) ) {
		$error = new WP_Error( 'rapid_cron.job.invalid_event_arguments' );
	}

	if ( $error ) {
		return $wp_error ? $error : false;
	}

	/*
	 * Match all waiting and running events for the hook on this site, using
	 * the hook index. Null arguments match events regardless of arguments.
	 */
	$where  = ' WHERE site = %d AND hook = %s AND status IN(%s, %s)';
	$params = array( Job::get_job_table(), get_current_blog_id(), $hook, 'waiting', 'running' );

	if ( is_array( $args ) ) {
		$where .= ' AND args = %s';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- args are always serialized.
		$params[] = serialize( $args );
	}

	// Get the IDs first so the job caches can be cleared.
	$sql = 'SELECT id FROM %i' . $where;
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- it is prepared, and must not be cached.
	$ids = $wpdb->get_col( $wpdb->prepare( $sql, $params ) );

	if ( empty( $ids ) ) {
		return 0;
	}

	// Delete them all in one query, without a limit, to clear every event as core does.
	$sql = 'DELETE FROM %i' . $where;
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching -- it is prepared.
	$results = $wpdb->query( $wpdb->prepare( $sql, $params ) );

	// Flush the caches.
	Job::flush_query_cache();
	wp_cache_delete_multiple(
		array_map(
			function ( $id ) {
				return "job::{$id}";
			},
			$ids
		),
		'rapid-cron-jobs'
	);

	if ( false === $results ) {
		if ( $wp_error ) {
			return new WP_Error(
				'could_not_set',
				__( 'The cron event list could not be saved.', 'rapid-cron' )
			);
		}
		return false;
	}

	return $results;
}

/**
 * Unschedules all events attached to the hook.
 *
 * Can be useful for plugins when deactivating to clean up the cron queue.
 *
 * Warning: This function may return Boolean FALSE, but may also return a non-Boolean
 * value which evaluates to FALSE. For information about casting to booleans see the
 * {@link https://php.net/manual/en/language.types.boolean.php PHP documentation}. Use
 * the `===` operator for testing the return value of this function.
 *
 * @param null|array|WP_Error $pre Value to return instead. Default null to continue unscheduling the hook.
 * @param string              $hook Action hook, the execution of which will be unscheduled.
 * @param bool                $wp_error Optional. Whether to return a WP_Error on failure. Default false.
 * @return bool|int|WP_Error On success an integer indicating number of events unscheduled (0 indicates no
 *                  events were registered on the hook), false or WP_Error if unscheduling fails.
 */
function pre_unschedule_hook( $pre, $hook, $wp_error = false ) {
	return pre_clear_scheduled_hook( $pre, $hook, null, $wp_error );
}

/**
 * Retrieve a scheduled event.
 *
 * Retrieve the full event object for a given event, if no timestamp is specified the next
 * scheduled event is returned.
 *
 * @param null|bool $pre       Value to return instead. Default null to continue retrieving the event.
 * @param string    $hook      Action hook of the event.
 * @param array     $args      Array containing each separate argument to pass to the hook's callback function.
 *                             Although not passed to a callback, these arguments are used to uniquely identify the
 *                             event.
 * @param int|null  $timestamp Unix timestamp (UTC) of the event. Null to retrieve next scheduled event.
 * @return bool|object The event object. False if the event does not exist.
 */
function pre_get_scheduled_event( $pre, $hook, $args, $timestamp ) {
	// Allow other filters to do their thing.
	if ( null !== $pre ) {
		return $pre;
	}

	$jobs = Job::get_jobs_by_query(
		array(
			'hook'      => $hook,
			'timestamp' => $timestamp,
			'args'      => $args,
		)
	);

	if ( is_wp_error( $jobs ) || empty( $jobs ) ) {
		return false;
	}

	$job = $jobs[0];

	$value = (object) array(
		'hook'      => $job->hook,
		'timestamp' => $job->next_run,
		'schedule'  => $job->schedule,
		'args'      => $job->args,
	);

	if ( isset( $job->interval ) ) {
		$value->interval = (int) $job->interval;
	}

	return $value;
}

/**
 * Retrieve cron jobs ready to be run.
 *
 * Returns the results of _get_cron_array() limited to events ready to be run,
 * ie, with a timestamp in the past.
 *
 * @param null|array $pre Array of ready cron tasks to return instead. Default null
 *                        to continue using results from _get_cron_array().
 * @return array Cron jobs ready to be run.
 */
function pre_get_ready_cron_jobs( $pre ) {
	// Allow other filters to do their thing.
	if ( null !== $pre ) {
		return $pre;
	}

	/*
	 * Only waiting jobs are ready. Running jobs are excluded so WP-Cron doesn't
	 * run a job the runner is already running, matching core, which removes
	 * events before running them.
	 */
	$results = Job::get_jobs_by_query(
		array(
			'timestamp' => 'past',
			'args'      => null,
			'statuses'  => array( 'waiting' ),
			'limit'     => 100,
		)
	);
	$crons   = array();

	if ( is_wp_error( $results ) ) {
		return $crons;
	}

	foreach ( $results as $result ) {
		$timestamp = $result->next_run;
		$hook      = $result->hook;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- used for hash.
		$key   = md5( serialize( $result->args ) );
		$value = array(
			'schedule' => $result->schedule,
			'args'     => $result->args,
			'_job'     => $result,
		);

		if ( isset( $result->interval ) ) {
			$value['interval'] = (int) $result->interval;
		}

		// Build the array up.
		if ( ! isset( $crons[ $timestamp ] ) ) {
			$crons[ $timestamp ] = array();
		}
		if ( ! isset( $crons[ $timestamp ][ $hook ] ) ) {
			$crons[ $timestamp ][ $hook ] = array();
		}
		$crons[ $timestamp ][ $hook ][ $key ] = $value;
	}

	ksort( $crons, SORT_NUMERIC );

	return $crons;
}

/**
 * Schedule an event with Rapid Cron
 *
 * Note on return value: Although `false` can be returned to shortcircuit the
 * filter, this causes the calling function to return false. Plugins checking
 * this return value will hence think that the function has failed. Instead, we
 * hijack the save event in {@see update_cron} to simply skip saving to the DB.
 *
 * @param \stdClass $event {
 *     @var string      $hook Hook to fire
 *     @var int         $timestamp
 *     @var array       $args
 *     @var string|bool $schedule How often the event should occur (key from {@see wp_get_schedules})
 *     @var int|null    $interval Time in seconds between events (derived from `$schedule` value)
 *    }
 * @param bool      $wp_error Optional. Whether to return a WP_Error on failure. Default false.
 * @return bool|\stdClass|WP_Error Event object passed in (as we aren't hijacking it). False or WP_Error if job not saved.
 */
function schedule_event( $event, $wp_error = false ) {
	// Make sure timestamp is a positive integer.
	if ( ! is_numeric( $event->timestamp ) || $event->timestamp <= 0 ) {
		if ( $wp_error ) {
			return new WP_Error(
				'invalid_timestamp',
				__( 'Event timestamp must be a valid Unix timestamp.', 'rapid-cron' )
			);
		}

		return false;
	}

	if ( ! empty( $event->schedule ) ) {
		return schedule_recurring_event( $event, $wp_error );
	}

	if ( $event->timestamp < time() ) {
		$event->timestamp = time();
	}

	$job           = new Job();
	$job->hook     = $event->hook;
	$job->site     = get_current_blog_id();
	$job->next_run = $event->timestamp;
	$job->start    = $job->next_run;
	$job->args     = $event->args;

	$result = $job->save();
	if ( ! $result && $wp_error ) {
		return new WP_Error(
			'could_not_set',
			__( 'The cron event list could not be saved.', 'rapid-cron' )
		);
	}
	return $result;
}

/**
 * Schedule a recurring event with Rapid Cron
 *
 * Note on return value: Although `false` can be returned to shortcircuit the
 * filter, this causes the calling function to return false. Plugins checking
 * this return value will hence think that the function has failed. Instead, we
 * hijack the save event in {@see update_cron} to simply skip saving to the DB.
 *
 * @param \stdClass $event {
 *     @var string      $hook Hook to fire
 *     @var int         $timestamp
 *     @var array       $args
 *     @var string|bool $schedule How often the event should occur (key from {@see wp_get_schedules})
 *     @var int|null    $interval Time in seconds between events (derived from `$schedule` value)
 *    }
 * @param bool      $wp_error Optional. Whether to return a WP_Error on failure. Default false.
 * @return bool|\stdClass|WP_Error Event object passed in (as we aren't hijacking it). False or WP_Error if job not saved.
 */
function schedule_recurring_event( $event, $wp_error = false ) {
	// Make sure timestamp is a positive integer.
	if ( ! is_numeric( $event->timestamp ) || $event->timestamp <= 0 ) {
		if ( $wp_error ) {
			return new WP_Error(
				'invalid_timestamp',
				__( 'Event timestamp must be a valid Unix timestamp.', 'rapid-cron' )
			);
		}

		return false;
	}

	$schedules = wp_get_schedules();

	if ( ! isset( $schedules[ $event->schedule ] ) ) {
		if ( $wp_error ) {
			return new WP_Error(
				'invalid_schedule',
				__( 'Event schedule does not exist.', 'rapid-cron' )
			);
		}

		return false;
	}

	$job           = new Job();
	$job->hook     = $event->hook;
	$job->site     = get_current_blog_id();
	$job->next_run = $event->timestamp;
	$job->start    = $job->next_run;
	$job->interval = $event->interval;
	$job->args     = $event->args;
	$job->schedule = $event->schedule;

	$result = $job->save();
	if ( ! $result && $wp_error ) {
		return new WP_Error(
			'could_not_set',
			__( 'The cron event list could not be saved.', 'rapid-cron' )
		);
	}
	return $result;
}

/**
 * Hijack option update call for cron
 *
 * We force this to not save to the database by always returning the old value.
 *
 * @param array $value Cron array to save
 * @param array $old_value Existing value (actually hijacked via {@see get_cron})
 * @return array Existing value, to shortcircuit saving
 */
function update_cron_array( $value, $old_value ) {
	// Ignore the version.
	$stored = $old_value;
	unset( $stored['version'] );
	unset( $value['version'] );

	// Massage so we can compare.
	$massager = function ( $crons ) {
		$new = array();

		foreach ( $crons as $timestamp => $hooks ) {
			foreach ( $hooks as $hook => $groups ) {
				foreach ( $groups as $key => $item ) {
					// Workaround for https://core.trac.wordpress.org/ticket/33423.
					if ( 'wp_batch_split_terms' === $timestamp ) {
						$timestamp = $hook;
						$hook      = 'wp_batch_split_terms';
					}

					/*
					 * Include the schedule and interval so a changed event
					 * is treated as the old job being removed and a new
					 * event being added.
					 */
					$real_key = $timestamp . $hook . $key;

					if ( ! empty( $item['schedule'] ) ) {
						$real_key .= $item['schedule'];
					}

					if ( isset( $item['interval'] ) ) {
						$real_key .= (string) $item['interval'];
					}

					$real_key         = sha1( $real_key );
					$new[ $real_key ] = array(
						'timestamp' => $timestamp,
						'hook'      => $hook,
						'key'       => $key,
						'value'     => $item,
					);
				}
			}
		}

		return $new;
	};

	$original = $massager( $stored );
	$new      = $massager( $value );

	// Add new and changed events.
	foreach ( array_diff_key( $new, $original ) as $item ) {
		$event = (object) array(
			'hook'      => $item['hook'],
			'timestamp' => $item['timestamp'],
			'args'      => $item['value']['args'],
		);
		if ( ! empty( $item['value']['schedule'] ) ) {
			$event->schedule = $item['value']['schedule'];
			$event->interval = $item['value']['interval'];
		}

		schedule_event( $event );
	}

	/*
	 * Delete removed and changed events, including running jobs, matching
	 * core, where the new cron array replaces the stored one.
	 */
	foreach ( array_diff_key( $original, $new ) as $item ) {
		$item['value']['_job']->delete( array( 'delete_running' => true ) );
	}

	// Cancel the DB update.
	return $old_value;
}

/**
 * Get cron array.
 *
 * This is constructed based on our database values, rather than being actually
 * stored like this.
 *
 * @param array|boolean $value Value to override with. False by default, truthy if another plugin has already overridden.
 * @return array Overridden cron array.
 */
function get_cron_array( $value ) {
	if ( false !== $value ) {
		// Something else is trying to filter the value, let it.
		return $value;
	}

	// Massage into the correct format.
	$crons   = array();
	$results = get_jobs();
	foreach ( $results as $result ) {
		$timestamp = $result->next_run;
		$hook      = $result->hook;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- used for hash.
		$key   = md5( serialize( $result->args ) );
		$value = array(
			'schedule' => $result->schedule,
			'args'     => $result->args,
			'_job'     => $result,
		);

		if ( isset( $result->interval ) ) {
			$value['interval'] = (int) $result->interval;
		}

		// Build the array up.
		if ( ! isset( $crons[ $timestamp ] ) ) {
			$crons[ $timestamp ] = array();
		}
		if ( ! isset( $crons[ $timestamp ][ $hook ] ) ) {
			$crons[ $timestamp ][ $hook ] = array();
		}
		$crons[ $timestamp ][ $hook ][ $key ] = $value;
	}

	ksort( $crons, SORT_NUMERIC );

	// Set the version too.
	$crons['version'] = 2;

	return $crons;
}
