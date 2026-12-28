<?php

namespace Tests\Feature\Api\V1;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Migrasi gudang luar harus resumable: di MySQL dev OpenPort migrasi
 * ini gagal SQLSTATE 1553 saat drop index unik checklist yang masih
 * dipakai FK order_id, setelah semua langkah sebelumnya ter-commit
 * (DDL MySQL implicit-commit) tetapi migrasi belum tercatat.
 * Menjalankan up() lagi dari keadaan parsial maupun keadaan selesai
 * tidak boleh gagal atau menduplikasi backfill.
 */
class ExternalWarehouseMigrationResumableTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path(
            'migrations/2026_12_28_200000_add_external_warehouse_stock_locations.php'
        );
    }

    public function test_up_rerun_from_completed_state_is_noop(): void
    {
        $this->migration()->up();

        $this->assertTrue(Schema::hasIndex(
            'warehouse_checklists',
            'warehouse_checklists_order_idx'
        ));
        $this->assertTrue(Schema::hasIndex(
            'warehouse_checklists',
            'warehouse_checklists_order_location_unique'
        ));
        $this->assertFalse(Schema::hasIndex(
            'warehouse_checklists',
            'warehouse_checklists_order_unique'
        ));
    }

    public function test_up_resumes_from_partial_state_before_index_swap(): void
    {
        // Tiru keadaan parsial dev setelah kegagalan 1553: tabel/kolom/
        // backfill sudah jalan, index unik lama masih ada, unik
        // (order, lokasi) belum dibuat, FK riwayat belum dilonggarkan
        // tidak ditiru di sini (sudah set null), fokus swap index.
        Schema::table('warehouse_checklists', function (Blueprint $table) {
            $table->dropUnique('warehouse_checklists_order_location_unique');
        });
        Schema::table('warehouse_checklists', function (Blueprint $table) {
            $table->dropIndex('warehouse_checklists_order_idx');
        });
        Schema::table('warehouse_checklists', function (Blueprint $table) {
            $table->unique('order_id', 'warehouse_checklists_order_unique');
        });

        $this->migration()->up();

        $this->assertTrue(Schema::hasIndex(
            'warehouse_checklists',
            'warehouse_checklists_order_idx'
        ));
        $this->assertTrue(Schema::hasIndex(
            'warehouse_checklists',
            'warehouse_checklists_order_location_unique'
        ));
        $this->assertFalse(Schema::hasIndex(
            'warehouse_checklists',
            'warehouse_checklists_order_unique'
        ));
        $this->assertTrue(Schema::hasForeignKey(
            'warehouse_checklists',
            ['order_id']
        ));
    }
}
