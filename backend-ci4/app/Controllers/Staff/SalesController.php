<?php
// app/Controllers/Staff/SalesController.php

namespace App\Controllers\Staff;

use App\Controllers\BaseController;
use App\Controllers\PosPinActions;
use App\Libraries\PosCheckout;
use App\Libraries\PosLock;
use App\Libraries\PosPin;
use App\Libraries\Toast;
use App\Models\ProductModel;
use App\Models\SalesItemModel;
use App\Models\SalesTransactionModel;
use CodeIgniter\I18n\Time;

class SalesController extends BaseController
{
    use PosPinActions;

    protected $salesTransactionModel;
    protected $salesItemModel;
    protected $productModel;

    public function __construct()
    {
        $this->salesTransactionModel = new SalesTransactionModel();
        $this->salesItemModel        = new SalesItemModel();
        $this->productModel          = new ProductModel();
    }

    protected function posBase(): string
    {
        return 'staff';
    }

    public function index()
    {
        $tab = $this->request->getGet('tab') === 'receipts' ? 'receipts' : 'pos';

        $data = [
            'title'   => 'Point of Sale',
            'active'  => 'sales',
            'tab'     => $tab,
            'success' => session()->getFlashdata('success'),
            'error'   => session()->getFlashdata('error'),
            'receipt' => session()->getFlashdata('receipt'),
            // ['field' => ..., 'message' => ...]: shown under that box instead of at the top.
            'posFieldError' => session()->getFlashdata('pos_field_error'),
        ] + $this->posPinData();

        // Lock POS: only the lock screen (partials/_pos_locked.php) until the PIN is entered.
        if ($data['posLock'] !== null) {
            return view('staff/sales', $data);
        }

        if ($tab === 'pos') {
            $groups = $this->productModel->groupedActive();

            foreach ($groups as &$g) {
                $prices             = array_column($g['variants'], 'selling_price');
                $g['min_price']     = min($prices);
                $g['max_price']     = max($prices);
                $g['is_multi_size'] = count($g['variants']) > 1;
            }
            unset($g);

            $data['groups']      = $groups;
            $data['categories']  = ProductModel::CATEGORIES;
        } else {
            // The daily logbook: one day at a time, no week or month totals for staff.
            $today        = $this->today();
            $date         = $this->pickedDate($this->request->getGet('date'), $today);
            $transactions = $this->transactionsForDate($date);
            $real         = array_filter($transactions, static fn (array $t): bool => ! SalesTransactionModel::isVoided($t));

            $data['transactions'] = $transactions;
            $data['date']         = $date;
            $data['today']        = $today;
            // The total row: the same rule as the day PDF's "Total for period" (voided duplicates not counted).
            $data['dayTotal']     = SalesTransactionModel::totalOf($transactions);
            $data['dayReceipts']  = count($real);
            $data['dayHasVoided'] = count($real) < count($transactions);
        }

        return view('staff/sales', $data);
    }

    /** Today in the app timezone (Asia/Manila), never UTC. Time::now() so tests can freeze it. */
    private function today(): string
    {
        return Time::now(config('App')->appTimezone)->toDateString();
    }

    /**
     * The day the receipts tab and the day PDF show: a real date in YYYY-MM-DD that is not after today.
     * Anything else (missing, wrong format, impossible date, future date) is today.
     */
    private function pickedDate(mixed $raw, string $today): string
    {
        if (! is_string($raw) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $today;
        }

        return $raw > $today ? $today : $raw;
    }

    /**
     * Transactions (with line items) for one calendar day, newest first —
     * shared by the receipts tab and PDF export so both always agree on
     * exactly which day is being shown. Voided duplicates are listed (marked, see
     * SalesTransactionModel::voidLabel()) but never added to a total.
     */
    private function transactionsForDate(string $date): array
    {
        $builder = $this->salesTransactionModel
            ->select('sales_transaction.*, users.full_name as cashier_name, users.role as cashier_role')
            ->join('users', 'users.user_id = sales_transaction.user_id', 'left');
        $transactions = SalesTransactionModel::withOriginalReceipt($builder)
            ->where('sales_transaction.sale_date >=', $date . ' 00:00:00')
            ->where('sales_transaction.sale_date <', date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00')
            ->orderBy('sales_transaction.sale_date', 'DESC')
            ->findAll();

        foreach ($transactions as &$t) {
            $t['items'] = $this->salesItemModel->forSale($t['sales_id']);
        }
        unset($t);

        return $transactions;
    }

    // No CSV export for staff (least privilege: it could pull a whole month). The Owner's stays.

    public function exportPdf()
    {
        if ($locked = $this->refuseWhileLocked()) {
            return $locked;
        }

        $date         = $this->pickedDate($this->request->getGet('date'), $this->today());
        $transactions = $this->transactionsForDate($date);

        $html = view('staff/sales_pdf', [
            'date'         => $date,
            'transactions' => $transactions,
            'totalSales'   => SalesTransactionModel::totalOf($transactions), // voided duplicates not counted
        ]);

        $dompdf = new \Dompdf\Dompdf();
        $dompdf->setPaper('a4', 'landscape');
        $dompdf->loadHtml($html);
        $dompdf->render();

        return $this->response
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Content-Disposition', 'attachment; filename="sales-' . $date . '.pdf"')
            ->setBody($dompdf->output());
    }

    /**
     * Has this OR / invoice number been used before? The checkout form asks before it submits and, if so,
     * warns the cashier with the receipt it was used on. A warning only: checkout() still accepts the sale.
     */
    public function checkOr()
    {
        if (PosLock::isLocked()) {
            return $this->response->setStatusCode(423)->setJSON(['locked' => true]);
        }

        $used = $this->salesTransactionModel->findByOrNumber((string) $this->request->getGet('or_number'));

        return $this->response->setJSON($used ? ['used' => true, 'receipt_no' => (string) $used['receipt_no']] : ['used' => false]);
    }

    /**
     * Checkout & Print Receipt. First the POS must not be locked and the cashier's own checkout PIN
     * must be right (PosPinActions::checkoutGate(); a refusal touches nothing: no one-time key, stock
     * or receipt number). The sale itself (one-time key, stock locked and decreased in one
     * transaction) is App\Libraries\PosCheckout, shared with the other role's POS.
     */
    public function checkout()
    {
        if ($refused = $this->checkoutGate()) {
            return $refused;
        }

        $result = PosCheckout::run(
            $this->request,
            session()->get('user_id') !== null ? (int) session()->get('user_id') : null,
            session()->get('role') === 'Admin' ? 'Owner' : (string) session()->get('full_name')
        );
        $back = redirect()->to('/staff/sales');

        if (isset($result['error'])) {
            // Not enough stock: nothing was sold; the cart comes back (the posted items and quantities,
            // as old input without the PIN; prices are read again from the server) with an accurate title.
            if (($result['code'] ?? null) === PosCheckout::NOT_ENOUGH_STOCK) {
                PosPin::keepInput($this->request); // old input, never the PIN

                return $back->with('toast', Toast::error('Not enough stock', $result['error']));
            }

            // A payment or OR field that isn't right: nothing was sold; the cart and what was typed come
            // back (never the PIN), and the message shows under that box.
            if (isset($result['field'])) {
                PosPin::keepInput($this->request);

                return $back->with('error', $result['error'])->with('pos_field_error', ['field' => $result['field'], 'message' => $result['error']]);
            }

            return $back->with('error', $result['error']);
        }

        // The same form again (double click, resubmit): nothing new was saved; show the first receipt.
        if (! empty($result['repeat'])) {
            $back->with('toast', Toast::info($result['receipt_no'] !== null
                ? "This sale was already saved (receipt {$result['receipt_no']})."
                : 'This sale was already saved.'));

            return $result['receipt'] ? $back->with('receipt', $result['receipt']) : $back;
        }

        return $back->with('success', 'Sale completed and receipt printed.')->with('receipt', $result['receipt']);
    }
}
