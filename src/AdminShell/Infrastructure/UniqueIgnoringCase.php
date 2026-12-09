<?php

namespace GP247\Core\AdminShell\Infrastructure;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;

/**
 * Unique check that ignores letter case whatever the column collation is: "Admin" and
 * "admin" are the same username, email or slug. The value is still stored as typed.
 *
 * WHY not Rule::unique(): it compares with the column collation, which is
 * case-insensitive only on the default MySQL / MariaDB collations.
 *
 * @aidlc-unit rbac
 * @aidlc-story US-RBAC-003
 * @aidlc-adr admin-shell-rbac_rbac-management-administrator-only
 */
final class UniqueIgnoringCase implements ValidationRule
{
    /**
     * @param string          $table     Table to search.
     * @param string          $column    Column holding the value.
     * @param string|int|null $ignoreId  Id of the record being edited (not a duplicate of itself).
     * @param string|null     $connection Database connection of the table.
     */
    public function __construct(
        private readonly string $table,
        private readonly string $column,
        private readonly string|int|null $ignoreId = null,
        private readonly ?string $connection = null,
    ) {
    }

    /**
     * @param string  $attribute
     * @param mixed   $value
     * @param Closure $fail
     * @return void
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value) || $value === '') {
            return;
        }

        $query = DB::connection($this->connection)->table($this->table)
            ->whereRaw('LOWER(' . $this->quote($this->column) . ') = ?', [mb_strtolower($value)]);
        if ($this->ignoreId !== null && $this->ignoreId !== '') {
            $query->where('id', '!=', $this->ignoreId);
        }

        if ($query->exists()) {
            $fail('validation.unique')->translate();
        }
    }

    /**
     * @param string $identifier Column name given by the calling code (never user input).
     * @return string The identifier quoted by the connection grammar.
     */
    private function quote(string $identifier): string
    {
        return DB::connection($this->connection)->getQueryGrammar()->wrap($identifier);
    }
}
