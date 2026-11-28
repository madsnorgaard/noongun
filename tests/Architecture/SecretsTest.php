<?php

/*
 * Project rule 3: platform tokens and API keys are encrypted at rest and
 * never appear in logs, exceptions, fixtures or commits.
 *
 * The columns are found from the schema and the casts by reflection, so a
 * new column that holds a secret fails these tests until it is encrypted
 * and hidden. That a given failure of a platform keeps a token out of the
 * log is tested next to each adapter and job; there is no filter on the
 * log itself, so these tests keep the habits that stand in for one.
 */

use App\Domain\Channels\Models\Channel;
use App\Domain\Drafting\Models\InstanceLlmCredential;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/../Support/architecture.php';

const SECRET_COLUMN = '/(^|_)(tokens?|secrets?|passwords?|keys?|credentials?|recovery_codes|proof|signature)$/';

/**
 * Columns with a name like a secret that need no encrypted cast.
 */
const COLUMNS_THAT_NEED_NO_CAST = [
    'users.remember_token' => 'Random, hidden, and replaced on every logout. The framework compares it as stored.',
    'users.two_factor_secret' => 'Encrypted by Fortify when it is written. Hidden.',
    'users.two_factor_recovery_codes' => 'Encrypted by Fortify when it is written. Hidden.',
    'password_reset_tokens.token' => 'Stored as a hash by the password broker of the framework.',
    'passkeys.credential' => 'The public key of a passkey. Not a secret.',
    'cache.key' => 'The name of a cache entry.',
    'cache_locks.key' => 'The name of a lock.',
    'draft_runs.input_tokens' => 'A count of LLM tokens.',
    'draft_runs.output_tokens' => 'A count of LLM tokens.',
];

const SECRET_PARAMETER = '/^(accessToken|refreshToken|userToken|pageToken|token|apiKey|appSecret|clientSecret|secret|password|proof)$/';

/**
 * @return array<string, list<class-string<Model>>> the models of the application by table
 */
function modelsByTable(): array
{
    $byTable = [];

    foreach (applicationModels() as $class) {
        $byTable[(new $class)->getTable()][] = $class;
    }

    return $byTable;
}

/**
 * @param  class-string<Model>  $class
 * @return list<string> the attributes with an encrypted or hashed cast
 */
function protectedAttributes(string $class): array
{
    return array_keys(array_filter(
        (new $class)->getCasts(),
        fn (mixed $cast) => is_string($cast) && (str_starts_with($cast, 'encrypted') || $cast === 'hashed'),
    ));
}

it('finds the columns that hold a secret', function () {
    expect(preg_match(SECRET_COLUMN, 'access_token'))->toBe(1)
        ->and(preg_match(SECRET_COLUMN, 'api_key'))->toBe(1)
        ->and(preg_match(SECRET_COLUMN, 'webhook_secret'))->toBe(1)
        ->and(preg_match(SECRET_COLUMN, 'token_expires_at'))->toBe(0)
        ->and(protectedAttributes(Channel::class))->toBe(['access_token', 'refresh_token']);
});

it('encrypts or hashes every column that is named like a secret, on every model of its table', function () {
    $models = modelsByTable();
    $unprotected = [];
    $seen = [];

    foreach (Schema::getTables(schema: 'public') as $table) {
        foreach (Schema::getColumns($table['name']) as $column) {
            $name = $table['name'].'.'.$column['name'];

            if (preg_match(SECRET_COLUMN, $column['name']) !== 1) {
                continue;
            }

            $seen[] = $name;

            if (array_key_exists($name, COLUMNS_THAT_NEED_NO_CAST)) {
                continue;
            }

            if (($models[$table['name']] ?? []) === []) {
                $unprotected[] = "{$name}: no model";
            }

            foreach ($models[$table['name']] ?? [] as $class) {
                if (! in_array($column['name'], protectedAttributes($class), true)) {
                    $unprotected[] = "{$name}: no encrypted cast on {$class}";
                }
            }
        }
    }

    expect($unprotected)->toBe([])
        ->and(array_values(array_diff(array_keys(COLUMNS_THAT_NEED_NO_CAST), $seen)))->toBe([]);
});

it('hides every secret attribute of every model from arrays and JSON', function () {
    $shown = [];

    foreach (applicationModels() as $class) {
        $model = new $class;
        $columns = array_column(Schema::getColumns($model->getTable()), 'name');
        $secret = array_unique([
            ...protectedAttributes($class),
            ...array_filter($columns, fn (string $column) => preg_match(SECRET_COLUMN, $column) === 1 && ! str_ends_with($column, '_tokens')),
        ]);

        foreach ($secret as $attribute) {
            $model->setRawAttributes([...$model->getAttributes(), $attribute => 'raw-value-that-must-not-show']);
        }

        foreach ($secret as $attribute) {
            if (! in_array($attribute, $model->getHidden(), true) || array_key_exists($attribute, $model->attributesToArray()) || array_key_exists($attribute, (array) json_decode($model->toJson(), true))) {
                $shown[] = "{$class}::{$attribute}";
            }
        }
    }

    expect($shown)->toBe([]);
});

it('writes every encrypted attribute to the database as ciphertext', function () {
    $workspace = Workspace::factory()->create();
    $checked = [];

    foreach (applicationModels() as $class) {
        $encrypted = array_values(array_filter(
            protectedAttributes($class),
            fn (string $attribute) => str_starts_with((string) (new $class)->getCasts()[$attribute], 'encrypted'),
        ));

        if ($encrypted === []) {
            continue;
        }

        $values = array_fill_keys($encrypted, 'plain-secret-'.class_basename($class));

        $record = match (true) {
            $class === InstanceLlmCredential::class => InstanceLlmCredential::store('anthropic', $values['api_key']),
            method_exists($class, 'factory') => inWorkspace($workspace, function () use ($class, $values): Model {
                $record = $class::factory()->create();
                $record->forceFill($values)->save();

                return $record;
            }),
            default => throw new LogicException("{$class} has an encrypted attribute. Say here how to make one."),
        };

        $stored = (array) DB::table($record->getTable())->where('id', $record->getKey())->first();

        foreach ($encrypted as $attribute) {
            expect($stored[$attribute])->not->toContain('plain-secret')
                ->and(Crypt::decryptString($stored[$attribute]))->toBe($values[$attribute]);

            $checked[] = class_basename($class).'::'.$attribute;
        }
    }

    expect($checked)->toContain('Channel::access_token', 'Channel::refresh_token', 'LlmCredential::api_key', 'InstanceLlmCredential::api_key');
});

it('marks every parameter that takes a secret as sensitive, so that it stays out of stack traces', function () {
    $unmarked = [];

    foreach (applicationClasses() as $class) {
        foreach ((new ReflectionClass($class))->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() !== $class) {
                continue;
            }

            foreach ($method->getParameters() as $parameter) {
                $takesText = in_array((string) $parameter->getType(), ['string', '?string', 'array', '?array', 'mixed', ''], true);

                if ($takesText && preg_match(SECRET_PARAMETER, $parameter->getName()) === 1 && $parameter->getAttributes(SensitiveParameter::class) === []) {
                    $unmarked[] = "{$class}::{$method->getName()}(\${$parameter->getName()})";
                }
            }
        }
    }

    expect($unmarked)->toBe([]);
});

it('queues jobs and raises events that carry numbers only, so that no token or key can travel in a payload', function () {
    $carrying = [];

    foreach (applicationClasses() as $class) {
        $reflection = new ReflectionClass($class);
        $queued = $reflection->implementsInterface(ShouldQueue::class);
        $event = str_contains($class, '\\Events\\');

        if (! $queued && ! $event) {
            continue;
        }

        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            if (! in_array((string) $parameter->getType(), ['int', '?int', 'bool', 'array'], true)) {
                $carrying[] = "{$class}::\${$parameter->getName()} is ".($parameter->getType() ?? 'untyped');
            }
        }
    }

    expect($carrying)->toBe([]);
});

it('names no secret and passes no exception in a call to the log', function () {
    $secret = '/access_?token|refresh_?token|api_?key|app_?secret|client_?secret|readableKey|password|appsecret_proof|->code\b/i';
    $exception = '/=>\s*\$(e|exception|failure|throwable|unexpected|refusal)\s*[,\]]/';
    $found = [];

    foreach (applicationSources() as $path => $source) {
        preg_match_all('/\bLog::[a-z]+\((.*?)\);/s', $source, $calls);

        foreach ($calls[1] as $call) {
            if (preg_match($secret, $call) === 1 || preg_match($exception, $call) === 1) {
                $found[] = $path.': '.strtok($call, "\n");
            }
        }
    }

    expect($found)->toBe([])
        ->and(sourcesMatching('/\b(dump|dd|var_dump|print_r|var_export|error_log)\(|->dump\(\)|->dd\(\)|Log::withContext|Context::add/'))->toBe([]);
});

it('takes every secret of the configuration from the environment, with no default', function () {
    $found = [];

    foreach (projectSources('config') as $path => $source) {
        preg_match_all('/[\'"]([a-z_]*(secret|password|api_key|token|private_key)[a-z_]*)[\'"]\s*=>\s*([^\n]*)/', $source, $settings, PREG_SET_ORDER);

        foreach ($settings as [, $name, , $value]) {
            // The name of a password broker, and a Fortify secret that falls back to APP_KEY.
            if ($name === 'passwords' || str_contains($value, "config('app.key')")) {
                continue;
            }

            if (preg_match('/^env\(\s*[\'"][A-Z0-9_]+[\'"]\s*\),?$/', trim($value)) !== 1 && preg_match('/^(null|\[|\(?int\)|\(?bool\)|env\(\s*[\'"][A-Z0-9_]+[\'"],\s*(null|\'\'|""|false|true|[0-9]+)\s*\))/', trim($value)) !== 1) {
                $found[] = "{$path}: {$name} => {$value}";
            }
        }
    }

    expect($found)->toBe([]);

    preg_match_all('/^([A-Z0-9_]*(SECRET|PASSWORD|API_KEY|TOKEN|APP_KEY)[A-Z0-9_]*)=(.+)$/m', (string) file_get_contents(base_path('.env.example')), $examples, PREG_SET_ORDER);

    expect(array_map(fn (array $example) => $example[1], array_filter($examples, fn (array $example) => ! in_array(trim($example[3]), ['null', '""', "''", 'secret', 'password'], true))))->toBe([]);
});

it('keeps tokens of the shape the platforms give out of the recorded fixtures', function () {
    $shapes = '/\bEAA[A-Za-z0-9]{40,}|\bAQ[A-Za-z0-9_-]{60,}|\bsk-ant-[A-Za-z0-9_-]{60,}|\bsk-(proj-)?[A-Za-z0-9_-]{60,}|"client_secret"\s*:\s*"[A-Za-z0-9]{16,}"/';
    $found = [];

    foreach (projectSources('tests/Fixtures', ['json', 'md', 'php', 'txt']) as $path => $source) {
        if (preg_match($shapes, $source) === 1) {
            $found[] = $path;
        }
    }

    expect($found)->toBe([]);
});
