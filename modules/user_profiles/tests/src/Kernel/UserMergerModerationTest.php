<?php

declare(strict_types=1);

namespace Drupal\Tests\user_profiles\Kernel;

use Drupal\content_moderation\Plugin\WorkflowType\ContentModeration;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\content_moderation_notifications\Entity\ContentModerationNotification;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\user\Entity\User;
use Drupal\user_profiles\UserMerger;
use Psr\Log\AbstractLogger;

/**
 * Kernel tests for UserMerger on content-moderated and bulk content.
 *
 * Covers the in-place rewrite of the default and the latest revision, the
 * absence of side effects (new revisions, mail, changed time), and ownership
 * transfer.
 *
 * @group user_profiles
 */
class UserMergerModerationTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use AssertMailTrait;

  /**
   * Time stamp that every revision is pinned to before merging.
   */
  protected const OLD_CHANGED = 1000000;

  /**
   * Node saves seen by the test hooks since the last reset.
   *
   * @var array<int, array<string, mixed>>
   */
  public static array $saves = [];

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'flag',
    'node',
    'text',
    'filter',
    'file',
    'workflows',
    'content_moderation',
    'content_moderation_notifications',
  ];

  /**
   * The recording logger handed to the merger.
   */
  protected AbstractLogger $logger;

  /**
   * Log records: each is an array with 'level', 'message' and 'context'.
   *
   * @var array<int, array<string, mixed>>
   */
  protected array $logRecords = [];

  /**
   * The user to merge from.
   */
  protected User $userA;

  /**
   * The user to merge into.
   */
  protected User $userB;

  /**
   * An unrelated user.
   */
  protected User $userC;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    static::$saves = [];

    $this->installEntitySchema('user');
    $this->installEntitySchema('flagging');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['user', 'filter']);
    $this->config('system.site')->set('mail', 'admin@example.com')->save();

    // A moderated bundle with two multi-value user fields, and an
    // unmoderated one.
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->createUserReferenceField('node', 'article', 'field_users', -1);
    $this->createUserReferenceField('node', 'article', 'field_more_users', -1);

    $workflow = $this->createEditorialWorkflow();
    $plugin = $workflow->getTypePlugin();
    $this->assertInstanceOf(ContentModeration::class, $plugin);
    $plugin->addEntityTypeAndBundle('node', 'article');
    $workflow->save();

    $this->userA = $this->createUser('user_a');
    $this->userB = $this->createUser('user_b');
    $this->userC = $this->createUser('user_c');

    $this->logger = new class($this->logRecords) extends AbstractLogger {

      /**
       * Constructs the logger.
       *
       * @param array<int, array<string, mixed>> $records
       *   Receives every record, by reference.
       */
      public function __construct(protected array &$records) {}

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->records[] = [
          'level' => $level,
          'message' => (string) $message,
          'context' => $context,
        ];
      }

    };
  }

  /**
   * Records a node save as seen at presave time.
   */
  #[Hook('node_presave')]
  public function nodePresave(NodeInterface $node): void {
    static::$saves[] = [
      'nid' => (int) $node->id(),
      'vid' => (int) $node->getRevisionId(),
      'syncing' => $node->isSyncing(),
      'new_revision' => $node->isNewRevision(),
      'entity' => $node,
      'flag' => $node->_ood_software_suppress_notifications ?? NULL,
    ];
  }

  /**
   * Creates a user.
   */
  protected function createUser(string $name): User {
    $user = User::create([
      'name' => $name,
      'mail' => "$name@example.com",
      'status' => 1,
    ]);
    $user->save();
    return $user;
  }

  /**
   * Builds the merger under test.
   */
  protected function createMerger(): UserMerger {
    return new UserMerger(
      $this->container->get('entity_type.manager'),
      $this->container->get('database'),
      $this->container->get('flag'),
      $this->logger,
      $this->container->get('entity_field.manager'),
    );
  }

  /**
   * Creates an entity_reference field to users on a bundle.
   */
  protected function createUserReferenceField(string $entity_type, string $bundle, string $field_name, int $cardinality): void {
    $storage = FieldStorageConfig::loadByName($entity_type, $field_name);
    if (!$storage) {
      $storage = FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => $entity_type,
        'type' => 'entity_reference',
        'cardinality' => $cardinality,
        'settings' => ['target_type' => 'user'],
      ]);
      $storage->save();
    }
    FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => $bundle,
      'label' => $field_name,
    ])->save();
  }

  /**
   * Converts user objects or ids to field values.
   *
   * @param array<int, int|string> $ids
   *   User ids.
   *
   * @return array<int, array<string, int>>
   *   Field values.
   */
  protected function refs(array $ids): array {
    return array_map(static fn($id) => ['target_id' => (int) $id], $ids);
  }

  /**
   * Builds a moderated node with an old revision, a default and a draft.
   *
   * Revision 1 (old, published), revision 2 (published, default) and
   * revision 3 (draft, latest).
   *
   * @param array<int, int|string> $old
   *   Users referenced by the old revision.
   * @param array<int, int|string> $default
   *   Users referenced by the default revision.
   * @param array<int, int|string> $draft
   *   Users referenced by the pending draft.
   * @param int|string|null $owner
   *   Owner id.
   *
   * @return array<string, int>
   *   Ids: nid, old, default and draft revision ids.
   */
  protected function buildModeratedNode(array $old, array $default, array $draft, int|string|null $owner = NULL): array {
    $node = Node::create([
      'type' => 'article',
      'title' => 'Moderated',
      'uid' => $owner ?? $this->userC->id(),
      'moderation_state' => 'published',
      'field_users' => $this->refs($old),
    ]);
    $node->save();
    $old_vid = (int) $node->getRevisionId();

    $node->set('field_users', $this->refs($default));
    $node->set('title', 'Moderated default');
    $node->moderation_state = 'published';
    $node->save();
    $default_vid = (int) $node->getRevisionId();

    $node->set('field_users', $this->refs($draft));
    $node->set('title', 'Moderated draft');
    $node->moderation_state = 'draft';
    $node->save();
    $draft_vid = (int) $node->getRevisionId();

    $this->assertNotSame($old_vid, $default_vid);
    $this->assertNotSame($default_vid, $draft_vid);
    return [
      'nid' => (int) $node->id(),
      'old' => $old_vid,
      'default' => $default_vid,
      'draft' => $draft_vid,
    ];
  }

  /**
   * Pins the changed time of every revision of every node.
   */
  protected function pinChangedTime(): void {
    $database = $this->container->get('database');
    $database->update('node_field_data')->fields(['changed' => static::OLD_CHANGED])->execute();
    $database->update('node_field_revision')->fields(['changed' => static::OLD_CHANGED])->execute();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
  }

  /**
   * Loads a node revision from the database.
   */
  protected function loadRevision(int $vid): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $node = $storage->loadRevision($vid);
    $this->assertInstanceOf(NodeInterface::class, $node);
    return $node;
  }

  /**
   * Returns the user ids in a node's field.
   *
   * @return array<int, int>
   *   User ids.
   */
  protected function fieldUsers(NodeInterface $node, string $field = 'field_users'): array {
    return array_map('intval', array_column($node->get($field)->getValue(), 'target_id'));
  }

  /**
   * Counts every revision of a node.
   */
  protected function revisionCount(int $nid): int {
    return (int) $this->container->get('entity_type.manager')->getStorage('node')
      ->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition('nid', $nid)
      ->count()
      ->execute();
  }

  /**
   * Returns the id of the latest revision of a node.
   */
  protected function latestRevisionId(int $nid): int {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    return (int) $storage->getLatestRevisionId($nid);
  }

  /**
   * Returns the id of the default revision of a node.
   */
  protected function defaultRevisionId(int $nid): int {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    return (int) $storage->load($nid)->getRevisionId();
  }

  /**
   * A pending draft and the default revision are both rewritten in place.
   */
  public function testDefaultAndPendingDraftRewrittenInPlace(): void {
    $ids = $this->buildModeratedNode([$this->userA->id()], [$this->userA->id()], [$this->userA->id()]);
    $this->pinChangedTime();
    $revisions_before = $this->revisionCount($ids['nid']);
    $this->assertSame($ids['default'], $this->defaultRevisionId($ids['nid']));
    $this->assertSame($ids['draft'], $this->latestRevisionId($ids['nid']));

    $summary = $this->createMerger()->mergeUserReferences($this->userA, $this->userB);

    $this->assertSame(['node.field_users' => 1], $summary, 'The entity counts once, not once per revision.');
    $this->assertSame($revisions_before, $this->revisionCount($ids['nid']), 'No revision is added.');
    $this->assertSame($ids['default'], $this->defaultRevisionId($ids['nid']));
    $this->assertSame($ids['draft'], $this->latestRevisionId($ids['nid']));

    $default = $this->loadRevision($ids['default']);
    $this->assertTrue($default->isDefaultRevision());
    $this->assertTrue($default->isPublished());
    $this->assertSame('published', $default->moderation_state->value);
    $this->assertSame([(int) $this->userB->id()], $this->fieldUsers($default));
    $this->assertSame(static::OLD_CHANGED, (int) $default->getChangedTime());

    $draft = $this->loadRevision($ids['draft']);
    $this->assertFalse($draft->isDefaultRevision());
    $this->assertFalse($draft->isPublished());
    $this->assertSame('draft', $draft->moderation_state->value);
    $this->assertSame([(int) $this->userB->id()], $this->fieldUsers($draft));
    $this->assertSame(static::OLD_CHANGED, (int) $draft->getChangedTime());

    $old = $this->loadRevision($ids['old']);
    $this->assertSame([(int) $this->userA->id()], $this->fieldUsers($old), 'History keeps the original user.');
  }

  /**
   * Only the pending draft references the user: the default is left alone.
   */
  public function testOnlyPendingDraftReferencesUser(): void {
    $ids = $this->buildModeratedNode([$this->userC->id()], [$this->userC->id()], [$this->userA->id()]);
    $this->pinChangedTime();
    $revisions_before = $this->revisionCount($ids['nid']);

    $summary = $this->createMerger()->mergeUserReferences($this->userA, $this->userB);

    $this->assertSame(['node.field_users' => 1], $summary);
    $this->assertSame($revisions_before, $this->revisionCount($ids['nid']));
    $this->assertSame($ids['default'], $this->defaultRevisionId($ids['nid']));
    $this->assertSame($ids['draft'], $this->latestRevisionId($ids['nid']));

    $default = $this->loadRevision($ids['default']);
    $this->assertSame([(int) $this->userC->id()], $this->fieldUsers($default), 'The default revision is untouched.');
    $this->assertSame('published', $default->moderation_state->value);
    $this->assertSame(static::OLD_CHANGED, (int) $default->getChangedTime());

    $draft = $this->loadRevision($ids['draft']);
    $this->assertSame([(int) $this->userB->id()], $this->fieldUsers($draft));
    $this->assertSame('draft', $draft->moderation_state->value);
    $this->assertFalse($draft->isDefaultRevision());
    $this->assertSame(static::OLD_CHANGED, (int) $draft->getChangedTime());
  }

  /**
   * The merge sends no moderation mail, while an ordinary save does.
   */
  public function testMergeSendsNoModerationMail(): void {
    $ids = $this->buildModeratedNode([$this->userA->id()], [$this->userA->id()], [$this->userA->id()]);

    ContentModerationNotification::create([
      'id' => 'self_transition',
      'workflow' => 'editorial',
      'subject' => 'Draft saved',
      'status' => 1,
      'body' => ['value' => 'A draft was saved.', 'format' => 'plain_text'],
      'roles' => [],
      'emails' => 'recipient@example.com',
      'transitions' => ['create_new_draft' => 'create_new_draft'],
    ])->save();

    // Control: an ordinary save of the pending draft (draft to draft, the
    // create_new_draft transition) does send mail.
    $draft = $this->loadRevision($this->latestRevisionId($ids['nid']));
    $this->assertSame('draft', $draft->moderation_state->value);
    $draft->set('title', 'Edited by an editor');
    $draft->setNewRevision(TRUE);
    $draft->save();
    $this->assertGreaterThan(0, $this->mailCount(), 'Control: an ordinary save must send mail, otherwise the assertion below proves nothing.');
    $this->assertMail('to', 'admin@example.com');

    $this->container->get('state')->set('system.test_mail_collector', []);
    $this->assertSame(0, $this->mailCount());
    $this->pinChangedTime();

    $summary = $this->createMerger()->mergeUserReferences($this->userA, $this->userB);

    $this->assertSame(['node.field_users' => 1], $summary);
    $this->assertSame(0, $this->mailCount(), 'The merge must not send moderation mail.');
    $this->assertSame([(int) $this->userB->id()], $this->fieldUsers($this->loadRevision($this->latestRevisionId($ids['nid']))));
  }

  /**
   * An entity referencing the user in two fields is saved once.
   */
  public function testTwoFieldsOnOneEntitySavedOnce(): void {
    $node = Node::create([
      'type' => 'article',
      'title' => 'Two fields',
      'uid' => $this->userC->id(),
      'moderation_state' => 'published',
      'field_users' => $this->refs([$this->userA->id()]),
      'field_more_users' => $this->refs([$this->userA->id(), $this->userC->id()]),
    ]);
    $node->save();
    $nid = (int) $node->id();
    $revisions_before = $this->revisionCount($nid);
    static::$saves = [];

    $summary = $this->createMerger()->mergeUserReferences($this->userA, $this->userB);

    $this->assertSame(['node.field_more_users' => 1, 'node.field_users' => 1], $this->sortedSummary($summary));
    $saves = $this->recordedSaves();
    $this->assertCount(1, $saves, 'One revision is saved once, however many of its fields change.');
    $this->assertSame($nid, $saves[0]['nid']);
    $this->assertSame($revisions_before, $this->revisionCount($nid));

    $reloaded = $this->loadRevision($this->latestRevisionId($nid));
    $this->assertSame([(int) $this->userB->id()], $this->fieldUsers($reloaded));
    $this->assertSame([(int) $this->userB->id(), (int) $this->userC->id()], $this->fieldUsers($reloaded, 'field_more_users'));
  }

  /**
   * Sorts a summary by key.
   *
   * @param array<string, int> $summary
   *   The summary.
   *
   * @return array<string, int>
   *   The sorted summary.
   */
  protected function sortedSummary(array $summary): array {
    ksort($summary);
    return $summary;
  }

  /**
   * Ownership of a moderated node moves on both default and pending revision.
   */
  public function testMergeNodesTransfersDefaultAndPendingRevision(): void {
    $ids = $this->buildModeratedNode([$this->userC->id()], [$this->userC->id()], [$this->userC->id()], $this->userA->id());
    $this->pinChangedTime();
    $revisions_before = $this->revisionCount($ids['nid']);

    $count = $this->callMergeNodes();

    $this->assertSame(1, $count);
    $this->assertSame($revisions_before, $this->revisionCount($ids['nid']), 'No revision is added.');
    $this->assertSame($ids['default'], $this->defaultRevisionId($ids['nid']));
    $this->assertSame($ids['draft'], $this->latestRevisionId($ids['nid']));

    $default = $this->loadRevision($ids['default']);
    $this->assertSame((int) $this->userB->id(), (int) $default->getOwnerId());
    $this->assertSame('published', $default->moderation_state->value);
    $this->assertSame(static::OLD_CHANGED, (int) $default->getChangedTime());

    $draft = $this->loadRevision($ids['draft']);
    $this->assertSame((int) $this->userB->id(), (int) $draft->getOwnerId());
    $this->assertSame('draft', $draft->moderation_state->value);
    $this->assertSame(static::OLD_CHANGED, (int) $draft->getChangedTime());
  }

  /**
   * More than ten nodes are all moved, with no pending batch left behind.
   */
  public function testMergeNodesMovesMoreThanTenNodes(): void {
    $nids = [];
    for ($i = 0; $i < 12; $i++) {
      $node = Node::create([
        'type' => 'page',
        'title' => "Page $i",
        'uid' => $this->userA->id(),
      ]);
      $node->save();
      $nids[] = (int) $node->id();
    }
    // Control: a node owned by someone else stays put.
    $other = Node::create(['type' => 'page', 'title' => 'Other', 'uid' => $this->userC->id()]);
    $other->save();

    $count = $this->callMergeNodes();

    $this->assertSame(12, $count);
    $this->assertSame([], batch_get(), 'No batch may be queued.');
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    foreach ($storage->loadMultiple($nids) as $node) {
      $this->assertSame((int) $this->userB->id(), (int) $node->getOwnerId());
    }
    $this->assertSame((int) $this->userC->id(), (int) $storage->load($other->id())->getOwnerId());
  }

  /**
   * A user-reference field on the user entity type is skipped with a warning.
   */
  public function testUserFieldOnUserEntityIsNotRewritten(): void {
    $this->createUserReferenceField('user', 'user', 'field_friend', 1);
    $friend = User::load($this->userC->id());
    $friend->set('field_friend', $this->userA->id());
    $friend->save();

    $summary = $this->createMerger()->mergeUserReferences($this->userA, $this->userB);

    $this->assertSame([], $summary, 'No count for a user field.');
    $this->container->get('entity_type.manager')->getStorage('user')->resetCache();
    $this->assertSame(
      (int) $this->userA->id(),
      (int) User::load($this->userC->id())->get('field_friend')->target_id,
      'The user field keeps its value.'
    );
    $warnings = array_filter($this->logRecords, static fn(array $record) => $record['level'] === 'warning');
    $this->assertCount(1, $warnings);
    $warning = reset($warnings);
    $this->assertSame('field_friend', $warning['context']['@field']);
    $this->assertStringContainsString('user.@field', $warning['message']);
  }

  /**
   * The save runs in syncing mode with notifications suppressed.
   */
  public function testSaveRunsSyncingWithSuppressionFlag(): void {
    $ids = $this->buildModeratedNode([$this->userA->id()], [$this->userA->id()], [$this->userA->id()]);
    static::$saves = [];

    $this->createMerger()->mergeUserReferences($this->userA, $this->userB);

    $saves = $this->recordedSaves();
    $this->assertCount(2, $saves, 'The default and the pending revision are saved.');
    foreach ($saves as $save) {
      $this->assertTrue($save['syncing'], 'Saved while syncing.');
      $this->assertTrue($save['flag'], 'Notification suppression flag set.');
      $this->assertFalse($save['new_revision'], 'Saved in place.');
    }
    $this->assertSame([$ids['default'], $ids['draft']], array_column($saves, 'vid'));
  }

  /**
   * Syncing is switched off again on the entity objects once the merge ends.
   */
  public function testSyncingResetOnSavedEntitiesAfterMerge(): void {
    $this->buildModeratedNode([$this->userA->id()], [$this->userA->id()], [$this->userA->id()]);
    static::$saves = [];

    $this->createMerger()->mergeUserReferences($this->userA, $this->userB);

    $saves = $this->recordedSaves();
    $this->assertCount(2, $saves);
    foreach ($saves as $save) {
      $this->assertTrue($save['syncing']);
      $this->assertFalse($save['entity']->isSyncing(), 'The saved entity object leaves syncing mode.');
    }
  }

  /**
   * Counts the mails in the test mail collector.
   */
  protected function mailCount(): int {
    return count($this->getMails());
  }

  /**
   * Returns the saves recorded by the presave hook.
   *
   * @return array<int, array<string, mixed>>
   *   Saves.
   */
  protected function recordedSaves(): array {
    return static::$saves;
  }

  /**
   * Calls the private mergeNodes() by reflection.
   */
  protected function callMergeNodes(): int {
    $method = new \ReflectionMethod(UserMerger::class, 'mergeNodes');
    return $method->invoke($this->createMerger(), $this->userA, $this->userB);
  }

}
