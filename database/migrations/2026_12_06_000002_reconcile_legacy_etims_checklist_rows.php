<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $aliases = [
            'Invoice Data Mapping & Tax Classification' => 'Platform Invoicing Core & VAT Calculation',
            'Cryptographic Signature & Fiscal Hash Engine' => 'DigiTax OSCU Adapter & Callback Handling',
            'Offline Buffering & Resubmission Engine' => 'Queue Retry & Duplicate Submission Safeguards',
            'KRA Sandbox Testing & Technical Vetting' => 'Virtual Sales Control Unit (VSCU) Connector',
            'KRA Production Transmission Gateway & Platform PIN' => 'KRA Production Approval & SangoPOS Product Registration',
            'KRA Approval for SangoPOS Product & Production Use' => 'KRA Production Approval & SangoPOS Product Registration',
        ];

        foreach ($aliases as $oldName => $canonicalName) {
            DB::table('platform_etims_certifications')
                ->where('component_name', $oldName)
                ->update(['component_name' => $canonicalName, 'updated_at' => now()]);
        }

        $canonicalNames = [
            'Platform Invoicing Core & VAT Calculation',
            'DigiTax OSCU Adapter & Callback Handling',
            'Queue Retry & Duplicate Submission Safeguards',
            'Virtual Sales Control Unit (VSCU) Connector',
            'KRA Production Approval & SangoPOS Product Registration',
        ];

        foreach ($canonicalNames as $name) {
            $rows = DB::table('platform_etims_certifications')->where('component_name', $name)->orderBy('id')->get();
            if ($rows->count() <= 1) {
                continue;
            }

            $evidenceRow = $rows->first(fn ($row) => $row->status === 'passed'
                && filled($row->kra_reference)
                && filled($row->verified_at)
                && filled($row->verified_by_user_id));
            $keep = $evidenceRow ?? $rows->first();
            $status = $evidenceRow?->status
                ?? ($rows->contains('status', 'blocked') ? 'blocked'
                    : ($rows->contains('status', 'failed') ? 'failed'
                        : ($rows->contains('status', 'pending') ? 'pending' : 'pending')));

            DB::table('platform_etims_certifications')->where('id', $keep->id)->update([
                'status' => $status,
                'updated_at' => now(),
            ]);

            DB::table('platform_etims_certifications')
                ->where('component_name', $name)
                ->where('id', '!=', $keep->id)
                ->whereNull('kra_reference')
                ->whereNull('verified_at')
                ->whereNull('verified_by_user_id')
                ->delete();
        }
    }

    public function down(): void
    {
        // Keep the reconciled checklist and do not recreate duplicate placeholder rows.
    }
};
