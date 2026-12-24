<?php

declare(strict_types=1);

namespace Drupal\Tests\access_misc\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests where access_misc_user_login() sends a person after a password login.
 *
 * A logged-out visit to a page that needs a login is redirected to
 * /user/login?redirect=<the page> (r4032login's destination parameter is
 * overridden to "redirect"). The CILogon route reads that parameter; the
 * password form's login hook did not, so the page was lost (D8-3218).
 *
 * @group access_misc
 */
class LoginReturnAddressTest extends KernelTestBase {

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
   * Runs the login hook on a request and returns the destination it leaves.
   */
  private function destinationAfterLogin(string $uri): ?string {
    $stack = $this->container->get('request_stack');
    $request = Request::create($uri);
    $request->setSession($stack->getCurrentRequest()->getSession());
    $stack->push($request);
    access_misc_user_login(User::create(['name' => 'reviewer', 'access' => 1]));
    $destination = $request->query->get('destination');
    $stack->pop();
    return $destination;
  }

  /**
   * The front page, as the hook writes it when there is nowhere to return to.
   */
  private function front(): string {
    return $this->destinationAfterLogin('/user/login');
  }

  /**
   * The page asked for is where a password login lands.
   */
  public function testRedirectParameterIsTheDestination(): void {
    $this->assertSame(
      '/appverse/repo/12/turn-down',
      $this->destinationAfterLogin('/user/login?redirect=/appverse/repo/12/turn-down'),
    );
  }

  /**
   * A query string on the page asked for is kept.
   */
  public function testRedirectParameterKeepsItsQuery(): void {
    $this->assertSame(
      '/appverse/review/5?update=1',
      $this->destinationAfterLogin('/user/login?redirect=' . rawurlencode('/appverse/review/5?update=1')),
    );
  }

  /**
   * Anything that is not a path on this site is ignored.
   *
   * @dataProvider notOnThisSite
   */
  public function testRedirectOffThisSiteIsIgnored(string $redirect): void {
    $this->assertSame(
      $this->front(),
      $this->destinationAfterLogin('/user/login?redirect=' . rawurlencode($redirect)),
    );
  }

  /**
   * Values of "redirect" that must not be followed.
   */
  public static function notOnThisSite(): array {
    return [
      'absolute url' => ['https://example.org/phish'],
      'protocol-relative' => ['//example.org/phish'],
      'backslash trick' => ['/\\example.org/phish'],
      'no leading slash' => ['example.org/phish'],
      'backslash inside the path' => ['/a\\b'],
      'javascript' => ['javascript:alert(1)'],
      'control character' => ["/ok\r\nLocation: https://example.org"],
      'empty' => [''],
    ];
  }

  /**
   * A "redirect" sent as a list is ignored, not an error.
   */
  public function testRedirectAsAListIsIgnored(): void {
    $this->assertSame($this->front(), $this->destinationAfterLogin('/user/login?redirect[]=/node/8'));
  }

  /**
   * A "destination" already on the request wins over "redirect".
   */
  public function testExistingDestinationIsKept(): void {
    $this->assertSame(
      '/node/7',
      $this->destinationAfterLogin('/user/login?destination=/node/7&redirect=/node/8'),
    );
  }

  /**
   * "redirect" wins over the older "current" parameter.
   */
  public function testRedirectWinsOverCurrent(): void {
    $this->assertSame(
      '/node/8',
      $this->destinationAfterLogin('/user/login?current=/node/9&redirect=/node/8'),
    );
  }

}
