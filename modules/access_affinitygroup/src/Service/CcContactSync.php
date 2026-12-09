<?php

namespace Drupal\access_affinitygroup\Service;

use Drupal\access_affinitygroup\CcLogic;
use Drupal\access_affinitygroup\Plugin\ConstantContactApi;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Queue\QueueFactory;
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
 */
class CcContactSync {

  /**
   * The queue of users whose email changed.
   */
  const QUEUE = 'access_affinitygroup_cc_contact_sync';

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
   * Constant Contact could not be reached or was busy; try again later.
   */
  const RETRY = 'retry';

  /**
   * Constant Contact rejected the change; trying again will not help.
   */
  const FAILED = 'failed';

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
  ) {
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
      return self::LEFT_DELETED;
    }
    // Only a contact Constant Contact has no record of at all is replaced.
    $usable = (bool) $linked;
    $linkedUnsubscribed = FALSE;
    if ($usable) {
      if (strcasecmp($linked->email_address->address ?? '', $mail) === 0) {
        return self::IN_SYNC;
      }
      $linkedUnsubscribed = ($linked->email_address->permission_to_send ?? '') === 'unsubscribed';
      // An unsubscribe the member made themselves stands, whatever address
      // they use now. Only one made from the account side is replaced.
      if ($linkedUnsubscribed && ($linked->email_address->opt_out_source ?? '') !== 'Account') {
        return self::LEFT_UNSUBSCRIBED;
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
      $this->log()->warning('Constant Contact (@account): the new address of user @uid belongs to a deleted contact, which is not revived. Group email is not following the address change.', [
        '@account' => $account,
        '@uid' => $uid,
      ]);
      return self::LEFT_DELETED;
    }

    if (!$usable || $linkedUnsubscribed) {
      return $this->createAndRelink($user, $cca, $account, $ids, NULL, $dryRun);
    }
    if ($this->isShared($linkedId, $uid)) {
      // Another user's mail goes to this contact too; leave it as it is.
      return $this->createAndRelink($user, $cca, $account, $ids, NULL, $dryRun);
    }
    if ($dryRun) {
      return self::UPDATED;
    }

    $first = $user->hasField('field_user_first_name') ? $user->get('field_user_first_name')->getString() : '';
    $last = $user->hasField('field_user_last_name') ? $user->get('field_user_last_name')->getString() : '';
    if ($cca->updateContact($linkedId, $first, $last, $mail)) {
      return self::UPDATED;
    }
    $code = (int) $cca->getHttpResponseCode();
    if (!in_array($code, [400, 409], TRUE)) {
      // Busy, unreachable or unauthorized is not a refusal. Creating a second
      // contact now would leave the old one receiving mail as well.
      return $this->retry($uid, $account, 'update email', $cca);
    }
    $this->log()->warning('Constant Contact (@account) refused the email update for user @uid (contact @id): HTTP @code. Linking a contact for the new address instead.', [
      '@account' => $account,
      '@uid' => $uid,
      '@id' => $linkedId,
      '@code' => $code,
    ]);
    return $this->createAndRelink($user, $cca, $account, $ids, $linkedId, $dryRun);
  }

  /**
   * Creates a contact for the user's email and links the user to it.
   *
   * @param \Drupal\user\UserInterface $user
   *   The user.
   * @param \Drupal\access_affinitygroup\Plugin\ConstantContactApi $cca
   *   The API client.
   * @param string $account
   *   The Constant Contact account.
   * @param array<string, mixed> $ids
   *   The user's contact ids keyed by account; updated on success.
   * @param string|null $oldId
   *   A contact to take off the user's group lists, if any.
   * @param bool $dryRun
   *   When TRUE, change nothing.
   */
  protected function createAndRelink(UserInterface $user, ConstantContactApi $cca, string $account, array &$ids, ?string $oldId, bool $dryRun): string {
    if ($dryRun) {
      return self::RELINKED;
    }
    $first = $user->hasField('field_user_first_name') ? $user->get('field_user_first_name')->getString() : '';
    $last = $user->hasField('field_user_last_name') ? $user->get('field_user_last_name')->getString() : '';
    $newId = $cca->addContact($first, $last, $user->getEmail());
    if (empty($newId) || !is_string($newId)) {
      $code = (int) $cca->getHttpResponseCode();
      if ($code >= 400 && $code < 500 && !in_array($code, [401, 408, 429], TRUE)) {
        $this->log()->error('Constant Contact (@account) would not create a contact for the new address of user @uid: HTTP @code. Group email is not following the address change.', [
          '@account' => $account,
          '@uid' => $user->id(),
          '@code' => $code,
        ]);
        return self::FAILED;
      }
      return $this->retry((int) $user->id(), $account, 'create contact', $cca);
    }
    return $this->relink($user, $cca, $account, $ids, $newId, TRUE, $oldId, FALSE);
  }

  /**
   * Points the user at another contact and moves their group lists to it.
   *
   * The lists are added before the link is stored. If that fails the link is
   * left alone, so the next attempt starts from the same place.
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
    $ids[$account] = $newId;

    // Stop group mail to the old address, unless another user's mail goes to
    // that contact as well.
    if ($oldId && $listIds && !$this->isShared($oldId, $uid)) {
      foreach (array_chunk($listIds, self::LIST_CHUNK) as $chunk) {
        $cca->apiCall('/activities/remove_list_memberships', json_encode([
          'source' => ['contact_ids' => [$oldId]],
          'list_ids' => $chunk,
        ]), 'POST');
        if (!CcLogic::httpSucceeded((int) $cca->getHttpResponseCode())) {
          $this->log()->error('Constant Contact (@account) did not take the old contact @id of user @uid off their group lists: HTTP @code. Group email may still reach the old address.', [
            '@account' => $account,
            '@uid' => $uid,
            '@id' => $oldId,
            '@code' => $cca->getHttpResponseCode(),
          ]);
        }
      }
    }
    $this->log()->notice('Constant Contact (@account): user @uid linked to contact @id; @count group lists requested.', [
      '@account' => $account,
      '@uid' => $uid,
      '@id' => $newId,
      '@count' => $addLists ? count($listIds) : 0,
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
