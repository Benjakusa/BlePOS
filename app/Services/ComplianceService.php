<?php

namespace App\Services;

use App\Models\PlatformDataProtectionRequest;
use App\Models\PlatformEtimsCertification;
use App\Models\PlatformInvoice;
use App\Models\PlatformLegalDocument;
use App\Models\PlatformUser;
use App\Models\Shop;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ComplianceService
{
    public function __construct(
        private readonly PlatformAuditRecorder $auditRecorder
    ) {}

    /**
     * Get aggregate compliance and eTIMS overview data.
     *
     * @return array<string, mixed>
     */
    public function getComplianceOverview(): array
    {
        $this->ensureDefaultEtimsChecklist();
        $this->ensureDefaultLegalDocuments();

        $certifications = PlatformEtimsCertification::query()->orderBy('id')->get();
        $passedCount = $certifications->where('status', 'passed')->count();
        $totalCount = $certifications->count();

        $kraApproval = $certifications->firstWhere('certification_stage', 'kra_signoff');
        $hasKraApprovalEvidence = $kraApproval
            && $kraApproval->status === 'passed'
            && filled($kraApproval->kra_reference)
            && filled($kraApproval->details)
            && $kraApproval->verified_at !== null
            && $kraApproval->verified_by_user_id !== null;
        $allChecksPassed = $totalCount > 0 && $passedCount === $totalCount;
        $overallEtimsStatus = $allChecksPassed && $hasKraApprovalEvidence ? 'CERTIFIED' : 'BLOCKED-ON-CERTIFICATION';

        $totalTenants = Tenant::count();
        $totalShops = Shop::count();
        $totalInvoices = PlatformInvoice::count();

        $dpaPending = PlatformDataProtectionRequest::query()
            ->whereIn('status', ['pending', 'under_review', 'processing'])
            ->count();

        $dpaOverdue = PlatformDataProtectionRequest::query()
            ->whereIn('status', ['pending', 'under_review', 'processing'])
            ->where('due_date', '<', Carbon::now())
            ->count();

        $recentDpa = PlatformDataProtectionRequest::query()
            ->with(['tenant:id,name,slug', 'assignedOfficer:id,name,email'])
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        $legalDocuments = PlatformLegalDocument::query()
            ->where('is_published', true)
            ->orderBy('title')
            ->get();

        return [
            'metrics' => [
                'etims_status' => $overallEtimsStatus,
                'cert_passed' => $passedCount,
                'cert_total' => $totalCount,
                'total_tenants' => $totalTenants,
                'total_shops' => $totalShops,
                'total_invoices' => $totalInvoices,
                'dpa_pending' => $dpaPending,
                'dpa_overdue' => $dpaOverdue,
            ],
            'certifications' => $certifications,
            'recent_dpa' => $recentDpa,
            'legal_documents' => $legalDocuments,
        ];
    }

    /**
     * Update an eTIMS certification checklist component.
     */
    public function updateCertificationItem(
        PlatformEtimsCertification $item,
        string $status,
        ?string $kraReference,
        ?string $details,
        PlatformUser $user
    ): PlatformEtimsCertification {
        return DB::transaction(function () use ($item, $status, $kraReference, $details, $user): PlatformEtimsCertification {
            $before = [
                'status' => $item->status,
                'kra_reference' => $item->kra_reference,
                'details' => $item->details,
            ];

            $item->update([
                'status' => $status,
                'kra_reference' => $kraReference,
                'details' => $details,
                'verified_at' => $status === 'passed' ? Carbon::now() : null,
                'verified_by_user_id' => $status === 'passed' ? $user->id : null,
            ]);

            $this->auditRecorder->record(
                actorId: $user->id,
                action: 'platform.compliance.etims_cert.updated',
                targetType: 'PlatformEtimsCertification',
                targetId: (string) $item->id,
                details: [
                    'component' => $item->component_name,
                    'before' => $before,
                    'status' => $status,
                    'kra_reference' => $kraReference,
                ]
            );

            return $item->fresh();
        });
    }

    /**
     * Create a Data Protection Request (Kenya DPA 2019 / GDPR).
     */
    public function createDataProtectionRequest(array $data, PlatformUser $user): PlatformDataProtectionRequest
    {
        return DB::transaction(function () use ($data, $user): PlatformDataProtectionRequest {
            $year = Carbon::now()->year;
            $count = PlatformDataProtectionRequest::whereYear('created_at', $year)->count() + 1;
            $requestNumber = sprintf('DPA-%d-%04d', $year, $count);

            $dueDate = ! empty($data['due_date'])
                ? Carbon::parse($data['due_date'])
                : Carbon::now()->addDays(30); // 30-day statutory timeline per Kenya DPA Sec 26

            $request = PlatformDataProtectionRequest::create([
                'request_number' => $requestNumber,
                'tenant_id' => $data['tenant_id'] ?? null,
                'subject_name' => $data['subject_name'],
                'subject_email' => $data['subject_email'],
                'subject_phone' => $data['subject_phone'] ?? null,
                'request_type' => $data['request_type'],
                'status' => 'pending',
                'legal_basis' => $data['legal_basis'] ?? 'Kenya DPA 2019 Sec 26',
                'due_date' => $dueDate,
                'assigned_officer_id' => $data['assigned_officer_id'] ?? $user->id,
            ]);

            $this->auditRecorder->record(
                actorId: $user->id,
                action: 'platform.compliance.dpa_request.created',
                targetType: 'PlatformDataProtectionRequest',
                targetId: (string) $request->id,
                details: [
                    'request_number' => $request->request_number,
                    'subject_email' => $request->subject_email,
                    'request_type' => $request->request_type,
                    'due_date' => $dueDate->toIso8601String(),
                ]
            );

            return $request;
        });
    }

    /**
     * Update data protection request status and resolution.
     */
    public function updateDataProtectionRequestStatus(
        PlatformDataProtectionRequest $request,
        string $status,
        ?string $resolutionSummary,
        ?string $rejectionReason,
        PlatformUser $user
    ): PlatformDataProtectionRequest {
        return DB::transaction(function () use ($request, $status, $resolutionSummary, $rejectionReason, $user): PlatformDataProtectionRequest {
            $before = ['status' => $request->status];

            $updates = ['status' => $status];
            if ($status === 'completed') {
                $updates['completed_at'] = Carbon::now();
                $updates['resolution_summary'] = $resolutionSummary;
            } elseif ($status === 'rejected') {
                $updates['rejection_reason'] = $rejectionReason;
            }

            $request->update($updates);

            $this->auditRecorder->record(
                actorId: $user->id,
                action: 'platform.compliance.dpa_request.status_updated',
                targetType: 'PlatformDataProtectionRequest',
                targetId: (string) $request->id,
                details: [
                    'before' => $before,
                    'status' => $status,
                    'resolution_summary' => $resolutionSummary,
                    'rejection_reason' => $rejectionReason,
                ]
            );

            return $request->fresh();
        });
    }

    /**
     * Publish or update a platform legal document version.
     */
    public function publishLegalDocument(array $data, PlatformUser $user): PlatformLegalDocument
    {
        return DB::transaction(function () use ($data, $user): PlatformLegalDocument {
            $doc = PlatformLegalDocument::create([
                'slug' => $data['slug'],
                'title' => $data['title'],
                'version' => $data['version'],
                'content' => $data['content'],
                'changelog' => $data['changelog'] ?? null,
                'is_published' => true,
                'effective_from' => ! empty($data['effective_from']) ? Carbon::parse($data['effective_from']) : Carbon::now(),
                'created_by_user_id' => $user->id,
            ]);

            $this->auditRecorder->record(
                actorId: $user->id,
                action: 'platform.compliance.legal_doc.published',
                targetType: 'PlatformLegalDocument',
                targetId: (string) $doc->id,
                details: [
                    'slug' => $doc->slug,
                    'title' => $doc->title,
                    'version' => $doc->version,
                ]
            );

            return $doc;
        });
    }

    /**
     * Ensure default eTIMS certification checklist components are populated.
     */
    public function ensureDefaultEtimsChecklist(): void
    {
        $items = [
            [
                'component_name' => 'Platform Invoicing Core & VAT Calculation',
                'certification_stage' => 'technical_evaluation',
                'status' => 'pending',
                'details' => 'Application-level tax and item mapping exists. No KRA sandbox result or accepted invoice evidence is attached.',
                'kra_reference' => null,
            ],
            [
                'component_name' => 'DigiTax OSCU Adapter & Callback Handling',
                'certification_stage' => 'technical_evaluation',
                'status' => 'pending',
                'details' => 'The application submits through DigiTax and handles callbacks. KRA approval of the sangoPOS product/version is not evidenced here.',
                'kra_reference' => null,
            ],
            [
                'component_name' => 'Queue Retry & Duplicate Submission Safeguards',
                'certification_stage' => 'technical_evaluation',
                'status' => 'pending',
                'details' => 'Background submission and bounded retries exist. KRA offline/VSCU behavior and operational recovery have not been certified.',
                'kra_reference' => null,
            ],
            [
                'component_name' => 'Virtual Sales Control Unit (VSCU) Connector',
                'certification_stage' => 'sandbox_testing',
                'status' => 'blocked',
                'details' => 'No KRA sandbox test report, vetting record, or application reference is recorded. DigiTax API-key verification alone does not establish KRA certification.',
                'kra_reference' => null,
            ],
            [
                'component_name' => 'KRA Production Approval & sangoPOS Product Registration',
                'certification_stage' => 'kra_signoff',
                'status' => 'blocked',
                'details' => 'No KRA approval certificate for the sangoPOS product/version is recorded. Production authorization remains unverified.',
                'kra_reference' => null,
            ],
        ];

        foreach ($items as $item) {
            PlatformEtimsCertification::query()->firstOrCreate(
                ['component_name' => $item['component_name']],
                $item,
            );
        }
    }

    /**
     * Ensure default legal documents exist.
     */
    public function ensureDefaultLegalDocuments(): void
    {
        if (PlatformLegalDocument::count() > 0) {
            return;
        }

        $now = Carbon::now();

        $docs = [
            [
                'slug' => 'terms-of-service',
                'title' => 'sangoPOS Master SaaS Agreement & Terms of Service',
                'version' => '1.0',
                'content' => "# sangoPOS Terms of Service\n\nVersion 1.0. Effective date: 2026-01-01.\n\nThese terms govern the use of the sangoPOS multi-tenant point-of-sale platform. All tenant operations and platform administrative access are subject to strict data isolation, role-based access control, and regulatory compliance standards.",
                'changelog' => 'Initial baseline release.',
                'effective_from' => $now,
            ],
            [
                'slug' => 'privacy-policy',
                'title' => 'sangoPOS Privacy Policy (Kenya Data Protection Act 2019)',
                'version' => '1.0',
                'content' => "# sangoPOS Privacy Policy\n\nConforming to the Kenya Data Protection Act 2019 and international data privacy regulations. Data subjects have statutory rights to access, rectification, erasure, and objection.",
                'changelog' => 'Initial statutory compliance baseline.',
                'effective_from' => $now,
            ],
            [
                'slug' => 'data-processing-agreement',
                'title' => 'sangoPOS Data Processing Agreement (DPA)',
                'version' => '1.0',
                'content' => "# Data Processing Agreement\n\nDefines obligations between sangoPOS as Data Processor and Tenants as Data Controllers. Enforces zero tenant data leakage and strict auditability.",
                'changelog' => 'Standard SaaS multi-tenant DPA.',
                'effective_from' => $now,
            ],
            [
                'slug' => 'sla-policy',
                'title' => 'sangoPOS Service Level Agreement (SLA)',
                'version' => '1.0',
                'content' => "# sangoPOS Service Level Agreement\n\nGuarantees 99.9% platform availability, automated daily backups with SHA-256 integrity verification, and prioritized support resolution tiers.",
                'changelog' => 'Initial operational SLA standard.',
                'effective_from' => $now,
            ],
        ];

        foreach ($docs as $doc) {
            PlatformLegalDocument::create($doc);
        }
    }
}
