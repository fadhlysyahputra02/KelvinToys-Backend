<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->bigInteger('sellable_stock')->default(0)->after('selling_price_box');
            $table->decimal('latest_cost_piece', 15, 2)->nullable()->after('sellable_stock');
            $table->boolean('has_stock_history')->default(false)->after('latest_cost_piece')->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['has_stock_history']);
            $table->dropColumn(['sellable_stock', 'latest_cost_piece', 'has_stock_history']);
        });
    }
};
