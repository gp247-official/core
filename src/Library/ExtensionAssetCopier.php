<?php

namespace GP247\Core\Library;

use FilesystemIterator;
use GP247\Core\Backup\Domain\FileRestorePolicy;
use RuntimeException;

/**
 * Copies the static files of a plugin/template (its public/ folder) to the web root, leaving
 * out every file a web server could run as PHP or read as its own configuration.
 *
 * WHY leave out instead of refusing the extension: a package may carry a harmless empty
 * index.php, and its PHP code never needs to be under public/. The file stays in app/.
 *
 * @aidlc-unit plugin-manager
 * @aidlc-story US-PLG-public-assets-never-executable
 */
final class ExtensionAssetCopier
{
    /**
     * @var list<string> PHP file types (lower case, no dot). Not the longer list of the upload
     *                   folder: scripts, styles and pages are what an extension publishes.
     */
    public const REFUSED_EXTENSIONS = ['php', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar'];

    /**
     * Whether a file must never reach the web root. Server configuration files (.htaccess,
     * .user.ini, web.config…) and double extensions ("x.php.jpg") are refused as well.
     *
     * @param string $path File name or path relative to the public/ folder.
     * @return bool
     */
    public static function isRefused(string $path): bool
    {
        return FileRestorePolicy::isBlockedUpload($path, self::REFUSED_EXTENSIONS);
    }

    /**
     * Copy a folder, existing files overwritten. A missing source copies nothing.
     *
     * @param string $source Folder to read.
     * @param string $target Folder to write, created when missing.
     * @return list<string> Files left out, relative to $source with "/" separators.
     * @throws RuntimeException When a folder cannot be created or a file cannot be copied.
     */
    public static function copy(string $source, string $target): array
    {
        return is_dir($source) ? self::copyFolder($source, $target, '') : [];
    }

    /**
     * Same as copy(), and writes the files left out to the log: the author of the extension
     * would otherwise only see a 404.
     *
     * @param string $source Folder to read.
     * @param string $target Folder to write.
     * @param string $label  Extension named in the log, e.g. "Plugins/News".
     * @return void
     * @throws RuntimeException When a folder cannot be created or a file cannot be copied.
     */
    public static function publish(string $source, string $target, string $label): void
    {
        $skipped = self::copy($source, $target);
        if ($skipped !== []) {
            gp247_report(msg: 'Extension assets ('.$label.'): files not copied to public/ because a web server could run them: '.implode(', ', $skipped), channel: null);
        }
    }

    /**
     * @param string $source   Folder to read.
     * @param string $target   Folder to write.
     * @param string $relative Path of this folder below the first one ("" or "sub/").
     * @return list<string> Files left out.
     * @throws RuntimeException
     */
    private static function copyFolder(string $source, string $target, string $relative): array
    {
        if (!is_dir($target) && !@mkdir($target, 0777, true) && !is_dir($target)) {
            throw new RuntimeException('Cannot create folder '.$target);
        }

        $skipped = [];
        foreach (new FilesystemIterator($source, FilesystemIterator::SKIP_DOTS) as $item) {
            $name = $item->getBasename();
            if ($item->isDir()) {
                $skipped = [...$skipped, ...self::copyFolder($item->getPathname(), $target.'/'.$name, $relative.$name.'/')];
            } elseif (self::isRefused($name)) {
                $skipped[] = $relative.$name;
            } elseif (!@copy($item->getPathname(), $target.'/'.$name)) {
                throw new RuntimeException('Cannot copy '.$item->getPathname().' to '.$target);
            }
        }

        return $skipped;
    }
}
