<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\AccountingReports;

/**
 * The owner's Reports: Sales Journal, Purchases Journal and Period Summary for a date range
 * (this month by default) grouped by day / week / month (?group=, day by default), and Inventory
 * Value as of now; on screen, as a PDF and as a CSV. Read-only. Owner only: the admin route
 * group's roleauth:Admin filter keeps staff and suppliers out.
 */
class ReportsController extends BaseController
{
    /** @return array{type: string, from: string, to: string, group: string, report: array} */
    private function load(): array
    {
        $type         = AccountingReports::type($this->request->getGet('type'));
        $group        = AccountingReports::group($this->request->getGet('group'));
        [$from, $to]  = AccountingReports::range($this->request->getGet('from'), $this->request->getGet('to'));
        $report       = match ($type) {
            'purchases' => AccountingReports::purchasesJournal($from, $to, $group),
            'summary'   => AccountingReports::summary($from, $to, $group),
            'inventory' => AccountingReports::inventoryValue(),
            default     => AccountingReports::salesJournal($from, $to, $group),
        };

        return ['type' => $type, 'from' => $from, 'to' => $to, 'group' => $group, 'report' => $report];
    }

    public function index()
    {
        return view('admin/reports', $this->load() + ['title' => 'Reports', 'active' => 'reports']);
    }

    public function pdf()
    {
        // Dompdf keeps the whole document in memory: a year's Sales Journal already needs ~120MB,
        // the live server's limit is 128M, so this request alone gets more (as Old Sales Records' PDF does).
        @ini_set('memory_limit', '512M');
        // Web requests only: under the CLI (PHPUnit) set_time_limit() would cap the rest of the whole test run.
        if (! is_cli()) {
            @set_time_limit(120);
        }

        $data = $this->load();

        $options = new \Dompdf\Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);

        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->setPaper('a4', in_array($data['type'], ['summary', 'inventory'], true) ? 'portrait' : 'landscape');
        $dompdf->loadHtml(view('reports/pdf', $data + ['generatedAt' => date('M j, Y g:i A')]));
        $dompdf->render();

        return $this->response
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $this->fileName($data) . '.pdf"')
            ->setBody($dompdf->output());
    }

    public function csv()
    {
        $data = $this->load();

        return $this->response
            ->setHeader('Content-Type', 'text/csv; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $this->fileName($data) . '.csv"')
            ->setBody(AccountingReports::csv($data['type'], $data['from'], $data['to'], $data['group']));
    }

    /** sales-2026-11-01-to-2026-11-30(-by-week|-by-month), or inventory-value-as-of-2026-11-29 */
    private function fileName(array $data): string
    {
        if ($data['type'] === 'inventory') {
            return 'inventory-value-as-of-' . date('Y-m-d');
        }

        return "{$data['type']}-{$data['from']}-to-{$data['to']}" . ($data['group'] !== 'day' ? '-by-' . $data['group'] : '');
    }
}
