<?php declare(strict_types = 1);

namespace ForbidCustomFunctionsRule\PartialApplication;

use ForbidCustomFunctionsRule\SomeClass;

class Test
{

    public function test(SomeClass $class)
    {
        sleep(?); // error: Function sleep() is forbidden. Description 0
        strlen(?);
        $class->forbiddenMethod(?); // error: Method ForbidCustomFunctionsRule\SomeClass::forbiddenMethod() is forbidden. Description 4
        $class::forbiddenStaticMethod(?); // error: Method ForbidCustomFunctionsRule\SomeClass::forbiddenStaticMethod() is forbidden. Description 5
        SomeClass::forbiddenStaticMethod(?); // error: Method ForbidCustomFunctionsRule\SomeClass::forbiddenStaticMethod() is forbidden. Description 5
        $class->allowedMethod(?);
        $this->acceptCallable(?, 'strlen');
        self::acceptCallableStatic(1, ...);
    }

    private function acceptCallable(int $int, ?callable $callable = null) {}

    private static function acceptCallableStatic(int $int, ?callable $callable = null) {}

}
