<?php

declare(strict_types=1);

namespace IndianOpinion\GenQueue;

use IndianOpinion\GenQueue\Storage\Store;

/**
 * Personal data: a job keeps the id of the user who created it, and the
 * caller's payload and the handler's result may hold personal data too.
 *
 * - The exporter lists the user's jobs with id, type, status, dates,
 *   payload and result.
 * - The eraser empties the payload and result of the user's finished jobs
 *   and sets their creator to 0. Queued and running jobs are kept as they
 *   are (their handler still needs the payload) and reported as retained,
 *   with a message; they keep the creator id, so erasing again after they
 *   finish removes them too.
 * - Deleting a user moves that user's jobs to the user chosen to receive
 *   the content, or to 0, so no job points at a missing user.
 */
final class Privacy
{
    private const PAGE = 100;

    /** Pages of jobs one eraser call works through before asking to be called again. */
    private const ERASE_PAGES = 10;

    public function __construct(private readonly Store $store)
    {
    }

    /**
     * @param array<string, mixed> $exporters
     * @return array<string, mixed>
     */
    public function registerExporter(array $exporters): array
    {
        $exporters['gen-queue'] = ['exporter_friendly_name' => 'Generation queue jobs', 'callback' => [$this, 'export']];
        return $exporters;
    }

    /**
     * @param array<string, mixed> $erasers
     * @return array<string, mixed>
     */
    public function registerEraser(array $erasers): array
    {
        $erasers['gen-queue'] = ['eraser_friendly_name' => 'Generation queue jobs', 'callback' => [$this, 'erase']];
        return $erasers;
    }

    /**
     * @return array{data: list<array<string, mixed>>, done: bool}
     */
    public function export(string $email, int $page = 1): array
    {
        $user = get_user_by('email', $email);
        if ($user === false) {
            return ['data' => [], 'done' => true];
        }
        $rows = $this->store->jobsByCreator((int) $user->ID, self::PAGE, max(0, $page - 1) * self::PAGE);
        $data = [];
        foreach ($rows as $row) {
            $data[] = [
                'group_id' => 'gen-queue',
                'group_label' => 'Generation queue jobs',
                'item_id' => 'gen-queue-job-' . (int) $row['id'],
                'data' => [
                    ['name' => 'Job id', 'value' => (string) $row['id']],
                    ['name' => 'Type', 'value' => (string) $row['type']],
                    ['name' => 'Status', 'value' => (string) $row['status']],
                    ['name' => 'Created (UTC)', 'value' => Days::utc((int) $row['created_at'])],
                    ['name' => 'Finished (UTC)', 'value' => $row['finished_at'] === null ? '' : Days::utc((int) $row['finished_at'])],
                    ['name' => 'Payload', 'value' => (string) ($row['payload'] ?? '')],
                    ['name' => 'Result', 'value' => (string) ($row['result'] ?? '')],
                ],
            ];
        }
        return ['data' => $data, 'done' => count($rows) < self::PAGE];
    }

    /**
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    public function erase(string $email, int $page = 1): array
    {
        $user = get_user_by('email', $email);
        if ($user === false) {
            return ['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true];
        }
        $userId = (int) $user->ID;
        $removed = 0;
        $retained = 0;
        $done = false;
        for ($i = 0; $i < self::ERASE_PAGES; $i++) {
            // Scrubbed rows leave the result set, so the offset counts only
            // the rows kept on purpose.
            $rows = $this->store->jobsByCreator($userId, self::PAGE, $retained);
            foreach ($rows as $row) {
                if (!in_array($row['status'], Store::TERMINAL, true)) {
                    $retained++;
                    continue;
                }
                $removed += $this->store->updateJob((int) $row['id'], [
                    'payload' => '[]',
                    'result' => null,
                    'created_by' => 0,
                    'updated_at' => $this->store->now(),
                ], ['status' => $row['status']]);
            }
            if (count($rows) < self::PAGE) {
                $done = true;
                break;
            }
        }
        $messages = [];
        if ($done && $retained > 0) {
            $messages[] = sprintf(
                '%d queued or running generation job(s) keep their payload because they have not finished. Cancel them, or run this erasure again once they finish.',
                $retained
            );
        }
        return ['items_removed' => $removed > 0, 'items_retained' => $retained > 0, 'messages' => $messages, 'done' => $done];
    }

    /**
     * The `deleted_user` action: jobs follow the content to the reassigned
     * user, or lose their creator. Payloads are left alone (deleting an
     * account is not an erasure request).
     */
    public function onDeletedUser(mixed $userId, mixed $reassign = null): void
    {
        if (!is_numeric($userId) || (int) $userId < 1) {
            return;
        }
        $to = is_numeric($reassign) && (int) $reassign > 0 ? (int) $reassign : 0;
        do {
            $rows = $this->store->jobsByCreator((int) $userId, self::PAGE, 0);
            foreach ($rows as $row) {
                $this->store->updateJob((int) $row['id'], ['created_by' => $to], ['created_by' => (int) $userId]);
            }
        } while (count($rows) === self::PAGE);
    }
}
