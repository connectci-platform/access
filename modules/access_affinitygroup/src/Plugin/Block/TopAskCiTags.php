<?php

namespace Drupal\access_affinitygroup\Plugin\Block;

use Drupal\access_affinitygroup\AskCiClient;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Link;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Block of Top Tags from Ask.CI.
 *
 * @Block(
 *   id = "Top Tags from Ask.CI",
 *   admin_label = "Top Tags from Ask.CI",
 * )
 */
class TopAskCiTags extends BlockBase implements
  ContainerFactoryPluginInterface {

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
   * @param \Drupal\access_affinitygroup\AskCiClient $askci_client
   *   The Ask.CI client.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    AskCiClient $askci_client,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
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
    $cache = ['tags' => [AskCiClient::LATEST_TAG]];
    $tags = array_slice($this->askCiClient->getTopTags(), 0, 10);
    if (!$tags) {
      return ['#cache' => $cache];
    }

    $items = [];
    foreach ($tags as $tag_name) {
      $options = [
        'attributes' => [
          'class' => [
            'me-2', 'md--me-4', 'mb-2', 'px-2', 'py-1', 'font-normal', 'no-underline', 'border', 'border-black', 'border-solid', 'hover--border-dark-teal', 'hover--text-dark-teal', 'w-fit', 'h-fit', 'leading-tight',
          ],
        ],
      ];
      $url = Url::fromUri(AskCiClient::BASE_URL . '/tag/' . rawurlencode($tag_name), $options);
      $external_link = Link::fromTextAndUrl($tag_name, $url)->toString();
      $items[] = "<li class='ps-0 mt-0 list-none'>$external_link</li>";
    }
    $ask_title = $this->t('Popular tags on Ask.CI');

    return [
      'ask-ci' => [
        '#prefix' => "<h4 class='mt-8'>$ask_title</h4>",
        '#markup' => '<ul class="flex flex-wrap">' . implode('', $items) . '</ul>',
      ],
      '#cache' => $cache,
    ];
  }

}
