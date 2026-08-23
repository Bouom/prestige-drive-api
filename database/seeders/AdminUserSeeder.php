<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\User;
use App\Models\UserType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminUserSeeder extends Seeder
{
    /**
     * Seed the admin user and assign all permissions to the admin role.
     */
    public function run(): void
    {
        // ── 1. Attach all permissions to the admin user type ──────────────────
        $adminType = UserType::where('name', 'admin')->firstOrFail();
        $allPermissions = Permission::all();
        $adminType->permissions()->sync($allPermissions->pluck('id')->toArray());

        $this->command->info("Attached {$allPermissions->count()} permissions to admin role.");

        // ── 2. Create (or update) the default admin account ──────────────────
        $email = env('ADMIN_EMAIL', 'admin@louerunchauffeurprestige.fr');
        $password = env('ADMIN_PASSWORD', 'Admin@LCP2024!');

        $admin = User::updateOrCreate(
            ['email' => $email],
            [
                'user_type_id' => $adminType->id,
                'first_name' => env('ADMIN_FIRST_NAME', 'Alexandre'),
                'last_name' => env('ADMIN_LAST_NAME', 'Dupont'),
                'phone' => env('ADMIN_PHONE', '+33612345678'),
                'password' => Hash::make($password),
                'email_verified_at' => now(),
                'is_active' => true,
                'is_verified' => true,
                'language' => 'fr',
                'timezone' => 'Europe/Paris',
                'gender' => 'male',
                'city' => 'Paris',
                'country' => 'FR',
            ]
        );

        $this->command->info("Admin account ready: {$admin->email}");
        $this->command->line("  → Name     : {$admin->full_name}");
        $this->command->line("  → Password : {$password}");
        $this->command->line("  → UUID     : {$admin->uuid}");

        // ── 3. Create (or update) an additional named admin account ──────────
        // No hardcoded fallback password: ADMIN2_PASSWORD must be set explicitly
        // in .env before this seeder can run, so a predictable password can
        // never be seeded by accident in production.
        $secondEmail = env('ADMIN2_EMAIL', 'cat1014_transp@yahoo.fr');
        $secondPassword = env('ADMIN2_PASSWORD');

        if (! $secondPassword) {
            throw new \RuntimeException(
                'ADMIN2_PASSWORD must be set in .env before seeding the second admin account ('.$secondEmail.').'
            );
        }

        $secondAdmin = User::updateOrCreate(
            ['email' => $secondEmail],
            [
                'user_type_id' => $adminType->id,
                'first_name' => env('ADMIN2_FIRST_NAME', 'Thierry'),
                'last_name' => env('ADMIN2_LAST_NAME', 'Ngata'),
                'phone' => env('ADMIN2_PHONE', '+33659724121'),
                'password' => Hash::make($secondPassword),
                'email_verified_at' => now(),
                'is_active' => true,
                'is_verified' => true,
                'language' => 'fr',
                'timezone' => 'Europe/Paris',
                'country' => 'FR',
            ]
        );

        $this->command->info("Admin account ready: {$secondAdmin->email}");
        $this->command->line("  → Name     : {$secondAdmin->full_name}");
        $this->command->line("  → Password : {$secondPassword}");
        $this->command->line("  → UUID     : {$secondAdmin->uuid}");
    }
}
