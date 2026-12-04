<?php

namespace Tests\Feature\Accounting;

use Spatie\Permission\Models\Role;
use Tests\Feature\Inventory\InventoryTestCase;

class AccountingPermissionsTest extends InventoryTestCase
{
    public function test_accounting_may_enter_expenses_stock_and_purchase_requests()
    {
        $accounting = Role::findByName('Accounting');

        foreach (['expenses.manage', 'inventory.manage', 'purchasing.request', 'finance.view', 'costs.view'] as $permission) {
            $this->assertTrue($accounting->hasPermissionTo($permission), "Accounting lacks {$permission}");
        }
        $this->assertFalse($accounting->hasPermissionTo('purchasing.manage'));
    }

    public function test_nobody_else_may_enter_expenses()
    {
        foreach (['Sales', 'Technic', 'Catalog', 'Warehouse', 'Purchasing', 'Admin'] as $name) {
            $this->assertFalse(Role::findByName($name)->hasPermissionTo('expenses.manage'), "{$name} has expenses.manage");
        }
    }

    public function test_purchasing_cannot_record_an_expense()
    {
        $this->postJson('/api/v1/admin/expenses', ['spent_on' => '2026-11-01', 'category' => 'rent', 'amount' => 1000], $this->header('Purchasing'))->assertStatus(403);
    }
}
