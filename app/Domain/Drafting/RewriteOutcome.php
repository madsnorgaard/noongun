<?php

namespace App\Domain\Drafting;

/**
 * What became of a proposed rewrite.
 */
enum RewriteOutcome: string
{
    /** The person put it in the text field. */
    case Taken = 'taken';

    /** The person kept their own text. */
    case Dismissed = 'dismissed';

    /** A later rewrite of the same text took its place. */
    case Replaced = 'replaced';
}
