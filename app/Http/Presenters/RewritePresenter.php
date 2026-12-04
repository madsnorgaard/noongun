<?php

namespace App\Http\Presenters;

use App\Domain\Content\Models\Post;
use App\Domain\Content\Models\PostVariant;
use App\Domain\Content\PostState;
use App\Domain\Drafting\DraftRunStatus;
use App\Domain\Drafting\Models\DraftRun;
use App\Domain\Drafting\Models\Rewrite;
use App\Domain\Drafting\RewriteDirection;
use App\Domain\Drafting\RewriteOrder;

/**
 * What the editor shows of rewrites: whether one can be asked for, the
 * directions on offer, and for each text of the post whether a rewrite is
 * being written, has come back as a proposal, or failed.
 */
final class RewritePresenter
{
    /**
     * @param  bool  $may  whether the person may write posts and start drafting in the workspace
     * @return array{
     *     can: bool,
     *     directions: list<array{value: string, label: string, offered: bool}>,
     *     serious_pillar: string|null,
     *     max_line: int,
     *     texts: array<int, array<string, mixed>>
     * }
     */
    public function forPost(Post $post, bool $may): array
    {
        $pillar = $post->pillar;
        $serious = $pillar !== null && $pillar->serious;

        $latestRuns = DraftRun::query()
            ->rewriting()
            ->where('request->post_id', $post->id)
            ->orderBy('id')
            ->get()
            ->keyBy(fn (DraftRun $run): int => (int) $run->rewrittenVariantId());

        $proposals = Rewrite::query()
            ->whereIn('post_variant_id', $post->variants->modelKeys())
            ->open()
            ->with('run')
            ->get()
            ->keyBy('post_variant_id');

        $texts = [];

        foreach ($post->variants as $variant) {
            $texts[$variant->id] = $this->text($variant, $latestRuns->get($variant->id), $proposals->get($variant->id));
        }

        return [
            'can' => $may && $post->state === PostState::Draft,
            'directions' => array_map(fn (RewriteDirection $direction): array => [
                'value' => $direction->value,
                'label' => $direction->label(),
                'offered' => ! ($serious && $direction->asksForHumour()),
            ], RewriteDirection::cases()),
            'serious_pillar' => $serious ? $pillar->name : null,
            'max_line' => RewriteOrder::MAX_LINE_LENGTH,
            'texts' => $texts,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function text(PostVariant $variant, ?DraftRun $run, ?Rewrite $proposal): array
    {
        $body = (string) $variant->body;
        $writing = $run !== null && in_array($run->status, [DraftRunStatus::Pending, DraftRunStatus::Running], true);

        // A failure is told until the text is saved again or a new rewrite
        // is asked for.
        $failed = $run !== null
            && $run->status === DraftRunStatus::Failed
            && $proposal === null
            && ($variant->updated_at === null || $run->finished_at === null || $run->finished_at >= $variant->updated_at);

        return [
            'state' => match (true) {
                $writing => 'writing',
                $proposal !== null => 'ready',
                $failed => 'failed',
                default => 'idle',
            },
            // What a rewrite would be written from. Sent back when one is
            // asked for, so that a text changed elsewhere is noticed.
            'seen' => Rewrite::fingerprint($body),
            'asked' => $writing || $failed ? self::asked($run->request['direction'] ?? null, $run->request['line'] ?? null) : null,
            'failure' => $failed ? $run->failure_reason : null,
            'proposal' => $proposal === null || $writing ? null : [
                'id' => $proposal->id,
                'body' => $proposal->body,
                'asked' => self::asked($proposal->direction?->value, $proposal->line),
                'what_changed' => $proposal->run?->rationale,
                // The text was edited after the rewrite was asked for.
                'stale' => ! $proposal->isBasedOn($body),
            ],
        ];
    }

    /**
     * What the person asked for, in words: "Shorter", "Shorter - keep
     * Thursday", or the line alone.
     */
    private static function asked(mixed $direction, mixed $line): ?string
    {
        $parts = array_filter([
            is_string($direction) ? RewriteDirection::tryFrom($direction)?->label() : null,
            is_string($line) && $line !== '' ? $line : null,
        ]);

        return $parts === [] ? null : implode(' - ', $parts);
    }
}
