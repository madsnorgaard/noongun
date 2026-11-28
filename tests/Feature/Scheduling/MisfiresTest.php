<?php

use App\Domain\Content\Models\Post;
use App\Domain\Content\PostState;
use App\Domain\Scheduling\Misfires;
use App\Domain\Scheduling\SettleInterruptedPost;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/publishing.php';
require_once __DIR__.'/../../Support/posts.php';

beforeEach(function () {
    $this->travelTo('2026-11-24 10:00:00');
    Http::preventStrayRequests();
    fakeChannelAdapter();

    $this->workspace = Workspace::factory()->create(['timezone' => 'Africa/Johannesburg']);
    $this->owner = userWithRole($this->workspace, Role::Owner);
});

function misfireAt(Workspace $workspace, string $utc): Post
{
    $post = postInState($workspace, PostState::Failed);

    DB::table('posts')->where('id', $post->id)->update(['failed_at' => $utc]);

    return $post;
}

function daysSinceMisfire(Workspace $workspace): ?int
{
    return inWorkspace($workspace, fn () => app(Misfires::class)->daysSinceLast($workspace));
}

function endPublishing(Workspace $workspace, Post $post): PostState
{
    return inWorkspace($workspace, fn () => Post::query()->findOrFail($post->id)->finishPublishing());
}

describe('what counts as a misfire', function () {
    it('records the moment a round of publishing ends as failed', function () {
        $post = postInState($this->workspace, PostState::Publishing);

        expect(freshPost($post)->failed_at)->toBeNull()
            ->and(endPublishing($this->workspace, $post))->toBe(PostState::Failed)
            ->and(freshPost($post)->failed_at?->toDateTimeString())->toBe('2026-11-24 10:00:00');
    });

    it('records nothing for a post that goes out', function () {
        $post = postInState($this->workspace, PostState::Publishing);

        DB::table('post_variants')->where('post_id', $post->id)->update(['external_id' => 'ext_1', 'published_at' => now()]);

        expect(endPublishing($this->workspace, $post))->toBe(PostState::Published)
            ->and(freshPost($post)->failed_at)->toBeNull()
            ->and(daysSinceMisfire($this->workspace))->toBeNull();
    });

    it('counts a post with one text out and one not', function () {
        $post = postInState($this->workspace, PostState::Publishing, 2);

        DB::table('post_variants')->where('id', variantsOf($post)[0]->id)->update(['external_id' => 'ext_1', 'published_at' => now()]);

        expect(endPublishing($this->workspace, $post))->toBe(PostState::Failed)
            ->and(daysSinceMisfire($this->workspace))->toBe(0);
    });

    it('counts a post whose outcome is unknown', function () {
        $post = postInState($this->workspace, PostState::Publishing);

        DB::table('post_variants')->where('post_id', $post->id)->update(['outcome_unknown_since' => now()]);

        $state = inWorkspace($this->workspace, fn () => app(SettleInterruptedPost::class)->handle(Post::query()->findOrFail($post->id)));

        expect($state)->toBe(PostState::Failed)
            ->and(variantsOf($post)[0]->hasUnknownOutcome())->toBeTrue()
            ->and(daysSinceMisfire($this->workspace))->toBe(0);
    });

    it('does not count an attempt that is tried again while the post is still publishing', function () {
        $post = postInState($this->workspace, PostState::Publishing);

        DB::table('post_variants')->where('post_id', $post->id)->update(['error' => 'The platform is busy.']);

        expect(freshPost($post)->failed_at)->toBeNull()
            ->and(daysSinceMisfire($this->workspace))->toBeNull();
    });

    it('still counts a misfire after a person sent the post again and it went out', function () {
        $post = misfireAt($this->workspace, '2026-11-21 10:00:00');

        inWorkspace($this->workspace, function () use ($post) {
            $post = Post::query()->findOrFail($post->id);
            $post->retry();

            expect($post->claimForPublishing())->toBeTrue();
        });

        DB::table('post_variants')->where('post_id', $post->id)->update(['external_id' => 'ext_1', 'published_at' => now(), 'error' => null]);

        expect(endPublishing($this->workspace, $post))->toBe(PostState::Published)
            ->and(daysSinceMisfire($this->workspace))->toBe(3);
    });

    it('is a column that can be taken away and added again, filled for posts that are failed', function () {
        $failed = postInState($this->workspace, PostState::Failed);
        $published = postInState($this->workspace, PostState::Published);

        DB::table('posts')->where('id', $failed->id)->update(['updated_at' => '2026-11-20 09:30:00']);

        $migration = require database_path('migrations/2026_11_28_000001_record_when_a_post_failed.php');

        $migration->down();
        expect(Schema::hasColumn('posts', 'failed_at'))->toBeFalse();

        $migration->up();
        expect(DB::table('posts')->where('id', $failed->id)->value('failed_at'))->toBe('2026-11-20 09:30:00')
            ->and(DB::table('posts')->where('id', $published->id)->value('failed_at'))->toBeNull()
            ->and(daysSinceMisfire($this->workspace))->toBe(4);
    });

    it('cannot be set by saving the post', function () {
        $post = postInState($this->workspace, PostState::Draft);

        inWorkspace($this->workspace, function () use ($post) {
            $post = Post::query()->findOrFail($post->id);
            $post->failed_at = now();

            expect(fn () => $post->save())->toThrow(Exception::class);
        });
    });
});

describe('the days since the last one', function () {
    it('is nothing for a workspace that never had one', function () {
        postInState($this->workspace, PostState::Published);
        postInState($this->workspace, PostState::Draft);

        expect(daysSinceMisfire($this->workspace))->toBeNull();
    });

    it('counts calendar days on the clock of the workspace', function (string $timezone, string $failedAt, string $now, int $days) {
        $this->workspace->update(['timezone' => $timezone]);
        misfireAt($this->workspace, $failedAt);

        $this->travelTo($now);

        expect(daysSinceMisfire($this->workspace))->toBe($days);
    })->with([
        'Johannesburg, the same day' => ['Africa/Johannesburg', '2026-11-24 08:00:00', '2026-11-24 21:59:59', 0],
        'Johannesburg, past its midnight, which is 22:00 UTC' => ['Africa/Johannesburg', '2026-11-24 21:50:00', '2026-11-24 22:00:00', 1],
        'Johannesburg, two weeks' => ['Africa/Johannesburg', '2026-11-10 10:00:00', '2026-11-24 10:00:00', 14],
        'Copenhagen, the same day' => ['Europe/Copenhagen', '2026-11-24 08:00:00', '2026-11-24 22:59:59', 0],
        'Copenhagen, past its midnight, which is 23:00 UTC' => ['Europe/Copenhagen', '2026-11-24 22:50:00', '2026-11-24 23:00:00', 1],
        'Copenhagen, across the night the clocks go forward' => ['Europe/Copenhagen', '2027-03-27 22:30:00', '2027-03-28 22:30:00', 2],
        'Copenhagen, across the night the clocks go back' => ['Europe/Copenhagen', '2027-10-30 12:00:00', '2027-11-01 12:00:00', 2],
    ]);

    it('counts from the last one', function () {
        misfireAt($this->workspace, '2026-11-01 10:00:00');
        misfireAt($this->workspace, '2026-11-20 10:00:00');
        misfireAt($this->workspace, '2026-11-12 10:00:00');

        expect(daysSinceMisfire($this->workspace))->toBe(4);
    });

    it('reads it in one query, however many posts failed', function () {
        foreach (range(1, 5) as $day) {
            misfireAt($this->workspace, "2026-11-0{$day} 10:00:00");
        }

        DB::enableQueryLog();
        daysSinceMisfire($this->workspace);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        expect($queries)->toHaveCount(1);
    });
});

describe('workspace isolation', function () {
    it('never counts a misfire of another workspace', function () {
        $elsewhere = Workspace::factory()->create(['timezone' => 'Europe/Copenhagen']);
        misfireAt($elsewhere, '2026-11-23 10:00:00');
        misfireAt($this->workspace, '2026-11-14 10:00:00');

        expect(daysSinceMisfire($this->workspace))->toBe(10)
            ->and(daysSinceMisfire($elsewhere))->toBe(1);
    });

    it('has none on record when only another workspace had one', function () {
        $elsewhere = Workspace::factory()->create();
        misfireAt($elsewhere, '2026-11-23 10:00:00');

        expect(daysSinceMisfire($this->workspace))->toBeNull();

        $this->actingAs($this->owner)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('misfire', ['days' => null]));
    });

    it('does not read across workspaces when asked from inside another one', function () {
        $elsewhere = Workspace::factory()->create();
        misfireAt($this->workspace, '2026-11-14 10:00:00');

        expect(inWorkspace($elsewhere, fn () => app(Misfires::class)->daysSinceLast($this->workspace)))->toBeNull();
    });
});

describe('on the dashboard', function () {
    it('shows the days to everyone who sees posts', function (Role $role) {
        misfireAt($this->workspace, '2026-11-14 10:00:00');

        $this->actingAs(userWithRole($this->workspace, $role))->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('misfire', ['days' => 10]));
    })->with([Role::Owner, Role::Editor, Role::Viewer]);

    it('has no figure for someone without a workspace', function () {
        misfireAt($this->workspace, '2026-11-14 10:00:00');

        $this->actingAs(User::factory()->create())->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('misfire', null));
    });
});
