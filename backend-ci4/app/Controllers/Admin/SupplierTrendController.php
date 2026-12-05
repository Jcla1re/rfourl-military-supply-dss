<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\SupplierTrend;
use App\Libraries\SupplierTrendPdfCharts;
use App\Libraries\PdfCharts;
use CodeIgniter\I18n\Time;

/**
 * Trend Analysis > Suppliers exports (B4): the PDF and the CSV of the window on screen (?group=&end=&supplier=).
 * The tab itself is rendered by TrendAnalysisController::index(). Owner only (the admin route group's filter).
 */
class SupplierTrendController extends BaseController
{
    public function pdf()
    {
        $d = SupplierTrend::build(SupplierTrend::params($this->request->getGet()));

        $labels = array_column($d['periods'], 'short');
        $charts = [];
        if ($d['single'] === null) {
            $charts['sales'] = PdfCharts::dataUri(SupplierTrendPdfCharts::stackedColumns($labels, $d['sales_series'], ['soFar' => $d['so_far_index']]));
            // Real purchases solid, the SAMPLE purchase history hatched on top (same supplier colour), one legend entry for it.
            $sample          = array_map(static fn ($s) => ['hatch' => true] + $s, $d['buy_sp_series']);
            $charts['buy']   = PdfCharts::dataUri(SupplierTrendPdfCharts::stackedColumns($labels, array_merge($d['buy_series'], $sample), [
                'soFar' => $d['so_far_index'], 'shadeFrom' => $d['shade_from'], 'shadeUntil' => $d['shade_until'], 'shadeText' => $d['shade_text'],
                // The sample's legend entry only when the window has sample purchases (legends only with data).
                'legendExtra' => $d['sample']['on'] && $d['buy_sp_series'] !== [] ? [['name' => $d['sample']['legend'], 'color' => '#5C6152', 'hatch' => true]] : [],
            ]));
        } else {
            $s               = $d['single'];
            $charts['single'] = PdfCharts::dataUri(SupplierTrendPdfCharts::pairedColumns($labels, $s['sales'], $s['purchases'], SupplierTrend::SALES_COLOR, SupplierTrend::PURCHASES_COLOR, SupplierTrend::PLACEHOLDER_COLOR, [
                'soFar' => $d['so_far_index'], 'purchasesSp' => $d['sample']['on'] && $s['orders_sp'] > 0 ? $s['purchases_sp'] : null, 'sampleLabel' => $d['sample']['legend'],
                'sampleOn' => $d['sample']['on'], 'emptyText' => 'No sales or purchases in this window',
            ]));
        }

        $options = new \Dompdf\Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);

        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->setPaper('a4', 'portrait');
        $dompdf->loadHtml(view('admin/trend_suppliers_pdf', ['d' => $d, 'charts' => $charts, 'generatedAt' => Time::now()->format('M j, Y g:i A')]));
        $dompdf->render();

        return $this->response
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Content-Disposition', 'attachment; filename="' . SupplierTrend::fileName($d, 'pdf') . '"')
            ->setBody($dompdf->output());
    }

    public function csv()
    {
        $d = SupplierTrend::build(SupplierTrend::params($this->request->getGet()));

        return $this->response
            ->setHeader('Content-Type', 'text/csv; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="' . SupplierTrend::fileName($d, 'csv') . '"')
            ->setBody(SupplierTrend::csv($d));
    }
}
