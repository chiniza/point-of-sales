<?php

namespace Database\Factories;

use App\Models\CashRegister;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

class CashRegisterFactory extends Factory
{
    protected $model = CashRegister::class;

    public function definition(): array
    {
        return [
            'warehouse_id' => Warehouse::factory(),
            'name' => 'Caja 1',
            'code' => 'C1',
            'paper_size' => 80,
            'is_active' => true,
            'sort_order' => 0,
        ];
    }
}
