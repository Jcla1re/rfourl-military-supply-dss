<?php

namespace App\Controllers\Admin;

use App\Controllers\AuditingActions;
use App\Controllers\BaseController;
use App\Libraries\CashCount;
use App\Libraries\OnceToken;
use App\Libraries\StockCount;
use App\Libraries\Toast;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Owner > Auditing: Stock Card · Stock Count · Cash Count (tabs, ?tab=), plus approving or rejecting
 * staff counts and the cash count settings. The shared actions are in App\Controllers\AuditingActions.
 */
class AuditingController extends BaseController
{
    use AuditingActions;

    private const TABS = ['card' => 'Stock Card', 'count' => 'Stock Count', 'cash' => 'Cash Count'];

    protected function auditBase(): string
    {
        return 'admin';
    }

    protected function auditView(string $screen, array $data): string
    {
        $tab = match ($screen) {
            'card'  => 'card',
            'cash'  => 'cash',
            default => 'count',
        };

        return view('admin/auditing', $data + [
            'title'  => 'Auditing',
            'active' => 'auditing',
            'tabs'   => self::TABS,
            'tab'    => $tab,
            'screen' => $screen,
            'base'   => 'admin',
            'owner'  => true,
        ]);
    }

    public function index()
    {
        $tab = (string) $this->request->getGet('tab');

        return match ($tab) {
            'count' => $this->auditView('counts', $this->countsData()),
            'cash'  => $this->auditView('cash', $this->cashData()),
            default => $this->auditView('card', $this->cardData()),
        };
    }

    public function approveCount($countId): RedirectResponse
    {
        $review = redirect()->to('/admin/auditing/count/' . (int) $countId . '/review');
        $result = StockCount::approve((int) $countId, $this->userId(), $this->role(), OnceToken::key($this->request));
        if (! empty($result['repeat'])) {
            return $review->with('toast', Toast::info('Already approved.'));
        }
        if (isset($result['error'])) {
            return $review->with('toast', Toast::error("Couldn't approve", $result['error']));
        }

        return $review->with('toast', Toast::success('Count approved', 'Stock was updated by each difference. Sales since the count are kept.'));
    }

    /**
     * Reject with the owner's note. From the Reject dialog (a background request) the answer is JSON:
     * 200 {ok: true, redirect} with the toast waiting on the list, or 422 / 409 / 503 {error} and the
     * dialog stays open. A plain form post (no JavaScript) is redirected as before.
     */
    public function rejectCount($countId): ResponseInterface
    {
        $id     = (int) $countId;
        $json   = $this->request->isAJAX();
        $list   = '/admin/auditing?tab=count';
        $result = StockCount::reject($id, $this->userId(), $this->role(), (string) $this->request->getPost('note'), OnceToken::key($this->request));

        if (isset($result['error'])) {
            if ($json) {
                return $this->response->setStatusCode((int) ($result['code'] ?? 422))->setHeader('Cache-Control', 'no-store')->setJSON(['error' => $result['error']]);
            }

            return redirect()->to('/admin/auditing/count/' . $id . '/review')->withInput()->with('toast', Toast::error("Couldn't reject", $result['error']));
        }
        if (! empty($result['repeat'])) {
            $toast = Toast::info('Already rejected.');
        } else {
            $count = StockCount::find($id);
            $toast = Toast::success("Count #{$id} rejected.", ($count['counted_by_name'] ?? 'The staff member') . ' will see your note.');
        }
        if ($json) {
            session()->setFlashdata('toast', $toast);

            return $this->response->setHeader('Cache-Control', 'no-store')->setJSON(['ok' => true, 'redirect' => site_url(ltrim($list, '/'))]);
        }

        return redirect()->to($list)->with('toast', $toast);
    }

    public function saveSettings(): RedirectResponse
    {
        $error = CashCount::saveSettings($this->userId(), $this->request->getPost('opening_float'), $this->request->getPost('alert_threshold'));
        $back  = redirect()->to('/admin/auditing?tab=cash');

        return $error !== null
            ? $back->with('toast', Toast::error("Couldn't save the settings", $error))
            : $back->with('toast', Toast::success('Cash count settings saved'));
    }
}
