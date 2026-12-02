<?php

namespace App\Libraries;

use App\Models\InventoryLogModel;
use App\Models\NotificationModel;
use App\Models\ProductModel;
use App\Models\ReorderAlertModel;
use App\Models\ReorderNoticeModel;

/**
 * Auditing > Stock Count (tables stock_count, stock_count_line; see the CreateStockCount migration).
 *
 *  1. Start: an empty Draft covering all items, one category or chosen items.
 *  2. Count (blind): only the counted numbers are saved (a blank box = not counted, no line). The
 *     page never gets the system's numbers. Save draft keeps them on the server.
 *  3. Submit: the counted numbers are fixed for good. Each line takes the item's stock at that
 *     moment (expected_qty, on the locked product row), its unit cost and the newest inventory_log
 *     id. Any difference -> "Reasons needed"; none -> Pending (staff) or Applied (owner).
 *  4. Reasons: one per line with a difference (the counts can no longer change). Staff -> Pending
 *     ("Waiting for owner", the owner is notified in-app and by email); the owner's own count is
 *     applied at once (Applied).
 *  5. The owner approves (Approved) or rejects with a note (Rejected, stock unchanged).
 *
 * Applying writes each difference as a RELATIVE change (counted - expected) on the locked row, so
 * sales made after the count are kept, and one STOCK_COUNT inventory_log row per item with a
 * difference ("Count #N · <reason>"). It refuses, changing nothing, if any item would go below 0.
 * Every status change is a guarded move (UPDATE ... WHERE status = <from>), so it happens exactly
 * once; every form is saved once (OnceToken). An item can be in one open count only (UNIQUE
 * open_item_id).
 */
final class StockCount
{
    public const DRAFT    = 'Draft';
    public const REASONS  = 'Reasons needed';
    public const PENDING  = 'Pending';
    public const APPROVED = 'Approved';
    public const APPLIED  = 'Applied';
    public const REJECTED = 'Rejected';
    public const CANCELLED = 'Cancelled';

    public const OPEN = [self::DRAFT, self::REASONS, self::PENDING];

    /** Status as the pages show it. */
    public const LABELS = [
        self::DRAFT     => 'Draft',
        self::REASONS   => 'Reasons needed',
        self::PENDING   => 'Waiting for owner',
        self::APPROVED  => 'Approved',
        self::APPLIED   => 'Applied',
        self::REJECTED  => 'Rejected',
        self::CANCELLED => 'Cancelled',
    ];

    public const SCOPES = ['all' => 'All items', 'category' => 'Category', 'chosen' => 'Chosen items'];

    public const ALREADY_SUBMITTED = 'This count was already submitted. Start a recount if a number was wrong.';
    public const MAX_QTY           = 100000;
    public const MAX_REASON        = 200;

    // ------------------------------------------------------------------ reading

    public static function find(int $countId): ?array
    {
        $row = db_connect()->table('stock_count c')
            ->select('c.*, u.full_name AS counted_by_name, r.full_name AS reviewed_by_name')
            ->join('users u', 'u.user_id = c.counted_by', 'left')
            ->join('users r', 'r.user_id = c.reviewed_by', 'left')
            ->where('c.count_id', $countId)->get()->getRowArray();

        return $row ?: null;
    }

    /** The count's lines with the item's name, size, category and today's stock and cost. */
    public static function lines(int $countId): array
    {
        $lines = db_connect()->table('stock_count_line l')
            ->select('l.*, p.item_name, p.size, p.category, p.current_stock, p.unit_cost AS cost_now')
            ->join('products p', 'p.item_id = l.item_id', 'left')
            ->where('l.count_id', $countId)->get()->getResultArray();

        return self::sortItems($lines);
    }

    /**
     * Counts for the list, newest first: everyone's (owner) or one user's (staff).
     * Each row: items, variance in pieces and pesos, and for a pending count the movements since.
     */
    public static function listFor(?int $userId, int $limit = 50): array
    {
        $db = db_connect();
        $q  = $db->table('stock_count c')
            ->select('c.*, u.full_name AS counted_by_name')
            ->join('users u', 'u.user_id = c.counted_by', 'left')
            ->where('c.status !=', self::CANCELLED)
            ->orderBy('c.count_id', 'DESC')->limit($limit);
        if ($userId !== null) {
            $q->where('c.counted_by', $userId);
        }
        $counts = $q->get()->getResultArray();
        if ($counts === []) {
            return [];
        }

        $ids   = array_column($counts, 'count_id');
        $lines = $db->table('stock_count_line')->whereIn('count_id', $ids)->get()->getResultArray();
        $by    = [];
        foreach ($lines as $l) {
            $by[$l['count_id']][] = $l;
        }
        foreach ($counts as &$c) {
            $mine           = $by[$c['count_id']] ?? [];
            $c['items']     = count($mine);
            $c['variance']  = self::totals($mine);
            $c['movements'] = $c['status'] === self::PENDING ? self::movementsSince($mine)['total'] : 0;
        }

        return $counts;
    }

    /** [pieces, pesos] of the submitted lines' differences. */
    public static function totals(array $lines): array
    {
        $pcs = 0;
        $php = 0.0;
        foreach ($lines as $l) {
            if ((int) ($l['submitted'] ?? 0) !== 1) {
                continue;
            }
            $d    = self::variance($l);
            $pcs += $d;
            $php += $d * (float) $l['unit_cost'];
        }

        return ['pcs' => $pcs, 'php' => round($php, 2)];
    }

    public static function variance(array $line): int
    {
        return (int) $line['counted_qty'] - (int) $line['expected_qty'];
    }

    /**
     * Stock movements of the count's items since it was submitted.
     *
     * @return array{total: int, types: array<string, int>}
     */
    public static function movementsSince(array $lines): array
    {
        $db    = db_connect();
        $types = [];
        $total = 0;
        foreach ($lines as $l) {
            if ((int) ($l['submitted'] ?? 0) !== 1) {
                continue;
            }
            $q = $db->table('inventory_log')->select('log_type')->where('item_id', $l['item_id']);
            if ($l['last_log_id'] !== null) {
                $q->where('log_id >', (int) $l['last_log_id']);
            }
            foreach ($q->get()->getResultArray() as $m) {
                $types[$m['log_type']] = ($types[$m['log_type']] ?? 0) + 1;
                $total++;
            }
        }

        return ['total' => $total, 'types' => $types];
    }

    /** Items in an open count other than $exceptCount: item_id => count_id. */
    public static function openItems(?int $exceptCount = null): array
    {
        $q = db_connect()->table('stock_count_line')->select('item_id, count_id')->where('open_item_id IS NOT NULL', null, false);
        if ($exceptCount !== null) {
            $q->where('count_id !=', $exceptCount);
        }

        return array_column($q->get()->getResultArray(), 'count_id', 'item_id');
    }

    /** Active items in the count's scope (no stock numbers: blind), by name then size. */
    public static function scopeItems(array $count): array
    {
        $q = db_connect()->table('products')->select('item_id, item_name, size, category')->where('is_active', 1);
        if ($count['scope'] === 'category') {
            $q->where('category', (string) $count['category']);
        }

        return self::sortItems($q->get()->getResultArray());
    }

    public static function categories(): array
    {
        $rows = db_connect()->table('products')->distinct()->select('category')->where('is_active', 1)->where('category IS NOT NULL', null, false)->orderBy('category')->get()->getResultArray();

        return array_values(array_filter(array_column($rows, 'category'), static fn ($c) => trim((string) $c) !== ''));
    }

    /** "Clothes · 4 items", "All items · 12 items", "Chosen · 2 items". */
    public static function covers(array $count, int $items): string
    {
        $scope = match ($count['scope']) {
            'category' => (string) $count['category'],
            'chosen'   => 'Chosen',
            default    => 'All items',
        };

        return $scope . ' · ' . $items . ' ' . ($items === 1 ? 'item' : 'items');
    }

    // ------------------------------------------------------------------ writing

    /**
     * A new empty draft. The same form sent twice opens the first draft (OnceToken).
     *
     * @return array{id?: int, error?: string}
     */
    public static function start(int $userId, string $role, string $scope, ?string $category, ?string $onceKey = null): array
    {
        if (! isset(self::SCOPES[$scope])) {
            $scope = 'all';
        }
        if ($scope === 'category' && ! in_array($category, self::categories(), true)) {
            return ['error' => 'Pick a category to count.'];
        }
        if ($earlier = OnceToken::used($onceKey)) {
            return ['id' => (int) $earlier['result_id']];
        }
        $db = db_connect();
        $db->transStart();
        if ($earlier = OnceToken::claim($onceKey, 'stock_count_start', $userId)) {
            return ['id' => (int) $earlier['result_id']];
        }
        $now = date('Y-m-d H:i:s');
        $db->table('stock_count')->insert([
            'scope' => $scope, 'category' => $scope === 'category' ? $category : null, 'status' => self::DRAFT,
            'counted_by' => $userId, 'counted_role' => $role, 'started_at' => $now, 'updated_at' => $now,
        ]);
        $id = (int) $db->insertID();
        OnceToken::complete($onceKey, 'stock_count', $id);
        $db->transComplete();

        return $db->transStatus() ? ['id' => $id] : ['error' => 'Starting the count failed. Please try again.'];
    }

    /**
     * A draft's scope chip: the scope changes; counts typed for items outside the new scope are dropped.
     *
     * @return array{removed?: int, error?: string}
     */
    public static function changeScope(array $count, int $userId, string $scope, ?string $category): array
    {
        if ($error = self::refuseDraft($count, $userId)) {
            return ['error' => $error];
        }
        if (! isset(self::SCOPES[$scope])) {
            return ['error' => 'Unknown scope.'];
        }
        if ($scope === 'category' && ! in_array($category, self::categories(), true)) {
            return ['error' => 'Pick a category to count.'];
        }
        $db = db_connect();
        $db->table('stock_count')->where('count_id', $count['count_id'])->where('status', self::DRAFT)
            ->update(['scope' => $scope, 'category' => $scope === 'category' ? $category : null, 'updated_at' => date('Y-m-d H:i:s')]);

        $removed = 0;
        if ($scope === 'category') {
            $keep = array_column(self::scopeItems(['scope' => 'category', 'category' => $category]), 'item_id');
            $q    = $db->table('stock_count_line')->where('count_id', $count['count_id'])->where('submitted', 0);
            if ($keep !== []) {
                $q->whereNotIn('item_id', $keep);
            }
            $q->delete();
            $removed = $db->affectedRows();
        }

        return ['removed' => $removed];
    }

    /**
     * Saves a draft's typed counts (item_id => '' | number). Blank removes a line.
     *
     * @return array{saved?: int, skipped?: array<string, int>, error?: string}
     */
    public static function saveDraft(array $count, int $userId, array $typed, ?string $onceKey): array
    {
        $db = db_connect();
        $db->transStart();
        if (OnceToken::claim($onceKey, 'stock_count_draft', $userId)) {
            return ['repeat' => true, 'saved' => 0, 'skipped' => []];
        }
        $fresh = self::find((int) $count['count_id']);
        if ($error = self::refuseDraft($fresh ?? $count, $userId)) {
            $db->transRollback();

            return ['error' => $error];
        }
        $result = self::writeCounts($fresh, $typed);
        if (isset($result['error'])) {
            $db->transRollback();

            return $result;
        }
        $db->table('stock_count')->where('count_id', $fresh['count_id'])->update(['updated_at' => date('Y-m-d H:i:s')]);
        OnceToken::complete($onceKey, 'stock_count', (int) $fresh['count_id']);
        $db->transComplete();
        if (! $db->transStatus()) {
            return ['error' => 'Saving failed (someone may have just counted one of these items). Nothing was changed; please try again.'];
        }

        return $result;
    }

    /**
     * Submits a draft: saves the typed counts, then fixes them for good (blind snapshot of the expected
     * numbers on the locked product rows). A count that is no longer a draft is refused.
     *
     * @return array{status?: string, skipped?: array<string, int>, error?: string, repeat?: bool}
     */
    public static function submit(array $count, int $userId, string $role, array $typed, ?string $onceKey): array
    {
        $db = db_connect();
        $db->transStart();
        if (OnceToken::claim($onceKey, 'stock_count_submit', $userId)) {
            return ['repeat' => true];
        }
        $fresh = self::find((int) $count['count_id']);
        if ($error = self::refuseDraft($fresh ?? $count, $userId)) {
            $db->transRollback();

            return ['error' => $error];
        }
        $written = self::writeCounts($fresh, $typed);
        if (isset($written['error'])) {
            $db->transRollback();

            return $written;
        }

        $lines = $db->table('stock_count_line')->where('count_id', $fresh['count_id'])->get()->getResultArray();
        if ($lines === []) {
            $db->transRollback();

            return ['error' => 'Enter at least one count before submitting.'] + $written;
        }

        $ids    = array_column($lines, 'item_id');
        $locked = (new ProductModel())->lockRows($ids);
        $lastId = array_column($db->table('inventory_log')->select('item_id')->selectMax('log_id', 'last_id')->whereIn('item_id', $ids)->groupBy('item_id')->get()->getResultArray(), 'last_id', 'item_id');

        $differences = 0;
        foreach ($lines as $l) {
            $p        = $locked[$l['item_id']] ?? ['current_stock' => 0, 'unit_cost' => 0];
            $expected = (int) $p['current_stock'];
            $differences += (int) $l['counted_qty'] !== $expected ? 1 : 0;
            $db->table('stock_count_line')->where('line_id', $l['line_id'])->update([
                'expected_qty' => $expected,
                'unit_cost'    => round((float) $p['unit_cost'], 2),
                'last_log_id'  => isset($lastId[$l['item_id']]) ? (int) $lastId[$l['item_id']] : null,
                'submitted'    => 1,
            ]);
        }

        $now    = date('Y-m-d H:i:s');
        $owner  = $role === 'Admin';
        $status = $differences > 0 ? self::REASONS : ($owner ? self::APPLIED : self::PENDING);
        $set    = ['submitted_at' => $now, 'updated_at' => $now];
        if ($status !== self::REASONS) {
            $set['sent_at'] = $now;
        }
        if ($status === self::APPLIED) {
            $set += ['reviewed_by' => $userId, 'reviewed_at' => $now];
        }
        if (! self::move((int) $fresh['count_id'], self::DRAFT, $status, $set)) {
            $db->transRollback();

            return ['error' => self::ALREADY_SUBMITTED];
        }
        if ($status === self::APPLIED) {
            self::close((int) $fresh['count_id']); // nothing to change in stock
        }
        OnceToken::complete($onceKey, 'stock_count', (int) $fresh['count_id']);
        $db->transComplete();
        if (! $db->transStatus()) {
            return ['error' => 'Submitting failed and nothing was changed. Please try again.'];
        }

        if ($status === self::PENDING) {
            self::notifyOwner(self::find((int) $fresh['count_id']));
        }

        return ['status' => $status] + $written;
    }

    /**
     * The reasons for the lines with a difference (line_id => text). Every such line needs one.
     * Staff: the count goes to the owner (Pending). The owner's own count is applied at once.
     *
     * @return array{status?: string, error?: string, missing?: int, repeat?: bool}
     */
    public static function sendReasons(array $count, int $userId, string $role, array $reasons, ?string $onceKey): array
    {
        $db = db_connect();
        $db->transStart();
        if (self::lockCount((int) $count['count_id']) === false) { // first: before claim()'s read fixes the snapshot (auto-save waits for us, or we for it)
            $db->transRollback();

            return ['error' => 'Saving failed and nothing was changed. Please try again.'];
        }
        if (OnceToken::claim($onceKey, 'stock_count_reasons', $userId)) {
            return ['repeat' => true];
        }
        $fresh = self::find((int) $count['count_id']);
        if (! $fresh || $fresh['status'] !== self::REASONS) {
            $db->transRollback();

            return ['error' => 'The reasons for this count were already sent.'];
        }
        if ((int) $fresh['counted_by'] !== $userId) {
            $db->transRollback();

            return ['error' => 'Only the person who counted can add the reasons.'];
        }

        $missing = 0;
        foreach ($db->table('stock_count_line')->where('count_id', $fresh['count_id'])->get()->getResultArray() as $l) {
            if (self::variance($l) === 0) {
                continue;
            }
            $text = self::cleanReason($reasons[$l['line_id']] ?? '');
            if ($text === '') {
                $missing++;
            }
            if ($text !== (string) ($l['reason'] ?? '')) {
                $db->table('stock_count_line')->where('line_id', $l['line_id'])->update(['reason' => $text === '' ? null : $text]);
            }
        }
        if ($missing > 0) {
            // The typed reasons are kept; the count stays "Reasons needed".
            OnceToken::complete($onceKey, 'stock_count', (int) $fresh['count_id']);
            $db->transComplete();

            return ['error' => 'Add a reason for every item with a difference (' . $missing . ' missing).', 'missing' => $missing];
        }

        $now = date('Y-m-d H:i:s');
        if ($role === 'Admin') {
            if (! self::move((int) $fresh['count_id'], self::REASONS, self::APPLIED, ['sent_at' => $now, 'reviewed_by' => $userId, 'reviewed_at' => $now, 'updated_at' => $now])) {
                $db->transRollback();

                return ['error' => 'The reasons for this count were already sent.'];
            }
            $applied = self::apply($fresh, $userId);
            if (isset($applied['error'])) {
                $db->transRollback();

                return $applied;
            }
            $status = self::APPLIED;
        } else {
            if (! self::move((int) $fresh['count_id'], self::REASONS, self::PENDING, ['sent_at' => $now, 'updated_at' => $now])) {
                $db->transRollback();

                return ['error' => 'The reasons for this count were already sent.'];
            }
            $status = self::PENDING;
        }
        OnceToken::complete($onceKey, 'stock_count', (int) $fresh['count_id']);
        $db->transComplete();
        if (! $db->transStatus()) {
            return ['error' => 'Saving failed and nothing was changed. Please try again.'];
        }

        if ($status === self::PENDING) {
            self::notifyOwner(self::find((int) $fresh['count_id']));
        } else {
            self::afterStockChange((int) $fresh['count_id']);
        }

        return ['status' => $status];
    }

    /** @return array{status?: string, error?: string, repeat?: bool} */
    /**
     * Auto-save of one reason (the differences screen, while the count is 'Reasons needed'). Only the
     * person who counted, only a line with a difference. No one-time key: saving the same text
     * again changes nothing, and Send's key is never touched. The count row is locked first, like
     * sendReasons(), so a late auto-save after Send finds the new status and is refused.
     *
     * @return array{saved?: true, line_id?: int, reason?: string, missing?: int, needed?: int, error?: string, code?: int}
     */
    public static function saveReason(int $countId, int $userId, int $lineId, mixed $reason): array
    {
        $db = db_connect();
        $db->transStart();
        $locked = self::lockCount($countId);
        $refuse = static function (string $error, int $code) use ($db): array {
            $db->transRollback();

            return ['error' => $error, 'code' => $code];
        };
        if ($locked === false) {
            return $refuse('The count is busy. Please try again.', 503);
        }
        if ($locked === null || $locked['status'] === self::CANCELLED) {
            return $refuse('Stock count not found.', 404);
        }
        if ((int) $locked['counted_by'] !== $userId) {
            return $refuse('Only the person who counted can add the reasons.', 403);
        }
        if ($locked['status'] !== self::REASONS) {
            return $refuse('The reasons for this count were already sent. They can no longer be changed.', 409);
        }
        $lines = $db->table('stock_count_line')->where('count_id', $countId)->get()->getResultArray();
        $line  = null;
        foreach ($lines as $l) {
            if ((int) $l['line_id'] === $lineId) {
                $line = $l;
            }
        }
        if ($line === null || self::variance($line) === 0) {
            return $refuse('This line has no difference to explain.', 422);
        }

        $text = self::cleanReason($reason);
        if ($text !== (string) ($line['reason'] ?? '')) {
            $db->table('stock_count_line')->where('line_id', $lineId)->update(['reason' => $text === '' ? null : $text]);
            $db->table('stock_count')->where('count_id', $countId)->update(['updated_at' => date('Y-m-d H:i:s')]);
        }
        $db->transComplete();
        if (! $db->transStatus()) {
            return ['error' => 'Saving failed. Please try again.', 'code' => 500];
        }

        $needed = $missing = 0;
        foreach ($lines as $l) {
            if (self::variance($l) !== 0) {
                $needed++;
                $now = (int) $l['line_id'] === $lineId ? $text : trim((string) $l['reason']);
                $missing += $now === '' ? 1 : 0;
            }
        }

        return ['saved' => true, 'line_id' => $lineId, 'reason' => $text, 'missing' => $missing, 'needed' => $needed];
    }

    /** A reason as it is stored: spaces collapsed, trimmed, at most MAX_REASON characters. */
    public static function cleanReason(mixed $reason): string
    {
        $text = is_string($reason) || is_numeric($reason) ? (string) $reason : '';

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, self::MAX_REASON);
    }

    /**
     * Inside the caller's transaction: locks the count's row (MySQL: SELECT ... FOR UPDATE) and
     * returns it as it is now. sendReasons() and saveReason() both take it first, so they run one
     * after the other. SQLite (the tests) has no row locks: its writes are serialised anyway.
     * null: no such count. false: the lock could not be taken (e.g. a lock wait timeout; inside
     * transStart() a failed query returns false instead of throwing): the caller rolls back.
     */
    private static function lockCount(int $countId): array|false|null
    {
        $db  = db_connect();
        $sql = $db->table('stock_count')->where('count_id', $countId)->getCompiledSelect();
        if ($db->getPlatform() === 'MySQLi') {
            $sql .= ' FOR UPDATE';
        }
        $result = $db->query($sql);

        return $result === false ? false : ($result->getRowArray() ?: null);
    }

    public static function approve(int $countId, int $userId, string $role, ?string $onceKey): array
    {
        if ($role !== 'Admin') {
            return ['error' => 'Only the owner can approve a stock count.'];
        }
        $db = db_connect();
        $db->transStart();
        if (OnceToken::claim($onceKey, 'stock_count_approve', $userId)) {
            return ['repeat' => true];
        }
        $count = self::find($countId);
        $now   = date('Y-m-d H:i:s');
        if (! $count || ! self::move($countId, self::PENDING, self::APPROVED, ['reviewed_by' => $userId, 'reviewed_at' => $now, 'updated_at' => $now])) {
            $db->transRollback();

            return ['error' => 'This count was already reviewed.'];
        }
        $applied = self::apply($count, $userId);
        if (isset($applied['error'])) {
            $db->transRollback();

            return $applied;
        }
        OnceToken::complete($onceKey, 'stock_count', $countId);
        $db->transComplete();
        if (! $db->transStatus()) {
            return ['error' => 'Approving failed and nothing was changed. Please try again.'];
        }
        self::afterStockChange($countId);

        return ['status' => self::APPROVED];
    }

    /** Rejects a pending count (or one still waiting for reasons) with a note. Stock is not changed. */
    public static function reject(int $countId, int $userId, string $role, string $note, ?string $onceKey): array
    {
        if ($role !== 'Admin') {
            return ['error' => 'Only the owner can reject a stock count.'];
        }
        $note = mb_substr(trim(preg_replace('/\s+/u', ' ', $note)), 0, 255);
        if ($note === '') {
            return ['error' => 'Add a note saying why the count is rejected.', 'code' => 422];
        }
        $db = db_connect();
        $db->transStart();
        if (OnceToken::claim($onceKey, 'stock_count_reject', $userId)) {
            return ['repeat' => true];
        }
        $now   = date('Y-m-d H:i:s');
        $set   = ['reviewed_by' => $userId, 'reviewed_at' => $now, 'review_note' => $note, 'updated_at' => $now];
        $moved = self::move($countId, self::PENDING, self::REJECTED, $set) || self::move($countId, self::REASONS, self::REJECTED, $set);
        if (! $moved) {
            $db->transRollback();
            // Still open: the row was busy (e.g. reasons being sent at that moment), not reviewed.
            $now = self::find($countId);

            return $now !== null && in_array($now['status'], [self::PENDING, self::REASONS], true)
                ? ['error' => 'The count is busy right now. Please press Reject count again.', 'code' => 503]
                : ['error' => 'This count was already reviewed.', 'code' => 409];
        }
        self::close($countId);
        OnceToken::complete($onceKey, 'stock_count', $countId);
        $db->transComplete();

        return $db->transStatus() ? ['status' => self::REJECTED] : ['error' => 'Rejecting failed. Please try again.'];
    }

    /** Cancels one's own draft: its lines go, the items are free again. */
    public static function cancel(array $count, int $userId, ?string $onceKey): array
    {
        $db = db_connect();
        $db->transStart();
        if (OnceToken::claim($onceKey, 'stock_count_cancel', $userId)) {
            return ['repeat' => true];
        }
        $fresh = self::find((int) $count['count_id']);
        if ($error = self::refuseDraft($fresh ?? $count, $userId)) {
            $db->transRollback();

            return ['error' => $error];
        }
        $db->table('stock_count_line')->where('count_id', $fresh['count_id'])->where('submitted', 0)->delete();
        self::move((int) $fresh['count_id'], self::DRAFT, self::CANCELLED, ['updated_at' => date('Y-m-d H:i:s')]);
        OnceToken::complete($onceKey, 'stock_count', (int) $fresh['count_id']);
        $db->transComplete();

        return $db->transStatus() ? ['status' => self::CANCELLED] : ['error' => 'Cancelling failed. Please try again.'];
    }

    // ------------------------------------------------------------------ internals

    private static function refuseDraft(?array $count, int $userId): ?string
    {
        if (! $count) {
            return 'Stock count not found.';
        }
        if ($count['status'] === self::CANCELLED) {
            return 'This count was cancelled. Start a new count.';
        }
        if ($count['status'] !== self::DRAFT) {
            return self::ALREADY_SUBMITTED;
        }
        if ((int) $count['counted_by'] !== $userId) {
            return 'Only the person who started this count can change it.';
        }

        return null;
    }

    /**
     * Writes typed counts into a draft. Items outside the scope or not active are ignored; items in
     * another open count are skipped (and reported).
     *
     * @return array{saved?: int, skipped?: array<string, int>, error?: string}
     */
    private static function writeCounts(array $count, array $typed): array
    {
        $db      = db_connect();
        $inScope = array_flip(array_column(self::scopeItems($count), 'item_id'));
        $elsewhere = self::openItems((int) $count['count_id']);
        $existing  = array_column($db->table('stock_count_line')->where('count_id', $count['count_id'])->get()->getResultArray(), null, 'item_id');

        $clean = [];
        foreach ($typed as $itemId => $value) {
            $itemId = (string) $itemId;
            if (! isset($inScope[$itemId])) {
                continue;
            }
            $value = trim(str_replace([',', ' '], '', (string) $value));
            if ($value === '') {
                $clean[$itemId] = null;

                continue;
            }
            if (! preg_match('/^\d{1,6}$/', $value) || (int) $value > self::MAX_QTY) {
                return ['error' => 'Counts are whole numbers from 0 to ' . number_format(self::MAX_QTY) . '. Nothing was saved.'];
            }
            $clean[$itemId] = (int) $value;
        }

        $saved   = 0;
        $skipped = [];
        foreach ($clean as $itemId => $qty) {
            $line = $existing[$itemId] ?? null;
            if ($qty === null) {
                if ($line) {
                    $db->table('stock_count_line')->where('line_id', $line['line_id'])->where('submitted', 0)->delete();
                }

                continue;
            }
            if (isset($elsewhere[$itemId])) {
                $skipped[$itemId] = (int) $elsewhere[$itemId];

                continue;
            }
            if ($line) {
                if ((int) $line['counted_qty'] !== $qty) {
                    $db->table('stock_count_line')->where('line_id', $line['line_id'])->where('submitted', 0)->update(['counted_qty' => $qty]);
                }
            } else {
                $db->table('stock_count_line')->insert(['count_id' => $count['count_id'], 'item_id' => $itemId, 'counted_qty' => $qty, 'submitted' => 0, 'open_item_id' => $itemId]);
            }
            $saved++;
        }

        return ['saved' => $saved, 'skipped' => $skipped];
    }

    /** The guarded status change: true when this request made it (exactly once). */
    private static function move(int $countId, string $from, string $to, array $set = []): bool
    {
        $db = db_connect();
        $db->table('stock_count')->where('count_id', $countId)->where('status', $from)->update(['status' => $to] + $set);

        return $db->affectedRows() === 1;
    }

    /** The count is closed: its items can be counted again. */
    private static function close(int $countId): void
    {
        db_connect()->table('stock_count_line')->where('count_id', $countId)->update(['open_item_id' => null]);
    }

    /**
     * Inside the caller's transaction: each difference as a relative change on the locked row, one
     * STOCK_COUNT log row per item. Refuses (the caller rolls back) if an item would go below 0.
     *
     * @return array{changed?: int, error?: string}
     */
    private static function apply(array $count, int $userId): array
    {
        $db    = db_connect();
        $lines = array_values(array_filter(
            $db->table('stock_count_line')->where('count_id', $count['count_id'])->get()->getResultArray(),
            static fn ($l) => self::variance($l) !== 0
        ));
        $products = new ProductModel();
        $locked   = $products->lockRows(array_column($lines, 'item_id'));

        $below = [];
        foreach ($lines as $l) {
            $now = (int) ($locked[$l['item_id']]['current_stock'] ?? 0);
            if ($now + self::variance($l) < 0) {
                $below[] = ProductModel::nameWithSize($locked[$l['item_id']] ?? ['item_name' => $l['item_id']]) . " ({$now} now, " . self::signed(self::variance($l)) . ')';
            }
        }
        if ($below !== []) {
            return ['error' => 'Not applied: stock would go below 0 for ' . implode(', ', $below) . '. Nothing was changed; reject the count and recount.'];
        }

        $log = new InventoryLogModel();
        foreach ($lines as $l) {
            $delta    = self::variance($l);
            $newStock = $products->changeStock((string) $l['item_id'], $delta);
            if ($newStock === null) {
                return ['error' => 'Not applied: the stock of ' . $l['item_id'] . ' changed while approving. Nothing was changed; please try again.'];
            }
            $note = 'Count #' . $count['count_id'] . (trim((string) $l['reason']) !== '' ? ' · ' . trim((string) $l['reason']) : '');
            $log->record((string) $l['item_id'], $userId, 'STOCK_COUNT', $delta, $newStock, null, mb_substr($note, 0, 255));
        }
        self::close((int) $count['count_id']);

        return ['changed' => count($lines)];
    }

    /** After stock changed: reorder notices and alerts follow the new numbers (as the other stock writers do). */
    private static function afterStockChange(int $countId): void
    {
        $ids = array_column(db_connect()->table('stock_count_line')->select('item_id')->where('count_id', $countId)->get()->getResultArray(), 'item_id');
        if ($ids === []) {
            return;
        }
        try {
            (new ReorderNoticeModel())->clearResolved($ids);
            (new ReorderAlertModel())->syncFromLiveInventory();
        } catch (\Throwable $e) {
            log_message('error', 'Stock count #' . $countId . ': reorder sync failed: ' . $e->getMessage());
        }
    }

    /** In-app notification and email to the owner. A failure is logged, never thrown (the count is saved). */
    private static function notifyOwner(?array $count): void
    {
        if (! $count) {
            return;
        }
        $lines = self::lines((int) $count['count_id']);
        $t     = self::totals($lines);
        $who   = (string) ($count['counted_by_name'] ?? 'A staff member');
        $title = 'Stock count #' . $count['count_id'] . ' is waiting for your approval';
        $msg   = $who . ' counted ' . self::covers($count, count($lines)) . '. Difference: ' . self::signed($t['pcs']) . ' pcs (₱' . number_format($t['php'], 2) . ' at cost).';

        try {
            (new NotificationModel())->push('Admin', 'Stock count', $title, $msg, null, 'staff_activity', '/admin/auditing/count/' . $count['count_id']);
        } catch (\Throwable $e) {
            log_message('error', 'Stock count notification failed: ' . $e->getMessage());
        }
        try {
            (new EmailNotifier())->toRole('Admin', $title, $msg . "\n\nReview it in Auditing > Stock Count: " . site_url('admin/auditing/count/' . $count['count_id']));
        } catch (\Throwable $e) {
            log_message('error', 'Stock count email failed: ' . $e->getMessage());
        }
    }

    public static function signed(int|float $n, int $decimals = 0): string
    {
        $text = number_format(abs($n), $decimals);

        return $n > 0 ? '+' . $text : ($n < 0 ? '-' . $text : $text);
    }

    private static function sortItems(array $rows): array
    {
        usort($rows, static fn ($a, $b) => [mb_strtolower((string) $a['item_name']), ProductModel::sizeKey($a['size'] ?? null), (string) $a['item_id']]
            <=> [mb_strtolower((string) $b['item_name']), ProductModel::sizeKey($b['size'] ?? null), (string) $b['item_id']]);

        return $rows;
    }
}
