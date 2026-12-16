<?php
namespace GraphQL\Benchmarks;

use GraphQL\Language\Lexer;
use GraphQL\Language\Source;
use GraphQL\Language\Token;
use GraphQL\Type\Introspection;

/**
 * @BeforeMethods({"setUp"})
 * @OutputTimeUnit("milliseconds", precision=3)
 */
class LexerBench
{
    /** @var Source */
    private $introQuery;

    /** @var Source */
    private $longBlockStringQuery;

    /** @var Source */
    private $deeplyIndentedBlockStringQuery;

    public function setUp(): void
    {
        $this->introQuery = new Source(Introspection::getIntrospectionQuery());
        $this->longBlockStringQuery = new Source('{f(a:"""' . str_repeat("\n  é", 1000) . '""")}');
        $this->deeplyIndentedBlockStringQuery = new Source('{f(a:"""' . "\n" . str_repeat(' ', 20000) . 'x""")}');
    }

    /**
     * @Warmup(2)
     * @Revs(100)
     * @Iterations(5)
     */
    public function benchIntrospectionQuery(): void
    {
        $lexer = new Lexer($this->introQuery);

        do {
            $token = $lexer->advance();
        } while (Token::EOF !== $token->kind);
    }

    /**
     * @Warmup(2)
     * @Revs(10)
     * @Iterations(5)
     */
    public function benchLongBlockStringQuery(): void
    {
        $lexer = new Lexer($this->longBlockStringQuery);

        do {
            $token = $lexer->advance();
        } while (Token::EOF !== $token->kind);
    }

    /**
     * @Warmup(2)
     * @Revs(10)
     * @Iterations(5)
     */
    public function benchDeeplyIndentedBlockStringQuery(): void
    {
        $lexer = new Lexer($this->deeplyIndentedBlockStringQuery);

        do {
            $token = $lexer->advance();
        } while (Token::EOF !== $token->kind);
    }
}
