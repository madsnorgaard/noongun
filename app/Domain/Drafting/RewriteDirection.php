<?php

namespace App\Domain\Drafting;

/**
 * The directions a person can ask a rewrite to take with one press. What
 * each one asks of the model is written in the prompt templates, which
 * are versioned; here are only the names.
 */
enum RewriteDirection: string
{
    case Shorter = 'shorter';
    case MorePersonal = 'more_personal';
    case StrongerOpening = 'stronger_opening';
    case AnotherAngle = 'another_angle';
    case Cheekier = 'cheekier';
    case Straighter = 'straighter';

    public function label(): string
    {
        return match ($this) {
            self::Shorter => (string) __('Shorter'),
            self::MorePersonal => (string) __('More personal'),
            self::StrongerOpening => (string) __('Stronger opening'),
            self::AnotherAngle => (string) __('Another angle'),
            self::Cheekier => (string) __('Cheekier'),
            self::Straighter => (string) __('Straighter'),
        };
    }

    /**
     * Whether the direction asks for humour. Such a direction is not
     * offered, and is refused, for a post of a pillar that is serious.
     */
    public function asksForHumour(): bool
    {
        return $this === self::Cheekier;
    }
}
