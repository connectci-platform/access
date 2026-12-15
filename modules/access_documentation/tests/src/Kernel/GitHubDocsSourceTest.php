<?php

namespace Drupal\Tests\access_documentation\Kernel;

use Drupal\access_documentation\DocsImportException;
use Drupal\access_documentation\Source\GitHubDocsSource;
use Drupal\key\Entity\Key;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/**
 * Tests the GitHub documentation source with a mocked HTTP client.
 *
 * @group access_documentation
 */
class GitHubDocsSourceTest extends DocumentationImportTestBase {

  const TOKEN = 'ghp_secret_token_value';
  const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

  /**
   * Recorded requests.
   */
  protected array $history = [];

  /**
   * Builds a source whose HTTP client answers with the given responses.
   */
  protected function source(array $responses): GitHubDocsSource {
    $this->history = [];
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($this->history));
    return new GitHubDocsSource(new Client(['handler' => $stack]), $this->container->get('key.repository'), $this->container->get('config.factory'));
  }

  /**
   * Creates the token key.
   */
  protected function createKey(string $value = self::TOKEN): void {
    Key::create([
      'id' => 'access_documentation_github',
      'label' => 'GitHub',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => $value],
      'key_input' => 'text_field',
    ])->save();
  }

  /**
   * Requests carry the SHA, encoded paths, the token and safe options.
   */
  public function testRequests(): void {
    $this->createKey();
    $source = $this->source([
      new Response(200, [], json_encode(['sha' => self::SHA])),
      new Response(200, [], "# Hello\n"),
    ]);
    $this->assertSame(self::SHA, $source->getRevision());
    $this->assertSame("# Hello\n", $source->getFile('docs/Login Help/index.md', self::SHA));

    $first = $this->history[0]['request'];
    $this->assertSame('https://api.github.com/repos/access-ci-org/Support-ACCESS-Docs/commits/main', (string) $first->getUri());
    $this->assertSame('Bearer ' . self::TOKEN, $first->getHeaderLine('Authorization'));
    $second = $this->history[1]['request'];
    $this->assertSame('https://api.github.com/repos/access-ci-org/Support-ACCESS-Docs/contents/docs/Login%20Help/index.md?ref=' . self::SHA, (string) $second->getUri());
    $this->assertSame('application/vnd.github.raw+json', $second->getHeaderLine('Accept'));
    $this->assertSame('Bearer ' . self::TOKEN, $second->getHeaderLine('Authorization'));
    $options = $this->history[1]['options'];
    $this->assertFalse($options['allow_redirects']);
    $this->assertSame(30, $options['timeout']);
  }

  /**
   * A missing or empty key names the key.
   */
  public function testMissingKey(): void {
    $source = $this->source([new Response(200, [], '{}')]);
    try {
      $source->getRevision();
      $this->fail('Expected an exception.');
    }
    catch (DocsImportException $e) {
      $this->assertStringContainsString('access_documentation_github', $e->getMessage());
    }
    $this->createKey('  ');
    $this->expectException(DocsImportException::class);
    $this->expectExceptionMessage('access_documentation_github');
    $this->source([new Response(200, [], '{}')])->getRevision();
  }

  /**
   * Errors never expose the token.
   */
  public function testFailuresDoNotLeakToken(): void {
    $this->createKey();
    $cases = [
      new Response(404, [], 'Not Found'),
      new Response(302, ['Location' => 'https://example.com/'], ''),
      new ConnectException('connection refused', new Request('GET', 'https://api.github.com/', ['Authorization' => 'Bearer ' . self::TOKEN])),
    ];
    foreach ($cases as $case) {
      try {
        $this->source([$case])->getFile('docs/x.md', self::SHA);
        $this->fail('Expected an exception.');
      }
      catch (DocsImportException $e) {
        $this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
        $this->assertStringNotContainsString(self::TOKEN, (string) $e->getPrevious()?->getMessage());
      }
    }
  }

  /**
   * A malformed revision is rejected.
   */
  public function testInvalidSha(): void {
    $this->createKey();
    $this->expectException(DocsImportException::class);
    $this->source([new Response(200, [], json_encode(['sha' => 'main']))])->getRevision();
  }

}
