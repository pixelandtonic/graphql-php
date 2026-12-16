<?php

declare(strict_types=1);

namespace GraphQL\Tests\Utils;

use GraphQL\Utils\BlockString;
use PHPUnit\Framework\TestCase;
use function str_repeat;

class BlockStringTest extends TestCase
{
    public function testDedentsMultiByteLines() : void
    {
        self::assertSame(
            "ä\n é\nü",
            BlockString::value("\r\n  ä\r   é\n  ü\n  \n")
        );
    }

    public function testFindsCommonIndentationAcrossLineTerminators() : void
    {
        self::assertSame(
            "a\n b\nc\n  d",
            BlockString::value("a\r\n  b\r c\n   d")
        );
    }

    public function testDedentsBlankLinesShorterThanCommonIndent() : void
    {
        self::assertSame("a\n\nb", BlockString::value("\n    a\n  \n    b\n  "));
    }

    public function testRemovesTrailingEmptyLine() : void
    {
        self::assertSame('a', BlockString::value("\n    a\n"));
    }

    /**
     * Counting the indentation of this line took minutes before it was linear.
     *
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-3q8h-w9h9-m9mh
     */
    public function testDedentsLongIndentation() : void
    {
        self::assertSame("a\nb", BlockString::value("\n" . str_repeat(' ', 200000) . "a\n" . str_repeat(' ', 200000) . 'b'));
    }
}
