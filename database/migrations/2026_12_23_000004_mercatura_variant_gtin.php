<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The article's GTIN (EAN/UPC), from the supplier's feed: only codes with a right check digit get here (App\Support\Gtin). */
return new class extends Migration
{
    private const TABLES = ['normalized_products_variants' => 'source_id', 'products_variants' => 'source_sku'];

    public function up(): void
    {
        foreach (self::TABLES as $table => $after) {
            if (! Schema::hasColumn($table, 'gtin')) {
                Schema::table($table, function (Blueprint $t) use ($after): void {
                    $t->string('gtin', 14)->nullable()->after($after);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::TABLES) as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->dropColumn('gtin');
            });
        }
    }
};
