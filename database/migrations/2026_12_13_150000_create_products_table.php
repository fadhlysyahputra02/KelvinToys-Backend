<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('item_code', 64)->unique();
            $table->string('name', 255)->index();
            $table->string('normalized_name', 255)->index();
            $table->unsignedInteger('pieces_per_box');
            $table->decimal('selling_price_piece', 15, 2);
            $table->decimal('selling_price_box', 15, 2);
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['is_active', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
