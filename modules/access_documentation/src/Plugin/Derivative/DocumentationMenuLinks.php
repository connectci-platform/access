<?php

namespace Drupal\access_documentation\Plugin\Derivative;

use Drupal\access_documentation\DocumentationImporter;
use Drupal\Component\Plugin\Derivative\DeriverBase;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\Discovery\ContainerDeriverInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Derives menu links for documentation pages from their parent and weight.
 *
 * The landing page (the one without a parent) has no link; its children are
 * top-level links. Node access is checked when the menu is rendered, through
 * the route of each link.
 */
class DocumentationMenuLinks extends DeriverBase implements ContainerDeriverInterface {

  /**
   * Constructs a DocumentationMenuLinks.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, $base_plugin_id): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('entity_field.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getDerivativeDefinitions($base_plugin_definition): array {
    $this->derivatives = [];
    // Discovery also runs during installs and cache rebuilds, possibly before
    // the fields exist. Nothing here may throw then.
    if (!$this->entityTypeManager->hasDefinition('node')) {
      return $this->derivatives;
    }
    $fields = $this->entityFieldManager->getFieldStorageDefinitions('node');
    if (!isset($fields['field_doc_parent'], $fields['field_doc_weight'])) {
      return $this->derivatives;
    }

    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', DocumentationImporter::BUNDLE)
      ->condition('status', 1)
      ->execute();
    $pages = [];
    foreach ($storage->loadMultiple($ids) as $node) {
      $parent = $node->get('field_doc_parent')->target_id;
      $pages[(int) $node->id()] = [
        'node' => $node,
        'parent' => $parent === NULL ? NULL : (int) $parent,
      ];
    }

    foreach ($pages as $nid => $page) {
      // The landing page, and any other page without a parent, has no link.
      if ($page['parent'] === NULL) {
        continue;
      }
      $parent = $page['parent'];
      // A parent that is not a published page, or is the landing page, leaves
      // this page at the top level.
      $parentId = isset($pages[$parent]) && $pages[$parent]['parent'] !== NULL && $parent !== $nid
        ? $base_plugin_definition['id'] . ':' . $parent
        : NULL;
      $definition = $base_plugin_definition;
      $definition['title'] = (string) $page['node']->label();
      $definition['route_name'] = 'entity.node.canonical';
      $definition['route_parameters'] = ['node' => $nid];
      $definition['weight'] = (int) $page['node']->get('field_doc_weight')->value;
      if ($parentId !== NULL) {
        $definition['parent'] = $parentId;
      }
      else {
        unset($definition['parent']);
      }
      $this->derivatives[(string) $nid] = $definition;
    }
    return $this->derivatives;
  }

}
