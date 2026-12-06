<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('recipe_type', 24)->default('recipe');
            $table->decimal('output_quantity', 15, 4)->default('1.0000');
            $table->foreignId('output_unit_id')->nullable()->constrained('units')->nullOnDelete();
            $table->string('status', 24)->default('draft');
            $table->unsignedBigInteger('active_version_id')->nullable()->index();
            $table->boolean('is_default')->default(false);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'product_id', 'status'], 'recipes_tenant_prod_status_idx');
            $table->index(['tenant_id', 'is_default'], 'recipes_tenant_default_idx');
        });

        Schema::create('recipe_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('recipe_id')->constrained('recipes')->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('status', 24)->default('draft');
            $table->decimal('output_quantity', 15, 4)->default('1.0000');
            $table->foreignId('output_unit_id')->nullable()->constrained('units')->nullOnDelete();
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_to')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['recipe_id', 'version_number'], 'rv_recipe_version_unique');
            $table->index(['tenant_id', 'recipe_id', 'status'], 'rv_tenant_recipe_status_idx');
        });

        Schema::create('recipe_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('recipe_version_id')->constrained('recipe_versions')->cascadeOnDelete();
            $table->foreignId('component_product_id')->constrained('products')->cascadeOnDelete();
            $table->decimal('quantity', 15, 4);
            $table->foreignId('unit_id')->nullable()->constrained('units')->nullOnDelete();
            $table->decimal('wastage_percent', 6, 2)->default('0.00');
            $table->boolean('is_optional')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->index(['recipe_version_id', 'sort_order'], 'rl_version_sort_idx');
            $table->index(['tenant_id', 'component_product_id'], 'rl_tenant_component_idx');
        });

        Schema::table('products', function (Blueprint $table): void {
            if (! Schema::hasColumn('products', 'default_recipe_id')) {
                $table->foreignId('default_recipe_id')->nullable()->after('base_unit_id')->constrained('recipes')->nullOnDelete();
            }
        });

        Schema::table('sale_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('sale_items', 'recipe_version_id')) {
                $table->foreignId('recipe_version_id')->nullable()->after('product_id')->constrained('recipe_versions')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table): void {
            if (Schema::hasColumn('sale_items', 'recipe_version_id')) {
                $table->dropConstrainedForeignId('recipe_version_id');
            }
        });

        Schema::table('products', function (Blueprint $table): void {
            if (Schema::hasColumn('products', 'default_recipe_id')) {
                $table->dropConstrainedForeignId('default_recipe_id');
            }
        });

        Schema::dropIfExists('recipe_lines');
        Schema::dropIfExists('recipe_versions');
        Schema::dropIfExists('recipes');
    }
};
