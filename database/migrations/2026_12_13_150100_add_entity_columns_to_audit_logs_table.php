<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('target_type', 64)->nullable()->after('target_id');
            $table->unsignedBigInteger('entity_id')->nullable()->after('target_type');
            $table->index(['target_type', 'entity_id'], 'audit_logs_target_entity_idx');
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex('audit_logs_target_entity_idx');
            $table->dropColumn(['target_type', 'entity_id']);
        });
    }
};
