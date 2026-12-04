<?php

use App\Domain\Content\Models\PostVariant;
use App\Domain\Content\PostState;
use App\Domain\Drafting\Actions\RewriteText;
use App\Domain\Drafting\DraftBudget;
use App\Domain\Drafting\DraftRequest;
use App\Domain\Drafting\Exceptions\DraftingNotAllowed;
use App\Domain\Drafting\Exceptions\ProposalRefused;
use App\Domain\Drafting\GenerateDraftJob;
use App\Domain\Drafting\Models\DraftRun;
use App\Domain\Drafting\Models\Rewrite;
use App\Domain\Drafting\RewriteDirection;
use App\Domain\Drafting\RewriteOutcome;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Role;
use App\Http\Presenters\ProposalPresenter;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeDraftGenerator;

require_once __DIR__.'/../../Support/publishing.php';
require_once __DIR__.'/../../Support/posts.php';
require_once __DIR__.'/../../Support/proposals.php';

const LONG_TEXT = 'The new lot from Limpopo arrived this morning, and we will roast the first batch on Thursday.';

beforeEach(function () {
    $this->travelTo('2026-12-04 10:00:00');
    Queue::fake();

    fakeChannelAdapter();
    fakeChannelAdapter('linkedin');
    $this->generator = fakeDraftGenerator();
    config(['noongun.drafting.prompt_version' => 'v4']);

    $this->workspace = Workspace::factory()->create(['timezone' => 'Africa/Johannesburg']);
    $this->owner = userWithRole($this->workspace, Role::Owner);
    $this->brief = briefIn($this->workspace);
    $this->page = channelIn($this->workspace);
    $this->profile = channelIn($this->workspace, ['platform' => 'linkedin']);

    $this->post = postInState($this->workspace, PostState::Draft, [$this->page, $this->profile]);
    [$this->text, $this->sibling] = variantsOf($this->post);

    DB::table('post_variants')->where('id', $this->text->id)->update(['body' => LONG_TEXT]);
    DB::table('post_variants')->where('id', $this->sibling->id)->update(['body' => 'A new lot has arrived at the roastery.']);
});

/**
 * Asks for a rewrite of the test's text the way the controller does.
 */
function askForRewrite(?RewriteDirection $direction = RewriteDirection::Shorter, ?string $line = null, ?string $seenBody = LONG_TEXT, ?User $actor = null): DraftRun
{
    $test = test();

    return inWorkspace($test->workspace, fn () => app(RewriteText::class)->handle(
        $actor ?? $test->owner,
        $test->text->id,
        $direction,
        $line,
        Rewrite::fingerprint((string) $seenBody),
    ));
}

function rewriteRefusal(Closure $ask): ?ProposalRefused
{
    try {
        $ask();
    } catch (ProposalRefused $refused) {
        return $refused;
    }

    return null;
}

function openRewrite(): ?object
{
    return DB::table('rewrites')->whereNull('settled_at')->first();
}

describe('asking for a rewrite', function () {
    it('opens one pending run that notes what was asked, and queues one job', function () {
        $run = askForRewrite(RewriteDirection::Cheekier, ' lead with   the lot ');

        expect($run->isRewrite())->toBeTrue()
            ->and($run->rewrittenVariantId())->toBe($this->text->id)
            ->and($run->request)->toMatchArray([
                'source' => 'rewrite',
                'post_id' => $this->post->id,
                'post_variant_id' => $this->text->id,
                'channel_ids' => [$this->page->id],
                'direction' => 'cheekier',
                'line' => 'lead with the lot',
                'attempt' => 1,
            ])
            ->and(json_encode($run->request))->not->toContain('Limpopo')
            ->and($run->pillar_id)->toBeNull()
            ->and($run->idea_id)->toBeNull()
            ->and(freshRun($run)->status)->toBe('pending');

        Queue::assertPushed(GenerateDraftJob::class, 1);
        $this->generator->assertNothingGenerated();
    });

    it('takes one line from the person without a direction', function () {
        expect(askForRewrite(null, 'less like the Facebook one')->request['direction'])->toBeNull();
    });

    it('counts towards the runs of the day', function () {
        askForRewrite();

        expect(inWorkspace($this->workspace, fn () => app(DraftBudget::class)->usedByWorkspace()))->toBe(1);
    });

    it('is not shown as a proposed week', function () {
        askForRewrite();

        expect(inWorkspace($this->workspace, fn () => app(ProposalPresenter::class)->progress()))->toBeNull();
    });

    it('refuses with nothing started', function (Closure $arrange, string $reason, ?Closure $ask = null) {
        $arrange->call($this);

        $refused = rewriteRefusal($ask ?? fn () => askForRewrite());

        expect($refused?->reason)->toBe($reason)
            ->and(DB::table('draft_runs')->where('request->source', 'rewrite')->count())->toBe(0);

        Queue::assertNothingPushed();
        $this->generator->assertNothingGenerated();
    })->with([
        'a post that is approved' => [fn () => DB::table('posts')->where('id', $this->post->id)->update(['state' => 'approved', 'approved_by' => $this->owner->id, 'approved_at' => now()]), ProposalRefused::NOT_REWRITABLE],
        'a text that is empty' => [fn () => DB::table('post_variants')->where('id', $this->text->id)->update(['body' => '  ']), ProposalRefused::NOT_REWRITABLE, fn () => askForRewrite(seenBody: '  ')],
        'a text that was changed since it was seen' => [fn () => DB::table('post_variants')->where('id', $this->text->id)->update(['body' => 'Another text.']), ProposalRefused::TEXT_CHANGED],
        'neither a direction nor a line' => [fn () => null, ProposalRefused::NOT_REWRITABLE, fn () => askForRewrite(null, '   ')],
        'a line that is too long' => [fn () => null, ProposalRefused::NOT_REWRITABLE, fn () => askForRewrite(null, str_repeat('a', 301))],
        'a prompt version from before rewrites' => [fn () => config(['noongun.drafting.prompt_version' => 'v3']), ProposalRefused::PROMPT_TOO_OLD],
        'no brief' => [fn () => DB::table('briefs')->delete(), ProposalRefused::BRIEF_MISSING],
    ]);

    it('refuses cheek for a post of a serious pillar, and nothing else', function () {
        $pillar = pillarIn($this->workspace, ['name' => 'The settlement', 'serious' => true]);
        DB::table('posts')->where('id', $this->post->id)->update(['pillar_id' => $pillar->id]);

        $refused = rewriteRefusal(fn () => askForRewrite(RewriteDirection::Cheekier));

        expect($refused?->reason)->toBe(ProposalRefused::SERIOUS_PILLAR)
            ->and($refused->getMessage())->toContain('The settlement')
            ->and(askForRewrite(RewriteDirection::Shorter)->isRewrite())->toBeTrue();
    });

    it('refuses a second rewrite while the first is being written, in words about a rewrite', function () {
        askForRewrite();

        $refused = rewriteRefusal(fn () => askForRewrite(RewriteDirection::Straighter));

        expect($refused?->reason)->toBe(ProposalRefused::IN_PROGRESS)
            ->and($refused->getMessage())->not->toContain('week');
    });

    it('refuses someone who may not write posts', function () {
        $viewer = userWithRole($this->workspace, Role::Viewer);

        expect(fn () => askForRewrite(actor: $viewer))->toThrow(DraftingNotAllowed::class);
    });

    it('cannot reach a text of another workspace', function () {
        $other = Workspace::factory()->create();
        $stranger = userWithRole($other, Role::Owner);
        briefIn($other);
        channelIn($other);

        expect(fn () => inWorkspace($other, fn () => app(RewriteText::class)->handle($stranger, $this->text->id, RewriteDirection::Shorter, null, Rewrite::fingerprint(LONG_TEXT))))
            ->toThrow(ModelNotFoundException::class);
    });
});

describe('the run of a rewrite', function () {
    it('stores what came back as an open proposal and leaves the text, the post and its state alone', function () {
        $this->generator->returnsOutput(fn (DraftRequest $request) => [
            ...FakeDraftGenerator::outputFor($request),
            'variants' => [['channel_id' => $this->page->id, 'body' => 'The Limpopo lot is in. First roast on Thursday.']],
        ]);

        $run = askForRewrite(RewriteDirection::Shorter, 'keep Thursday');
        runQueuedDraftJobs();

        $proposal = openRewrite();
        $post = DB::table('posts')->where('id', $this->post->id)->first();

        expect(freshRun($run)->status)->toBe('succeeded')
            ->and($proposal->body)->toBe('The Limpopo lot is in. First roast on Thursday.')
            ->and($proposal->post_variant_id)->toBe($this->text->id)
            ->and($proposal->draft_run_id)->toBe($run->id)
            ->and($proposal->direction)->toBe('shorter')
            ->and($proposal->line)->toBe('keep Thursday')
            ->and($proposal->based_on)->toBe(Rewrite::fingerprint(LONG_TEXT))
            ->and(DB::table('post_variants')->where('id', $this->text->id)->value('body'))->toBe(LONG_TEXT)
            ->and($post->state)->toBe('draft')
            ->and($post->approved_at)->toBeNull()
            ->and($post->draft_run_id)->toBeNull()
            ->and(DB::table('posts')->count())->toBe(1);

        $this->generator->assertGeneratedTimes(1);
    });

    it('asks for the one channel of the text, with the text, the direction and the sibling text', function () {
        $pillar = pillarIn($this->workspace, ['name' => 'Behind the roast']);
        DB::table('posts')->where('id', $this->post->id)->update(['pillar_id' => $pillar->id]);

        askForRewrite(RewriteDirection::AnotherAngle);
        runQueuedDraftJobs();

        $request = $this->generator->lastRequest();

        expect($request->channelIds())->toBe([$this->page->id])
            ->and($request->rewrite?->currentBody)->toBe(LONG_TEXT)
            ->and($request->rewrite->direction)->toBe(RewriteDirection::AnotherAngle)
            ->and($request->rewrite->otherTexts)->toBe([['platform' => 'linkedin', 'body' => 'A new lot has arrived at the roastery.']])
            ->and($request->pillarName)->toBe('Behind the roast')
            ->and($request->alsoPlanned)->toBe([]);
    });

    it('replaces the open proposal of an earlier rewrite of the same text', function () {
        askForRewrite();
        runQueuedDraftJobs();
        $first = openRewrite();

        askForRewrite(RewriteDirection::Straighter);
        runQueuedDraftJobs();

        expect(DB::table('rewrites')->where('id', $first->id)->value('outcome'))->toBe(RewriteOutcome::Replaced->value)
            ->and(DB::table('rewrites')->whereNull('settled_at')->count())->toBe(1)
            ->and(openRewrite()->direction)->toBe('straighter');
    });

    it('writes nothing and spends nothing', function (Closure $arrange, string $reason) {
        $run = askForRewrite();
        $arrange->call($this);

        runQueuedDraftJobs();

        expect(freshRun($run)->status)->toBe('failed')
            ->and(freshRun($run)->failure_reason)->toBe($reason)
            ->and(DB::table('rewrites')->count())->toBe(0);

        $this->generator->assertNothingGenerated();
    })->with([
        'when the text was changed in the meantime' => [fn () => DB::table('post_variants')->where('id', $this->text->id)->update(['body' => 'Edited.']), GenerateDraftJob::TEXT_CHANGED],
        'when the post was approved in the meantime' => [fn () => DB::table('posts')->where('id', $this->post->id)->update(['state' => 'approved', 'approved_by' => $this->owner->id, 'approved_at' => now()]), GenerateDraftJob::TEXT_NOT_A_DRAFT],
        'when the text was removed in the meantime' => [fn () => DB::table('post_variants')->where('id', $this->text->id)->delete(), GenerateDraftJob::TEXT_GONE],
    ]);

    it('adds no cheek when the pillar was marked serious after the person asked', function () {
        $pillar = pillarIn($this->workspace);
        DB::table('posts')->where('id', $this->post->id)->update(['pillar_id' => $pillar->id]);

        $run = askForRewrite(RewriteDirection::Cheekier);
        DB::table('pillars')->where('id', $pillar->id)->update(['serious' => true]);

        runQueuedDraftJobs();

        expect(freshRun($run)->failure_reason)->toBe(GenerateDraftJob::TEXT_NOT_CHEEKY);
        $this->generator->assertNothingGenerated();
    });

    it('tries again after a failure that may pass, and keeps the order', function () {
        $this->generator->failRetryable();

        $run = askForRewrite(RewriteDirection::MorePersonal);
        runQueuedDraftJobs();

        $retry = DB::table('draft_runs')->where('request->retry_of', $run->id)->sole();

        expect(freshRun($run)->status)->toBe('failed')
            ->and($retry->status)->toBe('succeeded')
            ->and(openRewrite()->draft_run_id)->toBe($retry->id)
            ->and(openRewrite()->direction)->toBe('more_personal');
    });

    it('says what to do next in the words of a rewrite when it fails for good', function () {
        $this->generator->failPermanently(1, 'The provider refused the request. Propose the week again to fill this time.');

        $run = askForRewrite();
        runQueuedDraftJobs();

        expect(freshRun($run)->failure_reason)->toContain('Ask for the rewrite again from the post.')
            ->not->toContain('week');
    });

    it('is run once, however often its job is delivered', function () {
        $run = askForRewrite();

        runDraftJob(new GenerateDraftJob($this->workspace->id, $run->id));
        runDraftJob(new GenerateDraftJob($this->workspace->id, $run->id));

        expect(DB::table('rewrites')->count())->toBe(1);
        $this->generator->assertGeneratedTimes(1);
    });

    it('keeps a proposal of a text that was edited while the provider answered, marked as written from another text', function () {
        $this->generator->returnsOutput(function (DraftRequest $request) {
            DB::table('post_variants')->where('id', $this->text->id)->update(['body' => 'Edited while waiting.']);

            return FakeDraftGenerator::outputFor($request);
        });

        askForRewrite();
        runQueuedDraftJobs();

        $proposal = inWorkspace($this->workspace, fn () => Rewrite::query()->open()->sole());

        expect($proposal->isBasedOn('Edited while waiting.'))->toBeFalse()
            ->and(inWorkspace($this->workspace, fn () => PostVariant::query()->find($this->text->id)->body))->toBe('Edited while waiting.');
    });
});
