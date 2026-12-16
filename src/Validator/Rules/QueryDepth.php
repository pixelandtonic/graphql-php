<?php

declare(strict_types=1);

namespace GraphQL\Validator\Rules;

use GraphQL\Error\Error;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\FragmentDefinitionNode;
use GraphQL\Language\AST\FragmentSpreadNode;
use GraphQL\Language\AST\InlineFragmentNode;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\AST\SelectionSetNode;
use GraphQL\Validator\ValidationContext;
use function max;
use function sprintf;
use const PHP_INT_MAX;

class QueryDepth extends QuerySecurityRule
{
    private const NO_NESTED_SELECTION = -1;

    /** @var int */
    private $maxQueryDepth;

    /** @var array<string, bool> Names of the fragments being computed, to detect cycles */
    private $calculatedFragments = [];

    /** @var array<string, array{int, bool}> Max depth of fragments relative to their spread, and whether they reach a cycle */
    private $fragmentDepths = [];

    /** @var bool */
    private $fragmentCycleFound = false;

    public function __construct($maxQueryDepth)
    {
        $this->setMaxQueryDepth($maxQueryDepth);
    }

    public function getVisitor(ValidationContext $context)
    {
        $this->calculatedFragments = [];
        $this->fragmentDepths      = [];
        $this->fragmentCycleFound  = false;

        return $this->invokeIfNeeded(
            $context,
            [
                NodeKind::OPERATION_DEFINITION => [
                    'leave' => function (OperationDefinitionNode $operationDefinition) use ($context) : void {
                        $maxDepth = $this->fieldDepth($operationDefinition);
                        // A fragment cycle is infinitely deep. NoFragmentCycles reports it, unless that rule does not run.
                        $cycleFound               = $this->fragmentCycleFound;
                        $this->fragmentCycleFound = false;
                        if ($cycleFound) {
                            $maxQueryDepth = $this->getMaxQueryDepth();
                            $maxDepth      = max($maxDepth, $maxQueryDepth === PHP_INT_MAX ? PHP_INT_MAX : $maxQueryDepth + 1);
                        } elseif ($maxDepth <= $this->getMaxQueryDepth()) {
                            return;
                        }

                        $context->reportError(
                            new Error(self::maxQueryDepthErrorMessage($this->getMaxQueryDepth(), $maxDepth))
                        );
                    },
                ],
            ]
        );
    }

    private function fieldDepth($node, $depth = 0, $maxDepth = 0)
    {
        if (isset($node->selectionSet) && $node->selectionSet instanceof SelectionSetNode) {
            foreach ($node->selectionSet->selections as $childNode) {
                $maxDepth = $this->nodeDepth($childNode, $depth, $maxDepth);
            }
        }

        return $maxDepth;
    }

    private function nodeDepth(Node $node, $depth = 0, $maxDepth = 0)
    {
        switch (true) {
            case $node instanceof FieldNode:
                // node has children?
                if ($node->selectionSet !== null) {
                    // update maxDepth if needed
                    if ($depth > $maxDepth) {
                        $maxDepth = $depth;
                    }
                    $maxDepth = $this->fieldDepth($node, $depth + 1, $maxDepth);
                }
                break;

            case $node instanceof InlineFragmentNode:
                // node has children?
                if ($node->selectionSet !== null) {
                    $maxDepth = $this->fieldDepth($node, $depth, $maxDepth);
                }
                break;

            case $node instanceof FragmentSpreadNode:
                $fragment = $this->getFragment($node);

                if ($fragment !== null) {
                    $maxDepth = max($maxDepth, $depth + $this->fragmentDepth($fragment));
                }
                break;
        }

        return $maxDepth;
    }

    /**
     * Computes the depth of each fragment once per document, so nested spreads cost linear instead of exponential time.
     */
    private function fragmentDepth(FragmentDefinitionNode $fragment) : int
    {
        $name = $fragment->name->value;
        if (isset($this->calculatedFragments[$name])) {
            $this->fragmentCycleFound = true;

            return self::NO_NESTED_SELECTION;
        }

        if (isset($this->fragmentDepths[$name])) {
            [$fragmentDepth, $reachesCycle] = $this->fragmentDepths[$name];
            $this->fragmentCycleFound       = $this->fragmentCycleFound || $reachesCycle;

            return $fragmentDepth;
        }

        $outerCycleFound          = $this->fragmentCycleFound;
        $this->fragmentCycleFound = false;

        $this->calculatedFragments[$name] = true;
        $fragmentDepth                    = $this->fieldDepth($fragment, 0, self::NO_NESTED_SELECTION);
        unset($this->calculatedFragments[$name]);

        $this->fragmentDepths[$name] = [$fragmentDepth, $this->fragmentCycleFound];
        $this->fragmentCycleFound    = $this->fragmentCycleFound || $outerCycleFound;

        return $fragmentDepth;
    }

    public function getMaxQueryDepth()
    {
        return $this->maxQueryDepth;
    }

    /**
     * Set max query depth. If equal to 0 no check is done. Must be greater or equal to 0.
     */
    public function setMaxQueryDepth($maxQueryDepth)
    {
        $this->checkIfGreaterOrEqualToZero('maxQueryDepth', $maxQueryDepth);

        $this->maxQueryDepth = (int) $maxQueryDepth;
    }

    public static function maxQueryDepthErrorMessage($max, $count)
    {
        return sprintf('Max query depth should be %d but got %d.', $max, $count);
    }

    protected function isEnabled()
    {
        return $this->getMaxQueryDepth() !== self::DISABLED;
    }
}
