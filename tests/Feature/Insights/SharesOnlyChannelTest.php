<?php

use App\Domain\Channels\Contracts\Metric;
use App\Domain\Insights\ChannelPolling;
use App\Domain\Insights\EngagementScore;
use App\Domain\Insights\Performance;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../../Support/publishing.php';
require_once __DIR__.'/../../Support/posts.php';
require_once __DIR__.'/../../Support/insights.php';

/**
 * A channel that was connected without the permission for reactions and
 * comments reads shares alone (issue #30). Its posts are shown, are not
 * given a score and are not ranked, and every page names the permission.
 */
beforeEach(function () {
    $this->travelTo('2026-11-27 10:00:00');
    Queue::fake();
    config(['noongun.insights.min_measured_posts' => 2]);

    $this->fake = fakeMetricsAdapter()
        ->givesMetrics([Metric::Reactions, Metric::Comments, Metric::Shares])
        ->channelsLack('pages_read_user_content', [Metric::Reactions, Metric::Comments]);
    fakeChannelAdapter('linkedin');

    $this->workspace = Workspace::factory()->create(['timezone' => 'Europe/Copenhagen']);
    $this->owner = userWithRole($this->workspace, Role::Owner);
    $this->page = channelIn($this->workspace, ['display_name' => 'Kloof Street Books']);

    $this->shared = function (int $shares, int $daysAgo = 3) {
        $variant = publishedVariant($this->workspace, $this->page, now()->subDays($daysAgo));
        snapshotFor($variant, ['shares' => $shares]);

        return $variant;
    };

    $this->insights = fn (array $query = []): array => $this->actingAs($this->owner)
        ->get(route('insights.index', $query))
        ->assertOk()
        ->inertiaProps();

    $this->numbersOf = fn (int $postId): ?array => $this->actingAs($this->owner)
        ->get(route('posts.show', $postId))
        ->assertOk()
        ->inertiaProps('insights');
});

it('gives no score to numbers that lack reactions or comments, in PHP and in the database', function () {
    $variant = ($this->shared)(9);

    $inDatabase = DB::table('metric_snapshots')
        ->where('post_variant_id', $variant->id)
        ->selectRaw(EngagementScore::COMPARABLE_SQL.' as score', EngagementScore::comparableBindings())
        ->value('score');

    expect($inDatabase)->toBeNull()
        ->and(EngagementScore::comparable(snapshotsOf($variant)[0]->reading()))->toBeNull()
        ->and(EngagementScore::comparableMetrics())->toBe([Metric::Reactions, Metric::Comments, Metric::Shares])
        ->and(EngagementScore::sum([null, null]))->toBeNull()
        ->and(EngagementScore::sum([null, 0.0, 2.5]))->toBe(2.5);
});

it('shows the shares on the Insights page and ranks nothing, with the reason', function () {
    ($this->shared)(9);
    ($this->shared)(1, 4);
    ($this->shared)(0, 5);

    $props = ($this->insights)();
    $channel = $props['channels'][0];

    expect($props['status'])->toBe('ok')
        ->and($props['totals'])->toMatchArray(['measured' => 3, 'score' => null])
        ->and($props['totals']['numbers'])->toMatchArray(['reactions' => null, 'comments' => null, 'shares' => 10])
        // Three measured posts and a minimum of two: still nothing is called the best.
        ->and($props['ranked'])->toBeFalse()
        ->and($props['top'])->toBe([])
        ->and($props['pillars'][0])->toMatchArray(['measured' => 3, 'scored' => 0, 'enough' => false, 'average_score' => null])
        ->and($channel)->toMatchArray([
            'name' => 'Kloof Street Books',
            'metrics' => ['shares'],
            'needs_permission' => ['reactions', 'comments'],
            'missing_permissions' => [['name' => 'pages_read_user_content', 'metrics' => ['reactions', 'comments'], 'requested' => true, 'setting' => 'FAKE_SCOPES']],
            'compared' => false,
            'measured' => 3,
            'scored' => 0,
            'score' => null,
        ])
        ->and($channel['numbers']['shares'])->toEqual(['total' => 10, 'average' => 3.33, 'with' => 3]);
});

it('leaves the dashboard without a best post', function () {
    ($this->shared)(9);
    ($this->shared)(1, 4);

    $block = $this->actingAs($this->owner)->get(route('dashboard'))->inertiaProps('insights');

    expect($block)->toMatchArray(['measured' => 2, 'score' => null, 'best' => null]);
});

it('does not let a post with shares alone compete with posts that have every number', function () {
    // Read while the permission was missing, and too old to be read again.
    $before = ($this->shared)(50, 25);
    $full = publishedVariant($this->workspace, $this->page, now()->subDays(3));
    snapshotFor($full, ['reactions' => 4, 'comments' => 1, 'shares' => 0]);
    $quiet = publishedVariant($this->workspace, $this->page, now()->subDays(4));
    snapshotFor($quiet, ['reactions' => 1, 'comments' => 0, 'shares' => 0]);

    $props = ($this->insights)(['period' => '28']);
    $top = inWorkspace($this->workspace, fn () => app(Performance::class)->topPosts(now()->subDays(28), now(), 10));

    expect(array_column($props['top'], 'post_id'))->toBe([$full->post_id, $quiet->post_id])
        ->and($props['ranked'])->toBeTrue()
        ->and(array_map(fn ($post) => $post->postId, $top))->not->toContain($before->post_id)
        // Its shares are still part of what the period added up to.
        ->and($props['totals']['numbers']['shares'])->toBe(50)
        ->and($props['totals']['score'])->toBe(7)
        ->and($props['channels'][0])->toMatchArray(['measured' => 3, 'scored' => 2, 'score' => 7, 'average_score' => 3.5]);
});

it('names the permission on the post page, and gives the post no score', function () {
    $variant = ($this->shared)(4, 1);

    $numbers = ($this->numbersOf)($variant->post_id);
    $row = $numbers['variants'][0];

    expect($row)->toMatchArray([
        'state' => 'measured',
        'score' => null,
        'needs_permission' => ['reactions', 'comments'],
        'missing_permissions' => [['name' => 'pages_read_user_content', 'metrics' => ['reactions', 'comments'], 'requested' => true, 'setting' => 'FAKE_SCOPES']],
    ])
        ->and($row['numbers']['reactions'])->toBe(['value' => null, 'kept_since' => null, 'missing' => 'permission'])
        ->and($row['numbers']['shares'])->toBe(['value' => 4, 'kept_since' => null, 'missing' => null])
        ->and($numbers['total'])->toMatchArray(['score' => null, 'measured' => 1]);
});

it('adds up the scores of the channels that have one for a post on several', function () {
    $this->fake->channelsMayRead(null);
    $second = channelIn($this->workspace, ['display_name' => 'Second Page']);
    $variant = publishedVariant($this->workspace, $this->page, now()->subDay());
    snapshotFor($variant, ['reactions' => 5, 'comments' => 1, 'shares' => 0]);
    snapshotFor(alsoPublishedOn($this->workspace, $variant, $second), ['shares' => 6]);

    $numbers = ($this->numbersOf)($variant->post_id);

    expect(array_column($numbers['variants'], 'score'))->toBe([7, null])
        // Not 7 + 6 x 3: the shares of a channel without a score are shown and not scored.
        ->and($numbers['total']['score'])->toBe(7)
        ->and($numbers['total']['numbers']['shares'])->toBe(6);
});

it('says of a paused channel which permission Facebook named', function () {
    $variant = publishedVariant($this->workspace, $this->page, now()->subMinutes(30));
    ChannelPolling::pauseForPermission($this->page->id, 21600, 'pages_read_user_content');

    expect(($this->numbersOf)($variant->post_id)['variants'][0]['pause'])
        ->toBe(['kind' => 'permission', 'until' => '2026-11-27T16:00:00+00:00', 'permission' => 'pages_read_user_content'])
        ->and(($this->insights)()['channels'][0]['pause'])->toMatchArray(['kind' => 'permission', 'permission' => 'pages_read_user_content']);
});

it('says so when Facebook could not show a post at the last reading, before Noon Gun stops asking', function () {
    $variant = publishedVariant($this->workspace, $this->page, now()->subHours(3));
    DB::table('post_variants')->where('id', $variant->id)->update(['metrics_gone_count' => 1, 'metrics_checked_at' => now()->subMinutes(30)]);

    expect(($this->numbersOf)($variant->post_id)['variants'][0])->toMatchArray(['state' => 'pending', 'not_shown' => true, 'gone' => false]);

    DB::table('post_variants')->where('id', $variant->id)->update(['metrics_gone_count' => 3]);

    expect(($this->numbersOf)($variant->post_id)['variants'][0])->toMatchArray(['state' => 'gone', 'not_shown' => false, 'gone' => true]);
});

it('pauses with the name of the permission when an adapter says which one is missing', function () {
    $variant = publishedVariant($this->workspace, $this->page, now()->subHours(2));
    $this->fake->failMetricsForPermission('pages_read_user_content');

    runFetchMetrics($this->page);

    $channel = inWorkspace($this->workspace, fn () => $this->page->fresh());

    expect(ChannelPolling::pauseOf($this->page->id))->toMatchArray(['kind' => 'permission', 'permission' => 'pages_read_user_content'])
        ->and($channel->canPublish())->toBeTrue()
        ->and(snapshotsOf($variant))->toBe([]);

    // A good token check ends it, as it ends a pause about the token.
    ChannelPolling::connectedAgain($this->page->id);

    expect(ChannelPolling::pauseOf($this->page->id))->toBeNull();
});

describe('workspace isolation', function () {
    it('does not count or show the shares of another workspace', function () {
        $other = Workspace::factory()->create();
        snapshotFor(publishedVariant($other, null, now()->subDays(3)), ['shares' => 999]);
        snapshotFor(publishedVariant($other, null, now()->subDays(3)), ['reactions' => 999, 'comments' => 999, 'shares' => 999]);
        ($this->shared)(2);

        $props = ($this->insights)();

        expect($props['totals']['numbers']['shares'])->toBe(2)
            ->and($props['totals']['score'])->toBeNull()
            ->and($props['top'])->toBe([])
            ->and($props['channels'])->toHaveCount(1);
    });
});
