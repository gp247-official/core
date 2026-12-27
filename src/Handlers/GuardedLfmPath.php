<?php

namespace GP247\Core\Handlers;

use GP247\Core\Backup\Domain\FileRestorePolicy;
use Illuminate\Http\UploadedFile;
use Symfony\Component\Mime\MimeTypes;
use UniSharp\LaravelFilemanager\Exceptions\ExcutableFileException;
use UniSharp\LaravelFilemanager\Exceptions\InvalidExtensionException;
use UniSharp\LaravelFilemanager\Exceptions\InvalidMimeTypeException;
use UniSharp\LaravelFilemanager\Lfm;
use UniSharp\LaravelFilemanager\LfmPath;
use UniSharp\LaravelFilemanager\Services\ImageService;

/**
 * The file manager library's path object with the checks the library leaves out.
 *
 * The library takes folder and file names from the request as they are, and lets a rename
 * change the extension. Three rules are added:
 *  - names are plain names, and folders never climb (no "/", "\", "..");
 *  - a session tied to one store (store admin, marketplace vendor) stays in that store's folder;
 *  - a stored file never gets a name the web server would run, and SVG is not taken.
 *
 * WHY here and not in a route middleware: every action of the library builds this object from
 * the container, so the rules hold on every route that uses the library — including the routes
 * a plugin registers itself — and after the session middleware has set the store.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-admin-lfm-upload-safety
 * @aidlc-adr admin-shell_lfm-guarded-path
 */
class GuardedLfmPath extends LfmPath
{
    /** Request inputs holding one name (or a list of names) inside the working folder. */
    private const NAME_INPUTS = ['items', 'file', 'new_name', 'name', 'img'];

    /** Request inputs holding a folder. */
    private const FOLDER_INPUTS = ['working_dir', 'goToFolder'];

    /** Types that can carry script of their own; never stored, whatever a category lists. */
    private const SCRIPTABLE_IMAGE = ['image/svg+xml', 'image/svg'];

    private Lfm $lfm;

    /**
     * @param Lfm          $lfm
     * @param ImageService $imageService
     * @throws \Illuminate\Http\Exceptions\HttpResponseException 403 when the request names something outside the folder.
     */
    public function __construct(Lfm $lfm, ImageService $imageService)
    {
        parent::__construct($lfm, $imageService);
        $this->lfm = $lfm;

        foreach (self::NAME_INPUTS as $input) {
            foreach ((array) request()->input($input) as $name) {
                $this->refuseUnless($name === null || $this->isPlainName($name));
            }
        }
        foreach (self::FOLDER_INPUTS as $input) {
            $folder = request()->input($input);
            $this->refuseUnless($folder === null || $folder === '' || $this->isReachableFolder($folder));
        }
    }

    /**
     * Rename or move. A file keeps its extension and never gets a runnable name.
     *
     * @param LfmPath $target
     * @return mixed
     * @throws \Illuminate\Http\Exceptions\HttpResponseException 403 when the new name is refused.
     */
    public function move($target)
    {
        $old = (string) $this->getName();
        $new = (string) $target->getName();
        if ($new !== $old && !$this->isDirectory()) {
            $this->refuseUnless(
                self::extension($new) === self::extension($old) && !self::isRunnableName($new),
                str_replace(':ext', '.' . self::extension($old), gp247_language_quickly('admin.file_manager_keep_extension', 'Keep the file extension (:ext) when renaming.'))
            );
        }

        return $this->storage->move($target);
    }

    /**
     * The library's checks, plus: the extension belongs to a type this category takes, no part
     * of the name is one a server runs, and SVG is refused.
     *
     * WHY the extension is matched against the category and not against the detected type: a
     * photo saved with another picture extension is common and harmless.
     *
     * @param UploadedFile $file
     * @return mixed
     * @throws \Exception A library exception; the upload action answers with its message.
     */
    public function validateUploadedFile($file)
    {
        $result = parent::validateUploadedFile($file);

        if (in_array($file->getMimeType(), self::SCRIPTABLE_IMAGE, true)) {
            throw new InvalidMimeTypeException($file->getMimeType());
        }
        $name = $file->getClientOriginalName();
        if (self::isRunnableName($name)) {
            throw new ExcutableFileException();
        }
        $types = array_diff((array) $this->lfm->availableMimeTypes(), self::SCRIPTABLE_IMAGE);
        $extensions = array_merge(...array_map(
            static fn ($type): array => MimeTypes::getDefault()->getExtensions((string) $type),
            array_values($types)
        ));
        if ($extensions !== [] && !in_array(self::extension($name), $extensions, true)) {
            throw new InvalidExtensionException();
        }

        return $result;
    }

    /**
     * Whether a web server might run a file of this name: its extension is on the list the
     * restore of a backup refuses too, or an inner part is a PHP one ("a.php.gif" runs on an
     * Apache that maps .php with AddHandler).
     *
     * @param string $name File name.
     * @return bool
     */
    public static function isRunnableName(string $name): bool
    {
        // WHY trim: Windows and some file systems drop trailing dots and spaces ("a.php." is a.php).
        $parts = explode('.', strtolower(rtrim($name, ". \t")));
        array_shift($parts);
        if (array_intersect($parts, ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar']) !== []) {
            return true;
        }

        return in_array(end($parts) ?: '', array_merge(
            FileRestorePolicy::DEFAULT_BLOCKED_EXTENSIONS,
            FileRestorePolicy::STRICT_EXTRA_EXTENSIONS
        ), true);
    }

    private static function extension(string $name): string
    {
        return strtolower(pathinfo('a' . $name, PATHINFO_EXTENSION));
    }

    /**
     * @param mixed $name Request value.
     * @return bool
     */
    private function isPlainName($name): bool
    {
        return is_string($name)
            && !in_array($name, ['.', '..'], true)
            && preg_match('#[/\\\\\x00-\x1f]#', $name) !== 1;
    }

    /**
     * @param mixed $folder Request value, e.g. "/STO-1/summer".
     * @return bool
     */
    private function isReachableFolder($folder): bool
    {
        if (!is_string($folder) || preg_match('#[\\\\\x00-\x1f]#', $folder) === 1
            || array_intersect(explode('/', $folder), ['.', '..']) !== []) {
            return false;
        }

        // WHY by the session and not by the current private folder: in a root session that folder
        // follows the form opened last, while the root admin may reach every store's files.
        if ($this->isRootSession()) {
            return true;
        }
        $home = rtrim($this->lfm->getRootFolder(), '/') . '/';

        // WHY the closing slash: without it "/STO-1" would also match "/STO-10".
        return str_starts_with('/' . trim($folder, '/') . '/', $home);
    }

    private function isRootSession(): bool
    {
        $root = (string) (defined('GP247_STORE_ID_ROOT') ? GP247_STORE_ID_ROOT : 1);
        $store = (string) session('adminStoreId');

        return ($store === '' || $store === $root)
            && (string) $this->lfm->getUserSlug() === (string) $this->rootWorkingStore($root);
    }

    /** Folder a root session works in: the store of the form opened last, or none. */
    private function rootWorkingStore(string $root): string
    {
        $working = (string) session('lfmWorkingStore');

        return $working === $root ? '' : $working;
    }

    private function refuseUnless(bool $allowed, string $message = 'Forbidden'): void
    {
        // WHY a JSON list: the library's page prints the answer of a failed request when it is
        // text or a list; Laravel's own error object would show as "[object Object]".
        if (!$allowed) {
            abort(response()->json([$message], 403));
        }
    }
}
