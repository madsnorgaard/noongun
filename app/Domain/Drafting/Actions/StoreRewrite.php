<?php

namespace App\Domain\Drafting\Actions;

use App\Domain\Content\Models\PostVariant;
use App\Domain\Drafting\CostEstimator;
use App\Domain\Drafting\DraftResult;
use App\Domain\Drafting\Exceptions\DraftingStateConflict;
use App\Domain\Drafting\Models\DraftRun;
use App\Domain\Drafting\Models\Rewrite;
use App\Domain\Drafting\RewriteOrder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The only way the result of a rewrite run is kept: as a proposal next to
 * the text of the variant. The text itself, the post and its state are not
 * touched, so a rewrite approves nothing and changes nothing by arriving
 * (project rule 1). A person takes the proposal or keeps their own text.
 *
 * Recording the result on the run and storing the proposal happen in one
 * transaction. The run moves from running to succeeded with one
 * conditional UPDATE, so a result that is delivered twice is stored once.
 */
final class StoreRewrite
{
    public function __construct(private readonly CostEstimator $costs) {}

    /**
     * @throws DraftingStateConflict the run is not running: it was settled before, or never started
     * @throws RuntimeException the result holds no text for the channel of the variant, or the variant is gone
     */
    public function handle(DraftRun $run, PostVariant $variant, RewriteOrder $order, DraftResult $result): Rewrite
    {
        return DB::transaction(function () use ($run, $variant, $order, $result): Rewrite {
            if (! $run->markSucceeded($result, $this->costs->estimate($result->usage, $run->model))) {
                throw DraftingStateConflict::notRunning($run);
            }

            $body = $result->bodyFor($variant->channel_id);

            if ($body === null || trim($body) === '') {
                throw new RuntimeException('The result of a rewrite holds no text for the channel of the variant.');
            }

            // Held until the commit, so that two rewrites of one text
            // cannot both be the open one.
            $held = PostVariant::query()->lockForUpdate()->find($variant->id)
                ?? throw new RuntimeException('The text that was rewritten no longer exists.');

            return Rewrite::propose($run, $held, $order, $body);
        });
    }
}
