<?php

declare(strict_types=1);

namespace GraphQL\Tests\Validator;

use Exception;
use GraphQL\Error\Error;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Utils\BuildSchema;
use GraphQL\Utils\TypeInfo;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\CustomValidationRule;
use GraphQL\Validator\Rules\NoUndefinedVariables;
use GraphQL\Validator\Rules\NoUnusedFragments;
use GraphQL\Validator\Rules\NoUnusedVariables;
use GraphQL\Validator\Rules\VariablesInAllowedPosition;
use GraphQL\Validator\ValidationAborted;
use GraphQL\Validator\ValidationContext;
use function array_map;
use function implode;
use function range;
use function str_repeat;
use const PHP_INT_MAX;

class ValidationTest extends ValidatorTestCase
{
    private const UNKNOWN_FIELDS_QUERY = '
      {
        firstUnknownField
        secondUnknownField
        thirdUnknownField
      }
    ';

    private const FRAGMENT_CHAIN_LENGTH = 300;

    // Validate: Supports full validation

    /**
     * @see it('validates queries')
     */
    public function testValidatesQueries() : void
    {
        $this->expectPassesCompleteValidation('
          query {
            catOrDog {
              ... on Cat {
                furColor
              }
              ... on Dog {
                isHousetrained
              }
            }
          }
        ');
    }

    /**
     * @see it('detects bad scalar parse')
     */
    public function testDetectsBadScalarParse() : void
    {
        $doc = '
      query {
        invalidArg(arg: "bad value")
      }
        ';

        $expectedError = [
            'message'   => 'Field "invalidArg" argument "arg" requires type Invalid, found "bad value"; Invalid scalar is always invalid: bad value',
            'locations' => [['line' => 3, 'column' => 25]],
        ];

        $this->expectInvalid(
            self::getTestSchema(),
            null,
            $doc,
            [$expectedError]
        );
    }

    public function testPassesValidationWithEmptyRules() : void
    {
        $query = '{invalid}';

        $expectedError = [
            'message'   => 'Cannot query field "invalid" on type "QueryRoot". Did you mean "invalidArg"?',
            'locations' => [['line' => 1, 'column' => 2]],
        ];
        $this->expectFailsCompleteValidation($query, [$expectedError]);
        $this->expectValid(self::getTestSchema(), [], $query);
    }

    // Validate: Limit maximum number of validation errors

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-x56v-c3qc-pvvr
     */
    public function testReturnsAllErrorsWhenMaxErrorsEqualsNumberOfErrors() : void
    {
        self::assertSame(
            [
                'Cannot query field "firstUnknownField" on type "QueryRoot".',
                'Cannot query field "secondUnknownField" on type "QueryRoot".',
                'Cannot query field "thirdUnknownField" on type "QueryRoot".',
            ],
            self::messages(DocumentValidator::validate(self::getTestSchema(), Parser::parse(self::UNKNOWN_FIELDS_QUERY), null, null, ['maxErrors' => 3]))
        );
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-x56v-c3qc-pvvr
     */
    public function testAbortsWhenMaxErrorsIsLessThanNumberOfErrors() : void
    {
        self::assertSame(
            [
                'Cannot query field "firstUnknownField" on type "QueryRoot".',
                'Cannot query field "secondUnknownField" on type "QueryRoot".',
                'Too many validation errors, error limit reached. Validation aborted.',
            ],
            self::messages(DocumentValidator::validate(self::getTestSchema(), Parser::parse(self::UNKNOWN_FIELDS_QUERY), null, null, ['maxErrors' => 2]))
        );
    }

    public function testAbortsAtFirstErrorWhenMaxErrorsIsNegative() : void
    {
        self::assertSame(
            ['Too many validation errors, error limit reached. Validation aborted.'],
            self::messages(DocumentValidator::validate(self::getTestSchema(), Parser::parse(self::UNKNOWN_FIELDS_QUERY), null, null, ['maxErrors' => -1]))
        );
    }

    public function testPassesThroughExceptionsFromRules() : void
    {
        $customRule = new CustomValidationRule('CustomRule', static function () : array {
            return [
                'Field' => static function () : void {
                    throw new Exception('Error from custom rule!');
                },
            ];
        });

        $this->expectExceptionObject(new Exception('Error from custom rule!'));
        DocumentValidator::validate(self::getTestSchema(), Parser::parse(self::UNKNOWN_FIELDS_QUERY), [$customRule], null, ['maxErrors' => 1]);
    }

    public function testAddsAbortErrorOnceWhenRuleSwallowsAbort() : void
    {
        $swallowingRule = new CustomValidationRule('SwallowingRule', static function (ValidationContext $context) : array {
            return [
                'Field' => static function () use ($context) : void {
                    try {
                        $context->reportError(new Error('Field error.'));
                    } catch (ValidationAborted $e) {
                    }
                },
            ];
        });

        self::assertSame(
            ['Field error.', 'Too many validation errors, error limit reached. Validation aborted.'],
            self::messages(DocumentValidator::validate(self::getTestSchema(), Parser::parse(self::UNKNOWN_FIELDS_QUERY), [$swallowingRule], null, ['maxErrors' => 1]))
        );
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-x56v-c3qc-pvvr
     */
    public function testLimitsErrorsToOneHundredByDefault() : void
    {
        $fields = implode(' ', array_map(static function (int $i) : string {
            return 'unknownField' . $i;
        }, range(1, 150)));

        $errors = DocumentValidator::validate(self::getTestSchema(), Parser::parse('{ ' . $fields . ' }'));

        self::assertCount(101, $errors);
        self::assertSame('Too many validation errors, error limit reached. Validation aborted.', $errors[100]->getMessage());
    }

    // Validate: Limit fragment work

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-h682-28vx-h9ff
     */
    public function testAbortsRepeatedFragmentWork() : void
    {
        $errors = DocumentValidator::validate(
            self::getTestSchema(),
            Parser::parse(self::operationsSpreadingDistinctFragmentsAndOneLargeFragment()),
            [new NoUnusedVariables()]
        );

        self::assertSame(['Fragment work limit reached. Validation aborted.'], self::messages($errors));
    }

    public function testRaisesFragmentWorkLimitWithMaxFragmentWork() : void
    {
        $errors = DocumentValidator::validate(
            self::getTestSchema(),
            Parser::parse(self::operationsSpreadingDistinctFragmentsAndOneLargeFragment()),
            [new NoUnusedVariables()],
            null,
            ['maxFragmentWork' => 200000]
        );

        self::assertSame([], $errors);
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-8vf2-xc29-jgjh
     */
    public function testSharesFragmentClosureOfOperationsSpreadingSameFragments() : void
    {
        self::assertSame([], self::validateOperationsSpreadingFragmentChain('s'));
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-8vf2-xc29-jgjh
     */
    public function testAbortsVariableUsagesOfOperationsSpreadingFragmentChain() : void
    {
        self::assertSame(['Fragment work limit reached. Validation aborted.'], self::validateOperationsSpreadingFragmentChain('s(a: $v)'));
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-8vf2-xc29-jgjh
     */
    public function testSpendsFragmentWorkOnCachedFragmentClosureLookups() : void
    {
        $lookupPerOperationRule = new CustomValidationRule('LookupPerOperation', static function (ValidationContext $context) : array {
            return [
                NodeKind::OPERATION_DEFINITION => static function (OperationDefinitionNode $operation) use ($context) : void {
                    $context->getRecursivelyReferencedFragments($operation);
                },
            ];
        });

        $errors = DocumentValidator::validate(
            BuildSchema::build('type Query { s(a: Int): String }'),
            Parser::parse(str_repeat('{ ...F1 } ', self::FRAGMENT_CHAIN_LENGTH) . self::fragmentChain('s'), ['recursionLimit' => PHP_INT_MAX]),
            [$lookupPerOperationRule]
        );

        self::assertSame(['Fragment work limit reached. Validation aborted.'], self::messages($errors));
    }

    public function testPassesWhenFragmentWorkEqualsMaxFragmentWork() : void
    {
        $errors = DocumentValidator::validate(
            BuildSchema::build('type Query { s: String }'),
            Parser::parse('{ ...F } fragment F on Query { s }'),
            [new NoUnusedFragments()],
            null,
            ['maxFragmentWork' => 2]
        );

        self::assertSame([], $errors);
    }

    public function testRejectsErrorsAndWorkAfterAbort() : void
    {
        $schema  = self::getTestSchema();
        $context = new ValidationContext($schema, Parser::parse('{ dog { name } }'), new TypeInfo($schema), ['maxFragmentWork' => 0]);
        try {
            $context->spendFragmentWork(1);
        } catch (ValidationAborted $e) {
        }

        foreach ([
            static function () use ($context) : void {
                $context->reportError(new Error('Field error.'));
            },
            static function () use ($context) : void {
                $context->spendFragmentWork(0);
            },
            static function () use ($context) : void {
                $context->spendFieldComparisonWork(0);
            },
            static function () use ($context) : void {
                $context->countFieldConflict([]);
            },
        ] as $call) {
            try {
                $call();
                self::fail('Expected ValidationAborted');
            } catch (ValidationAborted $e) {
            }
        }

        self::assertSame(['Fragment work limit reached. Validation aborted.'], self::messages($context->getErrors()));
    }

    /**
     * @return string[]
     */
    private static function validateOperationsSpreadingFragmentChain(string $selection) : array
    {
        $errors = DocumentValidator::validate(
            BuildSchema::build('type Query { s(a: Int): String }'),
            Parser::parse(str_repeat('query ($v: Int) { s(a: $v) ...F1 } ', self::FRAGMENT_CHAIN_LENGTH) . self::fragmentChain($selection), ['recursionLimit' => PHP_INT_MAX]),
            [new NoUnusedFragments(), new NoUnusedVariables(), new NoUndefinedVariables(), new VariablesInAllowedPosition()]
        );

        return self::messages($errors);
    }

    private static function fragmentChain(string $selection) : string
    {
        $fragments = [];
        for ($i = 1; $i < self::FRAGMENT_CHAIN_LENGTH; $i++) {
            $fragments[] = "fragment F{$i} on Query { {$selection} ...F" . ($i + 1) . ' }';
        }
        $fragments[] = 'fragment F' . self::FRAGMENT_CHAIN_LENGTH . " on Query { {$selection} }";

        return implode(' ', $fragments);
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
