<?php

declare(strict_types=1);

namespace Modules\Sites\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Listings\Search\MarketStats;
use Modules\Sites\AgentSites;
use Modules\Sites\Ai\ContentStudio;
use Modules\Sites\Http\Controllers\StudioController;
use Modules\Sites\Models\Site;
use Modules\Sites\SiteAccess;
use Modules\Sites\SiteSetup;

/**
 * "Write a blog post about closing costs in Frisco" (owner's request, Dec 2026), typed or spoken to the assistant.
 * The same checked draft as "Write a post with AI" (figures only from the MLS, Fair Housing wording removed, scored for
 * search and AI answers), on the brokerage's blog for owners and staff, or on the agent's own website for agents.
 * It only writes a draft: the person opens it, checks the text, photo and preview, then publishes or sends it to their
 * broker. Nothing is published, shared or sent by the assistant.
 */
#[Description('Write a blog post draft with AI from a topic, for the brokerage\'s website (owners and staff) or the agent\'s own website (agents). Uses AI credits. Only a draft: the person checks it in the blog editor, then publishes or sends it to their broker. Give the topic in their words; optionally a city or ZIP for market figures, readers, tone (friendly, expert, luxury) and length (short, medium, long).')]
final class WriteBlogPost extends RightAllyTool
{
    protected string $name = 'write_blog_post';

    protected bool $writes = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            'topic' => $schema->string()->description('What the post is about, e.g. "How much are closing costs in Frisco?"')->required(),
            'area' => $schema->string()->description('A city or ZIP whose MLS figures to use, if any'),
            'audience' => $schema->string()->description('Who it is for, e.g. first-time buyers'),
            'tone' => $schema->string()->enum(['friendly', 'expert', 'luxury']),
            'length' => $schema->string()->enum(['short', 'medium', 'long']),
            'for' => $schema->string()->enum(['brokerage', 'me'])->description('Owners and staff: brokerage (default) or me. Agents always write for their own website.'),
        ];
    }

    protected function allows(User $user): bool
    {
        return in_array($user->kind, [UserKind::Owner, UserKind::Staff, UserKind::Agent], true);
    }

    /** @return array<mixed> */
    protected function preview(Request $request, User $user): array
    {
        $in = self::input($request);
        [$site, $mine] = $this->site($user, $in);

        return ['action' => 'Write a blog post draft', 'topic' => $in['topic'], 'website' => $mine ? 'Your own website' : $site->displayName().' (brokerage)',
            'figures' => $this->area($site, $in['area'] ?? null)['name'] ?? 'none', 'cost' => 'Uses AI credits',
            'then' => 'Nothing is published. You check the draft in the blog editor first.'];
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $in = self::input($request);
        [$site, $mine] = $this->site($user, $in);
        $brief = array_intersect_key($in, array_flip(['topic', 'audience', 'tone', 'length']));
        $area = $this->area($site, $in['area'] ?? null);
        if ($area !== null) {
            $brief['area'] = $area['slug'];
        }
        $r = StudioController::safely(fn (): array => app(ContentStudio::class)->writePost($site, $brief, $user));
        $post = $r['post'];

        return ['draft' => ['title' => $post->title, 'score' => $r['score'], 'notes' => $r['warnings'],
            'link' => url(($mine ? '/my-blog/' : '/settings/website/blog/').$post->ulid),
            'next' => $mine && AgentSites::rules()['post_approval'] ? 'Open it, check it, then press "Send to my broker".' : 'Open it, check it, then publish it.']];
    }

    /**
     * The website to write for, and whether it is the person's own (agent) website.
     *
     * @param  array<string, mixed>  $in
     * @return array{0: Site, 1: bool}
     */
    private function site(User $user, array $in): array
    {
        $mine = $user->kind === UserKind::Agent || ($in['for'] ?? 'brokerage') === 'me';
        if ($mine) {
            $site = app(AgentSites::class)->forUser($user);
            if ($site === null) {
                throw ValidationException::withMessages(['for' => 'Set up your own website first (My website). Then I can write posts for it.']);
            }

            return [$site, true];
        }
        if (! SiteAccess::manager($user)) {
            throw ValidationException::withMessages(['for' => 'Only owners and staff write for the brokerage\'s website.']);
        }
        $site = app(SiteSetup::class)->brokerageSite();
        if ($site === null) {
            throw ValidationException::withMessages(['for' => 'Set up the brokerage\'s website first (Settings → Website).']);
        }

        return [$site, false];
    }

    /** @return array{slug: string, name: string}|null the market area matching the person's words */
    private function area(Site $site, ?string $words): ?array
    {
        $words = mb_strtolower(trim((string) $words));
        if ($words === '') {
            return null;
        }
        foreach (app(MarketStats::class)->places($site->tenant_id, 60) as $p) {
            if ($p['slug'] === $words || mb_strtolower($p['name']) === $words || str_starts_with(mb_strtolower($p['name']), $words.',') || str_starts_with($p['slug'], $words.'-')) {
                return ['slug' => $p['slug'], 'name' => $p['name']];
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function input(Request $request): array
    {
        return $request->validate(['topic' => ['required', 'string', 'max:200'], 'area' => ['nullable', 'string', 'max:80'], 'audience' => ['nullable', 'string', 'max:120'],
            'tone' => ['nullable', 'in:friendly,expert,luxury'], 'length' => ['nullable', 'in:short,medium,long'], 'for' => ['nullable', 'in:brokerage,me']]);
    }
}
