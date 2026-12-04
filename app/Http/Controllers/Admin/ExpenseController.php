<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ExpenseCategory;
use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Services\Reports\DeliveredOrders;
use App\Support\CsvDownload;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Business expenses outside material purchases and order costs: read with finance.view, written with expenses.manage. */
class ExpenseController extends Controller
{
    public function index(Request $request)
    {
        [$from, $to] = DeliveredOrders::period($request);
        $category = $this->category($request);
        $query = $this->query($from, $to, $category);

        // Totals cover every expense matching the filters, not only the current page.
        $byCategory = (clone $query)->selectRaw('category, sum(amount) as total')->groupBy('category')->pluck('total', 'category');
        $page = $query->with('creator:id,name')->latest('spent_on')->latest('id')->paginate(40);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Expense $e) => $this->present($e))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'period' => ['from' => $from, 'to' => $to],
            'totals' => [
                'total' => (int) $byCategory->sum(),
                'by_category' => collect(ExpenseCategory::cases())
                    ->filter(fn (ExpenseCategory $c) => $byCategory->has($c->value))
                    ->map(fn (ExpenseCategory $c) => ['category' => $c->value, 'label' => $c->label(), 'total' => (int) $byCategory[$c->value]])
                    ->sortByDesc('total')->values(),
            ],
            'categories' => ExpenseCategory::values(),
        ]);
    }

    public function export(Request $request)
    {
        [$from, $to] = DeliveredOrders::period($request);
        $rows = $this->query($from, $to, $this->category($request))->with('creator:id,name')->latest('spent_on')->latest('id')->get();

        return CsvDownload::make("expenses-{$from}-{$to}.csv", ['تاریخ', 'دسته', 'مبلغ (تومان)', 'یادداشت', 'ثبت‌کننده'], $rows->map(fn (Expense $e) => [
            CsvDownload::jalali($e->spent_on->format('Y-m-d')), $e->category->label(), $e->amount, $e->note ?? '', $e->creator?->name ?? '',
        ]));
    }

    public function store(Request $request)
    {
        $expense = Expense::create($this->validated($request) + ['created_by' => $request->user()->id]);

        return response()->json(['data' => $this->present($expense->load('creator:id,name'))], 201);
    }

    public function update(Request $request, Expense $expense)
    {
        $expense->update($this->validated($request));

        return response()->json(['data' => $this->present($expense->load('creator:id,name'))]);
    }

    public function destroy(Expense $expense)
    {
        $expense->delete();

        return response()->json(['message' => 'deleted']);
    }

    private function query(string $from, string $to, ?string $category)
    {
        return Expense::query()->whereBetween('spent_on', [$from, $to])->when($category, fn ($q) => $q->where('category', $category));
    }

    private function category(Request $request): ?string
    {
        return $request->validate(['category' => ['nullable', Rule::in(array_column(ExpenseCategory::cases(), 'value'))]])['category'] ?? null;
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'spent_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'category' => ['required', Rule::in(array_column(ExpenseCategory::cases(), 'value'))],
            'amount' => ['required', 'integer', 'gt:0', 'max:999999999999'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'spent_on.required' => 'تاریخ هزینه را وارد کنید.',
            'spent_on.before_or_equal' => 'تاریخ هزینه نمی‌تواند در آینده باشد.',
            'amount.required' => 'مبلغ را وارد کنید.',
            'amount.gt' => 'مبلغ باید بیشتر از صفر باشد.',
        ]);
    }

    private function present(Expense $e): array
    {
        return [
            'id' => $e->id,
            'spent_on' => $e->spent_on->format('Y-m-d'),
            'category' => $e->category->value,
            'category_label' => $e->category->label(),
            'amount' => $e->amount,
            'note' => $e->note,
            'created_by' => $e->creator ? ['id' => $e->creator->id, 'name' => $e->creator->name] : null,
        ];
    }
}
