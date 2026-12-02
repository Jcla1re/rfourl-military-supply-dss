<?php

use App\Commands\SeedDataset;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\StreamFilterTrait;

/**
 * php spark dss:seed-dataset: with CI_ENVIRONMENT = production, --commit is refused (before anything is
 * opened or changed) unless --i-know-this-is-live is also given; with the flag it goes on to its existing
 * checks (here: the data files, pointed at a folder that does not exist, so nothing is ever written).
 * Development and testing are unchanged.
 *
 * @internal
 */
final class SeedDatasetProductionGuardTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use StreamFilterTrait;

    protected $migrate = false;
    protected $refresh = false;

    private const NO_FILES = 'no-such-dataset-folder-b3';

    protected function setUp(): void
    {
        parent::setUp();
        $forge = \Config\Database::forge();
        $forge->dropTable('products', true);
        $forge->addField(['item_id' => ['type' => 'VARCHAR', 'constraint' => 15], 'item_name' => ['type' => 'VARCHAR', 'constraint' => 100]]);
        $forge->addKey('item_id', true);
        $forge->createTable('products');
        $this->db->table('products')->insert(['item_id' => 'P-1', 'item_name' => 'Patrol Shirt']);
    }

    protected function tearDown(): void
    {
        SeedDataset::$environmentForTests = null;
        \Config\Database::forge()->dropTable('products', true);
        parent::tearDown();
    }

    private function seed(string $environment, string $options): string
    {
        SeedDataset::$environmentForTests = $environment;
        $this->resetStreamFilterBuffer();
        command('dss:seed-dataset ' . $options . ' --dir ' . self::NO_FILES);

        return $this->getStreamFilterBuffer();
    }

    private function untouched(): void
    {
        $this->assertSame([['item_id' => 'P-1', 'item_name' => 'Patrol Shirt']], $this->db->table('products')->get()->getResultArray(), 'Nothing was changed.');
    }

    public function testProductionCommitWithoutTheFlagIsRefusedBeforeAnything(): void
    {
        $out = $this->seed('production', '--commit');

        $this->assertStringContainsString('Refused: CI_ENVIRONMENT is production.', $out);
        $this->assertStringContainsString('--commit --i-know-this-is-live', $out, 'It says how to go on.');
        $this->assertStringContainsString('stock counts and cash counts', $out);
        $this->assertStringNotContainsString('Database:', $out, 'Stopped before even opening the database.');
        $this->assertStringNotContainsString('MODE: COMMIT', $out);
        $this->untouched();
    }

    public function testProductionCommitWithTheFlagGoesOnToTheExistingChecks(): void
    {
        $out = $this->seed('production', '--commit --i-know-this-is-live');

        $this->assertStringNotContainsString('Refused', $out);
        $this->assertStringContainsString('MODE: COMMIT', $out);
        $this->assertStringContainsString('Problems in the files', $out, 'The existing checks still run (and stop it here).');
        $this->untouched();
    }

    public function testAProductionDryRunNeedsNoFlag(): void
    {
        $out = $this->seed('production', '');
        $this->assertStringNotContainsString('Refused', $out);
        $this->assertStringContainsString('MODE: DRY RUN', $out);
        $this->untouched();
    }

    public function testDevelopmentAndTestingAreUnchanged(): void
    {
        foreach (['development', 'testing'] as $env) {
            $out = $this->seed($env, '--commit');
            $this->assertStringNotContainsString('Refused', $out, $env);
            $this->assertStringContainsString('MODE: COMMIT', $out, $env);
            $this->assertStringContainsString('Problems in the files', $out, $env);
        }
        $this->untouched();
    }

    public function testTheRule(): void
    {
        $this->assertNotNull(SeedDataset::productionRefusal('production', true, false, 'rfourl_dss'));
        $this->assertNull(SeedDataset::productionRefusal('production', true, true, 'rfourl_dss'));
        $this->assertNull(SeedDataset::productionRefusal('production', false, false, 'rfourl_dss'));
        $this->assertNull(SeedDataset::productionRefusal('development', true, false, 'rfourl_dss'));
        $this->assertNull(SeedDataset::productionRefusal('testing', true, false, 'rfourl_dss'));
    }
}
