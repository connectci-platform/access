<?php

declare(strict_types=1);

namespace Drupal\Tests\access_misc\Kernel;

use Drupal\autoban\Controller\AutobanController;
use Drupal\KernelTests\KernelTestBase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests that autoban bans through Advanced Ban get the default expiry.
 *
 * Autoban calls the provider's ban manager with no expiry, so the expiry must
 * come from advban.settings:default_expiry_duration.
 *
 * @group access_misc
 */
class AdvbanProviderExpiryTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'dblog',
    'advban',
    'autoban',
    'autoban_advban',
  ];

  /**
   * Tests the expiry of an IP banned through autoban's advban provider.
   */
  public function testAutobanBanGetsDefaultExpiry(): void {
    $this->installSchema('advban', ['advban_ip']);
    $this->installConfig(['advban']);
    $this->config('advban.settings')->set('default_expiry_duration', '+1 month')->save();

    $request = Request::create('/');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $request->server->set('REMOTE_ADDR', '127.0.0.1');
    $this->container->get('request_stack')->push($request);

    // AutobanController::getBanProvidersList() scans the kernel's cached
    // container definition, which kernel tests do not have. Feed it the real
    // provider service instead; everything after that is autoban's own path.
    $provider = $this->container->get('autoban_advban.ban_provider');
    $controller = new class($this->container->get('request_stack'), $provider) extends AutobanController {

      public function __construct(RequestStack $requestStack, private readonly object $provider) {
        parent::__construct($requestStack);
      }

      /**
       * {@inheritdoc}
       */
      public function getBanProvidersList($provider_id = NULL) {
        $list = [$this->provider->getId() => ['name' => $this->provider->getName(), 'service' => $this->provider]];
        return $provider_id ? ($list[$provider_id] ?? NULL) : $list;
      }

    };
    $banData = [
      'provider' => $controller->getBanManagerData('advban'),
      'entity' => ['id' => 'test'],
    ];
    $this->assertNotEmpty($banData['provider'], 'Autoban finds the advban provider.');
    $this->assertTrue($controller->banIp('203.0.113.7', $banData));

    $row = $this->container->get('database')->select('advban_ip', 'a')
      ->fields('a')
      ->condition('ip', '203.0.113.7')
      ->execute()
      ->fetchObject();
    $this->assertNotFalse($row);
    $this->assertEqualsWithDelta(strtotime('+1 month'), (int) $row->expiry_date, 60);
  }

}
