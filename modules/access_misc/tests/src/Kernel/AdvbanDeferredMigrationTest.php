<?php

declare(strict_types=1);

namespace Drupal\Tests\access_misc\Kernel;

use Drupal\access_misc\AdvbanMigration;
use Drupal\KernelTests\KernelTestBase;

/**
 * Tests restoring Ban IPs when Advanced Ban is installed after the deploy.
 *
 * @covers \Drupal\access_misc\AdvbanMigration
 * @covers ::access_misc_modules_installed
 * @group access_misc
 */
class AdvbanDeferredMigrationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    // Core Ban is deprecated, but KernelTestBase only fails on deprecations
    // triggered through trigger_error(); enabling the module does not.
    'ban',
    // Container dependencies of access_misc's services, as in
    // MailAlterReplyToTest.
    'domain',
    'access',
    'access_affinitygroup',
    'key',
    'access_misc',
  ];

  /**
   * Returns the advban_ip rows keyed by IP.
   */
  private function advbanRows(): array {
    $rows = [];
    $result = $this->container->get('database')->select('advban_ip', 'a')
      ->fields('a')
      ->orderBy('iid')
      ->execute();
    foreach ($result as $row) {
      $rows[$row->ip] = (array) $row;
    }
    return $rows;
  }

  /**
   * Tests the restore waits for Advanced Ban and runs on its installation.
   */
  public function testRestoreDeferredUntilAdvbanInstalled(): void {
    require_once dirname(__DIR__, 3) . '/access_misc.deploy.php';
    $database = $this->container->get('database');

    $this->installSchema('ban', ['ban_ip']);
    foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3', '10.0.0.4'] as $ip) {
      $database->insert('ban_ip')->fields(['ip' => $ip])->execute();
    }
    $this->assertSame(3, AdvbanMigration::saveIps(3));
    $saved = ['10.0.0.4', '10.0.0.3', '10.0.0.2'];
    $this->assertSame($saved, $this->container->get('state')->get(AdvbanMigration::STATE_KEY));

    // The deploy hook runs before Advanced Ban exists: nothing happens and the
    // saved IPs stay in state.
    $this->assertSame('Migrated 0 banned IPs to Advanced Ban, skipped 0 already present.', access_misc_deploy_advban_migration());
    $this->assertSame($saved, $this->container->get('state')->get(AdvbanMigration::STATE_KEY));

    // Config import drops ban_ip, then installs Advanced Ban. Installing the
    // module rebuilds the container, so fetch services afresh afterwards.
    $database->schema()->dropTable('ban_ip');
    $this->container->get('module_installer')->install(['advban']);

    $rows = $this->advbanRows();
    $this->assertEqualsCanonicalizing($saved, array_keys($rows));
    $expected = strtotime('+1 month');
    foreach ($rows as $row) {
      $this->assertSame('Migrated from Ban', $row['reason']);
      $this->assertEqualsWithDelta($expected, (int) $row['expiry_date'], 60);
    }
    $this->assertNull($this->container->get('state')->get(AdvbanMigration::STATE_KEY));
  }

  /**
   * Tests installing Advanced Ban with nothing saved leaves it empty.
   */
  public function testInstallWithoutSavedIps(): void {
    $this->assertNull($this->container->get('state')->get(AdvbanMigration::STATE_KEY));
    $this->container->get('module_installer')->install(['advban']);
    $this->assertSame([], $this->advbanRows());
    $this->assertNull($this->container->get('state')->get(AdvbanMigration::STATE_KEY));
  }

}
