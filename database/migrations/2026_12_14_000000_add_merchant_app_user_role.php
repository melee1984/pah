<?php

use App\Support\MerchantStaffRoles;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        Role::findOrCreate(MerchantStaffRoles::APP_USER, 'web');
    }

    public function down(): void
    {
        // Preserve existing App User assignments on rollback.
    }
};
