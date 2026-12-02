<?php

namespace App\Controllers;

use App\Libraries\AccountingReports;
use App\Libraries\CashCount;
use App\Libraries\OnceToken;
use App\Libraries\StockCard;
use App\Libraries\StockCount;
use App\Libraries\Toast;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Auditing (B3), the same actions for the owner's Auditing page and the staff screens under Log
 * Transaction: Stock Card, Stock Count, Cash Count. Each controller says where it is (auditBase())
 * and how a page is drawn (auditView()). The owner-only actions (approve, reject, settings) live in
 * Admin\AuditingController, behind the admin route group; the libraries check the role again.
 */
trait AuditingActions
{
    /** 'admin' or 'staff'. */
    abstract protected function auditBase(): string;

    /** Draws one Auditing screen ('card', 'counts', 'count_entry', 'count_review', 'cash'). */
    abstract protected function auditView(string $screen, array $data): string;

    protected function isOwner(): bool
    {
        return $this->auditBase() === 'admin';
    }

    protected function userId(): int
    {
        return (int) session()->get('user_id');
    }

    protected function role(): string
    {
        return (string) session()->get('role');
    }

    protected function url(string $path = ''): string
    {
        return '/' . $this->auditBase() . '/auditing' . ($path !== '' ? '/' . $path : '');
    }

    /** Where each screen is (the owner's are tabs of one page; staff have one screen each). */
    protected function screenUrl(string $screen): string
    {
        if ($this->isOwner()) {
            return $this->url() . ($screen === 'card' ? '?tab=card' : ($screen === 'cash' ? '?tab=cash' : '?tab=count'));
        }

        return $this->url(['card' => 'stock-card', 'cash' => 'cash-count'][$screen] ?? 'stock-count');
    }

    // ------------------------------------------------------------------ stock card

    protected function cardData(): array
    {
        [$from, $to] = AccountingReports::range($this->request->getGet('from'), $this->request->getGet('to'));
        $itemId      = trim((string) $this->request->getGet('item'));
        $card        = $itemId !== '' ? StockCard::build($itemId, $from, $to, ! $this->isOwner()) : null;

        return [
            'from'    => $from,
            'to'      => $to,
            'itemId'  => $card ? $itemId : '',
            'card'    => $card,
            'notFound' => $itemId !== '' && $card === null,
            'items'   => StockCard::items(),
            'goLive'  => StockCard::goLive(),
        ];
    }

    public function cardPdf()
    {
        $data = $this->cardData();
        if (! $data['card']) {
            return redirect()->to($this->screenUrl('card'))->with('toast', Toast::error('Pick an item first', 'Choose the item whose stock card you want to export.'));
        }
        @ini_set('memory_limit', '512M');

        $options = new \Dompdf\Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->setPaper('a4', 'landscape');
        $dompdf->loadHtml(view('reports/stock_card_pdf', $data + ['generatedAt' => date('M j, Y g:i A')]));
        $dompdf->render();

        return $this->response
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $this->cardFileName($data) . '.pdf"')
            ->setBody($dompdf->output());
    }

    public function cardCsv()
    {
        $data = $this->cardData();
        if (! $data['card']) {
            return redirect()->to($this->screenUrl('card'))->with('toast', Toast::error('Pick an item first', 'Choose the item whose stock card you want to export.'));
        }

        return $this->response
            ->setHeader('Content-Type', 'text/csv; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $this->cardFileName($data) . '.csv"')
            ->setBody(StockCard::csv($data['card']));
    }

    private function cardFileName(array $data): string
    {
        return 'stock-card-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $data['itemId']) . '-' . $data['from'] . '-to-' . $data['to'];
    }

    // ------------------------------------------------------------------ stock count

    protected function countsData(): array
    {
        return [
            'counts'     => StockCount::listFor($this->isOwner() ? null : $this->userId()),
            'categories' => StockCount::categories(),
            'me'         => $this->userId(),   // the list's action button: your own count vs. a staff count
        ];
    }

    public function startCount(): RedirectResponse
    {
        $result = StockCount::start($this->userId(), $this->role(), (string) $this->request->getPost('scope'), $this->request->getPost('category'), OnceToken::key($this->request));
        if (isset($result['error'])) {
            return redirect()->to($this->screenUrl('counts'))->with('toast', Toast::error("Couldn't start the count", $result['error']));
        }

        return redirect()->to($this->url('count/' . $result['id']));
    }

    /** The count, if this user may see it (owner: any; staff: their own). */
    protected function visibleCount(int $countId): ?array
    {
        $count = StockCount::find($countId);
        if (! $count || $count['status'] === StockCount::CANCELLED) {
            return null;
        }
        if (! $this->isOwner() && (int) $count['counted_by'] !== $this->userId()) {
            return null;
        }

        return $count;
    }

    private function noCount(): RedirectResponse
    {
        return redirect()->to($this->screenUrl('counts'))->with('toast', Toast::error('Stock count not found', 'It may have been cancelled.'));
    }

    /** The counting page. Once the count is submitted it always goes to the differences screen. */
    public function showCount($countId)
    {
        $count = $this->visibleCount((int) $countId);
        if (! $count) {
            return $this->noCount();
        }
        if ($count['status'] !== StockCount::DRAFT || (int) $count['counted_by'] !== $this->userId()) {
            return redirect()->to($this->url('count/' . $count['count_id'] . '/review'));
        }

        $typed = array_column(StockCount::lines((int) $count['count_id']), 'counted_qty', 'item_id');

        return $this->auditView('count_entry', [
            'count'      => $count,
            'items'      => StockCount::scopeItems($count),
            'typed'      => $typed,
            'elsewhere'  => StockCount::openItems((int) $count['count_id']),
            'categories' => StockCount::categories(),
        ]);
    }

    /** The differences screen (reasons, owner review, result). A draft goes back to counting. */
    public function reviewCount($countId)
    {
        $count = $this->visibleCount((int) $countId);
        if (! $count) {
            return $this->noCount();
        }
        if ($count['status'] === StockCount::DRAFT) {
            if ((int) $count['counted_by'] === $this->userId()) {
                return redirect()->to($this->url('count/' . $count['count_id']));
            }
        }
        $lines = StockCount::lines((int) $count['count_id']);

        return $this->auditView('count_review', [
            'count'     => $count,
            'lines'     => $lines,
            'totals'    => StockCount::totals($lines),
            'movements' => in_array($count['status'], [StockCount::PENDING, StockCount::REASONS], true) ? StockCount::movementsSince($lines) : ['total' => 0, 'types' => []],
            'mine'      => (int) $count['counted_by'] === $this->userId(),
        ]);
    }

    /** Save draft, Submit count, or a scope chip (which saves the draft first). */
    public function saveCount($countId): RedirectResponse
    {
        $count = $this->visibleCount((int) $countId);
        if (! $count) {
            return $this->noCount();
        }
        $do    = (string) $this->request->getPost('do');
        $typed = (array) ($this->request->getPost('count') ?? []);
        $key   = OnceToken::key($this->request);
        $back  = redirect()->to($this->url('count/' . $count['count_id']));

        if ($do === 'submit') {
            if ($count['status'] !== StockCount::DRAFT) {
                return redirect()->to($this->url('count/' . $count['count_id'] . '/review'))->with('toast', Toast::error("Couldn't submit", StockCount::ALREADY_SUBMITTED));
            }
            $result = StockCount::submit($count, $this->userId(), $this->role(), $typed, $key);
            if (! empty($result['repeat'])) {
                return redirect()->to($this->url('count/' . $count['count_id'] . '/review'))->with('toast', Toast::info('Already submitted.'));
            }
            if (isset($result['error'])) {
                $to = $result['error'] === StockCount::ALREADY_SUBMITTED ? $this->url('count/' . $count['count_id'] . '/review') : $this->url('count/' . $count['count_id']);

                return redirect()->to($to)->with('toast', Toast::error("Couldn't submit", $result['error']));
            }
            $message = match ($result['status']) {
                StockCount::REASONS => 'Add a reason for each difference.',
                StockCount::PENDING => 'No differences. The owner has been asked to approve it.',
                default             => 'No differences: stock already matches.',
            };

            return redirect()->to($this->url('count/' . $count['count_id'] . '/review'))
                ->with('toast', Toast::success('Count submitted', $message . $this->skippedText($result['skipped'] ?? [])));
        }

        if ($count['status'] !== StockCount::DRAFT) {
            return redirect()->to($this->url('count/' . $count['count_id'] . '/review'))->with('toast', Toast::error("Couldn't save", StockCount::ALREADY_SUBMITTED));
        }
        $result = StockCount::saveDraft($count, $this->userId(), $typed, $key);
        if (isset($result['error'])) {
            return $back->with('toast', Toast::error("Couldn't save the draft", $result['error']));
        }

        if (str_starts_with($do, 'scope:')) {
            [, $scope, $category] = array_pad(explode(':', $do, 3), 3, null);
            $changed = StockCount::changeScope(StockCount::find((int) $count['count_id']), $this->userId(), (string) $scope, $category);
            if (isset($changed['error'])) {
                return $back->with('toast', Toast::error("Couldn't change what is counted", $changed['error']));
            }
            $removed = (int) ($changed['removed'] ?? 0);

            return $back->with('toast', Toast::info('Now counting: ' . ($scope === 'category' ? $category : StockCount::SCOPES[$scope]),
                ($removed > 0 ? $removed . ' ' . ($removed === 1 ? 'count outside it was' : 'counts outside it were') . ' removed.' : '') . $this->skippedText($result['skipped'] ?? [])));
        }

        return $back->with('toast', Toast::success('Draft saved', 'Nothing is sent until you submit.' . $this->skippedText($result['skipped'] ?? [])));
    }

    private function skippedText(array $skipped): string
    {
        if ($skipped === []) {
            return '';
        }
        $counts = array_unique(array_values($skipped));

        return ' ' . count($skipped) . ' ' . (count($skipped) === 1 ? 'item was' : 'items were') . ' skipped: already in count #' . implode(', #', $counts) . '.';
    }

    public function sendReasons($countId): RedirectResponse
    {
        $count = $this->visibleCount((int) $countId);
        if (! $count) {
            return $this->noCount();
        }
        $review = redirect()->to($this->url('count/' . $count['count_id'] . '/review'));
        $result = StockCount::sendReasons($count, $this->userId(), $this->role(), (array) ($this->request->getPost('reason') ?? []), OnceToken::key($this->request));
        if (! empty($result['repeat'])) {
            return $review->with('toast', Toast::info('Already sent.'));
        }
        if (isset($result['error'])) {
            return $review->with('toast', Toast::error("Couldn't send", $result['error']));
        }

        return $review->with('toast', $result['status'] === StockCount::APPLIED
            ? Toast::success('Count applied', 'Stock was updated by each difference.')
            : Toast::success('Sent to the owner', 'The owner will approve or reject the differences.'));
    }

    /**
     * Auto-save of one reason on the differences screen (fetch, JSON). 200 {saved: true, ...} only when
     * it was saved; 404 not your count / not found, 403 someone else's count (the owner on a staff
     * count), 409 no longer "Reasons needed" (e.g. a late auto-save after Send), 422 not a line with a
     * difference. Signed out / idle / an expired token never get here: the filters answer 401 / 419.
     */
    public function saveReason($countId): ResponseInterface
    {
        $count  = $this->visibleCount((int) $countId);
        $result = $count === null
            ? ['error' => 'Stock count not found.', 'code' => 404]
            : StockCount::saveReason((int) $count['count_id'], $this->userId(), (int) $this->request->getPost('line_id'), $this->request->getPost('reason'));
        $code = (int) ($result['code'] ?? 200);
        unset($result['code']);

        return $this->response->setStatusCode($code)->setHeader('Cache-Control', 'no-store')->setJSON($result);
    }

    public function cancelCount($countId): RedirectResponse
    {
        $count = $this->visibleCount((int) $countId);
        if (! $count) {
            return $this->noCount();
        }
        $result = StockCount::cancel($count, $this->userId(), OnceToken::key($this->request));
        if (isset($result['error'])) {
            return redirect()->to($this->url('count/' . $count['count_id'] . '/review'))->with('toast', Toast::error("Couldn't cancel", $result['error']));
        }

        return redirect()->to($this->screenUrl('counts'))->with('toast', Toast::info('Count cancelled', 'Nothing was saved.'));
    }

    // ------------------------------------------------------------------ cash count

    protected function cashData(): array
    {
        return [
            'cash'      => CashCount::current(),
            'history'   => CashCount::history($this->isOwner() ? null : $this->userId()),
            'float'     => CashCount::openingFloat(),
            'threshold' => CashCount::alertThreshold(),
        ];
    }

    public function saveCash(): RedirectResponse
    {
        $post   = (array) $this->request->getPost();
        $result = CashCount::save($this->userId(), $post, OnceToken::key($this->request));
        $back   = redirect()->to($this->screenUrl('cash'));
        if (! empty($result['repeat'])) {
            return $back->with('toast', Toast::info('Already saved.'));
        }
        if (isset($result['error'])) {
            // What was typed comes back (the page's prev_id / expected are always the fresh ones).
            return $back->withInput()->with('cash_error', $result['error'])->with('cash_field', $result['field'] ?? null);
        }

        return $back->with('toast', Toast::success('Cash count saved', CashCount::differenceText((float) $result['difference']) . '.'));
    }
}
