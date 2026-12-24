<?php

declare(strict_types=1);

namespace Drupal\Tests\access_misc\Kernel;

use Drupal\access_misc\Controller\LoginController;
use Drupal\Core\Routing\RedirectDestinationInterface;
use Drupal\Core\Session\UserSession;
use Drupal\KernelTests\KernelTestBase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests where /login sends a person who is already signed in.
 *
 * /login?redirect=<page> is where the login buttons point, and where a
 * password login lands when the page asked for was itself /login (D8-3218).
 * The page it forwards to must be on this site.
 *
 * @group access_misc
 */
class LoginControllerRedirectTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'domain',
    'access',
    'access_affinitygroup',
    'key',
    'access_misc',
  ];

  /**
   * Where /login sends a signed-in person for a request URI.
   */
  private function target(string $uri): string {
    $this->container->get('current_user')->setAccount(new UserSession(['uid' => 5, 'roles' => ['authenticated']]));
    $stack = $this->container->get('request_stack');
    $request = Request::create($uri);
    $request->setSession($stack->getCurrentRequest()->getSession());
    $stack->push($request);
    // In a real request the current URL reads as the /login request itself;
    // a kernel test has no routed request, so say so here.
    $current = $this->createMock(RedirectDestinationInterface::class);
    $current->method('get')->willReturn($uri);
    $controller = new LoginController(
      $this->container->get('current_user'),
      $this->container->get('page_cache_kill_switch'),
      $current,
    );
    $response = $controller->login();
    $stack->pop();
    $this->assertInstanceOf(RedirectResponse::class, $response);
    return $response->getTargetUrl();
  }

  /**
   * A page on this site is where the person goes.
   */
  public function testForwardsToAPageOnThisSite(): void {
    $this->assertSame('/appverse/manage-repos', $this->target('/login?redirect=/appverse/manage-repos'));
  }

  /**
   * With nothing to go to, the front page.
   */
  public function testFrontPageByDefault(): void {
    $this->assertSame('/', $this->target('/login'));
  }

  /**
   * Another site is never the target.
   *
   * @dataProvider offSite
   */
  public function testNeverForwardsOffThisSite(string $redirect): void {
    $this->assertSame('/', $this->target('/login?redirect=' . rawurlencode($redirect)));
  }

  /**
   * Values of "redirect" that must not be followed.
   */
  public static function offSite(): array {
    return [
      'absolute url' => ['https://example.org/reauth'],
      'protocol-relative' => ['//example.org/reauth'],
      'backslash' => ['/\\example.org/reauth'],
      'javascript' => ['javascript:alert(1)'],
    ];
  }

}
