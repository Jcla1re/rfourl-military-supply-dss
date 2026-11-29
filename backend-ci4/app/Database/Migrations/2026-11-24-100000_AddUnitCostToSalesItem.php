<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The product's unit cost at the moment of sale, written by PosCheckout, so Reports can show
 * gross profit from what an item really cost when it was sold. Nullable and NOT backfilled:
 * NULL means the line was sold before costs were recorded, and Reports estimate its cost
 * (sale price x today's cost / today's price), always labelled "estimated".
 */
class AddUnitCostToSalesItem extends Migration
{
    public function up()
    {
        $this->forge->addColumn('sales_item', [
            'unit_cost' => [
                'type'       => 'DECIMAL',
                'constraint' => '10,2',
                'null'       => true,
                'default'    => null,
                'after'      => 'selling_price',
            ],
        ]);
    }

    public function down()
    {
        $this->forge->dropColumn('sales_item', 'unit_cost');
    }
}
