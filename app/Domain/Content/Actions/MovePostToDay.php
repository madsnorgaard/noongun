<?php

namespace App\Domain\Content\Actions;

use App\Domain\Content\Exceptions\IllegalPostTransition;
use App\Domain\Content\Exceptions\PostActionNotAllowed;
use App\Domain\Content\Exceptions\PostNotPublishable;
use App\Domain\Content\Models\Post;
use App\Domain\Content\PostPreconditions;
use App\Domain\Content\PostState;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Moves a post to another day and keeps its time of day, on the clock of
 * its workspace. This is what a drop on the calendar does.
 *
 * It never changes the state of a post. A draft stays a draft and an
 * approved post stays approved, with a new planned time. A scheduled post
 * stays scheduled and goes the road of SchedulePost, so there is one way to
 * give a post a firing time and one set of checks on it.
 *
 * The approval is kept: SchedulePost has always moved a scheduled post
 * without asking for a new one (ADR 0020).
 */
final class MovePostToDay
{
    public const DAY_FORMAT = 'Y-m-d';

    public function __construct(
        private readonly PostPreconditions $preconditions,
        private readonly SchedulePost $schedule,
    ) {}

    /**
     * @param  string  $day  a calendar day as Y-m-d, on the clock of the workspace
     *
     * @throws PostActionNotAllowed the actor is not an owner or editor of the workspace
     * @throws IllegalPostTransition the post is not a draft, approved or scheduled, or it has no time to keep
     * @throws PostNotPublishable the time on that day has passed, is more than a year ahead or is after the access to a channel ends; for a scheduled post also when a channel can no longer publish
     */
    public function handle(User $actor, Post $post, string $day): Post
    {
        $this->preconditions->authorize($actor, $post);
        $this->preconditions->assertState($post, $post->state, PostState::Draft, PostState::Approved, PostState::Scheduled);

        if ($post->scheduled_at === null) {
            throw IllegalPostTransition::missingTime($post);
        }

        $at = self::sameTimeOn($post, $day);

        if ($at->equalTo($post->scheduled_at)) {
            return $post;
        }

        if ($post->state === PostState::Scheduled) {
            return $this->schedule->handle($actor, $post, $at);
        }

        $this->preconditions->assertSensibleTime($post, $at);

        $post->scheduled_at = $at;
        $post->save();

        return $post;
    }

    /**
     * The instant that shows the same time of day on the given day. Across
     * a change of the clocks the instant shifts by the hour and the time on
     * the wall stays. A time that does not exist on that day, in the hour
     * the clocks skip, becomes the same minute one hour later.
     */
    public static function sameTimeOn(Post $post, string $day): CarbonImmutable
    {
        $workspace = $post->workspace()->firstOrFail();

        return $workspace->toUtc($day.' '.$workspace->toLocal($post->scheduled_at ?? now())->format('H:i:s'));
    }
}
