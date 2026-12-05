<?php

declare(strict_types=1);

namespace Modules\Sites\Content;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Notices\Notices;
use Modules\Crm\FairHousing;
use Modules\Sites\Agents\AgentPages;
use Modules\Sites\AgentSites;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SitePost;
use Modules\Sites\SiteAccess;

/**
 * Agents' own blogs (owner's request, Dec 2026). An agent writes posts in My blog; they appear on the agent's website
 * at /agents/{name}/blog. Where the broker approves posts first (on by default: the brokerage answers for its agents'
 * advertising), "Send to my broker" puts the post in the broker's queue; the broker publishes it or sends it back
 * with a note. Fair Housing wording is stopped before it reaches the broker. A post is live only once approved, and
 * a change to a live post goes back to the broker the same way.
 *
 * Statuses: draft, review (waiting for the broker), returned (sent back with a note), published.
 */
final class AgentPosts
{
    public function __construct(private readonly Posts $posts) {}

    /**
     * Saves the agent's post. $send: false keeps it as a draft; true publishes it, or sends it to the broker.
     *
     * @param  array<string, mixed>  $in
     */
    public function save(Site $site, ?SitePost $post, array $in, User $agent, bool $send): SitePost
    {
        $this->own($site, $agent);
        abort_if($post !== null && $post->site_id !== $site->id, 404);
        if ($send) {
            $body = is_array($in['blocks'] ?? null) ? BlogBlocks::toMarkdown(BlogBlocks::clean($in['blocks'])) : (string) ($in['body'] ?? '');
            $text = trim(((string) ($in['title'] ?? ''))."\n".((string) ($in['excerpt'] ?? ''))."\n".$body);
            if (class_exists(FairHousing::class) && ($flags = FairHousing::screen($text, 'websites', 'blocked', 'Agent blog post')) !== []) {
                throw ValidationException::withMessages(['body' => 'Fair Housing: please reword "'.implode('", "', $flags).'" before sending.']);
            }
        }
        $approval = AgentSites::rules()['post_approval'];
        $saved = $this->posts->save($site, $post, ['status' => 'draft'] + $in, $agent);
        if (! $send) {
            // A draft of a post that is live stays live as it was approved, until the agent sends the change.
            $saved->forceFill(['status' => $post?->status === 'published' ? 'published' : 'draft'])->save();

            return $saved;
        }
        if ($approval) {
            $saved->forceFill(['status' => 'review', 'submitted_at' => CarbonImmutable::now(), 'published_at' => null, 'review_note' => null])->save();
            foreach (User::query()->whereIn('kind', [UserKind::Owner, UserKind::Staff])->where('status', UserStatus::Active)->get() as $m) {
                if (SiteAccess::manager($m)) {
                    app(Notices::class)->add($m, 'agent_post_review', "{$agent->name} sent a blog post to check", '"'.$saved->title.'": approve it or send it back with a note.',
                        '/settings/website/blog#agent-posts');
                }
            }
            app(AuditLogger::class)->record('sites.agent_post_sent', $saved, metadata: ['agent' => $agent->id]);

            return $saved;
        }

        return $this->publish($saved, $site, $agent);
    }

    /** The broker approves (published now) or sends the post back with a note. */
    public function decide(SitePost $post, bool $approve, ?string $note, User $by): SitePost
    {
        if (! SiteAccess::manager($by)) {
            throw ValidationException::withMessages(['post' => 'Only owners and staff can approve agent posts.']);
        }
        $site = Site::query()->whereKey($post->site_id)->where('kind', 'agent')->firstOrFail();
        if ($post->status !== 'review') {
            throw ValidationException::withMessages(['post' => 'This post is not waiting for approval.']);
        }
        $note = trim(strip_tags((string) $note));
        if (! $approve && $note === '') {
            throw ValidationException::withMessages(['note' => 'Tell the agent what to change.']);
        }
        $agent = User::query()->find($site->user_id);
        $post->forceFill(['reviewed_by' => $by->id, 'reviewed_at' => CarbonImmutable::now(), 'review_note' => $note !== '' ? mb_substr($note, 0, 1000) : null])->save();
        if ($approve) {
            $this->publish($post, $site, $agent);
        } else {
            $post->forceFill(['status' => 'returned'])->save();
        }
        app(AuditLogger::class)->record($approve ? 'sites.agent_post_approved' : 'sites.agent_post_returned', $post, metadata: ['note' => $note !== '' ? $note : null], severity: 'notice');
        if ($agent instanceof User) {
            app(Notices::class)->add($agent, 'agent_post_decided', $approve ? 'Your blog post is live' : 'Your broker sent your post back',
                $approve ? '"'.$post->title.'" is on your website now.' : '"'.$post->title.'": '.$note, '/my-blog/'.$post->ulid, ! $approve);
        }

        return $post;
    }

    /** The agent (or the broker) takes a live post off the website; it stays as a draft. */
    public function unpublish(SitePost $post, User $by): void
    {
        $site = Site::query()->whereKey($post->site_id)->where('kind', 'agent')->firstOrFail();
        if ($site->user_id !== $by->id && ! SiteAccess::manager($by)) {
            throw ValidationException::withMessages(['post' => 'You can only change your own posts.']);
        }
        $post->forceFill(['status' => 'draft', 'published_at' => null])->save();
        app(AuditLogger::class)->record('sites.agent_post_hidden', $post, metadata: ['by' => $by->id]);
    }

    private function publish(SitePost $post, Site $site, ?User $agent): SitePost
    {
        $post->forceFill(['status' => 'published', 'published_at' => CarbonImmutable::now()])->save();
        // Their first live post puts "Blog" in their website's menu.
        if ($agent instanceof User && ! (bool) (collect(AgentPages::state($site))->firstWhere('type', 'blog')['on'] ?? false)) {
            app(AgentPages::class)->set($site, 'blog', true, $agent);
        }

        return $post;
    }

    private function own(Site $site, User $agent): void
    {
        if ($site->kind !== 'agent' || $site->user_id !== $agent->id) {
            throw ValidationException::withMessages(['post' => 'You can only write posts on your own website.']);
        }
        if (! AgentSites::rules()['enabled']) {
            throw ValidationException::withMessages(['post' => 'Your brokerage has turned off agent websites.']);
        }
    }
}
