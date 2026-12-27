<?php

namespace GP247\Core\AdminShell\Support;

use Illuminate\Support\Facades\File;

/**
 * Keeps the published rich-text editor in step with the one shipped in the package.
 *
 * WHY not left to `--publish=core-public`: a site updated with composer + gp247:update does not
 * republish admin files, and without them every editor of the admin would be an empty box. The
 * folders hold a third-party build only, so nothing a site owner edits is overwritten.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-admin-shell-editor-supported
 * @aidlc-adr admin-shell_editor-hugerte
 */
final class EditorAssets
{
    /** Folder under public/ and under the package's own public files. */
    private const ROOT = 'GP247/Core/AdminShell/vendor';

    /** Published folder => its main file. `tinymce` is the compatibility path of plugins. */
    private const BUILDS = ['hugerte' => 'hugerte.min.js', 'tinymce' => 'tinymce.min.js'];

    /**
     * Script and base URL for the editor component, publishing the build first when needed.
     *
     * @return array{script: string, base: string}
     */
    public static function urls(): array
    {
        self::publish();
        // Public files that cannot be written: the editor published before still opens.
        $build = is_file(public_path(self::ROOT . '/hugerte/hugerte.min.js')) ? 'hugerte' : 'tinymce';
        $main = self::ROOT . '/' . $build . '/' . self::BUILDS[$build];

        return [
            // The size changes with every version, so a browser never keeps the previous one.
            'script' => gp247_file($main) . '?v=' . (@filesize(public_path($main)) ?: 0),
            'base'   => gp247_file(self::ROOT . '/' . $build),
        ];
    }

    /**
     * Copy the builds that are missing or of another version. A failure is reported, never thrown.
     *
     * @return bool Whether the published editor is the one of the package.
     */
    public static function publish(): bool
    {
        $current = true;
        foreach (self::BUILDS as $folder => $main) {
            $from = dirname(__DIR__, 2) . '/public/' . self::ROOT . '/' . $folder;
            $to = public_path(self::ROOT . '/' . $folder);
            if (@filesize($to . '/' . $main) === filesize($from . '/' . $main)) {
                continue;
            }
            try {
                foreach (File::allFiles($from) as $file) {
                    if ($file->getRelativePathname() !== $main) {
                        self::copy($file->getPathname(), $to . '/' . $file->getRelativePathname());
                    }
                }
                // WHY the main file last: it is what tells a finished copy from one cut short.
                self::copy($from . '/' . $main, $to . '/' . $main);
            } catch (\Throwable $e) {
                $current = false;
                gp247_report('Rich-text editor files could not be copied to public/' . self::ROOT . ': ' . $e->getMessage()
                    . ' Make the folder writable or run php artisan gp247:update --publish=core-public');
            }
        }

        return $current;
    }

    /**
     * @param string $from
     * @param string $to
     * @return void
     */
    private static function copy(string $from, string $to): void
    {
        File::ensureDirectoryExists(dirname($to));
        if (!@copy($from, $to)) {
            throw new \RuntimeException('cannot write ' . basename($to) . '.');
        }
    }
}
