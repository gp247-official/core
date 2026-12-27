<?php

namespace GP247\Core\Tests\Feature\AdminShell;

use GP247\Core\Tests\TestCase;

/**
 * Verifies the notifications full-page route is registered inside the GP247
 * admin group (prefix + ['web','admin']): an unauthenticated request is bounced
 * by the admin Authenticate middleware (Layer-1 entry point, ADR-001).
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-AUI-008
 * @aidlc-adr ADR-001, ADR-002
 */
class NoticeRouteTest extends TestCase
{
    public function test_route_is_registered_under_admin_prefix(): void
    {
        $this->assertTrue(
            app('router')->has('admin_notice.index'),
            'Expected the notices list route to be registered.',
        );
    }

    public function test_marking_as_read_cannot_be_triggered_by_a_link(): void
    {
        foreach (['admin_notice.mark_read' => [], 'admin_notice.url' => ['type' => 't', 'typeId' => '1']] as $name => $params) {
            $this->assertSame(['POST'], app('router')->getRoutes()->getByName($name)->methods());
            $this->get(route($name, $params))->assertStatus(405);
        }
    }

    /** @aidlc-story US-CMP-uploaded-image-no-location */
    public function test_a_photo_uploaded_in_the_file_manager_loses_its_metadata(): void
    {
        $image = imagecreatetruecolor(8, 8);
        ob_start();
        imagejpeg($image);
        $bytes = (string) ob_get_clean();
        $path = tempnam(sys_get_temp_dir(), 'zzup');
        file_put_contents($path, "\xFF\xD8\xFF\xFE" . pack('n', 12) . 'GPS-SECRET' . substr($bytes, 2));

        event(new \UniSharp\LaravelFilemanager\Events\ImageWasUploaded($path));

        $this->assertStringNotContainsString('GPS-SECRET', (string) file_get_contents($path));
        $this->assertNotFalse(imagecreatefromstring((string) file_get_contents($path)));
        unlink($path);
    }

    public function test_a_view_only_account_cannot_cut_images(): void
    {
        $blocked = (new \GP247\Core\Middleware\PermissionMiddleware())->viewWithoutToMessage();

        $this->assertContains(GP247_ADMIN_PREFIX . '/uploads/cropnewimage', $blocked);
    }

    public function test_guest_is_redirected_from_admin_screen(): void
    {
        $url = route('admin_notice.index');

        $response = $this->get($url);

        $response->assertRedirect();
        $this->assertStringContainsString('login', $response->headers->get('Location'));
    }
}
