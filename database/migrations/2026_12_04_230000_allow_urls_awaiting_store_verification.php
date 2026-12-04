<?php

use App\Models\Store;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('urls', fn (Blueprint $table) => $table->foreignIdFor(Store::class)->nullable()->change());
    }

    public function down(): void
    {
        if (DB::table('urls')->whereNull('store_id')->exists()) {
            throw new RuntimeException('Listings without a verified store must be resolved before rolling back.');
        }

        Schema::table('urls', fn (Blueprint $table) => $table->foreignIdFor(Store::class)->nullable(false)->change());
    }
};
