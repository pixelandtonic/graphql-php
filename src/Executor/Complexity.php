<?php

declare(strict_types=1);

namespace GraphQL\Executor;

use GraphQL\Error\Error;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\FragmentDefinitionNode;
use GraphQL\Language\AST\NodeList;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Type\Schema;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\QueryComplexity;
use const PHP_INT_MAX;

/**
 * Calculates the complexity of the operation that execution selects.
 */
class Complexity
{
    /**
     * Returns the errors of coercing the variables the complexity depends on, and the complexity of the operation to execute.
     *
     * Expects a document that passed validation.
     * Returns the complexity 0 when execution would select no operation, since execution then reports that error.
     * With a maxQueryComplexity option other than 0, the errors include the complexity error once the complexity exceeds it,
     * and complexity functions are skipped once their children exceed it.
     * The maxCoercionErrors option limits the variable coercion errors, like the execution option of the same name.
     *
     * @param mixed[]|null       $variableValues
     * @param array<string, int> $options
     *
     * @return array{Error[], int}
     *
     * @api
     */
    public static function calculate(
        Schema $schema,
        DocumentNode $document,
        ?array $variableValues = null,
        ?string $operationName = null,
        array $options = []
    ) : array {
        $maxQueryComplexity = $options['maxQueryComplexity'] ?? 0;

        $operation = null;
        $fragments = [];
        foreach ($document->definitions as $definition) {
            if ($definition instanceof FragmentDefinitionNode) {
                $fragments[] = $definition;
            } elseif ($definition instanceof OperationDefinitionNode) {
                // Select the operation like ReferenceExecutor::buildExecutionContext(), which takes the last of duplicate names.
                if ($operationName === null) {
                    if ($operation !== null) {
                        return [[], 0];
                    }

                    $operation = $definition;
                } elseif ($definition->name !== null && $definition->name->value === $operationName) {
                    $operation = $definition;
                }
            }
        }

        if ($operation === null) {
            return [[], 0];
        }

        $rule = new QueryComplexity($maxQueryComplexity === 0 ? PHP_INT_MAX : $maxQueryComplexity);
        $rule->setRawVariableValues($variableValues);
        $rule->setMaxCoercionErrors($options['maxCoercionErrors'] ?? Values::DEFAULT_MAX_ERRORS);

        $fragments[]       = $operation;
        $executedOperation = new DocumentNode(['definitions' => new NodeList($fragments), 'loc' => $document->loc]);

        $errors = DocumentValidator::validate($schema, $executedOperation, [$rule], null, ['maxErrors' => PHP_INT_MAX]);

        return [$errors, $rule->getQueryComplexity()];
    }
}
