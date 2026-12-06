<?php

namespace App\Commands;

use App\Libraries\DssValidation;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Validates the DSS outputs for the paper: the policy backtest (system against the owner's rule, 2023-2025, both bulk
 * scenarios), Monte Carlo service levels and the K-Means cluster-validity scores. Read-only for the DSS: it never
 * changes a DSS result. The answer is cached in writable/dss-validation.json and also written as a CSV to
 * writable/exports/dss-validation-<run date>.csv (outside public/, git-ignored). Needs the K-Means service
 * (ml-service) for the as-of classes. Takes a few minutes; not shown in the app.
 */
class DssValidate extends BaseCommand
{
    protected $group       = 'DSS';
    protected $name        = 'dss:validate';
    protected $description = 'Validate the DSS for the paper (policy backtest, Monte Carlo, K-Means validity): caches the result and writes writable/exports/dss-validation-<date>.csv. Read-only.';

    public function run(array $params)
    {
        // One run at a time (a lock file in writable/).
        if (! DssValidation::acquireLock()) {
            CLI::write('Another validation run is in progress - skipped.', 'yellow');

            return;
        }

        $result = DssValidation::run(null, null, null, ['progress' => static fn (string $m) => CLI::write($m)]);

        CLI::write($result['ok'] ? 'DSS validation saved. CSV: ' . $result['csv'] : 'DSS validation failed: ' . $result['error'], $result['ok'] ? 'green' : 'red');
    }
}
