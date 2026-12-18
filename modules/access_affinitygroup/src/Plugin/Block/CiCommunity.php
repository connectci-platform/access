<?php

namespace Drupal\access_affinitygroup\Plugin\Block;

use Drupal\access_affinitygroup\AskCiClient;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Link;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Block of attached affinity group.
 *
 * @Block(
 *   id = "Ci Community",
 *   admin_label = "Ci Community pulled via api",
 * )
 */
class CiCommunity extends BlockBase implements
  ContainerFactoryPluginInterface {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Invoke renderer.
   *
   * @var \Drupal\Core\Routing\RouteMatchInterface
   */
  protected $routeMatchInterface;

  /**
   * The Ask.CI client.
   *
   * @var \Drupal\access_affinitygroup\AskCiClient
   */
  protected $askCiClient;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   Container pulled in.
   * @param array<string, mixed> $configuration
   *   Configuration added.
   * @param string $plugin_id
   *   Plugin_id added.
   * @param mixed $plugin_definition
   *   Plugin_definition added.
   *
   * @return self
   *   The block.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): self {
    return new self(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('current_route_match'),
      $container->get('access_affinitygroup.askci_client'),
    );
  }

  /**
   * Construct object.
   *
   * @param array<string, mixed> $configuration
   *   The block configuration.
   * @param string $plugin_id
   *   The plugin id.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Routing\RouteMatchInterface $route_match_interface
   *   The current route match.
   * @param \Drupal\access_affinitygroup\AskCiClient $askci_client
   *   The Ask.CI client.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    EntityTypeManagerInterface $entity_type_manager,
    RouteMatchInterface $route_match_interface,
    AskCiClient $askci_client,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->entityTypeManager = $entity_type_manager;
    $this->routeMatchInterface = $route_match_interface;
    $this->askCiClient = $askci_client;
  }

  /**
   * {@inheritdoc}
   *
   * Reads the stored Ask.CI copy only; never calls Ask.CI.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function build() {
    $node = $this->routeMatchInterface->getParameter('node');
    // If on the layout page show node 327.
    if (!$node instanceof NodeInterface) {
      $node = $this->entityTypeManager->getStorage('node')->load(327);
    }
    if (!$node instanceof NodeInterface
      || !$node->hasField('field_ask_ci_locale')
      || $node->get('field_ask_ci_locale')->isEmpty()) {
      return [];
    }
    $ci_uri = $node->get('field_ask_ci_locale')->getValue()[0]['uri'] ?? '';
    $cid = AskCiClient::parseCid($ci_uri);
    if (!$cid) {
      return [];
    }

    $cache = [
      'tags' => ['node:' . $node->id(), AskCiClient::categoryTag($cid)],
    ];
    $topics = array_slice($this->askCiClient->getCategoryTopics($cid), 0, 5);
    if (!$topics) {
      return ['#cache' => $cache];
    }

    $header_class = [
      'border-x-0',
      'border-b',
      'border-t-0',
      'border-black',
      'border-solid',
    ];
    $header = [
      ['data' => 'Topics', 'class' => $header_class],
      ['data' => 'Last Update', 'class' => $header_class],
    ];
    $cell_class = [
      'border-x-0',
      'border-b',
      'border-t-0',
      'border-gray',
      'border-solid',
    ];
    $rows = [];
    foreach ($topics as $topic) {
      $url = Url::fromUri(AskCiClient::BASE_URL . '/t/' . rawurlencode($topic['slug']) . '/' . (int) $topic['id']);
      $rows[] = [
        'name' => [
          'data' => Link::fromTextAndUrl($topic['title'], $url)->toRenderable(),
          'class' => $cell_class,
        ],
        'last_update' => [
          'data' => ['#plain_text' => date('m/d/y', (int) $topic['last_update'])],
          'class' => $cell_class,
        ],
      ];
    }
    $ask_title = $this->t('Ask.CI Recent Topics');
    $options = [
      'attributes' => [
        'class' => [
          'btn btn-primary ms-0',
        ],
      ],
    ];
    $ci_url = Url::fromUri($ci_uri, $options);
    $ci_external_link = Link::fromTextAndUrl($this->t('View on Ask.CI'), $ci_url);
    return [
      'ask-ci' => [
        '#theme' => 'table',
        '#prefix' => "<h2 class='text-white-er text-xl font-semibold border-bottom pb-2 bg-dark-teal py-2 px-4'>$ask_title</h2>",
        '#suffix' => $ci_external_link->toString(),
        '#header' => $header,
        '#rows' => $rows,
        '#attributes' => ['id' => 'ask-ci', 'class' => ['border-0']],
      ],
      '#cache' => $cache,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags() {
    $node = $this->routeMatchInterface->getParameter('node');
    if ($node instanceof NodeInterface) {
      return Cache::mergeTags(parent::getCacheTags(), ['node:' . $node->id()]);
    }
    return parent::getCacheTags();
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts() {
    return Cache::mergeContexts(parent::getCacheContexts(), ['route']);
  }

}
