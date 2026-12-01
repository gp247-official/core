<?php

namespace GP247\Core\Support\Cache;

/**
 * One button of the "Performance & cache" screen. A package or plugin registers its own in
 * gp247-config.admin.cache_actions:
 *
 *     config(['gp247-config.admin.cache_actions.my_key' => [
 *         'label' => 'my.language.key',   // button text (language key)
 *         'hint'  => 'my.language.hint',  // optional one-line description (language key)
 *         'class' => MyCacheAction::class,
 *         'sort'  => 50,
 *     ]]);
 *
 * run() clears or rebuilds what it owns and throws when it cannot; the screen reports the
 * failure with a plain message and logs the exception.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-AUI-performance-cache-screen
 * @aidlc-adr admin-shell_performance-cache-screen
 */
interface CacheAction
{
    /**
     * Do the work of the button.
     *
     * @return void
     * @throws \Throwable When the cache could not be cleared or rebuilt.
     */
    public function run(): void;
}
