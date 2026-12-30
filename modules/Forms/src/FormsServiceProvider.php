<?php

declare(strict_types=1);

namespace Modules\Forms;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Modules\AI\FeatureCatalog;
use Modules\AI\Support\PromptRegistry;
use Modules\Core\Access\PermissionRegistry;
use Modules\Core\Mcp\McpToolbox;
use Modules\Core\Navigation\NavigationRegistry;
use Modules\Core\Navigation\NavItem;
use Modules\Core\Notices\NoticeTypes;
use Modules\Transactions\DealIq\FormDrafter;

final class FormsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([Templates::class, Packets::class, Signing::class, Sealer::class, Negotiations::class, Identity\IdentityChecks::class, Summaries::class, ClauseCheck::class, Library\Libraries::class, Library\Importer::class] as $service) {
            $this->app->scoped($service);
        }
        $this->app->bind(FormDrafter::class, AiDrafter::class); // Deal-IQ drafting (specs/ai/02, §3)
        $this->app->bindIf(Identity\IdentityProvider::class, fn ($app): Identity\IdentityProvider => config('forms.identity_driver') === 'fake'
            ? $app->make(Identity\FakeIdentity::class) : $app->make(Identity\StripeIdentity::class));
        $this->app->bindIf(Identity\OwnerRecords::class, Identity\NoOwnerRecords::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'forms');
        // QA 16 Dec (Lakshmi B043): shown in the bell, and can be turned off like other notices.
        $this->app->make(NoticeTypes::class)->register(Contracts\FormsMissingMail::class, 'Forms an agent needs that the brokerage has not added', 'Deals');
        if ($this->app->runningInConsole()) {
            $this->commands([Console\SigningReminders::class, Console\SealKey::class, Console\SyncLibraries::class, Console\TrecSetup::class]);
        }
        $this->app->make(PermissionRegistry::class)->register('Transactions', [
            'forms.manage' => ['Manage forms: templates, fields and clauses'],
        ]);
        // AI: the plain-English summary prompt lives with the module; the feature is declared for ai:sync-features.
        $this->app->make(PromptRegistry::class)->addPath(__DIR__.'/../prompts');
        $this->app->make(FeatureCatalog::class)->declare(AiDrafter::FEATURE, 'ai.forms_draft', 'Deal-IQ: contracts and addendums drafted on your forms');
        $this->app->make(FeatureCatalog::class)->declare(Summaries::FEATURE, 'ai.forms_summary', 'Plain-English summary of a forms packet for signers');
        $this->app->make(FeatureCatalog::class)->declare(SmartForm::FEATURE, 'ai.smart_fields', 'Form builder: names and links for the blanks found on a PDF');
        Gate::define('forms.templates', fn (User $user): bool => Templates::manages($user));
        // Assistant skills: find the brokerage's forms and prepare a deal's packet (never sends for signing).
        $this->app->make(McpToolbox::class)->add(Mcp\ListForms::class);
        $this->app->make(McpToolbox::class)->add(Mcp\PrepareForms::class);
        // CA2 (Dec 2026): the contract assistant by chat or voice.
        $this->app->make(McpToolbox::class)->add(Mcp\ContractQuestions::class);
        $this->app->make(McpToolbox::class)->add(Mcp\ContractAnswers::class);
        $this->app->make(McpToolbox::class)->add(Mcp\PrepareContract::class);
        $this->app->make(McpToolbox::class)->add(Mcp\CounterContract::class); // CA4
        $this->app->make(NavigationRegistry::class)->add(new NavItem('Settings', 'Forms', '/forms/templates', 'file-text', 77, ability: 'forms.templates'));
    }
}
