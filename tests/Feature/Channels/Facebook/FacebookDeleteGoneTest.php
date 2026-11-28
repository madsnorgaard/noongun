<?php

use App\Domain\Channels\ChannelStatus;
use App\Domain\Channels\Contracts\DeleteOutcome;
use App\Domain\Channels\Exceptions\ChannelException;
use App\Domain\Channels\Models\Channel;
use App\Domain\Content\Models\PostVariant;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

require_once __DIR__.'/../../../Support/facebook.php';

/*
 * Deleting a post that Facebook no longer has. The answers named recorded_
 * are what the real API gave to a read of a deleted post and to a read
 * without a permission; what it gives to a DELETE of a deleted post has not
 * been recorded, see docs/platform-notes/meta.md.
 */

const GONE_POST = '100000000000001_900000000000001';
const GONE_PAGE_TOKEN = 'test-page-token-already-gone';

beforeEach(function () {
    configureFacebook();
    Http::preventStrayRequests();
    Log::spy();

    $this->workspace = Workspace::factory()->create(['timezone' => 'Africa/Johannesburg']);

    $this->channel = fn (array $scopes): Channel => inWorkspace($this->workspace, fn () => Channel::factory()->create([
        'external_id' => '100000000000001',
        'access_token' => GONE_PAGE_TOKEN,
        'scopes' => $scopes,
    ]));

    $this->delete = function (Channel $channel): DeleteOutcome {
        $variant = inWorkspace($this->workspace, fn () => PostVariant::factory()->for($channel)->published(GONE_POST)->create());

        return inWorkspace($this->workspace, fn () => facebookAdapter()->delete($variant));
    };

    $this->refusal = function (Channel $channel): ChannelException {
        try {
            ($this->delete)($channel);
        } catch (ChannelException $exception) {
            return $exception;
        }

        $this->fail('Expected a ChannelException.');
    };

    $this->status = fn (Channel $channel): ChannelStatus => inWorkspace($this->workspace, fn () => $channel->fresh())->status;
});

const HEALTHY_SCOPES = ['pages_show_list', 'pages_read_engagement', 'pages_manage_posts'];

it('says the post was deleted when Facebook confirms it', function () {
    fakeGraph();

    expect(($this->delete)(($this->channel)(HEALTHY_SCOPES)))->toBe(DeleteOutcome::Deleted);

    Log::shouldNotHaveReceived('info');
});

it('succeeds quietly and records it when Facebook says the post does not exist', function (string $fixture, int $status) {
    fakeGraph(['delete' => facebookResponse($fixture, $status)]);
    $channel = ($this->channel)(HEALTHY_SCOPES);

    expect(($this->delete)($channel))->toBe(DeleteOutcome::AlreadyGone)
        ->and(($this->status)($channel))->toBe(ChannelStatus::Active);

    Http::assertSentCount(1);

    Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'already gone')
        && $context['external_id'] === GONE_POST
        && $context['channel_id'] === $channel->id
        && $context['workspace_id'] === $this->workspace->id
        && ! str_contains(json_encode($context), GONE_PAGE_TOKEN));
})->with([
    'error 10, "Object does not exist", as recorded for a read' => ['insights/recorded_error_post_not_loadable', 400],
    'error 100 with subcode 33, written by hand' => ['insights/error_post_gone', 400],
    'error 100 with subcode 33 and HTTP 404, written by hand' => ['insights/error_post_gone', 404],
]);

it('still asks for a reconnect when the Page does not hold the permission the answer names', function () {
    fakeGraph(['delete' => facebookResponse('insights/recorded_error_post_not_loadable', 400)]);

    $exception = ($this->refusal)(($this->channel)(['pages_show_list', 'pages_manage_posts']));

    expect($exception->requiresReconnect)->toBeTrue()
        ->and($exception->context()['named_permission'] ?? null)->toBe('pages_read_engagement');

    Log::shouldNotHaveReceived('info');
});

it('keeps the refusal a failure when the Page lacks a permission it cannot be kept without', function (string $fixture, bool $reconnect) {
    fakeGraph(['delete' => facebookResponse($fixture, 400)]);

    expect(($this->refusal)(($this->channel)(['pages_show_list', 'pages_read_engagement']))->requiresReconnect)->toBe($reconnect);

    Log::shouldNotHaveReceived('info');
})->with([
    'error 10, "Object does not exist", which asks for a reconnect' => ['insights/recorded_error_post_not_loadable', true],
    'error 100 with subcode 33, which is refused as before' => ['insights/error_post_gone', false],
]);

it('does not take a refusal for a missing permission as a post that is gone', function (string $fixture) {
    fakeGraph(['delete' => facebookResponse($fixture, 400)]);

    expect(($this->refusal)(($this->channel)(HEALTHY_SCOPES))->requiresReconnect)->toBeTrue();

    Log::shouldNotHaveReceived('info');
})->with([
    'error 10 that names a permission, as recorded' => ['insights/recorded_error_user_content_permission'],
    'error 200' => ['error_permission'],
    'an expired token' => ['error_token_expired'],
]);

it('does not take an answer that is not an error from Facebook as a post that is gone', function () {
    fakeGraph(['delete' => Http::response('<html>Not Found</html>', 404)]);

    $exception = ($this->refusal)(($this->channel)(HEALTHY_SCOPES));

    expect($exception->requiresReconnect)->toBeFalse()
        ->and($exception->retryable)->toBeFalse();

    Log::shouldNotHaveReceived('info');
});

it('does not take another refusal as a post that is gone', function () {
    fakeGraph(['delete' => facebookResponse('error_validation', 400)]);

    expect(($this->refusal)(($this->channel)(HEALTHY_SCOPES))->requiresReconnect)->toBeFalse();

    Log::shouldNotHaveReceived('info');
});
