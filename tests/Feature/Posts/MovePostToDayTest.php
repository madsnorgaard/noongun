<?php

/*
 * A post is moved to another day from the calendar, by a drop or with
 * "Move to". It keeps its time of day on the clock of the workspace and it
 * keeps its state: moving never approves, schedules or unschedules.
 */

use App\Domain\Content\Models\Post;
use App\Domain\Content\PostState;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/publishing.php';
require_once __DIR__.'/../../Support/posts.php';

beforeEach(function () {
    // A Tuesday, 11:00 in Copenhagen and 12:00 in Johannesburg.
    $this->travelTo('2026-11-24 10:00:00');
    Http::preventStrayRequests();

    $this->fake = fakeChannelAdapter();
    $this->workspace = Workspace::factory()->create(['timezone' => 'Europe/Copenhagen']);
    $this->owner = userWithRole($this->workspace, Role::Owner);
    $this->channel = channelIn($this->workspace, ['display_name' => 'Alpha']);
});

/**
 * A post in the given state with its time at the given instant in UTC.
 */
function postDueAt(Workspace $workspace, PostState $state, array $channels, string $utc): Post
{
    $post = postInState($workspace, $state, $channels);

    DB::table('posts')->where('id', $post->id)->update(['scheduled_at' => $utc]);

    return $post;
}

function rowOf(Post $post): object
{
    return DB::table('posts')->where('id', $post->id)->first();
}

function moveTo(Post $post, string $date): array
{
    return ['date' => $date, 'version' => postVersion($post)];
}

it('moves a post to another day and keeps its time of day and its state', function (PostState $state, string $message) {
    // 09:00 on Wednesday in Copenhagen.
    $post = postDueAt($this->workspace, $state, [$this->channel], '2026-11-25 08:00:00');
    $before = rowOf($post);

    $this->actingAs($this->owner)
        ->from(route('calendar.index'))
        ->post(route('posts.move', $post->id), moveTo($post, '2026-11-27'))
        ->assertRedirect(route('calendar.index'))
        ->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast', ['type' => 'success', 'message' => $message]);

    $after = rowOf($post);

    expect($after->scheduled_at)->toStartWith('2026-11-27 08:00:00')
        ->and($after->state)->toBe($state->value)
        ->and($after->approved_by)->toBe($before->approved_by)
        ->and($after->approved_at)->toBe($before->approved_at);

    $this->fake->assertNothingPublished();
})->with([
    'a draft' => [PostState::Draft, 'The draft is planned for Friday 27 November at 09:00.'],
    'an approved post' => [PostState::Approved, 'The post is planned for Friday 27 November at 09:00. It is approved and not scheduled yet.'],
    'a scheduled post' => [PostState::Scheduled, 'The post goes out on Friday 27 November at 09:00. It stays scheduled.'],
]);

it('never approves a draft', function () {
    $post = postDueAt($this->workspace, PostState::Draft, [$this->channel], '2026-11-25 08:00:00');

    $this->actingAs($this->owner)->post(route('posts.move', $post->id), moveTo($post, '2026-11-27'))->assertSessionHasNoErrors();

    $row = rowOf($post);

    expect($row->state)->toBe('draft')
        ->and($row->approved_by)->toBeNull()
        ->and($row->approved_at)->toBeNull();

    // Its time comes and nothing goes out.
    $this->travelTo('2026-11-27 08:01:00');
    $this->artisan('noongun:dispatch-due-posts');

    expect(stateOf($post))->toBe('draft');
    $this->fake->assertNothingPublished();
});

it('keeps the time on the wall across a change of the clocks', function (string $timezone, string $from, string $date, string $to) {
    $this->workspace->update(['timezone' => $timezone]);
    // Three days before the post is due, so both days are still ahead.
    $this->travelTo(date('Y-m-d H:i:s', strtotime($from.' UTC') - 5 * 86400));

    foreach ([PostState::Draft, PostState::Approved, PostState::Scheduled] as $state) {
        $post = postDueAt($this->workspace, $state, [$this->channel], $from);

        $this->actingAs($this->owner)->post(route('posts.move', $post->id), moveTo($post, $date))->assertSessionHasNoErrors();

        expect(rowOf($post)->scheduled_at)->toStartWith($to, $state->value);
    }
})->with([
    // 09:00 on Friday is 08:00 UTC before the clocks go forward on Sunday 28 March and 07:00 UTC after.
    'Copenhagen, over the Sunday the clocks go forward' => ['Europe/Copenhagen', '2027-03-26 08:00:00', '2027-03-29', '2027-03-29 07:00:00'],
    'Copenhagen, back over that Sunday' => ['Europe/Copenhagen', '2027-03-30 07:00:00', '2027-03-27', '2027-03-27 08:00:00'],
    'Copenhagen, over the Sunday the clocks go back' => ['Europe/Copenhagen', '2027-10-29 07:00:00', '2027-11-01', '2027-11-01 08:00:00'],
    // 02:30 does not exist on 28 March. The post goes out at 03:30 that day.
    'Copenhagen, into the hour the clocks skip' => ['Europe/Copenhagen', '2027-03-26 01:30:00', '2027-03-28', '2027-03-28 01:30:00'],
    'Johannesburg has no clock change' => ['Africa/Johannesburg', '2027-03-26 07:00:00', '2027-03-29', '2027-03-29 07:00:00'],
    // 00:30 on Saturday in Johannesburg is still Friday in UTC.
    'Johannesburg, past midnight' => ['Africa/Johannesburg', '2027-03-26 22:30:00', '2027-03-29', '2027-03-28 22:30:00'],
    // 00:30 on Thursday in Copenhagen is Wednesday in UTC.
    'Copenhagen, past midnight' => ['Europe/Copenhagen', '2027-01-13 23:30:00', '2027-01-16', '2027-01-15 23:30:00'],
]);

it('does not lift a post that is going out, is out, has failed or was rejected', function (PostState $state, string $message) {
    $post = postDueAt($this->workspace, $state, [$this->channel], '2026-11-25 08:00:00');
    $before = rowOf($post);

    $this->actingAs($this->owner)
        ->from(route('calendar.index'))
        ->post(route('posts.move', $post->id), moveTo($post, '2026-11-27'))
        ->assertRedirect(route('calendar.index'))
        ->assertInertiaFlash('toast', ['type' => 'error', 'message' => $message]);

    expect(rowOf($post))->toEqual($before);
    $this->fake->assertNothingPublished();
})->with([
    'publishing' => [PostState::Publishing, 'That is not possible: the post is being published now.'],
    'published' => [PostState::Published, 'That is not possible: the post is published now.'],
    'failed' => [PostState::Failed, 'That is not possible: the post has failed.'],
    'rejected' => [PostState::Rejected, 'That is not possible: the post is rejected now.'],
]);

it('refuses a day on which the time makes no sense, and leaves the post where it was', function (PostState $state, string $date, string $message) {
    $post = postDueAt($this->workspace, $state, [$this->channel], '2026-11-25 08:00:00');
    $before = rowOf($post);

    $this->actingAs($this->owner)
        ->from(route('calendar.index'))
        ->post(route('posts.move', $post->id), moveTo($post, $date))
        ->assertRedirect(route('calendar.index'))
        ->assertSessionHasErrors(['scheduled_at' => $message]);

    expect(rowOf($post))->toEqual($before);
})->with([
    // 09:00 today was two hours ago in Copenhagen.
    'a draft, earlier today' => [PostState::Draft, '2026-11-24', 'The scheduled time has passed. Choose a time in the future.'],
    'an approved post, yesterday' => [PostState::Approved, '2026-11-23', 'The scheduled time has passed. Choose a time in the future.'],
    'a scheduled post, earlier today' => [PostState::Scheduled, '2026-11-24', 'The scheduled time has passed. Choose a time in the future.'],
    'a scheduled post, more than a year ahead' => [PostState::Scheduled, '2028-01-03', 'The scheduled time is more than a year ahead.'],
]);

it('refuses a day after the access to a channel ends, with the date on the clock of the workspace', function (string $timezone, string $date) {
    $this->workspace->update(['timezone' => $timezone]);
    inWorkspace($this->workspace, fn () => $this->channel->forceFill(['token_expires_at' => '2026-12-01 22:30:00'])->save());

    foreach ([PostState::Draft, PostState::Approved, PostState::Scheduled] as $state) {
        $post = postDueAt($this->workspace, $state, [$this->channel], '2026-11-25 08:00:00');
        $before = rowOf($post);

        $this->actingAs($this->owner)
            ->post(route('posts.move', $post->id), moveTo($post, '2026-12-03'))
            ->assertSessionHasErrors(['scheduled_at' => "The access to Alpha ends on {$date}, before this post is due. Connect Alpha again on the Channels page before then, or choose an earlier time."]);

        expect(rowOf($post))->toEqual($before);
    }
})->with([
    'Europe/Copenhagen' => ['Europe/Copenhagen', '1 December 2026'],
    'Africa/Johannesburg' => ['Africa/Johannesburg', '2 December 2026'],
]);

it('refuses to move a scheduled post whose channel can no longer publish', function () {
    $post = postDueAt($this->workspace, PostState::Scheduled, [$this->channel], '2026-11-25 08:00:00');
    $before = rowOf($post);
    inWorkspace($this->workspace, fn () => $this->channel->disconnect());

    $this->actingAs($this->owner)
        ->post(route('posts.move', $post->id), moveTo($post, '2026-11-27'))
        ->assertSessionHasErrors(['variants.'.variantsOf($post)[0]->id.'.channel' => 'Alpha is disconnected.']);

    expect(rowOf($post))->toEqual($before);
});

it('does not move a post from a page that is out of date', function () {
    $post = postDueAt($this->workspace, PostState::Scheduled, [$this->channel], '2026-11-25 08:00:00');
    $seen = postVersion($post);

    // Someone moves it to the afternoon in another window.
    $this->actingAs($this->owner)
        ->post(route('posts.schedule', $post->id), ['scheduled_at' => '2026-11-25T15:00'])
        ->assertSessionHasNoErrors();

    $before = rowOf($post);

    $this->post(route('posts.move', $post->id), ['date' => '2026-11-27', 'version' => $seen])
        ->assertSessionHasErrors(['version' => 'The post was changed after this page was loaded. The calendar shows it as it is now.']);

    expect(rowOf($post))->toEqual($before);

    $this->post(route('posts.move', $post->id), ['date' => '2026-11-27'])->assertSessionHasErrors('version');

    expect(rowOf($post))->toEqual($before);
});

it('needs a day that is one', function (array $payload, string $message) {
    $post = postDueAt($this->workspace, PostState::Scheduled, [$this->channel], '2026-11-25 08:00:00');
    $before = rowOf($post);

    $this->actingAs($this->owner)
        ->post(route('posts.move', $post->id), [...$payload, 'version' => postVersion($post)])
        ->assertSessionHasErrors(['date' => $message]);

    expect(rowOf($post))->toEqual($before);
})->with([
    'no day' => [[], 'Choose a day.'],
    'a day that does not exist' => [['date' => '2026-02-31'], 'The day is not a valid date.'],
    'a day with a time' => [['date' => '2026-11-27T09:00'], 'The day is not a valid date.'],
    'words' => [['date' => 'tomorrow'], 'The day is not a valid date.'],
]);

it('has nothing to move on a post without a time', function () {
    $post = postInState($this->workspace, PostState::Draft, [$this->channel]);

    $this->actingAs($this->owner)
        ->post(route('posts.move', $post->id), moveTo($post, '2026-11-27'))
        ->assertSessionHasErrors(['date' => 'The post has no time yet. Open it and give it one.']);

    expect(rowOf($post)->scheduled_at)->toBeNull();
});

it('leaves a post alone that is dropped on its own day', function () {
    $post = postDueAt($this->workspace, PostState::Scheduled, [$this->channel], '2026-11-25 08:00:00');
    $before = rowOf($post);

    $this->actingAs($this->owner)
        ->post(route('posts.move', $post->id), moveTo($post, '2026-11-25'))
        ->assertSessionHasNoErrors();

    expect(rowOf($post))->toEqual($before);
});

it('tells the calendar which posts can be moved, and gives each the mark a move sends back', function () {
    $movable = [
        postDueAt($this->workspace, PostState::Draft, [$this->channel], '2026-11-25 08:00:00'),
        postDueAt($this->workspace, PostState::Approved, [$this->channel], '2026-11-25 09:00:00'),
        postDueAt($this->workspace, PostState::Scheduled, [$this->channel], '2026-11-25 10:00:00'),
    ];
    $fixed = [
        postDueAt($this->workspace, PostState::Publishing, [$this->channel], '2026-11-24 09:59:00'),
        postDueAt($this->workspace, PostState::Published, [$this->channel], '2026-11-23 08:00:00'),
        postDueAt($this->workspace, PostState::Failed, [$this->channel], '2026-11-23 12:00:00'),
    ];

    $this->actingAs($this->owner)->get(route('calendar.index'))
        ->assertInertia(fn (Assert $page) => $page->where('days', function ($days) use ($movable, $fixed) {
            $entries = calendarEntriesByPost($days);

            foreach ($movable as $post) {
                expect($entries[$post->id]['movable'])->toBeTrue()
                    ->and($entries[$post->id]['version'])->toBe(postVersion($post));
            }

            foreach ($fixed as $post) {
                expect($entries[$post->id]['movable'])->toBeFalse();
            }

            return true;
        }));
});

/**
 * @param  iterable<int, array<string, mixed>>  $days
 * @return array<int, array<string, mixed>>
 */
function calendarEntriesByPost(iterable $days): array
{
    $entries = [];

    foreach ($days as $day) {
        foreach ($day['posts'] as $entry) {
            $entries[$entry['id']] = $entry;
        }
    }

    return $entries;
}
