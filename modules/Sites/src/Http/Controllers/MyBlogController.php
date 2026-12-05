<?php

declare(strict_types=1);

namespace Modules\Sites\Http\Controllers;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Listings\Search\MarketStats;
use Modules\Sites\AgentSites;
use Modules\Sites\Ai\ContentStudio;
use Modules\Sites\Content\AgentPosts;
use Modules\Sites\Content\BlogBlocks;
use Modules\Sites\Content\MediaLibrary;
use Modules\Sites\Content\SeoCheck;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SitePost;
use Modules\Sites\SiteSetup;

/** My blog (owner's request, Dec 2026): an agent writes posts for their own website. */
final class MyBlogController
{
    public function __construct(private readonly AgentSites $agents, private readonly AgentPosts $posts, private readonly SiteSetup $sites) {}

    public function index(Request $request, MarketStats $stats): Response|RedirectResponse
    {
        $site = $this->agents->forUser(self::user($request));
        if ($site === null) {
            Inertia::flash('toast', ['type' => 'info', 'message' => 'Set up your website first. Then you can write blog posts for it.']);

            return redirect('/settings/my-website');
        }

        return Inertia::render('my-blog/index', [
            'approval' => AgentSites::rules()['post_approval'],
            // Dec 2026: agents write with AI too (their own AI credits first), with the area's market figures.
            'places' => array_map(fn (array $p): array => ['slug' => $p['slug'], 'name' => $p['name']], $stats->places($site->tenant_id, 60)),
            'website_live' => $site->status === 'live',
            'blog_url' => $site->status === 'live' && ($host = $this->sites->liveHost()) !== null ? 'https://'.$host.'/agents/'.$site->slug.'/blog' : null,
            'posts' => SitePost::query()->where('site_id', $site->id)->orderByDesc('updated_at')->limit(300)->get()->map(fn (SitePost $p): array => [
                'ulid' => $p->ulid, 'title' => $p->title, 'state' => self::state($p), 'updated_at' => $p->updated_at?->toIso8601String(),
                'note' => $p->status === 'returned' ? $p->review_note : null])->all(),
        ]);
    }

    /**
     * Dec 2026: "Write a post with AI" on My blog. The same checked draft as the brokerage's (MLS figures only, Fair
     * Housing wording removed), on the agent's own website, as a draft they check and send to their broker.
     */
    public function ai(Request $request, ContentStudio $studio): RedirectResponse
    {
        $user = self::user($request);
        $site = $this->site($request);
        $brief = $request->validate(StudioController::briefRules() + ['length' => ['nullable', 'in:short,medium,long']]);
        $r = StudioController::safely(fn (): array => $studio->writePost($site, $brief, $user));
        $request->session()->flash('ai_notes', ['score' => $r['score'], 'warnings' => $r['warnings']]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Draft written. Check it, then '.(AgentSites::rules()['post_approval'] ? 'send it to your broker.' : 'publish it.')]);

        return redirect('/my-blog/'.$r['post']->ulid);
    }

    public function edit(Request $request, MediaLibrary $media, ?SitePost $post = null): Response
    {
        $site = $this->site($request);
        abort_if($post !== null && $post->site_id !== $site->id, 404);

        return Inertia::render('settings/website-post', [
            'post' => $post === null ? null : ['ulid' => $post->ulid, 'title' => $post->title, 'slug' => $post->slug, 'excerpt' => $post->excerpt, 'body' => $post->body,
                'category' => $post->category, 'cover_media' => $post->cover_media, 'status' => $post->status === 'published' ? 'published' : 'draft', 'published_at' => null,
                'seo_title' => $post->seo_title, 'meta_description' => $post->meta_description, 'noindex' => $post->noindex, 'live' => $post->isLive(),
                'blocks' => $post->blocks ?? BlogBlocks::fromMarkdown($post->body)],
            'check' => $post !== null ? SeoCheck::post($post, (string) ($site->info['name'] ?? '')) : null,
            'preview_url' => $post !== null ? $this->sites->previewPostUrl($post) : null,
            'live_url' => $post !== null && $post->isLive() && ($host = $this->sites->liveHost()) !== null ? 'https://'.$host.'/agents/'.$site->slug.'/blog/'.$post->slug : null,
            'categories' => SitePost::query()->where('site_id', $site->id)->whereNotNull('category')->distinct()->orderBy('category')->pluck('category')->values(),
            'media' => PageEditorController::mediaList($site, $media),
            'ai_notes' => $request->session()->get('ai_notes'),
            'agent' => ['approval' => AgentSites::rules()['post_approval'], 'state' => $post !== null ? self::state($post) : 'draft',
                'note' => $post?->status === 'returned' ? $post->review_note : null, 'site' => $site->ulid],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $post = $this->posts->save($this->site($request), null, self::input($request), self::user($request), $request->boolean('send'));
        Inertia::flash('toast', ['type' => 'success', 'message' => self::saved($post)]);

        return redirect('/my-blog/'.$post->ulid);
    }

    public function update(Request $request, SitePost $post): RedirectResponse
    {
        $post = $this->posts->save($this->site($request), $post, self::input($request), self::user($request), $request->boolean('send'));
        Inertia::flash('toast', ['type' => 'success', 'message' => self::saved($post)]);

        return back();
    }

    public function unpublish(Request $request, SitePost $post): RedirectResponse
    {
        abort_unless($post->site_id === $this->site($request)->id, 404);
        $this->posts->unpublish($post, self::user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Taken off your website. It is kept as a draft.']);

        return back();
    }

    public function destroy(Request $request, SitePost $post): RedirectResponse
    {
        abort_unless($post->site_id === $this->site($request)->id, 404);
        $post->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Post deleted.']);

        return redirect('/my-blog');
    }

    /** Checks the post as it is typed (search and AI-answer readiness). */
    public function check(Request $request): JsonResponse
    {
        $site = $this->site($request);
        $in = self::input($request);
        $post = new SitePost(['title' => (string) ($in['title'] ?? ''), 'body' => self::body($in), 'excerpt' => $in['excerpt'] ?? null,
            'seo_title' => $in['seo_title'] ?? null, 'meta_description' => $in['meta_description'] ?? null, 'noindex' => (bool) ($in['noindex'] ?? false)]);

        return response()->json(['check' => SeoCheck::post($post, (string) ($site->info['name'] ?? ''))]);
    }

    /** draft, review (with the broker), returned (sent back), live. */
    public static function state(SitePost $p): string
    {
        return match ($p->status) {
            'review' => 'review',
            'returned' => 'returned',
            'published' => $p->isLive() ? 'live' : 'scheduled',
            default => 'draft',
        };
    }

    private static function saved(SitePost $post): string
    {
        return match ($post->status) {
            'review' => 'Sent to your broker. You will be told when it is live.',
            'published' => 'Published on your website.',
            default => 'Draft saved.',
        };
    }

    /** Block editor: the post as it will look, from what is in the editor now (nothing saved). */
    public function preview(Request $request): \Illuminate\Http\Response
    {
        $site = $this->site($request);
        $in = self::input($request);
        $post = new SitePost(['site_id' => $site->id, 'slug' => Str::slug((string) ($in['title'] ?? '')) ?: 'post', 'title' => (string) ($in['title'] ?? ''),
            'body' => self::body($in), 'excerpt' => $in['excerpt'] ?? null, 'category' => $in['category'] ?? null, 'cover_media' => $in['cover_media'] ?? null,
            'author_user_id' => $request->user()?->getAuthIdentifier(), 'noindex' => true]);
        $post->published_at = CarbonImmutable::now();

        return app(BlogController::class)->draft($request, $post, $site);
    }

    /** Block editor: blocks from Markdown (what the AI writes), so AI help lands as blocks. */
    public function blocks(Request $request): JsonResponse
    {
        $this->site($request);

        return response()->json(['blocks' => BlogBlocks::fromMarkdown((string) $request->validate(['body' => ['required', 'string', 'max:100000']])['body'])]);
    }

    /** @param array<string, mixed> $in */
    private static function body(array $in): string
    {
        return is_array($in['blocks'] ?? null) ? BlogBlocks::toMarkdown(BlogBlocks::clean($in['blocks'])) : (string) ($in['body'] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    private static function input(Request $request): array
    {
        return $request->validate(['title' => ['required', 'string', 'max:160'], 'slug' => ['nullable', 'string', 'max:120'], 'excerpt' => ['nullable', 'string', 'max:300'],
            'body' => ['nullable', 'string', 'max:100000'], 'category' => ['nullable', 'string', 'max:60'], 'cover_media' => ['nullable', 'string', 'size:26'],
            'seo_title' => ['nullable', 'string', 'max:70'], 'meta_description' => ['nullable', 'string', 'max:300'], 'noindex' => ['nullable', 'boolean'],
            'blocks' => ['nullable', 'array', 'max:200'], 'send' => ['nullable', 'boolean']]);
    }

    private function site(Request $request): Site
    {
        return $this->agents->forUser(self::user($request)) ?? abort(404);
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
