<?php

declare(strict_types=1);

namespace IndianOpinion\GenQueue\Cli;

use IndianOpinion\GenQueue\GenQueueException;
use IndianOpinion\GenQueue\Job;
use IndianOpinion\GenQueue\Money;
use IndianOpinion\GenQueue\Plugin;
use IndianOpinion\GenQueue\RunSummary;

/**
 * Run, inspect and steer the generation queue.
 *
 * Exit codes: 0 on success (including a run that stopped because the queue
 * was empty or every job was waiting), 1 on error, 3 when a run stopped
 * because the queue is switched off, 4 when it stopped at the cap.
 */
final class Command
{
    public const EXIT_DISABLED = 3;
    public const EXIT_CAPPED = 4;

    private Io $io;

    public function __construct(private readonly Plugin $plugin, ?Io $io = null)
    {
        $this->io = $io ?? new WpCliIo();
    }

    public static function exitCode(string $reason): int
    {
        return match ($reason) {
            'disabled' => self::EXIT_DISABLED,
            'capped' => self::EXIT_CAPPED,
            default => 0,
        };
    }

    /**
     * Drain the queue and print the summary.
     *
     * ## OPTIONS
     *
     * [--time=<seconds>]
     * : Time budget for this run. Default 300.
     *
     * [--max=<n>]
     * : Stop after this many jobs.
     *
     * [--type=<type>]
     * : Only run jobs of this type.
     *
     * [--until-empty]
     * : Keep going while the run stops for busy or time; return on empty, waiting, capped, disabled or max.
     *
     * [--format=<format>]
     * : table or json. Default table.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function run(array $args, array $assoc): void
    {
        $opts = ['time' => (int) ($assoc['time'] ?? 300)];
        if (isset($assoc['max'])) {
            $opts['max'] = (int) $assoc['max'];
        }
        if (isset($assoc['type'])) {
            $opts['type'] = (string) $assoc['type'];
        }
        $untilEmpty = !empty($assoc['until-empty']);
        $format = (string) ($assoc['format'] ?? 'table');
        try {
            $summaries = $this->drain($opts, $untilEmpty);
        } catch (GenQueueException | \InvalidArgumentException $e) {
            $this->io->error($e->getMessage());
        }
        $last = $summaries[count($summaries) - 1];
        $rows = array_map(static fn (RunSummary $s): array => $s->toArray(), $summaries);
        $this->io->items($format, $rows, array_keys($rows[0]));
        $code = self::exitCode($last->stopReason);
        if ($code !== 0) {
            $this->io->halt($code);
        }
    }

    /**
     * The run loop behind `run`. With $untilEmpty it repeats while the stop
     * reason is busy or time, so busy is never mistaken for empty.
     *
     * @param array{time?: int, max?: int, type?: string} $opts
     * @return non-empty-list<RunSummary>
     */
    public function drain(array $opts, bool $untilEmpty): array
    {
        $summaries = [];
        $done = 0;
        $busyWait = 1;
        while (true) {
            $runOpts = $opts;
            if (isset($opts['max'])) {
                $runOpts['max'] = max(1, $opts['max'] - $done);
            }
            $summary = $this->plugin->run($runOpts);
            $summaries[] = $summary;
            $done += $summary->claimed;
            if (!$untilEmpty) {
                return $summaries;
            }
            if ($summary->stopReason === 'busy') {
                $this->io->sleep($busyWait);
                $busyWait = min(30, $busyWait * 2);
                continue;
            }
            if ($summary->stopReason === 'time') {
                $busyWait = 1;
                continue;
            }
            return $summaries;
        }
    }

    /**
     * Show the switch, cap, spend, counts, cooling keys and holds.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : table or json. Default table.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function status(array $args, array $assoc): void
    {
        $snapshot = $this->plugin->status->snapshot();
        if (($assoc['format'] ?? 'table') === 'json') {
            $this->io->line((string) json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return;
        }
        if ($snapshot['cap'] === null) {
            $this->io->warning('No daily cap is set, so nothing runs. Set one with: wp gen-queue cap <amount>');
        }
        $rows = [];
        foreach (['state', 'enabled', 'enabled_source', 'cap', 'cap_source', 'spent_today', 'spend_source', 'reserved', 'cap_remaining', 'currency', 'day'] as $key) {
            $value = $snapshot[$key];
            $rows[] = ['key' => $key, 'value' => is_bool($value) ? ($value ? 'yes' : 'no') : (string) ($value ?? '')];
        }
        foreach ($snapshot['counts'] as $status => $n) {
            $rows[] = ['key' => 'jobs ' . $status, 'value' => (string) $n];
        }
        foreach ($snapshot['cooling'] as $c) {
            $rows[] = ['key' => 'cooling ' . $c['resource_key'], 'value' => 'until ' . $c['until'] . ' UTC'];
        }
        foreach ($snapshot['holds'] as $h) {
            $rows[] = ['key' => 'hold ' . $h['group'], 'value' => 'until ' . $h['until'] . ' UTC: ' . $h['message']];
        }
        foreach ($snapshot['paused_types'] as $type) {
            $rows[] = ['key' => 'paused', 'value' => $type];
        }
        foreach ($snapshot['no_handler'] as $type => $n) {
            $rows[] = ['key' => 'no handler', 'value' => $type . ' (' . $n . ' queued)'];
        }
        $this->io->items('table', $rows, ['key', 'value']);
    }

    /**
     * List jobs.
     *
     * ## OPTIONS
     *
     * [--status=<status>]
     * : Only jobs with this status (queued, running, succeeded, failed, cancelled, expired).
     *
     * [--type=<type>]
     * : Only jobs of this type.
     *
     * [--limit=<n>]
     * : How many jobs, 1 to 1000. Default 50.
     *
     * [--format=<format>]
     * : table, json, csv or yaml. Default table.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function list(array $args, array $assoc): void
    {
        $filter = [];
        foreach (['status', 'type'] as $key) {
            if (isset($assoc[$key])) {
                $filter[$key] = (string) $assoc[$key];
            }
        }
        $limit = max(1, min(1000, (int) ($assoc['limit'] ?? 50)));
        $rows = [];
        foreach ($this->plugin->store->listJobs($filter, $limit) as $row) {
            $job = Job::fromRow($row)->toArray();
            $rows[] = array_intersect_key($job, array_flip(['id', 'type', 'status', 'priority', 'attempts', 'max_attempts', 'cost_total', 'last_error_class', 'run_after']));
        }
        $this->io->items((string) ($assoc['format'] ?? 'table'), $rows, ['id', 'type', 'status', 'priority', 'attempts', 'max_attempts', 'cost_total', 'last_error_class', 'run_after']);
    }

    /**
     * Show one job with its attempts.
     *
     * ## OPTIONS
     *
     * <id>
     * : The job id.
     *
     * [--payload]
     * : Print the payload and result too.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function show(array $args, array $assoc): void
    {
        $job = $this->plugin->queue->get((int) ($args[0] ?? 0));
        if ($job === null) {
            $this->io->error('No such job.');
        }
        $this->io->line((string) json_encode($job->toArray(!empty($assoc['payload'])), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $rows = [];
        foreach ($this->plugin->store->attemptsForJob($job->id) as $a) {
            $rows[] = [
                'attempt' => $a['attempt_no'],
                'outcome' => $a['outcome'],
                'resource_key' => $a['resource_key'],
                'cost' => Money::format((int) $a['cost_nanos']),
                'day' => $a['cost_day'],
                'duration_ms' => $a['duration_ms'],
                'error' => (string) ($a['error'] ?? ''),
            ];
        }
        $this->io->items('table', $rows, ['attempt', 'outcome', 'resource_key', 'cost', 'day', 'duration_ms', 'error']);
    }

    /**
     * Enqueue a job, for testing and backfills.
     *
     * ## OPTIONS
     *
     * <type>
     * : A registered job type.
     *
     * --payload=<json>
     * : The payload, a JSON object or array.
     *
     * [--key=<idempotency-key>]
     * : An idempotency key; a second enqueue with the same type and key returns the first job.
     *
     * [--priority=<n>]
     * : Higher runs first.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function enqueue(array $args, array $assoc): void
    {
        $payload = json_decode((string) ($assoc['payload'] ?? ''), true);
        if (!is_array($payload)) {
            $this->io->error('--payload must be a JSON object or array.');
        }
        $jobArgs = [];
        if (isset($assoc['key'])) {
            $jobArgs['idempotency_key'] = (string) $assoc['key'];
        }
        if (isset($assoc['priority'])) {
            $jobArgs['priority'] = (int) $assoc['priority'];
        }
        try {
            $id = $this->plugin->queue->enqueue((string) ($args[0] ?? ''), $payload, $jobArgs);
        } catch (GenQueueException | \InvalidArgumentException $e) {
            $this->io->error($e->getMessage());
        }
        $this->io->success(sprintf('Job %d queued.', $id));
    }

    /**
     * Cancel jobs by id or by type.
     *
     * ## OPTIONS
     *
     * [<id>...]
     * : One or more job ids.
     *
     * [--type=<type>]
     * : Cancel every queued or running job of this type.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function cancel(array $args, array $assoc): void
    {
        if (isset($assoc['type'])) {
            $n = $this->plugin->queue->cancelWhere(['type' => (string) $assoc['type']]);
            $this->io->success(sprintf('%d job(s) cancelled or asked to cancel.', $n));
            return;
        }
        if ($args === []) {
            $this->io->error('Give job ids or --type.');
        }
        $ids = $this->existingIds($args);
        $n = 0;
        foreach ($ids as $id) {
            $n += $this->plugin->queue->cancel($id) ? 1 : 0;
        }
        $this->io->success(sprintf('%d of %d job(s) cancelled or asked to cancel.', $n, count($ids)));
    }

    /**
     * Retry failed, cancelled or expired jobs.
     *
     * ## OPTIONS
     *
     * [<id>...]
     * : One or more job ids.
     *
     * [--failed]
     * : Retry every failed job.
     *
     * [--type=<type>]
     * : With --failed, only jobs of this type.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function retry(array $args, array $assoc): void
    {
        $ids = $args === [] ? [] : $this->existingIds($args);
        if (!empty($assoc['failed'])) {
            $filter = ['status' => 'failed'];
            if (isset($assoc['type'])) {
                $filter['type'] = (string) $assoc['type'];
            }
            $after = 0;
            do {
                $rows = $this->plugin->store->listJobs($filter, 500, $after);
                foreach ($rows as $row) {
                    $ids[] = (int) $row['id'];
                    $after = (int) $row['id'];
                }
            } while (count($rows) === 500);
        }
        if ($ids === []) {
            $this->io->error('Give job ids or --failed.');
        }
        $n = 0;
        foreach ($ids as $id) {
            $n += $this->plugin->queue->retry($id) ? 1 : 0;
        }
        $this->io->success(sprintf('%d of %d job(s) queued again.', $n, count($ids)));
    }

    /**
     * Switch the queue off, or pause one type.
     *
     * ## OPTIONS
     *
     * [<type>]
     * : The job type to pause. Without it the whole queue is switched off.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function pause(array $args, array $assoc): void
    {
        try {
            $this->plugin->queue->pause($args[0] ?? null);
        } catch (\InvalidArgumentException $e) {
            $this->io->error($e->getMessage());
        }
        $this->warnUnregistered($args[0] ?? null);
        $this->io->success(isset($args[0]) ? sprintf('Type %s paused.', $args[0]) : 'Queue switched off. Running jobs finish their current attempt.');
    }

    /**
     * Switch the queue on, or resume one type.
     *
     * ## OPTIONS
     *
     * [<type>]
     * : The job type to resume. Without it the whole queue is switched on.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function resume(array $args, array $assoc): void
    {
        try {
            $this->plugin->queue->resume($args[0] ?? null);
        } catch (\InvalidArgumentException $e) {
            $this->io->error($e->getMessage());
        }
        $this->warnUnregistered($args[0] ?? null);
        if (!isset($args[0]) && $this->plugin->controls->disabledByConstant()) {
            $this->io->warning('GEN_QUEUE_DISABLED is defined, so the queue stays off.');
        }
        $this->io->success(isset($args[0]) ? sprintf('Type %s resumed.', $args[0]) : 'Queue switched on.');
    }

    /**
     * Set or unset the daily cap. With no cap set, nothing runs.
     *
     * ## OPTIONS
     *
     * [<amount>]
     * : The cap for one day, in the site's currency. Without it the current cap is printed.
     *
     * [--unset]
     * : Remove the cap, so nothing runs.
     *
     * [--currency=<label>]
     * : The currency label shown next to amounts.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function cap(array $args, array $assoc): void
    {
        if (isset($assoc['currency'])) {
            $this->plugin->controls->setCurrency((string) $assoc['currency']);
        }
        if (!empty($assoc['unset'])) {
            $this->plugin->queue->setCap(null);
            $this->io->success('Cap removed. Nothing runs until a cap is set.');
            return;
        }
        if (!isset($args[0])) {
            $cap = $this->plugin->controls->capNanos();
            $this->io->line($cap === null ? 'No cap set: nothing runs.' : Money::format($cap));
            return;
        }
        try {
            $this->plugin->queue->setCap($args[0]);
        } catch (\InvalidArgumentException $e) {
            $this->io->error($e->getMessage());
        }
        if (defined('GEN_QUEUE_DAILY_CAP')) {
            $this->io->warning('GEN_QUEUE_DAILY_CAP is defined and overrides this value.');
        }
        $this->io->success(sprintf('Daily cap set to %s.', Money::format(Money::toNanos($args[0]))));
    }

    /**
     * Purge terminal jobs older than the retention period.
     *
     * ## OPTIONS
     *
     * [--older-than=<days>]
     * : A whole number of days; 0 purges every finished job. Default: the retention_days setting, which must not be 0.
     *
     * [--dry-run]
     * : Count the jobs that would be purged; delete nothing.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function purge(array $args, array $assoc): void
    {
        if (isset($assoc['older-than'])) {
            $raw = (string) $assoc['older-than'];
            if (preg_match('/^[0-9]{1,5}$/', $raw) !== 1) {
                $this->io->error('--older-than must be a whole number of days (0 purges every finished job).');
            }
            $days = (int) $raw;
        } else {
            $days = $this->plugin->controls->retentionDays();
            if ($days < 1) {
                $this->io->error('retention_days is 0, which keeps every job. Give --older-than=<days> to purge.');
            }
        }
        $dry = !empty($assoc['dry-run']);
        $n = $this->plugin->housekeeping->purge($days, $dry);
        $this->io->success(sprintf($dry ? '%d job(s) would be purged.' : '%d job(s) purged.', $n));
    }

    /**
     * Attempts, successes, failures and cost per day and type.
     *
     * ## OPTIONS
     *
     * [--days=<n>]
     * : How many days back. Default 7.
     *
     * [--format=<format>]
     * : table, json, csv or yaml. Default table.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function stats(array $args, array $assoc): void
    {
        $rows = $this->plugin->status->stats((int) ($assoc['days'] ?? 7));
        $this->io->items((string) ($assoc['format'] ?? 'table'), $rows, ['day', 'type', 'attempts', 'succeeded', 'failed', 'cost']);
    }

    /**
     * Show or change settings: max_workers, tick_seconds, retention_days,
     * cooldown_threshold, cooldown_seconds, account_hold.
     *
     * ## OPTIONS
     *
     * [--<field>=<value>]
     * : A setting and its new value. Unknown settings are refused.
     *
     * [--format=<format>]
     * : table or json. Default table.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function settings(array $args, array $assoc): void
    {
        $values = array_diff_key($assoc, ['format' => true]);
        if ($values !== []) {
            try {
                $this->plugin->controls->updateSettings($values);
            } catch (\InvalidArgumentException $e) {
                $this->io->error($e->getMessage());
            }
        }
        $rows = [];
        foreach ($this->plugin->controls->settings() as $key => $value) {
            $rows[] = ['setting' => $key, 'value' => $value];
        }
        $this->io->items((string) ($assoc['format'] ?? 'table'), $rows, ['setting', 'value']);
    }

    /**
     * The ids that name an existing job. A malformed id is an error; an id
     * with no job is a warning, and an error when no id names a job, so a
     * typo never ends in a silent success.
     *
     * @param list<string> $args
     * @return list<int>
     */
    private function existingIds(array $args): array
    {
        $ids = [];
        foreach ($args as $arg) {
            if (preg_match('/^[1-9][0-9]*$/', $arg) !== 1) {
                $this->io->error(sprintf('"%s" is not a job id.', $arg));
            }
            if ($this->plugin->queue->get((int) $arg) === null) {
                $this->io->warning(sprintf('No job %s.', $arg));
                continue;
            }
            $ids[] = (int) $arg;
        }
        if ($ids === []) {
            $this->io->error('None of the given ids is a job.');
        }
        return $ids;
    }

    /** Pausing a type before it registers is allowed (it may register later), but say so. */
    private function warnUnregistered(?string $type): void
    {
        if ($type !== null && !$this->plugin->registry->has($type)) {
            $this->io->warning(sprintf('No handler is registered for type %s. The setting is stored and applies once a plugin registers it; check the spelling.', $type));
        }
    }
}
