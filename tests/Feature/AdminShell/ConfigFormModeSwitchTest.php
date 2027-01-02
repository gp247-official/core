<?php

namespace GP247\Core\Tests\Feature\AdminShell;

use GP247\Core\AdminShell\Infrastructure\ConfigForm;
use GP247\Core\Models\AdminConfig;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use GP247\Core\Tests\Feature\AdminShell\Support\InteractsWithAdminUser;
use GP247\Core\Tests\TestCase;

/**
 * A boolean that chooses between two named modes (test / live) is drawn as a two-sided
 * switch naming both, and the block of the chosen mode is coloured. Choosing a mode is not
 * saving it: the screen says so until Save.
 *
 * @aidlc-unit admin-shell-rbac
 * @aidlc-story US-AUI-config-form-sections
 */
class ConfigFormModeSwitchTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAdminUser;

    private const GROUP = 'probe_mode_switch';

    protected function setUp(): void
    {
        parent::setUp();
        $storeId = (string) (defined('GP247_STORE_ID_GLOBAL') ? GP247_STORE_ID_GLOBAL : 0);
        AdminConfig::where('group', self::GROUP)->delete();
        foreach (['probe_mode' => '1', 'probe_plain_bool' => '1', 'probe_key_test' => 'a', 'probe_key_live' => 'b'] as $key => $value) {
            AdminConfig::insert(['group' => self::GROUP, 'code' => 'probe', 'key' => $key, 'sort' => 1, 'store_id' => $storeId, 'value' => $value, 'detail' => $key]);
        }
        $this->asUser(slugs: ['admin_config']);
    }

    public function test_the_switch_names_both_modes_and_marks_the_one_in_use(): void
    {
        $html = Livewire::test(ModeSwitchProbeForm::class)->html();

        $this->assertSame('true', $this->pressed($html, 'on'));
        $this->assertSame('false', $this->pressed($html, 'off'));
        $this->assertStringContainsString('Test mode', $html);
        $this->assertStringContainsString('Live mode', $html);
        $this->assertStringContainsString('Environment', $html, 'the switch may rename its row');
        $this->assertStringNotContainsString('config-form-switch-probe_plain_bool', $html, 'a bool without named modes keeps its checkbox');
        $this->assertStringContainsString('bg-amber-50', $this->sectionTag($html, 'test'));
        $this->assertStringContainsString('bg-gray-50', $this->sectionTag($html, 'live'), 'the block not in use stays neutral');
    }

    public function test_choosing_a_mode_recolours_the_blocks_but_is_stored_only_on_save(): void
    {
        $form = Livewire::test(ModeSwitchProbeForm::class);
        $this->assertStringNotContainsString('config-form-switch-pending-probe_mode', $form->html());

        $html = $form->set('values.probe_mode', false)->html();

        $this->assertSame('true', $this->pressed($html, 'off'));
        $this->assertStringContainsString('bg-green-50', $this->sectionTag($html, 'live'));
        $this->assertStringContainsString('data-testid="config-form-switch-pending-probe_mode"', $html, 'the admin is told it is not saved yet');
        $this->assertSame('1', $this->stored());

        $this->assertStringNotContainsString('config-form-switch-pending-probe_mode', $form->call('save')->html());
        $this->assertSame('0', $this->stored());
    }

    private function stored(): string
    {
        return (string) AdminConfig::where('group', self::GROUP)->where('key', 'probe_mode')->value('value');
    }

    /** @return string aria-pressed of one side of the switch. */
    private function pressed(string $html, string $side): string
    {
        $this->assertSame(1, preg_match('/aria-pressed="(true|false)" data-testid="config-form-switch-probe_mode-' . $side . '"/', $html, $m));

        return $m[1];
    }

    /** @return string The opening tag of a block heading. */
    private function sectionTag(string $html, string $id): string
    {
        $this->assertSame(1, preg_match('/<tr[^>]*data-testid="config-form-section-' . $id . '"[^>]*>/', $html, $m));

        return $m[0];
    }
}

/**
 * Minimal ConfigForm with one two-mode key, one plain bool and a block per mode (test double).
 */
class ModeSwitchProbeForm extends ConfigForm
{
    protected ?string $permission = 'admin_config';

    protected function group(): string
    {
        return 'probe_mode_switch';
    }

    protected function heading(): string
    {
        return 'Probe';
    }

    protected function keys(): array
    {
        return ['probe_mode', 'probe_plain_bool', 'probe_key_test', 'probe_key_live'];
    }

    protected function fieldTypes(): array
    {
        return ['probe_mode' => 'bool', 'probe_plain_bool' => 'bool'];
    }

    protected function modeSwitches(): array
    {
        return ['probe_mode' => [
            'label' => 'Environment',
            'on' => ['label' => 'Test mode', 'tone' => 'warning'],
            'off' => ['label' => 'Live mode', 'tone' => 'success'],
            'pending' => 'Not saved yet',
        ]];
    }

    protected function sections(): array
    {
        $test = (bool) ($this->values['probe_mode'] ?? true);

        return [
            ['id' => 'mode', 'title' => 'Mode', 'keys' => ['probe_mode', 'probe_plain_bool']],
            ['id' => 'test', 'title' => 'Test', 'tone' => $test ? 'warning' : '', 'keys' => ['probe_key_test']],
            ['id' => 'live', 'title' => 'Live', 'tone' => $test ? '' : 'success', 'keys' => ['probe_key_live']],
        ];
    }
}
