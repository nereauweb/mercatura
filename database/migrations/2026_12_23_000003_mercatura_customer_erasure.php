<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Erasing a customer keeps the orders without their account: orders.user_id
 * may be null, customers.erased_at marks a row reduced to the invoice data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t): void {
            $t->unsignedBigInteger('user_id')->nullable()->change();
        });
        if (! Schema::hasColumn('customers', 'erased_at')) {
            Schema::table('customers', function (Blueprint $t): void {
                $t->timestamp('erased_at')->nullable()->after('internal_notes');
            });
        }
    }

    public function down(): void
    {
        // orders.user_id stays nullable: orders of erased customers have none.
        Schema::table('customers', function (Blueprint $t): void {
            $t->dropColumn('erased_at');
        });
    }
};
