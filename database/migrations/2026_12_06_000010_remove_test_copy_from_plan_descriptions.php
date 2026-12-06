<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $descriptions = [
            'starter' => 'Starter Plan subscription package for business operations.',
            'growth' => 'Growth Plan subscription package for business operations.',
            'enterprise' => 'Enterprise Plan subscription package for business operations.',
        ];

        foreach ($descriptions as $code => $description) {
            DB::table('plans')
                ->where('code', $code)
                ->where('description', 'like', '%sample platform plan for local testing%')
                ->update(['description' => $description, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Do not restore test-only copy when rolling this migration back.
    }
};
