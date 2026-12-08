<?php

namespace App\Libraries;

use App\Models\AppSettingModel;
use App\Models\SalesTransactionModel;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\I18n\Time;

/**
 * Which sales are REAL (B5). The store's official history was imported up to a date; sales after it were test
 * sales made by the team until the owner starts using the POS for real. Two owner settings (Settings › DSS
 * Parameters), both empty until the owner sets them:
 *
 *   sales_history_end   the last day of the official (imported) sales history
 *   real_use_start      the first day of real POS use (after sales_history_end)
 *
 * A sale is real when it is not voided AND (no history end is set, OR it is on or before the history end, OR a
 * real-use start is set and it is on or after it). With both settings empty every sale that is not voided counts,
 * exactly as before.
 *
 * Months inside the gap (after the history end, before real use starts) are NO DATA, never 0 sold. The history-end
 * month is partial unless the end is its last day; the real-use month is partial unless it starts on the 1st.
 *
 * Used by the Projection tab and the order suggestions (DemandProjection, OrderSuggestion), and by the Suppliers tab
 * (SupplierTrend: its sales, and its purchases by the date received). The DSS engine, Reports and the other Sales &
 * Demand Trends tabs still count every sale that is not voided (task B5b).
 */
class RealSales
{
    public const END_KEY   = 'sales_history_end';
    public const START_KEY = 'real_use_start';

    /** @return array{end: string|null, start: string|null} the saved dates (Y-m-d), null when empty or not a date */
    public static function settings(): array
    {
        $model = new AppSettingModel();

        return [
            'end'   => self::dateOrNull($model->getValue(self::END_KEY)),
            'start' => self::dateOrNull($model->getValue(self::START_KEY)),
        ];
    }

    /**
     * Adds "real sales only" to a query on sales_transaction. Bound values only.
     *
     * @param string|null $alias the sales_transaction alias in the query ('st'), or null for the bare table
     * @param array|null  $s     settings() when the caller already has them
     */
    public static function apply(BaseBuilder $builder, ?string $alias = null, ?array $s = null): BaseBuilder
    {
        $s ??= self::settings();
        $builder->where(SalesTransactionModel::notVoided($alias ?? 'sales_transaction'), null, false);

        if ($s['end'] !== null) {
            $column = ($alias !== null ? $alias . '.' : '') . 'sale_date';
            $builder->groupStart()->where($column . ' <', self::nextDay($s['end']) . ' 00:00:00');
            if ($s['start'] !== null) {
                $builder->orWhere($column . ' >=', $s['start'] . ' 00:00:00');
            }
            $builder->groupEnd();
        }

        return $builder;
    }

    /** Does one sale count? (The same rule as apply(), for a single row.) */
    public static function isReal(array $sale, array $s): bool
    {
        if (SalesTransactionModel::isVoided($sale)) {
            return false;
        }
        if ($s['end'] === null) {
            return true;
        }
        $date = substr((string) $sale['sale_date'], 0, 10);

        return $date <= $s['end'] || ($s['start'] !== null && $date >= $s['start']);
    }

    /**
     * Is month 'YYYY-MM' left out because of the settings (inside the gap, or the partial history-end /
     * real-use month)? Months the settings say nothing about return false.
     */
    public static function monthExcluded(string $ym, array $s): bool
    {
        if ($s['end'] === null) {
            return false;
        }
        $endYm = substr($s['end'], 0, 7);
        if ($ym < $endYm) {
            return false;
        }
        if ($ym === $endYm) {
            return (int) substr($s['end'], 8, 2) < self::daysIn($ym); // partial unless the history ends on its last day
        }
        if ($s['start'] === null) {
            return true; // after the history end, real use not started: no data
        }
        $startYm = substr($s['start'], 0, 7);
        if ($ym < $startYm) {
            return true; // inside the gap
        }

        return $ym === $startYm && (int) substr($s['start'], 8, 2) > 1; // the real-use month is partial unless it starts on the 1st
    }

    /**
     * Today in the APP timezone (Config\App::$appTimezone, Asia/Manila), whatever PHP's default timezone is (the web
     * app sets it at boot; the CLI and a pinned test clock may not). Every B5 "today" comes from here.
     */
    public static function today(): string
    {
        return Time::now(config('App')->appTimezone)->toDateString();
    }

    /** The yellow note on the Projection tab, or null: only when the history end is set and real use is not. */
    public static function note(?array $s = null): ?string
    {
        $s ??= self::settings();
        if ($s['end'] === null || $s['start'] !== null) {
            return null;
        }

        return "Sales after " . date('M j, Y', strtotime($s['end'])) . " aren't used until 'Real use starts' is set in Settings › DSS Parameters.";
    }

    /**
     * Checks the two dates from the Settings form ('' = empty). Valid dates, neither in the future, and real use
     * starts after the history ends (and needs a history end).
     *
     * @return list<string> error messages (empty: fine)
     */
    public static function validate(string $end, string $start, ?string $today = null): array
    {
        $today ??= self::today();
        $errors = [];
        foreach (['Official history ends' => $end, 'Real use starts' => $start] as $label => $value) {
            if ($value !== '' && self::dateOrNull($value) === null) {
                $errors[] = "{$label} must be a date.";
            } elseif ($value !== '' && $value > $today) {
                $errors[] = "{$label} can't be in the future.";
            }
        }
        if ($errors !== []) {
            return $errors;
        }
        if ($start !== '' && $end === '') {
            $errors[] = "Set 'Official history ends' before 'Real use starts'.";
        } elseif ($start !== '' && $start <= $end) {
            $errors[] = "'Real use starts' must be after 'Official history ends'.";
        }

        return $errors;
    }

    /** Saves both dates ('' clears one). Call validate() first. */
    public static function save(string $end, string $start, ?int $userId): void
    {
        $model = new AppSettingModel();
        $model->setValue(self::END_KEY, $end !== '' ? $end : null, $userId);
        $model->setValue(self::START_KEY, $start !== '' ? $start : null, $userId);
    }

    // ------------------------------------------------------------------ small date helpers

    public static function dateOrNull(?string $value): ?string
    {
        $value = trim((string) $value);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
            ? $value : null;
    }

    public static function daysIn(string $ym): int
    {
        return (int) date('t', strtotime($ym . '-01'));
    }

    private static function nextDay(string $date): string
    {
        return (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
    }
}
