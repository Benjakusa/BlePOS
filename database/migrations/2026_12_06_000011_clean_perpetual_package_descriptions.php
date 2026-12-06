<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $descriptions = [
            'starter-perpetual' => 'Perpetual access to the Starter package with annual hosting and maintenance support.',
            'growth-perpetual' => 'Perpetual access to the Growth package with annual hosting and maintenance support.',
            'enterprise-perpetual' => 'Perpetual access to the Enterprise package with annual hosting and maintenance support.',
        ];

        foreach ($descriptions as $code => $description) {
            DB::table('plans')->where('code', $code)->update([
                'description' => $description,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Keep customer-facing package copy clean on rollback.
    }
};
