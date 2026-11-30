<?php

declare(strict_types=1);

namespace Modules\Sites\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Sites\Content\PostCover;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SitePost;

/** CT1: draws a blog post's cover on the queue workers (where the Ally Studio renderer runs), not while the broker waits. */
final class AddPostCover implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public readonly int $postId, public readonly int $byUserId)
    {
        $this->afterCommit();
    }

    public function handle(PostCover $covers): void
    {
        $post = SitePost::query()->find($this->postId);
        $by = User::query()->find($this->byUserId);
        $site = $post !== null ? Site::query()->find($post->site_id) : null;
        if ($post !== null && $by !== null && $site !== null) {
            $covers->add($site, $post, $by);
        }
    }
}
