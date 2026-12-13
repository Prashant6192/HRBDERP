<?php

declare(strict_types=1);

use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * The live deploy runs migrations, not the seeders: this adds the packing
 * verification permissions and gives them to the roles that hold them.
 * Roles an administrator has changed only gain the new abilities.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        (new RolePermissionSeeder)->run();
    }

    public function down(): void
    {
        // The permissions stay; removing them is done on the Roles screen.
    }
};
