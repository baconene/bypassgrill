<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * A read-only role: staff see the dashboard, sales, the kitchen monitor and reports, and plot their own
 * schedule, but cannot change anything else (enforced by the ReadOnlyStaff middleware).
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['view orders' => 'View orders', 'view reports' => 'View reports'] as $name => $description) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web'], ['description' => $description]);
        }
        Role::firstOrCreate(['name' => 'staff', 'guard_name' => 'web'], ['description' => 'Staff (view only)'])
            ->syncPermissions(['view orders', 'view reports']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Role::where('name', 'staff')->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
