<?php

namespace GP247\Core\Support\Update;

/**
 * Upgrade steps (migrations of the packages' upgrade/ folders) that gp247:update would run on
 * this site, and which of them remove data. Reads files and the `migrations` table only.
 *
 * WHY by source: a migration cannot be asked what it does without running it. A step counts as
 * removing data when its code, down() aside, drops a table or a column or deletes rows; a step
 * may also say it in its class comment ("Data removed: …"). It is a warning, not a proof.
 *
 * @aidlc-unit system-cli
 * @aidlc-story US-CLI-update-check-preview
 */
final class PendingUpgrades
{
    private const REMOVES = '/->\s*(dropColumns?|dropIfExists|drop|truncate|delete|forceDelete)\s*\(|\b(DROP\s+(TABLE|COLUMN)|TRUNCATE\s+TABLE|DELETE\s+FROM)\b/i';

    /**
     * @param array<string, string> $dirs Package name => absolute path of its upgrade/ folder.
     */
    public function __construct(private readonly array $dirs)
    {
    }

    /**
     * @return list<array{package: string, name: string, removes_data: bool, note: string}> In run order per package.
     */
    public function all(): array
    {
        $migrator = app('migrator');
        // WHY the default connection: `migrate --path` in gp247:*-update records its rows there.
        $repository = $migrator->getRepository();
        $repository->setSource(null);
        $ran = $repository->repositoryExists() ? array_flip($repository->getRan()) : [];
        $steps = [];
        foreach ($this->dirs as $package => $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            foreach ($migrator->getMigrationFiles([$dir]) as $name => $file) {
                if (isset($ran[$name])) {
                    continue;
                }
                $source = (string) @file_get_contents($file);
                $note = preg_match('/^\s*\*\s*Data removed:\s*(.+)$/mi', $source, $found) ? trim($found[1]) : '';
                $steps[] = [
                    'package' => $package,
                    'name' => (string) $name,
                    'removes_data' => $note !== '' || self::removesData($source),
                    'note' => $note,
                ];
            }
        }

        return $steps;
    }

    /**
     * @param string $source PHP source of a migration.
     * @return bool Whether anything but its down() drops or deletes.
     */
    public static function removesData(string $source): bool
    {
        $code = '';
        $skipFrom = null;
        $depth = 0;
        $tokens = token_get_all($source);
        foreach ($tokens as $i => $token) {
            $text = is_array($token) ? $token[1] : $token;
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if ($skipFrom === null && is_array($token) && $token[0] === T_FUNCTION && self::nextName($tokens, $i) === 'down') {
                $skipFrom = $depth;
            }
            $opens = $text === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true));
            if ($opens) {
                $depth++;
            }
            if ($skipFrom === null) {
                $code .= $text;
            }
            if ($text === '}') {
                $depth--;
                if ($skipFrom !== null && $depth === $skipFrom) {
                    $skipFrom = null;
                }
            }
        }

        return preg_match(self::REMOVES, $code) === 1;
    }

    /**
     * @param array<int, mixed> $tokens
     * @param int               $at Index of the `function` keyword.
     * @return string Name of the function declared there, '' for a closure.
     */
    private static function nextName(array $tokens, int $at): string
    {
        for ($i = $at + 1; isset($tokens[$i]); $i++) {
            if (is_array($tokens[$i]) && $tokens[$i][0] === T_WHITESPACE) {
                continue;
            }

            return is_array($tokens[$i]) && $tokens[$i][0] === T_STRING ? strtolower($tokens[$i][1]) : '';
        }

        return '';
    }
}
