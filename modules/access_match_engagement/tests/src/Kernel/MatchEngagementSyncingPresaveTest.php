<?php

declare(strict_types=1);

namespace Drupal\Tests\access_match_engagement\Kernel;

use Drupal\Core\Render\RenderContext;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;

/**
 * Tests that the match_engagement presave hook skips syncing saves.
 *
 * The account merge saves content with setSyncing(TRUE) when it rewrites user
 * references. That is a data migration, so the researcher default, the status
 * message, the author email and the badges must not run. The control case
 * shows the same node without syncing does trigger them.
 *
 * @group access_match_engagement
 */
#[RunTestsInSeparateProcesses]
class MatchEngagementSyncingPresaveTest extends KernelTestBase {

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
   * Recorded mails.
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
   * The acting user.
   */
  protected User $actor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Load the .module directly: enabling it pulls in the whole access
    // dependency chain, which is unrelated to this guard.
    require_once \Drupal::root() . '/modules/custom/access/modules/access_match_engagement/access_match_engagement.module';

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter', 'system']);

    NodeType::create(['type' => 'match_engagement', 'name' => 'Match Engagement'])->save();
    foreach (['moderation_state', 'field_status', 'field_node_type', 'field_notes_to_author'] as $name) {
      $this->addField($name, 'string');
    }
    $this->addField('field_email_user', 'boolean');
    foreach (['field_researcher', 'field_students', 'field_mentor'] as $name) {
      $this->addField($name, 'entity_reference', ['target_type' => 'user'], -1);
    }

    $this->actor = User::create(['name' => 'actor', 'mail' => 'actor@example.com', 'status' => 1]);
    $this->actor->save();
    \Drupal::currentUser()->setAccount($this->actor);

    $mails = &$this->mails;
    $badges = &$this->badges;
    \Drupal::getContainer()->set('plugin.manager.mail', new class($mails) {

      /**
       * Constructs the recorder.
       */
      public function __construct(protected array &$mails) {
      }

      /**
       * Records a mail instead of sending it.
       */
      public function mail($module, $key, $to, $langcode, $params = [], $reply = NULL, $send = TRUE) {
        $this->mails[] = [$module, $key, $to];
        return ['result' => TRUE];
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
   * Creates a node field on match_engagement.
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
      'bundle' => 'match_engagement',
    ])->save();
  }

  /**
   * Builds a saved match engagement with an empty researcher and email on.
   */
  protected function buildNode(bool $syncing): Node {
    $student = User::create(['name' => 'student', 'mail' => 'student@example.com', 'status' => 1]);
    $student->save();
    $node = Node::create([
      'type' => 'match_engagement',
      'title' => 'Engagement',
      'uid' => $student->id(),
      'moderation_state' => 'in_review',
      'field_node_type' => 'plus',
      'field_email_user' => 1,
      'field_notes_to_author' => 'Notes',
      'field_students' => [['target_id' => $student->id()]],
    ]);
    $node->save();
    $node = Node::load($node->id());
    $node->setSyncing($syncing);
    \Drupal::messenger()->deleteAll();
    return $node;
  }

  /**
   * Runs the hook inside a render context, as the email builder renders.
   */
  protected function runHook(Node $node): void {
    \Drupal::service('renderer')->executeInRenderContext(new RenderContext(), function () use ($node) {
      access_match_engagement_entity_presave($node);
    });
  }

  /**
   * Control: a normal save sets status, researcher, message, mail and badges.
   */
  public function testNonSyncingSaveRunsSideEffects(): void {
    $node = $this->buildNode(FALSE);

    $this->runHook($node);

    $this->assertSame('in_review', $node->get('field_status')->value);
    $this->assertSame((string) $this->actor->id(), (string) $node->get('field_researcher')->target_id, 'Empty researcher defaults to the current user.');
    $this->assertNotEmpty(\Drupal::messenger()->messagesByType('status'), 'Status message is shown.');
    $this->assertCount(1, $this->mails, 'Author email is sent.');
    $this->assertSame('ame-email-notes', $this->mails[0][1]);
    $this->assertNotEmpty($this->badges, 'Badges are awarded.');
  }

  /**
   * A syncing save leaves researcher empty and sends nothing.
   */
  public function testSyncingSaveSkipsSideEffects(): void {
    $node = $this->buildNode(TRUE);

    $this->runHook($node);

    $this->assertTrue($node->get('field_researcher')->isEmpty(), 'Empty researcher stays empty.');
    $this->assertEmpty(\Drupal::messenger()->all(), 'No messages are shown.');
    $this->assertSame([], $this->mails, 'No mail is sent.');
    $this->assertSame([], $this->badges, 'No badges are awarded.');
    $this->assertEquals(1, $node->get('field_email_user')->value, 'field_email_user is not reset.');
  }

}
