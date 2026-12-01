<?php

namespace Database\Seeders;

use App\Models\Product;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        Product::updateOrCreate(
            ['slug' => 'product-1'],
            [
                'name' => 'Product #1',
                'price_cents' => 18000,
                'initial_stock' => 1000,
                'stock' => 1000,
            ]
        );
    }
}
