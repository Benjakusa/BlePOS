<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_job_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('print_job_id')->constrained('print_jobs')->cascadeOnDelete();
            $table->foreignId('print_job_item_id')->nullable()->constrained('print_job_items')->nullOnDelete();
            $table->foreignId('inventory_item_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity_used', 10, 3);
            $table->string('unit', 10); // sqm, m, pc, ml
            $table->bigInteger('unit_cost'); // minor units snapshot
            $table->bigInteger('line_total'); // minor units = round(quantity_used * unit_cost)
            $table->decimal('wastage', 10, 3)->default(0);
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at');
            $table->timestamps();

            $table->index('print_job_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_job_materials');
    }
};
