<?php
// app/Controllers/Staff/LogTransactionController.php

namespace App\Controllers\Staff;

use App\Controllers\BaseController;
use App\Libraries\EmailNotifier;
use App\Libraries\OnceToken;
use App\Libraries\Toast;
use App\Libraries\ProcurementDocs;
use App\Models\InventoryLogModel;
use App\Models\NotificationModel;
use App\Models\ProductModel;
use App\Models\SoItemModel;
use App\Models\StockOrderModel;

class LogTransactionController extends BaseController
{
    private const TYPES = [
        'restock'      => ['label' => 'Restock', 'log_type' => 'RESTOCK'],
        'return'       => ['label' => 'Customer Return', 'log_type' => 'RETURN'],
        'damaged'      => ['label' => 'Damaged / Lost', 'log_type' => 'DAMAGED_LOST'],
        'adjustment'   => ['label' => 'Manual Adjustment', 'log_type' => 'MANUAL_ADJUSTMENT'],
    ];

    protected $productModel;
    protected $inventoryLogModel;
    protected $notificationModel;
    protected $emailNotifier;
    protected $stockOrderModel;

    public function __construct()
    {
        $this->productModel      = new ProductModel();
        $this->inventoryLogModel = new InventoryLogModel();
        $this->notificationModel = new NotificationModel();
        $this->emailNotifier     = new EmailNotifier();
        $this->stockOrderModel   = new StockOrderModel();
    }

    /**
     * Recent stock changes: the types listed (sales and voided sales are not stock changes staff log
     * here), each type in plain words for this page, and its icon. The words are this page's own;
     * InventoryLogModel::LABELS stays the stock card's.
     */
    private const CHANGE_TYPES = [
        'RESTOCK'           => ['label' => 'Restock', 'icon' => 'bi-box-arrow-in-down'],
        'RETURN'            => ['label' => 'Customer Return', 'icon' => 'bi-arrow-return-left'],
        'DAMAGED_LOST'      => ['label' => 'Damaged / Lost', 'icon' => 'bi-exclamation-triangle'],
        'MANUAL_ADJUSTMENT' => ['label' => 'Manual Adjustment', 'icon' => 'bi-sliders'],
        'STOCK_COUNT'       => ['label' => 'Stock Count', 'icon' => 'bi-clipboard-check'],
    ];

    /** How many groups the list shows, and how many log rows are read to build them. */
    private const CHANGE_GROUPS = 10;
    private const CHANGE_ROWS   = 100;

    public function index()
    {
        $data = [
            'title'   => 'Log Transaction',
            'active'  => 'log_transaction',
            'types'   => self::TYPES,
            'changes' => $this->recentChanges(),
            'success' => session()->getFlashdata('success'),
            'error'   => session()->getFlashdata('error'),
        ];

        return view('staff/log_transaction', $data);
    }

    public function form($type)
    {
        if (! isset(self::TYPES[$type])) {
            return redirect()->to('/staff/log-transaction');
        }

        // Restock isn't free-text anymore — it's a checklist confirming an
        // actual supplier shipment against what they declared, so it gets
        // its own view backed by real stock_order data instead of the
        // generic item/quantity form the other 3 types still use.
        if ($type === 'restock') {
            return $this->restockChecklist();
        }

        $data = [
            'title'    => 'Log Transaction',
            'active'   => 'log_transaction',
            'type'     => $type,
            'typeInfo' => self::TYPES[$type],
            'products' => $this->itemsByNameThenSize(),
            'recent'   => $this->inventoryLogModel
                ->select('inventory_log.*, products.item_name')
                ->join('products', 'products.item_id = inventory_log.item_id', 'left')
                ->where('inventory_log.log_type', self::TYPES[$type]['log_type'])
                ->orderBy('inventory_log.timestamp', 'DESC')
                ->findAll(5),
            'error'    => session()->getFlashdata('error'),
        ];

        return view('staff/log_transaction_form', $data);
    }

    private function restockChecklist()
    {
        $orders      = $this->stockOrderModel->listWithSupplier('Shipped');
        $soItemModel = new SoItemModel();

        foreach ($orders as &$o) {
            $o['lines'] = $soItemModel->forOrder($o['so_id']);
        }
        unset($o);

        return view('staff/log_transaction_restock', [
            'title'   => 'Log Transaction',
            'active'  => 'log_transaction',
            'orders'  => $orders,
            'success' => session()->getFlashdata('success'),
            'error'   => session()->getFlashdata('error'),
        ]);
    }

    /**
     * Confirms a supplier delivery against the checklist — the Staff
     * equivalent of the Admin's "Mark as Done" confirm, sharing the exact
     * same StockOrderModel::markDelivered() so both roles restock inventory
     * identically and consistently, with the supplier no longer able to
     * finalize this themselves (see Supplier\DeliveriesController).
     */
    public function confirmRestock($soId)
    {
        $order = $this->stockOrderModel->find($soId);
        $label = StockOrderModel::labelFor((string) $soId);

        $back = redirect()->to('/staff/log-transaction/restock');
        $key  = OnceToken::key($this->request);
        // The same form again: stock was added the first time; say so instead of an error.
        if (OnceToken::used($key)) {
            return $back->with('toast', Toast::info('Already saved.'));
        }
        if (! $order) {
            return $back->with('error', 'Order not found or not ready to confirm.');
        }
        if ($order['status'] === 'Delivered') {
            return $back->with('toast', Toast::info('This order was already received.'));
        }
        if ($order['status'] !== 'Shipped') {
            return $back->with('error', 'Order not found or not ready to confirm.');
        }

        // Stock is added once, only from Shipped, in one transaction (also if the Owner confirms it at the same moment).
        $result = $this->stockOrderModel->markDelivered($soId, (int) session()->get('user_id'), $key);
        if ($result === StockOrderModel::ALREADY_SAVED) {
            return $back->with('toast', Toast::info('Already saved.'));
        }
        if ($result === StockOrderModel::ALREADY_RECEIVED) {
            return $back->with('toast', Toast::info('This order was already received.'));
        }
        if ($result === StockOrderModel::FAILED) {
            return $back->with('error', 'Saving failed and nothing was changed. Please try again.');
        }

        $staffName = session()->get('full_name') ?? 'A staff member';
        $message   = "{$staffName} confirmed delivery for order {$label}. Inventory has been updated.";

        $this->notificationModel->push('Admin', 'Order Status', "Order {$label} delivery confirmed", $message, null, 'order_status', "/admin/orders/{$soId}");
        $this->emailNotifier->toRole('Admin', "Order {$label} delivery confirmed", $message);

        return redirect()->to('/staff/log-transaction/restock')->with('success', "Order {$label} confirmed as delivered. Inventory updated.");
    }

    public function store()
    {
        $type = (string) $this->request->getPost('type');

        if (! isset(self::TYPES[$type])) {
            return redirect()->to('/staff/log-transaction')->with('error', 'Unknown transaction type.');
        }

        // The same form again (double click, resubmit): the first one was saved; say so.
        $onceKey = OnceToken::key($this->request);
        if (OnceToken::used($onceKey)) {
            return redirect()->to('/staff/log-transaction')->with('toast', Toast::info('Already saved.'));
        }

        $itemId = (string) $this->request->getPost('item_id');
        $product = $itemId ? $this->productModel->find($itemId) : null;

        if (! $product) {
            return $this->refuse($type, 'Please select a valid item.');
        }

        $currentStock = (int) $product['current_stock'];
        $logType      = self::TYPES[$type]['log_type'];
        $userId       = session()->get('user_id');

        if ($type === 'damaged' && (int) $this->request->getPost('qty_affected') > $currentStock) {
            return $this->refuse($type, "Only {$currentStock} in stock. Enter {$currentStock} or less.");
        }

        if ($type === 'return') {
            $saleRef = trim((string) $this->request->getPost('original_sale_ref'));
            $sale    = $saleRef !== '' ? db_connect()->table('sales_transaction')->where('receipt_no', $saleRef)->get()->getRowArray() : null;
            if (! $sale) {
                return $this->refuse($type, 'Receipt number not found. Check and try again.');
            }
            // A voided duplicate's stock was already given back: a return must use the original receipt.
            if (\App\Models\SalesTransactionModel::isVoided($sale)) {
                $original = db_connect()->table('sales_transaction')->select('receipt_no')->where('sales_id', $sale['duplicate_of_sales_id'] ?? 0)->get()->getRowArray();

                return $this->refuse($type, "Receipt #{$sale['receipt_no']} was voided as a duplicate" . ($original ? " of #{$original['receipt_no']}. Use receipt #{$original['receipt_no']} instead." : '.'));
            }
        }

        switch ($type) {
            case 'return':
                $qty     = max(0, (int) $this->request->getPost('qty_returned'));
                $delta   = $qty;
                $notes   = trim(
                    'Condition: ' . ($this->request->getPost('item_condition') ?: '—') .
                    '. Reason: ' . ($this->request->getPost('reason') ?: '—') .
                    '. Refund action: ' . ($this->request->getPost('refund_action') ?: '—') .
                    ($this->request->getPost('original_sale_ref') ? '. Ref: ' . $this->request->getPost('original_sale_ref') : '')
                );
                break;

            case 'damaged':
                $qty     = max(0, (int) $this->request->getPost('qty_affected'));
                $delta   = -$qty;
                $notes   = trim(
                    'Condition: ' . ($this->request->getPost('item_condition') ?: '—') .
                    '. ' . ($this->request->getPost('notes') ?: '') .
                    ($this->request->getPost('est_loss') ? '. Est. loss: ₱' . $this->request->getPost('est_loss') : '')
                );
                break;

            case 'adjustment':
                $actual  = max(0, (int) $this->request->getPost('actual_counted_qty'));
                $delta   = $actual - $currentStock;
                $qty     = abs($delta);
                $notes   = trim(
                    'Reason: ' . ($this->request->getPost('adjustment_reason') ?: '—') .
                    ($this->request->getPost('staff_ref') ? '. Staff: ' . $this->request->getPost('staff_ref') : '')
                );
                break;

            default:
                $qty   = 0;
                $delta = 0;
                $notes = '';
        }

        if ($delta === 0) {
            return $this->refuse($type, 'Nothing to log — quantity is zero.');
        }

        // Saved once per form (OnceToken), and the stock change is made inside one transaction on
        // the locked row, relative to what is there now, never an absolute value from the read above.
        $db = db_connect();
        $db->transStart();

        if (OnceToken::claim($onceKey, 'stock_log_' . $type, $userId ? (int) $userId : null)) {
            return redirect()->to('/staff/log-transaction')->with('toast', Toast::info('Already saved.'));
        }

        $locked = $this->productModel->lockRows([$itemId])[$itemId] ?? null;
        $now    = (int) ($locked['current_stock'] ?? 0);
        if ($type === 'adjustment') {
            $delta = $actual - $now; // a count sets the stock to what was counted
            $qty   = abs($delta);
        }
        if ($type === 'damaged' && $qty > $now) {
            $db->transRollback();

            return $this->refuse($type, "Only {$now} in stock. Enter {$now} or less.");
        }

        $newStock = $delta === 0 ? null : $this->productModel->changeStock($itemId, $delta);
        if ($newStock === null) {
            $db->transRollback();

            return $this->refuse($type, 'Nothing to log — quantity is zero.');
        }

        $this->inventoryLogModel->record(
            $itemId,
            $userId,
            $logType,
            $delta,
            $newStock,
            null,
            $notes ?: null
        );

        OnceToken::complete($onceKey, 'stock_log', $itemId);
        $db->transComplete();

        if ($db->transStatus() === false) {
            return redirect()->to("/staff/log-transaction/{$type}")->with('error', 'Saving failed and nothing was changed. Please try again.');
        }

        (new \App\Models\ReorderNoticeModel())->clearResolved([$itemId]);
        (new \App\Models\ReorderAlertModel())->syncFromLiveInventory();

        $this->notifyAdmin($type, (array) $product, $qty, $delta, $newStock, $notes);

        return redirect()->to('/staff/log-transaction')->with('success', 'Transaction logged successfully.');
    }

    /**
     * A log that can't be saved as entered (not a fault): back to the same form with everything typed
     * still in it (old input) and an accurate title: "Can't log this return" / "Can't log this
     * transaction". The form carries a fresh one-time key, so the next click is a new submit.
     */
    private function refuse(string $type, string $reason)
    {
        return redirect()->to("/staff/log-transaction/{$type}")->withInput()
            ->with('toast', Toast::error($type === 'return' ? "Can't log this return" : "Can't log this transaction", $reason));
    }

    /**
     * Every logged transaction notifies the Admin/Owner for visibility.
     * (Restock no longer goes through here — it's confirmed via the
     * checklist in confirmRestock(), which sends its own notification.)
     */
    private function notifyAdmin(string $type, array $product, int $qty, int $delta, int $newStock, string $notes): void
    {
        $staffName = session()->get('full_name') ?? 'A staff member';
        $itemName  = $product['item_name'];

        $labels = [
            'return'     => ['type' => 'Customer Return', 'title' => "Customer return logged: {$itemName}"],
            'damaged'    => ['type' => 'Damaged/Lost Item', 'title' => "Damaged/Lost reported: {$itemName}"],
            'adjustment' => ['type' => 'Manual Adjustment', 'title' => "Stock adjustment logged: {$itemName}"],
        ];
        $label = $labels[$type] ?? ['type' => 'Inventory Update', 'title' => "Inventory updated: {$itemName}"];

        $message = "{$staffName} logged a " . strtolower($label['type']) . " for {$itemName} ({$delta} units). New stock: {$newStock}. {$notes}";

        $this->notificationModel->push('Admin', $label['type'], $label['title'], trim($message), null, 'staff_activity');
    }

    /**
     * The "Recent stock changes" list: the newest groups, everyone's changes (the Owner's too).
     * A delivery's RESTOCK rows are one group (by order), an approved count's STOCK_COUNT rows are one
     * group (by count number); every other row is its own. Staff never see a peso amount here.
     *
     * @return list<array{kind: string, icon: string, title: string, amount: string, amount_kind: string, type: string, parts: list<string>, when: string, by: string}>
     */
    private function recentChanges(): array
    {
        $db   = db_connect();
        $read = static fn () => $db->table('inventory_log l')
            ->select('l.*, p.item_name, p.size, u.full_name')
            ->join('products p', 'p.item_id = l.item_id', 'left')
            ->join('users u', 'u.user_id = l.user_id', 'left');

        $rows = $read()->whereIn('l.log_type', array_keys(self::CHANGE_TYPES))
            ->orderBy('l.timestamp', 'DESC')->orderBy('l.log_id', 'DESC')
            ->limit(self::CHANGE_ROWS)->get()->getResultArray();

        // The newest groups, in the order they first appear (newest first).
        $groups = [];
        foreach ($rows as $r) {
            $key = self::groupKey($r);
            if (! isset($groups[$key])) {
                if (count($groups) === self::CHANGE_GROUPS) {
                    continue; // a later row may still belong to a group already listed
                }
                $groups[$key] = [];
            }
            $groups[$key][$r['log_id']] = $r;
        }

        // A large delivery or count can reach past the rows read: read the rest of those groups.
        $soIds = [];
        $countNos = [];
        foreach (array_keys($groups) as $key) {
            if (str_starts_with($key, 'so:')) {
                $soIds[] = substr($key, 3);
            } elseif (str_starts_with($key, 'count:')) {
                $countNos[] = (int) substr($key, 6);
            }
        }
        if ($soIds !== []) {
            foreach ($read()->where('l.log_type', 'RESTOCK')->whereIn('l.reference_so_id', $soIds)->get()->getResultArray() as $r) {
                $groups[self::groupKey($r)][$r['log_id']] ??= $r;
            }
        }
        foreach ($countNos as $no) {
            foreach ($read()->where('l.log_type', 'STOCK_COUNT')->like('l.notes', 'Count #' . $no, 'after')->get()->getResultArray() as $r) {
                if (isset($groups[self::groupKey($r)])) { // "Count #1" also matches "Count #12"
                    $groups[self::groupKey($r)][$r['log_id']] ??= $r;
                }
            }
        }

        $all  = array_merge(...array_map('array_values', array_values($groups)) ?: [[]]);
        $refs = \App\Libraries\StockCard::references($all);

        $list = [];
        foreach ($groups as $key => $members) {
            // Newest first inside a group too; the group's time and person are its newest row's.
            usort($members, static fn ($a, $b) => [$b['timestamp'], (int) $b['log_id']] <=> [$a['timestamp'], (int) $a['log_id']]);
            $list[] = str_starts_with($key, 'so:') ? self::deliveryGroup($members, $refs)
                : (str_starts_with($key, 'count:') ? self::countGroup($members) : self::singleChange($members[0], $refs));
        }

        return $list;
    }

    /** "so:<so_id>" for a delivery's rows, "count:<no>" for a count's rows, else "log:<log_id>". */
    private static function groupKey(array $r): string
    {
        if ($r['log_type'] === 'RESTOCK' && trim((string) ($r['reference_so_id'] ?? '')) !== '') {
            return 'so:' . $r['reference_so_id'];
        }
        if ($r['log_type'] === 'STOCK_COUNT' && preg_match('/^Count #(\d+)(?: · |$)/u', (string) ($r['notes'] ?? ''), $m)) {
            return 'count:' . $m[1];
        }

        return 'log:' . $r['log_id'];
    }

    /** One delivery: "PO-…", "+45", "Restock · Name (Size M) ×20, Name ×20, +1 more". */
    private static function deliveryGroup(array $rows, array $refs): array
    {
        $soId  = (string) $rows[0]['reference_so_id'];
        $order = $refs['orders'][$soId] ?? null;
        $label = $order ? StockOrderModel::label($order) : $soId;
        $total = array_sum(array_map(static fn ($r) => (int) $r['quantity_changed'], $rows));

        return self::change($rows[0], [
            'kind'   => 'up',
            'title'  => $label,
            'amount' => self::signed($total),
            'parts'  => [self::firstItems($rows, static fn ($q) => '×' . abs($q))],
        ]);
    }

    /**
     * One approved count: "Count #7", then "3 items" (or the one item's own "−7" / "+2"),
     * "Stock Count · Approved · Name −7, …".
     * STOCK_COUNT rows are only written when the owner approves a count (stored status "Applied").
     */
    private static function countGroup(array $rows): array
    {
        preg_match('/^Count #(\d+)/', (string) $rows[0]['notes'], $m);

        $one = count($rows) === 1 ? (int) $rows[0]['quantity_changed'] : null;

        return self::change($rows[0], [
            'kind'        => 'count',
            'title'       => 'Count #' . $m[1],
            'amount'      => $one !== null ? self::signed($one) : self::plural(count($rows), 'item'),
            'amount_kind' => $one === null ? 'count' : ($one < 0 ? 'down' : 'up'),
            'parts'       => ['Approved', self::firstItems($rows, self::signed(...))],
        ]);
    }

    /** One row: the item with its size, the signed change, its fixed parts, "N left after". */
    private static function singleChange(array $r, array $refs): array
    {
        $qty = (int) $r['quantity_changed'];
        $ref = '';
        if ($r['log_type'] === 'RETURN') {
            // Only the receipt reference is taken from the stock card's reading: its note can be the raw notes.
            [$ref] = \App\Libraries\StockCard::describe($r, $refs, true);
            $ref   = $ref === '—' ? '' : $ref;
        }
        $after = $r['stock_after_change'] ?? null;

        return self::change($r, [
            'kind'   => $qty < 0 ? 'down' : 'up',
            'title'  => self::itemName($r),
            'amount' => self::signed($qty),
            'parts'  => [$ref, self::choice($r), $after === null ? '' : str_replace('-', '−', (string) (int) $after) . ' left after'],
        ]);
    }

    /** The parts every list row has; empty parts are dropped so no stray " · " is left. */
    private static function change(array $newest, array $row): array
    {
        $type = self::CHANGE_TYPES[$newest['log_type']] ?? ['label' => '', 'icon' => 'bi-journal-text'];

        return $row + [
            'icon'        => $type['icon'],
            'type'        => $type['label'],
            'amount_kind' => $row['kind'],
            'when'        => date('M j, g:i A', strtotime((string) $newest['timestamp'])),
            'by'          => trim((string) ($newest['full_name'] ?? '')) !== '' ? (string) $newest['full_name'] : 'Unknown',
        ] + ['parts' => []];
    }

    /**
     * The one fixed word a single row shows: the condition or reason picked from a form's list. Free text
     * typed into a form (Damaged / Lost remarks, a staff name) is never shown, and neither is anything
     * that is not one of the list's own choices, so no amount can appear. Old or seeded rows show nothing,
     * except the Owner's fixed "new item" / "opening balance" notes.
     */
    private static function choice(array $r): string
    {
        $notes = trim((string) ($r['notes'] ?? ''));
        $pick  = static fn (string $pattern, array $allowed) => preg_match($pattern, $notes, $m) && in_array($m[1], $allowed, true) ? ucfirst(mb_strtolower($m[1])) : '';

        switch ($r['log_type']) {
            case 'RETURN': // "Condition: X. Reason: Y. Refund action: Z. Ref: R"
                return $pick('/^Condition: (.*?)\. Reason:/u', ['Passed Inspection', 'Damaged', 'Wrong Item / Size']);

            case 'DAMAGED_LOST': // "Condition: X. <remarks>. Est. loss: ₱N"
                return $pick('/^Condition: (.*?)\./u', ['Damaged', 'Lost', 'Expired']);

            case 'MANUAL_ADJUSTMENT':
                if (str_starts_with($notes, 'Reason: ')) { // "Reason: X. Staff: <typed>"
                    return $pick('/^Reason: (.*?)(?:\. Staff: |$)/su', ['Physical Count Mismatch', 'Data Entry Error', 'Theft / Loss']);
                }
                if (str_starts_with($notes, 'Manual adjustment via Inventory screen')) { // the Owner's Edit item
                    return $pick('/^Manual adjustment via Inventory screen \((.*)\)$/u', ['Restock', 'Damaged', 'Returned', 'Count correction']);
                }
                if (str_starts_with($notes, 'Initial stock on item creation')) {
                    return 'New item';
                }

                return str_starts_with($notes, 'Opening balance') ? 'Opening balance' : '';

            default:
                return '';
        }
    }

    /** "Name (Size M)", or just "Name" (this list's own style; the shared nameWithSize() is not used here). */
    private static function itemName(array $r): string
    {
        $size = trim((string) ($r['size'] ?? ''));

        return (string) ($r['item_name'] ?? $r['item_id'] ?? 'Unknown item') . ($size !== '' ? " (Size {$size})" : '');
    }

    /** "Name (Size M) ×20, Name ×20, +1 more" (the first two items of a group). */
    private static function firstItems(array $rows, callable $qty): string
    {
        $names = array_map(static fn ($r) => self::itemName($r) . ' ' . $qty((int) $r['quantity_changed']), array_slice($rows, 0, 2));
        if (count($rows) > 2) {
            $names[] = '+' . (count($rows) - 2) . ' more';
        }

        return implode(', ', $names);
    }

    /** "+3", "−3" (a real minus sign), "0". */
    private static function signed(int $n): string
    {
        return $n > 0 ? '+' . $n : ($n < 0 ? '−' . abs($n) : '0');
    }

    private static function plural(int $n, string $word): string
    {
        return $n . ' ' . $word . ($n === 1 ? '' : 's');
    }

    /** Active items for the item list: by name (case-insensitive, as the SQL had it), then size in natural order. */
    private function itemsByNameThenSize(): array
    {
        $items = $this->productModel->where('is_active', 1)->orderBy('item_name', 'ASC')->orderBy('item_id', 'ASC')->findAll();
        usort($items, static fn ($a, $b) => [mb_strtolower((string) $a['item_name']), ProductModel::sizeKey($a['size'] ?? null)]
            <=> [mb_strtolower((string) $b['item_name']), ProductModel::sizeKey($b['size'] ?? null)]);

        return $items;
    }
}
