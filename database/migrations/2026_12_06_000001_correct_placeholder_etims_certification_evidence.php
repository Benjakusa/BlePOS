<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $corrections = [
            'SPEC-KRA-ETIMS-001' => [
                'component_name' => 'Platform Invoicing Core & VAT Calculation',
                'certification_stage' => 'technical_evaluation',
                'status' => 'pending',
                'details' => 'Application-level tax and item mapping exists. No KRA sandbox result or accepted invoice evidence is attached.',
            ],
            'SPEC-KRA-ETIMS-002' => [
                'component_name' => 'DigiTax OSCU Adapter & Callback Handling',
                'certification_stage' => 'technical_evaluation',
                'status' => 'pending',
                'details' => 'The application submits through DigiTax and handles callbacks. KRA approval of the SangoPOS product/version is not evidenced here.',
            ],
            'SPEC-KRA-ETIMS-003' => [
                'component_name' => 'Queue Retry & Duplicate Submission Safeguards',
                'certification_stage' => 'technical_evaluation',
                'status' => 'pending',
                'details' => 'Background submission and bounded retries exist. KRA offline/VSCU behavior and operational recovery have not been certified.',
            ],
            'KRA-CERT-PENDING-VSCU' => [
                'component_name' => 'Virtual Sales Control Unit (VSCU) Connector',
                'certification_stage' => 'sandbox_testing',
                'status' => 'blocked',
                'details' => 'No KRA sandbox test report, vetting record, or application reference is recorded. DigiTax API-key verification alone does not establish KRA certification.',
            ],
            'KRA-REG-BLOCKED-GATE' => [
                'component_name' => 'KRA Production Approval & SangoPOS Product Registration',
                'certification_stage' => 'kra_signoff',
                'status' => 'blocked',
                'details' => 'No KRA approval certificate for the SangoPOS product/version is recorded. Production authorization remains unverified.',
            ],
        ];

        foreach ($corrections as $placeholderReference => $correction) {
            DB::table('platform_etims_certifications')
                ->where('kra_reference', $placeholderReference)
                ->update($correction + [
                    'kra_reference' => null,
                    'verified_at' => null,
                    'verified_by_user_id' => null,
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        // Intentionally do not restore synthetic references or unverified passed states.
    }
};
