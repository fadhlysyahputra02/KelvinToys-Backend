<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->constrained('users');
            $table->string('operation', 64);
            $table->string('idempotency_key', 128);
            $table->string('payload_hash', 64);
            $table->string('resource_type', 64);
            $table->unsignedBigInteger('resource_id');
            $table->unsignedBigInteger('receipt_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['actor_id', 'operation', 'idempotency_key'], 'idempotency_actor_op_key_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
