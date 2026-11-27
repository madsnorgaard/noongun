<?php

namespace App\Domain\Channels\Contracts;

/**
 * A permission the token of one channel does not hold, and the numbers the
 * channel would give with it. Publishing never depends on such a
 * permission: it is only about what can be read.
 */
final readonly class MissingPermission
{
    /**
     * @param  string  $name  the name the platform gives the permission
     * @param  list<Metric>  $metrics  what the channel cannot read without it
     * @param  bool  $requested  true when this instance asks for it when a channel is connected, so that connecting again is the next step; false when it has to be configured first
     * @param  string|null  $setting  the environment variable that lists the permissions this instance asks for
     */
    public function __construct(
        public string $name,
        public array $metrics,
        public bool $requested,
        public ?string $setting = null,
    ) {}
}
