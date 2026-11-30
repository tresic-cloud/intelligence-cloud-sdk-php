<?php

declare(strict_types=1);

namespace IntelligenceCloud\Exception;

/**
 * A filter, body field or argument the SDK refuses before any request is sent: an unknown filter
 * (the API silently ignores unknown query parameters and would return unfiltered data), a bad
 * date, a limit or window over the built-in maximum, or bad input to an account helper.
 *
 * `FilterError` is the 0.1.x name and stays as an alias of this class, so existing
 * `catch (FilterError $e)` blocks keep working.
 */
class InvalidRequestError extends IntelligenceCloudError
{
}

// Registered here, not only on first use of the old name, so a `catch (FilterError)` matches an
// InvalidRequestError even when nothing has referred to FilterError yet.
class_alias(InvalidRequestError::class, 'IntelligenceCloud\Exception\FilterError');
