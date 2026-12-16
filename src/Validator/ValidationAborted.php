<?php

declare(strict_types=1);

namespace GraphQL\Validator;

use Exception;

/**
 * Thrown by ValidationContext once validation exceeds one of its limits.
 * DocumentValidator catches it and returns the errors found so far, ending with the error that names the limit.
 */
class ValidationAborted extends Exception
{
}
