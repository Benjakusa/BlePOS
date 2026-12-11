<?php

namespace App\Services;

use App\Models\TenantPermission;

class TenantPermissionGuide
{
    /** @return array<string, string> Tenant inventory setting => detailed explanation. */
    public function inventorySettingDetails(): array
    {
        return [
            'Inventory module' => 'Turns the tenant inventory area on or off where the tenant’s industry or enabled modules make it available. This is a tenant-wide feature switch, not an employee permission; staff still need the appropriate Inventory or other role permissions.',
            'Direct product stock deduction' => 'Configures the tenant to use direct stock deduction for stock-tracked products sold through POS. The setting concerns how tenant inventory is configured; it does not grant the staff member permission to create sales or view stock.',
            'Recipes / ingredient deductions' => 'Configures recipe-based products and ingredient stock deductions for the tenant. When available, product setup can classify items for recipe consumption; staff actions remain governed by their assigned role permissions.',
            'Bills of materials' => 'Configures bill-of-materials workflows for products made from components. It is intended for businesses that assemble or manufacture items and does not by itself grant staff permission to create or edit those records.',
            'Production' => 'Configures production workflows associated with manufacturing or preparing inventory items. Availability also depends on the tenant’s business modules; this switch does not assign production access to an employee.',
            'Service consumption' => 'Configures inventory consumption for services, such as parts or materials used while completing a service. Staff need the relevant service and inventory role permissions to perform their assigned work.',
            'Unit conversions' => 'Configures use of different purchase, sale, and base units when recording or consuming stock. Conversions depend on units and conversion rules being set up for the tenant.',
            'Batch tracking' => 'Configures inventory batch or lot tracking so stock can be associated with a batch identifier. Batch entry and viewing remain subject to the tenant’s available inventory screens and staff permissions.',
            'Expiry tracking' => 'Configures expiry-date tracking for inventory where applicable. Expiry data and any related alerts or controls depend on the enabled workflow and the tenant’s product records.',
            'Multiple locations' => 'Configures inventory across more than one business location. Staff access to a specific location remains limited by their assigned shop access and role permissions.',
            'Negative stock' => 'Allows stock balances to go below zero when an operation would otherwise consume more than the recorded on-hand quantity. This can create negative balances that need later reconciliation, so enable it only when the business accepts that behavior.',
        ];
    }

    /** @return array<string, string> Permission name => detailed explanation. */
    public function details(): array
    {
        return [
            'pos.sale.create' => 'Open the point-of-sale checkout and create and complete sales in the modes enabled for the tenant. This does not grant permission to void completed sales or view the full sales history.',
            'pos.sales.view' => 'View sales history and open sale receipts to review what was sold and how a sale was recorded. This permission does not allow changing or voiding those sales.',
            'pos.sale.void' => 'Void a completed sale through the sale reversal workflow. Voiding changes the sale record and may reverse related stock or payment effects; it is a sensitive action and does not grant general access to accounting.',
            'shifts.view' => 'View cashier shift records, including shift status and reconciliation information. It does not allow opening, reconciling, or closing a shift.',
            'shifts.manage' => 'Open cashier shifts, enter counted amounts, reconcile expected and counted totals, and close shifts. This affects cash-control records; it does not by itself grant access to sales or accounting reports.',
            'catalog.products.manage' => 'Create and edit sellable catalogue products, including the details used by the point of sale. Inventory product and stock-receiving workflows are controlled separately by Inventory permissions.',
            'catalog.categories.manage' => 'Create and edit product categories used to organize the sellable catalogue. This does not grant permission to create or edit products.',
            'inventory.view' => 'View inventory products, on-hand quantities, stock movements, and inventory screens enabled for the tenant, such as recipes or batch views. It does not permit changing stock.',
            'inventory.receive' => 'Create or edit inventory product records and record incoming stock at an authorized location, including receipt details such as supplier, cost, batch, and expiry when those fields are available. It does not permit manual stock corrections.',
            'inventory.adjust' => 'Set stock to a physical count and record adjustments such as waste, damage, returns, or internal use. This permission also allows editing recipe versions where that workflow is enabled.',
            'accounting.view' => 'View accounting ledgers and accounting reports available to the tenant. This exposes financial information but does not grant permission to post or edit accounting entries.',
            'reports.sales.view' => 'View sales and operational analytics reports available to the tenant. Report contents follow the tenant’s enabled modules and data access rules.',
            'users.manage' => 'Create and edit staff accounts, assign roles, and manage role permissions. Assigning a role grants that staff member the combined permissions in the role; use care when granting this permission.',
            'shops.all.manage' => 'Manage business branches across the tenant, including branch setup and administration. This is broader than working at one assigned shop and should be limited to trusted managers.',
            'parcel.view' => 'Open parcel records and review their recorded status and details. It does not allow receiving, dispatching, or marking parcels delivered.',
            'parcel.receive' => 'Record incoming parcels in the delivery workflow. It does not grant dispatch or delivery-completion actions.',
            'parcel.dispatch' => 'Prepare and record parcels as dispatched from the business. It does not grant permission to confirm final delivery.',
            'parcel.deliver' => 'Record that a parcel has been delivered. It does not grant general parcel setup or dispatch access.',
            'gym.member.manage' => 'Create and update gym member records and their profile details. Subscription and attendance actions have separate permissions.',
            'gym.view' => 'Open the gym operations workspace and its available gym screens. Specific changes to members, subscriptions, classes, check-ins, and trainers require their matching permissions.',
            'gym.subscription.manage' => 'Create and manage membership plans and member subscriptions, including subscription changes and renewals available in the gym workflow.',
            'gym.class.manage' => 'Create and manage gym classes and class bookings, including the class schedule and booking records.',
            'gym.checkin.manage' => 'Record and manage member check-ins and attendance. This does not grant permission to change member profiles or subscriptions.',
            'gym.trainer.manage' => 'Create and manage trainer records used by the gym, including trainer details and assignments available in the workspace.',
            'print.job.create' => 'Create print jobs and move them through the basic job workflow where permitted. Separate permissions control quote approval, payments, production, completion, cancellation, and pricing overrides.',
            'print.job.edit' => 'Edit print job details, client assignment, and line items. Assign only to tenant administrators.',
            'print.job.delete' => 'Delete print jobs and reverse associated inventory or ledger records. Assign only to tenant administrators.',
            'printing.view' => 'Open the printing operations workspace. This provides workspace access only; individual print actions remain controlled by their specific permissions.',
            'print.job.approve' => 'Approve or advance print jobs through workflow stages that require job approval. It does not grant authority to override prices or record payments.',
            'print.quote.manage' => 'Create and manage customer print quotes and their quote records. Approval of quote pricing or deposit requirements is controlled separately.',
            'print.material.manage' => 'Manage print materials used by the printing operation, including their inventory records. This does not grant general inventory access to other product categories.',
            'print.payment.record' => 'Record deposits and payments against printing jobs. This changes payment records but does not grant permission to cancel a job or issue a refund.',
            'print.view' => 'View print jobs, work orders, and printing reports. It is read-only access to those records.',
            'print.create' => 'Create print work orders and quotes from the printing workflow. Pricing approvals and payment recording remain controlled by separate permissions.',
            'print.approve' => 'Approve print quotes and their deposit requirements before work proceeds where approval is required. This is distinct from advancing production stages.',
            'print.production' => 'Manage production progress, finishing, holds, and rework for print jobs. It does not by itself mark a job collected or complete.',
            'print.override.approve' => 'Approve and apply print job price overrides. Grant this only to tenant administrators.',
            'print.complete' => 'Mark a print job as collected and completed. This closes the operational job workflow and should be used only after the handover is complete.',
            'print.cancel' => 'Cancel print jobs and process refunds through the cancellation workflow. This can affect customer and payment records, so grant it only to trusted staff.',
            'print.override_price' => 'Override a server-calculated price for print job items. This can change the amount charged and should be granted sparingly.',
            'print.manage_pricing' => 'Create and edit print pricing rules, rate cards, and related pricing settings that affect future job quotes.',
            'print.manage_clients' => 'Create and update client records used by printing jobs and quotes. This does not grant print-job or payment permissions.',
            'agrovet.product.manage' => 'Create and manage products in the agrovet workspace. Inventory receipt and stock correction actions remain controlled by Inventory permissions.',
            'agrovet.view' => 'Open the agrovet operations workspace and view the agrovet screens allowed by the tenant configuration.',
            'agrovet.customer.manage' => 'Create and update agrovet customer records used for sales and credit operations.',
            'agrovet.sales.manage' => 'Create agrovet sales and view the agrovet sales records available in that workspace. It does not grant approval of credit operations.',
            'agrovet.credit.grant' => 'Manage agrovet customer credit ledgers and record repayments. Credit approvals use a separate permission.',
            'agrovet.credit.approve' => 'Approve credit operations that require approval in the agrovet workflow. This is a higher-trust action and should be assigned separately from routine sales work.',
            'agrovet.purchase.manage' => 'Manage supplier purchase records in the agrovet workspace, including recording purchases and their details.',
            'agrovet.report.view' => 'View agrovet operational reports. It does not grant permission to change sales, purchases, or credit records.',
            'garage.job.manage' => 'Create and manage vehicle repair jobs and their service progress in the garage workspace.',
            'garage.view' => 'Open the garage operations workspace. Editing customers, vehicles, jobs, estimates, parts, payments, or mechanics requires the corresponding permission.',
            'garage.estimate.approve' => 'Create and approve garage estimates for repair work. Approval can authorize work or quoted amounts in the garage process.',
            'garage.part.manage' => 'Manage garage parts and record part use against repair jobs. This is specific to garage parts and does not grant all inventory controls.',
            'garage.payment.record' => 'Record payments against garage repair jobs. This changes payment records but does not grant accounting-ledger access.',
            'garage.mechanic.manage' => 'Create and manage mechanic records used to assign work in the garage.',
            'garage.vehicle.manage' => 'Create and update customer vehicle records in the garage workspace.',
            'garage.customer.manage' => 'Create and update customer records used by the garage workflow.',
            'fleet.vehicle.manage' => 'Create and update vehicles in the fleet register, including the details used by fleet operations.',
            'fleet.view' => 'Open the fleet operations workspace and view fleet screens available to the tenant. Specific changes require their matching fleet permissions.',
            'fleet.booking.manage' => 'Create and manage vehicle bookings and booking customer details in the fleet workflow.',
            'fleet.inspection.manage' => 'Record and manage vehicle inspection information for fleet operations.',
            'fleet.payment.manage' => 'Record and manage booking payments, including permitted payment reversals or refunds in the fleet workflow.',
            'fleet.maintenance.manage' => 'Create and manage fleet vehicle maintenance records and related operational details.',
        ];
    }

    public function descriptionFor(TenantPermission $permission): string
    {
        return $this->details()[$permission->name] ?? $permission->description ?? 'No additional permission details are available.';
    }
}
