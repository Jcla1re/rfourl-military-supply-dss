<?php

namespace App\Commands;

use App\Libraries\SamplePurchases as Sample;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * SAMPLE purchase history (prepared by the researchers), reconstructed from the official sales. Shown ONLY in
 * Sales & Demand Trends > Suppliers, always labelled "Sample"; never in stock, orders, documents, the scorecard,
 * Reports, the Procurement Report or the DSS. See App\Libraries\SamplePurchases for the method.
 *
 *   php spark sample-purchases load [--until=YYYY-MM-DD]   replaces the sample purchase rows (safe to run again)
 *   php spark sample-purchases remove                       deletes the sample purchase rows, nothing else
 *
 * The end date is --until, or else the "Official history ends" setting; with neither, load is refused.
 * On a server with CI_ENVIRONMENT = production both are refused unless --i-know-this-is-live is also given.
 */
class SamplePurchases extends BaseCommand
{
    protected $group       = 'Maintenance';
    protected $name        = 'sample-purchases';
    protected $description = 'Loads or removes the SAMPLE purchase history (reconstructed from the official sales).';
    protected $usage       = 'sample-purchases <load|remove> [--until=YYYY-MM-DD] [--i-know-this-is-live]';
    protected $arguments   = ['load' => 'Rebuild the sample purchase history from the official sales (replaces only sample rows).', 'remove' => 'Delete the sample purchase rows, nothing else.'];
    protected $options     = ['--until' => 'Last day of the official sales to use (default: the "Official history ends" setting).', '--i-know-this-is-live' => 'Needed on a production server.'];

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
            CLI::error('Say what to do: php spark sample-purchases load [--until=YYYY-MM-DD]   or   php spark sample-purchases remove');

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
        $until  = self::option($params, 'until');
        $result = Sample::load(is_string($until) ? trim($until) : null);
        if (! $result['ok']) {
            foreach ($result['errors'] as $error) {
                CLI::error($error);
            }

            return EXIT_ERROR;
        }

        CLI::write("Sample purchase history loaded from the official sales up to {$result['end']}: {$result['receipts']} receipts, {$result['lines']} lines (generator v" . Sample::VERSION . ', seed ' . Sample::SEED . ').', 'green');
        $table = [];
        foreach (Sample::KINDS as $kind) {
            $k       = $result['by_kind'][$kind] ?? ['lines' => 0, 'units' => 0, 'cents' => 0];
            $table[] = [$kind, number_format($k['lines']), number_format($k['units']), '₱' . number_format($k['cents'] / 100, 2)];
        }
        CLI::table($table, ['Kind', 'Lines', 'Units', 'Amount']);

        $labels = [
            'no_cost'         => 'no unit cost (NULL or 0): no sample purchases made for them',
            'no_supplier'     => 'no main supplier: no sample purchases made for them',
            'sample_supplier' => 'a sample supplier as main supplier: no sample purchases made for them',
            'unknown_item'    => 'sold but no longer in products: no sample purchases made for them',
        ];
        foreach ($labels as $reason => $text) {
            $s = $result['skipped'][$reason] ?? ['sizes' => 0, 'units' => 0, 'items' => []];
            if ($s['sizes'] > 0) {
                CLI::write("{$s['sizes']} size(s) with {$text} ({$s['units']} units sold): " . implode(', ', array_slice($s['items'], 0, 30)) . ($s['sizes'] > 30 ? ', ...' : ''), 'yellow');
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
        CLI::write("Removed {$result['receipts']} sample receipt(s) and {$result['lines']} sample line(s). Nothing else was touched.", 'green');

        return EXIT_SUCCESS;
    }
}
