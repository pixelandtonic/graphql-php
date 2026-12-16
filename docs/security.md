# Query Complexity Analysis

This is a PHP port of [Query Complexity Analysis](http://sangria-graphql.org/learn/#query-complexity-analysis) in Sangria implementation.

Complexity analysis calculates the complexity score of the operation to execute, after validation and before execution.
Every field in the query gets a default score 1 (including ObjectType nodes). Total complexity of the 
query is the sum of all field scores. For example, the complexity of introspection query is **109**.

If this score exceeds a threshold, a query is not executed and an error is returned instead.

Complexity analysis is disabled by default. To enable it, add the validation rule:

```php
<?php
use GraphQL\GraphQL;
use GraphQL\Validator\Rules\QueryComplexity;
use GraphQL\Validator\DocumentValidator;

$rule = new QueryComplexity($maxQueryComplexity = 100);
DocumentValidator::addRule($rule);

GraphQL::executeQuery(/*...*/);
```
This will set the rule globally. Alternatively, you can provide validation rules [per execution](executing-queries.md#custom-validation-rules).
Instead of the rule, you can pass the `maxQueryComplexity` execution option.
Setting both throws an error.

```php
<?php
use GraphQL\GraphQL;
use GraphQL\Server\ServerConfig;

GraphQL::executeQuery($schema, $query, null, null, $variables, $operationName, null, null, ['maxQueryComplexity' => 100]);

ServerConfig::create()->setExecutionOptions(['maxQueryComplexity' => 100]);
```

`GraphQL::executeQuery()`, `GraphQL::promiseToExecute()` and `StandardServer` take the `QueryComplexity` rule out of validation.
They calculate the complexity of the operation to execute only, so operations of the document that do not run no longer reject it.
`getQueryComplexity()` of the rule returns that complexity.
A subclass of `QueryComplexity` stays in validation, which checks every operation of the document.

To get the score yourself, for example to charge it against a client's rate limit, or when you validate documents yourself, call `Complexity::calculate()`:

```php
<?php
use GraphQL\Executor\Complexity;

[$errors, $complexity] = Complexity::calculate($schema, $document, $variables, $operationName);
```

To customize field score add **complexity** function to field definition:
```php
<?php
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Definition\ObjectType;

$type = new ObjectType([
    'name' => 'MyType',
    'fields' => [
        'someList' => [
            'type' => Type::listOf(Type::string()),
            'args' => [
                'limit' => [
                    'type' => Type::int(),
                    'defaultValue' => 10
                ]
            ],
            'complexity' => function($childrenComplexity, $args) {
                return $childrenComplexity * $args['limit'];
            }
        ]
    ]
]);
```

The analysis calculates each fragment once per operation.
It does not call the **complexity** function when `$childrenComplexity` already exceeds the maximum, because the query is rejected anyway, and it counts a negative result as 0.
The function must return an `int` for every `$childrenComplexity` up to the maximum and every argument a client can send, for example by limiting `limit` to a range where the product does not overflow.

# Limiting Query Depth

This is a PHP port of [Limiting Query Depth](http://sangria-graphql.org/learn/#limiting-query-depth) in Sangria implementation.
For example, max depth of the introspection query is **7**.

It is disabled by default. To enable it, add following validation rule:

```php
<?php
use GraphQL\GraphQL;
use GraphQL\Validator\Rules\QueryDepth;
use GraphQL\Validator\DocumentValidator;

$rule = new QueryDepth($maxDepth = 10);
DocumentValidator::addRule($rule);

GraphQL::executeQuery(/*...*/);
```

This will set the rule globally. Alternatively, you can provide validation rules [per execution](executing-queries.md#custom-validation-rules).

# Parser recursion limit

The parser uses recursive descent for selection sets, list and object values, and list types.
A deeply nested document can overflow the PHP stack, which crashes the process instead of throwing an error.

The parser rejects documents nested deeper than **256** levels with a `GraphQL\Error\SyntaxError`.
A fragment spread counts like a field whose selection set is the selection set of the fragment, so a chain of fragments spreading each other counts toward the same limit.
Validation and execution recurse once per fragment spread, so the limit protects them too.

Set the `recursionLimit` parser option to change the limit, or to `0` to disable it:

```php
<?php
use GraphQL\GraphQL;
use GraphQL\Language\Parser;

$document = Parser::parse($query, ['recursionLimit' => 128]);
GraphQL::executeQuery($schema, $document);
```

`GraphQL::executeQuery()` and `StandardServer` parse string queries with the default limit.

# Variable coercion error limit

Each variable coercion error uses memory, so a variables payload with many invalid values can exhaust it.
By default, coercion stops after 50 errors and adds the error `Too many errors processing variables, error limit reached. Execution aborted.`
Each error message prints the invalid variable value in front of the reason, cut to 1000 characters.

Set the `maxCoercionErrors` execution option to change the limit:

```php
<?php
use GraphQL\GraphQL;
use GraphQL\Server\ServerConfig;

GraphQL::executeQuery($schema, $query, null, null, $variables, null, null, null, ['maxCoercionErrors' => 20]);

ServerConfig::create()->setExecutionOptions(['maxCoercionErrors' => 20]);
```

`GraphQL::executeQuery()` and `StandardServer` also apply the limit to the variable coercion of the `QueryComplexity` rule.

# Disabling Introspection
[Introspection](http://graphql.org/learn/introspection/) is a mechanism for fetching schema structure.
It is used by tools like GraphiQL for auto-completion, query validation, etc.

Introspection is enabled by default. It means that anybody can get a full description of your schema by 
sending a special query containing meta fields **__type** and **__schema** .

If you are not planning to expose your API to the general public, it makes sense to disable this feature.

GraphQL PHP provides you separate validation rule which prohibits queries that contain 
**__type** or **__schema** fields. To disable introspection, add following rule:

```php
<?php
use GraphQL\GraphQL;
use GraphQL\Validator\Rules\DisableIntrospection;
use GraphQL\Validator\DocumentValidator;

DocumentValidator::addRule(new DisableIntrospection());

GraphQL::executeQuery(/*...*/);
```
This will set the rule globally. Alternatively, you can provide validation rules [per execution](executing-queries.md#custom-validation-rules).

# Validation limits
Validation stops early once a document makes it do too much work, and returns the errors found so far followed by one error that names the limit.
Pass the limits as an array after the TypeInfo argument of `DocumentValidator::validate()`:

```php
<?php
use GraphQL\Validator\DocumentValidator;

$errors = DocumentValidator::validate($schema, $document, null, null, ['maxErrors' => 50]);
```

Option | Default | Error
--- | --- | ---
maxErrors | 100 | `Too many validation errors, error limit reached. Validation aborted.`
maxFragmentWork | 50000 | `Fragment work limit reached. Validation aborted.`
maxFieldComparisonWork | 1000000 | `Field comparison work limit reached. Validation aborted.`
maxFieldConflicts | 100 | `Field conflict limit reached. Validation aborted.`

`OverlappingFieldsCanBeMerged` also stops with `Field comparison depth limit reached. Validation aborted.` once it nests comparisons more than 256 levels deep.
