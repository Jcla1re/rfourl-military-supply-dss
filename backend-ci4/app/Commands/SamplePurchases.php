<?php

namespace App\Commands;

use App\Libraries\SamplePurchases as Sample;
use App\Libraries\SampleSales;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * SAMPLE sales and SAMPLE purchase history (prepared by the researchers), loaded and removed TOGETHER, in one
 * transaction, so they can never get out of step. Shown ONLY in Sales & Demand Trends > Suppliers, always labelled
 * "Sample"; never in stock, orders, documents, the scorecard, Reports, the Procurement Report or the DSS. See
 * App\Libraries\SamplePurchases and App\Libraries\SampleSales for the method.
 *
 *   php spark sample-purchases load [--sample-to=YYYY-MM-DD]   replaces the sample rows (safe to run again)
 *   php spark sample-purchases remove                           deletes the sample rows, nothing else
 *
 * The official end is always the "Official history ends" setting (load is refused while it is empty); the sample
 * sales run from the day after it to --sample-to (default Nov 30, 2026), which must be before "Real use starts".
 * On a server with CI_ENVIRONMENT = production both are refused unless --i-know-this-is-live is also given.
 */
class SamplePurchases extends BaseCommand
{
    protected $group       = 'Maintenance';
    protected $name        = 'sample-purchases';
    protected $description = 'Loads or removes the SAMPLE sales and SAMPLE purchase history (together, from the official sales).';
    protected $usage       = 'sample-purchases <load|remove> [--sample-to=YYYY-MM-DD] [--i-know-this-is-live]';
    protected $arguments   = ['load' => 'Rebuild the sample sales and sample purchase history (replaces only sample rows).', 'remove' => 'Delete the sample rows (sales and purchases), nothing else.'];
    protected $options     = ['--sample-to' => 'Last day of the sample sales (default: ' . SampleSales::DEFAULT_TO . ').', '--i-know-this-is-live' => 'Needed on a production server.'];

    /** An option given on the command line, or through command() (which passes options in $params). */
    private static function option(array $params, string $name)
    {
        if (array_key_exists($name, $params)) {
            return $params[$name] ?? true;
        }

        return CLI::getOption($name);
    }

    public function run(array $params)
    {
        $action = $params[0] ?? '';
        if (! in_array($action, ['load', 'remove'], true)) {
            CLI::error('Say what to do: php spark sample-purchases load [--sample-to=YYYY-MM-DD]   or   php spark sample-purchases remove');

            return EXIT_ERROR;
        }

        $refusal = Sample::productionRefusal(
            Sample::$environmentForTests ?? ENVIRONMENT,
            $action,
            (bool) self::option($params, Sample::LIVE_FLAG),
            (string) config('Database')->default['database']
        );
        if ($refusal !== null) {
            CLI::error($refusal);

            return EXIT_ERROR;
        }

        return $action === 'load' ? $this->load($params) : $this->remove();
    }

    private function load(array $params): int
    {
        if (self::option($params, 'until') !== null) {
            CLI::error("--until is no longer used: the official end is always 'Official history ends' (Settings › DSS Parameters), because the sample sales start the day after it. Nothing was changed.");

            return EXIT_ERROR;
        }
        $to     = self::option($params, 'sample-to');
        $result = Sample::load(is_string($to) ? trim($to) : null);
        if (! $result['ok']) {
            foreach ($result['errors'] as $error) {
                CLI::error($error);
            }

            return EXIT_ERROR;
        }

        $s = $result['sales'];
        CLI::write('Sample sales loaded for ' . Sample::span(gmdate('Y-m-d', strtotime($result['end'] . ' 00:00:00 UTC') + 86400), $result['to']) . ": {$s['receipts']} receipts, "
            . number_format($s['units']) . ' units, ₱' . number_format($s['cents'] / 100, 2) . " ({$s['sizes']} sizes; generator v" . SampleSales::VERSION . ', seed ' . SampleSales::SEED . ').', 'green');
        $table = [];
        foreach ($s['by_month'] as $ym => $m) {
            $table[] = [$ym, number_format($m['days']), number_format($m['units']), '₱' . number_format($m['cents'] / 100, 2), number_format($s['index'][$ym] ?? 0, 2)];
        }
        CLI::table($table, ['Month', 'Selling days', 'Units', 'Amount', 'Season index']);

        CLI::write("Sample purchase history loaded from the official sales up to {$result['end']} and the sample sales to {$result['to']}: {$result['receipts']} receipts, {$result['lines']} lines (generator v" . Sample::VERSION . ', seed ' . Sample::SEED . ').', 'green');
        $table = [];
        foreach (Sample::KINDS as $kind) {
            $k       = $result['by_kind'][$kind] ?? ['lines' => 0, 'units' => 0, 'cents' => 0];
            $a       = $result['by_kind_after'][$kind] ?? ['lines' => 0, 'units' => 0, 'cents' => 0];
            $table[] = [$kind, number_format($k['lines']), number_format($k['units']), '₱' . number_format($k['cents'] / 100, 2), number_format($a['units']), '₱' . number_format($a['cents'] / 100, 2)];
        }
        CLI::table($table, ['Kind', 'Lines', 'Units', 'Amount', 'Units after ' . $result['end'], 'Amount after ' . $result['end']]);

        $labels = [
            'no_cost'         => 'no unit cost (NULL or 0): no sample purchases made for them',
            'no_supplier'     => 'no main supplier: no sample purchases made for them',
            'sample_supplier' => 'a sample supplier as main supplier: no sample purchases made for them',
            'unknown_item'    => 'sold but no longer in products: no sample purchases made for them',
        ];
        foreach ($labels as $reason => $text) {
            $x = $result['skipped'][$reason] ?? ['sizes' => 0, 'units' => 0, 'items' => []];
            if ($x['sizes'] > 0) {
                CLI::write("{$x['sizes']} size(s) with {$text} ({$x['units']} units sold): " . implode(', ', array_slice($x['items'], 0, 30)) . ($x['sizes'] > 30 ? ', ...' : ''), 'yellow');
            }
        }
        $saleLabels = [
            'inactive'        => 'inactive', 'no_supplier' => 'no main supplier', 'sample_supplier' => 'a sample supplier as main supplier',
            'no_price'        => 'no selling price', 'unknown_item' => 'no longer in products',
        ];
        foreach ($saleLabels as $reason => $text) {
            $x = $s['skipped'][$reason] ?? ['sizes' => 0, 'units' => 0, 'items' => []];
            if ($x['sizes'] > 0) {
                CLI::write("{$x['sizes']} size(s) sold this year get no sample sales ({$text}): " . implode(', ', array_slice($x['items'], 0, 30)) . ($x['sizes'] > 30 ? ', ...' : ''), 'yellow');
            }
        }
        CLI::write('Shown only in Sales & Demand Trends > Suppliers, labelled "Sample". Real purchases, stock and sales were not touched.');

        return EXIT_SUCCESS;
    }

    private function remove(): int
    {
        $result = Sample::remove();
        if (! $result['ok']) {
            foreach ($result['errors'] as $error) {
                CLI::error($error);
            }

            return EXIT_ERROR;
        }
        CLI::write("Removed {$result['sales']} sample sale(s) with {$result['sale_lines']} line(s), and {$result['receipts']} sample receipt(s) with {$result['lines']} line(s). Nothing else was touched.", 'green');

        return EXIT_SUCCESS;
    }
}
