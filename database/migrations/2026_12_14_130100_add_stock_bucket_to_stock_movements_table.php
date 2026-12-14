<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->string('stock_bucket', 24)->default('sellable')->after('product_id')->index();
            $table->string('pair_group_id', 64)->nullable()->after('reference_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex(['stock_bucket']);
            $table->dropIndex(['pair_group_id']);
            $table->dropColumn(['stock_bucket', 'pair_group_id']);
        });
    }
};
