<?php declare(strict_types = 1);

namespace ShipMonk\PHPStan;

use PHPStan\Php\PhpVersion;
use PHPStan\Rules\Rule;
use ReflectionClass;
use ShipMonk\PHPStanDev\RuleTestCase as ShipMonkDevRuleTestCase;
use function is_array;

/**
 * @template TRule of Rule
 * @extends ShipMonkDevRuleTestCase<TRule>
 */
abstract class RuleTestCase extends ShipMonkDevRuleTestCase
{

    /**
     * @param string|list<string> $files
     */
    protected function analyseFile(
        $files,
        bool $autofix = false,
    ): void
    {
        $this->analyzeFiles(is_array($files) ? $files : [$files], $autofix);
    }

    protected static function requirePartialApplicationSupport(): void
    {
        // not method_exists(): PHPStan 2.3.6+ reports that call as always true, but older supported versions need the check
        if (!(new ReflectionClass(PhpVersion::class))->hasMethod('supportsPartialFunctionApplication')) {
            self::markTestSkipped('PHPStan analyses partial function application since version 2.3.6');
        }
    }

}
