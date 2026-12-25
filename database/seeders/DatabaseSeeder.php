<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed admin users from ADMIN_EMAILS (.env) and one sample pending user
     * so evaluators can test login and admin approval right away.
     */
    public function run(): void
    {
        /** @var array<int, string> $adminEmails */
        $adminEmails = config('mailmind.admin_emails', []);
        $adminPassword = (string) (config('mailmind.admin_seed_password') ?: 'Admin@12345');

        foreach ($adminEmails as $email) {
            $name = ucwords(str_replace(['.', '_', '-'], ' ', strstr($email, '@', true) ?: 'Admin'));

            User::query()->updateOrCreate(
                ['email' => $email],
                [
                    'name' => $name,
                    'password' => Hash::make($adminPassword),
                    'is_admin' => true,
                    'is_approved' => true,
                    'approved_at' => now(),
                ]
            );
        }

        User::query()->firstOrCreate(
            ['email' => 'pending@example.com'],
            [
                'name' => 'Demo Pending User',
                'password' => Hash::make('User@12345'),
                'is_admin' => false,
                'is_approved' => false,
                'approved_at' => null,
            ]
        );
    }
}
