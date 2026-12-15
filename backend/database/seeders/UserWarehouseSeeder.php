<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;

class UserWarehouseSeeder extends Seeder
{
    public function run(): void
    {
        $staff = User::where('email', 'staff@stockpulse.test')->firstOrFail();

        $warehouseIds = Warehouse::whereIn('code', ['MNL-01', 'CEB-01'])->pluck('id');

        $staff->warehouses()->syncWithoutDetaching($warehouseIds);
    }
}
