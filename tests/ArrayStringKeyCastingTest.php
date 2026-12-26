<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class ArrayStringKeyCastingTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    #[Override]
    protected function makeConfig(): Config
    {
        $config = parent::makeConfig();
        $config->report_unsafe_array_string_key_casting = true;
        return $config;
    }

    public function testStringKeysAreReadAsStringsByDefault(): void
    {
        $this->project_analyzer->getConfig()->report_unsafe_array_string_key_casting = false;

        $this->addFile(
            'somefile.php',
            <<<'PHP'
            <?php
            declare(strict_types=1);

            /**
             * @param array<string, int> $scores
             * @return list<string>
             */
            function names(array $scores): array {
                foreach ($scores as $name => $_score) {
                    echo strtoupper($name);
                }

                return array_keys($scores);
            }
            PHP,
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'keysReadFromAnArrayWithStringKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var array<string, int> $scores */
                    $scores = [];
                    foreach ($scores as $name => $_score) {}
                    $keys = array_keys($scores);
                    $first = array_key_first($scores);
                    $last = array_key_last($scores);
                    $found = array_search(1, $scores, true);
                    $random = array_rand($scores);
                    $current = key($scores);
                    $flipped = array_flip($scores);
                    $walked = null;
                    array_walk($scores, function (int $_v, $k) use (&$walked): void {
                        $walked = $k;
                    });
                    $filterKey = null;
                    $filtered = array_filter($scores, function ($k) use (&$filterKey): bool {
                        $filterKey = $k;
                        return true;
                    }, ARRAY_FILTER_USE_KEY);
                    PHP,
                'assertions' => [
                    '$name===' => 'int|non-decimal-int-string',
                    '$keys===' => 'list<int|non-decimal-int-string>',
                    '$first===' => 'int|non-decimal-int-string|null',
                    '$last===' => 'int|non-decimal-int-string|null',
                    '$found===' => 'false|int|non-decimal-int-string',
                    '$random===' => 'int|non-decimal-int-string',
                    '$current===' => 'int|non-decimal-int-string|null',
                    '$flipped===' => 'array<int, int|non-decimal-int-string>',
                    '$walked===' => 'int|non-decimal-int-string|null',
                    '$filterKey===' => 'int|non-decimal-int-string|null',
                    '$filtered===' => 'array<string, int>',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'keysThatPhpKeepsOrThatAreNotStrings' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var array<numeric-string, int> $numeric */
                    $numeric = [];
                    /** @var array<class-string, int> $classes */
                    $classes = [];
                    /** @var array<non-decimal-int-string, int> $kept */
                    $kept = [];
                    /** @var array<"a"|"b", int> $literal */
                    $literal = [];
                    /** @var array<int, int> $ints */
                    $ints = [];
                    /** @var array<array-key, int> $any */
                    $any = [];
                    foreach ($numeric as $n => $_) {}
                    foreach ($classes as $c => $_) {}
                    foreach ($kept as $s => $_) {}
                    foreach ($literal as $l => $_) {}
                    foreach ($ints as $i => $_) {}
                    foreach ($any as $a => $_) {}
                    PHP,
                'assertions' => [
                    '$n===' => 'int|numeric-string',
                    '$c===' => 'class-string',
                    '$s===' => 'non-decimal-int-string',
                    '$l===' => '\'a\'|\'b\'',
                    '$i===' => 'int',
                    '$a===' => 'array-key',
                ],
            ],
            'keysOfAnIterableThatPhpCastsToInts' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param iterable<decimal-int-string, int> $decimal
                     * @param iterable<"5"|"a", int> $literal
                     * @param iterable<string, int> $strings
                     * @return list<mixed>
                     */
                    function keys(iterable $decimal, iterable $literal, iterable $strings): array {
                        $keys = [];
                        foreach ($decimal as $d => $_) {
                            /** @psalm-check-type-exact $d = int */
                            $keys[] = $d;
                        }
                        foreach ($literal as $l => $_) {
                            /** @psalm-check-type-exact $l = 'a'|5 */
                            $keys[] = $l;
                        }
                        foreach ($strings as $s => $_) {
                            /** @psalm-check-type-exact $s = int|non-decimal-int-string */
                            $keys[] = $s;
                        }
                        return $keys;
                    }
                    PHP,
            ],
            'arrayWithStringKeysStillAcceptsAnArrayWithStringKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, int> $scores */
                    function total(array $scores): int {
                        return array_sum($scores);
                    }

                    function run(string $name): int {
                        return total([$name => 1]);
                    }
                    PHP,
            ],
            'keyOfAnArrayWithStringKeysFoundByArrayFindKey' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var array<string, int> $scores */
                    $scores = [];
                    $found = array_find_key($scores, fn(int $v): bool => $v > 1);
                    PHP,
                'assertions' => [
                    '$found===' => 'int|non-decimal-int-string|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'stringFunctionGivenAKeyOfAnArrayWithStringKeys' => [
                'code' => <<<'PHP'
                    <?php
                    declare(strict_types=1);

                    /** @param array<string, int> $scores */
                    function printNames(array $scores): void {
                        foreach ($scores as $name => $_score) {
                            echo strtoupper($name);
                        }
                    }
                    PHP,
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'keysOfAnArrayWithStringKeysReturnedAsStrings' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<string, int> $scores
                     * @return list<string>
                     */
                    function names(array $scores): array {
                        return array_keys($scores);
                    }
                    PHP,
                'error_message' => 'InvalidReturnStatement',
            ],
        ];
    }
}
