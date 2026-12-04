<?php

namespace ForbidCheckedExceptionInCallableRule\PartialApplication;

class CheckedException extends \Exception {}

/**
 * @throws CheckedException
 */
function throwing_function(int $a, int $b) {}

class PartialApplicationTest {

    public function testDeclarations1(): void
    {
        $this->noop(?);
    }

    public function testDeclarations2(): void
    {
        $this->throws(?, 2); // error: Throwing checked exception ForbidCheckedExceptionInCallableRule\PartialApplication\CheckedException in first-class-callable!
    }

    public function testDeclarations3(): void
    {
        $this->throws(1, ...); // error: Throwing checked exception ForbidCheckedExceptionInCallableRule\PartialApplication\CheckedException in first-class-callable!
    }

    public function testDeclarations4(): void
    {
        self::staticThrows(?); // error: Throwing checked exception ForbidCheckedExceptionInCallableRule\PartialApplication\CheckedException in first-class-callable!
    }

    public function testDeclarations5(): void
    {
        throwing_function(1, ?); // error: Throwing checked exception ForbidCheckedExceptionInCallableRule\PartialApplication\CheckedException in first-class-callable!
    }

    public function testExplicitExecution1(): void
    {
        ($this->throws(?, 2))(1);
    }

    public function testExplicitExecution2(): void
    {
        (throwing_function(1, ?))(2);
    }

    public function testPassedCallbacks1(): void
    {
        array_map($this->throws(?, 2), []);
    }

    public function testPassedCallbacks2(): void
    {
        $this->immediateThrow($this->throws(?, 2));
    }

    public function testPassedCallbacks3(): void
    {
        $this->denied($this->throws(?, 2)); // error: Throwing checked exception ForbidCheckedExceptionInCallableRule\PartialApplication\CheckedException in first-class-callable!
    }

    private function noop(int $a): void
    {
    }

    /**
     * @throws CheckedException
     */
    private function throws(int $a, int $b): void
    {
        throw new CheckedException();
    }

    /**
     * @throws CheckedException
     */
    private static function staticThrows(int $a): void
    {
        throw new CheckedException();
    }

    private function denied(callable $callable): void
    {
    }

    /**
     * @param-immediately-invoked-callable $callable
     */
    private function immediateThrow(callable $callable): void
    {
        $callable(1);
    }

}
