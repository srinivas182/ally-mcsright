<?php

declare(strict_types=1);

namespace Modules\Connect;

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;
use Modules\Connect\Webhooks\WebhookOutbox;
use Modules\Core\Connect\App;
use Modules\Core\Connect\AppCatalog;
use Modules\Core\Connect\ConnectorKit;
use Modules\Core\Connect\Outbox;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\McpGate;
use Modules\Core\Mcp\McpToolbox;
use Modules\Core\Navigation\NavigationRegistry;
use Modules\Core\Navigation\NavItem;

/** Connect: the app marketplace (specs/connect/00, 01). */
final class ConnectServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Connections::class);
        $this->app->scoped(SyncRunner::class);
        $this->app->scoped(Health::class);
        $this->app->singleton(AppRegistry::class);
        $this->app->scoped(WebhookOutbox::class);
        $this->app->bind(Outbox::class, WebhookOutbox::class);
        $this->app->scoped(OAuth\OAuthFlow::class);
        $this->app->scoped(Calendars\ConnectCalendars::class);
        $this->app->bind(\Modules\Core\Connect\Calendars::class, Calendars\ConnectCalendars::class);
        $this->app->scoped(Kit::class);
        $this->app->bind(ConnectorKit::class, Kit::class);
        $this->app->scoped(Mcp\AiAssistants::class);
        $this->app->bind(McpGate::class, Mcp\AiAssistants::class);
        // OAuth for AI assistants (Passport): tokens live with the brokerage's own data.
        config(['passport.connection' => config('core.connections.cell'), 'passport.guard' => 'web']);
        // Only these AI apps may register (and localhost, for desktop apps); HQ can add more in config.
        config(['mcp.redirect_domains' => config('connect.mcp_redirect_domains', ['https://claude.ai', 'https://claude.com', 'https://chatgpt.com', 'https://chat.openai.com',
            'https://copilot.microsoft.com', 'https://copilotstudio.microsoft.com', 'https://gemini.google.com', 'https://www.perplexity.ai', 'https://perplexity.ai',
            'http://localhost', 'http://127.0.0.1']), 'mcp.custom_schemes' => ['cursor']]);
        // The shared AI assistant address hands codes back through its own return address (M2b).
        config(['mcp.redirect_domains' => [...(array) config('mcp.redirect_domains'), 'https://'.config('core.mcp_host')]]);
    }

    public function boot(): void
    {
        // The shared AI assistant address names the brokerage before the token is checked (M2b).
        $this->app->make(Kernel::class)->prependToMiddlewarePriority(Http\CentralMcpToken::class);
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        // Skills for AI assistants: connected apps of every category (specs/know/03).
        foreach ([Mcp\ConnectedApps::class, Mcp\SyncAppNow::class] as $tool) {
            $this->app->make(McpToolbox::class)->add($tool);
        }
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        if ($this->app->runningInConsole()) {
            $this->commands([Console\SyncConnections::class, Console\RenewAddons::class]);
        }
        Catalog::declare($this->app->make(AppCatalog::class));
        Passport::tokensCan(['mcp:use' => 'See your contacts, tasks, deals and open times in RightAlly',
            'rightally:write' => 'Add leads, notes and tasks, and book times, as you']);
        Passport::tokensExpireIn(now()->addHours(8));
        Passport::refreshTokensExpireIn(now()->addDays(60));
        Passport::authorizationView(fn (array $p) => Http\McpConsentController::render($p));
        OAuth\ClientSettings::apply();

        Gate::define('hq.apps.view', fn (User $user): bool => $user->kind === UserKind::HqStaff);
        $nav = $this->app->make(NavigationRegistry::class);
        $nav->add(new NavItem('Settings', 'Apps', '/apps', 'blocks', 61, kinds: [UserKind::Owner, UserKind::Staff, UserKind::Agent]));
        $nav->add(new NavItem('Connections', 'App demand', '/hq/apps', 'blocks', 13, ability: 'hq.apps.view', kinds: [UserKind::HqStaff]));
        $nav->add(new NavItem('Connections', 'Connect setup', '/hq/connect', 'key-round', 12, ability: 'hq.apps.view', kinds: [UserKind::HqStaff]));
        // Dec 2026: every app in search ("claude", "chatgpt", "follow up boss"): its page for brokers and agents, its setup for HQ.
        foreach ($this->app->make(AppCatalog::class)->all() as $app) {
            $words = (App::CATEGORIES[$app->category] ?? $app->category).' '.str_replace('_', ' ', $app->key).' app connect';
            if ($app->available()) {
                $nav->place('/apps', $app->name, '/apps/'.$app->key, $words);
            }
            $nav->place('/hq/connect', $app->name, '/hq/connect#app-'.$app->key, $words.' setup keys');
        }
    }
}
