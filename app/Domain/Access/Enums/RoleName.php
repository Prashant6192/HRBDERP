<?php

declare(strict_types=1);

namespace App\Domain\Access\Enums;

use App\Domain\Access\PermissionCatalogue;

/**
 * The roles shipped with the ERP, and the permissions each one carries.
 *
 * These are the starting positions, not a straitjacket: an administrator can
 * edit any role's permissions in the Roles screen, and can create new roles.
 * Re-running the role seeder restores the defaults defined here.
 *
 * Super Admin is deliberately absent from the permission mapping — it is
 * granted everything by a Gate::before hook (see AuthServiceProvider) rather
 * than by holding thousands of individual permission rows.
 */
enum RoleName: string
{
    case SuperAdmin = 'Super Admin';
    case Owner = 'Owner';
    case Director = 'Director';
    case Management = 'Management';
    case FactoryManager = 'Factory Manager';
    case ProductionManager = 'Production Manager';
    case WarehouseManager = 'Warehouse Manager';
    case PurchaseManager = 'Purchase Manager';
    case QcManager = 'QC Manager';
    case AccountsManager = 'Accounts Manager';
    case MarketingManager = 'Marketing Manager';
    case EcommerceManager = 'E-commerce Manager';
    case SalesManager = 'Sales Manager';
    case DispatchManager = 'Dispatch Manager';
    case BrandManager = 'Brand Manager';
    case Designer = 'Designer';
    case Viewer = 'Viewer';

    // Shop-floor roles: one job, one set of screens. Everything else in the
    // ERP is hidden from them and, more importantly, closed to them.
    case QcExecutive = 'QC Executive';
    case StoreExecutive = 'Store Executive';
    case PackagingExecutive = 'Packaging Executive';
    case ProductionOperator = 'Production Operator';

    // Outside the company: the agency that runs the marketplace accounts.
    case EcommerceAgency = 'E-commerce Agency';

    /**
     * Whether this role bypasses individual permission checks entirely.
     */
    public function isSuperAdmin(): bool
    {
        return $this === self::SuperAdmin;
    }

    /**
     * A short description shown in the role editor.
     */
    public function description(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Unrestricted access, including roles, permissions and settings. Reserved for the system administrator.',
            self::Owner => 'Full visibility of the business including formulations, costing and every report.',
            self::Director => 'Board-level oversight with approval authority across production, procurement and formulations.',
            self::Management => 'Cross-department visibility and approval authority, without administration rights.',
            self::FactoryManager => 'Runs the plant: production, inventory, quality and the formulations needed to manufacture.',
            self::ProductionManager => 'Creates and runs manufacturing orders and consumes materials against them.',
            self::WarehouseManager => 'Receives, adjusts and transfers stock, and maintains warehouse master data.',
            self::PurchaseManager => 'Raises and approves purchase orders and maintains vendors and prices.',
            self::QcManager => 'Approves or rejects material and batch quality, and holds stock from release.',
            self::AccountsManager => 'Costing, pricing and financial reporting.',
            self::MarketingManager => 'Brand, product presentation and marketing reporting.',
            self::EcommerceManager => 'Marketplace listings, imports and reconciliation.',
            self::SalesManager => 'Sales orders, customers and sales reporting.',
            self::DispatchManager => 'Sends finished goods out: writes up consignments from the finished goods store, records the invoice and e-invoice, and lets the goods leave. Nothing else.',
            self::BrandManager => 'Product master and brand-level reporting.',
            self::Designer => 'Packaging artwork and product imagery. No access to formulations or costing.',
            self::Viewer => 'Read-only access to operational data. No formulations.',
            self::QcExecutive => 'Works the QC Checkpoint only: inspects, approves, rejects and prints QC slips. Cannot touch batches, orders or stock.',
            self::StoreExecutive => 'Receives deliveries, books stock in and prints batch stickers for the stores they are assigned to. No planning or production.',
            self::PackagingExecutive => 'Packs finished batches: sees orders ready to pack, records packaging consumption and completion. Nothing else.',
            self::ProductionOperator => 'Runs the kettle: sees approved orders, starts them and records consumption. No approvals, no planning.',
            self::EcommerceAgency => 'The outside agency running the marketplace accounts: uploads the day\'s label PDFs for the brands it is given and sees what became of them. Cannot remove an upload, cancel or correct a parcel. Sees nothing else: no dashboard, no stock, no prices, no products.',
        };
    }

    /**
     * The permissions granted to this role by default.
     *
     * Patterns ending in ".*" expand to every ability of that module, so a
     * role keeps pace with abilities added to a module later.
     *
     * @return list<string>
     */
    public function permissions(): array
    {
        return PermissionCatalogue::expand($this->permissionPatterns());
    }

    /**
     * @return list<string>
     */
    private function permissionPatterns(): array
    {
        return match ($this) {

            // Granted everything through Gate::before; listed for completeness
            // so that the Roles screen shows the role as all-encompassing.
            self::SuperAdmin => ['*'],

            self::Owner => ['*'],

            self::Director => [
                'user.view', 'audit.view', 'audit.export', 'department.view',
                'facility.view', 'warehouse.view', 'product.view', 'raw_material.view',
                'packaging_material.view', 'vendor.view', 'client.view', 'uom.view',
                'inventory.view', 'inventory.approve_transfer', 'inventory.export',
                'formula.view', 'formula.approve', 'formula.export',
                'planning.view', 'planning.approve', 'planning.cancel', 'planning.export',
                'production.view', 'production.approve', 'production.cancel', 'production.export',
                'purchase.view', 'purchase.approve', 'purchase.export',
                'qc.view', 'sales.view', 'sales.export',
                'dispatch.view', 'dispatch.export',
                'marketplace.view', 'costing.view', 'costing.export',
                'packing.view', 'packing.dashboard', 'packing.export',
                'report.view', 'assistant.view', 'report.export',
                'approval.view', 'approval.act',
                'document.*',
            ],

            self::Management => [
                'user.view', 'department.view', 'audit.view',
                'facility.view', 'warehouse.view', 'product.view', 'raw_material.view',
                'packaging_material.view', 'vendor.view', 'uom.view',
                'client.view', 'client.create', 'client.edit',
                'inventory.view', 'inventory.approve_transfer', 'inventory.export',
                'formula.view',
                'planning.view', 'planning.approve',
                'production.view', 'production.approve', 'production.export',
                'purchase.view', 'purchase.approve', 'purchase.export',
                'qc.view', 'sales.view', 'marketplace.view',
                'dispatch.view', 'dispatch.export',
                'costing.view', 'report.view', 'assistant.view', 'report.export',
                'approval.view', 'approval.act',
                'document.view',
            ],

            self::FactoryManager => [
                'facility.view', 'warehouse.view', 'product.view', 'raw_material.view',
                'packaging_material.view', 'vendor.view', 'uom.view',
                'client.view', 'client.create', 'client.edit',
                'inventory.*',
                'formula.view', 'formula.create', 'formula.edit', 'formula.import', 'formula.export',
                'planning.*',
                'production.*',
                // The plant head alone may key a goods receipt in by hand.
                'purchase.view', 'purchase.create', 'purchase.edit', 'purchase.receive', 'purchase.receive_manual',
                'qc.view', 'qc.create', 'qc.approve', 'qc.reject',
                'costing.view', 'report.view', 'assistant.view', 'report.export',
                'approval.view', 'approval.act',
                'document.*',
            ],

            self::ProductionManager => [
                'facility.view', 'warehouse.view', 'product.view', 'raw_material.view',
                'packaging_material.view', 'uom.view', 'client.view',
                'inventory.view', 'inventory.reserve', 'inventory.consume',
                'formula.view',
                'planning.view', 'planning.create', 'planning.edit', 'planning.export',
                'production.view', 'production.create', 'production.edit', 'production.consume', 'production.export',
                'qc.view', 'report.view', 'assistant.view',
                'approval.view',
                'document.view',
            ],

            self::WarehouseManager => [
                'facility.view', 'warehouse.*', 'product.view', 'raw_material.view',
                'packaging_material.view', 'uom.view', 'client.view',
                'inventory.view', 'inventory.receive', 'inventory.adjust', 'inventory.reverse',
                'inventory.count', 'inventory.approve_count',
                'inventory.transfer', 'inventory.receive_transfer',
                'inventory.opening_stock', 'inventory.export',
                'purchase.view', 'purchase.receive',
                'planning.view', 'production.view', 'qc.view',
                'report.view', 'assistant.view', 'report.export',
                'approval.view',
                'document.view',
                // Running the depot's online orders: print the labels, pack by
                // scan, hand over to the courier, receive returns. SKU mapping,
                // brands and uploads stay with the Dispatch Manager.
                'marketplace.view', 'marketplace.print', 'marketplace.pack',
                'marketplace.handover', 'marketplace.return',
                // The depot's packing evidence: look, pass a held packing,
                // let one go with a reason, and the cameras' setup.
                'packing.view', 'packing.dashboard', 'packing.export', 'packing.dispute',
                'packing.review', 'packing.override', 'packing.configure',
            ],

            self::PurchaseManager => [
                'vendor.*',

                // Procurement owns the material masters: they are the ones who
                // onboard a new material or component when they source it.
                // Deletion is deliberately withheld — a material with purchase
                // history is deactivated, not removed.
                'raw_material.view', 'raw_material.create', 'raw_material.edit',
                'raw_material.export', 'raw_material.import',
                'packaging_material.view', 'packaging_material.create',
                'packaging_material.edit', 'packaging_material.export',
                'packaging_material.import',

                'product.view', 'facility.view', 'warehouse.view', 'uom.view', 'client.view',
                'inventory.view',
                'planning.view', 'planning.export',
                // Everything in procurement except keying a goods receipt in
                // by hand, which stays with the plant head.
                'purchase.view', 'purchase.create', 'purchase.edit', 'purchase.approve', 'purchase.receive', 'purchase.export',
                'costing.view',
                'report.view', 'assistant.view', 'report.export',
                'approval.view', 'approval.act',
            ],

            self::QcManager => [
                'facility.view', 'warehouse.view', 'product.view', 'raw_material.view',
                'packaging_material.view', 'vendor.view', 'client.view', 'uom.view',
                'inventory.view',
                'formula.view',
                'production.view',
                'purchase.view',
                'qc.*',
                'report.view', 'assistant.view', 'report.export',
                'approval.view', 'approval.act',
                'document.view', 'document.create', 'document.approve', 'document.withdraw',
            ],

            self::AccountsManager => [
                'vendor.view', 'product.view', 'raw_material.view',
                'packaging_material.view', 'facility.view', 'warehouse.view', 'uom.view', 'client.view',
                'inventory.view', 'inventory.export',
                'production.view',
                'purchase.view', 'purchase.export',
                'sales.view', 'sales.export',
                // The depot's accountant prints the day's labels.
                'marketplace.view', 'marketplace.print', 'marketplace.export',
                'costing.*',
                'dispatch.view', 'dispatch.export',
                'report.view', 'assistant.view', 'report.export',
                'approval.view',
            ],

            self::MarketingManager => [
                'product.view', 'product.edit', 'client.view',
                'sales.view', 'sales.export',
                'marketplace.view',
                'report.view', 'assistant.view', 'report.export',
            ],

            self::EcommerceManager => [
                'product.view',
                'inventory.view',
                'sales.view', 'sales.create', 'sales.edit', 'sales.export',
                'marketplace.*',
                // Answering marketplace disputes with the packing proof.
                'packing.view', 'packing.dashboard', 'packing.export', 'packing.dispute',
                'dispatch.view',
                'report.view', 'assistant.view', 'report.export',
            ],

            self::SalesManager => [
                'product.view', 'client.*',
                'inventory.view',
                'sales.*',
                'dispatch.view', 'dispatch.export',
                'marketplace.view',
                'report.view', 'assistant.view', 'report.export',
            ],

            // The gate. Everything a consignment needs and nothing of what
            // made it: no planning, no production, no formulas.
            self::DispatchManager => [
                'facility.view', 'warehouse.view', 'product.view', 'client.view', 'uom.view',
                'inventory.view',
                'dispatch.*',
                // Marketplace parcels leave through the same gate.
                'marketplace.*',
                'packing.*',
                'report.view', 'assistant.view',
                'document.view',
            ],

            self::BrandManager => [
                'product.view', 'product.create', 'product.edit', 'product.export',
                'packaging_material.view',
                'sales.view', 'marketplace.view',
                'report.view', 'assistant.view',
            ],

            self::Designer => [
                'product.view',
                'packaging_material.view',
                // Artwork versions are controlled documents; approval stays with QC and the plant head.
                'document.view', 'document.create',
            ],

            self::Viewer => [
                'facility.view', 'warehouse.view', 'product.view', 'raw_material.view',
                'packaging_material.view', 'vendor.view', 'client.view', 'uom.view',
                'inventory.view', 'production.view', 'purchase.view',
                'qc.view', 'sales.view', 'report.view',
            ],

            // Only the QC Checkpoint. The batch sticker is theirs to print;
            // the receipt, the order and the stores are not theirs to open.
            self::QcExecutive => [
                'qc.view', 'qc.create', 'qc.approve', 'qc.reject',
            ],

            // Receiving and the stores. Where they may act is narrowed further
            // by their facility and store assignments.
            self::StoreExecutive => [
                'facility.view', 'warehouse.view',
                'raw_material.view', 'packaging_material.view', 'product.view', 'uom.view',
                // A vendor not yet on file is added from the bill on the receipt screen.
                'vendor.view', 'vendor.create', 'client.view',
                'inventory.view', 'inventory.receive', 'inventory.count', 'inventory.transfer', 'inventory.receive_transfer',
                'purchase.view', 'purchase.create', 'purchase.receive',
                'qc.view',
                // Packing marketplace parcels by scanning their labels, and
                // handing them to the courier.
                'marketplace.view', 'marketplace.pack', 'marketplace.handover', 'marketplace.return',
            ],

            // Batches to pack: consumption of packaging and completion of the
            // order. Raw material issue and approvals stay with production.
            self::PackagingExecutive => [
                'product.view', 'packaging_material.view', 'uom.view',
                'production.view', 'production.consume',
            ],

            // The kettle: start an approved order and record what went in.
            self::ProductionOperator => [
                'raw_material.view', 'uom.view',
                'production.view', 'production.consume',
            ],

            // Upload the brand's labels and follow its parcels. Which brands
            // is set on the user; see BrandAccess.
            self::EcommerceAgency => [
                'marketplace.view', 'marketplace.upload',
            ],
        };
    }

    /**
     * @return list<self>
     */
    public static function all(): array
    {
        return self::cases();
    }
}
