<?php

declare(strict_types=1);

namespace Drupal\Tests\access_misc\Kernel;

use Drupal\access_misc\AdvbanMigration;
use Drupal\KernelTests\KernelTestBase;

/**
 * Tests the core Ban to Advanced Ban data migration.
 *
 * @covers \Drupal\access_misc\AdvbanMigration
 * @group access_misc
 */
class AdvbanMigrationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    // Core Ban is deprecated, but KernelTestBase only fails on deprecations
    // triggered through trigger_error(); enabling the module does not.
    'ban',
    'advban',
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
   * Tests saving, restoring, skipping existing rows and idempotence.
   */
  public function testMigration(): void {
    require_once dirname(__DIR__, 3) . '/access_misc.deploy.php';
    $database = $this->container->get('database');
    $state = $this->container->get('state');

    $this->installSchema('ban', ['ban_ip']);
    $ips = ['10.0.0.1', '10.0.0.2', '10.0.0.3', '10.0.0.4', '10.0.0.5'];
    foreach ($ips as $ip) {
      $database->insert('ban_ip')->fields(['ip' => $ip])->execute();
    }

    $this->assertSame(3, AdvbanMigration::saveIps(3));
    $this->assertSame(['10.0.0.5', '10.0.0.4', '10.0.0.3'], $state->get(AdvbanMigration::STATE_KEY));

    // Config import drops ban_ip before advban_ip exists.
    $database->schema()->dropTable('ban_ip');
    $this->installSchema('advban', ['advban_ip']);
    $this->installConfig(['advban']);
    $database->insert('advban_ip')
      ->fields(['ip' => '192.168.1.1', 'reason' => 'manual', 'expiry_date' => 0])
      ->execute();
    $database->insert('advban_ip')
      ->fields(['ip' => '10.0.0.4', 'reason' => 'existing', 'expiry_date' => 0])
      ->execute();

    $message = access_misc_deploy_advban_migration();
    $this->assertSame('Migrated 2 banned IPs to Advanced Ban, skipped 1 already present.', $message);

    $rows = $this->advbanRows();
    $this->assertEqualsCanonicalizing(['192.168.1.1', '10.0.0.3', '10.0.0.4', '10.0.0.5'], array_keys($rows));
    $this->assertArrayNotHasKey('10.0.0.1', $rows);
    $this->assertArrayNotHasKey('10.0.0.2', $rows);

    $expected = strtotime('+1 month');
    foreach (['10.0.0.3', '10.0.0.5'] as $ip) {
      $this->assertSame('Migrated from Ban', $rows[$ip]['reason']);
      $this->assertEqualsWithDelta($expected, (int) $rows[$ip]['expiry_date'], 60);
    }
    $this->assertSame('manual', $rows['192.168.1.1']['reason']);
    $this->assertSame(0, (int) $rows['192.168.1.1']['expiry_date']);
    $this->assertSame('existing', $rows['10.0.0.4']['reason']);
    $this->assertSame(0, (int) $rows['10.0.0.4']['expiry_date']);
    $this->assertNull($state->get(AdvbanMigration::STATE_KEY));

    // A second run changes nothing.
    $this->assertSame('Migrated 0 banned IPs to Advanced Ban, skipped 0 already present.', access_misc_deploy_advban_migration());
    $this->assertSame($rows, $this->advbanRows());
  }

  /**
   * Tests that saving is a no-op when core Ban is already gone.
   */
  public function testSaveWithoutBanTable(): void {
    $this->assertSame(0, AdvbanMigration::saveIps(AdvbanMigration::LIMIT));
    $this->assertNull($this->container->get('state')->get(AdvbanMigration::STATE_KEY));
  }

}
