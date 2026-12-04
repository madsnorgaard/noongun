<?php

namespace App\Support\Database;

use Illuminate\Database\Eloquent\Model;

/**
 * Project rule 7: all times stored in UTC.
 *
 * Eloquent formats a date in the timezone the date object carries. A time
 * on the clock of a workspace would be stored as that wall time. With this
 * trait a model converts every date to UTC before it becomes the stored
 * string, so a caller that forgets to convert stores the right moment.
 *
 * Every model uses it; tests/Architecture/UtcTest.php fails for one that
 * does not.
 *
 * @phpstan-require-extends Model
 */
trait StoresTimesInUtc
{
    /**
     * @param  mixed  $time
     * @return string|null
     */
    public function fromDateTime($time)
    {
        if (empty($time)) {
            return null;
        }

        return $this->asDateTime($time)->utc()->format($this->getDateFormat());
    }
}
