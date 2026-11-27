<?php

use App\Domain\Channels\ChannelStatus;
use App\Domain\Channels\Contracts\Metric;
use App\Domain\Channels\Contracts\MetricReading;
use App\Domain\Channels\Contracts\MissingPermission;
use App\Domain\Channels\Exceptions\ChannelException;
use App\Domain\Channels\Models\Channel;
use App\Domain\Content\Models\PostVariant;
use App\Domain\Insights\ChannelPolling;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

require_once __DIR__.'/../../../Support/facebook.php';
require_once __DIR__.'/../../../Support/publishing.php';
require_once __DIR__.'/../../../Support/posts.php';
require_once __DIR__.'/../../../Support/insights.php';

/**
 * What the real Graph API answered on 2026-11-27 (issue #30), with the
 * answers that were recorded then: tests/Fixtures/facebook/insights/recorded_*.
 * The adapter alone first, then the adapter and FetchMetricsJob together.
 */
const PERMISSIONS_PAGE_TOKEN = 'test-page-token-kloof-street-books';

const PERMISSIONS_PAGE = '100000000000001';

const PERMISSIONS_POST = '100000000000001_900000000000011';

/** What a Page was connected with before issue #30. */
const SCOPES_BEFORE = ['pages_show_list', 'pages_read_engagement', 'pages_manage_posts', 'business_management'];

beforeEach(function () {
    $shipped = config('noongun.channels.facebook');
    $this->engagementFields = $shipped['metrics']['engagement_fields'];
    $this->sharesField = $shipped['metrics']['post_fields'];

    $this->configure = fn (array $overrides = []) => configureFacebook([
        'scopes' => $shipped['scopes'],
        'insights_scope' => $shipped['insights_scope'],
        'engagement_scope' => $shipped['engagement_scope'],
        'rate_limit_calls_per_day' => $shipped['rate_limit_calls_per_day'],
        'metrics' => $shipped['metrics'],
        ...$overrides,
    ]);

    ($this->configure)();
    $this->travelTo('2026-11-27 10:00:00');

    $this->workspace = Workspace::factory()->create(['timezone' => 'Africa/Johannesburg']);
    $this->channel = channelIn($this->workspace, [
        'external_id' => PERMISSIONS_PAGE,
        'access_token' => PERMISSIONS_PAGE_TOKEN,
        'scopes' => SCOPES_BEFORE,
    ]);

    $this->grant = function (string ...$scopes): void {
        DB::table('channels')->where('id', $this->channel->id)->update(['scopes' => json_encode([...SCOPES_BEFORE, ...$scopes])]);
        $this->channel = inWorkspace($this->workspace, fn () => $this->channel->fresh());
    };

    $this->post = fn (string $postId = PERMISSIONS_POST): PostVariant => publishedAs(
        publishedVariant($this->workspace, $this->channel, now()->subHours(2)),
        $postId,
    );

    /** @return array<int, array<string, int|bool|null>> */
    $this->fetch = fn (array $variants): array => array_map(
        fn (MetricReading $reading): array => $reading->gone ? ['gone' => true] : $reading->toArray(),
        inWorkspace($this->workspace, fn () => facebookAdapter()->fetchMetrics($this->channel, $variants)),
    );

    $this->failure = function (array $variants): ChannelException {
        try {
            ($this->fetch)($variants);
        } catch (ChannelException $exception) {
            return $exception;
        }

        throw new RuntimeException('Reading the metrics did not fail.');
    };

    // Answers every read with what $this->answers holds at that moment, so
    // that a test can change what Facebook says between two runs.
    $this->answerWith = function (string $post, string $insights = 'insights/post_insights'): void {
        $this->answers = ['post' => $post, 'insights' => $insights];

        Http::fake(fn (Request $request) => Http::response(array_map(
            fn (array $read): ?array => facebookBatchEntry($this->answers[$read['kind']], $read['post']),
            facebookBatchReads($request),
        )));
    };

    $this->fieldsAsked = fn (): array => array_values(array_unique(array_merge([], ...array_map(
        fn (Request $request): array => array_map(
            fn (array $read): string => $read['kind'] === 'post' ? $read['query']['fields'] : 'insights',
            facebookBatchReads($request),
        ),
        facebookBatchRequests(),
    ))));
});

describe('reactions and comments need a permission of their own', function () {
    it('takes the name of the permission from the settings and asks for it by default', function () {
        $shipped = config('noongun.channels.facebook');

        expect($shipped['engagement_scope'])->toBe('pages_read_user_content')
            ->and($shipped['scopes'])->toContain('pages_read_user_content')
            ->and(facebookAdapter()->authorizationUrl($this->workspace, 'state'))->toContain('pages_read_user_content');

        // Another name in the settings is the one that counts.
        ($this->configure)(['engagement_scope' => 'pages_read_something_else']);
        ($this->grant)('pages_read_user_content');

        expect(facebookAdapter()->metricsFor($this->channel))->toBe([Metric::Shares]);
    });

    it('says a Page without it reads shares only, and which permission the rest needs', function () {
        $adapter = facebookAdapter();
        $missing = $adapter->missingPermissions($this->channel);

        expect($adapter->metricsFor($this->channel))->toBe([Metric::Shares])
            ->and($adapter->capabilities()->metrics)->toBe(Metric::cases())
            ->and($missing)->toHaveCount(2)
            ->and($missing[0])->toBeInstanceOf(MissingPermission::class)
            ->and([$missing[0]->name, $missing[0]->metrics, $missing[0]->requested, $missing[0]->setting])
            ->toBe(['pages_read_user_content', [Metric::Reactions, Metric::Comments], true, 'FACEBOOK_SCOPES'])
            // Not asked for unless the operator adds it.
            ->and([$missing[1]->name, $missing[1]->metrics, $missing[1]->requested])
            ->toBe(['read_insights', [Metric::Clicks, Metric::Reach], false]);

        ($this->grant)('pages_read_user_content');

        expect($adapter->metricsFor($this->channel))->toBe([Metric::Reactions, Metric::Comments, Metric::Shares])
            ->and(array_map(fn (MissingPermission $permission) => $permission->name, $adapter->missingPermissions($this->channel)))->toBe(['read_insights']);

        ($this->grant)('pages_read_user_content', 'read_insights');

        expect($adapter->metricsFor($this->channel))->toBe(Metric::cases())
            ->and($adapter->missingPermissions($this->channel))->toBe([]);
    });

    it('asks a Page without it for shares only, so that Facebook does not refuse the whole read', function () {
        // What Facebook answers for a post nobody shared: the id and nothing else.
        fakeGraphMetrics(['*' => ['post' => 'insights/recorded_post_shares_only']]);

        $variant = ($this->post)();

        expect(($this->fetch)([$variant]))->toBe([
            $variant->id => ['reactions' => null, 'comments' => null, 'shares' => 0, 'clicks' => null, 'reach' => null],
        ])
            ->and(($this->fieldsAsked)())->toBe([$this->sharesField])
            ->and($this->sharesField)->not->toContain('reactions')->not->toContain('comments');
    });

    it('never takes reactions or comments from an answer it did not ask them of', function () {
        fakeGraphMetrics(['*' => ['post' => 'insights/post_engagement']]);

        $variant = ($this->post)();
        $reading = inWorkspace($this->workspace, fn () => facebookAdapter()->fetchMetrics($this->channel, [$variant]))[$variant->id];

        expect($reading->only(facebookAdapter()->metricsFor($this->channel))->toArray())
            ->toBe(['reactions' => null, 'comments' => null, 'shares' => 2, 'clicks' => null, 'reach' => null]);
    });

    it('reads the totals of a Page that holds it, as Facebook really answers', function (string $fixture, array $numbers) {
        ($this->grant)('pages_read_user_content');
        fakeGraphMetrics(['*' => ['post' => $fixture]]);

        $variant = ($this->post)();

        expect(($this->fetch)([$variant]))->toBe([$variant->id => $numbers])
            ->and(($this->fieldsAsked)())->toBe([$this->engagementFields.','.$this->sharesField]);
    })->with([
        'a post with two reactions' => ['insights/recorded_post_engagement', ['reactions' => 2, 'comments' => 0, 'shares' => 0, 'clicks' => null, 'reach' => null]],
        'a new post' => ['insights/recorded_post_new', ['reactions' => 0, 'comments' => 0, 'shares' => 0, 'clicks' => null, 'reach' => null]],
    ]);

    it('connects a Page that was not granted it, and the token check leaves such a Page alone', function () {
        fakeGraph();

        $channel = inWorkspace($this->workspace, fn () => facebookAdapter()->connect($this->workspace, 'test-auth-code'))->first();

        expect($channel->hasScope('pages_read_user_content'))->toBeFalse()
            ->and($channel->hasScope('pages_manage_posts'))->toBeTrue()
            ->and(facebookAdapter()->metricsFor($channel))->toBe([Metric::Shares]);

        ($this->grant)('pages_read_user_content');

        $checked = inWorkspace($this->workspace, fn () => facebookAdapter()->refreshToken($this->channel));

        // debug_token no longer lists it: recorded, and the Page keeps publishing.
        expect($checked->status)->toBe(ChannelStatus::Active)
            ->and($checked->canPublish())->toBeTrue()
            ->and($checked->hasScope('pages_read_user_content'))->toBeFalse();
    });

    it('lists the permissions the sign-in asks for in the setup guide, and which of them only numbers need', function () {
        $steps = facebookAdapter()->setupSteps();

        expect($steps)->toHaveCount(2)
            ->and($steps[0])->toContain('pages_show_list, pages_read_engagement, pages_manage_posts, pages_read_user_content')->toContain('FACEBOOK_SCOPES')
            ->and($steps[1])->toContain('pages_read_user_content')->toContain('connects and publishes without it');

        ($this->configure)(['scopes' => ['pages_show_list', 'pages_read_engagement', 'pages_manage_posts']]);

        expect(facebookAdapter()->setupSteps())->toHaveCount(1);
    });
});

describe('a read Facebook refuses for a permission it names', function () {
    beforeEach(function () {
        // Recorded as held, and Facebook says otherwise.
        ($this->grant)('pages_read_user_content');
    });

    it('fails naming the permission, without asking for a reconnect', function () {
        fakeGraphMetrics(['*' => ['post' => 'insights/recorded_error_user_content_permission']]);

        $exception = ($this->failure)([($this->post)(), ($this->post)('100000000000001_900000000000012')]);

        expect($exception->missingPermission())->toBe('pages_read_user_content')
            ->and($exception->requiresReconnect)->toBeFalse()
            ->and($exception->retryable)->toBeFalse()
            ->and($exception->getMessage())->toContain('pages_read_user_content')->toContain('FACEBOOK_SCOPES')->toContain('connect the Page again')
            ->not->toContain('no longer accepts this connection')
            ->and($exception->context())->toMatchArray(['code' => 10, 'http_status' => 400, 'missing_permission' => 'pages_read_user_content', 'requires_reconnect' => false])
            ->and(json_encode($exception->context()).$exception->getMessage())->not->toContain(PERMISSIONS_PAGE_TOKEN);
    });

    it('does the same when the batch itself is refused that way', function () {
        Http::fake(fn () => facebookResponse('insights/recorded_error_user_content_permission', 400));

        $exception = ($this->failure)([($this->post)()]);

        expect($exception->missingPermission())->toBe('pages_read_user_content')
            ->and($exception->requiresReconnect)->toBeFalse();
    });

    it('still asks for a reconnect when Facebook names no permission', function () {
        fakeGraphMetrics(['*' => ['post' => 'error_permission']]);

        $exception = ($this->failure)([($this->post)()]);

        expect($exception->missingPermission())->toBeNull()
            ->and($exception->requiresReconnect)->toBeTrue();
    });

    it('pauses reading with the name of the permission, and the channel keeps publishing', function () {
        Log::spy();
        fakeGraphMetrics(['*' => ['post' => 'insights/recorded_error_user_content_permission']]);
        $variant = ($this->post)();

        runFetchMetrics($this->channel);
        runFetchMetrics($this->channel);

        Http::assertSentCount(1);

        $channel = inWorkspace($this->workspace, fn () => $this->channel->fresh());
        $pause = ChannelPolling::pauseOf($this->channel->id);

        expect($pause)->toMatchArray(['kind' => ChannelPolling::PAUSE_PERMISSION, 'permission' => 'pages_read_user_content'])
            ->and($pause['until']->toDateTimeString())->toBe('2026-11-27 16:00:00')
            ->and($channel->status)->toBe(ChannelStatus::Active)
            ->and($channel->canPublish())->toBeTrue()
            ->and(snapshotsOf($variant))->toBe([])
            ->and(goneCount($variant))->toBe(0);

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'a permission is missing')
            && $context['missing_permission'] === 'pages_read_user_content'
            && $context['requires_reconnect'] === false
            && str_contains($context['message'], 'pages_read_user_content')
            && ! str_contains(json_encode($context), PERMISSIONS_PAGE_TOKEN));

        // Connecting the Page again ends the pause at once.
        inWorkspace($this->workspace, fn () => Channel::recordConnection('facebook', PERMISSIONS_PAGE, [
            'display_name' => 'Kloof Street Books',
            'access_token' => 'test-page-token-after-reconnect',
        ]));

        expect(ChannelPolling::isPaused($this->channel->id))->toBeFalse();
    });
});

describe('one post Facebook cannot load', function () {
    beforeEach(function () {
        ($this->grant)('pages_read_user_content');
    });

    it('is that post answering "gone", also when it is the only post asked about', function () {
        fakeGraphMetrics([PERMISSIONS_POST => ['post' => 'insights/recorded_error_post_not_loadable']]);

        $deleted = ($this->post)();

        expect(($this->fetch)([$deleted]))->toBe([$deleted->id => ['gone' => true]]);

        $other = ($this->post)('100000000000001_900000000000012');

        expect(($this->fetch)([$deleted, $other]))->toBe([
            $deleted->id => ['gone' => true],
            $other->id => ['reactions' => 12, 'comments' => 3, 'shares' => 2, 'clicks' => null, 'reach' => null],
        ]);
    });

    it('is about the token instead when the Page does not hold the permission the answer names', function () {
        DB::table('channels')->where('id', $this->channel->id)->update(['scopes' => json_encode(['pages_show_list', 'pages_manage_posts'])]);
        $this->channel = inWorkspace($this->workspace, fn () => $this->channel->fresh());
        fakeGraphMetrics(['*' => ['post' => 'insights/recorded_error_post_not_loadable']]);

        $exception = ($this->failure)([($this->post)()]);

        expect($exception->missingPermission())->toBe('pages_read_engagement')
            ->and($exception->requiresReconnect)->toBeFalse();
    });

    it('counts towards the answers after which the post is not asked about, and never pauses the channel', function () {
        Log::spy();
        fakeGraphMetrics([PERMISSIONS_POST => ['post' => 'insights/recorded_error_post_not_loadable']]);
        $deleted = ($this->post)();

        foreach ([1, 2, 3] as $round) {
            runFetchMetrics($this->channel);

            expect(goneCount($deleted))->toBe($round)
                ->and(ChannelPolling::isPaused($this->channel->id))->toBeFalse()
                ->and(metricsCheckedAt($deleted))->not->toBeNull();

            $this->travel(61)->minutes();
        }

        runFetchMetrics($this->channel);

        // config('noongun.insights.gone_after') answers: the fourth run asks nothing.
        Http::assertSentCount(3);
        Log::shouldNotHaveReceived('warning');

        expect(inWorkspace($this->workspace, fn () => $this->channel->fresh())->status)->toBe(ChannelStatus::Active)
            ->and(snapshotsOf($deleted))->toBe([]);
    });

    it('keeps the numbers the post had', function () {
        $variant = ($this->post)();
        ($this->answerWith)('insights/recorded_post_engagement');
        runFetchMetrics($this->channel);

        $this->travel(61)->minutes();
        $this->answers['post'] = 'insights/recorded_error_post_not_loadable';
        runFetchMetrics($this->channel);

        expect(snapshotsOf($variant))->toHaveCount(1)
            ->and(snapshotsOf($variant)[0]->reading()->reactions)->toBe(2)
            ->and(goneCount($variant))->toBe(1);
    });
});

describe('insights that come back empty', function () {
    it('are not asked for at all without read_insights, and reach and clicks are not claimed', function () {
        ($this->grant)('pages_read_user_content');
        fakeGraphMetrics(['*' => ['post' => 'insights/recorded_post_engagement', 'insights' => 'insights/recorded_post_insights_without_read_insights']]);

        $variant = ($this->post)();

        expect(facebookAdapter()->metricsFor($this->channel))->not->toContain(Metric::Clicks)->not->toContain(Metric::Reach)
            ->and(($this->fetch)([$variant]))->toBe([
                $variant->id => ['reactions' => 2, 'comments' => 0, 'shares' => 0, 'clicks' => null, 'reach' => null],
            ])
            ->and(($this->fieldsAsked)())->not->toContain('insights');
    });

    it('give no number, which is not zero, and the address in the answer is never requested', function () {
        ($this->grant)('pages_read_user_content', 'read_insights');
        fakeGraphMetrics(['*' => ['post' => 'insights/recorded_post_engagement', 'insights' => 'insights/recorded_post_insights_without_read_insights']]);

        $variant = ($this->post)();

        expect(($this->fetch)([$variant]))->toBe([
            $variant->id => ['reactions' => 2, 'comments' => 0, 'shares' => 0, 'clicks' => null, 'reach' => null],
        ]);

        Http::assertSentCount(1);
    });

    it('do not replace reach and clicks the post already has', function () {
        ($this->grant)('pages_read_user_content', 'read_insights');
        $variant = ($this->post)();

        ($this->answerWith)('insights/recorded_post_engagement');
        runFetchMetrics($this->channel);

        $this->travel(61)->minutes();
        $this->answers['insights'] = 'insights/recorded_post_insights_without_read_insights';
        runFetchMetrics($this->channel);

        $rows = snapshotsOf($variant);
        $latest = $rows[count($rows) - 1];

        expect($latest->reading()->toArray())->toBe(['reactions' => 2, 'comments' => 0, 'shares' => 0, 'clicks' => 40, 'reach' => 900])
            ->and($latest->carriedSince(Metric::Clicks)?->toDateTimeString())->toBe('2026-11-27 11:01:00');
    });

    it('store a row with shares alone for a Page without either permission', function () {
        fakeGraphMetrics(['*' => ['post' => 'insights/recorded_post_shares_only']]);
        $variant = ($this->post)();

        runFetchMetrics($this->channel);

        expect(snapshotsOf($variant))->toHaveCount(1)
            ->and(snapshotsOf($variant)[0]->reading()->toArray())->toBe(['reactions' => null, 'comments' => null, 'shares' => 0, 'clicks' => null, 'reach' => null])
            ->and(ChannelPolling::isPaused($this->channel->id))->toBeFalse();
    });
});

describe('workspace isolation', function () {
    it('never asks about a post of another workspace, with or without the permission', function () {
        $other = Workspace::factory()->create();
        $foreign = publishedAs(publishedVariant($other, null, now()->subHours(2)), '100000000000009_900000000000099');
        fakeGraphMetrics(['*' => ['post' => 'insights/recorded_post_shares_only']]);

        $mine = ($this->post)();

        expect(array_keys(($this->fetch)([$mine, $foreign])))->toBe([$mine->id])
            ->and(array_column(facebookBatchReads(facebookBatchRequests()[0]), 'post'))->toBe([PERMISSIONS_POST]);

        runFetchMetrics($this->channel);

        expect(inWorkspace($other, fn () => snapshotsOf($foreign)))->toBe([])
            ->and(goneCount($foreign))->toBe(0);
    });
});
