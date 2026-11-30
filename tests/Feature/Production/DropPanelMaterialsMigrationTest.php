<?php

namespace Tests\Feature\Production;

use App\Models\ProductDesign;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/** Not wrapped in a transaction: SQLite rebuilds tables to drop a foreign key. */
class DropPanelMaterialsMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private function migration()
    {
        return require database_path('migrations/2026_12_20_000000_drop_panel_materials.php');
    }

    private function part(int $designId, array $attributes): void
    {
        DB::table('product_parts')->insert($attributes + [
            'design_id' => $designId, 'position' => 0, 'name' => 'بغل', 'length_mm' => 500, 'width_mm' => 380, 'count' => 2,
            'edge_length' => 0, 'edge_width' => 0, 'grain_locked' => false, 'ops' => '[]', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function assertOldShape(bool $present): void
    {
        $this->assertSame($present, Schema::hasTable('panel_materials'));
        foreach (['product_parts', 'work_order_parts'] as $table) {
            $this->assertSame($present, Schema::hasColumn($table, 'panel_material_id'), $table);
        }
        foreach (['product_designs', 'work_orders'] as $table) {
            $this->assertSame($present, Schema::hasColumn($table, 'panel_map'), $table);
        }
    }

    public function test_panel_materials_are_gone_and_parts_keep_their_sheet()
    {
        $this->assertOldShape(false);
        $this->migration()->down();
        $this->assertOldShape(true);

        $design = ProductDesign::factory()->create();
        $sheet = \App\Models\StockItem::factory()->mdf()->create();
        $this->part($design->id, ['stock_item_id' => $sheet->id, 'panel_material_id' => DB::table('panel_materials')->value('id')]);

        $this->migration()->up();

        $this->assertOldShape(false);
        $this->assertSame([$sheet->id], $design->parts()->pluck('stock_item_id')->all());
    }

    public function test_it_refuses_while_a_part_has_no_sheet_and_drops_nothing()
    {
        $this->migration()->down();
        $design = ProductDesign::factory()->create();
        $this->part($design->id, ['stock_item_id' => null, 'panel_material_id' => DB::table('panel_materials')->value('id')]);

        try {
            $this->migration()->up();
            $this->fail('The migration dropped data a part still needs.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('product_parts', $e->getMessage());
        }

        $this->assertOldShape(true);
        DB::table('product_parts')->delete();
    }
}
