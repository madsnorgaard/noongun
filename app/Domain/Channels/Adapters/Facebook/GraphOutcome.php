<?php

namespace App\Domain\Channels\Adapters\Facebook;

/**
 * What became of one call to the Graph API, or of one read inside a batch
 * request.
 */
enum GraphOutcome
{
    case Answered;

    /** The token is expired, revoked or otherwise not accepted. */
    case TokenRefused;

    /** The token is accepted but lacks a permission for this read. */
    case PermissionMissing;

    case RateLimited;

    /** A problem on Facebook's side that says nothing about the object. */
    case Temporary;

    /** The object does not exist, or not for this token. */
    case NotFound;

    /**
     * "Object does not exist, cannot be loaded due to missing permission or
     * reviewable feature, or does not support this operation", sent with
     * the code of a permission error. It is about the object when the token
     * holds the permission the message goes on to name, and the caller
     * knows whether it does.
     */
    case NotLoadable;

    /** Any other refusal, such as a parameter Facebook does not accept. */
    case Refused;
}
