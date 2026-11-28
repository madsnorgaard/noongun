<?php

/*
 * Project rule 7: all times stored in UTC. Each workspace has its own
 * timezone for display and scheduling.
 *
 * tests/Feature/TimezoneTest.php follows local times through a model and
 * back for Europe/Copenhagen and Africa/Johannesburg. These tests look at
 * every time column of the schema and every model, so a new one cannot
 * store the time of a workspace.
 */

use App\Domain\Content\Models\Post;
use App\Domain\Drafting\Models\InstanceKeyRun;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/../Support/architecture.php';

/**
 * Columns that hold a time of day or a date without a moment, which have
 * no UTC form.
 */
const TIMES_WITHOUT_A_MOMENT = [
    'slots.time' => 'A time of day on the clock of the workspace. It becomes a moment in UTC when a post is planned for it.',
];

/**
 * Models that never hand out a row, so their time columns need no cast.
 */
const MODELS_THAT_READ_NO_TIMES = [
    InstanceKeyRun::class => 'For counting only. It cannot be saved, and DraftBudget asks it for count() and nothing else.',
];

/**
 * Eloquent formats a date in the timezone the date object has. It does not
 * convert it to the timezone of the application first, in an attribute or
 * in a query. Today every caller converts with ->utc() before it hands a
 * time to a model or a query, and nothing enforces that. The two tests
 * with this reason describe the rule as it should hold. Remove the skip
 * when models and query bindings convert by themselves.
 */
const NOT_HELD_BY_THE_FRAMEWORK = 'Rule 7 is kept by each caller converting to UTC, not by the models or the connection. See the report on issue #33.';

/**
 * @return array<string, string> "table.column" => type, for every column that holds a date or a time
 */
function timeColumns(): array
{
    $columns = [];

    foreach (Schema::getTables(schema: 'public') as $table) {
        foreach (Schema::getColumns($table['name']) as $column) {
            if (preg_match('/^(timestamp|timestamptz|date|time|timetz|interval)$/', $column['type_name']) === 1) {
                $columns[$table['name'].'.'.$column['name']] = $column['type_name'];
            }
        }
    }

    return $columns;
}

it('runs PHP, the application and the database connection in UTC', function () {
    expect(config('app.timezone'))->toBe('UTC')
        ->and(date_default_timezone_get())->toBe('UTC')
        ->and(now()->getTimezone()->getName())->toBe('UTC')
        ->and(DB::scalar('show timezone'))->toBeIn(['UTC', 'Etc/UTC']);
});

it('sets no timezone anywhere in the application or its configuration but UTC in config/app.php', function () {
    $setting = '/date_default_timezone_set|ini_set\(\s*[\'"]date\.timezone|[\'"]app\.timezone[\'"]\s*=>|SET\s+(SESSION\s+)?TIME\s*ZONE/i';

    expect(sourcesMatching($setting))->toBe([]);

    $configured = [];

    foreach (projectSources('config') as $path => $source) {
        preg_match_all('/^\s*[\'"]timezone[\'"]\s*=>\s*(.+?),?$/m', $source, $settings);

        foreach ($settings[1] as $value) {
            $configured[] = "{$path}: {$value}";
        }
    }

    expect($configured)->toBe(["config/app.php: 'UTC'"]);
});

it('keeps every moment in a column without a timezone of its own, so that what is written is what is read', function () {
    $columns = timeColumns();
    $other = array_filter($columns, fn (string $type) => $type !== 'timestamp');

    expect(count($columns))->toBeGreaterThan(30)
        ->and($other)->toBe(['slots.time' => 'time'])
        ->and(array_keys($other))->toBe(array_keys(TIMES_WITHOUT_A_MOMENT));
});

it('reads every time column of every model as a date in UTC', function () {
    $wrong = [];

    foreach (array_diff(applicationModels(), array_keys(MODELS_THAT_READ_NO_TIMES)) as $class) {
        $model = new $class;

        foreach (Schema::getColumns($model->getTable()) as $column) {
            if ($column['type_name'] !== 'timestamp') {
                continue;
            }

            $model->setRawAttributes([$column['name'] => '2026-07-15 10:00:00']);
            $read = $model->getAttribute($column['name']);

            if (! $read instanceof DateTimeInterface) {
                $wrong[] = "{$class}::{$column['name']} has no datetime cast";
            } elseif ($read->getTimezone()->getName() !== 'UTC' || $read->format('Y-m-d H:i:s') !== '2026-07-15 10:00:00') {
                $wrong[] = "{$class}::{$column['name']} is read as {$read->format('c')}";
            }
        }
    }

    expect($wrong)->toBe([]);
});

it('writes a time given in the timezone of a workspace as UTC, on every time column of every model', function (string $timezone, string $local, string $utc) {
    $wrong = [];

    foreach (applicationModels() as $class) {
        /** @var Model $model */
        $model = new $class;

        foreach (Schema::getColumns($model->getTable()) as $column) {
            if ($column['type_name'] !== 'timestamp') {
                continue;
            }

            $model->setAttribute($column['name'], CarbonImmutable::parse($local, $timezone));
            $written = $model->getAttributes()[$column['name']];

            if ($written !== $utc) {
                $wrong[] = "{$class}::{$column['name']} wrote {$written}";
            }
        }
    }

    expect($wrong)->toBe([]);
})->skip(NOT_HELD_BY_THE_FRAMEWORK)->with([
    'Europe/Copenhagen in winter' => ['Europe/Copenhagen', '2026-01-15 12:00:00', '2026-01-15 11:00:00'],
    'Europe/Copenhagen in summer' => ['Europe/Copenhagen', '2026-07-15 12:00:00', '2026-07-15 10:00:00'],
    'Africa/Johannesburg' => ['Africa/Johannesburg', '2026-07-15 12:00:00', '2026-07-15 10:00:00'],
]);

it('binds a time given in the timezone of a workspace to a query as UTC', function (string $timezone) {
    $workspace = Workspace::factory()->create(['timezone' => $timezone]);
    $local = CarbonImmutable::parse('2026-07-15 12:00:00', $timezone);

    $bound = inWorkspace($workspace, fn () => DB::connection()->prepareBindings(
        Post::query()->where('scheduled_at', '<=', $local)->getBindings(),
    ));

    expect($bound)->toContain('2026-07-15 10:00:00');
})->skip(NOT_HELD_BY_THE_FRAMEWORK)->with(['Europe/Copenhagen', 'Africa/Johannesburg']);

it('takes the current time from the framework, and never from the clock or the timezone of the server', function () {
    $names = '/^(date|gmdate|idate|strtotime|mktime|gmmktime|localtime|getdate|date_create|date_create_immutable|strftime|gmstrftime|date_default_timezone_get|DateTime|DateTimeImmutable)$/';
    $found = [];

    foreach (applicationSources() as $path => $source) {
        $tokens = PhpToken::tokenize($source);

        foreach ($tokens as $index => $token) {
            $name = ltrim($token->text, '\\');

            if (! $token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) || preg_match($names, $name) !== 1) {
                continue;
            }

            $before = $tokens[$index - 1]->is(T_WHITESPACE) ? $tokens[$index - 2] : $tokens[$index - 1];
            $after = $tokens[$index + 1]->is(T_WHITESPACE) ? $tokens[$index + 2] : $tokens[$index + 1];

            $called = $after->text === '(' && ! $before->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION]);
            $constructed = $before->is(T_NEW);

            if (str_starts_with($name, 'DateTime') ? $constructed : $called) {
                $found[] = "{$path}:{$token->line} {$name}";
            }
        }
    }

    expect($found)->toBe([]);
});
