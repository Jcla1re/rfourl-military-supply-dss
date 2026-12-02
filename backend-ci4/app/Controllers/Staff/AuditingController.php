<?php

namespace App\Controllers\Staff;

use App\Controllers\AuditingActions;
use App\Controllers\BaseController;

/**
 * Staff > Log Transaction > Stock count · End-of-day cash count · Stock card. No sidebar link: the
 * screens open from the Log Transaction options and have its Back button. Staff never approve or
 * reject (no route here; StockCount checks the role as well) and never see peso amounts at cost.
 */
class AuditingController extends BaseController
{
    use AuditingActions;

    private const TITLES = [
        'card'         => 'Stock Card',
        'counts'       => 'Stock Count',
        'count_entry'  => 'Stock Count',
        'count_review' => 'Stock Count',
        'cash'         => 'End-of-day Cash Count',
    ];

    protected function auditBase(): string
    {
        return 'staff';
    }

    protected function auditView(string $screen, array $data): string
    {
        $back = in_array($screen, ['count_entry', 'count_review'], true) ? '/staff/auditing/stock-count' : '/staff/log-transaction';

        return view('staff/auditing', $data + [
            'title'   => self::TITLES[$screen] ?? 'Log Transaction',
            'active'  => 'log_transaction',
            'screen'  => $screen,
            'base'    => 'staff',
            'owner'   => false,
            'backUrl' => $back,
        ]);
    }

    public function stockCard()
    {
        return $this->auditView('card', $this->cardData());
    }

    public function stockCount()
    {
        return $this->auditView('counts', $this->countsData());
    }

    public function cashCount()
    {
        return $this->auditView('cash', $this->cashData());
    }
}
