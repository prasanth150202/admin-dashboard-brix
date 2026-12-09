<?php

namespace App\Providers;

use App\Models\User;
use App\Mail\Transport\BrevoTransport;
use App\Services\Outbound\BrevoClient;
use App\Services\Outbound\ModelEvents;
use App\Services\Outbound\Outbound;
use App\Services\Partner\PartnerClient;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PartnerClient::class, fn () => PartnerClient::fromConfig());
        $this->app->bind(BrevoClient::class, fn () => BrevoClient::fromConfig());
        // One per request, so everything emitted is sent together once the response is out.
        $this->app->singleton(Outbound::class);
    }

    public function boot(): void
    {
        ModelEvents::register();
        // A mailer may carry its own 'key'; the plain "brevo" mailer keeps using BREVO_API_KEY.
        Mail::extend('brevo', fn (array $config) => new BrevoTransport((string) ($config['key'] ?? config('services.brevo.key'))));

        Gate::define('admin', fn (User $user) => $user->isAdmin());
        Gate::define('request-features', fn (User $user) => $user->canRequestFeatures());
        Gate::define('develop', fn (User $user) => $user->isDeveloper());
        Gate::define('assign-features', fn (User $user) => $user->isDeveloper() || $user->canRequestFeatures());
    }
}
