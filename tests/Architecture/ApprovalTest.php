<?php

/*
 * Project rule 1: nothing publishes without approval. A post reaches a
 * platform only from the approved state, and only a human action sets
 * that state.
 *
 * What the scheduler, the job and the recovery do with a post that was
 * never approved is tested in
 * tests/Feature/Scheduling/NothingPublishesWithoutApprovalTest.php. These
 * tests read the code, so that a second way to approve cannot be added
 * next to the one that exists.
 */

use App\Domain\Content\Actions\ApprovePost;
use App\Domain\Content\Models\Post;
use App\Domain\Content\PostState;
use App\Domain\Workspaces\Models\Workspace;
use App\Http\Controllers\Posts\PostTransitionController;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/../Support/architecture.php';
require_once __DIR__.'/../Support/publishing.php';

/**
 * @return array<string, string> the methods Post declares itself, with their source
 */
function postMethods(): array
{
    $methods = [];

    foreach ((new ReflectionClass(Post::class))->getMethods() as $method) {
        if ($method->getFileName() !== (new ReflectionClass(Post::class))->getFileName()) {
            continue;
        }

        $lines = file((string) $method->getFileName());
        $methods[$method->getName()] = implode('', array_slice(
            $lines === false ? [] : $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        ));
    }

    ksort($methods);

    return $methods;
}

it('takes a user to approve, in the model and in the action', function () {
    $ofModel = (new ReflectionMethod(Post::class, 'approve'))->getParameters();
    $ofAction = (new ReflectionMethod(ApprovePost::class, 'handle'))->getParameters();

    expect($ofModel)->toHaveCount(1)
        ->and((string) $ofModel[0]->getType())->toBe(User::class)
        ->and($ofModel[0]->isOptional())->toBeFalse()
        ->and((string) $ofAction[0]->getType())->toBe(User::class)
        ->and($ofAction[0]->isOptional())->toBeFalse();
});

it('moves a post to approved in two methods of the model only: approve, and unschedule which keeps an approval', function () {
    $entering = array_keys(array_filter(
        postMethods(),
        fn (string $body) => preg_match('/->(transition|apply)\((?:(?!\);).)*?,\s*PostState::Approved\b/s', $body) === 1,
    ));

    expect($entering)->toBe(['approve', 'unschedule'])
        ->and(postMethods()['unschedule'])->toContain('$this->transition([PostState::Scheduled], PostState::Approved)')
        ->and(PostState::Scheduled->requiresApproval())->toBeTrue();
});

it('records who approved in one method of the model only: approve', function () {
    $recording = array_keys(array_filter(
        postMethods(),
        fn (string $body) => preg_match('/[\'"]approved_(by|at)[\'"]\s*=>\s*+(?!null\b|[\'"]datetime)/', $body) === 1,
    ));

    expect($recording)->toBe(['approve']);
});

it('has no default and no fillable attribute that could approve a post', function () {
    $post = new Post;

    expect($post->state)->toBe(PostState::Draft)
        ->and($post->approved_at)->toBeNull()
        ->and($post->approved_by)->toBeNull()
        ->and($post->isFillable('state'))->toBeFalse()
        ->and($post->isFillable('approved_at'))->toBeFalse()
        ->and($post->isFillable('approved_by'))->toBeFalse();
});

it('reaches the approval through one controller, on routes that need a signed-in person and are not a GET', function () {
    $users = array_values(array_filter(
        sourcesMatching('/\bApprovePost\b/'),
        fn (string $path) => $path !== 'Domain/Content/Actions/ApprovePost.php',
    ));

    expect($users)->toBe(['Http/Controllers/Posts/PostTransitionController.php']);

    $approving = [];

    foreach ((new ReflectionClass(PostTransitionController::class))->getMethods() as $method) {
        foreach ($method->getParameters() as $parameter) {
            if ((string) $parameter->getType() === ApprovePost::class) {
                $approving[] = $method->getName();
            }
        }
    }

    sort($approving);

    expect($approving)->toBe(['approve', 'approveSelected']);

    $actions = array_map(fn (string $method) => PostTransitionController::class.'@'.$method, $approving);
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => in_array($route->getActionName(), $actions, true));

    expect($routes->map(fn (RoutingRoute $route) => $route->getName())->sort()->values()->all())->toBe(['posts.approve', 'queue.approve']);

    foreach ($routes as $route) {
        expect($route->gatherMiddleware())->toContain('auth')
            ->and($route->methods())->toBe(['POST']);
    }
});

it('names the approval nowhere outside app/: not in a route file, the schedule, a seeder, a migration or the configuration', function () {
    $pattern = '/\bApprovePost\b|->approve\(|[\'"]approved_(at|by)[\'"]\s*=>\s*+(?!null\b|[\'"]datetime)|[\'"]state[\'"]\s*=>\s*([\'"](approved|scheduled|publishing|published)[\'"]|PostState::)/';
    $found = [];

    foreach (['routes', 'bootstrap', 'config', 'database/seeders', 'database/migrations'] as $directory) {
        foreach (projectSources($directory) as $path => $source) {
            if (! str_starts_with($path, 'bootstrap/cache/') && preg_match($pattern, $source) === 1) {
                $found[] = $path;
            }
        }
    }

    expect($found)->toBe(['database/seeders/SmokeSeeder.php']);
});

it('lets the one seeder that places posts in a state run only where nothing can be published', function () {
    $source = (string) file_get_contents(base_path('database/seeders/SmokeSeeder.php'));
    expect(preg_match('/public function run\\([^)]*\\): void\\s*\\{\\s*\\$this->refuseOutsideTheSmokeEnvironment\\(\\);/', $source))->toBe(1)
        ->and($source)->toContain("str_ends_with(\$database, '_smoke')")
        ->and(file_get_contents(base_path('database/seeders/DatabaseSeeder.php')))->not->toContain('SmokeSeeder');
});

it('cannot hold a post on its way to a platform without an approval, because the database refuses the row', function (PostState $state) {
    $post = postInState(Workspace::factory()->create(), PostState::Draft);

    expect($state->requiresApproval())->toBeTrue()
        ->and(fn () => DB::table('posts')->where('id', $post->id)->update(['state' => $state->value, 'scheduled_at' => now()]))
        ->toThrow(QueryException::class);
})->with([PostState::Approved, PostState::Scheduled, PostState::Publishing, PostState::Published, PostState::Failed]);
