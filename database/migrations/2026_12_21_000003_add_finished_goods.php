<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ready-made units in the warehouse. Separate from `stock`, which the storefront reads as "can be ordered".
        Schema::table('variations', function (Blueprint $table) {
            $table->unsignedInteger('on_hand')->default(0)->after('stock');
        });

        Schema::create('variation_stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('variation_id')->constrained()->cascadeOnDelete();
            $table->string('reason', 20);
            $table->integer('quantity');
            $table->unsignedInteger('balance_after');
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['variation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('variation_stock_movements');
        Schema::table('variations', function (Blueprint $table) {
            $table->dropColumn('on_hand');
        });
    }
};
