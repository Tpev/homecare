<?php

namespace App\Providers;

use App\Listeners\AttributeContentRegistration;
use App\Listeners\InvalidateAiSupportConfirmationsOnLogout;
use App\Models\BlogPost;
use App\Models\CareRecipientProfile;
use App\Models\CareRecipientProfileVersion;
use App\Models\CareRequest;
use App\Models\CareRequestApplication;
use App\Models\CareRequestConversation;
use App\Models\Lead;
use App\Models\MediaAsset;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Observers\CareRequestApplicationObserver;
use App\Observers\CareRequestObserver;
use App\Observers\FamilyLeadObserver;
use App\Observers\SupportTicketAuditObserver;
use App\Observers\SupportTicketObserver;
use App\Observers\UserObserver;
use App\Policies\BlogPostPolicy;
use App\Policies\CareRecipientProfilePolicy;
use App\Policies\CareRecipientProfileVersionPolicy;
use App\Policies\CareRequestConversationPolicy;
use App\Policies\CareRequestPolicy;
use App\Policies\MediaAssetPolicy;
use App\Policies\SupportTicketMessagePolicy;
use App\Policies\SupportTicketPolicy;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Registered;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(\App\Services\Ops\ManagedCareOpsRecorder::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Livewire\Livewire::addPersistentMiddleware([\App\Http\Middleware\EnsureFamilyOnboardingComplete::class]);
        RateLimiter::for('assessment-email', function (Request $request): array {
            $email = $request->input('email');

            return [
                Limit::perMinute(5)->by('ip:'.$request->ip()),
                Limit::perHour(3)->by('inbox:'.hash('sha256', is_string($email) ? strtolower(trim($email)) : '')),
            ];
        });

        RateLimiter::for('content-api', function (Request $request): Limit {
            $identity = $request->bearerToken()
                ? 'token:'.$request->bearerToken()
                : 'ip:'.(string) $request->ip();

            return Limit::perMinute((int) config('content_api.rate_limit_per_minute'))
                ->by('content-api:'.hash('sha256', $identity))
                ->response(fn (Request $request, array $headers) => response()->json([
                    'message' => 'The content API rate limit has been exceeded.',
                    'code' => 'rate_limited',
                    'errors' => [],
                    'meta' => ['retry_after_seconds' => (int) ($headers['Retry-After'] ?? 60)],
                ], 429, $headers));
        });

        Gate::policy(CareRequest::class, CareRequestPolicy::class);
        Gate::policy(BlogPost::class, BlogPostPolicy::class);
        Gate::policy(MediaAsset::class, MediaAssetPolicy::class);
        Gate::policy(CareRecipientProfile::class, CareRecipientProfilePolicy::class);
        Gate::policy(CareRecipientProfileVersion::class, CareRecipientProfileVersionPolicy::class);
        Gate::policy(CareRequestConversation::class, CareRequestConversationPolicy::class);
        Gate::policy(SupportTicket::class, SupportTicketPolicy::class);
        Gate::policy(SupportTicketMessage::class, SupportTicketMessagePolicy::class);
        CareRequest::observe(CareRequestObserver::class);
        foreach (array_keys(\App\Services\Ops\ManagedCareOpsCatalog::definitions()) as $managedCareModel) {
            $managedCareModel::observe(\App\Observers\ManagedCareOpsObserver::class);
        }
        \App\Models\CaregiverProfile::observe(\App\Observers\CaregiverScreeningObserver::class);
        CareRequestApplication::observe(CareRequestApplicationObserver::class);
        Lead::observe(FamilyLeadObserver::class);
        SupportTicket::observe(SupportTicketAuditObserver::class);
        SupportTicket::observe(SupportTicketObserver::class);
        User::observe(UserObserver::class);

        Event::listen(Registered::class, AttributeContentRegistration::class);
        Event::listen(Registered::class, function (Registered $event): void {
            app(\App\Services\FamilyAcquisition\LeadWelcomeService::class)->accountRegistered($event->user);
        });
        Event::listen(Logout::class, InvalidateAiSupportConfirmationsOnLogout::class);
    }
}
