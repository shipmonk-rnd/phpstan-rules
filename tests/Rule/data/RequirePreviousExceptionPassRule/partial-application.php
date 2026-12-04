<?php

namespace RequirePreviousExceptionPassRule\PartialApplication;

use RuntimeException;
use Throwable;

class MyException extends RuntimeException {

    public function __construct(callable $formatter, ?Throwable $previous = null)
    {
        parent::__construct('My error', 0, $previous);
    }
}

function format(string $prefix, Throwable $e): string
{
    return $prefix . $e->getMessage();
}

try {
} catch (RuntimeException $e) {
    throw new MyException(format('Prefix', ?), $e);
}

try {
} catch (RuntimeException $e) {
    throw new MyException(format(?, $e));
}

try {
} catch (RuntimeException $e) {
    throw new MyException(format('Prefix', ?)); // error: Exception $e not passed as previous to new \RequirePreviousExceptionPassRule\PartialApplication\MyException(format('Prefix', ?))
}
