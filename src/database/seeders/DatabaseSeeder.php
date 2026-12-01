<?php

namespace Database\Seeders;

use App\Models\Product;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        Product::updateOrCreate(['id' => 1], ['name' => 'Sneaker', 'price_cents' => 18000, 'stock' => 100]);
    }
}
