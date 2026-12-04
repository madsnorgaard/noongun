<?php

namespace App\Domain\Drafting\Actions;

use App\Domain\Channels\Exceptions\ChannelAdapterNotAvailable;
use App\Domain\Content\Models\PostVariant;
use App\Domain\Content\PostState;
use App\Domain\Drafting\DraftGenerators;
use App\Domain\Drafting\Exceptions\DraftingNotAllowed;
use App\Domain\Drafting\Exceptions\ProposalRefused;
use App\Domain\Drafting\Exceptions\UnknownPromptVersion;
use App\Domain\Drafting\Models\Brief;
use App\Domain\Drafting\Models\DraftRun;
use App\Domain\Drafting\Models\Rewrite;
use App\Domain\Drafting\Planning\RunToOpen;
use App\Domain\Drafting\PromptRenderer;
use App\Domain\Drafting\RewriteDirection;
use App\Domain\Drafting\RewriteOrder;
use App\Domain\Workspaces\Models\Workspace;
use App\Models\User;
use InvalidArgumentException;

/**
 * "Rewrite" on one text of a draft: one pending draft run and one queued
 * job. It calls no provider itself. What comes out is a proposal next to
 * the text (Rewrite), which a person takes or not; the text, the post and
 * its state are not touched.
 *
 * It starts through StartDraftRuns, as a proposed week and a draft from an
 * idea do, so the same setup is needed, the run counts towards the same
 * limits, and it is retried, recovered and stopped by the same code. The
 * run is told apart by request['source'] = 'rewrite'. Its note holds the
 * direction and the line of the person, which the job needs, and never
 * the text.
 *
 * Refused, with nothing started and nothing spent, when:
 *
 * - the post is not a draft, or the text is empty or already published;
 * - the text is no longer the one the person saw;
 * - humour is asked for a post of a serious pillar;
 * - the configured prompt version is from before rewrites and would write
 *   a new post instead.
 */
final class RewriteText
{
    public function __construct(
        private readonly StartDraftRuns $start,
        private readonly BuildRewriteRequest $build,
        private readonly PromptRenderer $prompts,
        private readonly DraftGenerators $generators,
    ) {}

    /**
     * @param  User  $actor  the human who asked; an owner or editor of the workspace
     * @param  int  $variantId  a variant of the current workspace; any other is a ModelNotFoundException
     * @param  string|null  $line  one line in the words of the person
     * @param  string  $seen  Rewrite::fingerprint() of the text the person was looking at
     *
     * @throws DraftingNotAllowed
     * @throws ProposalRefused when nothing was started; the message says why
     */
    public function handle(User $actor, int $variantId, ?RewriteDirection $direction, ?string $line, string $seen): DraftRun
    {
        try {
            $runs = $this->start->handle($actor, false, function (Workspace $workspace) use ($variantId, $direction, $line, $seen): array {
                $variant = PostVariant::query()->with(['post.pillar', 'post.idea', 'channel'])->findOrFail($variantId);
                $post = $variant->post;

                if ($post === null || $post->state !== PostState::Draft) {
                    throw ProposalRefused::because(
                        ProposalRefused::NOT_REWRITABLE,
                        (string) __('Only a draft can be rewritten. Return the post to draft first.'),
                    );
                }

                if ($variant->external_id !== null || trim((string) $variant->body) === '') {
                    throw ProposalRefused::because(
                        ProposalRefused::NOT_REWRITABLE,
                        (string) __('There is no text to rewrite yet. Write a first version and save it.'),
                    );
                }

                if (! hash_equals(Rewrite::fingerprint((string) $variant->body), $seen)) {
                    throw ProposalRefused::because(
                        ProposalRefused::TEXT_CHANGED,
                        (string) __('The text was changed after you opened it. Look at it again, then ask for the rewrite.'),
                    );
                }

                $pillar = $post->pillar;

                if ($direction !== null && $direction->asksForHumour() && $pillar !== null && $pillar->serious) {
                    throw ProposalRefused::because(
                        ProposalRefused::SERIOUS_PILLAR,
                        (string) __('The pillar ":pillar" is marked as serious, so its posts are not made cheekier.', ['pillar' => $pillar->name]),
                    );
                }

                try {
                    $request = $this->build->handle(Brief::current() ?? throw new InvalidArgumentException, $variant, $direction, $line);
                } catch (InvalidArgumentException) {
                    throw ProposalRefused::because(
                        ProposalRefused::NOT_REWRITABLE,
                        (string) __('Choose a direction or say in one line of at most :max characters what to change.', ['max' => RewriteOrder::MAX_LINE_LENGTH]),
                    );
                } catch (ChannelAdapterNotAvailable) {
                    throw ProposalRefused::because(
                        ProposalRefused::NOT_REWRITABLE,
                        (string) __('This instance cannot write for the channel of this text any more.'),
                    );
                }

                $version = $this->generators->contextFor($workspace)->promptVersion;

                try {
                    $carried = $this->prompts->render($request, $version)->carriesRewrite;
                } catch (UnknownPromptVersion) {
                    $carried = false;
                }

                if (! $carried) {
                    throw ProposalRefused::because(
                        ProposalRefused::PROMPT_TOO_OLD,
                        (string) __('This instance drafts with prompt version ":version", which cannot rewrite a text. The operator can set NOONGUN_DRAFT_PROMPT_VERSION to a version that can.', ['version' => $version]),
                    );
                }

                return [new RunToOpen([
                    'source' => DraftRun::SOURCE_REWRITE,
                    'post_id' => $post->id,
                    'post_variant_id' => $variant->id,
                    'channel_ids' => [$variant->channel_id],
                    'direction' => $direction?->value,
                    'line' => $request->rewrite?->line,
                    'based_on' => $seen,
                ])];
            });
        } catch (ProposalRefused $refused) {
            // The checks every start shares speak of a week.
            throw match ($refused->reason) {
                ProposalRefused::IN_PROGRESS => ProposalRefused::because(
                    $refused->reason,
                    (string) __('Something is still being written. Wait until it is done, then ask again.'),
                ),
                ProposalRefused::DAILY_LIMIT, ProposalRefused::INSTANCE_LIMIT => ProposalRefused::because(
                    $refused->reason,
                    str_replace(['this proposal needs', 'This proposal needs'], ['a rewrite needs', 'A rewrite needs'], $refused->getMessage()),
                ),
                default => $refused,
            };
        }

        return $runs[0];
    }
}
