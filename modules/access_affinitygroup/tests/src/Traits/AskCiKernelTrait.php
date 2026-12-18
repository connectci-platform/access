<?php

declare(strict_types=1);

namespace Drupal\Tests\access_affinitygroup\Traits;

use Drupal\access_affinitygroup\AskCiClient;
use Drupal\Core\Routing\RouteMatch;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use Symfony\Component\Routing\Route;

/**
 * Shared setup for the Ask.CI kernel tests.
 */
trait AskCiKernelTrait {

  /**
   * Modules needed to install access_affinitygroup.
   *
   * @var string[]
   */
  protected static $askCiModules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'taxonomy',
    'webform',
    'block',
    'link',
    'access',
    'flag',
    'domain',
    'access_cilink',
    'access_affinitygroup',
    'key',
  ];

  /**
   * Installs schemas, the node type and the link field.
   */
  protected function setUpAskCi(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('webform', ['webform']);
    $this->installEntitySchema('flagging');
    $this->installSchema('flag', ['flag_counts']);
    $this->installConfig(['system', 'filter', 'user', 'webform']);

    $this->container->set('access_misc.skillLevel', new class() {

      /**
       * Returns no image markup.
       */
      public function getSkillsImage(array $skills): string {
        return '';
      }

    });

    NodeType::create(['type' => 'affinity_group', 'name' => 'Affinity Group'])->save();
    foreach (['field_ag_private', 'field_use_ext_email_list'] as $name) {
      $this->addAskCiField($name, 'boolean');
    }
    foreach (['field_group_slug', 'field_ext_email_list', 'field_list_id'] as $name) {
      $this->addAskCiField($name, 'string');
    }
    foreach (['field_coordinator', 'field_ag_private_users'] as $name) {
      $this->addAskCiField($name, 'entity_reference', -1, ['target_type' => 'user']);
    }
    $this->addAskCiField('field_affinity_group', 'entity_reference', 1, ['target_type' => 'taxonomy_term']);
    $this->addAskCiField('field_ask_ci_locale', 'link');
    \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();

    Role::create(['id' => 'affinity_group_leader', 'label' => 'AG Leader'])->save();
    Role::create(['id' => 'administrator', 'label' => 'Administrator'])->save();
    Role::create(['id' => 'match_pm', 'label' => 'Match PM'])->save();
    Vocabulary::create(['vid' => 'affinity_groups', 'name' => 'Affinity Groups'])->save();

    // Any real HTTP request fails the test: the mock queue is empty.
    $this->container->set('http_client', new Client(['handler' => HandlerStack::create(new MockHandler([]))]));
    // Services built before the swap must not keep a real client.
    $this->container->set('access_affinitygroup.askci_client', NULL);
  }

  /**
   * Adds a field to the affinity_group bundle.
   */
  protected function addAskCiField(string $name, string $type, int $cardinality = 1, array $settings = []): void {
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
   * Creates an affinity group with the given Ask.CI URL.
   */
  protected function createAskCiGroup(string $uri, string $slug = 'cloud'): NodeInterface {
    $node = Node::create([
      'type' => 'affinity_group',
      'title' => 'Cloud',
      'status' => 1,
      'field_group_slug' => $slug,
      'field_use_ext_email_list' => 0,
      'field_ask_ci_locale' => ['uri' => $uri],
    ]);
    $node->save();
    return $node;
  }

  /**
   * Makes the node the current route's node.
   */
  protected function setRouteNode(NodeInterface $node): void {
    $this->container->set('current_route_match', new RouteMatch('entity.node.canonical', new Route('/node/{node}'), ['node' => $node], ['node' => $node->id()]));
  }

  /**
   * Stores an Ask.CI entry.
   */
  protected function seedAskCi(string $key, array $data, ?int $fetched_at = NULL): void {
    $this->container->get('keyvalue')->get(AskCiClient::COLLECTION)->set($key, [
      'fetched_at' => $fetched_at ?? \Drupal::time()->getRequestTime(),
      'data' => $data,
    ]);
  }

}
