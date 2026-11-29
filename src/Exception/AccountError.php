<?php

declare(strict_types=1);

namespace IntelligenceCloud\Exception;

/**
 * An account helper stopped part-way.
 *
 * `$step` names the step it reached, `$result` is the result so far (the same type the helper
 * returns) and the cause is `getPrevious()`. Run the helper again with the same input: it finds
 * what exists and carries on.
 */
class AccountError extends IntelligenceCloudError
{
    public function __construct(public readonly string $step, public readonly mixed $result, \Throwable $cause)
    {
        parent::__construct(sprintf('Stopped at step "%s": %s. Run the helper again to continue.', $step, $cause->getMessage()), 0, $cause);
    }

    /** The error that stopped the helper. */
    public function cause(): \Throwable
    {
        /** @var \Throwable */
        return $this->getPrevious();
    }
}
