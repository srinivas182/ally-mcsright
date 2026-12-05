<?php

declare(strict_types=1);

namespace Modules\Marketing\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Connections;
use Modules\Marketing\Content\BlogShare;
use Modules\Marketing\Content\HqCover;
use Modules\Sites\Content\PostCover;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SitePost;

/** CT4: shares a newly published post to its writer's chosen pages, on the queue (the picture is drawn here). */
final class SharePost implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    /**
     * @param  list<string>  $places
     * @param  array{title?: string, summary?: string, state?: string, city?: string, slug?: string}  $hq  set for RightAlly's own posts and pages
     */
    public function __construct(public readonly string $url, public readonly int $byUserId, public readonly array $places, public readonly ?int $postId = null,
        public readonly array $hq = [], public readonly ?string $text = null)
    {
        $this->afterCommit();
    }

    public function handle(BlogShare $share): void
    {
        $by = User::query()->find($this->byUserId);
        if ($by === null || $this->places === []) {
            return;
        }
        if ($this->postId === null) {
            // CT5: a post's stock photo goes into the shared picture (added now if the cover job has not run yet).
            $slug = (string) ($this->hq['slug'] ?? '');
            $photo = null;
            if ($slug !== '') {
                app(HqCover::class)->add('en', $slug, (string) ($this->hq['city'] ?? ''));
                $post = DB::connection(Connections::control())->table('marketing_posts')->where('locale', 'en')->where('slug', $slug)->first();
                $cover = $post !== null ? HqCover::for($post) : null;
                $photo = $cover !== null ? PostCover::dataUri($cover['path'].'-1600.webp') : null;
            }
            $share->shareHq((string) ($this->hq['title'] ?? ''), (string) ($this->hq['summary'] ?? ''), $this->url, (string) ($this->hq['state'] ?? ''),
                (string) ($this->hq['city'] ?? ''), $by, $this->places, $photo);

            return;
        }
        $post = SitePost::query()->find($this->postId);
        $site = $post !== null ? Site::query()->find($post->site_id) : null;
        if ($post !== null && $site !== null && $post->isLive()) {
            $share->shareSitePost($site, $post, $this->url, $by, $this->places, $this->text);
        }
    }
}
