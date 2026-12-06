<?php

namespace App\Commands;

use App\Libraries\DssValidation;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Validates the DSS outputs (Procurement Report > Validation): the policy backtest and Monte Carlo, and the K-Means
 * cluster-validity scores. Read-only: it never changes a DSS result; the answer is cached in writable/dss-validation.json.
 * Needs the K-Means service (ml-service) for the as-of classes. Takes a few minutes. Started from the page by the
 * owner's "Run validation" button (--locked --by <user_id>), or by hand.
 */
class DssValidate extends BaseCommand
{
    protected $group       = 'DSS';
    protected $name        = 'dss:validate';
    protected $description = 'Validate the DSS (policy backtest, Monte Carlo, K-Means validity). Read-only; the result is cached for the Validation tab.';
    protected $options     = [
        '--locked' => 'The run lock was already taken by the caller.',
        '--by'     => 'User ID of the owner who clicked "Run validation".',
    ];

    public function run(array $params)
    {
        $preLocked = array_key_exists('locked', $params) || CLI::getOption('locked') !== null || in_array('--locked', $_SERVER['argv'] ?? [], true);
        if (! $preLocked && ! DssValidation::acquireLock()) {
            CLI::write('Another validation run is in progress - skipped.', 'yellow');

            return;
        }

        $byId  = (int) ($params['by'] ?? CLI::getOption('by') ?? 0);
        $actor = null;
        if ($byId > 0) {
            $user  = db_connect()->table('users')->select('user_id, username, role')->where('user_id', $byId)->get()->getRowArray();
            $actor = $user ?: ['user_id' => $byId, 'username' => 'user #' . $byId, 'role' => null];
        }

        $result = DssValidation::run($actor, null, null, ['progress' => static fn (string $m) => CLI::write($m)]);

        CLI::write($result['ok'] ? 'DSS validation saved.' : 'DSS validation failed: ' . $result['error'], $result['ok'] ? 'green' : 'red');
    }
}
