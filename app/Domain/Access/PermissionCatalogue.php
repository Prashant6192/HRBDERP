<?php

declare(strict_types=1);

namespace App\Domain\Access;

use InvalidArgumentException;

/**
 * The single source of truth for every permission the ERP recognises.
 *
 * Permissions are named "<module>.<ability>" — for example "inventory.receive"
 * or "formula.approve". Nothing outside this class may invent a permission
 * name: the seeder builds the permission table from here, roles are defined in
 * terms of these names, and the test suite asserts that every permission
 * referenced in a policy or route actually exists.
 *
 * Adding a module or ability is therefore a one-line change here, followed by
 * `php artisan erp:sync-permissions`.
 */
final class PermissionCatalogue
{
    /**
     * Abilities shared by most master-data modules.
     *
     * @var list<string>
     */
    private const CRUD = ['view', 'create', 'edit', 'delete', 'export'];

    /**
     * Every module, its human label, the navigation group it belongs to, and
     * the abilities it supports.
     *
     * @var array<string, array{label: string, group: string, abilities: list<string>}>
     */
    public const MODULES = [

        // ---- Administration ------------------------------------------------
        'user' => [
            'label' => 'Users',
            'group' => 'Administration',
            'abilities' => ['view', 'create', 'edit', 'delete', 'export', 'impersonate', 'assign_facility', 'assign_store'],
        ],
        'role' => [
            'label' => 'Roles & Permissions',
            'group' => 'Administration',
            'abilities' => ['view', 'create', 'edit', 'delete'],
        ],
        'department' => [
            'label' => 'Departments',
            'group' => 'Administration',
            'abilities' => ['view', 'create', 'edit', 'delete'],
        ],
        'audit' => [
            'label' => 'Audit Log',
            'group' => 'Administration',
            'abilities' => ['view', 'export'],
        ],
        'setting' => [
            'label' => 'Settings',
            'group' => 'Administration',
            'abilities' => ['view', 'edit'],
        ],

        // ---- Master data ---------------------------------------------------
        'facility' => [
            'label' => 'Facilities',
            'group' => 'Master Data',
            'abilities' => ['view', 'create', 'edit', 'deactivate', 'export'],
        ],
        'warehouse' => [
            'label' => 'Stores',
            'group' => 'Master Data',
            'abilities' => [...self::CRUD, 'deactivate'],
        ],
        'product' => [
            'label' => 'Product Master',
            'group' => 'Master Data',
            'abilities' => [...self::CRUD, 'import'],
        ],
        'raw_material' => [
            'label' => 'Raw Materials',
            'group' => 'Master Data',
            'abilities' => [...self::CRUD, 'import'],
        ],
        'packaging_material' => [
            'label' => 'Packaging Materials',
            'group' => 'Master Data',
            'abilities' => [...self::CRUD, 'import'],
        ],
        'vendor' => [
            'label' => 'Vendors',
            'group' => 'Master Data',
            'abilities' => self::CRUD,
        ],
        // Third-party / contract manufacturing clients: whom a batch is made
        // for, whose material sits in the store, whose formula it is.
        'client' => [
            'label' => 'Contract Clients',
            'group' => 'Master Data',
            'abilities' => self::CRUD,
        ],
        'uom' => [
            'label' => 'Units of Measure',
            'group' => 'Master Data',
            'abilities' => ['view', 'create', 'edit', 'delete'],
        ],

        // ---- Operations ----------------------------------------------------
        'inventory' => [
            'label' => 'Inventory',
            'group' => 'Operations',
            'abilities' => [
                'view', 'receive', 'adjust', 'reverse', 'transfer', 'approve_transfer', 'receive_transfer',
                'opening_stock', 'reserve', 'consume', 'count', 'approve_count', 'export',
            ],
        ],
        'formula' => [
            'label' => 'Formulations',
            'group' => 'Operations',
            'abilities' => ['view', 'create', 'edit', 'delete', 'approve', 'archive', 'import', 'export'],
        ],
        'planning' => [
            'label' => 'Planning & Purchase',
            'group' => 'Operations',
            'abilities' => ['view', 'create', 'edit', 'approve', 'cancel', 'export'],
        ],
        'production' => [
            'label' => 'Production',
            'group' => 'Operations',
            'abilities' => ['view', 'create', 'edit', 'approve', 'consume', 'cancel', 'export'],
        ],
        'purchase' => [
            'label' => 'Procurement',
            'group' => 'Operations',
            // receive_manual: key a goods receipt in by hand, or change what
            // the bill reader found. The plant head, not the gate.
            'abilities' => ['view', 'create', 'edit', 'approve', 'receive', 'receive_manual', 'export'],
        ],
        'qc' => [
            'label' => 'Quality Control',
            'group' => 'Operations',
            'abilities' => ['view', 'create', 'approve', 'reject', 'export'],
        ],

        // ---- Commercial ----------------------------------------------------
        // Finished goods leaving the factory: the consignment, its invoice
        // and e-invoice, the transport. invoice: record what the IRP
        // returned; dispatch: let the goods go and post the stock out.
        'dispatch' => [
            'label' => 'Dispatch',
            'group' => 'Commercial',
            'abilities' => ['view', 'create', 'edit', 'invoice', 'dispatch', 'cancel', 'export'],
        ],
        'sales' => [
            'label' => 'Sales',
            'group' => 'Commercial',
            'abilities' => self::CRUD,
        ],
        // Online orders: the marketplaces' labels and each parcel's day.
        // upload: add a day's label PDFs (the agency); print: print them at
        // the depot; pack: scan a label as its parcel is packed, which takes
        // the stock out; handover: record the courier's pickup; return:
        // receive a parcel that came back, good goods to the shelf and
        // damaged ones to the damaged store; manage: brands, SKU mappings,
        // packing without a scan, claims.
        'marketplace' => [
            'label' => 'Online orders',
            'group' => 'Commercial',
            'abilities' => ['view', 'upload', 'print', 'pack', 'handover', 'return', 'manage', 'import', 'reconcile', 'export'],
        ],
        // Camera-verified packing: see the evidence, the dashboard, download
        // the proof for a dispute, record a complaint, pass a held packing
        // after looking at it, let a parcel go without its proof, and set
        // up the cameras.
        'packing' => [
            'label' => 'Packing verification',
            'group' => 'Commercial',
            'abilities' => ['view', 'dashboard', 'export', 'dispute', 'review', 'override', 'configure'],
        ],
        'costing' => [
            'label' => 'Costing',
            'group' => 'Commercial',
            'abilities' => ['view', 'edit', 'export'],
        ],
        'report' => [
            'label' => 'Reports',
            'group' => 'Commercial',
            'abilities' => ['view', 'export'],
        ],
        'assistant' => [
            'label' => 'ERP Assistant',
            'group' => 'Commercial',
            // Ask the ERP in plain words; every answer is read under the
            // asker's own permissions.
            'abilities' => ['view'],
        ],

        // ---- Workflow ------------------------------------------------------
        'approval' => [
            'label' => 'Approvals',
            'group' => 'Workflow',
            'abilities' => ['view', 'act'],
        ],
        'document' => [
            'label' => 'Controlled Documents',
            'group' => 'Workflow',
            // SOPs, specifications, artworks, COAs and QC standards with
            // version history; approve makes a version the current one.
            'abilities' => ['view', 'create', 'approve', 'withdraw', 'delete'],
        ],
    ];

    /**
     * Every permission name, flattened.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        $permissions = [];

        foreach (self::MODULES as $module => $definition) {
            foreach ($definition['abilities'] as $ability) {
                $permissions[] = "{$module}.{$ability}";
            }
        }

        return $permissions;
    }

    /**
     * Every permission belonging to a single module.
     *
     * @return list<string>
     */
    public static function forModule(string $module): array
    {
        if (! isset(self::MODULES[$module])) {
            throw new InvalidArgumentException("Unknown ERP module [{$module}].");
        }

        return array_map(
            static fn (string $ability): string => "{$module}.{$ability}",
            self::MODULES[$module]['abilities'],
        );
    }

    /**
     * Expand a list that may contain "module.*" wildcards into concrete names.
     *
     * Used by the role definitions so that a role granted "inventory.*"
     * automatically picks up any ability added to that module later.
     *
     * @param  list<string>  $patterns
     * @return list<string>
     */
    public static function expand(array $patterns): array
    {
        $expanded = [];

        foreach ($patterns as $pattern) {
            if ($pattern === '*') {
                return self::all();
            }

            if (str_ends_with($pattern, '.*')) {
                $module = substr($pattern, 0, -2);
                $expanded = [...$expanded, ...self::forModule($module)];

                continue;
            }

            self::assertExists($pattern);
            $expanded[] = $pattern;
        }

        return array_values(array_unique($expanded));
    }

    /**
     * Guard against typos in policies, routes and role definitions.
     */
    public static function assertExists(string $permission): void
    {
        if (! in_array($permission, self::all(), strict: true)) {
            throw new InvalidArgumentException("Unknown ERP permission [{$permission}].");
        }
    }

    /**
     * Modules keyed by their navigation group, for rendering the sidebar and
     * the role editor.
     *
     * @return array<string, array<string, array{label: string, group: string, abilities: list<string>}>>
     */
    public static function groupedModules(): array
    {
        $grouped = [];

        foreach (self::MODULES as $module => $definition) {
            $grouped[$definition['group']][$module] = $definition;
        }

        return $grouped;
    }
}
