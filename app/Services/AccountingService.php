<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AgrovetCreditLedger;
use App\Models\AgrovetSale;
use App\Models\CashierShift;
use App\Models\Expense;
use App\Models\FleetPayment;
use App\Models\GaragePayment;
use App\Models\GymPayment;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Parcel;
use App\Models\PlatformInvoice;
use App\Models\PlatformPayment;
use App\Models\PrintJob;
use App\Models\PrintJobMaterial;
use App\Models\PrintJobPayment;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class AccountingService
{
    /**
     * Standard Kenyan Chart of Accounts definitions.
     *
     * @var array<int, array{code: string, name: string, type: string, sub_type: string, description: string}>
     */
    public const STANDARD_CHART_OF_ACCOUNTS = [
        ['code' => '1010', 'name' => 'Cash on Hand (Till / Drawer)', 'type' => 'asset', 'sub_type' => 'current_asset', 'description' => 'Physical cash float and cashier registers'],
        ['code' => '1020', 'name' => 'M-Pesa Clearing Account', 'type' => 'asset', 'sub_type' => 'current_asset', 'description' => 'Direct Safaricom Daraja digital collections'],
        ['code' => '1030', 'name' => 'Bank & Card Clearing Account', 'type' => 'asset', 'sub_type' => 'current_asset', 'description' => 'Commercial bank settlement and card terminal funds'],
        ['code' => '1040', 'name' => 'Accounts Receivable (Debtors)', 'type' => 'asset', 'sub_type' => 'current_asset', 'description' => 'Customer credit balances and unpaid invoices'],
        ['code' => '1050', 'name' => 'Inventory Asset', 'type' => 'asset', 'sub_type' => 'current_asset', 'description' => 'Merchandise stock valuation at weighted average cost'],
        ['code' => '2010', 'name' => 'Accounts Payable (Creditors)', 'type' => 'liability', 'sub_type' => 'current_liability', 'description' => 'Vendor bills and supplier trade liabilities'],
        ['code' => '2020', 'name' => 'VAT Payable (16% KRA Output Tax)', 'type' => 'liability', 'sub_type' => 'current_liability', 'description' => 'Value Added Tax collected on taxable sales'],
        ['code' => '3010', 'name' => "Owner's Equity & Retained Earnings", 'type' => 'equity', 'sub_type' => 'equity', 'description' => 'Capital invested and accumulated business profits'],
        ['code' => '4010', 'name' => 'Merchandise Sales Revenue', 'type' => 'revenue', 'sub_type' => 'operating_revenue', 'description' => 'Gross income from POS retail transactions'],
        ['code' => '4020', 'name' => 'Sales Discounts Allowed', 'type' => 'revenue', 'sub_type' => 'contra_revenue', 'description' => 'Promotional price markdowns and cashier discounts'],
        ['code' => '5010', 'name' => 'Cost of Goods Sold (COGS)', 'type' => 'expense', 'sub_type' => 'cogs', 'description' => 'Acquisition cost of products sold to customers'],
        ['code' => '5020', 'name' => 'Store Operating Expenses', 'type' => 'expense', 'sub_type' => 'operating_expense', 'description' => 'General shop operational expenditures and utilities'],
        ['code' => '5030', 'name' => 'Cash Reconciliation Variance', 'type' => 'expense', 'sub_type' => 'operating_expense', 'description' => 'Cash register shift shortages or overages'],
    ];

    /**
     * Seed or verify the standard Chart of Accounts for a tenant.
     */
    public function seedChartOfAccounts(Tenant $tenant): void
    {
        foreach (self::STANDARD_CHART_OF_ACCOUNTS as $accountData) {
            Account::withoutGlobalScopes()->firstOrCreate(
                [
                    'tenant_id' => $tenant->id,
                    'code' => $accountData['code'],
                ],
                [
                    'name' => $accountData['name'],
                    'type' => $accountData['type'],
                    'sub_type' => $accountData['sub_type'],
                    'currency' => 'KES',
                    'opening_balance' => 0.00,
                    'current_balance' => 0.00,
                    'is_system' => true,
                    'is_active' => true,
                    'description' => $accountData['description'],
                ]
            );
        }
    }

    /**
     * Record a balanced double-entry journal entry.
     *
     * @param  array<int, array{account_id: int, debit: numeric|string, credit: numeric|string, memo?: ?string}>  $lines
     */
    public function recordJournalEntry(
        Tenant $tenant,
        array $lines,
        string $description,
        ?Shop $shop = null,
        ?string $referenceType = null,
        ?string $referenceId = null,
        ?User $user = null,
        ?string $entryDate = null
    ): JournalEntry {
        if (count($lines) < 2) {
            throw new InvalidArgumentException('A journal entry must contain at least two lines.');
        }

        $totalDebit = '0.00';
        $totalCredit = '0.00';

        foreach ($lines as $line) {
            $debit = (string) ($line['debit'] ?? '0.00');
            $credit = (string) ($line['credit'] ?? '0.00');

            $totalDebit = bcadd($totalDebit, $debit, 2);
            $totalCredit = bcadd($totalCredit, $credit, 2);
        }

        // Invariant: Debits must strictly equal Credits
        if (bccomp($totalDebit, $totalCredit, 2) !== 0) {
            throw new InvalidArgumentException(
                "Unbalanced journal entry: Total debits ({$totalDebit}) do not equal total credits ({$totalCredit})."
            );
        }

        if (bccomp($totalDebit, '0.00', 2) <= 0) {
            throw new InvalidArgumentException('Journal entry amounts must be greater than zero.');
        }

        return DB::transaction(function () use (
            $tenant,
            $lines,
            $description,
            $shop,
            $referenceType,
            $referenceId,
            $user,
            $entryDate,
            $totalDebit,
            $totalCredit
        ): JournalEntry {
            $entryNumber = 'JE-'.now()->format('Ymd').'-'.strtoupper(Str::random(6));

            $journalEntry = JournalEntry::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'shop_id' => $shop?->id,
                'created_by_user_id' => $user?->id,
                'entry_number' => $entryNumber,
                'entry_date' => $entryDate ?? now()->toDateString(),
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'description' => $description,
                'status' => 'posted',
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
            ]);

            foreach ($lines as $lineData) {
                $account = Account::withoutGlobalScopes()
                    ->where('tenant_id', $tenant->id)
                    ->findOrFail($lineData['account_id']);

                $debit = (string) ($lineData['debit'] ?? '0.00');
                $credit = (string) ($lineData['credit'] ?? '0.00');

                JournalEntryLine::query()->create([
                    'journal_entry_id' => $journalEntry->id,
                    'account_id' => $account->id,
                    'debit' => $debit,
                    'credit' => $credit,
                    'memo' => $lineData['memo'] ?? null,
                ]);

                // Update account balance according to normal balance rules
                if ($account->isDebitNormal()) {
                    // Assets & Expenses: Balance = Balance + Debit - Credit
                    $netChange = bcsub($debit, $credit, 2);
                    $newBalance = bcadd((string) $account->current_balance, $netChange, 2);
                } else {
                    // Liabilities, Equity & Revenue: Balance = Balance + Credit - Debit
                    $netChange = bcsub($credit, $debit, 2);
                    $newBalance = bcadd((string) $account->current_balance, $netChange, 2);
                }

                $account->update(['current_balance' => $newBalance]);
            }

            return $journalEntry;
        });
    }

    /**
     * Automatically generate double-entry journal entries for a completed POS sale.
     */
    public function recordSaleJournal(Sale $sale): JournalEntry
    {
        $existing = JournalEntry::withoutGlobalScopes()
            ->where('tenant_id', $sale->tenant_id)
            ->where('reference_type', 'Sale')
            ->where('reference_id', (string) $sale->id)
            ->first();
        if ($existing) {
            return $existing;
        }

        $tenant = $sale->tenant;
        $this->seedChartOfAccounts($tenant);

        // Fetch accounts
        $accounts = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereIn('code', ['1010', '1020', '1030', '1040', '1050', '2020', '4010', '5010'])
            ->get()
            ->keyBy('code');

        $lines = [];

        // 1. Debits: Payment accounts (Cash, M-Pesa, Bank/Card, Accounts Receivable for Credit)
        $changeRemaining = (string) ($sale->change_due ?? '0.00');

        foreach ($sale->payments as $payment) {
            $code = match ($payment->payment_method) {
                'mpesa' => '1020',
                'card', 'bank', 'cheque' => '1030',
                'credit' => '1040',
                default => '1010',
            };

            $account = $accounts->get($code) ?? $accounts->get('1010');
            $payAmount = (string) $payment->amount;

            // If cash and change was returned, debit net cash received into till
            if ($payment->payment_method === 'cash' && bccomp($changeRemaining, '0.00', 2) > 0) {
                if (bccomp($payAmount, $changeRemaining, 2) >= 0) {
                    $payAmount = bcsub($payAmount, $changeRemaining, 2);
                    $changeRemaining = '0.00';
                } else {
                    $changeRemaining = bcsub($changeRemaining, $payAmount, 2);
                    $payAmount = '0.00';
                }
            }

            if (bccomp($payAmount, '0.00', 2) > 0) {
                $lines[] = [
                    'account_id' => $account->id,
                    'debit' => $payAmount,
                    'credit' => '0.00',
                    'memo' => "POS Sale #{$sale->sale_number} ({$payment->payment_method})",
                ];
            }
        }

        // 2. Credits: Revenue & VAT
        // Net Revenue = Grand Total - Tax Total
        $netRevenue = bcsub((string) $sale->grand_total, (string) $sale->tax_total, 2);

        if (bccomp($netRevenue, '0.00', 2) > 0) {
            $revAccount = $accounts->get('4010');
            $lines[] = [
                'account_id' => $revAccount->id,
                'debit' => '0.00',
                'credit' => $netRevenue,
                'memo' => "Merchandise Sales Revenue (#{$sale->sale_number})",
            ];
        }

        if (bccomp((string) $sale->tax_total, '0.00', 2) > 0) {
            $vatAccount = $accounts->get('2020');
            $lines[] = [
                'account_id' => $vatAccount->id,
                'debit' => '0.00',
                'credit' => (string) $sale->tax_total,
                'memo' => "KRA 16% VAT Output Tax (#{$sale->sale_number})",
            ];
        }

        // 3. Inventory & COGS Entry (uses actual inventory issue cost snapshot on sale items)
        $totalCost = '0.00';
        foreach ($sale->items as $item) {
            if ((float) ($item->cogs_total ?? 0) > 0) {
                $totalCost = bcadd($totalCost, (string) $item->cogs_total, 2);
            } elseif ($item->product && $item->product->track_stock && (float) $item->unit_cost > 0) {
                $lineCost = bcmul((string) $item->unit_cost, (string) $item->quantity, 2);
                $totalCost = bcadd($totalCost, $lineCost, 2);
            }
        }

        if (bccomp($totalCost, '0.00', 2) > 0) {
            $cogsAccount = $accounts->get('5010');
            $invAccount = $accounts->get('1050');

            $lines[] = [
                'account_id' => $cogsAccount->id,
                'debit' => $totalCost,
                'credit' => '0.00',
                'memo' => "COGS (#{$sale->sale_number})",
            ];

            $lines[] = [
                'account_id' => $invAccount->id,
                'debit' => '0.00',
                'credit' => $totalCost,
                'memo' => "Inventory Stock Deduction (#{$sale->sale_number})",
            ];
        }

        return $this->recordJournalEntry(
            tenant: $tenant,
            lines: $lines,
            description: "POS Sale #{$sale->sale_number}",
            shop: $sale->shop,
            referenceType: 'Sale',
            referenceId: (string) $sale->id,
            user: $sale->user,
            entryDate: $sale->created_at?->toDateString() ?? now()->toDateString()
        );
    }

    /**
     * Record a reversing journal entry when a sale is voided.
     */
    public function voidSaleJournal(Sale $sale, ?User $user, string $reason): ?JournalEntry
    {
        $alreadyReversed = JournalEntry::withoutGlobalScopes()
            ->where('tenant_id', $sale->tenant_id)
            ->where('reference_type', 'SaleVoid')
            ->where('reference_id', (string) $sale->id)
            ->lockForUpdate()
            ->exists();

        if ($alreadyReversed) {
            return null;
        }

        $originalEntry = JournalEntry::withoutGlobalScopes()
            ->where('tenant_id', $sale->tenant_id)
            ->where('reference_type', 'Sale')
            ->where('reference_id', (string) $sale->id)
            ->where('status', 'posted')
            ->lockForUpdate()
            ->with('lines')
            ->first();

        if (! $originalEntry) {
            return null;
        }

        $reversingLines = [];
        foreach ($originalEntry->lines as $line) {
            $reversingLines[] = [
                'account_id' => $line->account_id,
                'debit' => (string) $line->credit, // Swap credit to debit
                'credit' => (string) $line->debit, // Swap debit to credit
                'memo' => "Void reversal for #{$sale->sale_number}: {$reason}",
            ];
        }

        $reversalEntry = $this->recordJournalEntry(
            tenant: $sale->tenant,
            lines: $reversingLines,
            description: "Reversal for Voided Sale #{$sale->sale_number}",
            shop: $sale->shop,
            referenceType: 'SaleVoid',
            referenceId: (string) $sale->id,
            user: $user,
            entryDate: now()->toDateString()
        );

        return $reversalEntry;
    }

    /**
     * Record an operating expense with automatic double-entry posting.
     *
     * @param  array{category: string, amount: numeric|string, tax_amount?: numeric|string, payment_method?: string, description: string, expense_date?: string, account_id?: int, payment_account_id?: int, receipt_reference?: ?string, tenant_id?: int, platform_invoice_id?: int, platform_payment_id?: int}  $data
     */
    public function recordExpense(?Shop $shop, ?User $user, array $data): Expense
    {
        $tenant = $shop?->tenant ?? Tenant::query()->findOrFail($data['tenant_id']);
        $this->seedChartOfAccounts($tenant);

        return DB::transaction(function () use ($shop, $user, $data, $tenant): Expense {
            $expenseAccount = isset($data['account_id'])
                ? Account::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail($data['account_id'])
                : Account::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('code', '5020')->firstOrFail();

            $paymentCode = match ($data['payment_method'] ?? 'cash') {
                'mpesa' => '1020',
                'bank', 'card' => '1030',
                default => '1010',
            };

            $paymentAccount = isset($data['payment_account_id'])
                ? Account::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail($data['payment_account_id'])
                : Account::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('code', $paymentCode)->firstOrFail();

            $amount = (string) $data['amount'];
            $expenseNumber = 'EXP-'.now()->format('Ymd').'-'.strtoupper(Str::random(6));

            $expense = Expense::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'shop_id' => $shop?->id,
                'user_id' => $user?->id,
                'account_id' => $expenseAccount->id,
                'payment_account_id' => $paymentAccount->id,
                'expense_number' => $expenseNumber,
                'platform_invoice_id' => $data['platform_invoice_id'] ?? null,
                'platform_payment_id' => $data['platform_payment_id'] ?? null,
                'category' => $data['category'],
                'amount' => $amount,
                'tax_amount' => (string) ($data['tax_amount'] ?? '0.00'),
                'payment_method' => $data['payment_method'] ?? 'cash',
                'expense_date' => $data['expense_date'] ?? now()->toDateString(),
                'description' => $data['description'],
                'receipt_reference' => $data['receipt_reference'] ?? null,
                'status' => 'approved',
            ]);

            // Post journal entry: Dr Expense Account, Cr Payment Account
            $journalEntry = $this->recordJournalEntry(
                tenant: $tenant,
                lines: [
                    [
                        'account_id' => $expenseAccount->id,
                        'debit' => $amount,
                        'credit' => '0.00',
                        'memo' => "Expense #{$expenseNumber}: {$data['description']}",
                    ],
                    [
                        'account_id' => $paymentAccount->id,
                        'debit' => '0.00',
                        'credit' => $amount,
                        'memo' => "Paid via {$expense->payment_method} (#{$expenseNumber})",
                    ],
                ],
                description: "Expense: {$data['description']}",
                shop: $shop,
                referenceType: 'Expense',
                referenceId: (string) $expense->id,
                user: $user,
                entryDate: $expense->expense_date->toDateString()
            );

            $expense->update(['journal_entry_id' => $journalEntry->id]);

            return $expense;
        });
    }

    /** Record a settled platform invoice payment in the tenant expense ledger exactly once. */
    public function recordPlatformInvoiceExpense(PlatformInvoice $invoice, PlatformPayment $payment): Expense
    {
        $tenant = $invoice->tenant;
        $previousTenant = TenantContext::getTenant();
        $previousTenantAllowsAll = TenantContext::allowsAllTenants();
        $previousShop = ShopContext::getShop();
        $previousShopsAllowAll = ShopContext::allowsAllShops();

        try {
            TenantContext::setTenant($tenant);
            ShopContext::allowAllShops();

            $existing = Expense::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('platform_payment_id', $payment->id)
                ->first();
            if ($existing) {
                return $existing;
            }

            $owner = User::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('email', $tenant->owner_email)
                ->first();
            $user = $owner ?? User::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('status', 'active')
                ->orderBy('id')
                ->first();

            $paymentMethod = match ($payment->payment_method) {
                'mpesa', 'mpesa_paybill' => 'mpesa',
                'card' => 'card',
                default => 'bank',
            };

            return $this->recordExpense(null, $user, [
                'tenant_id' => $tenant->id,
                'platform_invoice_id' => $invoice->id,
                'platform_payment_id' => $payment->id,
                'category' => 'software_subscription',
                'amount' => (string) $payment->amount,
                'tax_amount' => '0.00',
                'payment_method' => $paymentMethod,
                'expense_date' => $payment->paid_at?->toDateString() ?? now()->toDateString(),
                'description' => 'sangoPOS subscription invoice '.$invoice->invoice_number,
                'receipt_reference' => $payment->gateway_reference ?: $payment->payment_reference,
            ]);
        } finally {
            if ($previousTenant) {
                TenantContext::setTenant($previousTenant);
            } elseif ($previousTenantAllowsAll) {
                TenantContext::allowAllTenants();
            } else {
                TenantContext::clear();
            }

            if ($previousShop) {
                ShopContext::setShop($previousShop);
            } elseif ($previousShopsAllowAll) {
                ShopContext::allowAllShops();
            } else {
                ShopContext::clear();
            }
        }
    }

    /**
     * Record cash variance adjustment when closing a cashier shift.
     */
    public function recordCashierShiftReconciliation(CashierShift $shift): ?JournalEntry
    {
        if ($shift->variance === null || bccomp((string) $shift->variance, '0.00', 2) === 0) {
            return null;
        }

        $existing = JournalEntry::withoutGlobalScopes()
            ->where('tenant_id', $shift->tenant_id)
            ->where('reference_type', 'CashierShift')
            ->where('reference_id', (string) $shift->id)
            ->first();
        if ($existing) {
            return $existing;
        }

        $tenant = $shift->tenant ?? Tenant::findOrFail($shift->tenant_id);
        $this->seedChartOfAccounts($tenant);

        $accounts = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereIn('code', ['1010', '5030'])
            ->get()
            ->keyBy('code');

        $cashAccount = $accounts->get('1010');
        $varianceAccount = $accounts->get('5030');

        $variance = (string) $shift->variance;

        if (bccomp($variance, '0.00', 2) < 0) {
            // Cash shortage: Dr Cash Variance Expense, Cr Cash on Hand
            $shortageAmount = bcsub('0.00', $variance, 2);
            $lines = [
                [
                    'account_id' => $varianceAccount->id,
                    'debit' => $shortageAmount,
                    'credit' => '0.00',
                    'memo' => "Shift #{$shift->id} Cash Shortage",
                ],
                [
                    'account_id' => $cashAccount->id,
                    'debit' => '0.00',
                    'credit' => $shortageAmount,
                    'memo' => "Till deduction for shift variance (#{$shift->id})",
                ],
            ];
            $desc = "Cashier Shift #{$shift->id} Cash Shortage Adjustment";
        } else {
            // Cash overage: Dr Cash on Hand, Cr Cash Variance (reversal/income)
            $lines = [
                [
                    'account_id' => $cashAccount->id,
                    'debit' => $variance,
                    'credit' => '0.00',
                    'memo' => "Till overage addition for shift (#{$shift->id})",
                ],
                [
                    'account_id' => $varianceAccount->id,
                    'debit' => '0.00',
                    'credit' => $variance,
                    'memo' => "Shift #{$shift->id} Cash Overage",
                ],
            ];
            $desc = "Cashier Shift #{$shift->id} Cash Overage Adjustment";
        }

        return $this->recordJournalEntry(
            tenant: $tenant,
            lines: $lines,
            description: $desc,
            shop: $shift->shop,
            referenceType: 'CashierShift',
            referenceId: (string) $shift->id,
            user: $shift->user,
            entryDate: $shift->closed_at?->toDateString() ?? now()->toDateString()
        );
    }

    /**
     * Record a settled print job payment (or refund) in the double-entry ledger idempotently.
     */
    public function recordPrintJobPaymentJournal(PrintJobPayment $payment, ?PrintJob $job = null, ?User $actor = null): ?JournalEntry
    {
        if (! in_array($payment->status, ['paid', 'refunded'], true) || (int) $payment->amount === 0) {
            return null;
        }

        $job ??= PrintJob::withoutGlobalScopes()->find($payment->print_job_id);
        if (! $job) {
            return null;
        }

        $existing = JournalEntry::withoutGlobalScopes()
            ->where('tenant_id', $job->tenant_id)
            ->where('reference_type', 'PrintJobPayment')
            ->where('reference_id', (string) $payment->id)
            ->first();
        if ($existing) {
            return $existing;
        }

        $tenant = Tenant::findOrFail($job->tenant_id);
        $this->seedChartOfAccounts($tenant);

        $amountMajor = bcdiv((string) abs((int) $payment->amount), '100', 2);
        if (bccomp($amountMajor, '0.00', 2) <= 0) {
            return null;
        }

        $payCode = $this->paymentAccountCode((string) $payment->method);
        $accounts = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereIn('code', [$payCode, '4010'])
            ->get()
            ->keyBy('code');

        $payAccount = $accounts->get($payCode);
        $revenueAccount = $accounts->get('4010');
        if (! $payAccount || ! $revenueAccount) {
            return null;
        }

        $shop = Shop::withoutGlobalScopes()->find($job->shop_id);
        $user = $actor ?? ($payment->recorded_by ? User::withoutGlobalScopes()->find($payment->recorded_by) : null);
        $isRefund = $payment->kind === 'refund' || (int) $payment->amount < 0;
        $label = $payment->customer_receipt_number ?: "Print Job #{$job->job_number}";

        $lines = $isRefund
            ? [
                ['account_id' => $revenueAccount->id, 'debit' => $amountMajor, 'credit' => '0.00', 'memo' => "Print job refund {$label}"],
                ['account_id' => $payAccount->id, 'debit' => '0.00', 'credit' => $amountMajor, 'memo' => "Refund paid via {$payment->method} ({$label})"],
            ]
            : [
                ['account_id' => $payAccount->id, 'debit' => $amountMajor, 'credit' => '0.00', 'memo' => "Print job {$payment->kind} via {$payment->method} ({$label})"],
                ['account_id' => $revenueAccount->id, 'debit' => '0.00', 'credit' => $amountMajor, 'memo' => "Print job revenue {$job->job_number}"],
            ];

        return $this->recordJournalEntry(
            tenant: $tenant,
            lines: $lines,
            description: $isRefund ? "Print Job Refund #{$job->job_number}" : "Print Job Payment #{$job->job_number}",
            shop: $shop,
            referenceType: 'PrintJobPayment',
            referenceId: (string) $payment->id,
            user: $user,
            entryDate: $payment->paid_at?->toDateString() ?? $payment->created_at?->toDateString() ?? now()->toDateString()
        );
    }

    /**
     * Record printing material consumption (Dr COGS, Cr Inventory Asset) idempotently.
     */
    public function recordPrintJobMaterialJournal(PrintJobMaterial $material, ?PrintJob $job = null, ?User $actor = null): ?JournalEntry
    {
        if ((int) $material->line_total <= 0) {
            return null;
        }

        $job ??= PrintJob::withoutGlobalScopes()->find($material->print_job_id);
        if (! $job) {
            return null;
        }

        $existing = JournalEntry::withoutGlobalScopes()
            ->where('tenant_id', $job->tenant_id)
            ->where('reference_type', 'PrintJobMaterial')
            ->where('reference_id', (string) $material->id)
            ->first();
        if ($existing) {
            return $existing;
        }

        $tenant = Tenant::findOrFail($job->tenant_id);
        $this->seedChartOfAccounts($tenant);

        $amountMajor = bcdiv((string) $material->line_total, '100', 2);
        $accounts = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereIn('code', ['5010', '1050'])
            ->get()
            ->keyBy('code');

        $cogsAccount = $accounts->get('5010');
        $invAccount = $accounts->get('1050');
        if (! $cogsAccount || ! $invAccount) {
            return null;
        }

        $shop = Shop::withoutGlobalScopes()->find($job->shop_id);
        $user = $actor ?? ($material->recorded_by ? User::withoutGlobalScopes()->find($material->recorded_by) : null);

        return $this->recordJournalEntry(
            tenant: $tenant,
            lines: [
                ['account_id' => $cogsAccount->id, 'debit' => $amountMajor, 'credit' => '0.00', 'memo' => "Material cost for {$job->job_number}"],
                ['account_id' => $invAccount->id, 'debit' => '0.00', 'credit' => $amountMajor, 'memo' => "Inventory consumed for {$job->job_number}"],
            ],
            description: "Print Job Material Cost #{$job->job_number}",
            shop: $shop,
            referenceType: 'PrintJobMaterial',
            referenceId: (string) $material->id,
            user: $user,
            entryDate: $material->recorded_at?->toDateString() ?? $material->created_at?->toDateString() ?? now()->toDateString()
        );
    }

    /**
     * Reverse any posted ledger entries associated with a deleted print job idempotently.
     */
    public function reversePrintJobJournals(PrintJob $job, ?User $actor = null): void
    {
        $tenant = Tenant::findOrFail($job->tenant_id);
        $shop = $job->shop_id ? Shop::withoutGlobalScopes()->find($job->shop_id) : null;

        $paymentIds = PrintJobPayment::withoutGlobalScopes()
            ->where('print_job_id', $job->id)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $materialIds = PrintJobMaterial::query()
            ->where('print_job_id', $job->id)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $reversePairs = [
            ['PrintJobPayment', 'PrintJobPaymentDelete', $paymentIds],
            ['PrintJobMaterial', 'PrintJobMaterialDelete', $materialIds],
        ];

        foreach ($reversePairs as [$sourceType, $reversalType, $refIds]) {
            if ($refIds === []) {
                continue;
            }
            $originals = JournalEntry::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('reference_type', $sourceType)
                ->whereIn('reference_id', $refIds)
                ->where('status', 'posted')
                ->with('lines')
                ->get();

            foreach ($originals as $entry) {
                $alreadyReversed = JournalEntry::withoutGlobalScopes()
                    ->where('tenant_id', $tenant->id)
                    ->where('reference_type', $reversalType)
                    ->where('reference_id', (string) $entry->reference_id)
                    ->exists();
                if ($alreadyReversed || $entry->lines->count() < 2) {
                    continue;
                }

                $lines = $entry->lines->map(fn (JournalEntryLine $line): array => [
                    'account_id' => $line->account_id,
                    'debit' => (string) $line->credit,
                    'credit' => (string) $line->debit,
                    'memo' => "Deleted print job #{$job->job_number} reversal",
                ])->all();

                $this->recordJournalEntry(
                    tenant: $tenant,
                    lines: $lines,
                    description: "Reversal for Deleted Print Job #{$job->job_number}",
                    shop: $shop,
                    referenceType: $reversalType,
                    referenceId: (string) $entry->reference_id,
                    user: $actor,
                    entryDate: now()->toDateString()
                );
            }
        }
    }

    /**
     * Record a module payment or fee collection in the double-entry ledger idempotently.
     */
    public function recordModuleRevenueJournal(
        Tenant $tenant,
        ?Shop $shop,
        string $method,
        string $amount,
        string $description,
        string $referenceType,
        string $referenceId,
        ?User $user = null,
        ?string $entryDate = null,
        string $creditCode = '4010',
    ): ?JournalEntry {
        $amountStr = number_format((float) $amount, 2, '.', '');
        if (bccomp($amountStr, '0.00', 2) <= 0) {
            return null;
        }

        $existing = JournalEntry::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->first();
        if ($existing) {
            return $existing;
        }

        $this->seedChartOfAccounts($tenant);

        $debitCode = $this->paymentAccountCode($method);
        $accounts = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereIn('code', [$debitCode, $creditCode])
            ->get()
            ->keyBy('code');

        $debitAccount = $accounts->get($debitCode);
        $creditAccount = $accounts->get($creditCode);
        if (! $debitAccount || ! $creditAccount) {
            return null;
        }

        return $this->recordJournalEntry(
            tenant: $tenant,
            lines: [
                ['account_id' => $debitAccount->id, 'debit' => $amountStr, 'credit' => '0.00', 'memo' => "{$description} ({$method})"],
                ['account_id' => $creditAccount->id, 'debit' => '0.00', 'credit' => $amountStr, 'memo' => $description],
            ],
            description: $description,
            shop: $shop,
            referenceType: $referenceType,
            referenceId: $referenceId,
            user: $user,
            entryDate: $entryDate ?? now()->toDateString()
        );
    }

    /**
     * Record an Agrovet sale (cash/mpesa/credit + COGS/inventory) idempotently.
     */
    public function recordAgrovetSaleJournal(AgrovetSale $sale, ?User $user = null): ?JournalEntry
    {
        $amountStr = number_format((float) $sale->total_amount, 2, '.', '');
        if (bccomp($amountStr, '0.00', 2) <= 0) {
            return null;
        }

        $existing = JournalEntry::withoutGlobalScopes()
            ->where('tenant_id', $sale->tenant_id)
            ->where('reference_type', 'AgrovetSale')
            ->where('reference_id', (string) $sale->id)
            ->first();
        if ($existing) {
            return $existing;
        }

        $tenant = Tenant::findOrFail($sale->tenant_id);
        $this->seedChartOfAccounts($tenant);

        $debitCode = $this->paymentAccountCode((string) $sale->payment_type);
        $accounts = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereIn('code', [$debitCode, '4010', '5010', '1050'])
            ->get()
            ->keyBy('code');

        $debitAccount = $accounts->get($debitCode);
        $revAccount = $accounts->get('4010');
        if (! $debitAccount || ! $revAccount) {
            return null;
        }

        $lines = [
            ['account_id' => $debitAccount->id, 'debit' => $amountStr, 'credit' => '0.00', 'memo' => "Agrovet Sale #{$sale->sale_number} ({$sale->payment_type})"],
            ['account_id' => $revAccount->id, 'debit' => '0.00', 'credit' => $amountStr, 'memo' => "Agrovet Revenue #{$sale->sale_number}"],
        ];

        $sale->loadMissing('product.inventoryProduct');
        $invProduct = $sale->product?->inventoryProduct;
        if ($invProduct && (float) $invProduct->cost_price > 0) {
            $costStr = bcmul(number_format((float) $invProduct->cost_price, 2, '.', ''), number_format((float) $sale->quantity, 4, '.', ''), 2);
            if (bccomp($costStr, '0.00', 2) > 0 && $accounts->get('5010') && $accounts->get('1050')) {
                $lines[] = ['account_id' => $accounts->get('5010')->id, 'debit' => $costStr, 'credit' => '0.00', 'memo' => "Agrovet COGS #{$sale->sale_number}"];
                $lines[] = ['account_id' => $accounts->get('1050')->id, 'debit' => '0.00', 'credit' => $costStr, 'memo' => "Inventory Stock Deduction #{$sale->sale_number}"];
            }
        }

        $shop = $sale->shop_id ? Shop::withoutGlobalScopes()->find($sale->shop_id) : null;

        return $this->recordJournalEntry(
            tenant: $tenant,
            lines: $lines,
            description: "Agrovet Sale #{$sale->sale_number}",
            shop: $shop,
            referenceType: 'AgrovetSale',
            referenceId: (string) $sale->id,
            user: $user,
            entryDate: $sale->sold_at?->toDateString() ?? $sale->created_at?->toDateString() ?? now()->toDateString()
        );
    }

    /**
     * Ensure every posted operational transaction for a tenant is reflected in the double-entry ledger.
     */
    public function syncTenantLedger(Tenant $tenant): void
    {
        $tenantId = (int) $tenant->id;
        $this->seedChartOfAccounts($tenant);

        // 1. Heal historical voided Sale entries that have a posted SaleVoid reversal so nets equal 0.00
        $voidedSaleIdsWithPostedReversal = JournalEntry::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('reference_type', 'SaleVoid')
            ->where('status', 'posted')
            ->pluck('reference_id')
            ->all();

        if ($voidedSaleIdsWithPostedReversal !== []) {
            JournalEntry::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('reference_type', 'Sale')
                ->where('status', 'voided')
                ->whereIn('reference_id', $voidedSaleIdsWithPostedReversal)
                ->update(['status' => 'posted']);
        }

        $refTypes = [
            'Sale', 'SaleVoid', 'PrintJobPayment', 'PrintJobMaterial',
            'GymPayment', 'FleetPayment', 'GaragePayment', 'AgrovetSale',
            'AgrovetCreditRepayment', 'Parcel', 'CashierShift', 'Expense',
        ];
        $existingRefs = JournalEntry::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('reference_type', $refTypes)
            ->get(['reference_type', 'reference_id'])
            ->groupBy('reference_type')
            ->map(fn (Collection $rows): array => $rows->pluck('reference_id')->filter()->flip()->all());

        $missingIds = function (Collection $candidateIds, string $refType) use ($existingRefs): array {
            $recorded = $existingRefs->get($refType, []);

            return $candidateIds
                ->reject(fn ($id): bool => isset($recorded[(string) $id]))
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all();
        };

        // 2. Backfill completed/voided POS sales missing a Sale or SaleVoid journal entry
        $saleIds = Sale::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['completed', 'voided'])
            ->pluck('id');
        $missingSaleIds = $missingIds($saleIds, 'Sale');
        if ($missingSaleIds !== []) {
            $missingSales = Sale::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $missingSaleIds)
                ->with(['payments', 'items.product', 'shop', 'user', 'tenant'])
                ->get();
            foreach ($missingSales as $sale) {
                $this->recordSaleJournal($sale);
                if ($sale->status === 'voided') {
                    $this->voidSaleJournal($sale, $sale->user, (string) ($sale->void_reason ?? 'Voided sale'));
                }
            }
        }

        // 3. Backfill Print Job payments & material consumptions (for active non-deleted jobs)
        $printPayIds = PrintJobPayment::withoutGlobalScopes()
            ->join('print_jobs', 'print_job_payments.print_job_id', '=', 'print_jobs.id')
            ->where('print_job_payments.tenant_id', $tenantId)
            ->whereNull('print_jobs.deleted_at')
            ->whereIn('print_job_payments.status', ['paid', 'refunded'])
            ->where('print_job_payments.amount', '!=', 0)
            ->pluck('print_job_payments.id');
        $missingPrintPayIds = $missingIds($printPayIds, 'PrintJobPayment');
        if ($missingPrintPayIds !== []) {
            PrintJobPayment::withoutGlobalScopes()
                ->whereIn('id', $missingPrintPayIds)
                ->get()
                ->each(fn (PrintJobPayment $p) => $this->recordPrintJobPaymentJournal($p));
        }

        $printMatIds = PrintJobMaterial::query()
            ->join('print_jobs', 'print_job_materials.print_job_id', '=', 'print_jobs.id')
            ->where('print_jobs.tenant_id', $tenantId)
            ->whereNull('print_jobs.deleted_at')
            ->where('print_job_materials.line_total', '>', 0)
            ->pluck('print_job_materials.id');
        $missingPrintMatIds = $missingIds($printMatIds, 'PrintJobMaterial');
        if ($missingPrintMatIds !== []) {
            PrintJobMaterial::query()
                ->whereIn('id', $missingPrintMatIds)
                ->get()
                ->each(fn (PrintJobMaterial $m) => $this->recordPrintJobMaterialJournal($m));
        }

        // 4. Backfill Gym, Fleet, Garage, Agrovet, Parcel, Shift Variance
        $gymPayIds = GymPayment::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('amount', '>', 0)
            ->pluck('id');
        $missingGymPayIds = $missingIds($gymPayIds, 'GymPayment');
        if ($missingGymPayIds !== []) {
            GymPayment::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $missingGymPayIds)
                ->get()
                ->each(function (GymPayment $gp) use ($tenant): void {
                    $shop = $gp->shop_id ? Shop::withoutGlobalScopes()->find($gp->shop_id) : null;
                    $this->recordModuleRevenueJournal(
                        tenant: $tenant,
                        shop: $shop,
                        method: (string) $gp->method,
                        amount: (string) $gp->amount,
                        description: 'Gym Membership Payment '.($gp->reference ? "#{$gp->reference}" : "#{$gp->id}"),
                        referenceType: 'GymPayment',
                        referenceId: (string) $gp->id,
                        entryDate: $gp->paid_at?->toDateString() ?? $gp->created_at?->toDateString()
                    );
                });
        }

        $fleetPayIds = FleetPayment::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('amount', '>', 0)
            ->pluck('id');
        $missingFleetPayIds = $missingIds($fleetPayIds, 'FleetPayment');
        if ($missingFleetPayIds !== []) {
            FleetPayment::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $missingFleetPayIds)
                ->get()
                ->each(function (FleetPayment $fp) use ($tenant): void {
                    $shop = $fp->shop_id ? Shop::withoutGlobalScopes()->find($fp->shop_id) : null;
                    $this->recordModuleRevenueJournal(
                        tenant: $tenant,
                        shop: $shop,
                        method: (string) $fp->method,
                        amount: (string) $fp->amount,
                        description: 'Fleet Booking Payment '.($fp->reference ? "#{$fp->reference}" : "#{$fp->id}"),
                        referenceType: 'FleetPayment',
                        referenceId: (string) $fp->id,
                        entryDate: $fp->paid_at?->toDateString() ?? $fp->created_at?->toDateString()
                    );
                });
        }

        $garagePayIds = GaragePayment::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('amount', '>', 0)
            ->pluck('id');
        $missingGaragePayIds = $missingIds($garagePayIds, 'GaragePayment');
        if ($missingGaragePayIds !== []) {
            GaragePayment::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $missingGaragePayIds)
                ->get()
                ->each(function (GaragePayment $grp) use ($tenant): void {
                    $shop = $grp->shop_id ? Shop::withoutGlobalScopes()->find($grp->shop_id) : null;
                    $this->recordModuleRevenueJournal(
                        tenant: $tenant,
                        shop: $shop,
                        method: (string) $grp->method,
                        amount: (string) $grp->amount,
                        description: 'Garage Job Payment '.($grp->reference ? "#{$grp->reference}" : "#{$grp->id}"),
                        referenceType: 'GaragePayment',
                        referenceId: (string) $grp->id,
                        entryDate: $grp->paid_at?->toDateString() ?? $grp->created_at?->toDateString()
                    );
                });
        }

        $agrovetSaleIds = AgrovetSale::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('total_amount', '>', 0)
            ->pluck('id');
        $missingAgrovetSaleIds = $missingIds($agrovetSaleIds, 'AgrovetSale');
        if ($missingAgrovetSaleIds !== []) {
            AgrovetSale::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $missingAgrovetSaleIds)
                ->get()
                ->each(fn (AgrovetSale $as) => $this->recordAgrovetSaleJournal($as));
        }

        $agrovetRepIds = AgrovetCreditLedger::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('type', 'repayment')
            ->where('amount', '>', 0)
            ->pluck('id');
        $missingAgrovetRepIds = $missingIds($agrovetRepIds, 'AgrovetCreditRepayment');
        if ($missingAgrovetRepIds !== []) {
            AgrovetCreditLedger::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $missingAgrovetRepIds)
                ->get()
                ->each(function (AgrovetCreditLedger $rep) use ($tenant): void {
                    $shop = $rep->shop_id ? Shop::withoutGlobalScopes()->find($rep->shop_id) : null;
                    $this->recordModuleRevenueJournal(
                        tenant: $tenant,
                        shop: $shop,
                        method: (string) ($rep->method ?? 'cash'),
                        amount: (string) $rep->amount,
                        description: 'Agrovet Credit Repayment '.($rep->reference ? "#{$rep->reference}" : "#{$rep->id}"),
                        referenceType: 'AgrovetCreditRepayment',
                        referenceId: (string) $rep->id,
                        entryDate: $rep->created_at?->toDateString(),
                        creditCode: '1040'
                    );
                });
        }

        $parcelIds = Parcel::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('fee', '>', 0)
            ->pluck('id');
        $missingParcelIds = $missingIds($parcelIds, 'Parcel');
        if ($missingParcelIds !== []) {
            Parcel::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $missingParcelIds)
                ->get()
                ->each(function (Parcel $parcel) use ($tenant): void {
                    $shop = $parcel->origin_shop_id ? Shop::withoutGlobalScopes()->find($parcel->origin_shop_id) : null;
                    $user = $parcel->received_by ? User::withoutGlobalScopes()->find($parcel->received_by) : null;
                    $this->recordModuleRevenueJournal(
                        tenant: $tenant,
                        shop: $shop,
                        method: 'cash',
                        amount: (string) $parcel->fee,
                        description: "Parcel Waybill #{$parcel->tracking_number}",
                        referenceType: 'Parcel',
                        referenceId: (string) $parcel->id,
                        user: $user,
                        entryDate: $parcel->received_at?->toDateString() ?? $parcel->created_at?->toDateString()
                    );
                });
        }

        $shiftIds = CashierShift::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('status', 'closed')
            ->whereNotNull('variance')
            ->where('variance', '!=', 0)
            ->pluck('id');
        $missingShiftIds = $missingIds($shiftIds, 'CashierShift');
        if ($missingShiftIds !== []) {
            CashierShift::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $missingShiftIds)
                ->get()
                ->each(fn (CashierShift $shift) => $this->recordCashierShiftReconciliation($shift));
        }

        // 5. Backfill settled platform subscription payments into Expenses & Journal Entries
        $recordedPlatformPayIds = Expense::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNotNull('platform_payment_id')
            ->pluck('platform_payment_id')
            ->flip()
            ->all();

        $paidPlatformPayments = PlatformPayment::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'paid')
            ->where('amount', '>', 0)
            ->whereNotNull('platform_invoice_id')
            ->with('invoice.tenant')
            ->get();

        foreach ($paidPlatformPayments as $platformPayment) {
            if (! isset($recordedPlatformPayIds[$platformPayment->id]) && $platformPayment->invoice && $platformPayment->invoice->tenant) {
                $this->recordPlatformInvoiceExpense($platformPayment->invoice, $platformPayment);
            }
        }
    }

    private function paymentAccountCode(string $method): string
    {
        return match (strtolower(trim($method))) {
            'mpesa' => '1020',
            'card', 'bank', 'cheque' => '1030',
            'credit' => '1040',
            default => '1010',
        };
    }

    /**
     * Aggregate posted debit and credit sums per account for a tenant.
     *
     * @return Collection<int, object{account_id: int, total_debits: string|float, total_credits: string|float}>
     */
    private function postedSumsByAccount(int $tenantId, ?string $startDate = null, ?string $endDate = null): Collection
    {
        return JournalEntryLine::query()
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_entries.tenant_id', $tenantId)
            ->where('journal_entries.status', 'posted')
            ->when($startDate, fn ($q) => $q->whereDate('journal_entries.entry_date', '>=', $startDate))
            ->when($endDate, fn ($q) => $q->whereDate('journal_entries.entry_date', '<=', $endDate))
            ->groupBy('journal_entry_lines.account_id')
            ->select('journal_entry_lines.account_id')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) as total_debits, COALESCE(SUM(journal_entry_lines.credit), 0) as total_credits')
            ->get()
            ->keyBy('account_id');
    }

    /**
     * Compute Trial Balance proving sum(debit) == sum(credit).
     *
     * @return array{accounts: Collection<int, array{code: string, name: string, type: string, debit: string, credit: string}>, total_debit: string, total_credit: string, is_balanced: bool}
     */
    public function getTrialBalance(Tenant $tenant, ?string $asOfDate = null): array
    {
        $tenantId = (int) $tenant->id;
        $accounts = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->orderBy('code')
            ->get();

        $sums = $this->postedSumsByAccount($tenantId, null, $asOfDate);

        $rows = collect();
        $grandDebit = '0.00';
        $grandCredit = '0.00';

        foreach ($accounts as $account) {
            $totals = $sums->get($account->id);
            $totalDebit = number_format((float) ($totals?->total_debits ?? 0), 2, '.', '');
            $totalCredit = number_format((float) ($totals?->total_credits ?? 0), 2, '.', '');
            $openingBalance = number_format((float) $account->opening_balance, 2, '.', '');

            $debitBalance = '0.00';
            $creditBalance = '0.00';

            if ($account->isDebitNormal()) {
                $netBalance = bcadd(bcsub($totalDebit, $totalCredit, 2), $openingBalance, 2);
                if (bccomp($netBalance, '0.00', 2) >= 0) {
                    $debitBalance = $netBalance;
                } else {
                    $creditBalance = bcsub('0.00', $netBalance, 2);
                }
            } else {
                $creditNet = bcadd(bcsub($totalCredit, $totalDebit, 2), $openingBalance, 2);
                if (bccomp($creditNet, '0.00', 2) >= 0) {
                    $creditBalance = $creditNet;
                } else {
                    $debitBalance = bcsub('0.00', $creditNet, 2);
                }
            }

            if (bccomp($debitBalance, '0.00', 2) !== 0 || bccomp($creditBalance, '0.00', 2) !== 0) {
                $rows->push([
                    'code' => $account->code,
                    'name' => $account->name,
                    'type' => $account->type,
                    'debit' => $debitBalance,
                    'credit' => $creditBalance,
                ]);

                $grandDebit = bcadd($grandDebit, $debitBalance, 2);
                $grandCredit = bcadd($grandCredit, $creditBalance, 2);
            }
        }

        return [
            'accounts' => $rows,
            'total_debit' => $grandDebit,
            'total_credit' => $grandCredit,
            'is_balanced' => bccomp($grandDebit, $grandCredit, 2) === 0,
        ];
    }

    /**
     * Compute Profit and Loss (Income Statement).
     *
     * @return array{revenue_accounts: Collection, total_revenue: string, cogs_accounts: Collection, total_cogs: string, gross_profit: string, expense_accounts: Collection, total_expenses: string, net_profit: string}
     */
    public function getProfitAndLoss(Tenant $tenant, string $startDate, string $endDate): array
    {
        $tenantId = (int) $tenant->id;
        $accounts = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('type', ['revenue', 'expense'])
            ->orderBy('code')
            ->get();

        $sums = $this->postedSumsByAccount($tenantId, $startDate, $endDate);

        $revenueRows = collect();
        $cogsRows = collect();
        $expenseRows = collect();

        $totalRevenue = '0.00';
        $totalCogs = '0.00';
        $totalExpenses = '0.00';

        foreach ($accounts as $account) {
            $totals = $sums->get($account->id);
            $debit = number_format((float) ($totals?->total_debits ?? 0), 2, '.', '');
            $credit = number_format((float) ($totals?->total_credits ?? 0), 2, '.', '');

            if ($account->type === 'revenue') {
                // Revenue: Credit - Debit (contra revenues like discounts reduce revenue)
                $amount = bcsub($credit, $debit, 2);
                if (bccomp($amount, '0.00', 2) !== 0) {
                    $revenueRows->push([
                        'code' => $account->code,
                        'name' => $account->name,
                        'amount' => $amount,
                    ]);
                    $totalRevenue = bcadd($totalRevenue, $amount, 2);
                }
            } elseif ($account->sub_type === 'cogs') {
                $amount = bcsub($debit, $credit, 2);
                if (bccomp($amount, '0.00', 2) !== 0) {
                    $cogsRows->push([
                        'code' => $account->code,
                        'name' => $account->name,
                        'amount' => $amount,
                    ]);
                    $totalCogs = bcadd($totalCogs, $amount, 2);
                }
            } else {
                // Operating expenses: Debit - Credit
                $amount = bcsub($debit, $credit, 2);
                if (bccomp($amount, '0.00', 2) !== 0) {
                    $expenseRows->push([
                        'code' => $account->code,
                        'name' => $account->name,
                        'amount' => $amount,
                    ]);
                    $totalExpenses = bcadd($totalExpenses, $amount, 2);
                }
            }
        }

        $grossProfit = bcsub($totalRevenue, $totalCogs, 2);
        $netProfit = bcsub($grossProfit, $totalExpenses, 2);

        return [
            'revenue_accounts' => $revenueRows,
            'total_revenue' => $totalRevenue,
            'cogs_accounts' => $cogsRows,
            'total_cogs' => $totalCogs,
            'gross_profit' => $grossProfit,
            'expense_accounts' => $expenseRows,
            'total_expenses' => $totalExpenses,
            'net_profit' => $netProfit,
        ];
    }

    /**
     * Compute Balance Sheet (Assets = Liabilities + Equity).
     *
     * @return array{asset_accounts: Collection, total_assets: string, liability_accounts: Collection, total_liabilities: string, equity_accounts: Collection, retained_earnings: string, total_equity: string, is_balanced: bool}
     */
    public function getBalanceSheet(Tenant $tenant, ?string $asOfDate = null): array
    {
        $tenantId = (int) $tenant->id;
        $accounts = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('type', ['asset', 'liability', 'equity'])
            ->orderBy('code')
            ->get();

        $sums = $this->postedSumsByAccount($tenantId, null, $asOfDate);

        $assetRows = collect();
        $liabilityRows = collect();
        $equityRows = collect();

        $totalAssets = '0.00';
        $totalLiabilities = '0.00';
        $totalEquityBase = '0.00';

        foreach ($accounts as $account) {
            $totals = $sums->get($account->id);
            $debit = number_format((float) ($totals?->total_debits ?? 0), 2, '.', '');
            $credit = number_format((float) ($totals?->total_credits ?? 0), 2, '.', '');
            $openingBalance = number_format((float) $account->opening_balance, 2, '.', '');

            if ($account->type === 'asset') {
                $amount = bcadd(bcsub($debit, $credit, 2), $openingBalance, 2);
                if (bccomp($amount, '0.00', 2) !== 0) {
                    $assetRows->push(['code' => $account->code, 'name' => $account->name, 'amount' => $amount]);
                    $totalAssets = bcadd($totalAssets, $amount, 2);
                }
            } elseif ($account->type === 'liability') {
                $amount = bcadd(bcsub($credit, $debit, 2), $openingBalance, 2);
                if (bccomp($amount, '0.00', 2) !== 0) {
                    $liabilityRows->push(['code' => $account->code, 'name' => $account->name, 'amount' => $amount]);
                    $totalLiabilities = bcadd($totalLiabilities, $amount, 2);
                }
            } elseif ($account->type === 'equity') {
                $amount = bcadd(bcsub($credit, $debit, 2), $openingBalance, 2);
                if (bccomp($amount, '0.00', 2) !== 0) {
                    $equityRows->push(['code' => $account->code, 'name' => $account->name, 'amount' => $amount]);
                    $totalEquityBase = bcadd($totalEquityBase, $amount, 2);
                }
            }
        }

        // Net income from inception to asOfDate flows into Retained Earnings
        $pnl = $this->getProfitAndLoss($tenant, '1970-01-01', $asOfDate ?? now()->toDateString());
        $retainedEarnings = $pnl['net_profit'];

        $totalEquity = bcadd($totalEquityBase, $retainedEarnings, 2);
        $totalLiabAndEquity = bcadd($totalLiabilities, $totalEquity, 2);

        return [
            'asset_accounts' => $assetRows,
            'total_assets' => $totalAssets,
            'liability_accounts' => $liabilityRows,
            'total_liabilities' => $totalLiabilities,
            'equity_accounts' => $equityRows,
            'retained_earnings' => $retainedEarnings,
            'total_equity' => $totalEquity,
            'total_liabilities_and_equity' => $totalLiabAndEquity,
            'is_balanced' => bccomp($totalAssets, $totalLiabAndEquity, 2) === 0,
        ];
    }
}
