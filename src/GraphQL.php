<?php

declare(strict_types=1);

namespace GraphQL;

use Closure;
use GraphQL\Error\Error;
use GraphQL\Executor\Complexity;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Executor\Executor;
use GraphQL\Executor\Promise\Adapter\SyncPromiseAdapter;
use GraphQL\Executor\Promise\Promise;
use GraphQL\Executor\Promise\PromiseAdapter;
use GraphQL\Executor\ReferenceExecutor;
use GraphQL\Executor\Values;
use GraphQL\Experimental\Executor\CoroutineExecutor;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\Parser;
use GraphQL\Language\Source;
use GraphQL\Type\Definition\Directive;
use GraphQL\Type\Definition\ScalarType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema as SchemaType;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\QueryComplexity;
use GraphQL\Utils\Utils;
use GraphQL\Validator\Rules\ValidationRule;
use function array_reverse;
use function array_values;
use function count;
use function func_get_args;
use function get_class;
use function is_array;
use function min;
use function trigger_error;
use const E_USER_DEPRECATED;
use const PHP_INT_MAX;

/**
 * This is the primary facade for fulfilling GraphQL operations.
 * See [related documentation](executing-queries.md).
 */
class GraphQL
{
    /**
     * Executes graphql query.
     *
     * More sophisticated GraphQL servers, such as those which persist queries,
     * may wish to separate the validation and execution phases to a static time
     * tooling step, and a server runtime step.
     *
     * Available options:
     *
     * schema:
     *    The GraphQL type system to use when validating and executing a query.
     * source:
     *    A GraphQL language formatted string representing the requested operation.
     * rootValue:
     *    The value provided as the first argument to resolver functions on the top
     *    level type (e.g. the query object type).
     * contextValue:
     *    The context value is provided as an argument to resolver functions after
     *    field arguments. It is used to pass shared information useful at any point
     *    during executing this query, for example the currently logged in user and
     *    connections to databases or other services.
     * variableValues:
     *    A mapping of variable name to runtime value to use for all variables
     *    defined in the requestString.
     * operationName:
     *    The name of the operation to use if requestString contains multiple
     *    possible operations. Can be omitted if requestString contains only
     *    one operation.
     * fieldResolver:
     *    A resolver function to use when one is not provided by the schema.
     *    If not provided, the default field resolver is used (which looks for a
     *    value on the source value with the field's name).
     * validationRules:
     *    A set of rules for query validation step. Default value is all available rules.
     *    Empty array would allow to skip query validation (may be convenient for persisted
     *    queries which are validated before persisting and assumed valid during execution)
     * executionOptions:
     *    Options for the execution step, see Executor::execute(). Pass them as an array after
     *    $validationRules. They are not a declared parameter, so subclasses that override this
     *    method with its 14.x signature keep working.
     *    The maxQueryComplexity option rejects the operation to execute once its complexity exceeds it,
     *    see Complexity::calculate(). It defaults to 0, which disables the check.
     *
     * @param string|DocumentNode  $source
     * @param mixed                $rootValue
     * @param mixed                $contextValue
     * @param mixed[]|null         $variableValues
     * @param ValidationRule[]     $validationRules
     *
     * @api
     */
    public static function executeQuery(
        SchemaType $schema,
        $source,
        $rootValue = null,
        $contextValue = null,
        $variableValues = null,
        ?string $operationName = null,
        ?callable $fieldResolver = null,
        ?array $validationRules = null
    ) : ExecutionResult {
        $executionOptions = func_get_args()[8] ?? [];
        Utils::invariant(is_array($executionOptions), 'Execution options must be an array.');

        $promiseAdapter = new SyncPromiseAdapter();

        $promise = self::promiseToExecute(
            $promiseAdapter,
            $schema,
            $source,
            $rootValue,
            $contextValue,
            $variableValues,
            $operationName,
            $fieldResolver,
            $validationRules,
            $executionOptions
        );

        return $promiseAdapter->wait($promise);
    }

    /**
     * Same as executeQuery(), but requires PromiseAdapter and always returns a Promise.
     * Useful for Async PHP platforms.
     *
     * Pass execution options as an array after $validationRules, see executeQuery().
     *
     * @param string|DocumentNode   $source
     * @param mixed                 $rootValue
     * @param mixed                 $context
     * @param mixed[]|null          $variableValues
     * @param ValidationRule[]|null $validationRules
     *
     * @api
     */
    public static function promiseToExecute(
        PromiseAdapter $promiseAdapter,
        SchemaType $schema,
        $source,
        $rootValue = null,
        $context = null,
        $variableValues = null,
        ?string $operationName = null,
        ?callable $fieldResolver = null,
        ?array $validationRules = null
    ) : Promise {
        $executionOptions = func_get_args()[9] ?? [];
        Utils::invariant(is_array($executionOptions), 'Execution options must be an array.');

        try {
            if ($source instanceof DocumentNode) {
                $documentNode = $source;
            } else {
                $documentNode = Parser::parse(new Source($source ?? '', 'GraphQL'));
            }

            $rules = $validationRules ?? DocumentValidator::allRules();

            // An enabled QueryComplexity rule leaves validation, and its limit applies to the operation to execute only.
            // Subclasses keep their overrides by staying in validation.
            /** @var QueryComplexity[] $complexityRules */
            $complexityRules = [];
            /** @var QueryComplexity[] $queryComplexityRules */
            $queryComplexityRules = [];
            foreach ($rules as $key => $rule) {
                if (! ($rule instanceof QueryComplexity)) {
                    continue;
                }

                if (get_class($rule) === QueryComplexity::class && $rule->getMaxQueryComplexity() !== QueryComplexity::DISABLED) {
                    $complexityRules[] = $rule;
                    unset($rules[$key]);
                    continue;
                }

                $rule->setRawVariableValues($variableValues);
                $queryComplexityRules[] = $rule;
            }

            $maxQueryComplexity = self::maxQueryComplexity($complexityRules, $queryComplexityRules, $executionOptions);
            self::recordComplexity($complexityRules, 0);

            // Apply the coercion error limit to this validation only, and keep the rules' own limit otherwise.
            $previousMaxCoercionErrors = [];
            try {
                if (isset($executionOptions['maxCoercionErrors'])) {
                    foreach ($queryComplexityRules as $index => $rule) {
                        $previousMaxCoercionErrors[$index] = $rule->getMaxCoercionErrors();
                        $rule->setMaxCoercionErrors((int) $executionOptions['maxCoercionErrors']);
                    }
                }

                $validationErrors = DocumentValidator::validate($schema, $documentNode, $rules);
            } finally {
                // Restore in reverse order, so a rule listed twice ends with its original limit.
                foreach (array_reverse($previousMaxCoercionErrors, true) as $index => $maxCoercionErrors) {
                    $queryComplexityRules[$index]->setMaxCoercionErrors($maxCoercionErrors);
                }
            }

            if (count($validationErrors) > 0) {
                return $promiseAdapter->createFulfilled(
                    new ExecutionResult(null, $validationErrors)
                );
            }

            if ($maxQueryComplexity !== 0) {
                $maxCoercionErrors = $executionOptions['maxCoercionErrors'] ?? null;
                if ($maxCoercionErrors === null) {
                    // Keep the limit of the rules taken out of validation, and the default for the maxQueryComplexity option.
                    $maxCoercionErrors = count($complexityRules) > 0 ? PHP_INT_MAX : Values::DEFAULT_MAX_ERRORS;
                    foreach ($complexityRules as $rule) {
                        $maxCoercionErrors = min($maxCoercionErrors, $rule->getMaxCoercionErrors());
                    }
                }

                [$complexityErrors, $complexity] = Complexity::calculate(
                    $schema,
                    $documentNode,
                    $variableValues,
                    $operationName,
                    ['maxQueryComplexity' => $maxQueryComplexity, 'maxCoercionErrors' => (int) $maxCoercionErrors]
                );
                self::recordComplexity($complexityRules, $complexity);

                if (count($complexityErrors) > 0) {
                    return $promiseAdapter->createFulfilled(
                        new ExecutionResult(null, $complexityErrors)
                    );
                }
            }

            return Executor::promiseToExecute(
                $promiseAdapter,
                $schema,
                $documentNode,
                $rootValue,
                $context,
                $variableValues,
                $operationName,
                $fieldResolver,
                $executionOptions
            );
        } catch (Error $e) {
            return $promiseAdapter->createFulfilled(
                new ExecutionResult(null, [$e])
            );
        }
    }

    /**
     * @param QueryComplexity[]  $complexityRules      Enabled QueryComplexity rules taken out of validation
     * @param QueryComplexity[]  $queryComplexityRules QueryComplexity rules that stay in validation
     * @param array<string, int> $executionOptions
     */
    private static function maxQueryComplexity(array $complexityRules, array $queryComplexityRules, array $executionOptions) : int
    {
        $optionLimit = $executionOptions['maxQueryComplexity'] ?? 0;
        if ($optionLimit !== 0) {
            $rulesLimit = count($complexityRules) > 0;
            foreach ($queryComplexityRules as $rule) {
                $rulesLimit = $rulesLimit || $rule->getMaxQueryComplexity() !== QueryComplexity::DISABLED;
            }

            Utils::invariant(
                ! $rulesLimit,
                'Limit query complexity either with the maxQueryComplexity execution option or with the QueryComplexity validation rule, not both.'
            );

            return $optionLimit;
        }

        $limit = 0;
        foreach ($complexityRules as $rule) {
            $ruleLimit = $rule->getMaxQueryComplexity();
            $limit     = $limit === 0 ? $ruleLimit : min($limit, $ruleLimit);
        }

        return $limit;
    }

    /**
     * Lets getQueryComplexity() of the rules taken out of validation return the complexity of the operation to execute.
     *
     * @param QueryComplexity[] $complexityRules
     */
    private static function recordComplexity(array $complexityRules, int $complexity) : void
    {
        $record = Closure::bind(
            static function (QueryComplexity $rule) use ($complexity) : void {
                $rule->complexity = $complexity;
            },
            null,
            QueryComplexity::class
        );

        foreach ($complexityRules as $rule) {
            $record($rule);
        }
    }

    /**
     * @deprecated Use executeQuery()->toArray() instead
     *
     * @param string|DocumentNode $source
     * @param mixed               $rootValue
     * @param mixed               $contextValue
     * @param mixed[]|null        $variableValues
     *
     * @return Promise|mixed[]
     *
     * @codeCoverageIgnore
     */
    public static function execute(
        SchemaType $schema,
        $source,
        $rootValue = null,
        $contextValue = null,
        $variableValues = null,
        ?string $operationName = null
    ) {
        trigger_error(
            __METHOD__ . ' is deprecated, use GraphQL::executeQuery()->toArray() as a quick replacement',
            E_USER_DEPRECATED
        );

        $promiseAdapter = Executor::getPromiseAdapter();
        $result         = self::promiseToExecute(
            $promiseAdapter,
            $schema,
            $source,
            $rootValue,
            $contextValue,
            $variableValues,
            $operationName
        );

        if ($promiseAdapter instanceof SyncPromiseAdapter) {
            $result = $promiseAdapter->wait($result)->toArray();
        } else {
            $result = $result->then(static function (ExecutionResult $r) : array {
                return $r->toArray();
            });
        }

        return $result;
    }

    /**
     * @deprecated renamed to executeQuery()
     *
     * @param string|DocumentNode $source
     * @param mixed               $rootValue
     * @param mixed               $contextValue
     * @param mixed[]|null        $variableValues
     *
     * @return ExecutionResult|Promise
     *
     * @codeCoverageIgnore
     */
    public static function executeAndReturnResult(
        SchemaType $schema,
        $source,
        $rootValue = null,
        $contextValue = null,
        $variableValues = null,
        ?string $operationName = null
    ) {
        trigger_error(
            __METHOD__ . ' is deprecated, use GraphQL::executeQuery() as a quick replacement',
            E_USER_DEPRECATED
        );

        $promiseAdapter = Executor::getPromiseAdapter();
        $result         = self::promiseToExecute(
            $promiseAdapter,
            $schema,
            $source,
            $rootValue,
            $contextValue,
            $variableValues,
            $operationName
        );

        if ($promiseAdapter instanceof SyncPromiseAdapter) {
            $result = $promiseAdapter->wait($result);
        }

        return $result;
    }

    /**
     * Returns directives defined in GraphQL spec
     *
     * @return Directive[]
     *
     * @api
     */
    public static function getStandardDirectives() : array
    {
        return array_values(Directive::getInternalDirectives());
    }

    /**
     * Returns types defined in GraphQL spec
     *
     * @return Type[]
     *
     * @api
     */
    public static function getStandardTypes() : array
    {
        return array_values(Type::getStandardTypes());
    }

    /**
     * Replaces standard types with types from this list (matching by name)
     * Standard types not listed here remain untouched.
     *
     * @param array<string, ScalarType> $types
     *
     * @api
     */
    public static function overrideStandardTypes(array $types)
    {
        Type::overrideStandardTypes($types);
    }

    /**
     * Returns standard validation rules implementing GraphQL spec
     *
     * @return ValidationRule[]
     *
     * @api
     */
    public static function getStandardValidationRules() : array
    {
        return array_values(DocumentValidator::defaultRules());
    }

    /**
     * Set default resolver implementation
     *
     * @api
     */
    public static function setDefaultFieldResolver(callable $fn) : void
    {
        Executor::setDefaultFieldResolver($fn);
    }

    public static function setPromiseAdapter(?PromiseAdapter $promiseAdapter = null) : void
    {
        Executor::setPromiseAdapter($promiseAdapter);
    }

    /**
     * Experimental: Switch to the new executor
     */
    public static function useExperimentalExecutor()
    {
        trigger_error(
            'Experimental Executor is deprecated and will be removed in the next major version',
            E_USER_DEPRECATED
        );
        Executor::setImplementationFactory([CoroutineExecutor::class, 'create']);
    }

    /**
     * Experimental: Switch back to the default executor
     */
    public static function useReferenceExecutor()
    {
        Executor::setImplementationFactory([ReferenceExecutor::class, 'create']);
    }

    /**
     * Returns directives defined in GraphQL spec
     *
     * @deprecated Renamed to getStandardDirectives
     *
     * @return Directive[]
     *
     * @codeCoverageIgnore
     */
    public static function getInternalDirectives() : array
    {
        return self::getStandardDirectives();
    }
}
