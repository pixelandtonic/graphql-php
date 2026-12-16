<?php

declare(strict_types=1);

namespace GraphQL\Tests\Validator;

use GraphQL\Error\FormattedError;
use GraphQL\Language\Parser;
use GraphQL\Language\SourceLocation;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\NoFragmentCycles;
use function implode;
use function str_repeat;
use const PHP_INT_MAX;

class NoFragmentCyclesTest extends ValidatorTestCase
{
    private const FRAGMENT_WITH_THREE_SPREADS = 'fragment F on Dog { ...A ...B ...C } fragment A on Dog { name } fragment B on Dog { name } fragment C on Dog { name }';

    // Validate: No circular fragment spreads

    /**
     * @see it('single reference is valid')
     */
    public function testSingleReferenceIsValid() : void
    {
        $this->expectPassesRule(
            new NoFragmentCycles(),
            '
      fragment fragA on Dog { ...fragB }
      fragment fragB on Dog { name }
        '
        );
    }

    /**
     * @see it('spreading twice is not circular')
     */
    public function testSpreadingTwiceIsNotCircular() : void
    {
        $this->expectPassesRule(
            new NoFragmentCycles(),
            '
      fragment fragA on Dog { ...fragB, ...fragB }
      fragment fragB on Dog { name }
        '
        );
    }

    /**
     * @see it('spreading twice indirectly is not circular')
     */
    public function testSpreadingTwiceIndirectlyIsNotCircular() : void
    {
        $this->expectPassesRule(
            new NoFragmentCycles(),
            '
      fragment fragA on Dog { ...fragB, ...fragC }
      fragment fragB on Dog { ...fragC }
      fragment fragC on Dog { name }
        '
        );
    }

    /**
     * @see it('double spread within abstract types')
     */
    public function testDoubleSpreadWithinAbstractTypes() : void
    {
        $this->expectPassesRule(
            new NoFragmentCycles(),
            '
      fragment nameFragment on Pet {
        ... on Dog { name }
        ... on Cat { name }
      }

      fragment spreadsInAnon on Pet {
        ... on Dog { ...nameFragment }
        ... on Cat { ...nameFragment }
      }
        '
        );
    }

    /**
     * @see it('does not false positive on unknown fragment')
     */
    public function testDoesNotFalsePositiveOnUnknownFragment() : void
    {
        $this->expectPassesRule(
            new NoFragmentCycles(),
            '
      fragment nameFragment on Pet {
        ...UnknownFragment
      }
        '
        );
    }

    /**
     * @see it('spreading recursively within field fails')
     */
    public function testSpreadingRecursivelyWithinFieldFails() : void
    {
        $this->expectFailsRule(
            new NoFragmentCycles(),
            '
      fragment fragA on Human { relatives { ...fragA } },
        ',
            [
                $this->cycleError('fragA', [], 2, 45),
            ]
        );
    }

    private function cycleError($fargment, $spreadNames, $line, $column)
    {
        return FormattedError::create(
            NoFragmentCycles::cycleErrorMessage($fargment, $spreadNames),
            [new SourceLocation($line, $column)]
        );
    }

    /**
     * @see it('no spreading itself directly')
     */
    public function testNoSpreadingItselfDirectly() : void
    {
        $this->expectFailsRule(
            new NoFragmentCycles(),
            '
      fragment fragA on Dog { ...fragA }
        ',
            [
                $this->cycleError('fragA', [], 2, 31),
            ]
        );
    }

    /**
     * @see it('no spreading itself directly within inline fragment')
     */
    public function testNoSpreadingItselfDirectlyWithinInlineFragment() : void
    {
        $this->expectFailsRule(
            new NoFragmentCycles(),
            '
      fragment fragA on Pet {
        ... on Dog {
          ...fragA
        }
      }
        ',
            [
                $this->cycleError('fragA', [], 4, 11),
            ]
        );
    }

    /**
     * @see it('no spreading itself indirectly')
     */
    public function testNoSpreadingItselfIndirectly() : void
    {
        $this->expectFailsRule(
            new NoFragmentCycles(),
            '
      fragment fragA on Dog { ...fragB }
      fragment fragB on Dog { ...fragA }
        ',
            [
                FormattedError::create(
                    NoFragmentCycles::cycleErrorMessage('fragA', ['fragB']),
                    [new SourceLocation(2, 31), new SourceLocation(3, 31)]
                ),
            ]
        );
    }

    /**
     * @see it('no spreading itself indirectly reports opposite order')
     */
    public function testNoSpreadingItselfIndirectlyReportsOppositeOrder() : void
    {
        $this->expectFailsRule(
            new NoFragmentCycles(),
            '
      fragment fragB on Dog { ...fragA }
      fragment fragA on Dog { ...fragB }
        ',
            [
                FormattedError::create(
                    NoFragmentCycles::cycleErrorMessage('fragB', ['fragA']),
                    [new SourceLocation(2, 31), new SourceLocation(3, 31)]
                ),
            ]
        );
    }

    /**
     * @see it('no spreading itself indirectly within inline fragment')
     */
    public function testNoSpreadingItselfIndirectlyWithinInlineFragment() : void
    {
        $this->expectFailsRule(
            new NoFragmentCycles(),
            '
      fragment fragA on Pet {
        ... on Dog {
          ...fragB
        }
      }
      fragment fragB on Pet {
        ... on Dog {
          ...fragA
        }
      }
        ',
            [
                FormattedError::create(
                    NoFragmentCycles::cycleErrorMessage('fragA', ['fragB']),
                    [new SourceLocation(4, 11), new SourceLocation(9, 11)]
                ),
            ]
        );
    }

    /**
     * @see it('no spreading itself deeply')
     */
    public function testNoSpreadingItselfDeeply() : void
    {
        $this->expectFailsRule(
            new NoFragmentCycles(),
            '
      fragment fragA on Dog { ...fragB }
      fragment fragB on Dog { ...fragC }
      fragment fragC on Dog { ...fragO }
      fragment fragX on Dog { ...fragY }
      fragment fragY on Dog { ...fragZ }
      fragment fragZ on Dog { ...fragO }
      fragment fragO on Dog { ...fragP }
      fragment fragP on Dog { ...fragA, ...fragX }
    ',
            [
                FormattedError::create(
                    NoFragmentCycles::cycleErrorMessage('fragA', ['fragB', 'fragC', 'fragO', 'fragP']),
                    [
                        new SourceLocation(2, 31),
                        new SourceLocation(3, 31),
                        new SourceLocation(4, 31),
                        new SourceLocation(8, 31),
                        new SourceLocation(9, 31),
                    ]
                ),
                FormattedError::create(
                    NoFragmentCycles::cycleErrorMessage('fragO', ['fragP', 'fragX', 'fragY', 'fragZ']),
                    [
                        new SourceLocation(8, 31),
                        new SourceLocation(9, 41),
                        new SourceLocation(5, 31),
                        new SourceLocation(6, 31),
                        new SourceLocation(7, 31),
                    ]
                ),
            ]
        );
    }

    /**
     * @see it('no spreading itself deeply two paths')
     */
    public function testNoSpreadingItselfDeeplyTwoPaths() : void
    {
        $this->expectFailsRule(
            new NoFragmentCycles(),
            '
      fragment fragA on Dog { ...fragB, ...fragC }
      fragment fragB on Dog { ...fragA }
      fragment fragC on Dog { ...fragA }
        ',
            [
                FormattedError::create(
                    NoFragmentCycles::cycleErrorMessage('fragA', ['fragB']),
                    [new SourceLocation(2, 31), new SourceLocation(3, 31)]
                ),
                FormattedError::create(
                    NoFragmentCycles::cycleErrorMessage('fragA', ['fragC']),
                    [new SourceLocation(2, 41), new SourceLocation(4, 31)]
                ),
            ]
        );
    }

    /**
     * @see it('no spreading itself deeply two paths -- alt traverse order')
     */
    public function testNoSpreadingItselfDeeplyTwoPathsTraverseOrder() : void
    {
        $this->expectFailsRule(
            new NoFragmentCycles(),
            '
      fragment fragA on Dog { ...fragC }
      fragment fragB on Dog { ...fragC }
      fragment fragC on Dog { ...fragA, ...fragB }
    ',
            [
                FormattedError::create(
                    NoFragmentCycles::cycleErrorMessage('fragA', ['fragC']),
                    [new SourceLocation(2, 31), new SourceLocation(4, 31)]
                ),
                FormattedError::create(
                    NoFragmentCycles::cycleErrorMessage('fragC', ['fragB']),
                    [new SourceLocation(4, 41), new SourceLocation(3, 31)]
                ),
            ]
        );
    }

    /**
     * @see it('no spreading itself deeply and immediately')
     */
    public function testNoSpreadingItselfDeeplyAndImmediately() : void
    {
        $this->expectFailsRule(
            new NoFragmentCycles(),
            '
      fragment fragA on Dog { ...fragB }
      fragment fragB on Dog { ...fragB, ...fragC }
      fragment fragC on Dog { ...fragA, ...fragB }
    ',
            [
                FormattedError::create(
                    NoFragmentCycles::cycleErrorMessage('fragB', []),
                    [new SourceLocation(3, 31)]
                ),
                FormattedError::create(
                    NoFragmentCycles::cycleErrorMessage('fragA', ['fragB', 'fragC']),
                    [
                        new SourceLocation(2, 31),
                        new SourceLocation(3, 41),
                        new SourceLocation(4, 31),
                    ]
                ),
                FormattedError::create(
                    NoFragmentCycles::cycleErrorMessage('fragB', ['fragC']),
                    [new SourceLocation(3, 41), new SourceLocation(4, 41)]
                ),
            ]
        );
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-5g6h-mm4j-65qm
     */
    public function testAllowsDeepChainsOfFragmentSpreads() : void
    {
        // PHP 7.1 crashes parsing much longer documents.
        $fragments = [];
        for ($i = 0; $i < 5000; $i++) {
            $fragments[] = "fragment P{$i} on Dog { ...P" . ($i + 1) . ' }';
        }

        $errors = DocumentValidator::validate(
            self::getTestSchema(),
            Parser::parse(implode(' ', $fragments) . ' fragment P5000 on Dog { name } { dog { ...P0 } }', ['noLocation' => true, 'recursionLimit' => PHP_INT_MAX]),
            [new NoFragmentCycles()]
        );

        self::assertSame([], $errors);
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-p6cx-pg5p-h3wc
     */
    public function testAbortsLongFragmentCyclesOverFragmentWorkLimit() : void
    {
        $fragments = [];
        for ($i = 0; $i < 10000; $i++) {
            $fragments[] = "fragment P{$i} on Dog { ...P" . ($i + 1) . ($i >= 9900 ? ' ...P0' : '') . ' }';
        }

        $errors = DocumentValidator::validate(
            self::getTestSchema(),
            Parser::parse(implode(' ', $fragments) . ' fragment P10000 on Dog { name }', ['recursionLimit' => PHP_INT_MAX]),
            [new NoFragmentCycles()]
        );

        self::assertCount(4, $errors);
        self::assertSame('Fragment work limit reached. Validation aborted.', $errors[3]->getMessage());
    }

    public function testPassesWhenFragmentSpreadsEqualMaxFragmentWork() : void
    {
        $errors = DocumentValidator::validate(
            self::getTestSchema(),
            Parser::parse(self::FRAGMENT_WITH_THREE_SPREADS),
            [new NoFragmentCycles()],
            null,
            ['maxFragmentWork' => 3]
        );

        self::assertSame([], $errors);
    }

    public function testAbortsWhenFragmentSpreadsExceedMaxFragmentWork() : void
    {
        $errors = DocumentValidator::validate(
            self::getTestSchema(),
            Parser::parse(self::FRAGMENT_WITH_THREE_SPREADS),
            [new NoFragmentCycles()],
            null,
            ['maxFragmentWork' => 2]
        );

        self::assertCount(1, $errors);
        self::assertSame('Fragment work limit reached. Validation aborted.', $errors[0]->getMessage());
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-p6cx-pg5p-h3wc
     */
    public function testAbbreviatesLongNameOfSelfSpreadFragment() : void
    {
        $name = str_repeat('F', 1001);

        $errors = DocumentValidator::validate(
            self::getTestSchema(),
            Parser::parse("fragment {$name} on Dog { ...{$name} }"),
            [new NoFragmentCycles()]
        );

        self::assertCount(1, $errors);
        self::assertSame('Cannot spread fragment "' . str_repeat('F', 1000) . '..." within itself.', $errors[0]->getMessage());
    }

    public function testKeepsCycleErrorsOfShortFragmentNames() : void
    {
        self::assertSame(
            'Cannot spread fragment "A" within itself via B, C.',
            NoFragmentCycles::cycleErrorMessage('A', ['B', 'C'])
        );
    }

    public function testClearsSpreadPathWhenValidationAborts() : void
    {
        $rule      = new NoFragmentCycles();
        $fragments = [];
        for ($i = 0; $i < 100; $i++) {
            $fragments[] = "fragment P{$i} on Dog { ...P" . ($i + 1) . ' }';
        }

        DocumentValidator::validate(
            self::getTestSchema(),
            Parser::parse(implode(' ', $fragments) . ' fragment P100 on Dog { name }'),
            [$rule],
            null,
            ['maxFragmentWork' => 50]
        );

        self::assertSame([], $rule->spreadPath);
    }
}
