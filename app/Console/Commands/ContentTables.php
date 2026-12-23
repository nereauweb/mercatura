<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Tells a copy script what to do with each table of this database, from
 * config/content_tables.php: one line per table, tab separated,
 * `copy <table>`, `structure <table>` or `filter <table> <condition>`.
 * Fails, printing no list at all, when a table is not declared.
 */
final class ContentTables extends Command
{
    protected $signature = 'mercatura:content-tables';

    protected $description = 'List the tables a content copy takes with their rows, and those it takes empty because they hold personal data';

    public function handle(): int
    {
        $plan = self::plan();
        if ($plan['undeclared'] !== []) {
            $this->getOutput()->getErrorStyle()->writeln('Tables missing from config/content_tables.php, nothing can be copied: '.implode(', ', $plan['undeclared']));

            return self::FAILURE;
        }
        foreach ($plan['tables'] as $table => $condition) {
            $this->output->writeln(match ($condition) {
                true => "copy\t{$table}",
                false => "structure\t{$table}",
                default => "filter\t{$table}\t{$condition}",
            });
        }

        return self::SUCCESS;
    }

    /**
     * @return array{tables: array<string, bool|string>, undeclared: list<string>} table => true (rows), false (structure) or the SQL condition of the rows
     */
    public static function plan(): array
    {
        $tables = [];
        $undeclared = [];
        foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false) as $table) {
            $filter = config('content_tables.filtered.'.$table);
            // Personal data wins over a broad pattern of the copied ones.
            if (Str::is((array) config('content_tables.structure_only'), $table)) {
                $tables[$table] = false;
            } elseif (is_array($filter)) {
                $tables[$table] = implode(' AND ', array_map(
                    static fn (string $column, array $values): string => $column.' IN ('.implode(', ', array_map(static fn (string $v): string => "'".addslashes($v)."'", $values)).')',
                    array_keys($filter), $filter,
                ));
            } elseif (Str::is((array) config('content_tables.copied'), $table)) {
                $tables[$table] = true;
            } else {
                $undeclared[] = $table;
            }
        }

        return ['tables' => $tables, 'undeclared' => $undeclared];
    }
}
