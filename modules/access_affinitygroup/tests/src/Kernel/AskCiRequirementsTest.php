<?php

declare(strict_types=1);

namespace Drupal\Tests\access_affinitygroup\Kernel;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\access_affinitygroup\Traits\AskCiKernelTrait;

/**
 * Tests the Ask.CI status report requirement.
 *
 * @group access_affinitygroup
 */
class AskCiRequirementsTest extends KernelTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpAskCi();
    $this->container->get('module_handler')->loadInclude('access_affinitygroup', 'module');
  }

  /**
   * Returns the requirements.
   */
  protected function requirements(): array {
    return access_affinitygroup_runtime_requirements();
  }

  /**
   * Nothing is reported when fetching is off.
   */
  public function testSettingOff(): void {
    $this->setSetting('access_askci_fetch', FALSE);
    $this->seedAskCi('latest', [], 1);
    $this->assertSame([], $this->requirements());
  }

  /**
   * Fresh entries are OK.
   */
  public function testFresh(): void {
    $this->setSetting('access_askci_fetch', TRUE);
    $this->seedAskCi('latest', ['a']);
    $requirements = $this->requirements();
    $this->assertSame(RequirementSeverity::OK, $requirements['access_affinitygroup_askci']['severity']);
  }

  /**
   * An old entry produces a warning naming its key.
   */
  public function testStale(): void {
    $this->setSetting('access_askci_fetch', TRUE);
    $this->seedAskCi('latest', ['a']);
    $this->seedAskCi('category:66', [], \Drupal::time()->getRequestTime() - 49 * 3600);
    $requirement = $this->requirements()['access_affinitygroup_askci'];
    $this->assertSame(RequirementSeverity::Warning, $requirement['severity']);
    $this->assertStringContainsString('category:66', (string) $requirement['description']);
    $this->assertStringNotContainsString('latest', (string) $requirement['description']);
  }

}
