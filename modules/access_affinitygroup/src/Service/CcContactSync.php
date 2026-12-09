<?php

namespace Drupal\access_affinitygroup\Service;

use Drupal\access_affinitygroup\CcLogic;
use Drupal\access_affinitygroup\Plugin\ConstantContactApi;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\State\StateInterface;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;

/**
 * Keeps a user's Constant Contact contacts on their current email address.
 *
 * Each user stores the id of one contact per Constant Contact account, and
 * affinity group joins add that contact to the group's list. When the user's
 * email changes, the contact has to follow, or group email keeps going to the
 * old address.
 *
 * The work runs from a queue (see CcContactSyncWorker), not inside the user
 * save, so a slow Constant Contact cannot hold up a login and a passing
 * failure is retried.
 *
 * It is built to fail towards doing nothing. Only two changes are ever made:
 * the linked contact's address is updated, or the user is linked to the
 * contact that already has their address. No contact is created, and an
 * unsubscribed, deleted or shared contact is never changed. Anything else is
 * logged and left alone. Every change is logged with what it replaced, and
 * the queue worker makes no change at all until APPLY_STATE is switched on.
 */
class CcContactSync {

  /**
   * The queue of users whose email changed.
   */
  const QUEUE = 'access_affinitygroup_cc_contact_sync';

  /**
   * State key that lets the queue worker make changes.
   *
   * Off unless set, so a deploy starts out reporting only. Turn it on with
   * "drush state:set access_affinitygroup.cc_email_sync_apply 1".
   */
  const APPLY_STATE = 'access_affinitygroup.cc_email_sync_apply';

  /**
   * The Drupal domain whose groups use the Open OnDemand account.
   */
  const OOD_DOMAIN = 'openondemand_cyberinfrastructure_org';

  /**
   * The linked contact already has the user's email.
   */
  const IN_SYNC = 'in_sync';

  /**
   * The linked contact's email was changed.
   */
  const UPDATED = 'updated';

  /**
   * The user was linked to a different contact that has their email.
   */
  const RELINKED = 'relinked';

  /**
   * As RELINKED, but that contact is unsubscribed, so no lists were added.
   */
  const RELINKED_UNSUBSCRIBED = 'relinked_unsubscribed';

  /**
   * The member unsubscribed themselves, so nothing was changed.
   */
  const LEFT_UNSUBSCRIBED = 'left_unsubscribed';

  /**
   * The linked contact, or the one on the new address, was deleted.
   *
   * A deleted contact is never revived or replaced.
   */
  const LEFT_DELETED = 'left_deleted';

  /**
   * The linked contact was not found and no contact has the new address.
   */
  const LEFT_MISSING = 'left_missing';

  /**
   * Unsubscribed from the account side, and no contact has the new address.
   */
  const LEFT_ACCOUNT_UNSUBSCRIBED = 'left_account_unsubscribed';

  /**
   * Another user is linked to the same contact, so it was not moved.
   */
  const LEFT_SHARED = 'left_shared';

  /**
   * Constant Contact refused the new address; nothing was changed.
   */
  const REFUSED = 'refused';

  /**
   * Constant Contact could not be reached or was busy; try again later.
   */
  const RETRY = 'retry';

  /**
   * The results that mean something was changed in Constant Contact.
   */
  const CHANGES = [self::UPDATED, self::RELINKED, self::RELINKED_UNSUBSCRIBED];

  /**
   * Most list ids Constant Contact accepts in one membership call.
   */
  const LIST_CHUNK = 50;

  /**
   * Builds the API client for an account; replaceable in tests.
   *
   * @var callable|null
   */
  protected $apiFactory = NULL;

  /**
   * Microseconds to wait between Constant Contact calls in a repair run.
   *
   * @var int
   */
  protected int $pause = 300000;

  /**
   * Failures in a row after which a repair run stops.
   */
  const REPAIR_MAX_FAILURES = 5;

  /**
   * TRUE while the sync is switched off for this request.
   *
   * @var bool
   */
  protected bool $suspended = FALSE;

  public function __construct(
    protected Connection $database,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected QueueFactory $queueFactory,
    protected TimeInterface $time,
    protected StateInterface $state,
  ) {
  }

  /**
   * TRUE when the queue worker may make changes; otherwise it only reports.
   */
  public function writesEnabled(): bool {
    return (bool) $this->state->get(self::APPLY_STATE, FALSE);
  }

  /**
   * Turns the sync off, for callers that must make no Constant Contact calls.
   */
  public function setSuspended(bool $suspended): void {
    $this->suspended = $suspended;
  }

  /**
   * Replaces how the API client is built.
   *
   * @param callable $factory
   *   Receives the account name and returns a ConstantContactApi.
   */
  public function setApiFactory(callable $factory): void {
    $this->apiFactory = $factory;
  }

  /**
   * Queues a user for a sync after their email changed.
   */
  public function enqueue(UserInterface $user): void {
    if ($this->suspended || !$this->enabled() || !$this->storedIds($user)) {
      return;
    }
    $this->queueFactory->get(self::QUEUE)->createItem([
      'uid' => (int) $user->id(),
      'queued' => $this->time->getCurrentTime(),
    ]);
  }

  /**
   * Brings the user's contacts in line with their current email address.
   *
   * Sets field_constant_contact_id on the user when a link changes, and does
   * not save the user. The caller saves when the field changed.
   *
   * @param \Drupal\user\UserInterface $user
   *   The saved user, carrying the current email address.
   * @param bool $dryRun
   *   When TRUE, report what would happen and change nothing.
   *
   * @return array<string, string>
   *   A result constant for each Constant Contact account the user has a
   *   contact in. Empty when there was nothing to do.
   */
  public function sync(UserInterface $user, bool $dryRun = FALSE): array {
    $results = [];
    if ($this->suspended || !$this->enabled() || (string) $user->getEmail() === '') {
      return $results;
    }
    $ids = $this->storedIds($user);
    $before = $ids;
    foreach ($this->accounts() as $account) {
      $linkedId = $ids[$account] ?? '';
      if (is_string($linkedId) && strlen($linkedId) == 36) {
        $results[$account] = $this->syncAccount($user, $account, $ids, $dryRun);
      }
    }
    if ($ids !== $before && !$dryRun) {
      $user->set('field_constant_contact_id', json_encode($ids));
    }
    return $results;
  }

  /**
   * Repairs users whose contact has a different address than their account.
   *
   * Reads every contact once, then runs sync() for each user whose linked
   * contact exists with another address. Users whose contact is deleted or
   * not found are counted and left alone.
   *
   * A run does nothing at all when the contacts cannot be read, or when more
   * users differ than $maxMismatches, which is what a bad read looks like.
   * When applying it stops at $limit users changed, and after
   * REPAIR_MAX_FAILURES failures in a row. Each run logs a summary.
   *
   * @param bool $apply
   *   FALSE to report what would change and change nothing.
   * @param int $limit
   *   When applying, the most users to change in this run; 0 for no limit.
   * @param int $maxMismatches
   *   Do nothing when more users than this differ.
   * @param callable $say
   *   Receives each line of the report.
   * @param bool $verbose
   *   TRUE to report each user.
   *
   * @return array<string, int>
   *   Counts keyed by "account: result". Empty when the run did nothing.
   */
  public function repair(bool $apply, int $limit, int $maxMismatches, callable $say, bool $verbose = FALSE): array {
    $mode = $apply ? 'apply' : 'dry run';
    $say($apply ? 'APPLYING changes.' : 'Dry run, nothing will change.');
    $rows = $this->database->query('SELECT u.uid, u.mail, cc.field_constant_contact_id_value AS ids FROM {user__field_constant_contact_id} cc JOIN {users_field_data} u ON u.uid = cc.entity_id AND u.default_langcode = 1 WHERE cc.deleted = 0 ORDER BY u.uid')->fetchAll();
    $say('Users with a contact id: ' . count($rows));

    $uids = [];
    foreach ($this->accounts() as $account) {
      // Read every contact's address once; asking per user would take one
      // call for each of them.
      $cca = $this->api($account);
      $cca->setSupressErrDisplay(TRUE);
      $mailById = [];
      $endpoint = '/contacts?status=all&limit=500';
      while ($endpoint) {
        $resp = $cca->apiCall($endpoint);
        if (!CcLogic::httpSucceeded((int) $cca->getHttpResponseCode())) {
          $say("$account: could not read contacts: HTTP " . $cca->getHttpResponseCode() . '. Nothing done.');
          $this->log()->error('Constant Contact email repair (@mode) did nothing: could not read contacts from @account, HTTP @code.', [
            '@mode' => $mode,
            '@account' => $account,
            '@code' => (int) $cca->getHttpResponseCode(),
          ]);
          return [];
        }
        foreach ($resp->contacts ?? [] as $contact) {
          // FALSE marks a contact that was deleted in Constant Contact.
          $mailById[$contact->contact_id] = empty($contact->deleted_at) ? strtolower($contact->email_address->address ?? '') : FALSE;
        }
        // The next link starts with the API version, which apiCall() adds.
        $endpoint = !empty($resp->_links->next->href) ? substr($resp->_links->next->href, 3) : NULL;
        usleep($this->pause);
      }

      $differs = 0;
      $missing = 0;
      $deleted = 0;
      foreach ($rows as $row) {
        $ids = json_decode((string) $row->ids, TRUE);
        $id = is_array($ids) ? ($ids[$account] ?? '') : '';
        if (!is_string($id) || strlen($id) != 36) {
          continue;
        }
        // Deleted and unknown contacts are reported, never repaired: a
        // contact may have been deleted on purpose.
        if (!isset($mailById[$id])) {
          $missing++;
        }
        elseif ($mailById[$id] === FALSE) {
          $deleted++;
        }
        elseif ($mailById[$id] !== strtolower((string) $row->mail)) {
          $differs++;
          $uids[$row->uid] = TRUE;
        }
      }
      $say("$account: contacts read " . count($mailById) . ", email differs $differs, contact deleted $deleted (left alone), contact not found $missing (left alone)");
    }

    $uids = array_keys($uids);
    $say('Users whose contact has a different address: ' . count($uids));
    if (count($uids) > $maxMismatches) {
      // This many at once is more likely a bad read than real changes.
      $say("That is more than --max-mismatches ($maxMismatches). Nothing done.");
      $this->log()->error('Constant Contact email repair (@mode) did nothing: @count users differ, more than the limit of @max.', [
        '@mode' => $mode,
        '@count' => count($uids),
        '@max' => $maxMismatches,
      ]);
      return [];
    }

    $tally = [];
    $changed = 0;
    $failuresInARow = 0;
    $stopped = '';
    foreach ($uids as $uid) {
      if ($apply && $limit > 0 && $changed >= $limit) {
        $stopped = "stopped at the limit of $limit users changed";
        break;
      }
      try {
        $user = User::load($uid);
        if (!$user) {
          continue;
        }
        $before = $user->get('field_constant_contact_id')->value;
        $results = $this->sync($user, !$apply);
        if ($apply && $user->get('field_constant_contact_id')->value !== $before) {
          $user->save();
        }
      }
      catch (\Throwable $e) {
        $results = ['error' => 'exception'];
        $say("  uid $uid: " . $e->getMessage());
      }
      foreach ($results as $account => $result) {
        $tally["$account: $result"] = ($tally["$account: $result"] ?? 0) + 1;
        if ($verbose) {
          $say("  uid $uid $account: $result");
        }
      }
      if (array_intersect($results, self::CHANGES)) {
        $changed++;
      }
      $failed = isset($results['error']) || in_array(self::RETRY, $results, TRUE);
      $failuresInARow = $failed ? $failuresInARow + 1 : 0;
      if ($failuresInARow >= self::REPAIR_MAX_FAILURES) {
        $stopped = 'stopped after ' . self::REPAIR_MAX_FAILURES . ' failures in a row';
        break;
      }
      usleep($this->pause);
    }
    ksort($tally);
    $summary = [];
    foreach ($tally as $result => $count) {
      $say(sprintf('  %-48s %d', $result, $count));
      $summary[] = "$result $count";
    }
    if ($stopped) {
      $say(ucfirst($stopped) . '.');
    }
    $this->log()->log($failuresInARow >= self::REPAIR_MAX_FAILURES ? 'error' : 'notice', 'Constant Contact email repair (@mode): @differ users differ, @changed @verb. @summary@stopped', [
      '@mode' => $mode,
      '@differ' => count($uids),
      '@changed' => $changed,
      '@verb' => $apply ? 'changed' : 'would change',
      '@summary' => $summary ? implode('; ', $summary) . '.' : '',
      '@stopped' => $stopped ? ' ' . ucfirst($stopped) . '.' : '',
    ]);
    return $tally;
  }

  /**
   * Syncs the user's contact in one Constant Contact account.
   *
   * @param \Drupal\user\UserInterface $user
   *   The user.
   * @param string $account
   *   The Constant Contact account.
   * @param array<string, mixed> $ids
   *   The user's contact ids keyed by account; updated on a relink.
   * @param bool $dryRun
   *   When TRUE, change nothing.
   */
  protected function syncAccount(UserInterface $user, string $account, array &$ids, bool $dryRun): string {
    $mail = (string) $user->getEmail();
    $uid = (int) $user->id();
    $linkedId = $ids[$account];
    $cca = $this->api($account);
    $cca->setSupressErrDisplay(TRUE);

    $linked = $cca->apiCall("/contacts/$linkedId");
    if (!$linked && $cca->getHttpResponseCode() != 404) {
      // Unreadable is not the same as gone. Change nothing for now.
      return $this->retry($uid, $account, 'read contact', $cca);
    }
    if ($linked && !empty($linked->deleted_at)) {
      // Someone deleted this contact in Constant Contact, perhaps at the
      // member's request. Replacing it would undo that.
      return $this->skip(self::LEFT_DELETED, $uid, $account, 'their contact was deleted in Constant Contact');
    }
    $usable = (bool) $linked;
    $linkedUnsubscribed = FALSE;
    if ($usable) {
      if (strcasecmp($linked->email_address->address ?? '', $mail) === 0) {
        return self::IN_SYNC;
      }
      $linkedUnsubscribed = ($linked->email_address->permission_to_send ?? '') === 'unsubscribed';
      // An unsubscribe the member made themselves stands, whatever address
      // they use now.
      if ($linkedUnsubscribed && ($linked->email_address->opt_out_source ?? '') !== 'Account') {
        return $this->skip(self::LEFT_UNSUBSCRIBED, $uid, $account, 'they unsubscribed themselves');
      }
    }

    // A different contact may already hold the new address. Constant Contact
    // does not allow two contacts with one address, so link to that one.
    $found = $cca->apiCall('/contacts?status=all&email=' . urlencode($mail));
    if (!CcLogic::httpSucceeded((int) $cca->getHttpResponseCode())) {
      return $this->retry($uid, $account, 'search by email', $cca);
    }
    $deletedHolder = FALSE;
    foreach ($found->contacts ?? [] as $other) {
      if ($other->contact_id === $linkedId) {
        continue;
      }
      if (!empty($other->deleted_at)) {
        $deletedHolder = TRUE;
        continue;
      }
      $otherUnsubscribed = ($other->email_address->permission_to_send ?? '') === 'unsubscribed';
      // The old contact comes off the lists only if it was receiving mail.
      $oldId = ($usable && !$linkedUnsubscribed) ? $linkedId : NULL;
      return $this->relink($user, $cca, $account, $ids, $other->contact_id, !$otherUnsubscribed, $oldId, $dryRun);
    }
    if ($deletedHolder) {
      // Adding it to a list would revive a contact someone deleted.
      return $this->skip(self::LEFT_DELETED, $uid, $account, 'their new address belongs to a deleted contact');
    }
    // From here the only change left is a new address on the linked contact.
    // Where that is not clearly right, nothing is done: no contact is made.
    if (!$usable) {
      return $this->skip(self::LEFT_MISSING, $uid, $account, 'their contact was not found and no contact has their new address');
    }
    if ($linkedUnsubscribed) {
      return $this->skip(self::LEFT_ACCOUNT_UNSUBSCRIBED, $uid, $account, 'their contact was unsubscribed from the account side and no contact has their new address');
    }
    if ($this->isShared($linkedId, $uid)) {
      // Another user's mail goes to this contact too.
      return $this->skip(self::LEFT_SHARED, $uid, $account, 'another user is linked to the same contact');
    }
    if ($dryRun) {
      return self::UPDATED;
    }

    $first = $user->hasField('field_user_first_name') ? $user->get('field_user_first_name')->getString() : '';
    $last = $user->hasField('field_user_last_name') ? $user->get('field_user_last_name')->getString() : '';
    if ($cca->updateContact($linkedId, $first, $last, $mail)) {
      $this->log()->notice('Constant Contact (@account) change for user @uid: contact @id address changed from @old to @new.', [
        '@account' => $account,
        '@uid' => $uid,
        '@id' => $linkedId,
        '@old' => $linked->email_address->address ?? '',
        '@new' => $mail,
      ]);
      return self::UPDATED;
    }
    $code = (int) $cca->getHttpResponseCode();
    if (!in_array($code, [400, 409], TRUE)) {
      // Busy, unreachable or unauthorized is not a refusal.
      return $this->retry($uid, $account, 'update email', $cca);
    }
    $this->log()->warning('Constant Contact (@account) refused the email update for user @uid (contact @id): HTTP @code. Nothing was changed, and group email is not following their address change.', [
      '@account' => $account,
      '@uid' => $uid,
      '@id' => $linkedId,
      '@code' => $code,
    ]);
    return self::REFUSED;
  }

  /**
   * Points the user at another contact and moves their group lists to it.
   *
   * The lists are added before the link is stored, and the old contact comes
   * off them last. If adding fails the link is left alone, so the next
   * attempt starts from the same place, and a half-finished move leaves mail
   * going to both addresses, never to neither.
   *
   * @param \Drupal\user\UserInterface $user
   *   The user.
   * @param \Drupal\access_affinitygroup\Plugin\ConstantContactApi $cca
   *   The API client.
   * @param string $account
   *   The Constant Contact account.
   * @param array<string, mixed> $ids
   *   The user's contact ids keyed by account; updated on success.
   * @param string $newId
   *   The contact to link.
   * @param bool $addLists
   *   FALSE when the contact is unsubscribed and must not be put on lists.
   * @param string|null $oldId
   *   A contact to take off the user's group lists, if any.
   * @param bool $dryRun
   *   When TRUE, change nothing.
   */
  protected function relink(UserInterface $user, ConstantContactApi $cca, string $account, array &$ids, string $newId, bool $addLists, ?string $oldId, bool $dryRun): string {
    $result = $addLists ? self::RELINKED : self::RELINKED_UNSUBSCRIBED;
    if ($dryRun) {
      return $result;
    }
    $uid = (int) $user->id();
    $listIds = $this->groupListIds($uid, $account);
    if ($addLists) {
      foreach (array_chunk($listIds, self::LIST_CHUNK) as $chunk) {
        $cca->apiCall('/activities/add_list_memberships', json_encode([
          'source' => ['contact_ids' => [$newId]],
          'list_ids' => $chunk,
        ]), 'POST');
        if (!CcLogic::httpSucceeded((int) $cca->getHttpResponseCode())) {
          return $this->retry($uid, $account, 'add to group lists', $cca);
        }
      }
    }
    $previousId = (string) ($ids[$account] ?? '');
    $ids[$account] = $newId;

    // Stop group mail to the old address, unless another user's mail goes to
    // that contact as well.
    $removed = [];
    if ($oldId && $listIds && !$this->isShared($oldId, $uid)) {
      foreach (array_chunk($listIds, self::LIST_CHUNK) as $chunk) {
        $cca->apiCall('/activities/remove_list_memberships', json_encode([
          'source' => ['contact_ids' => [$oldId]],
          'list_ids' => $chunk,
        ]), 'POST');
        if (CcLogic::httpSucceeded((int) $cca->getHttpResponseCode())) {
          $removed = array_merge($removed, $chunk);
          continue;
        }
        $this->log()->error('Constant Contact (@account) did not take the old contact @id of user @uid off their group lists: HTTP @code. Group email may still reach the old address.', [
          '@account' => $account,
          '@uid' => $uid,
          '@id' => $oldId,
          '@code' => $cca->getHttpResponseCode(),
        ]);
      }
    }
    $this->log()->notice('Constant Contact (@account) change for user @uid: link moved from contact @old to contact @new. Lists added to the new contact: @added. Lists removed from the old contact: @removed.', [
      '@account' => $account,
      '@uid' => $uid,
      '@old' => $previousId,
      '@new' => $newId,
      '@added' => $addLists && $listIds ? implode(', ', $listIds) : 'none',
      '@removed' => $removed ? implode(', ', $removed) : 'none',
    ]);
    return $result;
  }

  /**
   * Logs why a user was left alone and returns the result.
   */
  protected function skip(string $result, int $uid, string $account, string $reason): string {
    $this->log()->notice('Constant Contact (@account): user @uid left alone, @reason.', [
      '@account' => $account,
      '@uid' => $uid,
      '@reason' => $reason,
      '@result' => $result,
    ]);
    return $result;
  }

  /**
   * Logs a failure worth another attempt and returns RETRY.
   */
  protected function retry(int $uid, string $account, string $step, ConstantContactApi $cca): string {
    $this->log()->warning('Constant Contact (@account) could not @step for user @uid: HTTP @code. Will retry.', [
      '@account' => $account,
      '@step' => $step,
      '@uid' => $uid,
      '@code' => (int) $cca->getHttpResponseCode(),
    ]);
    return self::RETRY;
  }

  /**
   * TRUE when another user is linked to the same contact.
   *
   * Two accounts that once had the same address share one contact, because
   * Constant Contact returns the existing contact for a known address.
   */
  protected function isShared(string $contactId, int $uid): bool {
    $query = $this->database->select('user__field_constant_contact_id', 'cc');
    $query->addExpression('COUNT(*)');
    $query->condition('cc.field_constant_contact_id_value', '%' . $this->database->escapeLike($contactId) . '%', 'LIKE')
      ->condition('cc.entity_id', $uid, '<>');
    return (int) $query->execute()->fetchField() > 0;
  }

  /**
   * Returns the list ids of the user's groups in one Constant Contact account.
   *
   * Membership is a flag on the group's taxonomy term; the group node holds
   * the list id. Groups on the Open OnDemand domain keep their lists in the
   * Open OnDemand account, and every other group in the support account.
   *
   * @return string[]
   *   List ids.
   */
  protected function groupListIds(int $uid, string $account): array {
    $query = $this->database->select('flagging', 'f');
    $query->join('node__field_affinity_group', 'ag', 'ag.field_affinity_group_target_id = f.entity_id');
    $query->join('node__field_list_id', 'l', 'l.entity_id = ag.entity_id');
    $query->fields('l', ['field_list_id_value'])
      ->condition('f.flag_id', 'affinity_group')
      ->condition('f.uid', $uid)
      ->condition('ag.bundle', 'affinity_group')
      ->distinct();
    if ($account === 'openondemand' || $account === 'support') {
      $ood = $this->database->select('node__field_domain_access', 'd')
        ->fields('d', ['entity_id'])
        ->condition('d.field_domain_access_target_id', self::OOD_DOMAIN);
      $query->condition('ag.entity_id', $ood, $account === 'openondemand' ? 'IN' : 'NOT IN');
    }
    return array_values(array_filter($query->execute()->fetchCol()));
  }

  /**
   * Returns the Constant Contact accounts this environment may sync.
   *
   * Live holds contacts in two accounts. Every other environment resolves to
   * the test account, so a copy of the live database can never reach them.
   *
   * @return string[]
   *   Account names.
   */
  public function accounts(): array {
    $pantheonEnv = getenv('PANTHEON_ENVIRONMENT');
    if (CcLogic::isLiveEnv($pantheonEnv === FALSE ? NULL : $pantheonEnv)) {
      return ['support', 'openondemand'];
    }
    return [(new ConstantContactApi())->currentEnvironment()];
  }

  /**
   * Returns the user's stored contact ids keyed by account.
   *
   * @return array<string, mixed>
   *   Empty when the user has none, or holds the old single-id format.
   */
  protected function storedIds(UserInterface $user): array {
    if (!$user->hasField('field_constant_contact_id')) {
      return [];
    }
    $ids = json_decode((string) $user->get('field_constant_contact_id')->value, TRUE);
    return is_array($ids) ? $ids : [];
  }

  /**
   * TRUE when the site allows Constant Contact calls.
   */
  protected function enabled(): bool {
    return isCCEnabled();
  }

  /**
   * Returns the API client for an account.
   */
  public function api(string $account): ConstantContactApi {
    return $this->apiFactory ? ($this->apiFactory)($account) : new ConstantContactApi($account);
  }

  /**
   * Returns the module's log channel.
   */
  protected function log(): LoggerInterface {
    return $this->loggerFactory->get('access_affinitygroup');
  }

}
