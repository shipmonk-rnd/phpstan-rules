<?php

namespace ForbidMethodCallOnMixedRule\PartialApplication;

class Foo {
    public function method(int $a, int $b) {}
    public static function staticMethod(int $a) {}
}

$fn = function ($mixed, string $string) {

    $foo = new Foo();
    $foo->method(?, 2);
    $foo->method(1, ...);
    Foo::staticMethod(?);
    $foo::staticMethod(?);

    $mixed->call1(?); // error: Method call ->call1() is prohibited on unknown type ($mixed)
    $mixed->call1(1, ...); // error: Method call ->call1() is prohibited on unknown type ($mixed)
    $mixed::call1(?); // error: Method call ::call1() is prohibited on unknown type ($mixed)
    $string::staticMethod(?); // error: Method call ::staticMethod() is prohibited on unknown type ($string)
};
