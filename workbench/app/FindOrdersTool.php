<?php

namespace Workbench\App;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/**
 * For the demo only: a tool with an argument of each type a tool can name, so that a tool node's panel draws them all.
 * It finds nothing and answers a fixed text.
 */
final class FindOrdersTool implements Tool
{
    public function name(): string
    {
        return 'find_orders';
    }

    public function description(): string
    {
        return 'Finds the orders of a customer by their status and the days they were placed.';
    }

    public function handle(Request $request): string
    {
        return 'The demo finds no orders.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'customer' => $schema->string()->description('The customer\'s name or mail.')->required(),
            'status' => $schema->string()->enum(['open', 'paid', 'returned'])->description('Only the orders in this state.'),
            'limit' => $schema->integer()->description('The most orders it gives.'),
            'gift' => $schema->boolean()->description('Only the orders sent as a gift.'),
            'tags' => $schema->array()->items($schema->string())->description('Only the orders that hold one of these tags.'),
            'placed' => $schema->object([
                'from' => $schema->string()->description('The first day, as 2027-01-31.'),
                'to' => $schema->string()->description('The last day, as 2027-01-31.'),
            ])->description('The days the orders were placed between.'),
        ];
    }
}
