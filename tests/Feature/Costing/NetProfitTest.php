<?php

namespace Tests\Feature\Costing;

use App\Models\Expense;
use App\Models\OrderCost;
use App\Models\User;

class NetProfitTest extends CostingTestCase
{
    private const URL = '/api/v1/admin/reports/order-profit?from=2026-11-01&to=2026-11-30';

    private function delivered(int $revenue, int $cost, string $channel = 'instagram'): void
    {
        $order = $this->costedOrder($revenue, [['میز', $revenue, 1]], ['channel' => $channel]);
        OrderCost::create(['order_id' => $order->id, 'category' => 'labor', 'amount' => $cost]);
        $this->deliver($order, '2026-11-05 09:00:00');
    }

    private function expense(string $date, int $amount): void
    {
        Expense::create(['spent_on' => $date, 'category' => 'rent', 'amount' => $amount, 'created_by' => User::factory()->create()->id]);
    }

    public function test_the_owner_sees_expenses_and_net_profit()
    {
        $this->delivered(130_000_000, 10_000_000);   // profit 120,000,000 (no materials)
        $this->expense('2026-11-10', 40_000_000);
        $this->expense('2026-11-20', 12_000_000);
        $this->expense('2026-10-20', 5_000_000);       // outside the period

        $this->getJson(self::URL, $this->header('SuperAdmin'))->assertStatus(200)
            ->assertJsonPath('totals.profit', 120_000_000)
            ->assertJsonPath('totals.expenses', 52_000_000)
            ->assertJsonPath('totals.net_profit', 68_000_000)
            ->assertJsonPath('totals.expenses_unfiltered', false);
    }

    public function test_a_loss_after_expenses_is_negative()
    {
        $this->delivered(10_000_000, 2_000_000);
        $this->expense('2026-11-10', 20_000_000);

        $this->getJson(self::URL, $this->header('Accounting'))->assertJsonPath('totals.net_profit', -12_000_000);
    }

    public function test_purchasing_gets_neither_field()
    {
        $this->delivered(10_000_000, 2_000_000);
        $this->expense('2026-11-10', 1_000_000);

        $totals = $this->getJson(self::URL, $this->header('Purchasing'))->assertStatus(200)->json('totals');

        $this->assertArrayNotHasKey('expenses', $totals);
        $this->assertArrayNotHasKey('net_profit', $totals);
        $this->assertArrayNotHasKey('expenses_unfiltered', $totals);
    }

    public function test_a_channel_filter_leaves_expenses_whole_and_says_so()
    {
        $this->delivered(10_000_000, 0, 'instagram');
        $this->delivered(5_000_000, 0, 'website');
        $this->expense('2026-11-10', 3_000_000);

        $this->getJson(self::URL . '&channel=website', $this->header('SuperAdmin'))->assertStatus(200)
            ->assertJsonPath('totals.profit', 5_000_000)
            ->assertJsonPath('totals.expenses', 3_000_000)
            ->assertJsonPath('totals.net_profit', 2_000_000)
            ->assertJsonPath('totals.expenses_unfiltered', true);
    }
}
