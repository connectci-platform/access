<?php

declare(strict_types=1);

namespace Drupal\Tests\access_affinitygroup\Kernel;

use Drupal\access_affinitygroup\AskCiClient;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\access_affinitygroup\Traits\AskCiKernelTrait;

/**
 * Tests priming of a newly linked Ask.CI category on node save.
 *
 * @group access_affinitygroup
 */
class AskCiNodeSaveTest extends KernelTestBase {

  use AskCiKernelTrait;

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
   * Cids passed to the test double.
   *
   * @var int[]
   */
  public static array $refreshed = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpAskCi();
    $double = new class($this->container->get('http_client'), $this->container->get('keyvalue'), $this->container->get('cache_tags.invalidator'), $this->container->get('logger.factory'), $this->container->get('datetime.time'), $this->container->get('entity_type.manager')) extends AskCiClient {

      /**
       * {@inheritdoc}
       */
      public function refreshCategory(int $cid): bool {
        AskCiNodeSaveTest::$refreshed[] = $cid;
        return TRUE;
      }

    };
    $this->container->set('access_affinitygroup.askci_client', $double);
    self::$refreshed = [];
  }

  /**
   * A changed field with no stored entry triggers one refresh.
   */
  public function testPrimesNewCategory(): void {
    $this->setSetting('access_askci_fetch', TRUE);
    $node = $this->createAskCiGroup('https://ask.cyberinfrastructure.org/c/a/10');
    // The insert primes category 10.
    $this->assertSame([10], self::$refreshed);

    self::$refreshed = [];
    $node->set('field_ask_ci_locale', ['uri' => 'https://ask.cyberinfrastructure.org/c/b/66']);
    $node->save();
    $this->assertSame([66], self::$refreshed);

    // Saving without changing the field does nothing.
    self::$refreshed = [];
    $node = \Drupal::entityTypeManager()->getStorage('node')->load($node->id());
    $node->set('field_list_id', 'x');
    $node->save();
    $this->assertSame([], self::$refreshed);
  }

  /**
   * No refresh when the entry already exists.
   */
  public function testNoRefreshWhenStored(): void {
    $this->setSetting('access_askci_fetch', TRUE);
    $this->seedAskCi('category:66', []);
    $this->createAskCiGroup('https://ask.cyberinfrastructure.org/c/b/66');
    $this->assertSame([], self::$refreshed);
  }

  /**
   * No refresh when the setting is off.
   */
  public function testNoRefreshWhenSettingOff(): void {
    $this->setSetting('access_askci_fetch', FALSE);
    $this->createAskCiGroup('https://ask.cyberinfrastructure.org/c/b/66');
    $this->assertSame([], self::$refreshed);
  }

}
