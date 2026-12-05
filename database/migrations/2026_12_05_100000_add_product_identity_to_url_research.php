<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('url_research', function (Blueprint $table): void {
            $table->json('product_identity')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('url_research', function (Blueprint $table): void {
            $table->dropColumn('product_identity');
        });
    }
};
