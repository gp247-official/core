<?php

namespace GP247\Core\Support\Cache;

/**
 * The buttons of the "Performance & cache" screen, read from gp247-config.admin.cache_actions
 * at call time (order-independent of provider boot).
 *
 * Only keys present in the registry run, and only classes that exist and implement
 * CacheAction are listed — the screen never runs a class name it received from a request.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-AUI-performance-cache-screen
 * @aidlc-adr admin-shell_performance-cache-screen
 */
final class CacheActionRegistry
{
    /**
     * The core's own buttons. Kept here, not in the config file, so a site whose published
     * gp247-config.php predates the seam (config merge is shallow) still has them; a config
     * entry with the same key replaces one.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function builtIn(): array
    {
        return [
            'gp247_data' => [
                'label' => 'admin.cache.action_gp247_data',
                'hint' => 'admin.cache.action_gp247_data_hint',
                'class' => Actions\ClearGp247Data::class,
                'sort' => 10,
            ],
            'rebuild' => [
                'label' => 'admin.cache.action_rebuild',
                'hint' => 'admin.cache.action_rebuild_hint',
                'class' => Actions\RebuildFrameworkCache::class,
                'sort' => 90,
            ],
        ];
    }

    /**
     * Usable actions sorted for display.
     *
     * @return array<string, array{label: string, hint: string, class: class-string<CacheAction>, sort: int}>
     */
    public static function all(): array
    {
        $actions = [];
        $entries = array_replace(self::builtIn(), (array) config('gp247-config.admin.cache_actions', []));
        foreach ($entries as $key => $entry) {
            $action = self::normalize((string) $key, $entry);
            if ($action !== null) {
                $actions[(string) $key] = $action;
            }
        }
        uasort($actions, fn (array $a, array $b) => $a['sort'] <=> $b['sort']);

        return $actions;
    }

    /**
     * Whether a usable action is registered under a key.
     *
     * @param string $key Registry key.
     * @return bool
     */
    public static function has(string $key): bool
    {
        return isset(self::all()[$key]);
    }

    /**
     * Run the action registered under a key.
     *
     * @param string $key Registry key.
     * @return void
     * @throws \InvalidArgumentException When no usable action has this key.
     * @throws \Throwable What the action throws.
     */
    public static function run(string $key): void
    {
        $action = self::all()[$key] ?? null;
        if ($action === null) {
            throw new \InvalidArgumentException('Unknown cache action.');
        }
        app($action['class'])->run();
    }

    /**
     * @param string $key
     * @param mixed $entry
     * @return array{label: string, hint: string, class: class-string<CacheAction>, sort: int}|null
     */
    private static function normalize(string $key, $entry): ?array
    {
        // WHY the pattern: the key is written into the button's wire:click expression.
        if (!preg_match('/^[A-Za-z0-9_.-]+$/', $key) || !is_array($entry)) {
            return null;
        }
        $class = (string) ($entry['class'] ?? '');
        if ($class === '' || !class_exists($class) || !is_subclass_of($class, CacheAction::class)) {
            return null;
        }

        return [
            'label' => (string) ($entry['label'] ?? $key),
            'hint' => (string) ($entry['hint'] ?? ''),
            'class' => $class,
            'sort' => (int) ($entry['sort'] ?? 50),
        ];
    }
}
