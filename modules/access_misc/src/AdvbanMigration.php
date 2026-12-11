<?php

namespace Drupal\access_misc;

/**
 * Carries the newest core Ban IPs over to Advanced Ban.
 *
 * Config import uninstalls core Ban (dropping its ban_ip table) before it
 * installs Advanced Ban, so advban_install() has nothing left to copy. Instead
 * access_misc_update_10046() runs during updb, while Ban is still installed,
 * and parks the IPs in state. access_misc_modules_installed() then restores
 * them into advban_ip the moment Advanced Ban is installed, whenever that
 * happens relative to the update. access_misc_deploy_advban_migration()
 * remains as a fallback for environments where Advanced Ban is already
 * installed when the deploy hook runs.
 */
class AdvbanMigration {

  /**
   * The number of newest bans to carry over.
   */
  const LIMIT = 700;

  /**
   * State key holding the IPs between the update hook and the restore.
   */
  const STATE_KEY = 'access_misc.advban_migration_ips';

  /**
   * Saves the newest banned IPs from core Ban to state.
   *
   * @param int $limit
   *   The maximum number of IPs to save, newest first.
   *
   * @return int
   *   The number of IPs saved; 0 when the ban_ip table does not exist.
   */
  public static function saveIps(int $limit = self::LIMIT): int {
    $connection = \Drupal::database();
    if (!$connection->schema()->tableExists('ban_ip')) {
      return 0;
    }

    $ips = $connection->select('ban_ip', 'b')
      ->fields('b', ['ip'])
      ->orderBy('b.iid', 'DESC')
      ->range(0, $limit)
      ->execute()
      ->fetchCol();
    $ips = array_values(array_unique($ips));

    \Drupal::state()->set(self::STATE_KEY, $ips);
    return count($ips);
  }

  /**
   * Restores the saved IPs into Advanced Ban, expiring one month from now.
   *
   * IPs already present in advban_ip are skipped so existing reasons and
   * expiry dates are never overwritten. Safe to run repeatedly: the state
   * entry is deleted once processed.
   *
   * @return array<string, int>
   *   Counts keyed 'migrated' and 'skipped'.
   */
  public static function restoreIps(): array {
    $result = ['migrated' => 0, 'skipped' => 0];
    $logger = \Drupal::logger('access_misc');
    $state = \Drupal::state();

    $ips = $state->get(self::STATE_KEY);
    if ($ips === NULL) {
      return $result;
    }

    if (!\Drupal::hasService('advban.ip_manager')) {
      $logger->warning('Advanced Ban is not installed yet; the saved Ban IPs remain in state and will be restored when Advanced Ban is installed.');
      return $result;
    }

    $manager = \Drupal::service('advban.ip_manager');
    $expiry = strtotime('+1 month');
    foreach ($ips as $ip) {
      if ($manager->isBanned($ip, ['expiry_check' => FALSE])) {
        $result['skipped']++;
        continue;
      }
      $manager->banIp($ip, '', 'Migrated from Ban', $expiry);
      $result['migrated']++;
    }

    $state->delete(self::STATE_KEY);
    $logger->notice('Migrated @migrated Ban IPs to Advanced Ban; skipped @skipped already present.', [
      '@migrated' => $result['migrated'],
      '@skipped' => $result['skipped'],
    ]);
    return $result;
  }

}
