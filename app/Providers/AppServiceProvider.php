<?php

namespace App\Providers;

use App\Models\CannedResponse;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Inbox;
use App\Models\Invitation;
use App\Models\Tag;
use App\Models\Tenant;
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
        // Message authors, tag subjects and audit actors are stored as these
        // aliases rather than class names, so moving or renaming a model
        // doesn't orphan existing rows. enforceMorphMap (rather than morphMap)
        // makes an unregistered morphable throw instead of silently writing an
        // FQCN — which matters most for the audit log, where a row that cannot
        // be resolved back to its subject is a row that answers nothing.
        Relation::enforceMorphMap([
            'canned_response' => CannedResponse::class,
            'contact' => Contact::class,
            'conversation' => Conversation::class,
            'inbox' => Inbox::class,
            'invitation' => Invitation::class,
            'tag' => Tag::class,
            'tenant' => Tenant::class,
            'user' => User::class,
        ]);

        QueueTenancy::register($this->app->make(TenantContext::class));
    }
}
