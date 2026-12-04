<?php

namespace Database\Factories;

use App\Domain\Content\Models\PostVariant;
use App\Domain\Drafting\Models\DraftRun;
use App\Domain\Drafting\Models\Rewrite;
use App\Domain\Drafting\RewriteDirection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Create inside a workspace. Without ->for() it makes a new variant on a
 * new draft and a new draft run. Application code stores a proposal with
 * Rewrite::propose().
 *
 * @extends Factory<Rewrite>
 */
class RewriteFactory extends Factory
{
    protected $model = Rewrite::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'post_variant_id' => PostVariant::factory(),
            'draft_run_id' => DraftRun::factory(),
            'direction' => RewriteDirection::Shorter,
            'line' => null,
            'body' => 'The same story, said shorter.',
            'based_on' => Rewrite::fingerprint('The same story, said at length.'),
        ];
    }
}
