<?php

declare(strict_types=1);

namespace IndianOpinion\GenQueue\Tests\Unit;

use IndianOpinion\GenQueue\Cli\Command;
use IndianOpinion\GenQueue\Tests\Support\FakeIo;
use IndianOpinion\GenQueue\Tests\Support\TestCase;

/**
 * WP-CLI builds each subcommand's synopsis from the docblock: only lines in
 * an `## OPTIONS` section that are followed by a `: description` line count.
 * With no synopsis WP-CLI refuses every positional argument and accepts any
 * flag, so `show 1` failed and typos such as `--dryrun` were dropped.
 */
final class CliSynopsisTest extends TestCase
{
    /** The same extraction WP-CLI's DocParser::get_synopsis() performs. */
    private static function synopsis(string $method): string
    {
        $doc = (string) (new \ReflectionMethod(Command::class, $method))->getDocComment();
        $doc = (string) preg_replace('/^\s*\/\*\*|\*\/\s*$/', '', $doc);
        $doc = (string) preg_replace('/^[ \t]*\* ?/m', '', $doc);
        if (preg_match('/#?## OPTIONS\n(.+)/s', $doc, $m) !== 1) {
            return '';
        }
        $section = explode("\n## ", $m[1])[0];
        preg_match_all('/(.+?)[\r\n]+:/', $section, $tokens);
        return implode(' ', $tokens[1]);
    }

    public function testEverySubcommandHasTheDocumentedSynopsis(): void
    {
        $expected = [
            'run' => '[--time=<seconds>] [--max=<n>] [--type=<type>] [--until-empty] [--format=<format>]',
            'status' => '[--format=<format>]',
            'list' => '[--status=<status>] [--type=<type>] [--limit=<n>] [--format=<format>]',
            'show' => '<id> [--payload]',
            'enqueue' => '<type> --payload=<json> [--key=<idempotency-key>] [--priority=<n>]',
            'cancel' => '[<id>...] [--type=<type>]',
            'retry' => '[<id>...] [--failed] [--type=<type>]',
            'pause' => '[<type>]',
            'resume' => '[<type>]',
            'cap' => '[<amount>] [--unset] [--currency=<label>]',
            'purge' => '[--older-than=<days>] [--dry-run]',
            'stats' => '[--days=<n>] [--format=<format>]',
            'settings' => '[--<field>=<value>] [--format=<format>]',
        ];
        foreach ($expected as $method => $synopsis) {
            $this->assertSame($synopsis, self::synopsis($method), $method);
        }
    }

    public function testShowPrintsTheJob(): void
    {
        $io = new FakeIo();
        $this->type('demo.task');
        $id = gen_queue_enqueue('demo.task', ['n' => 1]);
        (new Command($this->plugin, $io))->show([(string) $id], []);
        $this->assertStringContainsString('"id": ' . $id, $io->lines[0]);
    }

    /** @return list<array{0: string}> */
    public static function badAges(): array
    {
        return [['abc'], ['-1'], ['1.5'], ['']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badAges')]
    public function testPurgeRefusesABadAgeAndPurgesNothing(string $age): void
    {
        $this->setCap('5');
        $this->type('demo.task');
        $id = gen_queue_enqueue('demo.task', []);
        $this->drain();
        $this->assertSame('succeeded', $this->row($id)['status']);
        // One second later: an age read as 0 would purge this job.
        $this->store->clock += 1;
        $command = new Command($this->plugin, new FakeIo());
        foreach ([['older-than' => $age, 'dry-run' => true], ['older-than' => $age]] as $assoc) {
            try {
                $command->purge([], $assoc);
                $this->fail('Accepted --older-than=' . $age);
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('--older-than', $e->getMessage());
            }
        }
        $this->assertArrayHasKey($id, $this->store->jobs);
    }

    public function testPurgeKeepsTodaysJobsAtThirtyDays(): void
    {
        $this->setCap('5');
        $this->type('demo.task');
        $id = gen_queue_enqueue('demo.task', []);
        $this->drain();
        $io = new FakeIo();
        (new Command($this->plugin, $io))->purge([], ['older-than' => '30']);
        $this->assertSame('0 job(s) purged.', $io->successes[0]);
        $this->assertArrayHasKey($id, $this->store->jobs);
    }

    public function testPurgeWithoutAnAgeRefusesWhenRetentionKeepsEverything(): void
    {
        $this->setCap('5');
        $this->type('demo.task');
        $id = gen_queue_enqueue('demo.task', []);
        $this->drain();
        $this->plugin->controls->updateSettings(['retention_days' => '0']);
        try {
            (new Command($this->plugin, new FakeIo()))->purge([], []);
            $this->fail('Purged with retention 0');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('retention_days is 0', $e->getMessage());
        }
        $this->assertArrayHasKey($id, $this->store->jobs);
    }

    public function testHousekeepingRefusesANegativeAge(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->plugin->housekeeping->purge(-1, true);
    }

    public function testCancelAndRetryOfAMissingJobFail(): void
    {
        $command = new Command($this->plugin, new FakeIo());
        foreach (['cancel', 'retry'] as $method) {
            try {
                $command->$method(['999999'], []);
                $this->fail($method . ' accepted a missing job');
            } catch (\RuntimeException $e) {
                $this->assertSame('None of the given ids is a job.', $e->getMessage());
            }
            try {
                $command->$method(['abc'], []);
                $this->fail($method . ' accepted a malformed id');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('is not a job id', $e->getMessage());
            }
        }
    }

    public function testCancelWarnsAboutAMissingIdAmongRealOnes(): void
    {
        $this->type('demo.task');
        $id = gen_queue_enqueue('demo.task', []);
        $io = new FakeIo();
        (new Command($this->plugin, $io))->cancel([(string) $id, '999999'], []);
        $this->assertSame(['No job 999999.'], $io->warnings);
        $this->assertSame('1 of 1 job(s) cancelled or asked to cancel.', $io->successes[0]);
    }

    public function testPausingAnUnregisteredTypeWarns(): void
    {
        $io = new FakeIo();
        (new Command($this->plugin, $io))->pause(['no.such-type'], []);
        $this->assertStringContainsString('No handler is registered for type no.such-type', $io->warnings[0]);
    }
}
