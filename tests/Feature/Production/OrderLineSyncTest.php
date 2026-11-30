<?php

namespace Tests\Feature\Production;

use App\Enums\ProductionStage;
use App\Enums\WorkOrderState;
use App\Models\BomLine;
use App\Models\Order;
use App\Models\ProductDesign;
use App\Models\WorkOrder;
use Tests\Feature\Concerns\CreatesStaffOrders;

class OrderLineSyncTest extends MaterialTestCase
{
    use CreatesStaffOrders;

    /** A confirmed order of 2 units whose design takes 3 hinges each. @return array{Order, WorkOrder, \App\Models\StockItem} */
    private function orderWithPlan(): array
    {
        $hinge = $this->stock(20);
        $this->bom($this->variation()->product, [[$hinge, 3]]);
        $order = $this->staffOrder();

        return [$order, $order->workOrders()->sole(), $hinge];
    }

    public function test_an_added_line_gets_a_waiting_work_order()
    {
        [$order, $first] = $this->orderWithPlan();
        $lines = $this->currentLines($order);
        $lines[] = ['title' => 'قاب آینه', 'quantity' => 1, 'unit_price' => 500000];

        $this->putLines($order, $lines)->assertOk();

        $workOrders = $order->workOrders()->get();
        $this->assertSame(['waiting', 'waiting'], $workOrders->map(fn ($w) => $w->state->value)->all());
        $this->assertSame([$first->number, "WO-{$order->id}-2"], $workOrders->pluck('number')->all());
    }

    public function test_removing_a_line_frees_its_reserved_stock()
    {
        [$order, $workOrder, $hinge] = $this->orderWithPlan();
        $this->materials()->reserve($workOrder);
        $this->assertEquals(14.0, $hinge->fresh()->available);

        $this->putLines($order, [['title' => 'قاب آینه', 'quantity' => 1, 'unit_price' => 5000000]])->assertOk();

        $this->assertNull(WorkOrder::find($workOrder->id));
        $this->assertEquals(20.0, $hinge->fresh()->available);
        $this->assertSame(['قاب آینه'], $order->workOrders()->pluck('title')->all());
    }

    public function test_numbers_stay_unique_after_a_middle_line_is_replaced()
    {
        $order = $this->staffOrder(['lines' => [
            ['title' => 'الف', 'quantity' => 1, 'unit_price' => 1000],
            ['title' => 'ب', 'quantity' => 1, 'unit_price' => 1000],
            ['title' => 'پ', 'quantity' => 1, 'unit_price' => 1000],
        ]]);
        $lines = $this->currentLines($order);
        $this->putLines($order, [$lines[1], $lines[2]])->assertOk();
        $this->putLines($order, [...$this->currentLines($order), ['title' => 'ت', 'quantity' => 1, 'unit_price' => 1000]])->assertOk();

        $this->assertSame(
            ["WO-{$order->id}-2", "WO-{$order->id}-3", "WO-{$order->id}-4"],
            $order->workOrders()->pluck('number')->all(),
        );
    }

    public function test_a_new_quantity_rebuilds_the_plan_and_releases_the_reservation()
    {
        [$order, $workOrder, $hinge] = $this->orderWithPlan();
        $this->materials()->reserve($workOrder);
        $lines = $this->currentLines($order);
        $lines[0]['quantity'] = 3;

        $this->putLines($order, $lines)->assertOk()->assertJsonCount(1, 'rebuilt_lines');

        $workOrder->refresh();
        $this->assertSame(3, (int) $workOrder->quantity);
        $this->assertEquals([[9.0, 0.0]], $workOrder->materials->map(fn ($m) => [$m->planned_quantity, $m->reserved_quantity])->all());
        $this->assertEquals(20.0, $hinge->fresh()->available);
    }

    public function test_a_text_change_keeps_the_plan_and_the_reservation()
    {
        [$order, $workOrder, $hinge] = $this->orderWithPlan();
        $this->materials()->reserve($workOrder);
        $materialId = $workOrder->materials()->sole()->id;
        $lines = $this->currentLines($order);
        $lines[0] = array_merge($lines[0], ['title' => 'میز جدید', 'dimensions' => '90x40', 'color' => 'مشکی', 'description' => 'بدون کشو', 'unit_price' => 1200000]);

        $this->putLines($order, $lines)->assertOk()->assertJsonCount(0, 'rebuilt_lines');

        $workOrder->refresh();
        $this->assertSame(['میز جدید', '90x40', 'مشکی', 'بدون کشو'], [$workOrder->title, $workOrder->dimensions, $workOrder->color, $workOrder->description]);
        $this->assertSame($materialId, $workOrder->materials()->sole()->id);
        $this->assertEquals(14.0, $hinge->fresh()->available);
    }

    public function test_a_customised_work_order_blocks_a_plan_change_but_not_a_text_change()
    {
        [$order, $workOrder, $hinge] = $this->orderWithPlan();
        $this->materials()->replacePlan($workOrder, [['stock_item_id' => $hinge->id, 'quantity' => 11]], true);
        $lines = $this->currentLines($order);

        $text = $lines;
        $text[0]['description'] = 'لبه گرد';
        $this->putLines($order, $text)->assertOk();

        $more = $text;
        $more[0]['quantity'] = 3;
        $this->putLines($order, $more)->assertStatus(422)->assertJsonValidationErrors('lines.0.quantity');

        $this->assertSame(2, (int) $order->items()->sole()->quantity);
        $this->assertSame(2100000, (int) $order->fresh()->total);
        $this->assertEquals(11.0, $workOrder->materials()->sole()->planned_quantity);
        $this->assertSame('لبه گرد', $workOrder->fresh()->description);
    }

    public function test_a_rebuild_keeps_the_design_the_workshop_switched_to()
    {
        [$order, $workOrder, $hinge] = $this->orderWithPlan();
        $small = ProductDesign::factory()->create(['product_id' => $this->variation()->product_id, 'name' => 'کوچک']);
        BomLine::create(['design_id' => $small->id, 'stock_item_id' => $hinge->id, 'quantity' => 1]);
        app(\App\Services\Production\WorkOrderDesignService::class)->switchDesign($workOrder, $small);
        $lines = $this->currentLines($order);
        $lines[0]['quantity'] = 5;

        $this->putLines($order, $lines)->assertOk();

        $this->assertSame('کوچک', $workOrder->fresh()->design_name);
        $this->assertEquals(5.0, $workOrder->materials()->sole()->planned_quantity);
    }

    public function test_choosing_another_design_on_the_line_rebuilds_from_it()
    {
        [$order, $workOrder, $hinge] = $this->orderWithPlan();
        $small = ProductDesign::factory()->create(['product_id' => $this->variation()->product_id, 'name' => 'کوچک']);
        BomLine::create(['design_id' => $small->id, 'stock_item_id' => $hinge->id, 'quantity' => 1]);
        $lines = $this->currentLines($order);
        $lines[0]['design_id'] = $small->id;

        $this->putLines($order, $lines)->assertOk();

        $this->assertSame('کوچک', $workOrder->fresh()->design_name);
        $this->assertEquals(2.0, $workOrder->materials()->sole()->planned_quantity);
    }

    public function test_started_production_locks_the_lines()
    {
        [$order, $workOrder] = $this->orderWithPlan();
        $this->service()->moveToStage($workOrder, ProductionStage::CUTTING, null);
        $lines = $this->currentLines($order);
        $lines[0]['quantity'] = 3;

        $this->putLines($order, $lines)->assertStatus(422)->assertJsonValidationErrors('order');

        $this->assertSame(2, (int) $order->items()->sole()->quantity);
        $this->assertSame(WorkOrderState::IN_PROGRESS, $workOrder->fresh()->state);
    }

    public function test_used_material_on_a_waiting_work_order_locks_the_lines()
    {
        [$order, $workOrder] = $this->orderWithPlan();
        $this->materials()->consume($workOrder->materials()->sole(), 0, 1, null);

        $this->putLines($order, $this->currentLines($order))->assertStatus(422)->assertJsonValidationErrors('order');
    }
}
