<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['starter-perpetual', 'growth-perpetual', 'enterprise-perpetual'] as $code) {
            $plan = DB::table('plans')->where('code', $code)->first();
            if (! $plan) {
                continue;
            }

            DB::table('plans')->where('id', $plan->id)->update([
                'description' => str_replace(
                    'with hosting and maintenance invoiced monthly.',
                    'with annual hosting and maintenance support invoiced yearly.',
                    $plan->description ?? '',
                ),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Keep the clearer annual-support descriptions if this migration is rolled back.
    }
};
