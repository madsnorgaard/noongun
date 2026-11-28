<?php

namespace App\Domain\Scheduling;

use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Twelve on the clock of a workspace, the hour the product is named after.
 */
final class Noon
{
    private const HOUR = 12;

    /**
     * The next 12:00 on the clock of the workspace, as an instant in UTC:
     * today while it is still before noon there, otherwise tomorrow.
     */
    public static function next(Workspace $workspace, ?DateTimeInterface $now = null): CarbonImmutable
    {
        $local = $workspace->toLocal(CarbonImmutable::instance($now ?? now()));
        $noon = $local->setTime(self::HOUR, 0);

        return ($local->lessThan($noon) ? $noon : $noon->addDay())->utc();
    }
}
