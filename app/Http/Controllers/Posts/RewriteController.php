<?php

namespace App\Http\Controllers\Posts;

use App\Domain\Content\Models\Post;
use App\Domain\Drafting\Actions\RewriteText;
use App\Domain\Drafting\Exceptions\DraftingNotAllowed;
use App\Domain\Drafting\Exceptions\ProposalRefused;
use App\Domain\Drafting\Models\DraftRun;
use App\Domain\Drafting\Models\Rewrite;
use App\Domain\Drafting\RewriteDirection;
use App\Domain\Drafting\RewriteOrder;
use App\Domain\Drafting\RewriteOutcome;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Posts\Concerns\ActsOnPosts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Rewrites of the texts of a draft: asking for one, and taking or
 * dismissing the proposal that came back. None of these changes the text,
 * the post or its state. Taking a proposal only settles it: the editor
 * puts the text in the field, and it is saved as any edit is.
 */
class RewriteController extends Controller
{
    use ActsOnPosts;

    public function store(Request $request, int $post, int $variant, RewriteText $rewrite): RedirectResponse
    {
        $post = $this->findPost($post);

        Gate::authorize('update', $post);
        Gate::authorize('create', DraftRun::class);

        abort_unless($post->variants->contains('id', $variant), 404);

        $validated = $request->validate([
            'direction' => ['nullable', 'required_without:line', Rule::enum(RewriteDirection::class)],
            'line' => ['nullable', 'string', 'max:'.RewriteOrder::MAX_LINE_LENGTH],
            'seen' => ['required', 'string', 'size:64'],
        ], [
            'direction.required_without' => __('Choose a direction or say in one line what to change.'),
            'line.max' => __('Keep the line to :max characters.', ['max' => RewriteOrder::MAX_LINE_LENGTH]),
        ]);

        $direction = is_string($validated['direction'] ?? null) ? RewriteDirection::from($validated['direction']) : null;
        $line = is_string($validated['line'] ?? null) ? $validated['line'] : null;

        try {
            $rewrite->handle($this->actor($request), $variant, $direction, $line, (string) $validated['seen']);
        } catch (ProposalRefused $refused) {
            throw ValidationException::withMessages(['rewrite' => [$refused->getMessage()]]);
        } catch (DraftingNotAllowed) {
            abort(403);
        }

        return to_route('posts.show', $post->id);
    }

    public function take(Request $request, int $post, int $rewrite): RedirectResponse
    {
        return $this->settle($request, $post, $rewrite, RewriteOutcome::Taken);
    }

    public function dismiss(Request $request, int $post, int $rewrite): RedirectResponse
    {
        return $this->settle($request, $post, $rewrite, RewriteOutcome::Dismissed);
    }

    private function settle(Request $request, int $postId, int $rewriteId, RewriteOutcome $outcome): RedirectResponse
    {
        $post = $this->findPost($postId);

        Gate::authorize('update', $post);

        $rewrite = Rewrite::query()
            ->whereIn('post_variant_id', $post->variants->modelKeys())
            ->findOrFail($rewriteId);

        // Settled already, by another press or a later rewrite: the page
        // is told the same, and shows what is there now.
        $rewrite->settle($outcome);

        return to_route('posts.show', $post->id);
    }

    /**
     * Whether the person may ask for rewrites in the current workspace.
     */
    public static function mayRewrite(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && $user->can('create', Post::class) && $user->can('create', DraftRun::class);
    }
}
