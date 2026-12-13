<?php

declare(strict_types=1);

namespace IndianOpinion\GenQueue\Tests\Unit;

use IndianOpinion\GenQueue\Cli\Command;
use IndianOpinion\GenQueue\Tests\Stubs\WpState;
use IndianOpinion\GenQueue\Tests\Support\FakeIo;
use IndianOpinion\GenQueue\Tests\Support\TestCase;

/**
 * WP-CLI with no --user is the shell and is trusted; a named user needs the
 * configured capability, like on the admin screen.
 */
final class CliCapabilityTest extends TestCase
{
    /** @return array<string, array{0: string, 1: list<string>, 2: array<string, mixed>}> */
    public static function calls(): array
    {
        return [
            'cap' => ['cap', ['9'], []],
            'cap --unset' => ['cap', [], ['unset' => true]],
            'pause' => ['pause', [], []],
            'resume' => ['resume', [], []],
            'pause type' => ['pause', ['demo.task'], []],
            'cancel' => ['cancel', ['1'], []],
            'retry' => ['retry', ['1'], []],
            'purge' => ['purge', [], ['older-than' => '30']],
            'settings' => ['settings', [], ['max_workers' => '3']],
            'enqueue' => ['enqueue', ['demo.task'], ['payload' => '{}']],
            'run' => ['run', [], []],
            'status' => ['status', [], []],
            'list' => ['list', [], []],
            'show' => ['show', ['1'], ['payload' => true]],
            'stats' => ['stats', [], []],
        ];
    }

    /**
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('calls')]
    public function testANamedUserWithoutTheCapabilityIsRefusedAndNothingChanges(string $method, array $args, array $assoc): void
    {
        $this->type('demo.task');
        $id = gen_queue_enqueue('demo.task', []);
        $jobs = $this->store->jobs;
        $options = $this->store->options;
        WpState::$userId = 7;
        WpState::$userCan = false;
        $io = new FakeIo();
        try {
            (new Command($this->plugin, $io))->$method($args, $assoc);
            $this->fail($method . ' ran for a user without the capability');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('lacks the "manage_options" capability', $e->getMessage());
        }
        $this->assertSame($jobs, $this->store->jobs);
        $this->assertSame($options, $this->store->options);
        $this->assertNull($this->plugin->controls->capNanos());
        $this->assertSame([], $io->lines);
        $this->assertSame(1, $id);
    }

    public function testTheShellWithoutAUserIsTrusted(): void
    {
        WpState::$userId = 0;
        WpState::$userCan = false;
        $io = new FakeIo();
        (new Command($this->plugin, $io))->cap(['9'], []);
        $this->assertSame('Daily cap set to 9.00.', $io->successes[0]);
    }

    public function testANamedUserWithTheCapabilityIsAllowed(): void
    {
        WpState::$userId = 1;
        WpState::$userCan = true;
        $io = new FakeIo();
        (new Command($this->plugin, $io))->cap(['9'], []);
        $this->assertSame('Daily cap set to 9.00.', $io->successes[0]);
    }
}
