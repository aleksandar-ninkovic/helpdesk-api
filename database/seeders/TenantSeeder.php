<?php

namespace Database\Seeders;

use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class TenantSeeder extends Seeder
{
    public function run(): void
    {
        $tenants = [
            ['name' => 'Acme', 'slug' => 'acme'],
            ['name' => 'Globex', 'slug' => 'globex'],
        ];

        foreach ($tenants as $attributes) {
            $tenant = Tenant::firstOrCreate(['slug' => $attributes['slug']], $attributes);

            // Seeding runs in the console, where no tenant is resolved from a
            // request — so the context has to be set explicitly, exactly as a
            // queued job would have to.
            app(TenantContext::class)->runFor($tenant, function () use ($tenant) {
                User::firstOrCreate(
                    ['email' => "owner@{$tenant->slug}.test"],
                    [
                        'name' => "{$tenant->name} Owner",
                        'password' => Hash::make('password'),
                    ]
                );
            });
        }
    }
}
