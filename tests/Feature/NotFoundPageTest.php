<?php

use App\Domain\Content\PostState;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Role;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../Support/publishing.php';
require_once __DIR__.'/../Support/posts.php';

beforeEach(function () {
    Http::preventStrayRequests();
    fakeChannelAdapter();

    $this->workspace = Workspace::factory()->create();
    $this->owner = userWithRole($this->workspace, Role::Owner);
});

it('shows the page for an address that leads nowhere, with the status of a missing page', function () {
    $this->actingAs($this->owner)->get('/no/such/page')
        ->assertNotFound()
        ->assertInertia(fn (Assert $page) => $page->component('errors/NotFound'));
});

it('shows the same page to someone who is not signed in', function () {
    $this->get('/no/such/page')
        ->assertNotFound()
        ->assertInertia(fn (Assert $page) => $page->component('errors/NotFound'));
});

it('names nobody and no workspace on an address that matches nothing', function () {
    $this->actingAs($this->owner)->get('/no/such/page')
        ->assertInertia(fn (Assert $page) => $page
            ->where('name', config('app.name'))
            ->missing('auth')
            ->missing('workspace'));
});

it('keeps the theme someone chose', function (string $appearance, bool $dark) {
    $html = (string) $this->withUnencryptedCookie('appearance', $appearance)->get('/no/such/page')->getContent();

    expect(str_contains($html, 'class="dark"'))->toBe($dark);
})->with([
    'dark' => ['dark', true],
    'light' => ['light', false],
]);

it('leaves an address that only takes another method as it was', function () {
    $this->actingAs($this->owner)->get('/queue/approve')->assertStatus(405);
    $this->post('/no/such/page')->assertNotFound();
});

it('sends someone who is not signed in to sign in before a real page, not to the missing page', function () {
    $this->get(route('queue.index'))->assertRedirect(route('login'));
});

it('carries the security headers of every other page', function () {
    $missing = $this->actingAs($this->owner)->get('/no/such/page');
    $queue = $this->get(route('queue.index'));

    expect($missing->headers->has('Content-Security-Policy'))->toBe($queue->headers->has('Content-Security-Policy'))
        ->and($missing->headers->get('X-Content-Type-Options'))->toBe($queue->headers->get('X-Content-Type-Options'));
});

it('shows it for a post that does not exist and for a post of another workspace', function () {
    $elsewhere = Workspace::factory()->create();
    $theirs = postInState($elsewhere, PostState::Draft);

    $this->actingAs($this->owner)->get(route('posts.show', 999999))
        ->assertNotFound()
        ->assertInertia(fn (Assert $page) => $page->component('errors/NotFound'));

    $this->get(route('posts.show', $theirs->id))
        ->assertNotFound()
        ->assertInertia(fn (Assert $page) => $page->component('errors/NotFound'));
});

it('answers a visit inside the application with the page too', function () {
    $response = $this->actingAs($this->owner)
        ->withHeaders([
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        ])
        ->get(route('posts.show', 999999));

    $response->assertNotFound()->assertHeader('X-Inertia', 'true');

    expect($response->json('component'))->toBe('errors/NotFound');
});

it('keeps the plain answer for a request that asks for JSON', function () {
    $this->actingAs($this->owner)->getJson('/no/such/page')
        ->assertNotFound()
        ->assertHeaderMissing('X-Inertia')
        ->assertJsonStructure(['message']);
});

it('leaves every other refusal as it was', function () {
    $viewer = userWithRole($this->workspace, Role::Viewer);

    $response = $this->actingAs($viewer)->get(route('posts.create'));

    $response->assertForbidden();

    expect($response->headers->has('X-Inertia'))->toBeFalse();
});
