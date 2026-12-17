<?php

declare(strict_types=1);

namespace GraphQL\Tests\Validator;

use GraphQL\Error\Error;
use GraphQL\GraphQL;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Language\Parser;
use GraphQL\Language\SourceLocation;
use GraphQL\Type\Definition\CustomScalarType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\CustomValidationRule;
use GraphQL\Validator\Rules\QueryComplexity;
use GraphQL\Validator\ValidationContext;
use function array_fill;
use function array_map;
use function count;
use function implode;
use function range;
use function str_repeat;
use const PHP_INT_MAX;

class QueryComplexityTest extends QuerySecurityTestCase
{
    /** @var QueryComplexity */
    private static $rule;

    public function testSimpleQueries() : void
    {
        $query = 'query MyQuery { human { firstName } }';

        $this->assertDocumentValidators($query, 2, 3);
    }

    public function testGetQueryComplexity() : void
    {
        $query = 'query MyQuery { human { firstName } }';

        $rule = $this->getRule(5);

        DocumentValidator::validate(
            QuerySecuritySchema::buildSchema(),
            Parser::parse($query),
            [$rule]
        );

        self::assertEquals(2, $rule->getQueryComplexity(), $query);
    }

    private function assertDocumentValidators($query, $queryComplexity, $startComplexity)
    {
        for ($maxComplexity = $startComplexity; $maxComplexity >= 0; --$maxComplexity) {
            $positions = [];

            if ($maxComplexity < $queryComplexity && $maxComplexity !== QueryComplexity::DISABLED) {
                $positions = [$this->createFormattedError($maxComplexity, $queryComplexity)];
            }

            $this->assertDocumentValidator($query, $maxComplexity, $positions);
        }
    }

    public function testInlineFragmentQueries() : void
    {
        $query = 'query MyQuery { human { ... on Human { firstName } } }';

        $this->assertDocumentValidators($query, 2, 3);
    }

    public function testFragmentQueries() : void
    {
        $query = 'query MyQuery { human { ...F1 } } fragment F1 on Human { firstName}';

        $this->assertDocumentValidators($query, 2, 3);
    }

    /**
     * @dataProvider inlineFragmentComplexityFunctionProvider
     */
    public function testAppliesComplexityFunctionInsideInlineFragment(string $query) : void
    {
        $this->assertDocumentValidator($query, 11, [$this->createFormattedError(11, 12)]);
    }

    /**
     * @return string[][]
     */
    public function inlineFragmentComplexityFunctionProvider() : array
    {
        return [
            'without type condition' => ['query { human { ... { dogs { name } } } }'],
            'with type condition' => ['query { human { ... on Human { dogs { name } } } }'],
        ];
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-49ch-qr58-h58v
     *
     * @dataProvider fragmentFanOutProvider
     */
    public function testComputesFragmentSpreadOnce(string $query, int $complexity) : void
    {
        $this->assertDocumentValidator($query, 1000, [$this->createFormattedError(1000, $complexity)]);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public function fragmentFanOutProvider() : array
    {
        return [
            'exact' => ['query { ...F12 } ' . self::fragmentFanOut(12, 'QueryRoot', 'human { firstName }'), 33554432],
            'saturates instead of overflowing' => ['query { ...F40 } ' . self::fragmentFanOut(40, 'QueryRoot', 'human { firstName }'), PHP_INT_MAX],
            'skips complexity function above the limit' => ['query { human { dogs { ...F12 } } } ' . self::fragmentFanOut(12, 'Dog', 'name'), 16777217],
            'skips overflowing complexity function' => ['query { human { dogs { ...F40 } } } ' . self::fragmentFanOut(40, 'Dog', 'name'), PHP_INT_MAX],
        ];
    }

    public function testCountsNegativeComplexityAsZero() : void
    {
        $schema = new Schema([
            'query' => new ObjectType([
                'name' => 'Query',
                'fields' => [
                    'credit' => [
                        'type' => Type::string(),
                        'complexity' => static function () : int {
                            return -100;
                        },
                    ],
                    'cost' => Type::string(),
                ],
            ]),
        ]);

        $errors = DocumentValidator::validate($schema, Parser::parse('{ credit a: cost b: cost }'), [new QueryComplexity(1)]);

        self::assertSame([QueryComplexity::maxQueryComplexityErrorMessage(1, 2)], self::messages($errors));
    }

    public function testMultipleOperations() : void
    {
        $query  = 'query A { human { firstName } } query B { human { dogs { name } } } query C { human { firstName dogs { name } } }';
        $schema = QuerySecuritySchema::buildSchema();
        $ast    = Parser::parse($query);

        // When no operation exceeds the limit, getQueryComplexity() returns the complexity of the last operation.
        self::assertSame([], DocumentValidator::validate($schema, $ast, [$this->getRule(100)]));
        self::assertSame(13, self::$rule->getQueryComplexity());

        // Otherwise it returns the complexity of the first operation exceeding the limit, which is the only one reported.
        $errors = DocumentValidator::validate($schema, $ast, [$this->getRule(2)]);
        self::assertSame([QueryComplexity::maxQueryComplexityErrorMessage(2, 12)], self::messages($errors));
        self::assertSame(12, self::$rule->getQueryComplexity());
    }

    public function testAliasesQueries() : void
    {
        $query = 'query MyQuery { thomas: human(name: "Thomas") { firstName } jeremy: human(name: "Jeremy") { firstName } }';

        $this->assertDocumentValidators($query, 4, 5);
    }

    public function testCustomComplexityQueries() : void
    {
        $query = 'query MyQuery { human { dogs { name } } }';

        $this->assertDocumentValidators($query, 12, 13);
    }

    public function testCustomComplexityWithArgsQueries() : void
    {
        $query = 'query MyQuery { human { dogs(name: "Root") { name } } }';

        $this->assertDocumentValidators($query, 3, 4);
    }

    public function testCustomComplexityWithVariablesQueries() : void
    {
        $query = 'query MyQuery($dog: String!) { human { dogs(name: $dog) { name } } }';

        $this->getRule()->setRawVariableValues(['dog' => 'Roots']);

        $this->assertDocumentValidators($query, 3, 4);
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-g978-23cc-2hqm
     */
    public function testCoercesVariablesOfEachOperationSeparately() : void
    {
        $query = 'query A($withDogs: Boolean! = true) { human { dogs(name: "Root") @include(if: $withDogs) { name } } }'
            . ' query B($withDogs: Boolean! = false) { human { firstName @include(if: $withDogs) } }';

        $this->getRule()->setRawVariableValues([]);

        $this->assertDocumentValidators($query, 3, 4);
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-g978-23cc-2hqm
     */
    public function testCoercesVariablesOfEachOperationSeparatelyForComplexityArguments() : void
    {
        $query = 'query A($dogName: String) { human { dogs(name: $dogName) { name } } }'
            . ' query B($dogName: String = "Root") { human { dogs(name: $dogName) { name } } }';

        $this->getRule()->setRawVariableValues([]);

        $this->assertDocumentValidators($query, 12, 13);
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-g978-23cc-2hqm
     */
    public function testCoercesVariablesOfEachOperationSeparatelyInSharedFragments() : void
    {
        $query = 'query B($withDogs: Boolean! = false) { ...F }'
            . ' query A($withDogs: Boolean! = true) { ...F }'
            . ' fragment F on QueryRoot { human { dogs(name: "Root") @include(if: $withDogs) { name } } }';

        $this->getRule()->setRawVariableValues([]);

        $this->assertDocumentValidators($query, 3, 4);
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-7xh5-44rv-4vr4
     */
    public function testExecuteQueryCoercesVariablesOnlyForTheExecutedOperation() : void
    {
        $coercions  = 0;
        $countedInt = new CustomScalarType([
            'name' => 'CountedInt',
            'serialize' => static function ($value) {
                return $value;
            },
            'parseValue' => static function ($value) use (&$coercions) {
                ++$coercions;

                return $value;
            },
            'parseLiteral' => [Type::int(), 'parseLiteral'],
        ]);
        $schema     = new Schema([
            'query' => new ObjectType([
                'name' => 'Query',
                'fields' => [
                    'plain' => [
                        'type' => Type::string(),
                        'args' => ['ids' => Type::listOf($countedInt)],
                    ],
                ],
            ]),
        ]);
        $operations = implode(' ', array_map(static function (int $i) : string {
            return "query q{$i}(\$v: [CountedInt]) { plain(ids: \$v) @include(if: true) }";
        }, range(0, 99)));

        $result = GraphQL::executeQuery(
            $schema,
            $operations,
            null,
            null,
            ['v' => array_fill(0, 100, 1)],
            'q0',
            null,
            [new QueryComplexity(1000000)]
        );

        self::assertSame(['data' => ['plain' => null]], $result->toArray());
        $complexityAndExecutionCoercions = 200;
        self::assertSame($complexityAndExecutionCoercions, $coercions);
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-7xh5-44rv-4vr4
     */
    public function testCoercesVariablesOncePerOperation() : void
    {
        $coercions  = 0;
        $countedInt = new CustomScalarType([
            'name' => 'CountedInt',
            'serialize' => static function ($value) {
                return $value;
            },
            'parseValue' => static function ($value) use (&$coercions) {
                ++$coercions;

                return $value;
            },
            'parseLiteral' => [Type::int(), 'parseLiteral'],
        ]);
        $schema     = new Schema([
            'query' => new ObjectType([
                'name' => 'Query',
                'fields' => [
                    'plain' => [
                        'type' => Type::string(),
                        'args' => ['ids' => Type::listOf($countedInt)],
                        'complexity' => static function () : int {
                            return 1;
                        },
                    ],
                ],
            ]),
        ]);
        $fields     = implode(' ', array_map(static function (int $i) : string {
            return "f{$i}: plain(ids: \$v) @include(if: true)";
        }, range(0, 99)));
        $rule       = new QueryComplexity(1000);
        $rule->setRawVariableValues(['v' => array_fill(0, 100, 1)]);

        $errors = DocumentValidator::validate($schema, Parser::parse("query (\$v: [CountedInt]) { {$fields} }"), [$rule]);

        self::assertSame([], $errors);
        self::assertSame(100, $rule->getQueryComplexity());
        self::assertSame(100, $coercions);
    }

    /**
     * Variable coercion errors are reported like other validation errors, with locations, and no complexity error follows them.
     */
    public function testReportsVariableCoercionErrors() : void
    {
        $rule = $this->getRule(1);
        $rule->setRawVariableValues([]);

        $errors = DocumentValidator::validate(
            QuerySecuritySchema::buildSchema(),
            Parser::parse('query MyQuery($withDogs: Boolean!) { human { dogs(name: "Root") @include(if: $withDogs) { name } } }'),
            [$rule]
        );

        self::assertSame(['Variable "$withDogs" of required type "Boolean!" was not provided.'], self::messages($errors));
        self::assertEquals([new SourceLocation(1, 15)], $errors[0]->getLocations());
        self::assertSame(0, $rule->getQueryComplexity());
    }

    public function testReportsVariableCoercionErrorsOnFieldWhoseChildrenExceedTheLimit() : void
    {
        $rule = $this->getRule(1);
        $rule->setRawVariableValues([]);

        $errors = DocumentValidator::validate(
            QuerySecuritySchema::buildSchema(),
            Parser::parse('query MyQuery($dogName: String!) { human { dogs(name: $dogName) { name master { firstName } } } }'),
            [$rule]
        );

        self::assertSame(['Variable "$dogName" of required type "String!" was not provided.'], self::messages($errors));
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-h682-28vx-h9ff
     */
    public function testAbortsRepeatedFragmentWork() : void
    {
        $operations = implode(' ', array_map(static function (int $i) : string {
            return "query Q{$i} { ...F }";
        }, range(1, 600)));
        $fields     = str_repeat('human { firstName } ', 100);

        $errors = DocumentValidator::validate(
            QuerySecuritySchema::buildSchema(),
            Parser::parse("{$operations} fragment F on QueryRoot { {$fields} }"),
            [$this->getRule(1000000)]
        );

        self::assertSame(['Fragment work limit reached. Validation aborted.'], self::messages($errors));
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-h682-28vx-h9ff
     */
    public function testAbortsRepeatedFragmentDirectiveWork() : void
    {
        $operations = implode(' ', array_map(static function (int $i) : string {
            return "query Q{$i} { ...F }";
        }, range(1, 600)));
        $directives = str_repeat('@include(if: true) ', 100);

        $errors = DocumentValidator::validate(
            QuerySecuritySchema::buildSchema(),
            Parser::parse("{$operations} fragment F on QueryRoot { human {$directives} { firstName } }"),
            [$this->getRule(1000000)]
        );

        self::assertSame(['Fragment work limit reached. Validation aborted.'], self::messages($errors));
    }

    public function testSpendsNoFragmentWorkOutsideFragments() : void
    {
        $errors = DocumentValidator::validate(
            QuerySecuritySchema::buildSchema(),
            Parser::parse('{ a: human { firstName } b: human { firstName } }'),
            [$this->getRule(1000000)],
            null,
            ['maxFragmentWork' => 0]
        );

        self::assertSame([], $errors);
    }

    public function testSpendsNoFragmentWorkOnSelectionsAfterFragment() : void
    {
        $errors = DocumentValidator::validate(
            QuerySecuritySchema::buildSchema(),
            Parser::parse('{ ...F b: human { firstName } } fragment F on QueryRoot { human { firstName } }'),
            [$this->getRule(1000000)],
            null,
            ['maxFragmentWork' => 2]
        );

        self::assertSame([], $errors);
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-h682-28vx-h9ff
     */
    public function testSpendsFragmentWorkPerArgumentValueNode() : void
    {
        $errors = DocumentValidator::validate(
            QuerySecuritySchema::buildSchema(),
            Parser::parse('{ ...F } fragment F on QueryRoot { human(name: ["a", "b", "c"]) { firstName } }'),
            [$this->getRule(1000000)],
            null,
            ['maxFragmentWork' => 5]
        );

        self::assertSame(['Fragment work limit reached. Validation aborted.'], self::messages($errors));
    }

    /**
     * @param Error[] $errors
     *
     * @return string[]
     */
    private static function messages(array $errors) : array
    {
        return array_map(static function (Error $error) : string {
            return $error->getMessage();
        }, $errors);
    }

    /**
     * @param int $maxDepth
     *
     * @return QueryComplexity
     */
    protected function getRule($maxDepth = null)
    {
        if (self::$rule === null) {
            self::$rule = new QueryComplexity($maxDepth);
        } elseif ($maxDepth !== null) {
            self::$rule->setMaxQueryComplexity($maxDepth);
        }

        return self::$rule;
    }

    public function testQueryWithEnabledIncludeDirectives() : void
    {
        $query = 'query MyQuery($withDogs: Boolean!) { human { dogs(name: "Root") @include(if:$withDogs) { name } } }';

        $this->getRule()->setRawVariableValues(['withDogs' => true]);

        $this->assertDocumentValidators($query, 3, 4);
    }

    public function testQueryWithDisabledIncludeDirectives() : void
    {
        $query = 'query MyQuery($withDogs: Boolean!) { human { dogs(name: "Root") @include(if:$withDogs) { name } } }';

        $this->getRule()->setRawVariableValues(['withDogs' => false]);

        $this->assertDocumentValidators($query, 1, 2);
    }

    public function testQueryWithEnabledSkipDirectives() : void
    {
        $query = 'query MyQuery($withoutDogs: Boolean!) { human { dogs(name: "Root") @skip(if:$withoutDogs) { name } } }';

        $this->getRule()->setRawVariableValues(['withoutDogs' => true]);

        $this->assertDocumentValidators($query, 1, 2);
    }

    public function testQueryWithDisabledSkipDirectives() : void
    {
        $query = 'query MyQuery($withoutDogs: Boolean!) { human { dogs(name: "Root") @skip(if:$withoutDogs) { name } } }';

        $this->getRule()->setRawVariableValues(['withoutDogs' => false]);

        $this->assertDocumentValidators($query, 3, 4);
    }

    public function testQueryWithMultipleDirectives() : void
    {
        $query = 'query MyQuery($withDogs: Boolean!, $withoutDogName: Boolean!) { human { dogs(name: "Root") @include(if:$withDogs) { name @skip(if:$withoutDogName) } } }';

        $this->getRule()->setRawVariableValues([
            'withDogs'       => true,
            'withoutDogName' => true,
        ]);

        $this->assertDocumentValidators($query, 2, 3);
    }

    public function testQueryWithCustomDirective() : void
    {
        $query = 'query MyQuery { human { ... on Human { firstName @foo(bar: false) } } }';

        $this->assertDocumentValidators($query, 2, 3);
    }

    public function testQueryWithCustomAndSkipDirective() : void
    {
        $query = 'query MyQuery($withoutDogs: Boolean!) { human { dogs(name: "Root") @skip(if:$withoutDogs) { name @foo(bar: true) } } }';

        $this->getRule()->setRawVariableValues(['withoutDogs' => true]);

        $this->assertDocumentValidators($query, 1, 2);
    }

    public function testComplexityIntrospectionQuery() : void
    {
        $this->assertIntrospectionQuery(181);
    }

    public function testIntrospectionTypeMetaFieldQuery() : void
    {
        $this->assertIntrospectionTypeMetaFieldQuery(2);
    }

    public function testTypeNameMetaFieldQuery() : void
    {
        $this->assertTypeNameMetaFieldQuery(3);
    }

    public function testSkippedWhenThereAreOtherValidationErrors() : void
    {
        $query = 'query MyQuery { human(name: INVALID_VALUE) { dogs {name} } }';

        $reportedError = new Error('OtherValidatorError');
        $otherRule     = new CustomValidationRule(
            'otherRule',
            static function (ValidationContext $context) use ($reportedError) : array {
                return [
                    NodeKind::OPERATION_DEFINITION => [
                        'leave' => static function () use ($context, $reportedError) : void {
                            $context->reportError($reportedError);
                        },
                    ],
                ];
            }
        );

        $errors = DocumentValidator::validate(
            QuerySecuritySchema::buildSchema(),
            Parser::parse($query),
            [$otherRule, $this->getRule(1)]
        );

        self::assertEquals(1, count($errors));
        self::assertSame($reportedError, $errors[0]);
    }

    /**
     * @param int $max
     * @param int $count
     *
     * @return string
     */
    protected function getErrorMessage($max, $count)
    {
        return QueryComplexity::maxQueryComplexityErrorMessage($max, $count);
    }
}
