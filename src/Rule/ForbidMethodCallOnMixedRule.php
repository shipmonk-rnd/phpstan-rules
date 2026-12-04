<?php declare(strict_types = 1);

namespace ShipMonk\PHPStan\Rule;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Node\MethodCallableNode;
use PHPStan\Node\Printer\Printer;
use PHPStan\Node\StaticMethodCallableNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\TypeUtils;
use function sprintf;

/**
 * @implements Rule<Node>
 */
class ForbidMethodCallOnMixedRule implements Rule
{

    public function __construct(
        private readonly Printer $printer,
        private readonly bool $checkExplicitMixed,
    )
    {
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
        if ($this->checkExplicitMixed) {
            return []; // already checked by native PHPStan
        }

        // PHPStan dispatches a first-class callable and a partial function application as callable nodes, not as calls
        if ($node instanceof MethodCallableNode || $node instanceof StaticMethodCallableNode) {
            return $this->checkCall($node->getOriginalNode(), $scope);
        }

        // NullsafeMethodCall not present due to https://github.com/phpstan/phpstan/issues/9830
        if ($node instanceof MethodCall || $node instanceof StaticCall) {
            return $this->checkCall($node, $scope);
        }

        return [];
    }

    /**
     * @param MethodCall|StaticCall $node
     * @return list<IdentifierRuleError>
     */
    private function checkCall(
        CallLike $node,
        Scope $scope,
    ): array
    {
        $caller = $node instanceof StaticCall ? $node->class : $node->var;

        if (!$caller instanceof Expr) {
            return [];
        }

        $callerType = TypeUtils::toBenevolentUnion($scope->getType($caller));

        if ($callerType->getObjectTypeOrClassStringObjectType()->getObjectClassNames() === []) {
            $name = $node->name;
            $method = $name instanceof Identifier ? $this->printer->prettyPrint([$name]) : $this->printer->prettyPrintExpr($name);

            $errorMessage = sprintf(
                'Method call %s%s() is prohibited on unknown type (%s)',
                $this->getCallToken($node),
                $method,
                $this->printer->prettyPrintExpr($caller),
            );
            $error = RuleErrorBuilder::message($errorMessage)
                ->identifier('shipmonk.methodCallOnMixed')
                ->build();
            return [$error];
        }

        return [];
    }

    /**
     * @param MethodCall|StaticCall $node
     */
    private function getCallToken(CallLike $node): string
    {
        return match ($node::class) {
            StaticCall::class => '::',
            MethodCall::class => $node->getAttribute('virtualNullsafeMethodCall') === true ? '?->' : '->',
            default => throw new LogicException('Unexpected node given: ' . $node::class),
        };
    }

}
