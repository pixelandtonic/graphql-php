<?php

declare(strict_types=1);

namespace GraphQL\Tests\Utils;

use GraphQL\Utils\Utils;
use PHPUnit\Framework\TestCase;

class SuggestionListTest extends TestCase
{
    // DESCRIBE: suggestionList

    /**
     * @see it('Returns results when input is empty')
     */
    public function testResturnsResultsWhenInputIsEmpty() : void
    {
        self::assertEquals(
            Utils::suggestionList('', ['a']),
            ['a']
        );
    }

    /**
     * @see it('Returns empty array when there are no options')
     */
    public function testReturnsEmptyArrayWhenThereAreNoOptions() : void
    {
        self::assertEquals(
            Utils::suggestionList('input', []),
            []
        );
    }

    /**
     * @see it('Returns options sorted based on similarity')
     */
    public function testReturnsOptionsSortedBasedOnSimilarity() : void
    {
        self::assertEquals(
            Utils::suggestionList('abc', ['a', 'ab', 'abc']),
            ['abc', 'ab', 'a']
        );
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-x958-wpc5-3pwf
     */
    public function testSkipsOptionsOfVeryDifferentLength() : void
    {
        self::assertSame([], Utils::suggestionList(str_repeat('a', 100000), ['RED', 'GREEN']));
        self::assertSame(['RED'], Utils::suggestionList('REDD', ['RED', 'GREEN']));
    }
}
