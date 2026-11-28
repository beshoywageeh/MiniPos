<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockTransfer>
 */
class StockTransferFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'document_number' => fake()->unique()->numerify('STTRF-######'),
            'product_id' => Product::factory(),
            'quantity' => 1,
            'source_warehouse_id' => Warehouse::factory(),
            'destination_warehouse_id' => Warehouse::factory(),
            'unit_cost' => 0,
            'note' => null,
            'is_override' => false,
            'movement_date' => today()->toDateString(),
            'created_by' => User::factory(),
        ];
    }
}
