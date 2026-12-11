<?php

namespace Drupal\Tests\access_affinitygroup\Kernel;

use Drupal\access_affinitygroup\Plugin\ConstantContactApi;
use Drupal\access_affinitygroup\Service\CcContactSync;
use Drupal\access_affinitygroup\Plugin\QueueWorker\CcContactSyncWorker;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Tests that a user's Constant Contact contact follows their email (D8-3171).
 *
 * @group access_affinitygroup
 */
class CcContactSyncTest extends KernelTestBase {

  const OLD_ID = '11111111-1111-1111-1111-111111111111';
  const NEW_ID = '22222222-2222-2222-2222-222222222222';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'options',
    'text',
    'filter',
    'taxonomy',
    'workflows',
    'content_moderation',
    'access',
    'access_affinitygroup',
    'access_news',
    'key',
  ];

  /**
   * Collected log records.
   *
   * @var array
   */
  protected array $logs = [];

  /**
   * The fake client for the support account.
   *
   * @var object
   */
  protected $api;

  /**
   * The fake client for the Open OnDemand account.
   *
   * @var object
   */
  protected $oodApi;

  /**
   * The service under test, with its outside lookups replaced.
   *
   * @var \Drupal\access_affinitygroup\Service\CcContactSync
   */
  protected $sync;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('access.access_id_resolver', 'Drupal\access\AccessIdResolver')
      ->addArgument(new Reference('entity_type.manager'))
      ->addArgument(new Reference('database'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['filter']);

    foreach (['field_constant_contact_id', 'field_user_first_name', 'field_user_last_name'] as $name) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'user',
        'type' => 'string',
      ])->save();
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => 'user',
        'bundle' => 'user',
      ])->save();
    }

    $logs = &$this->logs;
    $logger = new class($logs) implements LoggerInterface {

      use RfcLoggerTrait;

      /**
       * Constructs the collector.
       */
      public function __construct(protected array &$logs) {
      }

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->logs[] = ['level' => (int) $level, 'message' => (string) $message, 'context' => $context];
      }

    };
    $this->container->get('logger.factory')->addLogger($logger);

    $this->api = $this->fakeApi();
    $this->oodApi = $this->fakeApi();

    $this->sync = new class($this->container->get('database'), $this->container->get('logger.factory'), $this->container->get('queue'), $this->container->get('datetime.time'), $this->container->get('state')) extends CcContactSync {

      /**
       * List ids of the user's groups, keyed by account.
       *
       * @var array
       */
      public array $lists = ['support' => ['list-a', 'list-b'], 'openondemand' => ['ood-list']];

      /**
       * Whether Constant Contact calls are allowed.
       *
       * @var bool
       */
      public bool $on = TRUE;

      /**
       * The accounts this environment may sync.
       *
       * @var string[]
       */
      public array $accountList = ['support'];

      /**
       * {@inheritdoc}
       */
      protected int $pause = 0;

      /**
       * {@inheritdoc}
       */
      protected function groupListIds(int $uid, string $account): array {
        return $this->lists[$account] ?? [];
      }

      /**
       * {@inheritdoc}
       */
      protected function enabled(): bool {
        return $this->on;
      }

      /**
       * {@inheritdoc}
       */
      public function accounts(): array {
        return $this->accountList;
      }

    };
    $apis = ['support' => $this->api, 'openondemand' => $this->oodApi];
    $this->sync->setApiFactory(fn(string $account) => $apis[$account]);
    $this->container->set('access_affinitygroup.cc_contact_sync', $this->sync);
    // Most tests exercise the worker with changes switched on.
    $this->container->get('state')->set(CcContactSync::APPLY_STATE, TRUE);
  }

  /**
   * Builds a fake Constant Contact client that records write calls.
   */
  protected function fakeApi(): object {
    return new class() extends ConstantContactApi {

      /**
       * Contacts keyed by id: email, status, source, deleted.
       *
       * @var array
       */
      public array $contacts = [];

      /**
       * Ordered record of write calls.
       *
       * @var array
       */
      public array $calls = [];

      /**
       * HTTP status to fail a step with: READ, SEARCH, LIST, PUT, LISTS, UNLIST.
       *
       * @var int[]
       */
      public array $fail = [];

      /**
       * Status of the last call.
       *
       * @var int
       */
      public int $code = 200;

      /**
       * Skips the real constructor, which reads tokens and keys.
       */
      public function __construct() {
      }

      /**
       * {@inheritdoc}
       */
      public function getEnvironment() {
        return 'support';
      }

      /**
       * {@inheritdoc}
       */
      public function setSupressErrDisplay($v) {
      }

      /**
       * {@inheritdoc}
       */
      public function getHttpResponseCode() {
        return $this->code;
      }

      /**
       * {@inheritdoc}
       */
      public function getErrorMessage() {
        return $this->code == 200 ? NULL : 'refused';
      }

      /**
       * Sets the status for a step; TRUE when the step should fail.
       */
      private function failing(string $step): bool {
        $this->code = $this->fail[$step] ?? 200;
        return $this->code != 200;
      }

      /**
       * Builds the object the API returns for one contact.
       */
      private function contact(string $id): object {
        $c = $this->contacts[$id];
        return (object) [
          'contact_id' => $id,
          'deleted_at' => empty($c['deleted']) ? NULL : '2026-01-01T00:00:00Z',
          'email_address' => (object) [
            'address' => $c['email'],
            'permission_to_send' => $c['status'],
            'opt_out_source' => $c['source'] ?? NULL,
          ],
        ];
      }

      /**
       * {@inheritdoc}
       */
      public function apiCall($endpoint, $post_data = NULL, $type = 'GET', $retryCount = 0) {
        if ($type === 'GET' && preg_match('#^/contacts/([0-9a-f-]{36})$#', $endpoint, $m)) {
          if ($this->failing('READ')) {
            return NULL;
          }
          if (!isset($this->contacts[$m[1]])) {
            $this->code = 404;
            return NULL;
          }
          return $this->contact($m[1]);
        }
        if ($type === 'GET' && $endpoint === '/contacts?status=all&limit=500') {
          if ($this->failing('LIST')) {
            return NULL;
          }
          return (object) ['contacts' => array_map(fn($id) => $this->contact($id), array_keys($this->contacts))];
        }
        if ($type === 'GET' && preg_match('#^/contacts\?.*email=([^&]+)#', $endpoint, $m)) {
          if ($this->failing('SEARCH')) {
            return NULL;
          }
          $mail = urldecode($m[1]);
          $found = [];
          foreach ($this->contacts as $id => $c) {
            if ($c['email'] === $mail) {
              $found[] = $this->contact($id);
            }
          }
          return (object) ['contacts' => $found];
        }
        if ($type === 'PUT' && preg_match('#^/contacts/([0-9a-f-]{36})$#', $endpoint, $m)) {
          $address = json_decode($post_data, TRUE)['email_address']['address'];
          $this->calls[] = ['PUT', $m[1], $address];
          if ($this->failing('PUT')) {
            return NULL;
          }
          $this->contacts[$m[1]]['email'] = $address;
          return (object) ['contact_id' => $m[1]];
        }
        if ($type === 'POST' && $endpoint === '/activities/add_list_memberships') {
          $d = json_decode($post_data, TRUE);
          $this->calls[] = ['LISTS', $d['source']['contact_ids'], $d['list_ids']];
          return $this->failing('LISTS') ? NULL : (object) ['activity_id' => 'a'];
        }
        if ($type === 'POST' && $endpoint === '/activities/remove_list_memberships') {
          $d = json_decode($post_data, TRUE);
          $this->calls[] = ['UNLIST', $d['source']['contact_ids'], $d['list_ids']];
          return $this->failing('UNLIST') ? NULL : (object) ['activity_id' => 'r'];
        }
        throw new \LogicException("Unexpected Constant Contact call: $type $endpoint");
      }

      /**
       * {@inheritdoc}
       */
      public function addContact($firstname, $lastname, $mail) {
        throw new \LogicException('The sync must never create a contact.');
      }

    };
  }

  /**
   * Creates a saved user linked to the old contact in the support account.
   */
  protected function linkedUser(string $name = 'member', string $mail = 'old@example.edu', string $oodId = ''): User {
    $this->api->contacts[self::OLD_ID] = ['email' => $mail, 'status' => 'implicit'];
    $user = User::create([
      'name' => $name,
      'mail' => $mail,
      'status' => 1,
      'field_user_first_name' => 'Pat',
      'field_user_last_name' => 'Member',
      'field_constant_contact_id' => json_encode(['test' => '', 'openondemand' => $oodId, 'support' => self::OLD_ID]),
    ]);
    $user->save();
    return $user;
  }

  /**
   * Changes the user's email, then runs the sync as the queue worker would.
   *
   * @return array<string, string>
   *   The sync results by account.
   */
  protected function changeEmailAndSync(User $user, string $mail = 'new@example.edu'): array {
    $user->setEmail($mail)->save();
    $before = $user->get('field_constant_contact_id')->value;
    $results = $this->sync->sync($user);
    if ($user->get('field_constant_contact_id')->value !== $before) {
      $user->save();
    }
    return $results;
  }

  /**
   * Returns the support contact id stored on the user.
   */
  protected function storedId(User $user, string $account = 'support'): string {
    $this->container->get('entity_type.manager')->getStorage('user')->resetCache();
    return json_decode(User::load($user->id())->get('field_constant_contact_id')->value, TRUE)[$account];
  }

  /**
   * Returns the per-user problems logged at warning level or worse.
   */
  protected function problems(): array {
    return array_values(array_filter($this->logs, fn($l) => $l['level'] <= 4 && isset($l['context']['@uid'])));
  }

  /**
   * Returns the number of users waiting in the sync queue.
   */
  protected function queued(): int {
    return (int) $this->container->get('queue')->get(CcContactSync::QUEUE)->numberOfItems();
  }

  /**
   * Returns the change records logged, oldest first.
   */
  protected function changesLogged(): array {
    return array_values(array_filter($this->logs, fn($l) => str_contains($l['message'], ' change for user ')));
  }

  /**
   * Returns the result of each "left alone" line logged.
   *
   * @return string[]
   *   Result constants.
   */
  protected function skipsLogged(): array {
    $skips = array_filter($this->logs, fn($l) => str_contains($l['message'], 'left alone'));
    return array_values(array_map(fn($l) => $l['context']['@result'], $skips));
  }

  /**
   * An email change updates the linked contact's address once.
   */
  public function testEmailChangeUpdatesLinkedContact(): void {
    $user = $this->linkedUser();

    $this->assertSame(['support' => CcContactSync::UPDATED], $this->changeEmailAndSync($user));
    $this->assertSame([['PUT', self::OLD_ID, 'new@example.edu']], $this->api->calls);
    $this->assertSame(self::OLD_ID, $this->storedId($user));
    $this->assertSame([], $this->problems());
  }

  /**
   * A contact already on the user's address is left alone.
   */
  public function testContactAlreadyOnTheAddressMakesNoWrite(): void {
    $user = $this->linkedUser();
    $this->api->contacts[self::OLD_ID]['email'] = 'NEW@example.edu';

    $this->assertSame(['support' => CcContactSync::IN_SYNC], $this->changeEmailAndSync($user));
    $this->assertSame([], $this->api->calls);
  }

  /**
   * A refused update changes nothing and is logged; no contact is created.
   */
  public function testRefusedUpdateChangesNothing(): void {
    $user = $this->linkedUser();
    $this->api->fail = ['PUT' => 400];

    $this->assertSame(['support' => CcContactSync::REFUSED], $this->changeEmailAndSync($user));
    $this->assertSame([['PUT', self::OLD_ID, 'new@example.edu']], $this->api->calls);
    $this->assertSame(self::OLD_ID, $this->storedId($user));
    $problems = $this->problems();
    $this->assertCount(1, $problems);
    $this->assertStringContainsString('refused', $problems[0]['message']);
    $this->assertSame((int) $user->id(), $problems[0]['context']['@uid']);
    $this->assertSame(400, $problems[0]['context']['@code']);
  }

  /**
   * A busy or unreachable Constant Contact is retried, never worked around.
   *
   * @dataProvider transientCodes
   */
  public function testTransientUpdateFailureChangesNothing(int $code): void {
    $user = $this->linkedUser();
    $this->api->fail = ['PUT' => $code];

    $this->assertSame(['support' => CcContactSync::RETRY], $this->changeEmailAndSync($user));
    $this->assertSame([['PUT', self::OLD_ID, 'new@example.edu']], $this->api->calls);
    $this->assertSame(self::OLD_ID, $this->storedId($user));
    $problems = $this->problems();
    $this->assertCount(1, $problems);
    $this->assertSame($code, $problems[0]['context']['@code']);
  }

  /**
   * Statuses that mean "try again", not "refused".
   */
  public static function transientCodes(): array {
    return [[0], [401], [429], [500], [504]];
  }

  /**
   * An unreadable linked contact is retried and nothing is written.
   */
  public function testUnreadableContactChangesNothing(): void {
    $user = $this->linkedUser();
    $this->api->fail = ['READ' => 500];

    $this->assertSame(['support' => CcContactSync::RETRY], $this->changeEmailAndSync($user));
    $this->assertSame([], $this->api->calls);
    $this->assertSame(self::OLD_ID, $this->storedId($user));
  }

  /**
   * A failed search is retried and nothing is written.
   */
  public function testFailedSearchChangesNothing(): void {
    $user = $this->linkedUser();
    $this->api->fail = ['SEARCH' => 500];

    $this->assertSame(['support' => CcContactSync::RETRY], $this->changeEmailAndSync($user));
    $this->assertSame([], $this->api->calls);
  }

  /**
   * A failed list add leaves the old link, so the retry starts over.
   */
  public function testFailedListAddKeepsTheOldLink(): void {
    $user = $this->linkedUser();
    $this->api->contacts[self::NEW_ID] = ['email' => 'new@example.edu', 'status' => 'implicit'];
    $this->api->fail = ['LISTS' => 500];

    $this->assertSame(['support' => CcContactSync::RETRY], $this->changeEmailAndSync($user));
    $this->assertSame(self::OLD_ID, $this->storedId($user));
    $this->assertNotContains('UNLIST', array_column($this->api->calls, 0));
  }

  /**
   * A linked contact that cannot be found is left alone, with the reason.
   */
  public function testMissingContactIsLeftAlone(): void {
    $user = $this->linkedUser();
    unset($this->api->contacts[self::OLD_ID]);

    $this->assertSame(['support' => CcContactSync::LEFT_MISSING], $this->changeEmailAndSync($user));
    $this->assertSame([], $this->api->calls);
    $this->assertSame(self::OLD_ID, $this->storedId($user));
    $this->assertSame([CcContactSync::LEFT_MISSING], $this->skipsLogged());
  }

  /**
   * A missing linked contact is replaced by one that has the new address.
   */
  public function testMissingContactIsRelinkedToExistingOne(): void {
    $user = $this->linkedUser();
    unset($this->api->contacts[self::OLD_ID]);
    $this->api->contacts[self::NEW_ID] = ['email' => 'new@example.edu', 'status' => 'implicit'];

    $this->assertSame(['support' => CcContactSync::RELINKED], $this->changeEmailAndSync($user));
    $this->assertSame([['LISTS', [self::NEW_ID], ['list-a', 'list-b']]], $this->api->calls);
    $this->assertSame(self::NEW_ID, $this->storedId($user));
  }

  /**
   * A deleted linked contact is left deleted: not revived, not replaced.
   */
  public function testDeletedLinkedContactIsLeftAlone(): void {
    $user = $this->linkedUser();
    $this->api->contacts[self::OLD_ID]['deleted'] = TRUE;

    $this->assertSame(['support' => CcContactSync::LEFT_DELETED], $this->changeEmailAndSync($user));
    $this->assertSame([], $this->api->calls);
    $this->assertSame(self::OLD_ID, $this->storedId($user));
  }

  /**
   * A contact that already holds the new address is linked instead.
   */
  public function testExistingContactForNewAddressIsLinked(): void {
    $user = $this->linkedUser();
    $this->api->contacts[self::NEW_ID] = ['email' => 'new@example.edu', 'status' => 'implicit'];

    $this->assertSame(['support' => CcContactSync::RELINKED], $this->changeEmailAndSync($user));
    $this->assertSame([
      ['LISTS', [self::NEW_ID], ['list-a', 'list-b']],
      ['UNLIST', [self::OLD_ID], ['list-a', 'list-b']],
    ], $this->api->calls);
    $this->assertSame(self::NEW_ID, $this->storedId($user));
  }

  /**
   * An unsubscribed contact on the new address is linked but not listed.
   */
  public function testExistingUnsubscribedContactIsLinkedWithoutLists(): void {
    $user = $this->linkedUser();
    $this->api->contacts[self::NEW_ID] = [
      'email' => 'new@example.edu',
      'status' => 'unsubscribed',
      'source' => 'Contact',
    ];

    $this->assertSame(['support' => CcContactSync::RELINKED_UNSUBSCRIBED], $this->changeEmailAndSync($user));
    $this->assertNotContains('LISTS', array_column($this->api->calls, 0));
    $this->assertSame(self::NEW_ID, $this->storedId($user));
  }

  /**
   * A deleted contact on the new address is never revived.
   */
  public function testDeletedContactOnNewAddressIsNotRevived(): void {
    $user = $this->linkedUser();
    $this->api->contacts[self::NEW_ID] = ['email' => 'new@example.edu', 'status' => 'implicit', 'deleted' => TRUE];

    $this->assertSame(['support' => CcContactSync::LEFT_DELETED], $this->changeEmailAndSync($user));
    $this->assertSame([], $this->api->calls);
    $this->assertSame(self::OLD_ID, $this->storedId($user));
  }

  /**
   * A member's own unsubscribe is respected: nothing is changed.
   */
  public function testSelfUnsubscribedContactIsLeftAlone(): void {
    $user = $this->linkedUser();
    $this->api->contacts[self::OLD_ID] = [
      'email' => 'old@example.edu',
      'status' => 'unsubscribed',
      'source' => 'Contact',
    ];

    $this->assertSame(['support' => CcContactSync::LEFT_UNSUBSCRIBED], $this->changeEmailAndSync($user));
    $this->assertSame([], $this->api->calls);
    $this->assertSame(self::OLD_ID, $this->storedId($user));
    $this->assertSame([CcContactSync::LEFT_UNSUBSCRIBED], $this->skipsLogged());
  }

  /**
   * Their own unsubscribe stands even if another contact has the address.
   */
  public function testSelfUnsubscribeWinsOverAnotherContact(): void {
    $user = $this->linkedUser();
    $this->api->contacts[self::OLD_ID] = [
      'email' => 'old@example.edu',
      'status' => 'unsubscribed',
      'source' => 'Contact',
    ];
    $this->api->contacts[self::NEW_ID] = ['email' => 'new@example.edu', 'status' => 'implicit'];

    $this->assertSame(['support' => CcContactSync::LEFT_UNSUBSCRIBED], $this->changeEmailAndSync($user));
    $this->assertSame([], $this->api->calls);
    $this->assertSame(self::OLD_ID, $this->storedId($user));
  }

  /**
   * An account-side unsubscribe with no other contact is left alone.
   */
  public function testAccountUnsubscribedContactIsLeftAlone(): void {
    $user = $this->linkedUser();
    $this->api->contacts[self::OLD_ID] = [
      'email' => 'old@example.edu',
      'status' => 'unsubscribed',
      'source' => 'Account',
    ];

    $this->assertSame(['support' => CcContactSync::LEFT_ACCOUNT_UNSUBSCRIBED], $this->changeEmailAndSync($user));
    $this->assertSame([], $this->api->calls);
    $this->assertSame(self::OLD_ID, $this->storedId($user));
  }

  /**
   * An account-side unsubscribe is relinked to a contact on the new address.
   *
   * The old contact was not receiving mail, so it is not taken off lists.
   */
  public function testAccountUnsubscribedIsRelinkedToExistingContact(): void {
    $user = $this->linkedUser();
    $this->api->contacts[self::OLD_ID] = [
      'email' => 'old@example.edu',
      'status' => 'unsubscribed',
      'source' => 'Account',
    ];
    $this->api->contacts[self::NEW_ID] = ['email' => 'new@example.edu', 'status' => 'implicit'];

    $this->assertSame(['support' => CcContactSync::RELINKED], $this->changeEmailAndSync($user));
    $this->assertSame([['LISTS', [self::NEW_ID], ['list-a', 'list-b']]], $this->api->calls);
    $this->assertSame(self::NEW_ID, $this->storedId($user));
  }

  /**
   * A contact two users share is not moved, and no contact is created.
   */
  public function testSharedContactIsNotMoved(): void {
    $user = $this->linkedUser();
    $other = $this->linkedUser('housemate');

    $this->assertSame(['support' => CcContactSync::LEFT_SHARED], $this->changeEmailAndSync($user));
    $this->assertSame([], $this->api->calls);
    $this->assertSame('old@example.edu', $this->api->contacts[self::OLD_ID]['email']);
    $this->assertSame(self::OLD_ID, $this->storedId($user));
    $this->assertSame(self::OLD_ID, $this->storedId($other));
  }

  /**
   * A relink away from a shared contact leaves that contact on its lists.
   */
  public function testRelinkFromSharedContactKeepsItsLists(): void {
    $user = $this->linkedUser();
    $this->linkedUser('housemate');
    $this->api->contacts[self::NEW_ID] = ['email' => 'new@example.edu', 'status' => 'implicit'];

    $this->assertSame(['support' => CcContactSync::RELINKED], $this->changeEmailAndSync($user));
    $this->assertSame([['LISTS', [self::NEW_ID], ['list-a', 'list-b']]], $this->api->calls);
  }

  /**
   * Every change is logged with what it replaced, so it can be undone.
   */
  public function testChangesAreLoggedWithBeforeAndAfter(): void {
    $user = $this->linkedUser();
    $this->changeEmailAndSync($user);
    $change = $this->changesLogged()[0];
    $this->assertSame('old@example.edu', $change['context']['@old']);
    $this->assertSame('new@example.edu', $change['context']['@new']);
    $this->assertSame(self::OLD_ID, $change['context']['@id']);

    $this->logs = [];
    $this->api->contacts[self::NEW_ID] = ['email' => 'newer@example.edu', 'status' => 'implicit'];
    $this->changeEmailAndSync($user, 'newer@example.edu');
    $change = $this->changesLogged()[0];
    $this->assertSame(self::OLD_ID, $change['context']['@old']);
    $this->assertSame(self::NEW_ID, $change['context']['@new']);
    $this->assertSame('list-a, list-b', $change['context']['@added']);
    $this->assertSame('list-a, list-b', $change['context']['@removed']);
  }

  /**
   * More groups than one call allows are sent in several calls.
   */
  public function testManyListsAreChunked(): void {
    $user = $this->linkedUser();
    $this->api->contacts[self::NEW_ID] = ['email' => 'new@example.edu', 'status' => 'implicit'];
    $this->sync->lists['support'] = array_map(fn($i) => "list-$i", range(1, 120));

    $this->changeEmailAndSync($user);
    $adds = array_values(array_filter($this->api->calls, fn($c) => $c[0] === 'LISTS'));
    $this->assertSame([50, 50, 20], array_map(fn($c) => count($c[2]), $adds));
  }

  /**
   * On live both accounts are synced, each with its own groups' lists.
   */
  public function testBothAccountsAreSynced(): void {
    $oodId = '33333333-3333-3333-3333-333333333333';
    $user = $this->linkedUser('member', 'old@example.edu', $oodId);
    $this->sync->accountList = ['support', 'openondemand'];
    $this->oodApi->contacts[$oodId] = ['email' => 'old@example.edu', 'status' => 'implicit'];
    $this->oodApi->contacts[self::NEW_ID] = ['email' => 'new@example.edu', 'status' => 'implicit'];

    $this->assertSame([
      'support' => CcContactSync::UPDATED,
      'openondemand' => CcContactSync::RELINKED,
    ], $this->changeEmailAndSync($user));
    $this->assertSame([['PUT', self::OLD_ID, 'new@example.edu']], $this->api->calls);
    $this->assertSame([
      ['LISTS', [self::NEW_ID], ['ood-list']],
      ['UNLIST', [$oodId], ['ood-list']],
    ], $this->oodApi->calls);
    $this->assertSame(self::OLD_ID, $this->storedId($user));
    $this->assertSame(self::NEW_ID, $this->storedId($user, 'openondemand'));
  }

  /**
   * The dry run reports the action without calling a write endpoint.
   */
  public function testDryRunWritesNothing(): void {
    $user = $this->linkedUser();
    $user->setEmail('new@example.edu')->save();
    $this->assertSame(['support' => CcContactSync::UPDATED], $this->sync->sync($user, TRUE));

    $this->api->contacts[self::NEW_ID] = ['email' => 'new@example.edu', 'status' => 'implicit'];
    $this->assertSame(['support' => CcContactSync::RELINKED], $this->sync->sync($user, TRUE));

    $this->assertSame([], $this->api->calls);
    $this->assertSame(self::OLD_ID, $this->storedId($user));
  }

  /**
   * Saving a user queues a sync only when the email changed.
   */
  public function testOnlyAnEmailChangeIsQueued(): void {
    $user = $this->linkedUser();
    $this->assertSame(0, $this->queued());

    $user->set('field_user_first_name', 'Patricia')->save();
    $this->assertSame(0, $this->queued());

    $user->setEmail('new@example.edu')->save();
    $this->assertSame(1, $this->queued());
    $this->assertSame([], $this->api->calls, 'The save itself calls nothing.');
  }

  /**
   * Nothing is queued when off, suspended, or the user has no contact.
   */
  public function testNothingQueuedWhenThereIsNothingToSync(): void {
    $user = $this->linkedUser();
    $this->sync->setSuspended(TRUE);
    $user->setEmail('a@example.edu')->save();
    $this->sync->setSuspended(FALSE);

    $this->sync->on = FALSE;
    $user->setEmail('b@example.edu')->save();
    $this->sync->on = TRUE;

    $user->set('field_constant_contact_id', NULL)->setEmail('c@example.edu')->save();

    $this->assertSame(0, $this->queued());
  }

  /**
   * The queue worker syncs the user and stores a changed link.
   */
  public function testWorkerSyncsAndSavesTheLink(): void {
    $user = $this->linkedUser();
    $this->api->contacts[self::NEW_ID] = ['email' => 'new@example.edu', 'status' => 'implicit'];
    $user->setEmail('new@example.edu')->save();

    $queue = $this->container->get('queue')->get(CcContactSync::QUEUE);
    $item = $queue->claimItem();
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance(CcContactSync::QUEUE);
    $worker->processItem($item->data);

    $this->assertSame(self::NEW_ID, $this->storedId($user));
    $this->assertSame(1, $this->queued(), 'Storing the link queues nothing new.');
  }

  /**
   * Until switched on, the worker only reports what it would do.
   */
  public function testWorkerOnlyReportsUntilSwitchedOn(): void {
    $this->container->get('state')->delete(CcContactSync::APPLY_STATE);
    $this->assertFalse($this->sync->writesEnabled(), 'Off is the default.');
    $user = $this->linkedUser();
    $this->api->contacts[self::NEW_ID] = ['email' => 'new@example.edu', 'status' => 'implicit'];
    $user->setEmail('new@example.edu')->save();

    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance(CcContactSync::QUEUE);
    $worker->processItem(['uid' => (int) $user->id(), 'queued' => 1]);

    $this->assertSame([], $this->api->calls);
    $this->assertSame(self::OLD_ID, $this->storedId($user));
    $reports = array_values(array_filter($this->logs, fn($l) => str_contains($l['message'], 'report-only')));
    $this->assertCount(1, $reports);
    $this->assertSame(CcContactSync::RELINKED, $reports[0]['context']['@result']);
    $this->assertSame((int) $user->id(), $reports[0]['context']['@uid']);
  }

  /**
   * The worker asks for a later retry, and gives up after a day.
   */
  public function testWorkerRetriesThenGivesUp(): void {
    $user = $this->linkedUser();
    $user->setEmail('new@example.edu')->save();
    $this->api->fail = ['READ' => 500];
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance(CcContactSync::QUEUE);
    $now = $this->container->get('datetime.time')->getCurrentTime();

    try {
      $worker->processItem(['uid' => (int) $user->id(), 'queued' => $now]);
      $this->fail('A retry was expected.');
    }
    catch (DelayedRequeueException $e) {
      $this->assertSame(CcContactSyncWorker::RETRY_DELAY, $e->getDelay());
    }

    $worker->processItem(['uid' => (int) $user->id(), 'queued' => $now - CcContactSyncWorker::GIVE_UP_AFTER - 1]);
    $gaveUp = array_filter($this->logs, fn($l) => str_contains($l['message'], 'given up'));
    $this->assertCount(1, $gaveUp);
  }

  /**
   * Creates users whose contacts are still on an old address.
   *
   * @return \Drupal\user\Entity\User[]
   *   The users, in uid order.
   */
  protected function staleMembers(int $count): array {
    $users = [];
    for ($n = 1; $n <= $count; $n++) {
      $id = sprintf('aaaaaaaa-0000-0000-0000-%012d', $n);
      $this->api->contacts[$id] = ['email' => "old$n@example.edu", 'status' => 'implicit'];
      $user = User::create([
        'name' => "stale$n",
        'mail' => "new$n@example.edu",
        'status' => 1,
        'field_constant_contact_id' => json_encode(['test' => '', 'openondemand' => '', 'support' => $id]),
      ]);
      $user->save();
      $users[] = $user;
    }
    return $users;
  }

  /**
   * Runs the repair and returns its counts.
   *
   * @return array<string, int>
   *   Counts keyed by "account: result".
   */
  protected function repair(bool $apply, int $limit = 25, int $max = 500): array {
    return $this->sync->repair($apply, $limit, $max, function (string $line): void {});
  }

  /**
   * The repair dry run reports every stale user and changes nothing.
   */
  public function testRepairDryRunChangesNothing(): void {
    $this->staleMembers(3);
    $this->linkedUser();

    $this->assertSame(['support: updated' => 3], $this->repair(FALSE, 1));
    $this->assertSame([], $this->api->calls);
    $summary = array_values(array_filter($this->logs, fn($l) => str_contains($l['message'], 'email repair')));
    $this->assertCount(1, $summary);
    $this->assertSame(3, $summary[0]['context']['@differ']);
    $this->assertSame('would change', $summary[0]['context']['@verb']);
  }

  /**
   * An applied repair changes no more users than the limit.
   */
  public function testRepairStopsAtTheLimit(): void {
    $this->staleMembers(3);

    $this->assertSame(['support: updated' => 2], $this->repair(TRUE, 2));
    $this->assertCount(2, $this->api->calls);
    $this->assertSame(['support: updated' => 1], $this->repair(TRUE, 2), 'A second run finishes the rest.');
    $this->assertSame([], $this->repair(TRUE, 2), 'A third run finds nothing to do.');
  }

  /**
   * Users who are left alone do not use up the limit.
   */
  public function testRepairLimitCountsOnlyChanges(): void {
    $users = $this->staleMembers(3);
    $first = json_decode($users[0]->get('field_constant_contact_id')->value, TRUE)['support'];
    $this->api->contacts[$first]['status'] = 'unsubscribed';
    $this->api->contacts[$first]['source'] = 'Contact';

    $this->assertSame([
      'support: left_unsubscribed' => 1,
      'support: updated' => 2,
    ], $this->repair(TRUE, 2));
  }

  /**
   * More stale users than is plausible stops the run before any change.
   */
  public function testRepairDoesNothingWhenTooManyDiffer(): void {
    $this->staleMembers(4);

    $this->assertSame([], $this->repair(TRUE, 25, 3));
    $this->assertSame([], $this->api->calls);
    $errors = array_filter($this->logs, fn($l) => $l['level'] <= 3 && str_contains($l['message'], 'did nothing'));
    $this->assertCount(1, $errors);
  }

  /**
   * A failed read of the contacts stops the run before any change.
   */
  public function testRepairDoesNothingWhenContactsCannotBeRead(): void {
    $this->staleMembers(2);
    $this->api->fail = ['LIST' => 500];

    $this->assertSame([], $this->repair(TRUE));
    $this->assertSame([], $this->api->calls);
    $errors = array_filter($this->logs, fn($l) => $l['level'] <= 3 && str_contains($l['message'], 'did nothing'));
    $this->assertCount(1, $errors);
  }

  /**
   * Deleted and unknown contacts are never candidates for repair.
   */
  public function testRepairIgnoresDeletedAndUnknownContacts(): void {
    $users = $this->staleMembers(2);
    $ids = array_map(fn($u) => json_decode($u->get('field_constant_contact_id')->value, TRUE)['support'], $users);
    $this->api->contacts[$ids[0]]['deleted'] = TRUE;
    unset($this->api->contacts[$ids[1]]);

    $this->assertSame([], $this->repair(TRUE));
    $this->assertSame([], $this->api->calls);
  }

  /**
   * A run of failures stops the repair and is logged as an error.
   */
  public function testRepairStopsAfterRepeatedFailures(): void {
    $this->staleMembers(8);
    $this->api->fail = ['PUT' => 500];

    $this->assertSame(['support: retry' => CcContactSync::REPAIR_MAX_FAILURES], $this->repair(TRUE));
    $this->assertCount(CcContactSync::REPAIR_MAX_FAILURES, $this->api->calls);
    $errors = array_filter($this->logs, fn($l) => $l['level'] <= 3 && str_contains($l['message'], 'email repair'));
    $this->assertCount(1, $errors);
  }

}
