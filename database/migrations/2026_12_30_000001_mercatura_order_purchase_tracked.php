<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When the order's `purchase` event went to the tag container: one per order (App\Support\Tracking\PageEvents). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'purchase_tracked_at')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->timestamp('purchase_tracked_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('purchase_tracked_at');
        });
    }
};
