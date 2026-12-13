<?php

declare(strict_types=1);

namespace IndianOpinion\GenQueue;

use IndianOpinion\GenQueue\Storage\Store;

/**
 * Removes everything gen-queue created: both job tables, the lock table,
 * every gen_queue_ option, the scheduled tick and the users' notice
 * dismissals.
 */
final class Uninstaller
{
    public static function run(Store $store): void
    {
        $store->dropSchema();
        $store->deleteOptionsLike('gen_queue_');
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(Plugin::TICK_HOOK);
        }
        // User meta is shared by every site of a network; deleting it again
        // for each site is harmless.
        if (function_exists('delete_metadata')) {
            delete_metadata('user', 0, Admin\Notices::DISMISSED_META, '', true);
        }
    }
}
