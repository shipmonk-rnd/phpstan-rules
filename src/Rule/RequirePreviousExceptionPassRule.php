<?php declare(strict_types = 1);

namespace ShipMonk\PHPStan\Rule;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\TryCatch;
use PHPStan\Analyser\Scope;
use PHPStan\Node\Printer\Printer;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use function array_merge;
use function count;
use function is_string;

/**
 * @implements Rule<TryCatch>
 */
class RequirePreviousExceptionPassRule implements Rule
{

    public function __construct(
        private readonly Printer $printer,
        private readonly bool $reportEvenIfExceptionIsNotAcceptableByRethrownOne = false,
    )
    {
    }

    public function getNodeType(): string
    {
        return TryCatch::class;
    }

    /**
     * @param TryCatch $node
     * @return list<IdentifierRuleError>
     */
    public function processNode(
        Node $node,
        Scope $scope,
    ): array
    {
        $errors = [];
        $previouslyCaughtExceptionsUnion = new NeverType();

        foreach ($node->catches as $catch) {
            $caughtExceptionType = $this->getCaughtExceptionType($catch->types, $scope, $previouslyCaughtExceptionsUnion);
            $previouslyCaughtExceptionsUnion = TypeCombinator::union($caughtExceptionType, $previouslyCaughtExceptionsUnion);

            $caughtExceptionVariableName = $catch->var === null ? null : $catch->var->name;

            if (!is_string($caughtExceptionVariableName) && $caughtExceptionVariableName !== null) {
                return [];
            }

            foreach ($catch->stmts as $statement) {
                if ($statement instanceof Expression && $statement->expr instanceof Throw_) {
                    $throwExpression = $statement->expr->expr;
                } else {
                    continue;
                }

                if ($throwExpression instanceof CallLike) {
                    $errors = array_merge(
                        $errors,
                        $this->processExceptionCreation(
                            $scope->isDeclareStrictTypes(),
                            $caughtExceptionVariableName,
                            $caughtExceptionType,
                            $throwExpression,
                            $scope,
                        ),
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function processExceptionCreation(
        bool $strictTypes,
        ?string $caughtExceptionVariableName,
        Type $caughtExceptionType,
        CallLike $node,
        Scope $scope,
    ): array
    {
        $passed = $caughtExceptionVariableName !== null && $this->isVariablePassed($node, $caughtExceptionVariableName);

        if (!$this->reportEvenIfExceptionIsNotAcceptableByRethrownOne) {
            $accepts = false;

            foreach ($this->getCallLikeParameters($node, $scope) as $parameter) {
                if ($parameter->getType()->accepts($caughtExceptionType, $strictTypes)->yes()) {
                    $accepts = true;
                }
            }
        } else {
            $accepts = true;
        }

        if (!$passed && $accepts) {
            $exceptionName = $caughtExceptionVariableName === null ? "({$caughtExceptionType->describe(VerbosityLevel::typeOnly())})" : "\${$caughtExceptionVariableName}";
            $error = RuleErrorBuilder::message("Exception {$exceptionName} not passed as previous to {$this->printer->prettyPrintExpr($node)}")
                ->line($node->getStartLine())
                ->identifier('shipmonk.missingPreviousException')
                ->build();
            return [$error];
        }

        return [];
    }

    private function isVariablePassed(
        CallLike $node,
        string $variableName,
    ): bool
    {
        foreach ($node->getRawArgs() as $argument) {
            if (!$argument instanceof Arg) {
                continue; // placeholder of a first-class callable or of a partial function application
            }

            $value = $argument->value;

            if ($value instanceof Variable && $value->name === $variableName) {
                return true;
            }

            if ($value instanceof CallLike && $this->isVariablePassed($value, $variableName)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<ParameterReflection>
     */
    private function getCallLikeParameters(
        CallLike $node,
        Scope $scope,
    ): array
    {
        $methodReflection = null;

        if (
            ($node instanceof StaticCall || $node instanceof MethodCall || $node instanceof NullsafeMethodCall)
            && $node->name instanceof Identifier
        ) {
            $methodReflection = $scope->getMethodReflection($scope->getType($node), $node->name->name);
        }

        if ($node instanceof New_) {
            $methodReflection = $scope->getMethodReflection($scope->getType($node), '__construct');
        }

        // FuncCall not yet supported
        if ($methodReflection !== null) {
            return ParametersAcceptorSelector::selectFromArgs(
                $scope,
                $node->getArgs(),
                $methodReflection->getVariants(),
            )->getParameters();
        }

        return [];
    }

    /**
     * @param Name[] $exceptionNames
     */
    private function getCaughtExceptionType(
        array $exceptionNames,
        Scope $scope,
        Type $exceptionTypesCaughtInPreviousCatches,
    ): Type
    {
        $classes = [];

        foreach ($exceptionNames as $exceptionName) {
            $className = $scope->resolveName($exceptionName);
            $classes[] = new ObjectType($className, null, null);
        }

        if (count($classes) === 1) {
            return $classes[0];
        }

        return TypeCombinator::remove(
            TypeCombinator::union(...$classes),
            $exceptionTypesCaughtInPreviousCatches,
        );
    }

}
