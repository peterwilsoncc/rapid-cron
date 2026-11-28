=== Rapid Cron ===
Contributors: peterwilsoncc
Tags:
Tested up to: 7.2
Stable tag: 1.1.0
License: MIT
License URI: https://github.com/peterwilsoncc/rapid-cron/blob/main/LICENSE

Short Description

== Description ==


== Frequently Asked Questions ==

== Changelog ==

= 1.1.0 =

* New: `wp rapid-cron recover <id>` finishes a job left running by a worker that has exited. The runner uses it, passing the worker's exit code with `--exit-code`.
* New: `wp rapid-cron delete <id>` deletes a job that isn't running.
* Fix: Jobs no longer get stuck as running when their worker is killed, runs out of memory or exits early.
* Fix: Single jobs that end with `WP_CLI::error()`, `wp_die()` or `exit()` are marked failed or completed according to the exit code.
* Fix: Running jobs can unschedule themselves.
* Fix: Jobs are deleted when their site is deleted, and the runner deletes jobs for sites that no longer exist instead of running them.
* Fix: Clearing a hook deletes all of its jobs, not just the first 100.
* Fix: Changes made through `_set_cron_array()` are applied to the stored jobs.
* Fix: `wp_get_ready_cron_jobs()` excludes running jobs and includes jobs with arguments.
* Fix: Job and log times are compared in UTC, whatever MySQL's time zone.
* Fix: The runner's `max_workers` option works when given as a string.
* Fix: `wp rapid-cron jobs --page=0` shows the first page.
* Fix: Errors for jobs whose interval doesn't match a registered schedule.
* Compatibility: Single events no longer replace matching recurring events, and recurring events can't be changed to single events, matching core.
* Compatibility: Events whose schedule has been removed stop after their next run, matching core.
* Compatibility: Rescheduling an event that doesn't exist schedules it, and scheduling an identical recurring event fails with `could_not_set`, matching core.
* Compatibility: Event intervals are integers, matching core.
