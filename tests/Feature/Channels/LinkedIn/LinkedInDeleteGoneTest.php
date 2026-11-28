<?php

use App\Domain\Channels\ChannelStatus;
use App\Domain\Channels\Contracts\DeleteOutcome;
use App\Domain\Channels\Exceptions\ChannelException;
use App\Domain\Channels\Models\Channel;
use App\Domain\Content\Models\PostVariant;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

require_once __DIR__.'/../../../Support/linkedin.php';

/*
 * Deleting a post that LinkedIn no longer has. The documentation says the
 * answer is 204, as for a post that was there. The 404 here is written by
 * hand from the error table of the Posts API; no real answer is recorded.
 */

beforeEach(function () {
    configureLinkedIn();
    Http::preventStrayRequests();
    Log::spy();

    $this->workspace = Workspace::factory()->create(['timezone' => 'Africa/Johannesburg']);
    $this->channel = inWorkspace($this->workspace, fn () => Channel::factory()->platform('linkedin')->create([
        'external_id' => LINKEDIN_TEST_MEMBER,
        'access_token' => LINKEDIN_TEST_TOKEN,
        'scopes' => ['openid', 'profile', 'w_member_social'],
    ]));

    $this->delete = function (): DeleteOutcome {
        $variant = inWorkspace($this->workspace, fn () => PostVariant::factory()->for($this->channel)->published(LINKEDIN_TEST_POST)->create());

        return inWorkspace($this->workspace, fn () => linkedInAdapter()->delete($variant));
    };

    $this->refusal = function (): ChannelException {
        try {
            ($this->delete)();
        } catch (ChannelException $exception) {
            return $exception;
        }

        $this->fail('Expected a ChannelException.');
    };
});

it('says the post was deleted on a 204, which is also what the documentation gives for a post that is gone', function () {
    fakeLinkedIn();

    expect(($this->delete)())->toBe(DeleteOutcome::Deleted);

    Log::shouldNotHaveReceived('info');
});

it('succeeds quietly and records it when LinkedIn answers that there is no such post', function () {
    fakeLinkedIn(['delete' => linkedInResponse('handwritten_error_post_not_found', 404)]);

    expect(($this->delete)())->toBe(DeleteOutcome::AlreadyGone)
        ->and(inWorkspace($this->workspace, fn () => $this->channel->fresh())->status)->toBe(ChannelStatus::Active);

    Http::assertSentCount(1);

    Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'already gone')
        && $context['external_id'] === LINKEDIN_TEST_POST
        && $context['channel_id'] === $this->channel->id
        && $context['workspace_id'] === $this->workspace->id
        && ! str_contains(json_encode($context), LINKEDIN_TEST_TOKEN));
});

it('does not take a refusal of the token as a post that is gone', function (string $fixture, int $status) {
    fakeLinkedIn(['delete' => linkedInResponse($fixture, $status)]);

    expect(($this->refusal)()->requiresReconnect)->toBeTrue();

    Log::shouldNotHaveReceived('info');
})->with([
    'a missing permission' => ['error_permission', 403],
    'an expired token' => ['error_token_expired', 401],
]);

it('does not take a 404 that is not in the format of LinkedIn as a post that is gone', function () {
    fakeLinkedIn(['delete' => Http::response('<html>Not Found</html>', 404)]);

    $exception = ($this->refusal)();

    expect($exception->requiresReconnect)->toBeFalse()
        ->and($exception->retryable)->toBeFalse();

    Log::shouldNotHaveReceived('info');
});
