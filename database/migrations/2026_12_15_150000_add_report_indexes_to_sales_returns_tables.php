<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_returns', function (Blueprint $table): void {
            $table->index('posted_at');
            $table->index('refund_status');
        });

        Schema::table('sales_return_refunds', function (Blueprint $table): void {
            $table->index('settled_at');
        });
    }

    public function down(): void
    {
        Schema::table('sales_return_refunds', function (Blueprint $table): void {
            $table->dropIndex(['settled_at']);
        });

        Schema::table('sales_returns', function (Blueprint $table): void {
            $table->dropIndex(['posted_at']);
            $table->dropIndex(['refund_status']);
        });
    }
};
