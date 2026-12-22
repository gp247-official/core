<?php

namespace GP247\Core\Tests\Feature\AdminShell;

use GP247\Core\Tests\TestCase;
use Illuminate\Support\Facades\Blade;

/**
 * Outside Livewire, `<x-gp247::searchable-select :value="…">` starts with what is
 * already saved: the label of a single choice, every tag of a multiple one. It used to
 * look empty while still submitting the saved value, and adding a tag then dropped the
 * saved ones.
 *
 * PHP cannot run Alpine, so the tests lock what the server hands to the Alpine factory
 * and how the factory uses it; the behaviour itself is checked in the browser.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-AUI-004
 */
class SearchableSelectInitialValueTest extends TestCase
{
    private const OPTIONS = [['id' => 1, 'label' => 'One'], ['id' => 2, 'label' => 'Two'], ['id' => 3, 'label' => 'Three']];

    /**
     * Last argument the rendered component passes to its Alpine factory: the initial value.
     *
     * @param string               $attributes Extra component attributes.
     * @param array<string, mixed> $data       Variables the attributes use.
     * @return mixed
     */
    private function initialValue(string $attributes, array $data = []): mixed
    {
        $html = Blade::render(
            '<x-gp247::searchable-select :options="$options" ' . $attributes . ' />',
            $data + ['options' => self::OPTIONS]
        );
        $this->assertSame(1, preg_match('/x-data="gp247SearchableSelect\((.*?)\)"\s+x-bind/s', $html, $call));
        $arguments = preg_split('/,\s*\n\s*/', trim($call[1]));
        $this->assertCount(7, $arguments, 'the factory takes the initial value as its seventh argument');
        $last = html_entity_decode(trim((string) end($arguments)), ENT_QUOTES);

        // @js() writes arrays as JSON.parse('…') and strings in single quotes.
        if (preg_match("/^JSON\.parse\('(.*)'\)$/s", $last, $json)) {
            return json_decode((string) json_decode('"' . $json[1] . '"'), true);
        }

        return json_decode(str_replace("'", '"', $last), true);
    }

    /**
     * Component source without Blade comments, so prose cannot satisfy an assertion.
     *
     * @return string
     */
    private function source(): string
    {
        $path = view('gp247-admin::components.searchable-select')->getPath();

        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($path));
    }

    public function test_a_plain_form_select_starts_with_its_saved_choice(): void
    {
        $this->assertSame(2, $this->initialValue('name="pick" :value="$v"', ['v' => 2]));
        $this->assertSame('2', $this->initialValue('name="pick" :value="$v"', ['v' => '2']));
        $this->assertNull($this->initialValue('name="pick"'));
    }

    public function test_a_plain_form_multi_select_starts_with_all_its_saved_choices(): void
    {
        $this->assertSame([1, 3], $this->initialValue('name="pick" :multiple="true" :value="$v"', ['v' => [1, 3]]));
        // Keys of the saved list do not matter: Alpine must get a list, not an object.
        $this->assertSame([1, 3], $this->initialValue('name="pick" :multiple="true" :value="$v"', ['v' => [7 => 1, 9 => 3]]));
    }

    public function test_a_livewire_select_still_takes_its_value_from_the_server_only(): void
    {
        $this->assertNull($this->initialValue('model="pick" :value="$v"', ['v' => 2]));
        $this->assertMatchesRegularExpression('/if \(model\) \{\s*this\._seed\(this\.\$wire\.get\(model\)\);/', $this->source());
    }

    public function test_showing_the_saved_choice_does_not_announce_a_change(): void
    {
        $source = $this->source();

        $this->assertMatchesRegularExpression('/\} else if \([^\n]*initial[^\n]*\) \{\s*this\._seed\(initial\);/', $source);
        // _seed() only writes the display: no event, no server write, no opened list.
        $this->assertMatchesRegularExpression(
            '/_seed\(val\)\s*\{(?:(?!_commit|\$dispatch|_openDropdown)[\s\S])*?\n\s{16}\},/',
            $source
        );
    }
}
