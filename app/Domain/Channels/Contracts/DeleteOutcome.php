<?php

namespace App\Domain\Channels\Contracts;

/**
 * What became of removing a post from a platform. Both mean that the post
 * is not there any more.
 */
enum DeleteOutcome: string
{
    /** The platform removed the post on this call. */
    case Deleted = 'deleted';

    /**
     * The platform answered that it has no such post: it was removed there
     * by hand, or by an earlier call whose answer never arrived.
     */
    case AlreadyGone = 'already_gone';
}
