<?php
// app/Controllers/Admin/DashboardController.php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\DashboardStats;
use App\Libraries\DssRunner;
use App\Models\ProductModel;
use App\Models\ReorderAlertModel;
use App\Models\SalesItemModel;
use App\Models\SalesTransactionModel;

class DashboardController extends BaseController
{
    public function index()
    {
        $productModel          = new ProductModel();
        $salesTransactionModel = new SalesTransactionModel();
        $salesItemModel        = new SalesItemModel();
        $reorderAlertModel     = new ReorderAlertModel();

        // Weekly DSS recalculation: if the last run is more than 7 days old,
        // start one in the background (doesn't block this page). Every admin
        // login lands here, so this also covers "on login".
        // The layout's status poll shows the toast when it finishes.
        (new DssRunner())->startWeeklyIfDue();

        // One bell notification when sales pass the retention period (Settings > Data & Records).
        \App\Libraries\SalesArchive::syncNotification();

        // Keep the "low stock" count in sync with live inventory rather
        // than whatever dss:run last computed (see ReorderAlertModel).
        $reorderAlertModel->syncFromLiveInventory();

        $weekly     = $salesTransactionModel->weeklyTotals();
        $lastWeekly = $salesTransactionModel->lastWeekTotals();

        // Last label is today: "Sun · today". Tooltip dates: each line shows its own day.
        if ($weekly['labels'] !== []) {
            $weekly['labels'][count($weekly['labels']) - 1] .= ' · today';
        }
        $weekDates = DashboardStats::rollingWeekDates();

        $salesToday     = $salesTransactionModel->totalForToday();
        $salesYesterday = $salesTransactionModel->totalForDate(date('Y-m-d', strtotime('-1 day')));

        // This Month: the 1st → today vs the same days last month (all sales that are not voided, as the other cards).
        $month          = DashboardStats::monthToDate(date('Y-m-d'));
        $monthTotal     = $salesTransactionModel->totalInRange($month['from'], $month['to']);
        $lastMonthTotal = $salesTransactionModel->totalInRange($month['prev_from'], $month['prev_to']);

        // Same per-category row counts as the Inventory tabs.
        $categoryCounts = $productModel->countRowsByCategory();
        unset($categoryCounts['All']);

        $data = [
            'title'          => 'Dashboard',
            'pageTitle'      => 'Dashboard',
            'active'         => 'dashboard',
            'totalStock'     => array_sum(array_column($productModel->where('is_active', 1)->findAll(), 'current_stock')),
            // Items (sizes grouped) that need reordering vs. already on order — same rule as Inventory.
            'reorderSummary' => $productModel->reorderSummary(),
            'salesToday'     => $salesToday,
            'salesYesterday' => $salesYesterday,
            'monthTotal'     => $monthTotal,
            'monthPill'      => DashboardStats::vsLastMonth($monthTotal, $lastMonthTotal, $month['prev_label']),
            'monthRange'     => $month['label'],
            // The same dates the card adds up, for its link to Reports › Sales Journal.
            'monthFrom'      => $month['from'],
            'monthTo'        => $month['to'],
            'weekLabels'     => $weekly['labels'],
            'weekData'       => $weekly['data'],
            'lastWeekData'   => $lastWeekly['data'],
            'weekDates'      => $weekDates['current'],
            'lastWeekDates'  => $weekDates['previous'],
            'weekDays'       => $weekDates['weekdays'],
            // The legend names each line by its dates ("Dec 12–18" / "Dec 5–11"), not "last" / "previous".
            'weekRange'      => $weekDates['current_range'],
            'lastWeekRange'  => $weekDates['previous_range'],
            'seasonLabels'   => array_keys($categoryCounts),
            'seasonData'     => array_values($categoryCounts),
            'topProducts'    => array_map(
                fn ($p) => ['item_name' => $p['item_name'] ?? $p['item_id'], 'units_sold' => $p['units_sold']],
                $salesItemModel->topSellers(5)
            ),
        ];

        return view('admin/dashboard', $data);
    }

    /** JSON for the Dashboard poller: is a DSS run in progress, and how did the last one end. */
    public function dssStatus()
    {
        session()->close(); // polled every few seconds; never hold the session lock

        return $this->response->setJSON((new DssRunner())->status());
    }
}
