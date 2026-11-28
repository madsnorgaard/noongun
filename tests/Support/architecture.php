<?php

use Illuminate\Database\Eloquent\Model;
use Symfony\Component\Finder\Finder;

require_once __DIR__.'/sources.php';

/**
 * Helpers for tests/Architecture: the tests that keep the rules of
 * CLAUDE.md by reading the application, its schema and its own tests.
 */

/**
 * Every concrete Eloquent model under app/.
 *
 * @return list<class-string<Model>>
 */
function applicationModels(): array
{
    $models = [];

    foreach (array_keys(applicationSources()) as $path) {
        $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], $path);

        if (class_exists($class) && is_subclass_of($class, Model::class) && ! (new ReflectionClass($class))->isAbstract()) {
            $models[] = $class;
        }
    }

    sort($models);

    return $models;
}

/**
 * Every class, interface, trait and enum under app/.
 *
 * @return list<class-string>
 */
function applicationClasses(): array
{
    $classes = [];

    foreach (array_keys(applicationSources()) as $path) {
        $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], $path);

        if (class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class)) {
            $classes[] = $class;
        }
    }

    return $classes;
}

/**
 * The files under a directory of the project with their source, keyed by
 * path relative to the project.
 *
 * @param  list<string>  $extensions
 * @return array<string, string>
 */
function projectSources(string $directory, array $extensions = ['php']): array
{
    $sources = [];
    $names = array_map(fn (string $extension): string => '*.'.$extension, $extensions);

    foreach (Finder::create()->files()->in(base_path($directory))->name($names) as $file) {
        $sources[$directory.'/'.str_replace('\\', '/', $file->getRelativePathname())] = $file->getContents();
    }

    ksort($sources);

    return $sources;
}

/**
 * The string and number literals of a PHP source, without comments, as
 * "line: text".
 *
 * @return list<array{int, string}>
 */
function phpLiterals(string $source): array
{
    $literals = [];

    foreach (PhpToken::tokenize($source) as $token) {
        if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML, T_LNUMBER, T_DNUMBER])) {
            $literals[] = [$token->line, $token->text];
        }
    }

    return $literals;
}

/**
 * The class and function names a PHP source refers to, without comments
 * and strings: imported, qualified and bare names.
 *
 * @return list<array{int, string}>
 */
function phpNames(string $source): array
{
    $names = [];

    foreach (PhpToken::tokenize($source) as $token) {
        if ($token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING])) {
            $names[] = [$token->line, ltrim($token->text, '\\')];
        }
    }

    return $names;
}

/**
 * A script or Vue source without its comments. Not a parser: enough to
 * keep an explanation in a comment from counting as code.
 */
function withoutScriptComments(string $source): string
{
    $source = (string) preg_replace('#/\*.*?\*/#s', '', $source);
    $source = (string) preg_replace('#<!--.*?-->#s', '', $source);

    return (string) preg_replace('#(?<![:\'"`\\\\])//[^\n]*#', '', $source);
}

/**
 * Where the literals of the application's PHP match a pattern, as
 * "path:line text".
 *
 * @param  list<string>  $except  paths under app/, or directories ending in a slash
 * @return list<string>
 */
function literalsMatching(string $pattern, array $except = []): array
{
    $found = [];

    foreach (applicationSources() as $path => $source) {
        if (pathIsUnder($path, $except)) {
            continue;
        }

        foreach (phpLiterals($source) as [$line, $text]) {
            if (preg_match($pattern, $text) === 1) {
                $found[] = "{$path}:{$line} {$text}";
            }
        }
    }

    sort($found);

    return $found;
}

/**
 * Where the application's PHP refers to a name that matches a pattern, as
 * "path:line name".
 *
 * @param  list<string>  $except  paths under app/, or directories ending in a slash
 * @return list<string>
 */
function namesMatching(string $pattern, array $except = []): array
{
    $found = [];

    foreach (applicationSources() as $path => $source) {
        if (pathIsUnder($path, $except)) {
            continue;
        }

        foreach (phpNames($source) as [$line, $name]) {
            if (preg_match($pattern, $name) === 1) {
                $found[] = "{$path}:{$line} {$name}";
            }
        }
    }

    sort($found);

    return $found;
}

/**
 * @param  list<string>  $places  paths, or directories ending in a slash
 */
function pathIsUnder(string $path, array $places): bool
{
    foreach ($places as $place) {
        if ($path === $place || (str_ends_with($place, '/') && str_starts_with($path, $place))) {
            return true;
        }
    }

    return false;
}
