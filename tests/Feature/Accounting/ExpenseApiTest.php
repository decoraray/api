<?php

namespace Tests\Feature\Accounting;

use App\Models\Expense;
use App\Models\User;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Inventory\InventoryTestCase;

class ExpenseApiTest extends InventoryTestCase
{
    private const URL = '/api/v1/admin/expenses';

    private function expense(string $date, string $category, int $amount, string $note = null): Expense
    {
        return Expense::create(['spent_on' => $date, 'category' => $category, 'amount' => $amount, 'note' => $note, 'created_by' => User::factory()->create()->id]);
    }

    public function test_the_accountant_records_rent_with_themselves_as_author()
    {
        $accountant = $this->staff('Accounting');

        $r = $this->postJson(self::URL, ['spent_on' => '2026-11-22', 'category' => 'rent', 'amount' => 40_000_000, 'note' => 'آذر'], $this->header($accountant))
            ->assertStatus(201)
            ->assertJsonPath('data.category', 'rent')
            ->assertJsonPath('data.category_label', 'اجاره')
            ->assertJsonPath('data.amount', 40_000_000)
            ->assertJsonPath('data.created_by.id', $accountant->id);

        $this->assertDatabaseHas('expenses', ['id' => $r->json('data.id'), 'spent_on' => '2026-11-22', 'created_by' => $accountant->id]);
    }

    public function test_bad_input_is_refused()
    {
        $headers = $this->header('Accounting');
        $ok = ['spent_on' => '2026-11-22', 'category' => 'rent', 'amount' => 1000];

        $this->postJson(self::URL, ['amount' => 0] + $ok, $headers)->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->postJson(self::URL, ['spent_on' => Carbon::tomorrow()->format('Y-m-d')] + $ok, $headers)->assertStatus(422)->assertJsonValidationErrors('spent_on');
        $this->postJson(self::URL, ['category' => 'bribes'] + $ok, $headers)->assertStatus(422)->assertJsonValidationErrors('category');
        $this->postJson(self::URL, ['note' => str_repeat('ا', 501)] + $ok, $headers)->assertStatus(422)->assertJsonValidationErrors('note');
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_correcting_an_amount_is_audited_with_old_and_new_values()
    {
        $expense = $this->expense('2026-11-05', 'utilities', 4_000_000);

        $this->putJson(self::URL . "/{$expense->id}", ['spent_on' => '2026-11-05', 'category' => 'utilities', 'amount' => 4_500_000], $this->header('Accounting'))
            ->assertStatus(200)->assertJsonPath('data.amount', 4_500_000);

        $log = Activity::where('subject_type', Expense::class)->where('subject_id', $expense->id)->where('event', 'updated')->latest('id')->first();
        $this->assertEquals([4_000_000, 4_500_000], [$log->properties['old']['amount'], $log->properties['attributes']['amount']]);
    }

    public function test_deleting_keeps_the_old_values_in_the_audit_log()
    {
        $expense = $this->expense('2026-11-05', 'rent', 9_000_000);

        $this->deleteJson(self::URL . "/{$expense->id}", [], $this->header('Accounting'))->assertStatus(200);

        $this->assertDatabaseMissing('expenses', ['id' => $expense->id]);
        $log = Activity::where('subject_type', Expense::class)->where('subject_id', $expense->id)->where('event', 'deleted')->first();
        $this->assertNotNull($log);
    }

    public function test_month_totals_cover_the_whole_month_not_just_the_page()
    {
        // آذر ۱۴۰۵ = 2026-11-22 .. 2026-12-21
        $this->expense('2026-11-22', 'rent', 40_000_000);
        $this->expense('2026-12-01', 'utilities', 12_000_000);
        $this->expense('2026-10-30', 'rent', 99_000_000);  // آبان
        foreach (range(1, 45) as $i) {
            $this->expense('2026-12-02', 'other', 1_000);
        }

        $first = $this->getJson(self::URL . '?jalali_year=1405&jalali_month=9', $this->header('SuperAdmin'))->assertStatus(200);
        $second = $this->getJson(self::URL . '?jalali_year=1405&jalali_month=9&page=2', $this->header('SuperAdmin'))->assertStatus(200);

        $this->assertSame(47, $first->json('meta.total'));
        $this->assertCount(40, $first->json('data'));
        $this->assertSame(52_045_000, $first->json('totals.total'));
        $this->assertSame($first->json('totals'), $second->json('totals'));
        $this->assertSame(
            [['category' => 'rent', 'label' => 'اجاره', 'total' => 40_000_000], ['category' => 'utilities', 'label' => 'قبوض', 'total' => 12_000_000], ['category' => 'other', 'label' => 'سایر', 'total' => 45_000]],
            $first->json('totals.by_category'),
        );
        // newest first
        $this->assertSame('2026-12-02', $first->json('data.0.spent_on'));
    }

    public function test_filters_by_category_and_range_and_needs_a_period()
    {
        $this->expense('2026-11-22', 'rent', 40_000_000);
        $this->expense('2026-11-23', 'utilities', 12_000_000);
        $headers = $this->header('SuperAdmin');

        $r = $this->getJson(self::URL . '?from=2026-11-22&to=2026-11-22', $headers)->assertStatus(200);
        $this->assertSame(40_000_000, $r->json('totals.total'));

        $r = $this->getJson(self::URL . '?from=2026-11-01&to=2026-11-30&category=utilities', $headers)->assertStatus(200);
        $this->assertSame([12_000_000], array_column($r->json('data'), 'amount'));

        $this->getJson(self::URL, $headers)->assertStatus(422);
    }

    public function test_only_finance_view_reads_and_only_expenses_manage_writes()
    {
        $expense = $this->expense('2026-11-22', 'rent', 1000);
        $body = ['spent_on' => '2026-11-22', 'category' => 'rent', 'amount' => 1000];
        $q = '?from=2026-11-01&to=2026-11-30';

        foreach (['Sales', 'Technic', 'Catalog', 'Warehouse', 'Purchasing'] as $role) {
            $headers = $this->header($role);
            $this->getJson(self::URL . $q, $headers)->assertStatus(403);
            $this->getJson(self::URL . '/export' . $q, $headers)->assertStatus(403);
            $this->postJson(self::URL, $body, $headers)->assertStatus(403);
            $this->putJson(self::URL . "/{$expense->id}", $body, $headers)->assertStatus(403);
            $this->deleteJson(self::URL . "/{$expense->id}", [], $headers)->assertStatus(403);
        }
        $this->assertDatabaseCount('expenses', 1);

        // The owner's read-only view: finance.view without expenses.manage.
        $reader = $this->staff('Technic', ['finance.view']);
        $this->getJson(self::URL . $q, $this->header($reader))->assertStatus(200);
        $this->postJson(self::URL, $body, $this->header($reader))->assertStatus(403);
    }

    public function test_the_csv_has_one_row_per_expense_with_a_jalali_date()
    {
        $this->expense('2026-11-22', 'rent', 40_000_000, 'آذر');
        $this->expense('2026-10-01', 'rent', 1);

        $csv = $this->get(self::URL . '/export?jalali_year=1405&jalali_month=9', $this->header('Accounting'))->assertStatus(200)->streamedContent();
        $lines = array_values(array_filter(explode("\n", str_replace("\r", '', ltrim($csv, "\xEF\xBB\xBF")))));

        $this->assertCount(2, $lines);
        $this->assertStringContainsString('1405/09/01', $lines[1]);
        $this->assertStringContainsString('اجاره', $lines[1]);
        $this->assertStringContainsString('40000000', $lines[1]);
    }
}
