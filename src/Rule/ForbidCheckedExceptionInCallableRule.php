<?php declare(strict_types = 1);

namespace ShipMonk\PHPStan\Rule;

use Generator;
use LogicException;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Namespace_;
use PHPStan\Analyser\ArgumentsNormalizer;
use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\StatementContext;
use PHPStan\Node\ClassMethodsNode;
use PHPStan\Node\ClosureReturnStatementsNode;
use PHPStan\Node\FileNode;
use PHPStan\Node\FunctionCallableNode;
use PHPStan\Node\MethodCallableNode;
use PHPStan\Node\StaticMethodCallableNode;
use PHPStan\Reflection\ExtendedParameterReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Exceptions\DefaultExceptionTypeResolver;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\Type;
use ShipMonk\PHPStan\Helper\CallLikeHelper;
use function array_map;
use function array_shift;
use function array_values;
use function explode;
use function in_array;
use function is_int;
use function spl_object_id;
use function str_contains;

/**
 * @implements Rule<Node>
 */
class ForbidCheckedExceptionInCallableRule implements Rule
{

    /**
     * @var array<int, bool> spl_object_id => true
     */
    private array $allowedCallables = [];

    /**
     * @var array<int, string> spl_object_id => methodName
     */
    private array $callablesInArguments = [];

    /**
     * class::method => callable argument index
     * or
     * function => callable argument index
     *
     * @var array<string, list<int>>|null
     */
    private ?array $callablesAllowingCheckedExceptions = null;

    /**
     * PHPStan's fiber-based processing no longer guarantees that CallLike nodes are processed before their Arg nodes.
     * This caused false positives when callables (e.g. closures) were processed before their parent CallLike, seeing empty allowedCallables and incorrectly reporting errors.
     * So we delay processing of those until the end of the file.
     *
     * @var list<Generator<IdentifierRuleError>>
     */
    private array $pending = [];

    /**
     * @param array<string, int|list<int>> $allowedCheckedExceptionCallables
     */
    public function __construct(
        private readonly NodeScopeResolver $nodeScopeResolver,
        private readonly ReflectionProvider $reflectionProvider,
        private readonly DefaultExceptionTypeResolver $exceptionTypeResolver,
        private readonly array $allowedCheckedExceptionCallables,
    )
    {
    }

    /**
     * @return array<string, list<int>>
     */
    private function getCallablesAllowingCheckedExceptions(): array
    {
        if ($this->callablesAllowingCheckedExceptions === null) {
            $this->checkClassExistence($this->reflectionProvider, $this->allowedCheckedExceptionCallables);
            $this->callablesAllowingCheckedExceptions = array_map(
                $this->normalizeArgumentIndexes(...),
                $this->allowedCheckedExceptionCallables,
            );
        }

        return $this->callablesAllowingCheckedExceptions;
    }

    public function getNodeType(): string
    {
        return Node::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(
        Node $node,
        Scope $scope,
    ): array
    {
        $errors = [];

        if ($node instanceof FileNode) {
            $this->pending = [];
            $this->allowedCallables = [];
            $this->callablesInArguments = [];

        } elseif ($node instanceof CallLike) {
            $this->whitelistAllowedCallables($node, $scope);

        } elseif (
            $node instanceof MethodCallableNode
            || $node instanceof StaticMethodCallableNode
            || $node instanceof FunctionCallableNode
        ) {
            $this->pending[] = $this->processFirstClassCallable($node->getOriginalNode(), $scope);

        } elseif ($node instanceof ClosureReturnStatementsNode) {
            $this->pending[] = $this->processClosure($node);

        } elseif ($node instanceof ArrowFunction) {
            $this->pending[] = $this->processArrowFunction($node, $scope);
        }

        if (!$scope->isInClass() || $node instanceof ClassMethodsNode) {
            while ($this->pending !== []) {
                $generator = array_shift($this->pending);
                foreach ($generator as $error) {
                    $errors[] = $error;
                }
            }
        }

        return $errors;
    }

    /**
     * @param MethodCall|StaticCall|FuncCall $callNode
     * @return Generator<IdentifierRuleError>
     */
    public function processFirstClassCallable(
        CallLike $callNode,
        Scope $scope,
    ): Generator
    {
        if (!CallLikeHelper::isPartialApplication($callNode)) {
            throw new LogicException('This should be ensured by using XxxCallableNode');
        }

        $nodeId = spl_object_id($callNode);

        if (isset($this->allowedCallables[$nodeId])) {
            return;
        }

        $line = $callNode->getStartLine();

        if ($callNode instanceof MethodCall && $callNode->name instanceof Identifier) {
            $callerType = $scope->getType($callNode->var);
            $methodName = $callNode->name->toString();

            yield from $this->processCall($scope, $callerType, $methodName, $line, $nodeId);
        }

        if ($callNode instanceof StaticCall && $callNode->name instanceof Identifier) {
            $callerType = $this->getStaticCallerType($callNode, $scope);
            $methodName = $callNode->name->toString();

            yield from $this->processCall($scope, $callerType, $methodName, $line, $nodeId);
        }

        if ($callNode instanceof FuncCall && $callNode->name instanceof Name && $this->reflectionProvider->hasFunction($callNode->name, $scope)) {
            $functionReflection = $this->reflectionProvider->getFunction($callNode->name, $scope);
            yield from $this->processThrowType($functionReflection->getThrowType(), $scope, $line, $nodeId);
        }
    }

    /**
     * @return Generator<IdentifierRuleError>
     */
    public function processClosure(
        ClosureReturnStatementsNode $node,
    ): Generator
    {
        $nodeId = spl_object_id($node->getClosureExpr());

        if (isset($this->allowedCallables[$nodeId])) {
            return;
        }

        foreach ($node->getStatementResult()->getThrowPoints() as $throwPoint) {
            if (!$throwPoint->isExplicit()) {
                continue;
            }

            foreach ($throwPoint->getType()->getObjectClassNames() as $exceptionClass) {
                if ($this->exceptionTypeResolver->isCheckedException($exceptionClass, $throwPoint->getScope())) {
                    yield $this->buildError(
                        $exceptionClass,
                        'closure',
                        $throwPoint->getScope(),
                        $throwPoint->getNode()->getStartLine(),
                        $this->callablesInArguments[$nodeId] ?? null,
                    );
                }
            }
        }
    }

    /**
     * @return Generator<IdentifierRuleError>
     */
    public function processArrowFunction(
        ArrowFunction $node,
        Scope $scope,
    ): Generator
    {
        if (!$scope instanceof MutatingScope) {
            throw new LogicException('Unexpected scope implementation');
        }

        $nodeId = spl_object_id($node);

        if (isset($this->allowedCallables[$nodeId])) {
            return;
        }

        $result = $this->nodeScopeResolver->processStmtNodes(
            new Namespace_(null),
            [new Expression($node->expr)],
            $scope->enterArrowFunction($node, null),
            static function (): void {
            },
            StatementContext::createTopLevel(),
        );

        foreach ($result->getThrowPoints() as $throwPoint) {
            if (!$throwPoint->isExplicit()) {
                continue;
            }

            foreach ($throwPoint->getType()->getObjectClassNames() as $exceptionClass) {
                if ($this->exceptionTypeResolver->isCheckedException($exceptionClass, $throwPoint->getScope())) {
                    yield $this->buildError(
                        $exceptionClass,
                        'arrow function',
                        $throwPoint->getScope(),
                        $throwPoint->getNode()->getStartLine(),
                        $this->callablesInArguments[$nodeId] ?? null,
                    );
                }
            }
        }
    }

    /**
     * @return Generator<IdentifierRuleError>
     */
    private function processCall(
        Scope $scope,
        Type $callerType,
        string $methodName,
        int $line,
        int $nodeId,
    ): Generator
    {
        $methodReflection = $scope->getMethodReflection($callerType, $methodName);

        if ($methodReflection !== null) {
            yield from $this->processThrowType($methodReflection->getThrowType(), $scope, $line, $nodeId);
        }
    }

    /**
     * @return Generator<IdentifierRuleError>
     */
    private function processThrowType(
        ?Type $throwType,
        Scope $scope,
        int $line,
        int $nodeId,
    ): Generator
    {
        if ($throwType === null) {
            return;
        }

        foreach ($throwType->getObjectClassNames() as $exceptionClass) {
            if ($this->exceptionTypeResolver->isCheckedException($exceptionClass, $scope)) {
                yield $this->buildError(
                    $exceptionClass,
                    'first-class-callable',
                    $scope,
                    $line,
                    $this->callablesInArguments[$nodeId] ?? null,
                );
            }
        }
    }

    /**
     * @param int|list<int> $argumentIndexes
     * @return list<int>
     */
    private function normalizeArgumentIndexes($argumentIndexes): array
    {
        return is_int($argumentIndexes) ? [$argumentIndexes] : $argumentIndexes;
    }

    /**
     * @param array<string, int|list<int>> $callables
     */
    private function checkClassExistence(
        ReflectionProvider $reflectionProvider,
        array $callables,
    ): void
    {
        foreach ($callables as $call => $args) {
            if (!str_contains($call, '::')) {
                continue;
            }

            [$className] = explode('::', $call);

            if (!$reflectionProvider->hasClass($className)) {
                throw new LogicException("Class $className used in 'allowedCheckedExceptionCallables' does not exist.");
            }
        }
    }

    /**
     * Copied from phpstan https://github.com/phpstan/phpstan-src/commit/cefa296f24b8c0b7d4dc3d383cbceea35267cb3f#diff-0c3f50d118357d9cb6d6f4d0eade75b83797d57056ff3b9c58ec881a13eaa6feR4113
     *
     * @param FunctionReflection|MethodReflection $reflection
     */
    private function isImmediatelyInvokedCallable(
        object $reflection,
        ?ParameterReflection $parameter,
    ): bool
    {
        if ($parameter instanceof ExtendedParameterReflection) {
            $parameterCallImmediately = $parameter->isImmediatelyInvokedCallable();

            if ($parameterCallImmediately->maybe()) {
                return $reflection instanceof FunctionReflection;
            }

            return $parameterCallImmediately->yes();
        }

        return $reflection instanceof FunctionReflection;
    }

    private function isAllowedCheckedExceptionCallable(
        ?Type $caller,
        string $calledMethodName,
        int $argumentIndex,
    ): bool
    {
        if ($caller === null) {
            foreach ($this->getCallablesAllowingCheckedExceptions() as $immediateFunction => $indexes) {
                if (str_contains($immediateFunction, '::')) {
                    continue;
                }

                if (
                    $immediateFunction === $calledMethodName
                    && in_array($argumentIndex, $indexes, true)
                ) {
                    return true;
                }
            }

            return false;
        }

        foreach ($caller->getObjectClassReflections() as $callerReflection) {
            foreach ($this->getCallablesAllowingCheckedExceptions() as $immediateCallerAndMethod => $indexes) {
                if (!str_contains($immediateCallerAndMethod, '::')) {
                    continue;
                }

                [$callerClass, $methodName] = explode('::', $immediateCallerAndMethod);

                if (
                    $methodName === $calledMethodName
                    && in_array($argumentIndex, $indexes, true)
                    && $callerReflection->is($callerClass)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function whitelistAllowedCallables(
        CallLike $node,
        Scope $scope,
    ): void
    {
        if ($node instanceof MethodCall && $node->name instanceof Identifier) {
            $callerType = $scope->getType($node->var);
            $methodReflection = $scope->getMethodReflection($callerType, $node->name->name);

        } elseif ($node instanceof StaticCall && $node->name instanceof Identifier) {
            $callerType = $this->getStaticCallerType($node, $scope);
            $methodReflection = $scope->getMethodReflection($callerType, $node->name->name);

        } elseif ($node instanceof New_ && $node->class instanceof Name) {
            $callerType = $scope->resolveTypeByName($node->class);
            $methodReflection = $scope->getMethodReflection($callerType, '__construct');

        } elseif ($node instanceof FuncCall && $node->name instanceof Name) {
            $callerType = null;
            $methodReflection = $this->getFunctionReflection($node->name, $scope);

        } elseif ($node instanceof FuncCall && $this->isFirstClassCallableOrClosureOrArrowFunction($node->name)) { // immediately called callable syntax
            $this->allowedCallables[spl_object_id($node->name)] = true;
            return;

        } else {
            return;
        }

        if ($methodReflection === null) {
            return;
        }

        $parametersAcceptor = ParametersAcceptorSelector::selectFromArgs(
            $scope,
            $node->getArgs(),
            $methodReflection->getVariants(),
            $methodReflection->getNamedArgumentsVariants(),
        );

        if ($node instanceof New_) {
            $arguments = (ArgumentsNormalizer::reorderNewArguments($parametersAcceptor, $node) ?? $node)->getArgs();

        } elseif ($node instanceof FuncCall) {
            $arguments = (ArgumentsNormalizer::reorderFuncArguments($parametersAcceptor, $node) ?? $node)->getArgs();

        } elseif ($node instanceof MethodCall) {
            $arguments = (ArgumentsNormalizer::reorderMethodArguments($parametersAcceptor, $node) ?? $node)->getArgs();

        } elseif ($node instanceof StaticCall) {
            $arguments = (ArgumentsNormalizer::reorderStaticCallArguments($parametersAcceptor, $node) ?? $node)->getArgs();

        } else {
            throw new LogicException('Unexpected node type');
        }

        /** @var list<Arg> $args */
        $args = array_values($arguments);
        $parameters = $parametersAcceptor->getParameters();

        foreach ($args as $index => $arg) {
            $parameterIndex = $this->getParameterIndex($arg, $index, $parameters) ?? -1;
            $parameter = $parameters[$parameterIndex] ?? null;
            $argId = spl_object_id($arg->value);

            if (
                $this->isImmediatelyInvokedCallable($methodReflection, $parameter)
                || $this->isAllowedCheckedExceptionCallable($callerType, $methodReflection->getName(), $index)
            ) {
                $this->allowedCallables[$argId] = true;
            }

            if ($this->isFirstClassCallableOrClosureOrArrowFunction($arg->value)) {
                $callerClass = $callerType !== null && $callerType->getObjectClassNames() !== [] ? $callerType->getObjectClassNames()[0] : null;
                $methodReference = $callerClass !== null ? "$callerClass::{$methodReflection->getName()}" : $methodReflection->getName();
                $this->callablesInArguments[$argId] = $methodReference;
            }
        }
    }

    private function getStaticCallerType(
        StaticCall $node,
        Scope $scope,
    ): Type
    {
        if ($node->class instanceof Name) {
            return $scope->resolveTypeByName($node->class);
        }

        return $scope->getType($node->class)->getObjectTypeOrClassStringObjectType();
    }

    /**
     * @param array<int, ParameterReflection> $parameters
     */
    private function getParameterIndex(
        Arg $arg,
        int $argumentIndex,
        array $parameters,
    ): ?int
    {
        if ($arg->name === null) {
            return $argumentIndex;
        }

        foreach ($parameters as $parameterIndex => $parameter) {
            if ($parameter->getName() === $arg->name->toString()) {
                return $parameterIndex;
            }
        }

        return null;
    }

    private function isFirstClassCallableOrClosureOrArrowFunction(Node $node): bool
    {
        return $node instanceof Closure
            || $node instanceof ArrowFunction
            || ($node instanceof MethodCall && CallLikeHelper::isPartialApplication($node))
            || ($node instanceof NullsafeMethodCall && CallLikeHelper::isPartialApplication($node))
            || ($node instanceof StaticCall && CallLikeHelper::isPartialApplication($node))
            || ($node instanceof FuncCall && CallLikeHelper::isPartialApplication($node));
    }

    private function buildError(
        string $exceptionClass,
        string $where,
        Scope $scope,
        int $line,
        ?string $usedAsArgumentOfMethodName,
    ): IdentifierRuleError
    {
        $file = $scope->getFile();
        $fileDescription = $scope->getFileDescription();

        $builder = RuleErrorBuilder::message("Throwing checked exception $exceptionClass in $where!")
            ->file($file, $fileDescription)
            ->line($line)
            ->identifier('shipmonk.checkedExceptionInCallable');

        if ($usedAsArgumentOfMethodName !== null) {
            $builder->tip("If this callable is immediately called within '$usedAsArgumentOfMethodName', you should add @param-immediately-invoked-callable there. Then this error disappears and the exception will be properly propagated.");
        }

        return $builder->build();
    }

    private function getFunctionReflection(
        Name $functionName,
        Scope $scope,
    ): ?FunctionReflection
    {
        return $this->reflectionProvider->hasFunction($functionName, $scope)
            ? $this->reflectionProvider->getFunction($functionName, $scope)
            : null;
    }

}
