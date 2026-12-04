<?php

use App\Domain\Content\PostState;
use App\Domain\Drafting\GenerateDraftJob;
use App\Domain\Drafting\Models\Rewrite;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/publishing.php';
require_once __DIR__.'/../../Support/posts.php';
require_once __DIR__.'/../../Support/proposals.php';

const PAGE_TEXT = 'The new lot from Limpopo arrived this morning, and we will roast the first batch on Thursday.';

beforeEach(function () {
    $this->travelTo('2026-12-04 10:00:00');
    Queue::fake();

    fakeChannelAdapter();
    $this->generator = fakeDraftGenerator();
    config(['noongun.drafting.prompt_version' => 'v4']);

    $this->workspace = Workspace::factory()->create(['timezone' => 'Africa/Johannesburg']);
    $this->owner = userWithRole($this->workspace, Role::Owner);
    briefIn($this->workspace);
    $this->channel = channelIn($this->workspace);

    $this->post = postInState($this->workspace, PostState::Draft, [$this->channel]);
    [$this->text] = variantsOf($this->post);
    DB::table('post_variants')->where('id', $this->text->id)->update(['body' => PAGE_TEXT]);
});

function rewriteAddress(): string
{
    return route('posts.rewrites.store', ['post' => test()->post->id, 'variant' => test()->text->id]);
}

/**
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function rewriteOrder(array $with = []): array
{
    return ['direction' => 'shorter', 'line' => null, 'seen' => Rewrite::fingerprint(PAGE_TEXT), ...$with];
}

function rewritesOnThePage(): array
{
    $page = test()->actingAs(test()->owner)->get(route('posts.show', test()->post->id))->assertOk();

    return $page->viewData('page')['props']['rewrites'];
}

describe('the editor', function () {
    it('is told what can be asked for, and that nothing is being written', function () {
        $rewrites = rewritesOnThePage();

        expect($rewrites['can'])->toBeTrue()
            ->and(array_column($rewrites['directions'], 'value'))->toBe(['shorter', 'more_personal', 'stronger_opening', 'another_angle', 'cheekier', 'straighter'])
            ->and(array_column($rewrites['directions'], 'offered'))->not->toContain(false)
            ->and($rewrites['serious_pillar'])->toBeNull()
            ->and($rewrites['max_line'])->toBe(300)
            ->and($rewrites['texts'][$this->text->id])->toMatchArray([
                'state' => 'idle',
                'seen' => Rewrite::fingerprint(PAGE_TEXT),
                'proposal' => null,
                'failure' => null,
            ]);
    });

    it('does not offer cheek for a post of a serious pillar', function () {
        $pillar = pillarIn($this->workspace, ['name' => 'The settlement', 'serious' => true]);
        DB::table('posts')->where('id', $this->post->id)->update(['pillar_id' => $pillar->id]);

        $rewrites = rewritesOnThePage();
        $offered = array_column($rewrites['directions'], 'offered', 'value');

        expect($rewrites['serious_pillar'])->toBe('The settlement')
            ->and($offered['cheekier'])->toBeFalse()
            ->and($offered['straighter'])->toBeTrue();
    });

    it('offers no rewrite of a post that is not a draft, or to someone who only reads', function () {
        $viewer = userWithRole($this->workspace, Role::Viewer);

        $asViewer = $this->actingAs($viewer)->get(route('posts.show', $this->post->id))->viewData('page')['props']['rewrites'];

        DB::table('posts')->where('id', $this->post->id)->update(['state' => 'approved', 'approved_by' => $this->owner->id, 'approved_at' => now()]);

        expect($asViewer['can'])->toBeFalse()
            ->and(rewritesOnThePage()['can'])->toBeFalse();
    });

    it('has no rewrites on the page for a new post', function () {
        $this->actingAs($this->owner)->get(route('posts.create'))
            ->assertInertia(fn (Assert $page) => $page->where('rewrites', null));
    });
});

describe('asking', function () {
    it('starts a rewrite, and the page then says that it is being written and what was asked', function () {
        $this->actingAs($this->owner)
            ->post(rewriteAddress(), rewriteOrder(['direction' => 'cheekier', 'line' => 'lead with the lot']))
            ->assertRedirect(route('posts.show', $this->post->id))
            ->assertSessionHasNoErrors();

        Queue::assertPushed(GenerateDraftJob::class, 1);

        expect(rewritesOnThePage()['texts'][$this->text->id])->toMatchArray([
            'state' => 'writing',
            'asked' => 'Cheekier - lead with the lot',
            'proposal' => null,
        ]);
    });

    it('shows the proposal when it is back, with what changed, and the text as it was', function () {
        $this->actingAs($this->owner)->post(rewriteAddress(), rewriteOrder());
        runQueuedDraftJobs();

        $text = rewritesOnThePage()['texts'][$this->text->id];

        expect($text['state'])->toBe('ready')
            ->and($text['proposal']['body'])->not->toBe('')
            ->and($text['proposal']['asked'])->toBe('Shorter')
            ->and($text['proposal']['what_changed'])->not->toBeNull()
            ->and($text['proposal']['stale'])->toBeFalse()
            ->and(DB::table('post_variants')->where('id', $this->text->id)->value('body'))->toBe(PAGE_TEXT);
    });

    it('says so when the text was edited after the rewrite was asked for', function () {
        $this->actingAs($this->owner)->post(rewriteAddress(), rewriteOrder());
        runQueuedDraftJobs();

        DB::table('post_variants')->where('id', $this->text->id)->update(['body' => 'Edited since.']);

        expect(rewritesOnThePage()['texts'][$this->text->id]['proposal']['stale'])->toBeTrue();
    });

    it('tells a failure on the page until the text is saved again', function () {
        $this->generator->failPermanently();

        $this->actingAs($this->owner)->post(rewriteAddress(), rewriteOrder());
        runQueuedDraftJobs();

        $text = rewritesOnThePage()['texts'][$this->text->id];

        expect($text['state'])->toBe('failed')
            ->and($text['failure'])->not->toBe('')
            ->and($text['asked'])->toBe('Shorter');

        $this->travel(1)->minutes();
        DB::table('post_variants')->where('id', $this->text->id)->update(['updated_at' => now()]);

        expect(rewritesOnThePage()['texts'][$this->text->id]['state'])->toBe('idle');
    });

    it('refuses with a sentence on the rewrite and starts nothing', function (array $order, string $field) {
        $this->actingAs($this->owner)
            ->from(route('posts.show', $this->post->id))
            ->post(rewriteAddress(), rewriteOrder($order))
            ->assertSessionHasErrors($field);

        Queue::assertNothingPushed();
        expect(DB::table('draft_runs')->count())->toBe(0);
    })->with([
        'a text that is not the one on the page' => [['seen' => str_repeat('0', 64)], 'rewrite'],
        'no direction and no line' => [['direction' => null], 'direction'],
        'a direction that does not exist' => [['direction' => 'louder'], 'direction'],
        'a line that is too long' => [['line' => str_repeat('a', 301)], 'line'],
        'no mark of the text that was seen' => [['seen' => null], 'seen'],
    ]);

    it('is not for a viewer, a stranger or a guest', function () {
        $viewer = userWithRole($this->workspace, Role::Viewer);
        $stranger = userWithRole(Workspace::factory()->create(), Role::Owner);

        $this->actingAs($viewer)->post(rewriteAddress(), rewriteOrder())->assertForbidden();
        $this->actingAs($stranger)->post(rewriteAddress(), rewriteOrder())->assertNotFound();

        auth()->logout();
        $this->post(rewriteAddress(), rewriteOrder())->assertRedirect(route('login'));

        Queue::assertNothingPushed();
    });

    it('does not take a text of another post', function () {
        $other = postInState($this->workspace, PostState::Draft, [$this->channel]);

        $this->actingAs($this->owner)
            ->post(route('posts.rewrites.store', ['post' => $other->id, 'variant' => $this->text->id]), rewriteOrder())
            ->assertNotFound();
    });
});

describe('taking or dismissing a proposal', function () {
    beforeEach(function () {
        $this->actingAs($this->owner)->post(rewriteAddress(), rewriteOrder());
        runQueuedDraftJobs();
        $this->proposal = DB::table('rewrites')->sole();
    });

    it('settles it and changes neither the text nor the post', function (string $action, string $outcome) {
        $before = DB::table('posts')->where('id', $this->post->id)->first();

        $this->actingAs($this->owner)
            ->post(route("posts.rewrites.{$action}", ['post' => $this->post->id, 'rewrite' => $this->proposal->id]))
            ->assertRedirect(route('posts.show', $this->post->id));

        expect(DB::table('rewrites')->where('id', $this->proposal->id)->value('outcome'))->toBe($outcome)
            ->and(DB::table('post_variants')->where('id', $this->text->id)->value('body'))->toBe(PAGE_TEXT)
            ->and((array) DB::table('posts')->where('id', $this->post->id)->first())->toBe((array) $before)
            ->and(rewritesOnThePage()['texts'][$this->text->id]['state'])->toBe('idle');
    })->with([['take', 'taken'], ['dismiss', 'dismissed']]);

    it('keeps the first answer when it is pressed twice', function () {
        $address = fn (string $action) => route("posts.rewrites.{$action}", ['post' => $this->post->id, 'rewrite' => $this->proposal->id]);

        $this->actingAs($this->owner)->post($address('take'));
        $this->actingAs($this->owner)->post($address('dismiss'))->assertRedirect();

        expect(DB::table('rewrites')->where('id', $this->proposal->id)->value('outcome'))->toBe('taken');
    });

    it('is not for a viewer, and not through another post', function () {
        $viewer = userWithRole($this->workspace, Role::Viewer);
        $other = postInState($this->workspace, PostState::Draft, [$this->channel]);

        $this->actingAs($viewer)
            ->post(route('posts.rewrites.take', ['post' => $this->post->id, 'rewrite' => $this->proposal->id]))
            ->assertForbidden();

        $this->actingAs($this->owner)
            ->post(route('posts.rewrites.take', ['post' => $other->id, 'rewrite' => $this->proposal->id]))
            ->assertNotFound();

        expect(DB::table('rewrites')->where('id', $this->proposal->id)->value('outcome'))->toBeNull();
    });
});
