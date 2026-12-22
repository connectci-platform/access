<?php

namespace Drupal\Tests\access_documentation\Kernel;

use Drupal\access_documentation\DocumentationImporter;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\domain\Entity\Domain;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\pathauto\Entity\PathautoPattern;
use Drupal\Tests\field\Traits\BodyFieldCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

/**
 * Shared setup for documentation import tests.
 *
 * Pathauto, token and redirect (with auto_redirect on) are installed because
 * production has them and they change how aliases behave.
 */
abstract class DocumentationImportTestBase extends KernelTestBase {

  use BodyFieldCreationTrait;

  /**
   * A 1x1 PNG.
   */
  const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'path',
    'path_alias',
    'file',
    'token',
    'pathauto',
    'redirect',
    'views',
    'link',
    'options',
    'domain',
    'domain_access',
    'key',
    'access_documentation',
  ];

  /**
   * The importer under test.
   */
  protected DocumentationImporter $importer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('node');
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installSchema('node', ['node_access']);
    // The importer creates pages as user 1.
    User::create(['name' => 'admin'])->save();
    $this->installConfig([
      'system',
      'node',
      'filter',
      'domain',
      'domain_access',
      'pathauto',
      'redirect',
      'access_documentation',
    ]);

    NodeType::create(['type' => 'page', 'name' => 'Basic page'])->save();
    NodeType::create(['type' => 'documentation_page', 'name' => 'Documentation page'])->save();
    FilterFormat::create(['format' => 'documentation', 'name' => 'Documentation'])->save();
    $this->createBodyField('node', 'documentation_page');
    $this->addField('field_doc_source', 'string', ['max_length' => 255]);
    $this->addField('field_doc_hash', 'string', ['max_length' => 64]);
    $this->addField('field_doc_weight', 'integer');
    $this->addField('field_doc_parent', 'entity_reference', ['target_type' => 'node'], [
      'handler' => 'default:node',
      'handler_settings' => ['target_bundles' => ['documentation_page' => 'documentation_page']],
    ]);
    \Drupal::moduleHandler()->loadInclude('domain_access', 'install');
    domain_access_install();

    $domain = Domain::create([
      'id' => DocumentationImporter::DOMAIN,
      'hostname' => 'support.access-ci.org',
      'name' => 'Support',
      'scheme' => 'https',
      'status' => 1,
    ]);
    $domain->save();
    \Drupal::service('domain.negotiator')->setActiveDomain($domain);
    $anonymous = Role::load(Role::ANONYMOUS_ID)
      ?: Role::create(['id' => Role::ANONYMOUS_ID, 'label' => 'Anonymous user']);
    $anonymous->grantPermission('access content')->save();

    // Production pathauto would alias these nodes under another pattern.
    $pattern = PathautoPattern::create([
      'id' => 'documentation_test',
      'label' => 'Documentation test',
      'type' => 'canonical_entities:node',
      'pattern' => '/content/[node:title]',
      'weight' => 0,
    ]);
    $pattern->addSelectionCondition([
      'id' => 'entity_bundle:node',
      'bundles' => ['documentation_page' => 'documentation_page'],
      'negate' => FALSE,
      'context_mapping' => ['node' => 'node'],
    ]);
    $pattern->save();

    $this->config('redirect.settings')->set('auto_redirect', TRUE)->save();
    $this->importer = $this->container->get('access_documentation.importer');
  }

  /**
   * Adds a field to the documentation_page bundle.
   */
  protected function addField(string $name, string $type, array $storage_settings = [], array $settings = []): void {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => 'node',
      'type' => $type,
      'settings' => $storage_settings,
    ])->save();
    FieldConfig::create([
      'field_name' => $name,
      'entity_type' => 'node',
      'bundle' => 'documentation_page',
      'label' => $name,
      'settings' => $settings,
    ])->save();
  }

  /**
   * Builds a small invented documentation repository.
   *
   * @return \Drupal\Tests\access_documentation\Kernel\ArrayDocsSource
   *   The source.
   */
  protected function fixture(): ArrayDocsSource {
    $mkdocs = <<<'YAML'
site_name: Test docs
nav:
  - Home: index.md
  - Getting Started:
    - getting-started/index.md
    - Install Guide: getting-started/install.md
    - Config: getting-started/config.md
  - Reference:
    - Glossary: glossary.md
  - FAQ: faq.md
YAML;
    return new ArrayDocsSource([
      'mkdocs.yml' => $mkdocs,
      'docs/index.md' => "# Welcome\n\nStart here.\n",
      'docs/getting-started/index.md' => "# Getting Started\n\nBegin.\n",
      'docs/getting-started/install.md' => "# Install\n\nThen see [the config](config.md).\n",
      'docs/getting-started/config.md' => "# Config\n\nSettings.\n",
      'docs/glossary.md' => "# Glossary\n\nTerms.\n",
      'docs/faq.md' => "# FAQ\n\nQuestions.\n",
    ]);
  }

  /**
   * Loads the node imported for a nav key.
   */
  protected function nodeFor(string $key): ?Node {
    $nodes = \Drupal::entityTypeManager()->getStorage('node')->loadByProperties([
      'type' => 'documentation_page',
      'field_doc_source' => $key,
    ]);
    return $nodes ? reset($nodes) : NULL;
  }

  /**
   * Counts documentation nodes, optionally only published ones.
   */
  protected function countNodes(bool $publishedOnly = FALSE): int {
    $query = \Drupal::entityTypeManager()->getStorage('node')->getQuery()->accessCheck(FALSE)->condition('type', 'documentation_page');
    if ($publishedOnly) {
      $query->condition('status', 1);
    }
    return (int) $query->count()->execute();
  }

  /**
   * Gets a node's current alias.
   */
  protected function aliasOf(Node $node): ?string {
    $aliases = \Drupal::entityTypeManager()->getStorage('path_alias')->loadByProperties(['path' => '/node/' . $node->id()]);
    return $aliases ? reset($aliases)->getAlias() : NULL;
  }

  /**
   * Shows the children list on the default display.
   */
  protected function enableChildrenDisplay(): void {
    EntityViewDisplay::load('node.documentation_page.default')
      ->setComponent('body', ['type' => 'text_default', 'label' => 'hidden'])
      ->setComponent('documentation_children', ['weight' => 10])
      ->save();
  }

}
