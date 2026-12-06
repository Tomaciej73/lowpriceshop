<?php

use App\Services\Helpers\CurrencyHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->string('notify_price_currency', 3)->nullable();
            $table->string('price_range_currency', 3)->nullable();
        });

        // Existing thresholds were interpreted in the app's base currency.
        $base = strtoupper(CurrencyHelper::getCurrency());
        DB::table('products')->whereNotNull('notify_price')->update(['notify_price_currency' => $base]);
        DB::table('products')->whereNotNull('ignore_price_below')->orWhereNotNull('ignore_price_above')
            ->update(['price_range_currency' => $base]);
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['notify_price_currency', 'price_range_currency']);
        });
    }
};
