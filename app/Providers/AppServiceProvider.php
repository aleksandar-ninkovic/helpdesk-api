<?php

namespace App\Providers;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\User;
use App\Tenancy\QueueTenancy;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(TenantContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Message authors are stored as these aliases rather than class
        // names, so moving or renaming a model doesn't orphan existing rows.
        // enforceMorphMap (rather than morphMap) makes an unregistered
        // morphable throw instead of silently writing an FQCN.
        Relation::enforceMorphMap([
            'contact' => Contact::class,
            'conversation' => Conversation::class,
            'user' => User::class,
        ]);

        QueueTenancy::register($this->app->make(TenantContext::class));
    }
}
