<?php

declare(strict_types=1);

namespace GraphQL\Tests\Executor;

use GraphQL\Executor\Values;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\NamedTypeNode;
use GraphQL\Language\AST\NameNode;
use GraphQL\Language\AST\NodeList;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\AST\VariableDefinitionNode;
use GraphQL\Language\AST\VariableNode;
use GraphQL\Language\Parser;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use JsonSerializable;
use PHPUnit\Framework\TestCase;
use ReturnTypeWillChange;
use RuntimeException;
use function array_fill;
use function array_map;
use function count;
use function implode;
use function range;
use function sprintf;
use function str_repeat;
use function var_export;
use const PHP_INT_MAX;

class ValuesTest extends TestCase
{
    /** @var Schema */
    private static $schema;

    public function testGetIDVariableValues() : void
    {
        $this->expectInputVariablesMatchOutputVariables(['idInput' => '123456789']);
        self::assertEquals(
            [null, ['idInput' => '123456789']],
            $this->runTestCase(['idInput' => 123456789]),
            'Integer ID was not converted to string'
        );
    }

    private function expectInputVariablesMatchOutputVariables($variables) : void
    {
        self::assertEquals(
            $variables,
            $this->runTestCase($variables)[1],
            'Output variables did not match input variables' . "\n" . var_export($variables, true) . "\n"
        );
    }

    /**
     * @param mixed[] $variables
     *
     * @return mixed[]
     */
    private function runTestCase($variables) : array
    {
        return Values::getVariableValues(self::getSchema(), self::getVariableDefinitionNodes(), $variables);
    }

    private static function getSchema() : Schema
    {
        if (! self::$schema) {
            self::$schema = new Schema([
                'query' => new ObjectType([
                    'name'   => 'Query',
                    'fields' => [
                        'test' => [
                            'type' => Type::boolean(),
                            'args' => [
                                'idInput'     => Type::id(),
                                'boolInput'   => Type::boolean(),
                                'intInput'    => Type::int(),
                                'stringInput' => Type::string(),
                                'floatInput'  => Type::float(),
                            ],
                        ],
                    ],
                ]),
            ]);
        }

        return self::$schema;
    }

    /**
     * @return VariableDefinitionNode[]
     */
    private static function getVariableDefinitionNodes() : array
    {
        $idInputDefinition     = new VariableDefinitionNode([
            'variable' => new VariableNode(['name' => new NameNode(['value' => 'idInput'])]),
            'type'     => new NamedTypeNode(['name' => new NameNode(['value' => 'ID'])]),
        ]);
        $boolInputDefinition   = new VariableDefinitionNode([
            'variable' => new VariableNode(['name' => new NameNode(['value' => 'boolInput'])]),
            'type'     => new NamedTypeNode(['name' => new NameNode(['value' => 'Boolean'])]),
        ]);
        $intInputDefinition    = new VariableDefinitionNode([
            'variable' => new VariableNode(['name' => new NameNode(['value' => 'intInput'])]),
            'type'     => new NamedTypeNode(['name' => new NameNode(['value' => 'Int'])]),
        ]);
        $stringInputDefinition = new VariableDefinitionNode([
            'variable' => new VariableNode(['name' => new NameNode(['value' => 'stringInput'])]),
            'type'     => new NamedTypeNode(['name' => new NameNode(['value' => 'String'])]),
        ]);
        $floatInputDefinition  = new VariableDefinitionNode([
            'variable' => new VariableNode(['name' => new NameNode(['value' => 'floatInput'])]),
            'type'     => new NamedTypeNode(['name' => new NameNode(['value' => 'Float'])]),
        ]);

        return [$idInputDefinition, $boolInputDefinition, $intInputDefinition, $stringInputDefinition, $floatInputDefinition];
    }

    public function testGetBooleanVariableValues() : void
    {
        $this->expectInputVariablesMatchOutputVariables(['boolInput' => true]);
        $this->expectInputVariablesMatchOutputVariables(['boolInput' => false]);
    }

    public function testGetIntVariableValues() : void
    {
        $this->expectInputVariablesMatchOutputVariables(['intInput' => -1]);
        $this->expectInputVariablesMatchOutputVariables(['intInput' => 0]);
        $this->expectInputVariablesMatchOutputVariables(['intInput' => 1]);

        // Test the int size limit
        $this->expectInputVariablesMatchOutputVariables(['intInput' => 2147483647]);
        $this->expectInputVariablesMatchOutputVariables(['intInput' => -2147483648]);
    }

    public function testGetStringVariableValues() : void
    {
        $this->expectInputVariablesMatchOutputVariables(['stringInput' => 'meow']);
        $this->expectInputVariablesMatchOutputVariables(['stringInput' => '']);
        $this->expectInputVariablesMatchOutputVariables(['stringInput' => '1']);
        $this->expectInputVariablesMatchOutputVariables(['stringInput' => '0']);
        $this->expectInputVariablesMatchOutputVariables(['stringInput' => 'false']);
        $this->expectInputVariablesMatchOutputVariables(['stringInput' => '1.2']);
    }

    public function testGetFloatVariableValues() : void
    {
        $this->expectInputVariablesMatchOutputVariables(['floatInput' => 1.2]);
        $this->expectInputVariablesMatchOutputVariables(['floatInput' => 1.0]);
        $this->expectInputVariablesMatchOutputVariables(['floatInput' => 1]);
        $this->expectInputVariablesMatchOutputVariables(['floatInput' => 0]);
        $this->expectInputVariablesMatchOutputVariables(['floatInput' => 1e3]);
    }

    public function testBooleanForIDVariableThrowsError() : void
    {
        $this->expectGraphQLError(['idInput' => true]);
    }

    private function expectGraphQLError($variables) : void
    {
        $result = $this->runTestCase($variables);
        self::assertNotNull($result[0]);
        self::assertGreaterThan(0, count($result[0]));
    }

    public function testFloatForIDVariableThrowsError() : void
    {
        $this->expectGraphQLError(['idInput' => 1.0]);
    }

    /**
     * Helpers for running test cases and making assertions
     */
    public function testStringForBooleanVariableThrowsError() : void
    {
        $this->expectGraphQLError(['boolInput' => 'true']);
    }

    public function testIntForBooleanVariableThrowsError() : void
    {
        $this->expectGraphQLError(['boolInput' => 1]);
    }

    public function testFloatForBooleanVariableThrowsError() : void
    {
        $this->expectGraphQLError(['boolInput' => 1.0]);
    }

    public function testStringForIntVariableThrowsError() : void
    {
        $this->expectGraphQLError(['intInput' => 'true']);
    }

    public function testPositiveBigIntForIntVariableThrowsError() : void
    {
        $this->expectGraphQLError(['intInput' => 2147483648]);
    }

    public function testNegativeBigIntForIntVariableThrowsError() : void
    {
        $this->expectGraphQLError(['intInput' => -2147483649]);
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-xm5x-qq66-pr94
     */
    public function testAbortsCoercionAfterTooManyErrors() : void
    {
        [$errors] = self::coerceIntListVariables(['first' => array_fill(0, 30, 'x'), 'second' => array_fill(0, 30, 'x')]);

        self::assertCount(51, $errors);
        self::assertStringEndsWith('; Expected type Int at value[19]; Int cannot represent non-integer value: x', $errors[49]->getMessage());
        self::assertStringStartsWith('Variable "$second" got invalid value ', $errors[49]->getMessage());
        self::assertSame('Too many errors processing variables, error limit reached. Execution aborted.', $errors[50]->getMessage());
    }

    public function testAbortsAfterTooManyMissingVariables() : void
    {
        $variableDefinitions = implode(' ', array_map(static function (int $number) : string {
            return sprintf('$v%d: Int!', $number);
        }, range(1, 60)));
        $document            = Parser::parse(sprintf('query(%s) { idInput }', $variableDefinitions));

        [$errors] = Values::getVariableValues(self::getSchema(), self::variableDefinitions($document), []);

        self::assertCount(51, $errors);
        self::assertSame('Variable "$v50" of required type "Int!" was not provided.', $errors[49]->getMessage());
        self::assertSame('Too many errors processing variables, error limit reached. Execution aborted.', $errors[50]->getMessage());
    }

    public function testTruncatesLargeInvalidValuesInErrorMessages() : void
    {
        $schema   = new Schema([
            'query' => new ObjectType([
                'name'   => 'Query',
                'fields' => [
                    'test' => [
                        'type' => Type::boolean(),
                        'args' => ['input' => new InputObjectType(['name' => 'TestInput', 'fields' => ['a' => Type::int()]])],
                    ],
                ],
            ]),
        ]);
        $document = Parser::parse('query($input: TestInput) { test(input: $input) }');

        [$errors] = Values::getVariableValues($schema, self::variableDefinitions($document), ['input' => ['unknown' => str_repeat('x', 2000)]]);

        self::assertSame(
            'Variable "$input" got invalid value {"unknown":"' . str_repeat('x', 985) . '...; Field "unknown" is not defined by type TestInput.',
            $errors[0]->getMessage()
        );
    }

    public function testSkipsPrintingVariablesBeyondTheLimit() : void
    {
        $unprintable = new class implements JsonSerializable {
            /**
             * @return mixed
             */
            #[ReturnTypeWillChange]
            public function jsonSerialize()
            {
                throw new RuntimeException('Must not be printed.');
            }
        };

        [$errors] = self::coerceIntListVariables(['first' => array_fill(0, 50, 'x'), 'second' => [$unprintable]]);

        self::assertCount(51, $errors);
        self::assertSame('Too many errors processing variables, error limit reached. Execution aborted.', $errors[50]->getMessage());
    }

    public function testReportsVariablesThatCannotBeEncodedAsJson() : void
    {
        [$errors] = self::coerceIntListVariables(['first' => ["\xff"]]);

        self::assertCount(1, $errors);
        self::assertStringStartsWith('Variable "$first" got invalid value ; Expected type Int at value[0]', $errors[0]->getMessage());
    }

    public function testAbortsAfterTheGivenMaxErrors() : void
    {
        [$errors] = self::coerceIntListVariables(['first' => ['x', 'x']], 1);

        self::assertCount(2, $errors);
        self::assertSame('Too many errors processing variables, error limit reached. Execution aborted.', $errors[1]->getMessage());
    }

    public function testAcceptsTheLargestMaxErrors() : void
    {
        [$errors] = self::coerceIntListVariables(['first' => ['x']], PHP_INT_MAX);

        self::assertCount(1, $errors);
    }

    public function testCoercesValidVariablesWithANegativeMaxErrors() : void
    {
        self::assertSame([null, ['first' => [1]]], self::coerceIntListVariables(['first' => [1]], -1));
    }

    public function testReportsErrorsUpToTheLimitWithoutAborting() : void
    {
        [$errors] = self::coerceIntListVariables(['first' => array_fill(0, 50, 'x')]);

        self::assertCount(50, $errors);
        self::assertStringEndsWith('; Expected type Int at value[49]; Int cannot represent non-integer value: x', $errors[49]->getMessage());
    }

    /**
     * @param array<string, mixed> $variables
     *
     * @return mixed[]
     */
    private static function coerceIntListVariables(array $variables, int $maxErrors = Values::DEFAULT_MAX_ERRORS) : array
    {
        $schema   = new Schema([
            'query' => new ObjectType([
                'name'   => 'Query',
                'fields' => [
                    'test' => [
                        'type' => Type::boolean(),
                        'args' => ['list' => Type::listOf(Type::int())],
                    ],
                ],
            ]),
        ]);
        $document = Parser::parse('query($first: [Int], $second: [Int]) { a: test(list: $first) b: test(list: $second) }');

        return Values::getVariableValues($schema, self::variableDefinitions($document), $variables, $maxErrors);
    }

    /**
     * @return NodeList<VariableDefinitionNode>
     */
    private static function variableDefinitions(DocumentNode $document) : NodeList
    {
        $operation = $document->definitions[0];
        self::assertInstanceOf(OperationDefinitionNode::class, $operation);

        return $operation->variableDefinitions;
    }
}
