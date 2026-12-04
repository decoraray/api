<?php

namespace App\Models;

use App\Enums\ExpenseCategory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/** A business expense outside material purchases and order costs. Changes are in the audit log. */
class Expense extends Model
{
    use LogsActivity;

    protected $fillable = ['spent_on', 'category', 'amount', 'note', 'created_by'];

    protected $casts = [
        'spent_on' => 'date:Y-m-d',
        'category' => ExpenseCategory::class,
        'amount' => 'integer',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['spent_on', 'category', 'amount', 'note'])->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
