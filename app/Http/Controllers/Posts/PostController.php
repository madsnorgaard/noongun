<?php

namespace App\Http\Controllers\Posts;

use App\Domain\Channels\Models\Channel;
use App\Domain\Content\Actions\DeletePost;
use App\Domain\Content\Actions\SaveDraft;
use App\Domain\Content\Exceptions\AttachedMediaMissing;
use App\Domain\Content\Exceptions\PostNotDeletable;
use App\Domain\Content\Exceptions\PostNotEditable;
use App\Domain\Content\Models\Post;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Posts\Concerns\ActsOnPosts;
use App\Http\Presenters\InsightsPresenter;
use App\Http\Presenters\MediaPresenter;
use App\Http\Presenters\PostPresenter;
use App\Http\Presenters\RewritePresenter;
use App\Http\Requests\Posts\SavePostRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The editor for a single post. Writing happens through SaveDraft and
 * DeletePost; the state of a post changes in PostTransitionController.
 */
class PostController extends Controller
{
    use ActsOnPosts;

    /** The time of day a new post is planned for when it is started from a day in the calendar. */
    private const DEFAULT_TIME = '09:00';

    public function __construct(
        private readonly PostPresenter $presenter,
        private readonly InsightsPresenter $insights,
        private readonly RewritePresenter $rewrites,
    ) {}

    public function create(Request $request): Response
    {
        Gate::authorize('create', Post::class);

        return Inertia::render('posts/Edit', [
            'post' => null,
            'channels' => $this->presenter->channelOptions(null),
            'planned' => $this->plannedFromQuery($request),
            'noon' => $this->presenter->nextNoon(),
            'uploads' => MediaPresenter::uploads(),
            'insights' => null,
            'reading' => null,
            'rewrites' => null,
        ]);
    }

    public function store(SavePostRequest $request, SaveDraft $save): RedirectResponse
    {
        try {
            $post = $save->handle($this->actor($request), null, $request->plannedAt(), $request->variantInputs());
        } catch (AttachedMediaMissing $missing) {
            throw ValidationException::withMessages($request->missingImageErrors($missing->ids));
        }

        $this->toast('success', __('The draft is saved.'));

        return to_route('posts.show', $post->id);
    }

    public function show(Request $request, int $post): Response
    {
        $post = $this->findPost($post);

        Gate::authorize('view', $post);

        return Inertia::render('posts/Edit', [
            'post' => $this->presenter->present($post, $this->mayChangePosts($request)),
            'channels' => $this->presenter->channelOptions($post),
            'planned' => null,
            'noon' => $this->presenter->nextNoon(),
            'uploads' => MediaPresenter::uploads(),
            // How the texts that are on a platform did, with the readings
            // over time. Null for a post that was never published.
            'insights' => $this->insights->forPosts([$post], withHistory: true)[$post->id] ?? null,
            'reading' => $this->insights->reading($request->user()?->can('create', Channel::class) ?? false),
            // Rewrites of the texts of a draft: what can be asked for, and
            // what is being written or waits to be taken.
            'rewrites' => $this->rewrites->forPost($post, RewriteController::mayRewrite($request)),
        ]);
    }

    public function update(SavePostRequest $request, int $post, SaveDraft $save): RedirectResponse
    {
        $post = $this->findPost($post);

        Gate::authorize('update', $post);

        try {
            $save->handle($this->actor($request), $post, $request->plannedAt(), $request->variantInputs());

            $this->toast('success', __('The draft is saved.'));
        } catch (PostNotEditable) {
            $this->toast('error', __('The changes were not saved: the post is no longer a draft. Return it to draft to edit it.'));
        } catch (AttachedMediaMissing $missing) {
            throw ValidationException::withMessages($request->missingImageErrors($missing->ids));
        }

        return to_route('posts.show', $post->id);
    }

    public function destroy(Request $request, int $post, DeletePost $delete): RedirectResponse
    {
        $post = $this->findPost($post);

        Gate::authorize('delete', $post);

        try {
            $delete->handle($this->actor($request), $post);
        } catch (PostNotDeletable) {
            $this->toast('error', __('Only drafts and rejected posts that were never published can be deleted.'));

            return to_route('posts.show', $post->id);
        }

        $this->toast('success', __('The post is deleted.'));

        return to_route('queue.index');
    }

    /**
     * The calendar links to a new post on a given day: ?date=2026-11-25.
     */
    private function plannedFromQuery(Request $request): ?string
    {
        $date = $request->query('date');

        if (! is_string($date) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts) !== 1) {
            return null;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            ? $date.'T'.self::DEFAULT_TIME
            : null;
    }
}
