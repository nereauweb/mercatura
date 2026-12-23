<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Consents given on the storefront, one row each, never updated: who (the
 * account, or the address of a quotation sent without one), what, which
 * version of the text, when, from which address and form. `email_hash` and
 * `erased_at` are filled when the person's data are erased
 * (EraseCustomerData): what is left proves the consent to who can name the
 * address, and tells nothing to anyone else.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('consents')) {
            return;
        }
        Schema::create('consents', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('email')->nullable()->index();
            $t->char('email_hash', 64)->nullable()->index();
            $t->string('type', 16);
            $t->string('version', 32)->nullable();
            $t->string('source', 24);
            $t->string('ip', 45)->nullable();
            $t->timestamp('accepted_at')->useCurrent();
            $t->timestamp('erased_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consents');
    }
};
