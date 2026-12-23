<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who assigned a product to a category: the import (from the supplier's
 * category alias) or a person. The default is "manual", the origin the import
 * never touches: a row written by code that does not know the column is safe.
 *
 * Existing rows are "import" when they are what the current alias would give
 * (the category, or its parent), "manual" in every other case.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('category_product', 'origin')) {
            return;
        }
        Schema::table('category_product', function (Blueprint $t): void {
            $t->string('origin', 8)->default('manual')->after('position');
        });

        // The columns compared have different collations: the explicit one leaves the index of normalized_products usable.
        DB::statement(<<<'SQL'
            UPDATE category_product cp
            JOIN products p ON p.id = cp.product_id
            JOIN normalized_products np ON np.source_id = p.source_sku COLLATE utf8mb4_unicode_ci AND np.source = p.source COLLATE utf8mb4_unicode_ci
            JOIN categories_import_aliases a ON a.source COLLATE utf8mb4_unicode_ci = np.source
                AND a.parent_category_ref COLLATE utf8mb4_unicode_ci = np.parent_category
                AND a.category_ref COLLATE utf8mb4_unicode_ci = np.category
            JOIN categories c ON c.id = a.category_id AND c.deleted_at IS NULL
            SET cp.origin = 'import'
            WHERE cp.category_id = c.id OR cp.category_id = c.parent_id
            SQL);
    }

    public function down(): void
    {
        Schema::table('category_product', function (Blueprint $t): void {
            $t->dropColumn('origin');
        });
    }
};
