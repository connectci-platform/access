<?php

declare(strict_types=1);

namespace Drupal\Tests\access_affinitygroup\Unit;

use Drupal\node\NodeInterface;
use Drupal\access_affinitygroup\AskCiClient;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueMemoryFactory;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests the Ask.CI client.
 *
 * @coversDefaultClass \Drupal\access_affinitygroup\AskCiClient
 * @group access_affinitygroup
 */
class AskCiClientTest extends UnitTestCase {

  use ProphecyTrait;

  const NOW = 1800000000;

  /**
   * Recorded HTTP transactions.
   *
   * @var array
   */
  protected array $history = [];

  /**
   * Tags invalidated, in order.
   *
   * @var string[]
   */
  protected array $invalidated = [];

  /**
   * The key_value factory.
   */
  protected KeyValueMemoryFactory $keyValue;

  /**
   * Node ids the mocked storage query returns.
   *
   * @var array
   */
  protected array $nids = [];

  /**
   * Nodes the mocked storage loads, keyed by nid.
   *
   * @var array
   */
  protected array $nodes = [];

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    new Settings([]);
    parent::tearDown();
  }

  /**
   * Builds a client with a queue of mocked responses.
   */
  protected function makeClient(array $queue, bool $fetch = FALSE): AskCiClient {
    new Settings([AskCiClient::SETTING => $fetch]);
    $this->history = [];
    $this->invalidated = [];
    $stack = HandlerStack::create(new MockHandler($queue));
    $stack->push(Middleware::history($this->history));
    $http = new Client(['handler' => $stack]);

    $this->keyValue = new KeyValueMemoryFactory();

    $test = $this;
    $invalidator_mock = new class($test) implements CacheTagsInvalidatorInterface {

      public function __construct(protected AskCiClientTest $test) {}

      /**
       * Test double method.
       */
      public function invalidateTags(array $tags) {
        $this->test->recordTags($tags);
      }

    };

    $logger = $this->prophesize(LoggerChannelInterface::class);
    $factory = $this->prophesize(LoggerChannelFactoryInterface::class);
    $factory->get('access_askci')->willReturn($logger->reveal());

    $time = $this->prophesize(TimeInterface::class);
    $time->getCurrentTime()->willReturn(self::NOW);

    $nodes = $this->nodes;
    $nids = $this->nids;
    $query = new class($nids) {

      public function __construct(protected array $nids) {}

      /**
       * Test double method.
       */
      public function accessCheck($v) {
        return $this;
      }

      /**
       * Test double method.
       */
      public function exists($f) {
        return $this;
      }

      /**
       * Test double method.
       */
      public function execute() {
        return $this->nids;
      }

    };
    $storage = $this->prophesize(EntityStorageInterface::class);
    $storage->getQuery()->willReturn($query);
    $storage->loadMultiple(Argument::type('array'))->will(fn($args) => array_intersect_key($nodes, array_flip($args[0])));
    $storage->resetCache(Argument::any())->willReturn(NULL);
    $etm = $this->prophesize(EntityTypeManagerInterface::class);
    $etm->getStorage('node')->willReturn($storage->reveal());

    $client = new AskCiClient($http, $this->keyValue, $invalidator_mock, $factory->reveal(), $time->reveal(), $etm->reveal());
    $client->setDelay(0);
    return $client;
  }

  /**
   * Records invalidated tags.
   */
  public function recordTags(array $tags): void {
    $this->invalidated = array_merge($this->invalidated, $tags);
  }

  /**
   * Builds a JSON response of topics.
   */
  protected function topicsResponse(array $topics): Response {
    return new Response(200, [], json_encode(['topic_list' => ['topics' => $topics]]));
  }

  /**
   * Builds a topic.
   */
  protected function topic(int $id, ?string $last, ?string $created = '2020-01-01T00:00:00Z', ?string $title = NULL): array {
    return [
      'id' => $id,
      'title' => $title ?? "Topic $id",
      'slug' => "topic-$id",
      'last_posted_at' => $last,
      'created_at' => $created,
    ];
  }

  /**
   * Builds a node mock with Ask.CI URIs.
   */
  protected function nodeWith(array $uris) {
    $items = array_map(fn($u) => (object) ['uri' => $u], $uris);
    $field = new \ArrayIterator($items);
    $node = $this->prophesize(NodeInterface::class);
    $node->hasField('field_ask_ci_locale')->willReturn(TRUE);
    $node->get('field_ask_ci_locale')->willReturn($field);
    return $node->reveal();
  }

  /**
   * A 429 returns NULL, keeps the stored entry and invalidates nothing.
   */
  public function test429(): void {
    $client = $this->makeClient([new Response(429), new Response(429)]);
    $this->assertNull($client->fetchCategoryTopics(66));

    $entry = ['fetched_at' => 123, 'data' => [['id' => 1, 'title' => 'Old', 'slug' => 'old', 'last_update' => 5]]];
    $this->keyValue->get(AskCiClient::COLLECTION)->set('category:66', $entry);
    $this->assertFalse($client->refreshCategory(66));
    $this->assertSame($entry, $this->keyValue->get(AskCiClient::COLLECTION)->get('category:66'));
    $this->assertSame([], $this->invalidated);
  }

  /**
   * A timeout returns NULL.
   */
  public function testConnectException(): void {
    $client = $this->makeClient([new ConnectException('timed out', new Request('GET', 'https://ask.cyberinfrastructure.org/c/66.json'))]);
    $this->assertNull($client->fetchCategoryTopics(66));
  }

  /**
   * A non-JSON body returns NULL.
   */
  public function testNonJsonBody(): void {
    $client = $this->makeClient([new Response(200, [], '<html>oops</html>')]);
    $this->assertNull($client->fetchCategoryTopics(66));
  }

  /**
   * A missing topic_list returns NULL; an invalid topic is skipped.
   */
  public function testMissingTopicListAndSkippedTopic(): void {
    $client = $this->makeClient([
      new Response(200, [], json_encode(['foo' => 'bar'])),
      $this->topicsResponse([
        ['id' => 1, 'slug' => 'no-title', 'created_at' => '2020-01-01T00:00:00Z'],
        $this->topic(2, '2021-01-01T00:00:00Z'),
      ]),
    ]);
    $this->assertNull($client->fetchCategoryTopics(66));
    $topics = $client->fetchCategoryTopics(66);
    $this->assertCount(1, $topics);
    $this->assertSame(2, $topics[0]['id']);
  }

  /**
   * Topics are sorted newest first, and the request is well formed.
   */
  public function testHappyPath(): void {
    $client = $this->makeClient([$this->topicsResponse([
      $this->topic(1, '2021-01-01T00:00:00Z'),
      $this->topic(2, NULL, '2022-06-01T00:00:00Z'),
      $this->topic(3, '2021-06-01T00:00:00Z'),
    ]),
    ]);
    $topics = $client->fetchCategoryTopics(66);
    $this->assertSame([2, 3, 1], array_column($topics, 'id'));
    $this->assertSame(strtotime('2022-06-01T00:00:00Z'), $topics[0]['last_update']);
    $this->assertSame('Topic 2', $topics[0]['title']);
    $this->assertSame('topic-2', $topics[0]['slug']);

    $this->assertCount(1, $this->history);
    $request = $this->history[0]['request'];
    $this->assertSame('https://ask.cyberinfrastructure.org/c/66.json', (string) $request->getUri());
    $this->assertNotEmpty($request->getHeaderLine('User-Agent'));
    $this->assertNotEmpty($this->history[0]['options']['timeout']);
  }

  /**
   * Refresh writes changed data and invalidates; identical data does not.
   */
  public function testRefreshCategory(): void {
    $response = fn() => $this->topicsResponse([$this->topic(1, '2021-01-01T00:00:00Z')]);
    $client = $this->makeClient([$response(), $response()]);
    $this->assertTrue($client->refreshCategory(66));
    $this->assertSame(['askci:category:66'], $this->invalidated);
    $entry = $this->keyValue->get(AskCiClient::COLLECTION)->get('category:66');
    $this->assertSame(self::NOW, $entry['fetched_at']);
    $this->assertCount(1, $entry['data']);

    // Older stored timestamp, identical data: updated, not invalidated.
    $entry['fetched_at'] = 5;
    $this->keyValue->get(AskCiClient::COLLECTION)->set('category:66', $entry);
    $this->invalidated = [];
    $this->assertTrue($client->refreshCategory(66));
    $this->assertSame([], $this->invalidated);
    $this->assertSame(self::NOW, $this->keyValue->get(AskCiClient::COLLECTION)->get('category:66')['fetched_at']);
  }

  /**
   * Top tags parse as strings and objects; the limit is respected.
   */
  public function testTopTags(): void {
    $latest = fn(array $tags) => new Response(200, [], json_encode(['topic_list' => ['top_tags' => $tags]]));
    $client = $this->makeClient([
      $latest(['a', 'b', 'c']),
      $latest([['id' => 1, 'name' => 'x', 'slug' => 'x'], ['id' => 2, 'name' => 'y', 'slug' => 'y']]),
      $latest(['a', 'b', 'c']),
      $latest(['a', 'b']),
    ]);
    $this->assertSame(['a', 'b', 'c'], $client->fetchTopTags());
    $this->assertSame(['x', 'y'], $client->fetchTopTags());
    $this->assertSame(['a', 'b'], $client->fetchTopTags(2));

    $this->assertTrue($client->refreshLatest());
    $this->assertSame(['askci:latest'], $this->invalidated);
    $this->assertSame(['a', 'b'], $client->getTopTags());
  }

  /**
   * RefreshAll does nothing when the setting is off, unless forced.
   */
  public function testRefreshAllGating(): void {
    $client = $this->makeClient([]);
    $this->assertSame([], $client->refreshAll());
    $this->assertCount(0, $this->history);

    $tags = new Response(200, [], json_encode(['topic_list' => ['top_tags' => ['a']]]));
    $client = $this->makeClient([$tags], FALSE);
    $this->assertSame(['latest' => TRUE], $client->refreshAll(TRUE));
    $this->assertCount(1, $this->history);
  }

  /**
   * A full refresh fetches categories plus latest, and prunes stale ones.
   */
  public function testRefreshAllFull(): void {
    $this->nids = [1, 2];
    $this->nodes = [
      1 => $this->nodeWith(['https://ask.cyberinfrastructure.org/c/a/66', 'https://example.com/c/x/9']),
      2 => $this->nodeWith(['https://ask.cyberinfrastructure.org/c/b/73/']),
    ];
    $topics = fn() => $this->topicsResponse([$this->topic(1, '2021-01-01T00:00:00Z')]);
    $client = $this->makeClient([
      $topics(),
      $topics(),
      new Response(200, [], json_encode(['topic_list' => ['top_tags' => ['a']]])),
    ], TRUE);
    $this->keyValue->get(AskCiClient::COLLECTION)->set('category:99', ['fetched_at' => 1, 'data' => []]);

    $results = $client->refreshAll();
    $this->assertSame(['category:66' => TRUE, 'category:73' => TRUE, 'latest' => TRUE], $results);
    $urls = array_map(fn($h) => (string) $h['request']->getUri(), $this->history);
    $this->assertSame([
      'https://ask.cyberinfrastructure.org/c/66.json',
      'https://ask.cyberinfrastructure.org/c/73.json',
      'https://ask.cyberinfrastructure.org/latest.json',
    ], $urls);
    $store = $this->keyValue->get(AskCiClient::COLLECTION);
    $this->assertFalse($store->has('category:99'));
    $this->assertTrue($store->has('category:66'));
    $this->assertTrue($store->has('latest'));
  }

  /**
   * With $cids given, only those are fetched and latest is skipped.
   */
  public function testRefreshAllWithCids(): void {
    $client = $this->makeClient([$this->topicsResponse([$this->topic(1, '2021-01-01T00:00:00Z')])], TRUE);
    $this->keyValue->get(AskCiClient::COLLECTION)->set('category:99', ['fetched_at' => 1, 'data' => []]);
    $this->assertSame(['category:66' => TRUE], $client->refreshAll(FALSE, [66]));
    $this->assertCount(1, $this->history);
    // A partial refresh does not prune.
    $this->assertTrue($this->keyValue->get(AskCiClient::COLLECTION)->has('category:99'));
  }

  /**
   * Tests URL parsing.
   *
   * @dataProvider parseCidProvider
   */
  public function testParseCid(?string $uri, ?int $expected): void {
    $this->assertSame($expected, AskCiClient::parseCid($uri));
  }

  /**
   * Data provider.
   */
  public static function parseCidProvider(): array {
    return [
      'nested' => ['https://ask.cyberinfrastructure.org/c/access-forums/access-support/73', 73],
      'trailing slash' => ['https://ask.cyberinfrastructure.org/c/cloud-computing/66/', 66],
      'other host' => ['https://discourse.openondemand.org/c/x/85', NULL],
      'none suffix' => ['https://ask.cyberinfrastructure.org/c/access-forums/72/none', NULL],
      'no path' => ['https://ask.ci', NULL],
      'null' => [NULL, NULL],
      'empty' => ['', NULL],
    ];
  }

  /**
   * Only entries older than 48 hours are stale.
   */
  public function testGetStaleKeys(): void {
    $client = $this->makeClient([]);
    $store = $this->keyValue->get(AskCiClient::COLLECTION);
    $store->set('category:1', ['fetched_at' => self::NOW - 172801, 'data' => []]);
    $store->set('category:2', ['fetched_at' => self::NOW - 172800, 'data' => []]);
    $store->set('latest', ['fetched_at' => self::NOW - 10, 'data' => []]);
    $this->assertSame(['category:1'], $client->getStaleKeys());
  }

}
