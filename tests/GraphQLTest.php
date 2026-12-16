<?php

declare(strict_types=1);

namespace GraphQL\Tests;

use Closure;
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

        self::assertCount(1, $result->errors);
        self::assertStringEndsWith('Too many errors processing variables, error limit reached. Execution aborted.', $result->errors[0]->getMessage());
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

        self::assertCount(1, $result->errors);
        self::assertStringEndsWith('Too many errors processing variables, error limit reached. Execution aborted.', $result->errors[0]->getMessage());
        self::assertStringNotContainsString('$b', $result->errors[0]->getMessage());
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
