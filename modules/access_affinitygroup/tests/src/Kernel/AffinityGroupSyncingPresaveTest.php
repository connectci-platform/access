<?php

namespace Drupal\Tests\access_affinitygroup\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

/**
 * Tests that the admin-save branch of the presave hook skips syncing saves.
 *
 * The account merge saves content with setSyncing(TRUE) when it rewrites user
 * references. That is a data migration, so the affinity group admin-save side
 * effects (slug normalization, leader roles, taxonomy term, email lists) must
 * not run. Each syncing assertion has a control showing the same entity
 * without syncing does trigger the side effect.
 *
 * @group access_affinitygroup
 */
#[RunTestsInSeparateProcesses]
class AffinityGroupSyncingPresaveTest extends KernelTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter']);

    NodeType::create(['type' => 'affinity_group', 'name' => 'Affinity Group'])->save();
    Vocabulary::create(['vid' => 'affinity_groups', 'name' => 'Affinity Groups'])->save();
    Role::create(['id' => 'affinity_group_leader', 'label' => 'AG Leader'])->save();

    $this->addField('field_group_slug', 'string');
    $this->addField('field_use_ext_email_list', 'boolean');
    $this->addField('field_ext_email_list', 'string');
    $this->addField('field_coordinator', 'entity_reference', ['target_type' => 'user'], -1);
    $this->addField('field_affinity_group', 'entity_reference', ['target_type' => 'taxonomy_term']);
  }

  /**
   * Creates a node field on affinity_group.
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
      'bundle' => 'affinity_group',
    ])->save();
  }

  /**
   * Builds an unsaved edited AG whose original had coordinator B, now A.
   *
   * @return array{0: \Drupal\node\Entity\Node, 1: \Drupal\user\Entity\User, 2: \Drupal\user\Entity\User}
   *   The edited node, the added coordinator (A), the removed one (B).
   */
  protected function buildScenario(bool $syncing): array {
    $added = User::create(['name' => 'coord_a', 'mail' => 'a@example.com', 'status' => 1]);
    $added->save();
    $removed = User::create(['name' => 'coord_b', 'mail' => 'b@example.com', 'status' => 1]);
    $removed->addRole('affinity_group_leader');
    $removed->save();

    $original = Node::create([
      'type' => 'affinity_group',
      'title' => 'My Group',
      'field_group_slug' => 'my-group',
      'field_use_ext_email_list' => 0,
      'field_coordinator' => [['target_id' => $removed->id()]],
    ]);
    $node = Node::create([
      'type' => 'affinity_group',
      'title' => 'My Group',
      'field_group_slug' => '  My-Group  ',
      'field_use_ext_email_list' => 0,
      'field_coordinator' => [['target_id' => $added->id()]],
    ]);
    $node->setOriginal($original);
    $node->setSyncing($syncing);
    \Drupal::messenger()->deleteAll();
    return [$node, $added, $removed];
  }

  /**
   * Reloads a user without the entity static cache.
   */
  protected function reloadUser(User $user): User {
    $this->container->get('entity_type.manager')->getStorage('user')->resetCache([$user->id()]);
    return User::load($user->id());
  }

  /**
   * Control: a normal admin save runs every side effect.
   */
  public function testNonSyncingAdminSaveRunsSideEffects(): void {
    [$node, $added, $removed] = $this->buildScenario(FALSE);

    access_affinitygroup_entity_presave($node);

    $this->assertSame('my-group', $node->get('field_group_slug')->value, 'Slug is trimmed and lowercased.');
    $this->assertTrue($this->reloadUser($added)->hasRole('affinity_group_leader'), 'Added coordinator gets the leader role.');
    $this->assertFalse($this->reloadUser($removed)->hasRole('affinity_group_leader'), 'Removed coordinator loses the leader role.');
    $this->assertNotEmpty($node->get('field_affinity_group')->target_id, 'Taxonomy term is attached.');
    $terms = $this->container->get('entity_type.manager')
      ->getStorage('taxonomy_term')
      ->loadByProperties(['name' => 'My Group', 'vid' => 'affinity_groups']);
    $this->assertNotEmpty($terms, 'Taxonomy term was created.');
    $this->assertNotEmpty(\Drupal::messenger()->messagesByType('status'), 'Status messages are shown.');
  }

  /**
   * A syncing save skips slug, roles, taxonomy term, and messages.
   */
  public function testSyncingSaveSkipsAdminSaveSideEffects(): void {
    [$node, $added, $removed] = $this->buildScenario(TRUE);

    access_affinitygroup_entity_presave($node);

    $this->assertSame('  My-Group  ', $node->get('field_group_slug')->value, 'Slug is untouched.');
    $this->assertFalse($this->reloadUser($added)->hasRole('affinity_group_leader'), 'Leader role is not added.');
    $this->assertTrue($this->reloadUser($removed)->hasRole('affinity_group_leader'), 'Leader role is not removed.');
    $this->assertTrue($node->get('field_affinity_group')->isEmpty(), 'No taxonomy term is attached.');
    $this->assertEmpty(
      Term::loadMultiple(),
      'No taxonomy term was created.'
    );
    $this->assertEmpty(\Drupal::messenger()->all(), 'No messages are shown.');
  }

}
