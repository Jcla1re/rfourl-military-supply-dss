<?php

namespace App\Models;

use CodeIgniter\Model;

class ProductModel extends Model
{
    protected $table            = 'products';
    protected $primaryKey       = 'item_id';
    protected $useAutoIncrement = false;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;

    protected $allowedFields = [
        'item_id',
        'supplier_id',
        'supplier_min_qty', // the supplier's smallest order for this item (NULL = none); dss:run keeps Order Qty at or above it
        'item_name',
        'category',
        'size',
        'unit_cost',
        'selling_price',
        'current_stock',
        'manual_rop_warning',
        'rop_source', // 'dss' | 'manual': who set Reorder At (dss:run writes a 0 over 'dss' only)
        'abc_category',
        'is_active',
    ];

    public const CATEGORIES = ['Clothes', 'Shoes', 'Equipment', 'Patches', 'Metal', 'Accessories'];

    /**
     * Inventory search rule: letters (incl. ñ/Ñ), numbers, spaces and the
     * symbols that appear in item names (- : / & . ' #), max 50 characters.
     * The search box checks the same rule in the browser
     * (admin/inventory.php, staff/inventory.php); keep them in sync.
     */
    public const SEARCH_PATTERN = "/^[\\p{L}\\p{N}\\s\\-:\\/&.'#]{0,50}$/uD";
    public const SEARCH_ERROR   = "Use letters, numbers, spaces, or - : / & . ' # only.";

    /**
     * Validates a raw ?search= value.
     *
     * Returns [term to search by, text to show in the search box, error].
     * An invalid term is ignored (all items are shown) and the error is
     * passed to the view, which shows it under the search box.
     *
     * @param mixed $raw
     *
     * @return array{0: string, 1: string, 2: string|null}
     */
    public static function validateSearch($raw): array
    {
        if (! is_string($raw)) {
            return ['', '', null];
        }

        $term = trim($raw);
        if ($term === '') {
            return ['', '', null];
        }

        if (preg_match(self::SEARCH_PATTERN, $term) === 1) {
            return [$term, $term, null];
        }

        return ['', mb_substr($term, 0, 50), self::SEARCH_ERROR];
    }

    protected $useTimestamps = true;
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    protected $validationRules = [
        'item_name'     => 'required',
        'category'      => 'required',
        'unit_cost'     => 'required|numeric',
        'selling_price' => 'required|numeric',
        'current_stock' => 'required|integer',
    ];

    protected $afterUpdate = ['clearReorderNotices'];

    /**
     * Stock or reorder point changed (sale, logged transaction, delivery,
     * admin edit): a staff "Owner notified" for an item that no longer needs
     * reordering is closed (see ReorderNoticeModel).
     */
    protected function clearReorderNotices(array $data): array
    {
        if (! empty($data['result']) && array_intersect_key($data['data'] ?? [], ['current_stock' => 1, 'manual_rop_warning' => 1])) {
            $ids = array_filter(array_map('strval', (array) ($data['id'] ?? [])));
            (new ReorderNoticeModel())->clearResolved($ids === [] ? null : array_values($ids));
        }

        return $data;
    }

    /**
     * Inside a transaction: the rows for $itemIds, locked (SELECT ... FOR UPDATE on MySQL) until
     * the transaction ends, so a stock check made on them can't be overtaken by another request.
     *
     * @return array<string, array> item_id => row
     */
    public function lockRows(array $itemIds): array
    {
        $itemIds = array_values(array_unique(array_map('strval', $itemIds)));
        if ($itemIds === []) {
            return [];
        }

        $sql = $this->db->table($this->table)->whereIn('item_id', $itemIds)->getCompiledSelect();
        if ($this->db->getPlatform() === 'MySQLi') { // DBDriver is the app's own class name; the platform is 'MySQLi'
            $sql .= ' FOR UPDATE';
        }

        return array_column($this->db->query($sql)->getResultArray(), null, 'item_id');
    }

    /**
     * Changes stock by $delta relative to what the row holds right now (never an absolute value
     * worked out from an earlier read). A decrease only happens when enough stock is there.
     * Returns the new stock, or null when nothing changed (not enough stock, or no such item).
     *
     * A plain query, so it skips this model's afterUpdate hook: callers run
     * ReorderNoticeModel::clearResolved() for the changed items once their transaction is done.
     */
    public function changeStock(string $itemId, int $delta): ?int
    {
        if ($delta === 0) {
            return null;
        }

        $builder = $this->db->table($this->table)
            ->set('current_stock', 'current_stock ' . ($delta > 0 ? '+ ' : '- ') . abs($delta), false)
            ->set('updated_at', date('Y-m-d H:i:s'))
            ->where('item_id', $itemId);
        if ($delta < 0) {
            $builder->where('current_stock >=', -$delta);
        }
        $builder->update();

        if ($this->db->affectedRows() < 1) {
            return null;
        }

        return (int) $this->db->table($this->table)->select('current_stock')->where('item_id', $itemId)->get()->getRow()->current_stock;
    }

    /** Active items that are Low Stock or Reorder Now (same rule as getStatus()). */
    public function getLowStock()
    {
        return array_values(array_filter(
            $this->where('is_active', 1)->findAll(),
            fn ($p) => in_array($this->getStatus($p)['label'], ['Low Stock', 'Reorder Now'], true)
        ));
    }

    /**
     * Plain numeric ID (e.g. "0563"), no "ITM-" prefix. Existing products
     * keep their old "ITM-####" ids — item_id is a real FK (RESTRICT) in
     * six other tables (sales_item, so_item, inventory_log, reorder_alert,
     * cluster_segments, pdss_computation), so renaming them retroactively
     * would mean dropping and rebuilding every one of those constraints.
     * This only changes the format for newly added items going forward.
     */
    public function generateNextId(): string
    {
        $count = $this->countAll();
        return str_pad((string) ($count + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * Active products grouped by item_name+category — e.g. "Goa Pants" size
     * S, M, and L are three fully independent rows (own item_id, stock,
     * ROP, and sales/order history), but the POS, Stock Ordering, and
     * Inventory screens show them as one logical item with a size picker
     * underneath, rather than three unrelated-looking cards/rows. Grouping
     * happens here at query time — no schema change, no new table.
     */
    public function groupedActive(): array
    {
        // Row order as it always was (name, then size as text), so the POS cards keep their order:
        // a card goes where its item's first row is. groupRows() then puts the sizes inside each
        // card in natural order (sizeKey()). item_id only makes exact ties stable.
        $products = $this->where('is_active', 1)
            ->orderBy('item_name', 'ASC')
            ->orderBy('size', 'ASC')
            ->orderBy('item_id', 'ASC')
            ->findAll();

        return $this->groupRows($products);
    }

    /**
     * Same item_name+category grouping as groupedActive(), but over an
     * already-fetched row list — lets a caller apply its own filters/status
     * annotations first (e.g. Inventory's search/category/size/status
     * filters) and then group what's left, instead of grouping everything
     * and filtering groups afterward.
     */
    /**
     * Inventory search match: the term is found in the item name (partial,
     * case-insensitive: "shirt" finds "06 Shirt") or in the item ID, where
     * leading zeros don't matter ("146", "0146" and "00146" all find 0146).
     */
    public static function matchesSearch(array $product, string $term): bool
    {
        $needle = mb_strtolower(trim($term));
        if ($needle === '') {
            return true;
        }

        $name = mb_strtolower((string) ($product['item_name'] ?? ''));
        $id   = mb_strtolower((string) ($product['item_id'] ?? ''));

        if (str_contains($name, $needle) || str_contains($id, $needle)) {
            return true;
        }

        // Numeric IDs: compare without leading zeros so extra zeros match too.
        return ctype_digit($needle) && ctype_digit($id)
            && ltrim($needle, '0') === ltrim($id, '0');
    }

    /**
     * How many inventory table rows each category has, plus 'All'.
     *
     * One row = one item (sizes of the same item are grouped, exactly as the
     * Inventory table shows them), counted over active items only. This is
     * the single source for the Inventory category tabs, the "All Items"
     * count and the dashboard's category chart, so they always agree.
     *
     * @param array|null $products Active product rows (fetched when null).
     *
     * @return array<string, int> ['All' => n, 'Clothes' => n, ...] in tab order
     */
    public function countRowsByCategory(?array $products = null): array
    {
        $products ??= $this->where('is_active', 1)->findAll();

        $counts = array_fill_keys(self::CATEGORIES, 0);
        foreach ($this->groupRows($products) as $group) {
            $category          = (string) ($group['category'] ?? '');
            $counts[$category] = ($counts[$category] ?? 0) + 1;
        }

        return ['All' => array_sum($counts)] + $counts;
    }

    /**
     * Stock-level bar for one size:
     *   fill  = on hand ÷ (ROP + EOQ), capped at 100%
     *           (ROP + EOQ is roughly the stock right after a full reorder);
     *           when ROP + EOQ is 0 there's no target, so any stock fills it;
     *   color = this size's own status (statusColor(): red Reorder Now,
     *           amber Low Stock, gray Out of Stock, green In Stock);
     *   empty = on hand is 0 (drawn with a red outline, not as "no data").
     * The Inventory pages repeat this in JS (stockFill) for size switching.
     *
     * @return array{pct: int, class: string, empty: bool}
     */
    public function stockFill(array $p): array
    {
        $stock  = (int) ($p['current_stock'] ?? 0);
        $target = (int) ($p['manual_rop_warning'] ?? 0) + (int) ($p['eoq_value'] ?? 0);
        $pct    = $stock <= 0 ? 0 : ($target > 0 ? (int) min(100, round($stock / $target * 100)) : 100);
        $label  = ($p['status'] ?? $this->getStatus($p))['label'];
        $class  = self::statusColor($label);

        return ['pct' => $pct, 'class' => $class, 'empty' => $stock <= 0];
    }

    /** "Tactical Pants · Size L", or just the name when the item has no size. */
    public static function nameWithSize(array $product): string
    {
        $name = (string) ($product['item_name'] ?? $product['item_id'] ?? 'Unknown item');

        $size = trim((string) ($product['size'] ?? ''));

        return $size !== '' ? "{$name} · Size {$size}" : $name;
    }

    /** sizeKey() groups, in display order. */
    public const SIZE_NONE   = 0;
    public const SIZE_LETTER = 1;
    public const SIZE_SET    = 2;
    public const SIZE_NUMBER = 3;
    public const SIZE_OTHER  = 4;

    /** @var array<string, array> sizeKey() results by raw value: each value's key is worked out once. */
    private static array $sizeKeys = [];

    /**
     * Rank of a letter size, smallest first: … XXS, XS, S, M, L, XL, 2XL (= XXL), 3XL (= XXXL), 4XL, 5XL …
     * Upper case, trimmed input. Null when it isn't a letter size.
     */
    private static function letterRank(string $u): ?int
    {
        if ($u === 'M') {
            return 0;
        }
        // "S"/"L" with any number of X's in front, or a count: XS, XXS, 2XS, XL, XXL, 2XL, 3XL…
        if (! preg_match('/^(?:(\d+)X|(X*))([SL])$/', $u, $m)) {
            return null;
        }
        $x = $m[1] !== '' ? (int) $m[1] : strlen($m[2]);

        return $m[3] === 'S' ? -1 - $x : 1 + $x; // S = -1, XS = -2 …; L = 1, XL = 2, 2XL = XXL = 3 …
    }

    /**
     * Sort key for one size (compare keys with <=>). Natural size order:
     *   1. no size (NULL, "", "—", "-")
     *   2. letter sizes: XXS, XS, S, M, L, XL, 2XL = XXL, 3XL = XXXL, 4XL, 5XL …
     *   3. letter/number sets ("L/33" or "L+33"), right after the letter sizes: by letter, then number
     *   4. numbers by value (4, 5, 5.5, 6 … 10, 10.5 … 30 … 44, 56)
     *   5. anything else, alphabetically
     * Trimmed and case-insensitive. Equal keys (e.g. "2XL" and "XXL") are broken by the trimmed
     * text, case-insensitive, so the order never varies between loads.
     *
     * @return array{0: int, 1: float|int, 2: float|int, 3: string, 4: string}
     */
    public static function sizeKey(?string $size): array
    {
        $raw = (string) $size;
        if (isset(self::$sizeKeys[$raw])) {
            return self::$sizeKeys[$raw];
        }

        $t   = trim($raw);
        $u   = mb_strtoupper($t);
        $tie = mb_strtolower($t);

        if ($t === '' || $t === '—' || $t === '-') {
            $key = [self::SIZE_NONE, 0, 0, '', $tie]; // NULL and "" are the same; then "-", "—"
        } elseif (($rank = self::letterRank($u)) !== null) {
            $key = [self::SIZE_LETTER, $rank, 0, '', $tie];
        } elseif (preg_match('/^(.+?)\s*[\/+]\s*(\d+(?:\.\d+)?)$/', $u, $m) && ($rank = self::letterRank(trim($m[1]))) !== null) {
            $key = [self::SIZE_SET, $rank, (float) $m[2], '', $tie];
        } elseif (is_numeric($t)) {
            $key = [self::SIZE_NUMBER, (float) $t, 0, '', $tie];
        } else {
            $key = [self::SIZE_OTHER, 0, 0, $tie, $tie];
        }

        return self::$sizeKeys[$raw] = $key;
    }

    /** Compares two sizes in natural size order (see sizeKey()). */
    public static function compareSizes(?string $a, ?string $b): int
    {
        return self::sizeKey($a) <=> self::sizeKey($b);
    }

    /** Row order used by lists: item name (as given), then size in natural order. */
    public static function compareNameThenSize(array $a, array $b): int
    {
        return [(string) ($a['item_name'] ?? ''), self::sizeKey($a['size'] ?? null)]
            <=> [(string) ($b['item_name'] ?? ''), self::sizeKey($b['size'] ?? null)];
    }

    /** Sizes in natural size order (see sizeKey()). */
    public static function sortSizes(array $sizes): array
    {
        usort($sizes, static fn ($a, $b) => self::compareSizes($a === null ? null : (string) $a, $b === null ? null : (string) $b));

        return $sizes;
    }

    /** Sorted distinct sizes per category, from the given product rows. */
    public function sizesByCategory(array $products): array
    {
        $by = [];
        foreach ($products as $p) {
            if (($p['size'] ?? '') !== '' && $p['size'] !== null) {
                $by[$p['category']][$p['size']] = true;
            }
        }

        // array keys turn numeric sizes ("10") into ints; cast back to strings.
        return array_map(fn ($set) => self::sortSizes(array_map('strval', array_keys($set))), $by);
    }

    /**
     * Size filter options for the selected category (only sizes that exist
     * there, naturally sorted). With All categories they're grouped:
     * Clothing (letters), Clothing + waist ("L/33" or "L+33"), Waist (28–44), Shoes,
     * Other. 'disabled' is true when the category has no sized items.
     *
     * @return array{disabled: bool, groups: array<string, string[]>, all: string[]}
     */
    public function sizeOptions(array $products, ?string $category): array
    {
        $byCategory = $this->sizesByCategory($products);

        if ($category !== null && $category !== '' && $category !== 'All') {
            $list = $byCategory[$category] ?? [];

            return ['disabled' => $list === [], 'groups' => $list ? ['' => $list] : [], 'all' => $list];
        }

        $shoeSizes = array_flip($byCategory['Shoes'] ?? []);
        $all       = self::sortSizes(array_values(array_unique(array_merge([], ...array_values($byCategory ?: [[]])))));
        $groups    = ['Clothing' => [], 'Clothing + waist' => [], 'Waist' => [], 'Shoes' => [], 'Other' => []];
        foreach ($all as $s) {
            $kind = self::sizeKey($s)[0];
            if ($kind === self::SIZE_LETTER) {
                $groups['Clothing'][] = $s;
            } elseif ($kind === self::SIZE_SET) {
                $groups['Clothing + waist'][] = $s;
            } elseif (isset($shoeSizes[$s])) {
                $groups['Shoes'][] = $s;
            } elseif (is_numeric($s) && (float) $s >= 28 && (float) $s <= 44) {
                $groups['Waist'][] = $s;
            } else {
                $groups['Other'][] = $s;
            }
        }

        return ['disabled' => $all === [], 'groups' => array_filter($groups), 'all' => $all];
    }

    /** Status priority for an item with several sizes: the worst size wins. */
    public const STATUS_RANK = ['In Stock' => 0, 'Out of Stock' => 1, 'Low Stock' => 2, 'Reorder Now' => 3];

    /**
     * Groups rows into items (item_name + category; each size stays its own
     * product row in 'variants'). Each group also gets:
     *   'status'      — the WORST status across its sizes (STATUS_RANK:
     *                   Reorder Now > Low Stock > Out of Stock > In Stock), so a size that
     *                   needs reordering is never hidden behind another size;
     *   'worst_index' — which variant has that status (the first such size).
     * Rows without a 'status' are given one via getStatus().
     */
    /** item_id => so_id of its newest open stock order (cached per instance). */
    private ?array $openOrderCache = null;
    /** @var array<string, string> so_id => the name the order goes by on screen (its PO number) */
    private array $openOrderLabels = [];

    /**
     * Items that are on order: in a stock order that hasn't been Delivered or
     * Cancelled yet, wherever it was placed (Inventory, Orders, Reorder
     * Alerts). Once the delivery is received the item drops off on its own.
     *
     * @return array<string, string> item_id => so_id
     */
    public function openOrders(): array
    {
        if ($this->openOrderCache === null) {
            $this->openOrderCache = [];
            $rows = $this->db->table('so_item si')
                ->select('si.item_id, so.so_id, so.po_number')
                ->join('stock_order so', 'so.so_id = si.so_id')
                ->whereNotIn('so.status', ['Delivered', 'Cancelled'])
                ->orderBy('so.so_id', 'DESC')
                ->get()->getResultArray();
            foreach ($rows as $r) {
                $this->openOrderCache[$r['item_id']] ??= $r['so_id'];
                $this->openOrderLabels[$r['so_id']]   = StockOrderModel::label($r);
            }
        }

        return $this->openOrderCache;
    }

    public function groupRows(array $products): array
    {
        $openOrders = $this->openOrders();
        $groups = [];
        foreach ($products as $p) {
            $p['status'] ??= $this->getStatus($p);
            $p['open_so'] ??= $openOrders[$p['item_id']] ?? null;
            $key = $p['item_name'] . '|' . $p['category'];

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'item_name'   => $p['item_name'],
                    'category'    => $p['category'],
                    'variants'    => [],
                    'total_stock' => 0,
                ];
            }

            $groups[$key]['variants'][]   = $p;
            $groups[$key]['total_stock'] += (int) $p['current_stock'];
        }

        // Each item's sizes in natural size order (XS, S, M, L … ; 5, 5.5, 6 …), whatever order the
        // rows came in. usort is stable, and sizeKey() breaks equal keys by text, so this never varies.
        foreach ($groups as &$group) {
            usort($group['variants'], static fn (array $a, array $b): int => self::compareSizes($a['size'] ?? null, $b['size'] ?? null));
        }
        unset($group);

        // Worst size first; among sizes that need reordering, one that is NOT
        // already on order wins (it's the one that still needs action).
        $score = static fn (array $v): int => (self::STATUS_RANK[$v['status']['label']] ?? 0) * 2
            + (($v['status']['label'] === 'Reorder Now' && empty($v['open_so'])) ? 1 : 0);
        foreach ($groups as &$group) {
            $worst = 0;
            foreach ($group['variants'] as $i => $v) {
                if ($score($v) > $score($group['variants'][$worst])) {
                    $worst = $i;
                }
            }
            $target = $group['variants'][$worst];
            $group['worst_index'] = $worst;
            $group['status']      = $target['status'];
            // Every size that needs reordering is already on order.
            $group['on_order'] = $target['status']['label'] === 'Reorder Now' && ! empty($target['open_so']);
            $group['open_so']  = $group['on_order'] ? $target['open_so'] : null;
            $group['open_label'] = $group['open_so'] ? ($this->openOrderLabels[$group['open_so']] ?? $group['open_so']) : null; // shown; open_so stays the link key
        }
        unset($group);

        return array_values($groups);
    }

    /**
     * Items whose worst size needs reordering, split into those that still
     * need action and those already on order (pending delivery).
     *
     * The "needs" items are split again, per item, for the dashboard banner:
     *   out_of_stock     = a size that needs reordering and is NOT on order has nothing on hand
     *   at_reorder_point = every such size still has stock (at or below its reorder point)
     * so out_of_stock + at_reorder_point always equals needs.
     *
     * @return array{needs: int, on_order: int, out_of_stock: int, at_reorder_point: int}
     */
    public function reorderSummary(?array $products = null): array
    {
        $products ??= $this->where('is_active', 1)->findAll();

        $summary = ['needs' => 0, 'on_order' => 0, 'out_of_stock' => 0, 'at_reorder_point' => 0];
        foreach ($this->groupRows($products) as $group) {
            if ($group['status']['label'] !== 'Reorder Now') {
                continue;
            }
            if ($group['on_order']) {
                $summary['on_order']++;
                continue;
            }
            $summary['needs']++;

            $empty = false;
            foreach ($group['variants'] as $v) {
                if ($v['status']['label'] === 'Reorder Now' && empty($v['open_so']) && (int) $v['current_stock'] <= 0) {
                    $empty = true;
                    break;
                }
            }
            $summary[$empty ? 'out_of_stock' : 'at_reorder_point']++;
        }

        return $summary;
    }

    /**
     * The Reorder Alerts page's numbers, from the live status rule (never from
     * alert rows), so they always match Inventory:
     *   items    = Inventory's Reorder Now count (needs + on_order)
     *   needs    = items that still need action (dismissed ones included)
     *   on_order = items whose reordering sizes are all on order
     *   sizes    = size rows at Reorder Now
     *   at_zero  = size rows at Reorder Now with nothing on hand
     *
     * @return array{items: int, needs: int, on_order: int, sizes: int, at_zero: int}
     */
    public function reorderCounts(?array $products = null): array
    {
        $products ??= $this->where('is_active', 1)->findAll();

        // Only the two keys this page has always used (reorderSummary() has more, for the dashboard).
        $all     = $this->reorderSummary($products);
        $summary = ['needs' => $all['needs'], 'on_order' => $all['on_order']];
        $sizes   = 0;
        $atZero  = 0;
        foreach ($products as $p) {
            if ($this->getStatus($p)['label'] === 'Reorder Now') {
                $sizes++;
                if ((int) $p['current_stock'] <= 0) {
                    $atZero++;
                }
            }
        }

        return ['items' => $summary['needs'] + $summary['on_order'], 'sizes' => $sizes, 'at_zero' => $atZero] + $summary;
    }

    /**
     * Items per status (by each item's worst status). Same unit as the
     * category tabs, so In Stock + Low Stock + Reorder Now + Out of Stock =
     * All Items.
     *
     * @param array|null $products Active product rows (fetched when null).
     *
     * @return array{'In Stock': int, 'Low Stock': int, 'Reorder Now': int, 'Out of Stock': int}
     */
    public function statusCounts(?array $products = null): array
    {
        $products ??= $this->where('is_active', 1)->findAll();

        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->groupRows($products) as $group) {
            $label = $group['status']['label'];
            if (isset($counts[$label])) {
                $counts[$label]++;
            }
        }

        return $counts;
    }

    /*
     * The stock status rule. This is the ONE place it is defined: the browser
     * gets the same settings through statusRule() (assets/js/stock-status.js)
     * and help texts print LOW_STOCK_HELP / OUT_OF_STOCK_TIP. Checked in order:
     *
     *   Out of Stock (gray)  on hand 0 and ROP 0: no sales in the demand window
     *   Reorder Now  (red)   ROP > 0 and on hand <= ROP
     *   Low Stock    (amber) ROP > 0 and on hand <= ROP + max(LOW_STOCK_MIN_UNITS, ceil(ROP x LOW_STOCK_PCT))
     *   In Stock     (green) anything else (including ROP 0 with stock on hand)
     *
     * A size with ROP 0 is never Low Stock or Reorder Now: there is no
     * reorder point to be near.
     */
    public const LOW_STOCK_PCT       = 0.5;
    public const LOW_STOCK_MIN_UNITS = 2;

    /** Card / filter order. */
    public const STATUSES = ['In Stock', 'Low Stock', 'Reorder Now', 'Out of Stock'];

    public const LOW_STOCK_HELP   = 'Low Stock = within 50% above the reorder point (at least 2 units). Items without a reorder point are never Low Stock.';
    public const OUT_OF_STOCK_TIP = 'No sales in the last 2 years — reorder only if needed.';

    /** The highest on-hand count that is still Low Stock for this ROP. */
    public static function lowStockLimit(int $rop): int
    {
        return $rop + max(self::LOW_STOCK_MIN_UNITS, (int) ceil($rop * self::LOW_STOCK_PCT));
    }

    /** The rule's settings for the browser (window.STOCK_RULE). */
    public static function statusRule(): array
    {
        return [
            'lowStockPct'    => self::LOW_STOCK_PCT,
            'lowStockMin'    => self::LOW_STOCK_MIN_UNITS,
            'outOfStockTip'  => self::OUT_OF_STOCK_TIP,
        ];
    }

    /**
     * The Status column's (i) card: the four badges with one short line each. Owner Inventory
     * and the Procurement Report use this, so the two always match.
     */
    public const STATUS_HELP = [
        ['name' => 'In Stock', 'text' => 'Enough stock', 'dot' => 'green'],
        ['name' => 'Low Stock', 'text' => 'Getting close to Reorder At', 'dot' => 'amber'],
        ['name' => 'Reorder Now', 'text' => 'At or below Reorder At, time to order', 'dot' => 'red'],
        ['name' => 'Out of Stock', 'text' => 'None left', 'dot' => 'gray'],
    ];

    /** Badge / card / bar color for a status label. */
    public static function statusColor(string $label): string
    {
        return match ($label) {
            'Reorder Now'  => 'red',
            'Low Stock'    => 'amber',
            'Out of Stock' => 'gray',
            'Archived'     => 'archived',
            default        => 'green',
        };
    }

    /** Tooltip for a status badge ('' when it needs none). */
    public static function statusTitle(string $label): string
    {
        return $label === 'Out of Stock' ? self::OUT_OF_STOCK_TIP : '';
    }

    public function getStatus(array $product): array
    {
        $stock = (int) $product['current_stock'];
        $rop   = max(0, (int) ($product['manual_rop_warning'] ?? 0));

        // Nothing on hand and no demand in the window (the DSS engine gives
        // ROP 0): not a reorder signal, so it isn't counted as Reorder Now
        // or raised as a reorder alert.
        if ($stock <= 0 && $rop === 0) {
            return ['label' => 'Out of Stock', 'class' => 'status-out-of-stock'];
        }
        if ($rop === 0) {
            return ['label' => 'In Stock', 'class' => 'status-in-stock']; // no reorder point to be near
        }
        if ($stock <= $rop) {
            return ['label' => 'Reorder Now', 'class' => 'status-reorder'];
        }
        if ($stock <= self::lowStockLimit($rop)) {
            return ['label' => 'Low Stock', 'class' => 'status-low-stock'];
        }

        return ['label' => 'In Stock', 'class' => 'status-in-stock'];
    }
}