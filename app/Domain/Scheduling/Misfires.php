<?php

namespace App\Domain\Scheduling;

use App\Domain\Content\Models\Post;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * A misfire is a round of publishing that ended with the post in the failed
 * state: at least one text was not confirmed on its platform and nothing
 * sends it again without a person. A text whose outcome is unknown counts,
 * because nothing confirmed it. A failure that an automatic retry put right
 * does not: the post never reached the failed state. Post::finishPublishing()
 * records the moment in failed_at, and it stays when the post is sent again.
 */
final class Misfires
{
    /**
     * Whole calendar days on the clock of the workspace since its last
     * misfire. Null when it never had one. One indexed read.
     */
    public function daysSinceLast(Workspace $workspace, ?DateTimeInterface $now = null): ?int
    {
        $last = Post::query()
            ->where('workspace_id', $workspace->id)
            ->whereNotNull('failed_at')
            ->orderByDesc('failed_at')
            ->value('failed_at');

        if (! $last instanceof CarbonImmutable) {
            return null;
        }

        $failedOn = CarbonImmutable::parse($workspace->toLocal($last)->toDateString(), 'UTC');
        $today = CarbonImmutable::parse($workspace->toLocal(CarbonImmutable::instance($now ?? now()))->toDateString(), 'UTC');

        return max(0, (int) $failedOn->diffInDays($today));
    }
}
