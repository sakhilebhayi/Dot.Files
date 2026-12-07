<?php

namespace App\Providers;

use App\Http\Livewire\FileBrowser;
use App\Http\Livewire\FileSearch;
use App\Http\Livewire\FileShares;
use App\Http\Livewire\NavigationDropdown;
use App\Http\Livewire\NotificationBell;
use App\Listeners\ApplyConnectEvent;
use App\Models\File;
use App\Models\Folder;
use App\Services\Connect\FilesConnect;
use App\Services\PrivacyRetention;
use App\Services\TrashPurge;
use App\Support\EssentialCron;
use Dot\Connect\Contracts\RecordsProvider;
use Dot\Connect\Contracts\ReferenceOpener;
use Dot\Connect\Contracts\SummaryProvider;
use Dot\Connect\Events\ConnectEventReceived;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register()
    {
        // R-81: what Dot.Files answers on the Connect routes every platform shares (summary, records, open).
        $this->app->bind(SummaryProvider::class, FilesConnect::class);
        $this->app->bind(RecordsProvider::class, FilesConnect::class);
        $this->app->bind(ReferenceOpener::class, FilesConnect::class);
    }

    public function boot()
    {
        // Owner order 2026-11-27: only email and notification work runs from cron (config/dot_cron.php).
        EssentialCron::listen();

        // R-81: changes to people and companies that InfoDot sends (only when Connect is switched on).
        Event::listen(ConnectEventReceived::class, ApplyConnectEvent::class);

        // EA-3: the 30-day trash window is enforced from the app's own traffic, at most hourly, after the response.
        if (! $this->app->runningInConsole() || $this->app->runningUnitTests()) {
            $this->app->terminating(fn () => app(TrashPurge::class)->sweepIfDue());
            // EA-4: records past their retention period go too, at most once a day.
            $this->app->terminating(fn () => app(PrivacyRetention::class)->sweepIfDue());
        }

        // Re-register Jetstream's x-jet-* Blade component aliases.
        // These were registered by Jetstream 1.x but removed in Jetstream 4+.
        // Our published views still use the x-jet-* prefix so we restore them here.
        $this->callAfterResolving(BladeCompiler::class, function (BladeCompiler $blade) {
            $components = [
                'action-message', 'action-section', 'application-logo', 'application-mark',
                'authentication-card', 'authentication-card-logo', 'banner', 'button',
                'checkbox', 'confirmation-modal', 'confirms-password', 'danger-button',
                'dialog-modal', 'dropdown', 'dropdown-link', 'form-section', 'input',
                'input-error', 'label', 'modal', 'nav-link', 'responsive-nav-link',
                'secondary-button', 'section-border', 'section-title', 'switchable-team',
                'validation-errors', 'welcome',
            ];

            foreach ($components as $component) {
                $blade->component(
                    "vendor.jetstream.components.{$component}",
                    "jet-{$component}"
                );
            }
        });

        Relation::morphMap([
            'file' => File::class,
            'folder' => Folder::class,
        ]);

        // Livewire v3 changed the default component namespace from
        // App\Http\Livewire to App\Livewire. Register our components
        // explicitly so they are found regardless of auto-discovery path.
        Livewire::component('file-browser', FileBrowser::class);
        Livewire::component('file-shares', FileShares::class);
        Livewire::component('navigation-dropdown', NavigationDropdown::class);
        Livewire::component('file-search', FileSearch::class);
        Livewire::component('notification-bell', NotificationBell::class);

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });
    }
}
