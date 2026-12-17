<?php
// app/Controllers/Staff/DashboardController.php

namespace App\Controllers\Staff;

use App\Controllers\BaseController;
use App\Models\ProductModel;
use App\Models\ReorderAlertModel;
use App\Models\SalesItemModel;
use App\Models\SalesTransactionModel;

class DashboardController extends BaseController
{
    /** Rows in each panel (Today's Sales, Items to Reorder). */
    private const PANEL_ROWS = 3;

    public function index()
    {
        $productModel          = new ProductModel();
        $salesTransactionModel = new SalesTransactionModel();
        $salesItemModel        = new SalesItemModel();
        $reorderAlertModel     = new ReorderAlertModel();

        // Keep alerts in sync with live inventory (see ReorderAlertModel).
        $reorderAlertModel->syncFromLiveInventory();

        $today    = date('Y-m-d');
        $products = $productModel->where('is_active', 1)->findAll();

        // Items Sold Today: units of real (not voided) sales today, every size counted.
        $unitsSoldToday = 0;
        foreach ($salesItemModel->dailyQuantitiesByItem($today, $today) as $byDay) {
            $unitsSoldToday += (int) array_sum($byDay);
        }

        // Today's Sales: today only, voided left out, newest first.
        $todaysSales = $salesTransactionModel
            ->where('DATE(sale_date)', $today)
            ->where(SalesTransactionModel::notVoided(), null, false)
            ->orderBy('sale_date', 'DESC')
            ->orderBy('sales_id', 'DESC')
            ->findAll(self::PANEL_ROWS);
        foreach ($todaysSales as &$t) {
            $t['items'] = $salesItemModel->forSale((int) $t['sales_id']);
        }
        unset($t);

        return view('staff/dashboard', [
            'title'          => 'Dashboard',
            'active'         => 'dashboard',
            'totalStock'     => array_sum(array_column($products, 'current_stock')),
            'salesToday'     => $salesTransactionModel->totalForDate($today),
            'receiptsToday'  => $salesTransactionModel->countForDate($today),
            'unitsSoldToday' => $unitsSoldToday,
            'todaysSales'    => $todaysSales,
            'reorderItems'   => $this->itemsToReorder($reorderAlertModel, $productModel, $products),
            // The banner: the same numbers and rule as the Owner dashboard's.
            'reorderSummary' => $productModel->reorderSummary($products),
            'success'        => session()->getFlashdata('success'),
        ]);
    }

    /**
     * The most urgent sizes on the staff Reorder Alerts page's "To order" tab: open (pending) alerts,
     * most urgent first (ReorderAlertModel::mostUrgentFirst()), without sizes already on a stock order.
     * Ordered and dismissed alerts are not pending, so openAlerts() leaves them out.
     */
    private function itemsToReorder(ReorderAlertModel $alerts, ProductModel $productModel, array $products): array
    {
        $onOrder = $productModel->openOrders();
        $byId    = array_column($products, null, 'item_id'); // openAlerts() has no reorder point
        $rows    = [];
        foreach ($alerts->openAlerts() as $a) {
            if (isset($onOrder[$a['item_id']]) || isset($rows[$a['item_id']])) {
                continue;
            }
            $rows[$a['item_id']] = [
                'item_id'       => $a['item_id'],
                'name'          => ProductModel::nameWithSize($a),
                'current_stock' => (int) $a['current_stock'],
                'reorder_at'    => (int) ($byId[$a['item_id']]['manual_rop_warning'] ?? 0),
            ];
            if (count($rows) === self::PANEL_ROWS) {
                break;
            }
        }

        return array_values($rows);
    }
}
