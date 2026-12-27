<?php

namespace GP247\Core\Tests\Feature\AdminShell;

use GP247\Core\AdminShell\Support\EditorAssets;
use GP247\Core\Tests\TestCase;
use Illuminate\Support\Facades\File;

/**
 * A site updated without republishing admin files still gets the editor, and a site whose public
 * folder cannot be written keeps the one it had.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-admin-shell-editor-supported
 * @aidlc-adr admin-shell_editor-hugerte
 */
class EditorAssetsTest extends TestCase
{
    private const VENDOR = '/GP247/Core/AdminShell/vendor';

    private string $public;

    private string $original;

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = public_path();
        $this->public = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gp247-editor-' . uniqid();
        File::ensureDirectoryExists($this->public);
        $this->app->usePublicPath($this->public);
    }

    protected function tearDown(): void
    {
        $this->app->usePublicPath($this->original);
        File::deleteDirectory($this->public);
        parent::tearDown();
    }

    public function test_a_site_with_the_old_editor_gets_the_new_one_on_the_first_screen(): void
    {
        File::ensureDirectoryExists($this->public . self::VENDOR . '/tinymce');
        file_put_contents($this->public . self::VENDOR . '/tinymce/tinymce.min.js', '/* TinyMCE 6 */');

        $urls = EditorAssets::urls();

        $this->assertStringContainsString('/vendor/hugerte/hugerte.min.js?v=', $urls['script']);
        $this->assertStringEndsWith('/vendor/hugerte', $urls['base']);
        foreach (['/hugerte/hugerte.min.js', '/hugerte/themes/silver/theme.min.js', '/hugerte/skins/ui/oxide/skin.min.css', '/tinymce/tinymce.min.js'] as $file) {
            $this->assertStringNotContainsString('TinyMCE 6 */', (string) file_get_contents($this->public . self::VENDOR . $file), $file);
        }
    }

    public function test_an_up_to_date_editor_is_not_copied_again_and_another_version_is(): void
    {
        $this->assertTrue(EditorAssets::publish());
        $license = $this->public . self::VENDOR . '/hugerte/license.txt';
        file_put_contents($license, 'untouched');

        EditorAssets::publish();
        $this->assertSame('untouched', file_get_contents($license));

        file_put_contents($this->public . self::VENDOR . '/hugerte/hugerte.min.js', 'older');
        EditorAssets::publish();
        $this->assertStringContainsString('MIT', (string) file_get_contents($license));
    }

    public function test_a_public_folder_that_cannot_be_written_keeps_the_editor_it_had(): void
    {
        File::ensureDirectoryExists($this->public . self::VENDOR . '/tinymce');
        file_put_contents($this->public . self::VENDOR . '/tinymce/tinymce.min.js', '/* old */');
        // A file where the folder should be: nothing can be written there, on any system.
        file_put_contents($this->public . self::VENDOR . '/hugerte', '');

        $this->assertFalse(EditorAssets::publish());
        $this->assertStringContainsString('/vendor/tinymce/tinymce.min.js', EditorAssets::urls()['script']);
    }
}
