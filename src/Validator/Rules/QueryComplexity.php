<?php

declare(strict_types=1);

namespace GraphQL\Validator\Rules;

use GraphQL\Error\Error;
use GraphQL\Executor\Values;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\FragmentDefinitionNode;
use GraphQL\Language\AST\FragmentSpreadNode;
use GraphQL\Language\AST\InlineFragmentNode;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\AST\SelectionSetNode;
use GraphQL\Language\Visitor;
use GraphQL\Type\Definition\Directive;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Validator\ValidationAborted;
use GraphQL\Validator\ValidationContext;
use SplObjectStorage;
use function count;
use function max;
use function sprintf;
use const PHP_INT_MAX;

/**
 * Rejects documents with an operation whose complexity exceeds the maximum.
 *
 * GraphQL::executeQuery(), GraphQL::promiseToExecute() and StandardServer take an enabled QueryComplexity rule
 * out of validation and enforce its limit for the operation to execute only, see Complexity::calculate().
 */
class QueryComplexity extends QuerySecurityRule
{
    /** @var int */
    private $maxQueryComplexity;

    /** @var mixed[]|null */
    private $rawVariableValues = [];

    /** @var int */
    private $maxCoercionErrors = Values::DEFAULT_MAX_ERRORS;

    /** @var iterable<Node> Variable definitions of the operation being analyzed */
    private $variableDefs = [];

    /** @var ValidationContext */
    private $context;

    /** @var int */
    private $complexity = 0;

    /** @var SplObjectStorage Field definitions of field nodes, recorded while visiting them */
    private $fieldDefinitions;

    /** @var mixed[]|null Variable values of the operation being analyzed, coerced once on first use */
    private $coercedVariableValues;

    /**
     * Did variable coercion fail for this document?
     * The coercion errors have been reported, so complexity analysis is abandoned.
     *
     * @var bool
     */
    private $variableCoercionFailed = false;

    /** @var array<string, int> Complexity of fragments within the operation being analyzed */
    private $fragmentComplexities = [];

    /** @var int */
    private $fragmentDepth = 0;

    public function __construct($maxQueryComplexity)
    {
        $this->setMaxQueryComplexity($maxQueryComplexity);
    }

    public function getVisitor(ValidationContext $context)
    {
        $this->context                = $context;
        $this->complexity             = 0;
        $this->fieldDefinitions       = new SplObjectStorage();
        $this->coercedVariableValues  = null;
        $this->variableCoercionFailed = false;
        $this->fragmentComplexities   = [];

        return $this->invokeIfNeeded(
            $context,
            [
                NodeKind::FIELD    => function (FieldNode $field) use ($context) : void {
                    $this->fieldDefinitions[$field] = $context->getFieldDef();
                },
                NodeKind::DOCUMENT => [
                    'leave' => function (DocumentNode $document) use ($context) : void {
                        if (count($context->getErrors()) > 0) {
                            return;
                        }

                        foreach ($document->definitions as $operation) {
                            if (! ($operation instanceof OperationDefinitionNode)) {
                                continue;
                            }

                            $this->variableDefs          = $operation->variableDefinitions ?? [];
                            $this->coercedVariableValues = null;
                            $this->fragmentComplexities  = [];
                            $this->complexity            = $this->fieldComplexity($operation->selectionSet);

                            // Without usable variable values the complexity is a meaningless partial sum, and the coercion errors were reported.
                            if ($this->variableCoercionFailed) {
                                $this->complexity = 0;

                                return;
                            }

                            if ($this->complexity > $this->getMaxQueryComplexity()) {
                                $context->reportError(
                                    new Error(static::maxQueryComplexityErrorMessage(
                                        $this->getMaxQueryComplexity(),
                                        $this->complexity
                                    ))
                                );

                                return;
                            }
                        }
                    },
                ],
            ]
        );
    }

    private function fieldComplexity(SelectionSetNode $selectionSet)
    {
        $this->spendFragmentWorkInsideFragment(count($selectionSet->selections));

        $complexity = 0;
        foreach ($selectionSet->selections as $selection) {
            if ($this->variableCoercionFailed) {
                return 0;
            }

            $complexity = self::saturatingAdd($complexity, $this->nodeComplexity($selection));
        }

        return $complexity;
    }

    private function nodeComplexity(Node $node)
    {
        switch (true) {
            case $node instanceof FieldNode:
                $this->spendFragmentWorkInsideFragment(count($node->directives) + self::argumentValueNodeCount($node));

                if ($this->directiveExcludesField($node)) {
                    return 0;
                }

                $childrenComplexity = $node->selectionSet !== null
                    ? $this->fieldComplexity($node->selectionSet)
                    : 0;

                $fieldDef = $this->fieldDefinitions[$node] ?? null;
                if ($fieldDef instanceof FieldDefinition && $fieldDef->getComplexityFn() !== FieldDefinition::DEFAULT_COMPLEXITY_FN) {
                    $args = $this->buildFieldArguments($node, $fieldDef);

                    if ($this->variableCoercionFailed) {
                        return 0;
                    }

                    // The query is rejected anyway, so skip a complexity function that could overflow or undercount.
                    if ($childrenComplexity > $this->getMaxQueryComplexity()) {
                        return $childrenComplexity;
                    }

                    $complexityFn = $fieldDef->getComplexityFn();

                    return max(0, $complexityFn($childrenComplexity, $args));
                }

                return self::saturatingAdd($childrenComplexity, 1);

            case $node instanceof InlineFragmentNode:
                return $this->fieldComplexity($node->selectionSet);

            case $node instanceof FragmentSpreadNode:
                $fragment = $this->getFragment($node);
                if ($fragment === null) {
                    return 0;
                }

                $name = $fragment->name->value;
                if (! isset($this->fragmentComplexities[$name])) {
                    $this->fragmentComplexities[$name] = $this->fragmentComplexity($fragment);
                }

                return $this->fragmentComplexities[$name];
        }

        return 0;
    }

    private function fragmentComplexity(FragmentDefinitionNode $fragment)
    {
        ++$this->fragmentDepth;
        try {
            return $this->fieldComplexity($fragment->selectionSet);
        } finally {
            --$this->fragmentDepth;
        }
    }

    /**
     * Counts every value node, so a list literal costs its length.
     */
    private static function argumentValueNodeCount(FieldNode $node) : int
    {
        $count = 0;
        foreach ($node->arguments as $argument) {
            Visitor::visit($argument->value, [
                'enter' => static function () use (&$count) : void {
                    ++$count;
                },
            ]);
        }

        return $count;
    }

    /**
     * Fragments are analyzed again for every operation, so their work counts toward the maxFragmentWork validation option.
     *
     * @throws ValidationAborted
     */
    private function spendFragmentWorkInsideFragment(int $cost) : void
    {
        if ($this->fragmentDepth <= 0) {
            return;
        }

        $this->context->spendFragmentWork($cost);
    }

    private static function saturatingAdd($augend, $addend)
    {
        return $augend > PHP_INT_MAX - $addend
            ? PHP_INT_MAX
            : $augend + $addend;
    }

    /**
     * Will the given field be executed at all, given the directives placed upon it?
     */
    private function directiveExcludesField(FieldNode $node) : bool
    {
        foreach ($node->directives as $directiveNode) {
            if ($directiveNode->name->value === Directive::INCLUDE_NAME) {
                $variableValues = $this->getCoercedVariableValues();
                if ($variableValues === null) {
                    return false;
                }

                $args = Values::getArgumentValues(Directive::includeDirective(), $directiveNode, $variableValues);
                if ($args['if'] === false) {
                    return true;
                }
            }

            if ($directiveNode->name->value !== Directive::SKIP_NAME) {
                continue;
            }

            $variableValues = $this->getCoercedVariableValues();
            if ($variableValues === null) {
                return false;
            }

            $args = Values::getArgumentValues(Directive::skipDirective(), $directiveNode, $variableValues);
            if ($args['if'] === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Coerces the variable values of the operation being analyzed once.
     *
     * Returns null when coercion failed, after reporting the coercion errors to the validation context.
     *
     * @return mixed[]|null
     */
    private function getCoercedVariableValues() : ?array
    {
        if ($this->variableCoercionFailed) {
            return null;
        }

        if ($this->coercedVariableValues !== null) {
            return $this->coercedVariableValues;
        }

        [$errors, $variableValues] = Values::getVariableValues(
            $this->context->getSchema(),
            $this->variableDefs,
            $this->getRawVariableValues(),
            $this->maxCoercionErrors
        );
        if (count($errors ?? []) > 0) {
            $this->variableCoercionFailed = true;

            foreach ($errors as $error) {
                $this->context->reportError($error);
            }

            return null;
        }

        return $this->coercedVariableValues = $variableValues ?? [];
    }

    public function getRawVariableValues()
    {
        return $this->rawVariableValues;
    }

    /**
     * @param mixed[]|null $rawVariableValues
     */
    public function setRawVariableValues(?array $rawVariableValues = null)
    {
        $this->rawVariableValues = $rawVariableValues ?? [];
    }

    public function getMaxCoercionErrors() : int
    {
        return $this->maxCoercionErrors;
    }

    public function setMaxCoercionErrors(int $maxCoercionErrors) : void
    {
        $this->maxCoercionErrors = $maxCoercionErrors;
    }

    /**
     * @return mixed[]
     */
    private function buildFieldArguments(FieldNode $node, FieldDefinition $fieldDef) : array
    {
        $variableValues = $this->getCoercedVariableValues();
        if ($variableValues === null) {
            return [];
        }

        return Values::getArgumentValues($fieldDef, $node, $variableValues);
    }

    /**
     * Complexity of the first operation exceeding the limit.
     * When no operation exceeds the limit, complexity of the last operation.
     */
    public function getQueryComplexity()
    {
        return $this->complexity;
    }

    public function getMaxQueryComplexity()
    {
        return $this->maxQueryComplexity;
    }

    /**
     * Set max query complexity. If equal to 0 no check is done. Must be greater or equal to 0.
     */
    public function setMaxQueryComplexity($maxQueryComplexity)
    {
        $this->checkIfGreaterOrEqualToZero('maxQueryComplexity', $maxQueryComplexity);

        $this->maxQueryComplexity = (int) $maxQueryComplexity;
    }

    public static function maxQueryComplexityErrorMessage($max, $count)
    {
        return sprintf('Max query complexity should be %d but got %d.', $max, $count);
    }

    protected function isEnabled()
    {
        return $this->getMaxQueryComplexity() !== self::DISABLED;
    }
}
