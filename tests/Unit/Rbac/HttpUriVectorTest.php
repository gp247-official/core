<?php

namespace GP247\Core\Tests\Unit\Rbac;

use GP247\Core\Models\AdminPermission;
use GP247\Core\Models\AdminUser;
use GP247\Core\Tests\TestCase;
use Illuminate\Database\Eloquent\Collection;

/**
 * Runs every case of the shared http_uri vector (tests/Fixtures/rbac_http-uri.json, the
 * same cases S-Cart Rust runs) through the PHP rule: AdminUser::canAccessUrl for the path,
 * plus AdminPermission::passesFor when a case names the route template. A request is
 * checked as GET for GET/HEAD and as POST for every other method, as the admin shell does.
 * No database: the permission is attached to an unsaved user.
 *
 * @aidlc-unit rbac
 * @aidlc-story US-RBAC-001
 * @aidlc-adr admin-shell-rbac_layer2-uri-authorization
 */
class HttpUriVectorTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, string>, 1: bool}>
     */
    public static function vectorCases(): array
    {
        $vector = json_decode((string) file_get_contents(__DIR__ . '/../../Fixtures/rbac_http-uri.json'), true, flags: JSON_THROW_ON_ERROR);

        $cases = [];
        foreach ($vector['cases'] as $case) {
            $cases[$case['name']] = [$case['input'], (bool) $case['expected']['granted']];
        }

        return $cases;
    }

    /**
     * @param array<string, string> $input
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('vectorCases')]
    public function test_the_php_rule_matches_the_shared_vector(array $input, bool $granted): void
    {
        $permission = new AdminPermission(['http_uri' => $input['http_uri']]);
        $user = new AdminUser();
        $user->setRelation('roles', new Collection());
        $user->setRelation('permissions', new Collection([$permission]));

        $checkedAs = in_array(strtoupper($input['method']), ['GET', 'HEAD'], true) ? 'GET' : 'POST';
        $path = trim($input['path'], '/');

        $actual = $user->canAccessUrl($path, $checkedAs);
        if (!$actual && isset($input['template'])) {
            $actual = $permission->passesFor($checkedAs, trim($input['template'], '/'), $path);
        }

        $this->assertSame($granted, $actual);
    }
}
