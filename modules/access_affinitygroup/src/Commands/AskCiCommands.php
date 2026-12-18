<?php

namespace Drupal\access_affinitygroup\Commands;

use Drupal\access_affinitygroup\AskCiClient;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for the stored Ask.CI data.
 */
class AskCiCommands extends DrushCommands {

  /**
   * Constructs AskCiCommands.
   */
  public function __construct(protected AskCiClient $askCiClient) {
    parent::__construct();
  }

  /**
   * Fetch Ask.CI topics and tags into key_value.
   *
   * Only fetches on live (setting access_askci_fetch) unless --force is
   * given. Exits non-zero if any fetch failed.
   *
   * @param array<string, mixed> $options
   *   The command options.
   *
   * @return int
   *   The exit code.
   *
   * @command askci:refresh
   * @option force Fetch even when the access_askci_fetch setting is off.
   * @option cids Comma-separated category ids to refresh. Skips the top tags.
   * @usage askci:refresh --force
   *   Refresh every category in use and the top tags.
   * @usage askci:refresh --force --cids=66,73
   *   Refresh categories 66 and 73 only.
   */
  public function refresh(array $options = ['force' => FALSE, 'cids' => NULL]): int {
    $cids = NULL;
    if (!empty($options['cids'])) {
      $cids = [];
      foreach (explode(',', $options['cids']) as $cid) {
        $cid = trim($cid);
        if (!ctype_digit($cid) || (int) $cid < 1) {
          $this->logger()->error(dt('Invalid category id: @cid', ['@cid' => $cid]));
          return self::EXIT_FAILURE;
        }
        $cids[] = (int) $cid;
      }
    }

    if (!$options['force'] && !$this->askCiClient->isFetchEnabled()) {
      $this->logger()->warning(dt('Fetching is off in this environment (setting access_askci_fetch). Use --force to fetch anyway.'));
      return self::EXIT_SUCCESS;
    }

    $results = $this->askCiClient->refreshAll((bool) $options['force'], $cids);
    $failed = array_keys(array_filter($results, fn($ok) => !$ok));
    foreach ($results as $key => $ok) {
      $this->output()->writeln(sprintf('%s: %s', $key, $ok ? 'ok' : 'FAILED'));
    }
    if ($failed) {
      $this->logger()->error(dt('Ask.CI refresh failed for: @keys', ['@keys' => implode(', ', $failed)]));
      return self::EXIT_FAILURE;
    }
    $this->logger()->success(dt('Refreshed @count Ask.CI entries.', ['@count' => count($results)]));
    return self::EXIT_SUCCESS;
  }

}
