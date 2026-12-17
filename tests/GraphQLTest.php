<?php

declare(strict_types=1);

namespace GraphQL\Tests;

use Closure;
use GraphQL\Error\Error;
use GraphQL\Error\InvariantViolation;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Executor\Executor;
use GraphQL\Executor\Promise\Adapter\SyncPromiseAdapter;
use GraphQL\Executor\Promise\Promise;
use GraphQL\Executor\Promise\PromiseAdapter;
use GraphQL\GraphQL;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\Parser;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\QueryComplexity;
use PHPUnit\Framework\TestCase;
use function array_fill;
use function array_map;
use function array_merge;
use function func_get_args;
use function sprintf;

class GraphQLTest extends TestCase
{
    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-xm5x-qq66-pr94
     */
    public function testExecuteQueryPassesMaxCoercionErrors() : void
    {
        $schema = new Schema([
            'query' => new ObjectType([
                'name'   => 'Query',
                'fields' => [
                    'test' => [
                        'type' => Type::string(),
                        'args' => ['arg' => Type::int()],
                    ],
                ],
            ]),
        ]);

        $result = GraphQL::executeQuery(
            $schema,
            'query($a: Int!, $b: Int!) { a: test(arg: $a) b: test(arg: $b) }',
            null,
            null,
            null,
            null,
            null,
            null,
            ['maxCoercionErrors' => 1]
        );

        self::assertCount(2, $result->errors);
        self::assertSame('Too many errors processing variables, error limit reached. Execution aborted.', $result->errors[1]->getMessage());
    }

    public function testExecuteQueryKeepsTheQueryComplexityCoercionLimit() : void
    {
        $schema = new Schema([
            'query' => new ObjectType([
                'name'   => 'Query',
                'fields' => ['test' => Type::string()],
            ]),
        ]);
        $rule   = new QueryComplexity(100);
        $rule->setMaxCoercionErrors(7);

        GraphQL::executeQuery($schema, '{ test }', null, null, null, null, null, [$rule]);
        self::assertSame(7, $rule->getMaxCoercionErrors());

        GraphQL::executeQuery($schema, '{ test }', null, null, null, null, null, [$rule], ['maxCoercionErrors' => 1]);
        self::assertSame(7, $rule->getMaxCoercionErrors());
    }

    public function testExecuteQueryRestoresTheLimitOfARuleListedTwice() : void
    {
        $schema = new Schema([
            'query' => new ObjectType([
                'name'   => 'Query',
                'fields' => ['test' => Type::string()],
            ]),
        ]);
        $rule   = new QueryComplexity(100);
        $rule->setMaxCoercionErrors(7);

        GraphQL::executeQuery($schema, '{ test }', null, null, null, null, null, [$rule, $rule], ['maxCoercionErrors' => 1]);
        self::assertSame(7, $rule->getMaxCoercionErrors());
    }

    public function testExecuteQueryPassesMaxCoercionErrorsToGlobalQueryComplexitySubclasses() : void
    {
        $schema = new Schema([
            'query' => new ObjectType([
                'name'   => 'Query',
                'fields' => [
                    'test' => [
                        'type'       => Type::string(),
                        'args'       => ['arg' => Type::int()],
                        'complexity' => static function () : int {
                            return 1;
                        },
                    ],
                ],
            ]),
        ]);
        $rule   = new class(100) extends QueryComplexity {
        };
        DocumentValidator::addRule($rule);

        try {
            $result = GraphQL::executeQuery(
                $schema,
                'query($a: Int!, $b: Int!) { a: test(arg: $a) b: test(arg: $b) }',
                null,
                null,
                ['a' => 'x', 'b' => 'y'],
                null,
                null,
                null,
                ['maxCoercionErrors' => 1]
            );
        } finally {
            Closure::bind(static function (string $name) : void {
                unset(DocumentValidator::$rules[$name]);
            }, null, DocumentValidator::class)($rule->getName());
        }

        self::assertCount(2, $result->errors);
        self::assertStringContainsString('$a', $result->errors[0]->getMessage());
        self::assertSame('Too many errors processing variables, error limit reached. Execution aborted.', $result->errors[1]->getMessage());
    }

    public function testExecuteQueryPassesMaxCoercionErrorsToQueryComplexity() : void
    {
        $schema = new Schema([
            'query' => new ObjectType([
                'name'   => 'Query',
                'fields' => [
                    'test' => [
                        'type' => Type::string(),
                        'args' => ['arg' => Type::int()],
                        'complexity' => static function () : int {
                            return 1;
                        },
                    ],
                ],
            ]),
        ]);

        $result = GraphQL::executeQuery(
            $schema,
            'query($a: Int!, $b: Int!) { a: test(arg: $a) b: test(arg: $b) }',
            null,
            null,
            ['a' => 'x', 'b' => 'y'],
            null,
            null,
            [new QueryComplexity(100)],
            ['maxCoercionErrors' => 1]
        );

        self::assertCount(2, $result->errors);
        self::assertStringContainsString('$a', $result->errors[0]->getMessage());
        self::assertSame('Too many errors processing variables, error limit reached. Execution aborted.', $result->errors[1]->getMessage());
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-7xh5-44rv-4vr4
     */
    public function testExecuteQueryLimitsComplexityOfTheExecutedOperationWithRule() : void
    {
        $rule = new QueryComplexity(10);

        $result = GraphQL::executeQuery(
            self::complexitySchema(),
            'query Cheap { cheap } query Expensive { expensive }',
            null,
            null,
            null,
            'Cheap',
            null,
            [$rule]
        );

        self::assertSame(['data' => ['cheap' => null]], $result->toArray());
        self::assertSame(1, $rule->getQueryComplexity());
    }

    public function testExecuteQueryRejectsComplexityAboveRuleLimit() : void
    {
        $rule = new QueryComplexity(10);

        $result = GraphQL::executeQuery(
            self::complexitySchema(),
            'query Cheap { cheap } query Expensive { expensive }',
            null,
            null,
            null,
            'Expensive',
            null,
            [$rule]
        );

        self::assertSame(['Max query complexity should be 10 but got 100.'], self::messages($result->errors));
        self::assertSame(100, $rule->getQueryComplexity());
    }

    /**
     * @param array<string, mixed> $expected
     *
     * @dataProvider maxQueryComplexityProvider
     */
    public function testExecuteQueryLimitsComplexityWithExecutionOption(string $operationName, array $expected) : void
    {
        $result = GraphQL::executeQuery(
            self::complexitySchema(),
            'query Cheap { cheap } query Expensive { expensive }',
            null,
            null,
            null,
            $operationName,
            null,
            null,
            ['maxQueryComplexity' => 10]
        );

        self::assertSame($expected, $result->toArray());
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public function maxQueryComplexityProvider() : array
    {
        return [
            'below the limit' => ['Cheap', ['data' => ['cheap' => null]]],
            'above the limit' => ['Expensive', ['errors' => [['message' => 'Max query complexity should be 10 but got 100.', 'extensions' => ['category' => 'graphql']]]]],
        ];
    }

    public function testExecuteQueryKeepsTheCoercionLimitOfARuleTakenOutOfValidation() : void
    {
        $schema = new Schema([
            'query' => new ObjectType([
                'name' => 'Query',
                'fields' => [
                    'plain' => [
                        'type' => Type::string(),
                        'args' => ['ids' => Type::listOf(Type::int())],
                    ],
                ],
            ]),
        ]);
        $rule   = new QueryComplexity(10);
        $rule->setMaxCoercionErrors(150);

        $result = GraphQL::executeQuery($schema, 'query ($v: [Int]) { plain(ids: $v) @include(if: true) }', null, null, ['v' => array_fill(0, 200, 'x')], null, null, [$rule]);

        self::assertCount(151, $result->errors);
        self::assertSame('Too many errors processing variables, error limit reached. Execution aborted.', $result->errors[150]->getMessage());
    }

    public function testExecuteQueryRejectsComplexityLimitInRuleAndOption() : void
    {
        $this->expectException(InvariantViolation::class);
        $this->expectExceptionMessage('Limit query complexity either with the maxQueryComplexity execution option or with the QueryComplexity validation rule, not both.');

        GraphQL::executeQuery(
            self::complexitySchema(),
            '{ cheap }',
            null,
            null,
            null,
            null,
            null,
            [new QueryComplexity(10)],
            ['maxQueryComplexity' => 10]
        );
    }

    public function testExecuteQueryRejectsComplexityLimitInRuleSubclassAndOption() : void
    {
        $this->expectException(InvariantViolation::class);

        GraphQL::executeQuery(
            self::complexitySchema(),
            '{ cheap }',
            null,
            null,
            null,
            null,
            null,
            [new class(10) extends QueryComplexity {
            },
            ],
            ['maxQueryComplexity' => 10]
        );
    }

    public function testExecuteQueryEnforcesStrictestRuleLimit() : void
    {
        $result = GraphQL::executeQuery(
            self::complexitySchema(),
            '{ expensive }',
            null,
            null,
            null,
            null,
            null,
            [new QueryComplexity(1000), new QueryComplexity(10)]
        );

        self::assertSame(['Max query complexity should be 10 but got 100.'], self::messages($result->errors));
    }

    public function testExecuteQueryResetsRuleComplexityOnValidationError() : void
    {
        $rule  = new QueryComplexity(1000);
        $rules = array_merge(GraphQL::getStandardValidationRules(), [$rule]);
        GraphQL::executeQuery(self::complexitySchema(), '{ expensive }', null, null, null, null, null, $rules);
        self::assertSame(100, $rule->getQueryComplexity());

        GraphQL::executeQuery(self::complexitySchema(), '{ unknown }', null, null, null, null, null, $rules);

        self::assertSame(0, $rule->getQueryComplexity());
    }

    public function testExecuteQueryLimitsComplexityWithGlobalRule() : void
    {
        $defaultRule = DocumentValidator::getRule(QueryComplexity::class);
        self::assertInstanceOf(QueryComplexity::class, $defaultRule, 'registered by default');
        $rule = new QueryComplexity(10);
        DocumentValidator::addRule($rule);
        try {
            $result = GraphQL::executeQuery(self::complexitySchema(), 'query Cheap { cheap } query Expensive { expensive }', null, null, null, 'Cheap');
        } finally {
            DocumentValidator::addRule($defaultRule);
        }

        self::assertSame(['data' => ['cheap' => null]], $result->toArray());
        self::assertSame(1, $rule->getQueryComplexity());
    }

    public function testExecuteQueryKeepsQueryComplexitySubclassInValidation() : void
    {
        $rule = new class(10) extends QueryComplexity {
            public static function maxQueryComplexityErrorMessage($max, $count)
            {
                return 'custom';
            }
        };

        $result = GraphQL::executeQuery(self::complexitySchema(), 'query ($arg: Int) { expensive @include(if: true) }', null, null, ['arg' => 1], null, null, [$rule]);

        self::assertSame(['custom'], self::messages($result->errors));
    }

    private static function complexitySchema() : Schema
    {
        return new Schema([
            'query' => new ObjectType([
                'name' => 'Query',
                'fields' => [
                    'cheap' => Type::string(),
                    'expensive' => [
                        'type' => Type::string(),
                        'complexity' => static function () : int {
                            return 100;
                        },
                    ],
                ],
            ]),
        ]);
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

    public function testPromiseToExecute() : void
    {
        $promiseAdapter = new SyncPromiseAdapter();
        $schema         = new Schema(
            [
                'query' => new ObjectType(
                    [
                        'name' => 'Query',
                        'fields' => [
                            'sayHi' => [
                                'type' => Type::nonNull(Type::string()),
                                'args' => [
                                    'name' => [
                                        'type' => Type::nonNull(Type::string()),
                                    ],
                                ],
                                'resolve' => static function ($rootValue, $args) use ($promiseAdapter) : Promise {
                                    return $promiseAdapter->createFulfilled(sprintf('Hi %s!', $args['name']));
                                },
                            ],
                        ],
                    ]
                ),
            ]
        );

        $promise = GraphQL::promiseToExecute($promiseAdapter, $schema, '{ sayHi(name: "John") }');
        $result  = $promiseAdapter->wait($promise);
        self::assertSame(['data' => ['sayHi' => 'Hi John!']], $result->toArray());
    }

    /**
     * Subclasses written for 14.x override these methods without the execution options parameter.
     */
    public function testSubclassesCanOverrideEntryPointsWith14xSignatures() : void
    {
        $graphQL = new class extends GraphQL {
            public static function executeQuery(
                Schema $schema,
                $source,
                $rootValue = null,
                $contextValue = null,
                $variableValues = null,
                ?string $operationName = null,
                ?callable $fieldResolver = null,
                ?array $validationRules = null
            ) : ExecutionResult {
                return parent::executeQuery(...func_get_args());
            }

            public static function promiseToExecute(
                PromiseAdapter $promiseAdapter,
                Schema $schema,
                $source,
                $rootValue = null,
                $context = null,
                $variableValues = null,
                ?string $operationName = null,
                ?callable $fieldResolver = null,
                ?array $validationRules = null
            ) : Promise {
                return parent::promiseToExecute(...func_get_args());
            }
        };
        $executor = new class extends Executor {
            public static function execute(
                Schema $schema,
                DocumentNode $documentNode,
                $rootValue = null,
                $contextValue = null,
                $variableValues = null,
                $operationName = null,
                ?callable $fieldResolver = null
            ) {
                return parent::execute(...func_get_args());
            }

            public static function promiseToExecute(
                PromiseAdapter $promiseAdapter,
                Schema $schema,
                DocumentNode $documentNode,
                $rootValue = null,
                $contextValue = null,
                $variableValues = null,
                $operationName = null,
                ?callable $fieldResolver = null
            ) {
                return parent::promiseToExecute(...func_get_args());
            }
        };

        $schema = new Schema([
            'query' => new ObjectType([
                'name'   => 'Query',
                'fields' => ['test' => ['type' => Type::string(), 'resolve' => static function () : string {
                    return 'ok';
                },
                ],
                ],
            ]),
        ]);

        self::assertSame(['data' => ['test' => 'ok']], $graphQL::executeQuery($schema, '{ test }')->toArray());
        self::assertSame(['data' => ['test' => 'ok']], $executor::execute($schema, Parser::parse('{ test }'))->toArray());
    }
}
