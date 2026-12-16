<?php

declare(strict_types=1);

namespace GraphQL\Validator;

use GraphQL\Error\Error;
use GraphQL\Error\InvariantViolation;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\FragmentDefinitionNode;
use GraphQL\Language\AST\FragmentSpreadNode;
use GraphQL\Language\AST\HasSelectionSet;
use GraphQL\Language\AST\InlineFragmentNode;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\AST\SelectionSetNode;
use GraphQL\Language\AST\VariableNode;
use GraphQL\Language\Visitor;
use GraphQL\Type\Definition\CompositeType;
use GraphQL\Type\Definition\EnumType;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\InputType;
use GraphQL\Type\Definition\ListOfType;
use GraphQL\Type\Definition\NonNull;
use GraphQL\Type\Definition\OutputType;
use GraphQL\Type\Definition\ScalarType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use GraphQL\Utils\TypeInfo;
use SplObjectStorage;
use function array_keys;
use function array_merge;
use function array_pop;
use function assert;
use function count;
use function implode;
use function ksort;

/**
 * An instance of this class is passed as the "this" context to all validators,
 * allowing access to commonly useful contextual information from within a
 * validation rule.
 */
class ValidationContext extends ASTValidationContext
{
    /**
     * How deeply OverlappingFieldsCanBeMerged may nest field and fragment comparisons.
     * It matches the parser's default recursion limit, so documents the parser accepts stay within it.
     */
    private const MAX_FIELD_COMPARISON_DEPTH = 256;

    /** @var TypeInfo */
    private $typeInfo;

    /** @var FragmentDefinitionNode[] */
    private $fragments;

    /** @var SplObjectStorage */
    private $fragmentSpreads;

    /** @var array<string, FragmentDefinitionNode[]> Keyed by the sorted names of the fragments the operations spread directly */
    private $recursivelyReferencedFragments = [];

    /** @var array<string, mixed[][]> Keyed like $recursivelyReferencedFragments */
    private $recursiveFragmentVariableUsages = [];

    /** @var SplObjectStorage */
    private $variableUsages;

    /** @var SplObjectStorage */
    private $recursiveVariableUsages;

    /** @var int */
    private $maxErrors;

    /** @var int */
    private $remainingFragmentWork;

    /** @var int */
    private $remainingFieldComparisonWork;

    /** @var int */
    private $remainingFieldConflicts;

    /** @var int */
    private $fieldComparisonDepth = 0;

    /** @var bool */
    private $aborted = false;

    /**
     * @param array<string, int> $options Validation options, see DocumentValidator
     */
    public function __construct(Schema $schema, DocumentNode $ast, TypeInfo $typeInfo, array $options = [])
    {
        parent::__construct($ast, $schema);
        $this->typeInfo                     = $typeInfo;
        $this->fragmentSpreads              = new SplObjectStorage();
        $this->variableUsages               = new SplObjectStorage();
        $this->recursiveVariableUsages      = new SplObjectStorage();
        $this->maxErrors                    = $options['maxErrors'] ?? DocumentValidator::DEFAULT_MAX_ERRORS;
        $this->remainingFragmentWork        = $options['maxFragmentWork'] ?? DocumentValidator::DEFAULT_MAX_FRAGMENT_WORK;
        $this->remainingFieldComparisonWork = $options['maxFieldComparisonWork'] ?? DocumentValidator::DEFAULT_MAX_FIELD_COMPARISON_WORK;
        $this->remainingFieldConflicts      = $options['maxFieldConflicts'] ?? DocumentValidator::DEFAULT_MAX_FIELD_CONFLICTS;
    }

    /**
     * @throws ValidationAborted Once validation found more errors than the maxErrors validation option.
     */
    public function reportError(Error $error)
    {
        if ($this->aborted) {
            throw new ValidationAborted();
        }

        if (count($this->errors) >= $this->maxErrors) {
            $this->abort(new Error('Too many validation errors, error limit reached. Validation aborted.'));
        }

        $this->errors[] = $error;
    }

    /**
     * Aborts validation once the fragment work of all rules exceeds the maxFragmentWork validation option.
     *
     * @throws ValidationAborted
     */
    public function spendFragmentWork(int $cost) : void
    {
        if (! $this->aborted && $cost <= $this->remainingFragmentWork) {
            $this->remainingFragmentWork -= $cost;

            return;
        }

        $this->abort(new Error('Fragment work limit reached. Validation aborted.'));
    }

    /**
     * Aborts validation once comparing fields for OverlappingFieldsCanBeMerged exceeds the maxFieldComparisonWork validation option.
     *
     * @throws ValidationAborted
     */
    public function spendFieldComparisonWork(int $cost) : void
    {
        if (! $this->aborted && $cost <= $this->remainingFieldComparisonWork) {
            $this->remainingFieldComparisonWork -= $cost;

            return;
        }

        $this->abort(new Error('Field comparison work limit reached. Validation aborted.'));
    }

    /**
     * Aborts validation once OverlappingFieldsCanBeMerged finds more conflicts than the maxFieldConflicts validation option.
     *
     * @param Node[] $nodes
     *
     * @throws ValidationAborted
     */
    public function countFieldConflict(array $nodes) : void
    {
        if (! $this->aborted && $this->remainingFieldConflicts > 0) {
            $this->remainingFieldConflicts--;

            return;
        }

        $this->abort(new Error('Field conflict limit reached. Validation aborted.', $nodes));
    }

    /**
     * Aborts validation once OverlappingFieldsCanBeMerged nests comparisons deeper than the parser recursion limit, before the call stack overflows.
     *
     * @throws ValidationAborted
     */
    public function enterFieldComparison() : void
    {
        if (! $this->aborted && $this->fieldComparisonDepth < self::MAX_FIELD_COMPARISON_DEPTH) {
            $this->fieldComparisonDepth++;

            return;
        }

        $this->abort(new Error('Field comparison depth limit reached. Validation aborted.'));
    }

    public function leaveFieldComparison() : void
    {
        $this->fieldComparisonDepth--;
    }

    /**
     * @throws ValidationAborted
     */
    private function abort(Error $error) : void
    {
        if (! $this->aborted) {
            $this->errors[] = $error;
            $this->aborted  = true;
        }

        throw new ValidationAborted();
    }

    /**
     * @return mixed[][] List of ['node' => VariableNode, 'type' => ?InputObjectType]
     *
     * @throws ValidationAborted
     */
    public function getRecursiveVariableUsages(OperationDefinitionNode $operation)
    {
        $usages = $this->recursiveVariableUsages[$operation] ?? null;

        if ($usages === null) {
            // Operations that spread the same fragments share their fragments' variable usages.
            $fragmentNamesKey = $this->fragmentNamesKey([$operation]);
            if (! isset($this->recursiveFragmentVariableUsages[$fragmentNamesKey])) {
                $allUsages = [[]];
                foreach ($this->getRecursivelyReferencedFragments($operation) as $fragment) {
                    $fragmentUsages = $this->getVariableUsages($fragment);
                    $this->spendFragmentWork(count($fragmentUsages));
                    $allUsages[] = $fragmentUsages;
                }
                $this->recursiveFragmentVariableUsages[$fragmentNamesKey] = array_merge(...$allUsages);
            }
            $fragmentUsages = $this->recursiveFragmentVariableUsages[$fragmentNamesKey];
            $this->spendFragmentWork(count($fragmentUsages));

            $usages                                    = array_merge($this->getVariableUsages($operation), $fragmentUsages);
            $this->recursiveVariableUsages[$operation] = $usages;
        }

        return $usages;
    }

    /**
     * @return mixed[][] List of ['node' => VariableNode, 'type' => ?InputObjectType]
     */
    private function getVariableUsages(HasSelectionSet $node)
    {
        $usages = $this->variableUsages[$node] ?? null;

        if ($usages === null) {
            $newUsages = [];
            $typeInfo  = new TypeInfo($this->schema);
            Visitor::visit(
                $node,
                Visitor::visitWithTypeInfo(
                    $typeInfo,
                    [
                        NodeKind::VARIABLE_DEFINITION => static function () : bool {
                            return false;
                        },
                        NodeKind::VARIABLE            => static function (VariableNode $variable) use (
                            &$newUsages,
                            $typeInfo
                        ) : void {
                            $newUsages[] = [
                                'node' => $variable,
                                'type' => $typeInfo->getInputType(),
                                'defaultValue' => $typeInfo->getDefaultValue(),
                            ];
                        },
                    ]
                )
            );
            $usages                      = $newUsages;
            $this->variableUsages[$node] = $usages;
        }

        return $usages;
    }

    /**
     * @return FragmentDefinitionNode[]
     *
     * @throws ValidationAborted
     */
    public function getRecursivelyReferencedFragments(OperationDefinitionNode $operation)
    {
        return $this->getRecursivelyReferencedFragmentsForOperations([$operation]);
    }

    /**
     * Returns the fragments that any of the given operations spreads, directly or through other fragments.
     *
     * @param OperationDefinitionNode[] $operations
     *
     * @return FragmentDefinitionNode[]
     *
     * @throws ValidationAborted
     */
    public function getRecursivelyReferencedFragmentsForOperations(array $operations) : array
    {
        // Operations that spread the same fragments share the result, so many operations cost no more than one.
        $fragmentNamesKey = $this->fragmentNamesKey($operations);
        if (! isset($this->recursivelyReferencedFragments[$fragmentNamesKey])) {
            $this->recursivelyReferencedFragments[$fragmentNamesKey] = $this->collectRecursivelyReferencedFragments($operations);
        }
        $fragments = $this->recursivelyReferencedFragments[$fragmentNamesKey];
        $this->spendFragmentWork(count($fragments));

        return $fragments;
    }

    /**
     * @param OperationDefinitionNode[] $operations
     *
     * @return FragmentDefinitionNode[]
     *
     * @throws ValidationAborted
     */
    private function collectRecursivelyReferencedFragments(array $operations) : array
    {
        $collectedNames = $this->spreadFragmentNames($operations);
        $this->spendFragmentWork(count($collectedNames));

        // Keeps the order of 14.x, which rules report errors in.
        $fragments    = [];
        $nodesToVisit = [];
        foreach (array_keys($collectedNames) as $fragName) {
            $fragment = $this->getFragment($fragName);
            if ($fragment === null) {
                continue;
            }

            $fragments[]    = $fragment;
            $nodesToVisit[] = $fragment;
        }

        while (count($nodesToVisit) > 0) {
            $spreads = $this->getFragmentSpreads(array_pop($nodesToVisit));
            $this->spendFragmentWork(count($spreads));
            foreach ($spreads as $spread) {
                $fragName = $spread->name->value;
                if (isset($collectedNames[$fragName])) {
                    continue;
                }

                $collectedNames[$fragName] = true;
                $fragment                  = $this->getFragment($fragName);
                if ($fragment === null) {
                    continue;
                }

                $fragments[]    = $fragment;
                $nodesToVisit[] = $fragment;
            }
        }

        return $fragments;
    }

    /**
     * @param OperationDefinitionNode[] $operations
     */
    private function fragmentNamesKey(array $operations) : string
    {
        $fragmentNames = $this->spreadFragmentNames($operations);
        ksort($fragmentNames);

        return implode(',', array_keys($fragmentNames));
    }

    /**
     * @param OperationDefinitionNode[] $operations
     *
     * @return array<string, true>
     */
    private function spreadFragmentNames(array $operations) : array
    {
        $fragmentNames = [];
        foreach ($operations as $operation) {
            foreach ($this->getFragmentSpreads($operation) as $spread) {
                $fragmentNames[$spread->name->value] = true;
            }
        }

        return $fragmentNames;
    }

    /**
     * @param OperationDefinitionNode|FragmentDefinitionNode $node
     *
     * @return FragmentSpreadNode[]
     */
    public function getFragmentSpreads(HasSelectionSet $node) : array
    {
        $spreads = $this->fragmentSpreads[$node] ?? null;
        if ($spreads === null) {
            $spreads = [];
            /** @var SelectionSetNode[] $setsToVisit */
            $setsToVisit = [$node->selectionSet];
            while (count($setsToVisit) > 0) {
                $set = array_pop($setsToVisit);

                foreach ($set->selections as $selection) {
                    if ($selection instanceof FragmentSpreadNode) {
                        $spreads[] = $selection;
                    } else {
                        assert($selection instanceof FieldNode || $selection instanceof InlineFragmentNode);
                        $selectionSet = $selection->selectionSet;
                        if ($selectionSet !== null) {
                            $setsToVisit[] = $selectionSet;
                        }
                    }
                }
            }
            $this->fragmentSpreads[$node] = $spreads;
        }

        return $spreads;
    }

    /**
     * @param string $name
     *
     * @return FragmentDefinitionNode|null
     */
    public function getFragment($name)
    {
        $fragments = $this->fragments;
        if (! $fragments) {
            $fragments = [];
            foreach ($this->getDocument()->definitions as $statement) {
                if (! ($statement instanceof FragmentDefinitionNode)) {
                    continue;
                }

                $fragments[$statement->name->value] = $statement;
            }
            $this->fragments = $fragments;
        }

        return $fragments[$name] ?? null;
    }

    public function getType() : ?OutputType
    {
        return $this->typeInfo->getType();
    }

    /**
     * @return (CompositeType & Type) | null
     */
    public function getParentType() : ?CompositeType
    {
        return $this->typeInfo->getParentType();
    }

    /**
     * @return (Type & InputType) | null
     */
    public function getInputType() : ?InputType
    {
        return $this->typeInfo->getInputType();
    }

    /**
     * @return (Type&InputType)|null
     */
    public function getParentInputType() : ?InputType
    {
        return $this->typeInfo->getParentInputType();
    }

    /**
     * @return FieldDefinition
     */
    public function getFieldDef()
    {
        return $this->typeInfo->getFieldDef();
    }

    public function getDirective()
    {
        return $this->typeInfo->getDirective();
    }

    public function getArgument()
    {
        return $this->typeInfo->getArgument();
    }
}
