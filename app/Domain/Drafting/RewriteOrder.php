<?php

namespace App\Domain\Drafting;

use InvalidArgumentException;

/**
 * What a rewrite is asked to do: the text as it stands, the direction to
 * take it in, and the texts of the same post for its other channels, so
 * that the new version stays their sibling and does not become their copy.
 *
 * Plain values only, as everything else in a DraftRequest. A rewrite needs
 * a direction, a line from the person, or both.
 */
final readonly class RewriteOrder
{
    public const MAX_LINE_LENGTH = 300;

    public ?string $line;

    /** @var list<array{platform: string, body: string}> */
    public array $otherTexts;

    /**
     * @param  string  $currentBody  the text to rewrite, as it is stored
     * @param  string|null  $line  one line in the words of the person, for example "lead with the picture"
     * @param  array<array-key, array{platform: string, body: string}>  $otherTexts  the texts of the same post for its other channels
     */
    public function __construct(
        public string $currentBody,
        public ?RewriteDirection $direction = null,
        ?string $line = null,
        array $otherTexts = [],
    ) {
        $line = $line !== null ? trim((string) preg_replace('/\s+/u', ' ', $line)) : '';
        $this->line = $line !== '' ? $line : null;

        if (trim($currentBody) === '') {
            throw new InvalidArgumentException('A rewrite needs a text to rewrite.');
        }

        if ($this->direction === null && $this->line === null) {
            throw new InvalidArgumentException('A rewrite needs a direction, a line from the person, or both.');
        }

        if ($this->line !== null && mb_strlen($this->line) > self::MAX_LINE_LENGTH) {
            throw new InvalidArgumentException('The line of a rewrite is at most '.self::MAX_LINE_LENGTH.' characters.');
        }

        $this->otherTexts = array_values(array_filter(
            array_map(fn (array $text): array => ['platform' => $text['platform'], 'body' => $text['body']], $otherTexts),
            fn (array $text): bool => trim($text['body']) !== '',
        ));
    }

    /**
     * @return array{current: string, direction: string|null, line: string|null, other_texts: list<array{platform: string, body: string}>}
     */
    public function toArray(): array
    {
        return [
            'current' => $this->currentBody,
            'direction' => $this->direction?->value,
            'line' => $this->line,
            'other_texts' => $this->otherTexts,
        ];
    }
}
