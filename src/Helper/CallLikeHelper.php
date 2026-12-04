<?php declare(strict_types = 1);

namespace ShipMonk\PHPStan\Helper;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\CallLike;

final class CallLikeHelper
{

    /**
     * True for a first-class callable, e.g. foo(...), and for a partial function application, e.g. foo(?, 1).
     *
     * CallLike::isPartialFunctionApplication() needs php-parser 5.9. The oldest supported PHPStan versions bundle an older php-parser.
     */
    public static function isPartialApplication(CallLike $call): bool
    {
        foreach ($call->getRawArgs() as $arg) {
            if (!$arg instanceof Arg) {
                return true;
            }
        }

        return false;
    }

}
