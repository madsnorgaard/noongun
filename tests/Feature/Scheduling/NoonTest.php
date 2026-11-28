<?php

use App\Domain\Content\PostState;
use App\Domain\Scheduling\Noon;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/publishing.php';
require_once __DIR__.'/../../Support/posts.php';

beforeEach(function () {
    Http::preventStrayRequests();
    fakeChannelAdapter();
});

dataset('noons', [
    'Copenhagen winter, before noon' => ['Europe/Copenhagen', '2026-11-24 10:59:59', '2026-11-24T12:00', '2026-11-24 11:00:00'],
    'Copenhagen winter, at noon' => ['Europe/Copenhagen', '2026-11-24 11:00:00', '2026-11-25T12:00', '2026-11-25 11:00:00'],
    'Copenhagen winter, after noon' => ['Europe/Copenhagen', '2026-11-24 15:30:00', '2026-11-25T12:00', '2026-11-25 11:00:00'],
    'Copenhagen, the morning the clocks go forward' => ['Europe/Copenhagen', '2027-03-28 00:30:00', '2027-03-28T12:00', '2027-03-28 10:00:00'],
    'Copenhagen, the afternoon before the clocks go forward' => ['Europe/Copenhagen', '2027-03-27 14:00:00', '2027-03-28T12:00', '2027-03-28 10:00:00'],
    'Copenhagen, the afternoon before the clocks go back' => ['Europe/Copenhagen', '2027-10-30 14:00:00', '2027-10-31T12:00', '2027-10-31 11:00:00'],
    'Copenhagen, the morning the clocks go back' => ['Europe/Copenhagen', '2027-10-31 00:30:00', '2027-10-31T12:00', '2027-10-31 11:00:00'],
    'Johannesburg, before noon' => ['Africa/Johannesburg', '2026-11-24 09:59:59', '2026-11-24T12:00', '2026-11-24 10:00:00'],
    'Johannesburg, after noon' => ['Africa/Johannesburg', '2026-11-24 10:00:01', '2026-11-25T12:00', '2026-11-25 10:00:00'],
    'Johannesburg, late in the UTC day' => ['Africa/Johannesburg', '2026-11-24 22:30:00', '2026-11-25T12:00', '2026-11-25 10:00:00'],
    'Johannesburg, when Copenhagen changes its clocks' => ['Africa/Johannesburg', '2027-03-28 00:30:00', '2027-03-28T12:00', '2027-03-28 10:00:00'],
]);

it('finds the next noon on the clock of the workspace as an instant in UTC', function (string $timezone, string $now, string $local, string $utc) {
    $this->travelTo($now);
    $workspace = Workspace::factory()->create(['timezone' => $timezone]);

    $noon = Noon::next($workspace);

    expect($noon->getTimezone()->getName())->toBe('UTC')
        ->and($noon->toDateTimeString())->toBe($utc)
        ->and($workspace->toLocal($noon)->format('Y-m-d\TH:i'))->toBe($local);
})->with('noons');

it('offers that noon in the editor, and the offer is stored in UTC when it is scheduled', function (string $timezone, string $now, string $local, string $utc) {
    $this->travelTo($now);
    $workspace = Workspace::factory()->create(['timezone' => $timezone]);
    $owner = userWithRole($workspace, Role::Owner);
    $post = postInState($workspace, PostState::Approved, [channelIn($workspace)]);

    $this->actingAs($owner)->get(route('posts.show', $post->id))
        ->assertInertia(fn (Assert $page) => $page->where('noon', $local));

    $this->post(route('posts.schedule', $post->id), ['scheduled_at' => $local])
        ->assertSessionHasNoErrors();

    expect(stateOf($post))->toBe('scheduled')
        ->and(DB::table('posts')->where('id', $post->id)->value('scheduled_at'))->toBe($utc);
})->with('noons');

it('offers the same noon for a post that is not written yet', function () {
    $this->travelTo('2026-11-24 10:00:00');
    $workspace = Workspace::factory()->create(['timezone' => 'Africa/Johannesburg']);

    $this->actingAs(userWithRole($workspace, Role::Owner))->get(route('posts.create'))
        ->assertInertia(fn (Assert $page) => $page->where('noon', '2026-11-25T12:00'));
});

it('plans a draft for that noon and schedules it there when it is approved', function () {
    $this->travelTo('2026-11-24 15:00:00');
    $workspace = Workspace::factory()->create(['timezone' => 'Europe/Copenhagen']);
    $owner = userWithRole($workspace, Role::Owner);
    $channel = channelIn($workspace);

    $this->actingAs($owner)->post(route('posts.store'), [
        'scheduled_at' => '2026-11-25T12:00',
        'variants' => [['channel_id' => $channel->id, 'body' => 'Fresh bread from eight.', 'link' => null]],
    ])->assertSessionHasNoErrors();

    $id = DB::table('posts')->where('workspace_id', $workspace->id)->value('id');

    expect(DB::table('posts')->where('id', $id)->value('scheduled_at'))->toBe('2026-11-25 11:00:00')
        ->and(DB::table('posts')->where('id', $id)->value('state'))->toBe('draft');
});

it('refuses a noon that has passed since the page was opened, in plain words', function () {
    $this->travelTo('2026-11-24 09:00:00');
    $workspace = Workspace::factory()->create(['timezone' => 'Africa/Johannesburg']);
    $owner = userWithRole($workspace, Role::Owner);
    $post = postInState($workspace, PostState::Approved, [channelIn($workspace)]);

    $this->travelTo('2026-11-24 11:00:00');

    $this->actingAs($owner)->post(route('posts.schedule', $post->id), ['scheduled_at' => '2026-11-24T12:00'])
        ->assertSessionHasErrors(['scheduled_at' => 'The scheduled time has passed. Choose a time in the future.']);

    expect(stateOf($post))->toBe('approved');
});
