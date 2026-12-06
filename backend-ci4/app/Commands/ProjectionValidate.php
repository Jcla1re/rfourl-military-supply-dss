<?php

namespace App\Commands;

use App\Libraries\DssValidation;
use App\Libraries\ProjectionValidation;
use App\Libraries\RealSales;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Validates the 12-month projection for the paper: the historical backtest (last two complete official years) and the
 * Monte Carlo coverage, for All items and every supplier. Read-only (SELECT queries only); writes one CSV to
 * writable/exports/projection-validation-<date>.csv (outside public/, git-ignored). Not shown in the app.
 */
class ProjectionValidate extends BaseCommand
{
    protected $group       = 'DSS';
    protected $name        = 'projection:validate';
    protected $description = 'Projection backtest and Monte Carlo coverage for the paper: writes writable/exports/projection-validation-<date>.csv. Read-only.';

    public function run(array $params)
    {
        $path = DssValidation::exportsDir() . 'projection-validation-' . RealSales::today() . '.csv';
        file_put_contents($path, ProjectionValidation::exportCsv());

        CLI::write('Projection validation saved: ' . $path, 'green');
    }
}
