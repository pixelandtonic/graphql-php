<?php

declare(strict_types=1);

namespace GraphQL\Tests\Executor;

use GraphQL\Error\Error;
use GraphQL\Executor\Complexity;
use GraphQL\Language\Parser;
use GraphQL\Tests\Validator\QuerySecuritySchema;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use PHPUnit\Framework\TestCase;
use function array_fill;
use function array_map;

/**
 * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-7xh5-44rv-4vr4
 */
class ComplexityTest extends TestCase
{
    /**
     * @dataProvider executedOperationProvider
     */
    public function testCalculatesTheExecutedOperation(string $query, ?string $operationName, int $complexity) : void
    {
        $result = Complexity::calculate(QuerySecuritySchema::buildSchema(), Parser::parse($query), null, $operationName);

        self::assertSame([[], $complexity], $result);
    }

    /**
     * @return array<string, array{string, string|null, int}>
     */
    public function executedOperationProvider() : array
    {
        $operations = 'query Small { human { firstName } } query Large { human { dogs { name } } }';

        return [
            'named operation' => [$operations, 'Small', 2],
            'no name with multiple operations' => [$operations, null, 0],
            'unknown name' => [$operations, 'Unknown', 0],
            'no name with one operation' => ['query { human { firstName } }', null, 2],
            'last of duplicate names' => ['query Op { human { firstName } } query Op { human { dogs { name } } }', 'Op', 12],
            'fragment of the executed operation' => ['query Small { human { firstName } } query Large { ...F } fragment F on QueryRoot { human { dogs { name } } }', 'Large', 12],
        ];
    }

    public function testSkipsFieldsExcludedByVariables() : void
    {
        $document = Parser::parse('query ($withDogs: Boolean!) { human { firstName dogs @include(if: $withDogs) { name } } }');

        $result = Complexity::calculate(QuerySecuritySchema::buildSchema(), $document, ['withDogs' => false]);

        self::assertSame([[], 2], $result);
    }

    public function testReturnsVariableCoercionErrors() : void
    {
        $document = Parser::parse('query ($withDogs: Boolean!) { human { dogs @include(if: $withDogs) { name } } }');

        [$errors, $complexity] = Complexity::calculate(QuerySecuritySchema::buildSchema(), $document);

        self::assertSame(['Variable "$withDogs" of required type "Boolean!" was not provided.'], self::messages($errors));
        self::assertSame(0, $complexity);
    }

    public function testReturnsMoreCoercionErrorsThanTheValidationErrorLimit() : void
    {
        $schema   = new Schema([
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
        $document = Parser::parse('query ($v: [Int]) { plain(ids: $v) @include(if: true) }');

        [$errors] = Complexity::calculate($schema, $document, ['v' => array_fill(0, 200, 'x')], null, ['maxQueryComplexity' => 10, 'maxCoercionErrors' => 150]);

        self::assertCount(151, $errors);
        self::assertSame('Too many errors processing variables, error limit reached. Execution aborted.', $errors[150]->getMessage());
    }

    public function testReturnsErrorAboveTheLimit() : void
    {
        $document = Parser::parse('{ human { dogs { name } } }');

        [$errors, $complexity] = Complexity::calculate(QuerySecuritySchema::buildSchema(), $document, null, null, ['maxQueryComplexity' => 11]);

        self::assertSame(['Max query complexity should be 11 but got 12.'], self::messages($errors));
        self::assertSame(12, $complexity);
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
}
