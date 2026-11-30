<?php

declare(strict_types=1);

namespace IntelligenceCloud\Exception;

// `FilterError` is an alias of InvalidRequestError (see that file). Loading it here makes the
// autoloader define the alias when the old name is referred to first.
class_exists(InvalidRequestError::class);
