<?php

namespace App\Domain\Drafting\Actions;

use App\Domain\Content\Models\Post;
use App\Domain\Content\Models\PostVariant;
use App\Domain\Drafting\CostEstimator;
use App\Domain\Drafting\DraftGenerators;
use App\Domain\Drafting\DraftRequest;
use App\Domain\Drafting\DraftResult;
use App\Domain\Drafting\Exceptions\DraftGeneratorNotAvailable;
use App\Domain\Drafting\Exceptions\DraftingContextChanged;
use App\Domain\Drafting\Exceptions\DraftingException;
use App\Domain\Drafting\Exceptions\DraftingNotAllowed;
use App\Domain\Drafting\Exceptions\DraftingStateConflict;
use App\Domain\Drafting\Models\DraftRun;
use App\Domain\Drafting\Models\Rewrite;
use App\Domain\Workspaces\CurrentWorkspace;
use App\Domain\Workspaces\Models\Workspace;
use App\Models\User;
use Closure;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Runs one opened draft run to its end: asks the workspace's generator for
 * the draft, and either creates the draft post and marks the run succeeded,
 * or marks the run failed with a reason and what it used. A run never stays
 * pending or running after this returns or throws.
 *
 * Open the run first with DraftRun::start(), in the request that the human
 * made, so the run is visible while it waits. This action can then be
 * called at once or from a queued job, with the current workspace set.
 *
 * Nothing is asked of a provider, and so nothing is spent, unless the actor
 * may write posts in the workspace and the provider, model, prompt version
 * and payer that resolve now are the ones the run was opened with.
 *
 * Returns null, and does nothing, when the run was already started: a job
 * that is delivered twice generates once.
 */
final class GenerateDraft
{
    public const NOT_ALLOWED = 'The person who asked for this draft may no longer write posts in this workspace, so it was not drafted. Nothing was spent.';

    public const REWRITE_NOT_SAVED = 'The provider answered, but the new version could not be kept, so there is none. The answer was paid for. Ask for the rewrite again from the post.';

    public const NOT_SAVED = 'The provider answered, but the post could not be saved from the answer, so no draft was created. The answer was paid for. Propose the week again to draft this post.';

    public function __construct(
        private readonly DraftGenerators $generators,
        private readonly CreateDraftFromResult $createDraft,
        private readonly StoreRewrite $storeRewrite,
        private readonly CostEstimator $costs,
        private readonly CurrentWorkspace $currentWorkspace,
    ) {}

    /**
     * @param  User  $actor  the human who asked; an owner or editor of the workspace
     * @param  (Closure(DraftRun, DraftingException): void)|null  $afterFailure  called once the run is marked failed for a DraftingException, in the same transaction and under the lock on the workspace row; a job opens the run for a retry here
     *
     * @throws DraftingException after the run was marked failed; its message is the stored reason
     * @throws DraftGeneratorNotAvailable after the run was marked failed
     * @throws DraftingNotAllowed after the run was marked failed, and before any provider was called
     */
    public function handle(User $actor, DraftRun $run, DraftRequest $request, ?DateTimeInterface $plannedAt = null, ?Closure $afterFailure = null): ?Post
    {
        return $this->run(
            $actor,
            $run,
            $request,
            fn (DraftResult $result): Post => $this->createDraft->handle($actor, $run, $result, $plannedAt),
            self::NOT_SAVED,
            $afterFailure,
        );
    }

    /**
     * The same for a run that rewrites the text of one variant: what comes
     * back is stored as a proposal next to the text (StoreRewrite), and no
     * post is created or changed.
     *
     * @param  User  $actor  the human who asked; an owner or editor of the workspace
     * @param  DraftRequest  $request  a request that carries the rewrite, for the channel of the variant only
     * @param  (Closure(DraftRun, DraftingException): void)|null  $afterFailure  as for handle()
     *
     * @throws DraftingException after the run was marked failed; its message is the stored reason
     * @throws DraftGeneratorNotAvailable after the run was marked failed
     * @throws DraftingNotAllowed after the run was marked failed, and before any provider was called
     * @throws DraftingStateConflict the run was closed while the provider was answering; nothing was kept
     */
    public function rewrite(User $actor, DraftRun $run, DraftRequest $request, PostVariant $variant, ?Closure $afterFailure = null): ?Rewrite
    {
        $order = $request->rewrite ?? throw new InvalidArgumentException('The request of a rewrite carries the rewrite.');

        return $this->run(
            $actor,
            $run,
            $request,
            fn (DraftResult $result): Rewrite => $this->storeRewrite->handle($run, $variant, $order, $result),
            self::REWRITE_NOT_SAVED,
            $afterFailure,
        );
    }

    /**
     * @template TStored
     *
     * @param  Closure(DraftResult): TStored  $store  records the result on the run and keeps what came of it, in one transaction
     * @param  string  $notStored  the reason for members when an answer arrived and could not be kept
     * @param  (Closure(DraftRun, DraftingException): void)|null  $afterFailure
     * @return TStored|null
     */
    private function run(User $actor, DraftRun $run, DraftRequest $request, Closure $store, string $notStored, ?Closure $afterFailure): mixed
    {
        if (! $run->markRunning()) {
            return null;
        }

        $result = null;

        try {
            $workspace = $this->currentWorkspace->getOrFail();

            if (! $actor->exists || ! ($workspace->roleOf($actor)?->canEditContent() ?? false)) {
                throw DraftingNotAllowed::for($actor, $workspace);
            }

            $context = $this->generators->contextFor($workspace);

            // The run says which model was asked for and whose key pays.
            // If that is no longer what resolves, nothing is spent.
            if (($changed = DraftingContextChanged::between($run, $context)) !== null) {
                throw $changed;
            }

            // From here the brief goes to this provider. The workspace
            // stays with it until an owner chooses another one.
            $this->generators->settleOn($workspace, $context->provider);

            $result = $this->generators->for($context)->generate($request, $context);

            return $store($result);
        } catch (DraftingException $failure) {
            $this->settle($run, $failure, $afterFailure);

            throw $failure;
        } catch (Throwable $failure) {
            // An answer that arrived was paid for, also when nothing could
            // be kept of it: the run keeps what it used.
            $used = $result?->usage;

            $run->markFailed(
                match (true) {
                    // The messages of these two name classes, settings and
                    // user ids. Members read the reason, so it is a fixed
                    // sentence; the caller logs the detail.
                    $failure instanceof DraftGeneratorNotAvailable => $failure->forMembers(),
                    $failure instanceof DraftingNotAllowed => self::NOT_ALLOWED,
                    $used !== null => $notStored,
                    default => 'The post could not be drafted because of an unexpected error.',
                },
                $used,
                $used !== null ? $this->costs->estimate($used, $run->model) : null,
            );

            throw $failure;
        }
    }

    /**
     * Marks the run failed and lets the caller react, as one step for
     * everyone else: under the lock on the workspace row that StartDraftRuns
     * takes, in one transaction. A run for a retry that $afterFailure opens
     * therefore exists the moment the failed run stops being open, and no
     * proposal can start in between.
     *
     * @param  (Closure(DraftRun, DraftingException): void)|null  $afterFailure
     */
    private function settle(DraftRun $run, DraftingException $failure, ?Closure $afterFailure): void
    {
        $cost = $failure->usage !== null ? $this->costs->estimate($failure->usage, $run->model) : null;

        try {
            DB::transaction(function () use ($run, $failure, $cost, $afterFailure): void {
                Workspace::query()->lockForUpdate()->findOrFail($run->workspace_id);

                if ($run->markFailed($failure->getMessage(), $failure->usage, $cost) && $afterFailure !== null) {
                    $afterFailure($run, $failure);
                }
            });
        } catch (Throwable $unexpected) {
            // Whatever went wrong in the reaction, the run does not stay open.
            $run->markFailed($failure->getMessage(), $failure->usage, $cost);

            report($unexpected);
        }
    }
}
