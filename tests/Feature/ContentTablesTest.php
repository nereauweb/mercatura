<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\ContentTables;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** config/content_tables.php: what a copy of an installation takes with its rows, and what it takes empty. */
final class ContentTablesTest extends TestCase
{
    public function test_every_table_of_the_schema_is_declared(): void
    {
        $this->assertSame([], ContentTables::plan()['undeclared'], 'New table: does it hold personal data? Declare it in config/content_tables.php (structure_only if so).');
    }

    /** Independent of the lists: a column that looks like a person's must not be in a table copied with its rows. */
    public function test_no_copied_table_has_a_column_about_people(): void
    {
        $suspects = [];
        foreach (ContentTables::plan()['tables'] as $table => $rows) {
            if ($rows === false || str_starts_with($table, 'raw_')) {
                continue;
            }
            foreach (Schema::getColumnListing($table) as $column) {
                if (preg_match('/email|phone|surname|address|password|token|customer|user_id|(^|_)ip($|_)|tax_code|vat_code|_by$/i', $column)) {
                    $suspects[] = "{$table}.{$column}";
                }
            }
        }
        $this->assertSame([], $suspects);
    }

    public function test_people_are_left_out_and_media_are_filtered(): void
    {
        Artisan::call('mercatura:content-tables');
        $lines = explode("\n", trim(Artisan::output()));

        foreach (['users', 'customers', 'customer_addresses', 'orders', 'order_items', 'quotations', 'messages', 'personal_access_tokens', 'password_reset_tokens', 'jobs', 'failed_jobs'] as $table) {
            $this->assertContains("structure\t{$table}", $lines);
        }
        $this->assertContains("copy\tproducts", $lines);
        $this->assertContains("filter\tmedia\tmodel_type IN ('App\\\\Models\\\\ProductVariant')", $lines);
        // The condition is valid SQL and selects product images only.
        DB::table('media')->whereRaw("model_type IN ('App\\\\Models\\\\ProductVariant')")->count();
    }

    public function test_an_undeclared_table_stops_the_copy(): void
    {
        config(['content_tables.structure_only' => array_values(array_diff((array) config('content_tables.structure_only'), ['messages']))]);

        $this->artisan('mercatura:content-tables')->assertFailed()->doesntExpectOutputToContain('products');
    }
}
