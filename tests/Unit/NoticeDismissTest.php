<?php

declare(strict_types=1);

namespace IndianOpinion\GenQueue\Tests\Unit;

use IndianOpinion\GenQueue\Admin\Notices;
use IndianOpinion\GenQueue\Tests\Stubs\WpState;
use IndianOpinion\GenQueue\Tests\Support\MemoryStore;
use IndianOpinion\GenQueue\Tests\Support\TestCase;
use IndianOpinion\GenQueue\Uninstaller;

/**
 * Notices can be dismissed per user; the plugin's screen still shows them,
 * and a changed notice shows again.
 */
final class NoticeDismissTest extends TestCase
{
    private const NO_CAP = 'gen-queue has no daily cap';

    private function html(): string
    {
        ob_start();
        (new Notices($this->plugin))->render();
        return (string) ob_get_clean();
    }

    private function dismissNoCap(): bool
    {
        $message = (new Notices($this->plugin))->messages()[0];
        return (new Notices($this->plugin))->dismiss(['notice' => Notices::key($message), '_wpnonce' => WpState::$validNonce]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        WpState::$userId = 1;
    }

    protected function tearDown(): void
    {
        unset($_GET['page']);
        parent::tearDown();
    }

    public function testTheNoticeCarriesADismissLink(): void
    {
        $html = $this->html();
        $this->assertStringContainsString(self::NO_CAP, $html);
        $this->assertStringContainsString('action=gen_queue_dismiss_notice', $html);
        $this->assertStringContainsString('Dismiss</a>', $html);
    }

    public function testDismissedForThisUserOnlyAndAcrossReloads(): void
    {
        $this->assertTrue($this->dismissNoCap());
        $this->assertStringNotContainsString(self::NO_CAP, $this->html());
        $this->assertStringNotContainsString(self::NO_CAP, $this->html());
        WpState::$userId = 2;
        $this->assertStringContainsString(self::NO_CAP, $this->html());
    }

    public function testThePluginScreenStillShowsADismissedNotice(): void
    {
        $this->dismissNoCap();
        $_GET['page'] = 'gen-queue';
        $html = $this->html();
        $this->assertStringContainsString(self::NO_CAP, $html);
        $this->assertStringNotContainsString('Dismiss</a>', $html);
    }

    public function testANewNoticeIsNotHiddenByAnOldDismissal(): void
    {
        $this->dismissNoCap();
        gen_queue_pause();
        $this->assertStringContainsString('switched off', $this->html());
    }

    public function testDismissNeedsTheCapabilityAndANonce(): void
    {
        $notices = new Notices($this->plugin);
        $key = Notices::key($notices->messages()[0]);
        $this->assertFalse($notices->dismiss(['notice' => $key, '_wpnonce' => 'bad']));
        $this->assertFalse($notices->dismiss(['notice' => '../x', '_wpnonce' => WpState::$validNonce]));
        WpState::$userCan = false;
        $this->assertFalse($notices->dismiss(['notice' => $key, '_wpnonce' => WpState::$validNonce]));
        $this->assertSame([], WpState::$userMeta);
    }

    public function testUninstallRemovesEveryUsersDismissals(): void
    {
        $this->dismissNoCap();
        WpState::$userId = 2;
        $this->dismissNoCap();
        Uninstaller::run(new MemoryStore());
        $this->assertSame([[], []], array_values(WpState::$userMeta));
    }
}
