<?php

/*
 * Project rule 2: every tenant-owned row carries workspace_id and every
 * query is scoped by it.
 *
 * The models and the tables are found by reflection and from the schema.
 * A new model or table fails these tests until it is tenant-owned in the
 * full sense, or is added to one of the short lists below with a reason.
 */

use App\Domain\Drafting\Models\InstanceKeyRun;
use App\Domain\Drafting\Models\InstanceLlmCredential;
use App\Domain\Workspaces\Concerns\BelongsToWorkspace;
use App\Domain\Workspaces\Models\Membership;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Scopes\WorkspaceScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/../Support/architecture.php';

/**
 * Models that are not owned by one workspace. Everything else under app/
 * must use BelongsToWorkspace.
 */
const MODELS_OUTSIDE_A_WORKSPACE = [
    User::class => 'A person. Belongs to workspaces through memberships.',
    Workspace::class => 'The tenant itself.',
    Membership::class => 'How the current workspace is resolved, so it must be readable before one is known.',
    InstanceLlmCredential::class => 'The keys of the operator. The database refuses such a row with a workspace.',
    InstanceKeyRun::class => 'Counts what the key of the operator paid for, across workspaces. Cannot be saved or deleted.',
];

/**
 * Tables without a workspace_id column: the tenant, people, and what the
 * framework keeps for itself.
 */
const TABLES_OUTSIDE_A_WORKSPACE = [
    'workspaces', 'users', 'passkeys', 'password_reset_tokens', 'sessions',
    'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'migrations',
];

/**
 * Tables with a workspace_id that may be empty.
 */
const TABLES_WITH_AN_OPTIONAL_WORKSPACE = [
    'llm_credentials' => 'Also holds the keys of the operator. A check constraint ties an empty workspace_id to the instance scope.',
];

/**
 * Application code that reads or writes past WorkspaceScope, with the
 * reason it may.
 */
const UNSCOPED_ACCESS = [
    'Domain/Content/Console/SweepOrphanedMediaFiles.php' => 'The media disk is shared, so the files of every workspace are compared with the rows of every workspace.',
    'Domain/Insights/ResumePollingOfConnectedChannel.php' => 'Updates post_variants with the query builder and names workspace_id in the same statement.',
];

/**
 * @return list<class-string<Model>>
 */
function tenantModels(): array
{
    return array_values(array_diff(applicationModels(), array_keys(MODELS_OUTSIDE_A_WORKSPACE)));
}

it('finds the models of the application', function () {
    expect(count(applicationModels()))->toBeGreaterThanOrEqual(17)
        ->and(array_diff(array_keys(MODELS_OUTSIDE_A_WORKSPACE), applicationModels()))->toBe([]);
});

it('scopes every model to the current workspace, unless it is listed as outside a workspace', function () {
    $unscoped = [];

    foreach (tenantModels() as $class) {
        if (! in_array(BelongsToWorkspace::class, class_uses_recursive($class), true) || ! (new $class)->hasGlobalScope(WorkspaceScope::class)) {
            $unscoped[] = $class;
        }
    }

    expect($unscoped)->toBe([]);
});

it('keeps the models that are outside a workspace away from the workspace scope', function () {
    foreach (array_keys(MODELS_OUTSIDE_A_WORKSPACE) as $class) {
        expect(in_array(BelongsToWorkspace::class, class_uses_recursive($class), true))->toBeFalse("{$class} is scoped, so it does not belong on the list.");
    }
});

it('gives every tenant-owned table a workspace_id that is required and points at a workspace', function () {
    $wrong = [];

    foreach (tenantModels() as $class) {
        $table = (new $class)->getTable();
        $column = collect(Schema::getColumns($table))->firstWhere('name', 'workspace_id');

        $pointsAtWorkspace = collect(Schema::getForeignKeys($table))->contains(
            fn (array $key) => $key['columns'] === ['workspace_id'] && $key['foreign_table'] === 'workspaces' && $key['foreign_columns'] === ['id'],
        );

        if ($column === null || ! $pointsAtWorkspace) {
            $wrong[] = "{$table}: no workspace_id that points at workspaces";
        } elseif ($column['nullable'] && ! array_key_exists($table, TABLES_WITH_AN_OPTIONAL_WORKSPACE)) {
            $wrong[] = "{$table}: workspace_id may be empty";
        }
    }

    expect($wrong)->toBe([]);
});

it('has no table without a workspace_id, unless it is listed as outside a workspace', function () {
    $tables = array_map(fn (array $table): string => $table['name'], Schema::getTables(schema: 'public'));
    $without = array_values(array_filter($tables, fn (string $table) => ! Schema::hasColumn($table, 'workspace_id')));

    sort($without);

    expect(array_values(array_diff($without, TABLES_OUTSIDE_A_WORKSPACE)))->toBe([])
        ->and(array_values(array_diff(TABLES_OUTSIDE_A_WORKSPACE, $without)))->toBe([]);
});

it('has no table with a workspace_id that no scoped model reads', function () {
    $tables = array_map(fn (array $table): string => $table['name'], Schema::getTables(schema: 'public'));
    $with = array_values(array_filter($tables, fn (string $table) => Schema::hasColumn($table, 'workspace_id')));
    $scoped = array_map(fn (string $class): string => (new $class)->getTable(), tenantModels());

    expect(array_values(array_diff($with, $scoped)))->toBe(['memberships']);
});

it('has a cross-workspace isolation test for every tenant-owned model', function () {
    $tests = implode("\n", projectSources('tests/Feature'));
    $untested = [];

    foreach (tenantModels() as $class) {
        $name = preg_quote(class_basename($class), '/');

        if (preg_match('/^\s*itIsolatesWorkspaces\(fn \(\) => '.$name.'::factory\(\)->create\(\)\);/m', $tests) !== 1) {
            $untested[] = $class;
        }
    }

    expect($untested)->toBe([]);
});

it('reads and writes past the workspace scope only where it is listed', function () {
    $pattern = '/withoutGlobalScopes?\(|DB::(table|select|statement|update|insert|delete|unprepared|scalar)\(|newQueryWithoutScopes?\(|newModelQuery\(|::unguard\(/';

    expect(sourcesMatching($pattern))->toEqualCanonicalizing(array_keys(UNSCOPED_ACCESS));
});

it('names the workspace in every query builder statement on a tenant-owned table', function () {
    $tables = array_map(fn (string $class): string => (new $class)->getTable(), tenantModels());
    $wrong = [];

    foreach (applicationSources() as $path => $source) {
        preg_match_all('/DB::table\(\s*[\'"]([a-z_]+)[\'"]\s*\)(.*?);/s', $source, $statements, PREG_SET_ORDER);

        foreach ($statements as [$statement, $table]) {
            if (in_array($table, $tables, true) && ! str_contains($statement, "'workspace_id'")) {
                $wrong[] = "{$path}: {$table}";
            }
        }
    }

    expect($wrong)->toBe([]);
});
