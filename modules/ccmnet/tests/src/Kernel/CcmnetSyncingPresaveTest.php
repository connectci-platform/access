<?php

declare(strict_types=1);

namespace Drupal\Tests\ccmnet\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;

/**
 * Tests that ccmnet_entity_presave() skips side effects for syncing saves.
 *
 * The account merge saves content with setSyncing(TRUE) when it rewrites user
 * references. That is a data migration, so no mentor-changed mail and no
 * badges may be sent. The control case shows the same change without syncing
 * does send mail, so the syncing assertion is not vacuous.
 *
 * @group ccmnet
 */
#[RunTestsInSeparateProcesses]
class CcmnetSyncingPresaveTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
  ];

  /**
   * Recorded mail calls.
   *
   * @var array
   */
  protected array $mails = [];

  /**
   * Recorded badge awards.
   *
   * @var array
   */
  protected array $badges = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // See CcmnetFormAlterTest: load the .module directly instead of enabling
    // ccmnet and its unrelated dependency chain.
    require_once \Drupal::root() . '/modules/custom/access/modules/ccmnet/ccmnet.module';

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter']);

    NodeType::create(['type' => 'mentorship_engagement', 'name' => 'Mentorship'])->save();
    $this->addField('field_mentor', 'entity_reference', ['target_type' => 'user'], -1);
    $this->addField('field_mentee', 'entity_reference', ['target_type' => 'user'], -1);
    $this->addField('field_mentorship_program', 'entity_reference', ['target_type' => 'user']);
    $this->addField('field_me_state', 'entity_reference', ['target_type' => 'user']);
    $this->addField('field_me_ccmnet_leadership', 'entity_reference', ['target_type' => 'user']);
    $this->addField('field_me_looking_for', 'string');
    $this->addField('field_ccmnet_approved', 'boolean');

    // Stubs record calls so no real mail or badge work happens.
    $mails = &$this->mails;
    $badges = &$this->badges;
    \Drupal::getContainer()->set('access_misc.symfony.mail', new class($mails) {

      /**
       * Constructs the recorder.
       */
      public function __construct(protected array &$mails) {
      }

      /**
       * Records a mail instead of sending it.
       */
      public function email($policy, $policy_subtype, $set_email, $variables) {
        $this->mails[] = [$policy, $policy_subtype, $set_email];
      }

    });
    \Drupal::getContainer()->set('access_badges.badgeTools', new class($badges) {

      /**
       * Constructs the recorder.
       */
      public function __construct(protected array &$badges) {
      }

      /**
       * Returns a fake badge term id.
       */
      public function getBadgeTid($name) {
        return 99;
      }

      /**
       * Records a badge award.
       */
      public function setUserBadge($badge, $users): void {
        $this->badges[] = [$badge, $users];
      }

    });
  }

  /**
   * Creates a node field on mentorship_engagement.
   */
  protected function addField(string $name, string $type, array $settings = [], int $cardinality = 1): void {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => 'node',
      'type' => $type,
      'cardinality' => $cardinality,
      'settings' => $settings,
    ])->save();
    FieldConfig::create([
      'field_name' => $name,
      'entity_type' => 'node',
      'bundle' => 'mentorship_engagement',
    ])->save();
  }

  /**
   * Builds a saved mentorship whose edited copy has a new mentor.
   */
  protected function buildEditedNode(bool $syncing): Node {
    $old = User::create(['name' => 'old_mentor', 'mail' => 'old@example.com', 'status' => 1]);
    $old->save();
    $new = User::create(['name' => 'new_mentor', 'mail' => 'new@example.com', 'status' => 1]);
    $new->save();

    $node = Node::create([
      'type' => 'mentorship_engagement',
      'title' => 'Mentorship',
      'uid' => $old->id(),
      'field_me_looking_for' => 'mentor',
      'field_mentor' => [['target_id' => $old->id()]],
    ]);
    $node->save();
    $original = Node::load($node->id());
    // Drop the static cache so the edited copy is a distinct object.
    \Drupal::entityTypeManager()->getStorage('node')->resetCache([$node->id()]);

    $edited = Node::load($node->id());
    $edited->set('field_mentor', [['target_id' => $new->id()]]);
    $edited->setOriginal($original);
    $edited->setSyncing($syncing);
    return $edited;
  }

  /**
   * Control: a normal save with a changed mentor sends mail and badges.
   */
  public function testNonSyncingMentorChangeSendsMailAndBadges(): void {
    $node = $this->buildEditedNode(FALSE);

    ccmnet_entity_presave($node);

    $this->assertCount(1, $this->mails, 'One mail sent.');
    $this->assertSame(['ccmnet', 'mentor_changed', 'new@example.com'], $this->mails[0]);
    $this->assertNotEmpty($this->badges, 'Badges were awarded.');
  }

  /**
   * A syncing save sends no mail and awards no badges.
   */
  public function testSyncingMentorChangeSendsNothing(): void {
    $node = $this->buildEditedNode(TRUE);

    ccmnet_entity_presave($node);

    $this->assertSame([], $this->mails, 'No mail sent.');
    $this->assertSame([], $this->badges, 'No badges awarded.');
  }

}
