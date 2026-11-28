<?php

namespace App\Support\Database;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\PostgresConnection;

/**
 * Project rule 7: all times stored in UTC.
 *
 * The framework formats a date bound to a query in the timezone the date
 * object carries. This connection converts it to UTC first, so a time on
 * the clock of a workspace is compared and written as the moment it is.
 */
class UtcPostgresConnection extends PostgresConnection
{
    /**
     * @param  array<array-key, mixed>  $bindings
     * @return array<array-key, mixed>
     */
    public function prepareBindings(array $bindings)
    {
        foreach ($bindings as $key => $value) {
            if ($value instanceof DateTimeInterface) {
                $bindings[$key] = CarbonImmutable::instance($value)->utc();
            }
        }

        return parent::prepareBindings($bindings);
    }
}
