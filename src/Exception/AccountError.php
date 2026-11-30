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
    /** The error that stopped the helper (the same as `getPrevious()`). */
    public readonly \Throwable $cause;

    public function __construct(public readonly string $step, public readonly mixed $result, \Throwable $cause)
    {
        $this->cause = $cause;
        parent::__construct(sprintf('Stopped at step "%s": %s. Run the helper again to continue.', $step, $cause->getMessage()), 0, $cause);
    }

    /**
     * The first error of $class in the cause chain (the cause, its previous, ...), or null. A line
     * another location holds arrives as AccountError -> ExtensionMappingError -> ConflictError:
     * `$err->find(ConflictError::class)` returns the ConflictError.
     *
     * @template T of \Throwable
     * @param class-string<T> $class
     * @return T|null
     */
    public function find(string $class): ?\Throwable
    {
        $seen = [];
        for ($e = $this->getPrevious(); $e !== null && !isset($seen[spl_object_id($e)]); $e = $e->getPrevious()) {
            $seen[spl_object_id($e)] = true;
            if ($e instanceof $class) {
                return $e;
            }
        }
        return null;
    }

    /** @deprecated Read the property `$cause`. */
    public function cause(): \Throwable
    {
        /** @var \Throwable */
        return $this->getPrevious();
    }
}
