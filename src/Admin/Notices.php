<?php

declare(strict_types=1);

namespace IndianOpinion\GenQueue\Admin;

use IndianOpinion\GenQueue\Controls;
use IndianOpinion\GenQueue\Log;
use IndianOpinion\GenQueue\Plugin;

/**
 * Admin notices: no cap set, switch off, a group on account hold, or
 * WP-Cron not ticking for 10 minutes.
 *
 * Each user can dismiss a notice. It stays hidden for that user until its
 * text changes (so a new problem always shows), and the plugin's own screen
 * under Tools always shows every notice.
 */
final class Notices
{
    /** User meta holding the keys of the notices a user dismissed. */
    public const DISMISSED_META = 'gen_queue_dismissed_notices';

    public const DISMISS_ACTION = 'gen_queue_dismiss_notice';

    /** How many dismissed keys are kept per user (oldest dropped first). */
    private const DISMISSED_MAX = 50;

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function hook(): void
    {
        add_action('admin_notices', [$this, 'render']);
        add_action('admin_post_' . self::DISMISS_ACTION, [$this, 'handleDismiss']);
    }

    /** admin-post.php entry point for the Dismiss link. */
    public function handleDismiss(): void
    {
        $get = wp_unslash($_GET);
        $this->dismiss(is_array($get) ? $get : []);
        $back = wp_get_referer();
        wp_safe_redirect(is_string($back) && $back !== '' ? $back : admin_url());
        exit;
    }

    /** A stable key for one notice; a new text gives a new key. */
    public static function key(string $message): string
    {
        return substr(md5($message), 0, 12);
    }

    public static function dismissUrl(string $key): string
    {
        return add_query_arg([
            'action' => self::DISMISS_ACTION,
            'notice' => $key,
            '_wpnonce' => wp_create_nonce(self::DISMISS_ACTION),
        ], admin_url('admin-post.php'));
    }

    /**
     * Records that the current user dismissed a notice. Needs the capability
     * and a valid nonce; changes nothing otherwise.
     *
     * @param array<string, mixed> $request Unslashed query values.
     */
    public function dismiss(array $request): bool
    {
        if (!current_user_can(StatusPage::capability())) {
            return false;
        }
        $nonce = isset($request['_wpnonce']) && is_string($request['_wpnonce']) ? $request['_wpnonce'] : '';
        if (!wp_verify_nonce($nonce, self::DISMISS_ACTION)) {
            return false;
        }
        $key = isset($request['notice']) && is_string($request['notice']) ? $request['notice'] : '';
        if (preg_match('/^[0-9a-f]{12}$/', $key) !== 1) {
            return false;
        }
        $keys = $this->dismissed();
        if (!in_array($key, $keys, true)) {
            $keys[] = $key;
        }
        update_user_meta(get_current_user_id(), self::DISMISSED_META, array_slice($keys, -self::DISMISSED_MAX));
        return true;
    }

    /** @return list<string> */
    private function dismissed(): array
    {
        $keys = get_user_meta(get_current_user_id(), self::DISMISSED_META, true);
        return is_array($keys) ? array_values(array_filter($keys, 'is_string')) : [];
    }

    /** @return list<string> */
    public function messages(): array
    {
        $out = [];
        $controls = $this->plugin->controls;
        $store = $this->plugin->store;
        $now = $store->now();
        if ($this->plugin->installer->error() !== null) {
            $out[] = 'gen-queue: the database check failed, so nothing runs. See Tools > Generation queue.';
        }
        if (!$controls->enabled()) {
            $out[] = 'gen-queue is switched off, so no generation job runs.';
        }
        if ($controls->capNanos() === null) {
            $out[] = 'gen-queue has no daily cap, so no generation job runs. Set one in Tools > Generation queue or with: wp gen-queue cap <amount>';
        }
        foreach ($this->plugin->breakers->activeHolds($now) as $group => $hold) {
            $out[] = sprintf('gen-queue: group "%s" is on account hold until %s UTC: %s', $group, gmdate('Y-m-d H:i', $hold['until']), $hold['message']);
        }
        $tick = $controls->jsonOption(Controls::OPT_LAST_TICK);
        $last = is_array($tick) && isset($tick['at']) ? (int) $tick['at'] : 0;
        $disabledCron = defined('DISABLE_WP_CRON') && constant('DISABLE_WP_CRON');
        if (!$disabledCron && $last > 0 && $now - $last > 600) {
            $out[] = 'gen-queue: WP-Cron has not ticked for over 10 minutes. Check that cron runs, or use system cron with: wp gen-queue run';
        }
        return $out;
    }

    public function render(): void
    {
        if (!current_user_can(StatusPage::capability())) {
            return;
        }
        try {
            $messages = $this->messages();
        } catch (\Throwable $e) {
            Log::warning('Could not build the admin notices: ' . get_class($e) . '.');
            return;
        }
        $ownScreen = isset($_GET['page']) && $_GET['page'] === StatusPage::SLUG; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $dismissed = $ownScreen ? [] : $this->dismissed();
        foreach ($messages as $message) {
            $key = self::key($message);
            if (in_array($key, $dismissed, true)) {
                continue;
            }
            $link = $ownScreen ? '' : ' <a href="' . esc_url(self::dismissUrl($key)) . '">Dismiss</a>';
            echo '<div class="notice notice-warning"><p>' . esc_html($message) . $link . '</p></div>';
        }
    }
}
