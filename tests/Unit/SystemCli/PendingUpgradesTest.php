<?php

namespace GP247\Core\Tests\Unit\SystemCli;

use GP247\Core\Support\Update\PendingUpgrades;
use PHPUnit\Framework\TestCase;

/**
 * Which upgrade steps remove data, told from their source.
 *
 * @aidlc-unit system-cli
 */
class PendingUpgradesTest extends TestCase
{
    /**
     * @param string $up
     * @param string $rest Other methods of the class.
     * @return bool
     */
    private function removes(string $up, string $rest = ''): bool
    {
        return PendingUpgrades::removesData('<?php return new class { public function up(): void { ' . $up . ' } public function down(): void { Schema::dropIfExists("x"); if (1) { DB::table("x")->delete(); } } ' . $rest . ' };');
    }

    public function test_dropping_or_deleting_counts_and_down_does_not(): void
    {
        $this->assertFalse($this->removes('Schema::create("x", fn ($t) => $t->id());'));
        $this->assertTrue($this->removes('$t->dropColumn("key");'));
        $this->assertTrue($this->removes('$s->dropIfExists("x");'));
        $this->assertTrue($this->removes('DB::table("x")->where("a", 1)->delete();'));
        $this->assertTrue($this->removes('DB::statement("ALTER TABLE x DROP COLUMN y");'));
        $this->assertFalse($this->removes('$t->dropIndex("x"); // ->delete()'));
    }

    public function test_a_helper_of_up_counts_even_after_down(): void
    {
        $this->assertTrue($this->removes('$this->clean();', 'private function clean(): void { DB::table("x")->truncate(); }'));
        $this->assertFalse($this->removes('$a = "{$b}";', 'private function other(): void { $c = fn () => 1; }'));
    }
}
