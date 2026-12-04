<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('url_research', function (Blueprint $table): void {
            $table->boolean('verified_offer')->default(false)->index();
            $table->string('availability', 32)->nullable();
            $table->string('price_currency', 3)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->unsignedSmallInteger('verification_version')->default(0);
            $table->string('verification_reason', 64)->nullable();
            $table->json('product_identifiers')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('url_research', fn (Blueprint $table) => $table->dropColumn([
            'verified_offer', 'availability', 'price_currency', 'verified_at', 'verification_version', 'verification_reason', 'product_identifiers',
        ]));
    }
};
