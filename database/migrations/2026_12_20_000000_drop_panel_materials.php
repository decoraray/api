<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Migration B of simplify-design-materials: parts name their MDF sheet stock item, so panel materials and the saved
 * mappings go. It refuses to run while a part still depends on them. There is no way back for the data but a backup.
 */
return new class extends Migration
{
    private const PARTS = ['product_parts', 'work_order_parts'];

    private const MAPPED = ['product_designs', 'work_orders'];

    public function up(): void
    {
        // Checked before anything is dropped: MySQL does not roll schema changes back.
        foreach (self::PARTS as $table) {
            $waiting = DB::table($table)->whereNull('stock_item_id')->whereNotNull('panel_material_id')->count();
            if ($waiting > 0) {
                throw new RuntimeException("{$waiting} rows in {$table} have a panel material but no sheet item. Give them a sheet, then migrate again.");
            }
        }

        foreach (self::PARTS as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('panel_material_id');
            });
        }

        foreach (self::MAPPED as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('panel_map');
            });
        }

        Schema::dropIfExists('panel_materials');
    }

    /**
     * Restores the shape, with the two original panel materials. What the columns held is not restored.
     * Each piece only if it is missing: an older migration's down() may have rebuilt a table with it.
     */
    public function down(): void
    {
        if (!Schema::hasTable('panel_materials')) {
            $this->createPanelMaterials();
        }

        foreach (self::PARTS as $name) {
            if (!Schema::hasColumn($name, 'panel_material_id')) {
                Schema::table($name, fn (Blueprint $table) => $table->foreignId('panel_material_id')->nullable()->constrained()->restrictOnDelete());
            }
        }

        foreach (self::MAPPED as $name) {
            if (!Schema::hasColumn($name, 'panel_map')) {
                Schema::table($name, fn (Blueprint $table) => $table->json('panel_map')->nullable());
            }
        }
    }

    private function createPanelMaterials(): void
    {
        Schema::create('panel_materials', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->decimal('thickness_mm', 5, 2);
            $table->unsignedInteger('sheet_length_mm')->default(3660);
            $table->unsignedInteger('sheet_width_mm')->default(1830);
            $table->unsignedTinyInteger('waste_percent')->default(20);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        $now = now();
        DB::table('panel_materials')->insert([
            ['name' => 'بدنه ۱۶ میل', 'thickness_mm' => 16, 'sheet_length_mm' => 3660, 'sheet_width_mm' => 1830, 'waste_percent' => 20, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'پشت‌بند ۳ میل', 'thickness_mm' => 3, 'sheet_length_mm' => 3660, 'sheet_width_mm' => 1830, 'waste_percent' => 10, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }
};
