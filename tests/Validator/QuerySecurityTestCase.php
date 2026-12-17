<?php

declare(strict_types=1);

namespace GraphQL\Tests\Validator;

use GraphQL\Error\Error;
use GraphQL\Error\FormattedError;
use GraphQL\Language\Parser;
use GraphQL\Type\Introspection;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\QuerySecurityRule;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use function array_map;
use function str_repeat;

abstract class QuerySecurityTestCase extends TestCase
{
    public function testMaxQueryDepthMustBeGreaterOrEqualTo0() : void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('argument must be greater or equal to 0.');

        $this->getRule(-1);
    }

    /**
     * @param int $max
     *
     * @return QuerySecurityRule
     */
    abstract protected function getRule($max);

    protected function assertIntrospectionQuery($maxExpected)
    {
        $query = Introspection::getIntrospectionQuery();

        $this->assertMaxValue($query, $maxExpected);
    }

    protected function assertMaxValue($query, $maxExpected)
    {
        $this->assertDocumentValidator($query, $maxExpected);
        $newMax = $maxExpected - 1;
        if ($newMax === QuerySecurityRule::DISABLED) {
            return;
        }
        $this->assertDocumentValidator($query, $newMax, [$this->createFormattedError($newMax, $maxExpected)]);
    }

    /**
     * @param string     $queryString
     * @param int        $max
     * @param string[][] $expectedErrors
     *
     * @return Error[]
     */
    protected function assertDocumentValidator($queryString, $max, array $expectedErrors = []) : array
    {
        $errors = DocumentValidator::validate(
            QuerySecuritySchema::buildSchema(),
            Parser::parse($queryString),
            [$this->getRule($max)]
        );

        self::assertEquals($expectedErrors, array_map([Error::class, 'formatError'], $errors), $queryString);

        return $errors;
    }

    /**
     * Builds fragments F0 to F{$levels}, where each fragment spreads the previous one 4 times.
     *
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-49ch-qr58-h58v
     */
    protected static function fragmentFanOut(int $levels, string $typeCondition, string $leafSelection) : string
    {
        $fragments = "fragment F0 on {$typeCondition} { {$leafSelection} }\n";
        for ($i = 1; $i <= $levels; ++$i) {
            $fragments .= "fragment F{$i} on {$typeCondition} {" . str_repeat(' ...F' . ($i - 1), 4) . " }\n";
        }

        return $fragments;
    }

    protected function createFormattedError($max, $count, $locations = [])
    {
        return FormattedError::create($this->getErrorMessage($max, $count), $locations);
    }

    /**
     * @param int $max
     * @param int $count
     *
     * @return string
     */
    abstract protected function getErrorMessage($max, $count);

    protected function assertIntrospectionTypeMetaFieldQuery($maxExpected)
    {
        $query = '
          {
            __type(name: "Human") {
              name
            }
          }
        ';

        $this->assertMaxValue($query, $maxExpected);
    }

    protected function assertTypeNameMetaFieldQuery($maxExpected)
    {
        $query = '
          {
            human {
              __typename
              firstName
            }
          }
        ';
        $this->assertMaxValue($query, $maxExpected);
    }
}
