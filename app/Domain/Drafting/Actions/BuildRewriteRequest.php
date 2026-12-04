<?php

namespace App\Domain\Drafting\Actions;

use App\Domain\Channels\Exceptions\ChannelAdapterNotAvailable;
use App\Domain\Content\Models\PostVariant;
use App\Domain\Drafting\DraftRequest;
use App\Domain\Drafting\ExampleSelection;
use App\Domain\Drafting\Models\Brief;
use App\Domain\Drafting\RewriteDirection;
use App\Domain\Drafting\RewriteOrder;
use InvalidArgumentException;

/**
 * Builds the request for a rewrite of the text of one variant: the one
 * channel of that text as the target, the text as it is stored, the
 * direction, and the texts of the same post for its other channels. The
 * pillar and the idea are those of the post.
 */
final class BuildRewriteRequest
{
    public function __construct(private readonly BuildDraftRequest $build) {}

    /**
     * @param  ExampleSelection|null  $examples  null to choose them now
     *
     * @throws InvalidArgumentException when the variant has no text, or neither a direction nor a line is given
     * @throws ChannelAdapterNotAvailable when the platform of the channel has no adapter on this instance
     */
    public function handle(Brief $brief, PostVariant $variant, ?RewriteDirection $direction, ?string $line, ?ExampleSelection $examples = null): DraftRequest
    {
        $post = $variant->post ?? throw new InvalidArgumentException('The text of a rewrite belongs to a post.');
        $channel = $variant->channel ?? throw new InvalidArgumentException('The text of a rewrite belongs to a channel.');

        $others = [];

        foreach ($post->load('variants.channel')->variants->sortBy('id') as $other) {
            if ($other->id !== $variant->id && $other->channel !== null) {
                $others[] = ['platform' => $other->channel->platform, 'body' => (string) $other->body];
            }
        }

        return $this->build->handle(
            $brief,
            [$channel],
            $post->pillar,
            $post->idea,
            examples: $examples,
            rewrite: new RewriteOrder((string) $variant->body, $direction, $line, $others),
        );
    }
}
