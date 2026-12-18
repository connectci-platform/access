<?php

declare(strict_types=1);

namespace Drupal\Tests\access_affinitygroup\Unit;

use Drupal\access_affinitygroup\AskCiClient;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueMemoryFactory;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\Group;

/**
 * Contract test against the live Ask.CI API (D8-3146).
 *
 * Checks that Ask.CI still returns the fields AskCiClient relies on. It calls
 * the real API, so it never runs on PRs: the PHPUnit CI shards skip files in
 * the askci_live group (.github/scripts/phpunit-list-tests.sh), and the test
 * skips itself unless ASKCI_LIVE=1. The weekly askci-live workflow sets it.
 */
#[Group('askci_live')]
class AskCiLiveTest extends UnitTestCase {

  /**
   * Categories known to exist on Ask.CI and used by affinity groups.
   */
  const CATEGORIES = [66, 73];

  /**
   * A real HTTP client.
   */
  protected Client $http;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (getenv('ASKCI_LIVE') !== '1') {
      $this->markTestSkipped('Set ASKCI_LIVE=1 to run the live Ask.CI contract test.');
    }
    $this->http = new Client([
      'timeout' => 15,
      'headers' => [
        'Accept' => 'application/json',
        'User-Agent' => 'ACCESS Support portal (support.access-ci.org) Ask.CI contract test',
      ],
    ]);
  }

  /**
   * Category JSON has the topic fields the client reads.
   */
  public function testCategoryShape(): void {
    foreach (self::CATEGORIES as $cid) {
      $json = $this->getJson("/c/$cid.json");
      $this->assertIsObject($json->topic_list ?? NULL, "c/$cid.json has topic_list");
      $this->assertIsArray($json->topic_list->topics ?? NULL, "c/$cid.json has topic_list.topics");
      $this->assertNotEmpty($json->topic_list->topics, "c/$cid.json has topics");
      foreach ($json->topic_list->topics as $topic) {
        foreach (['id', 'title', 'slug', 'created_at'] as $field) {
          $this->assertObjectHasProperty($field, $topic, "c/$cid.json topic has $field");
          $this->assertNotEmpty($topic->$field, "c/$cid.json topic $field is set");
        }
        $this->assertObjectHasProperty('last_posted_at', $topic, "c/$cid.json topic has last_posted_at");
        $this->assertIsInt($topic->id);
        $this->assertIsString($topic->title);
        $this->assertIsString($topic->slug);
        $this->assertNotFalse(strtotime($topic->created_at), "c/$cid.json created_at parses");
      }
    }
  }

  /**
   * The latest.json top tags carry a name.
   */
  public function testLatestShape(): void {
    $json = $this->getJson('/latest.json');
    $this->assertIsObject($json->topic_list ?? NULL, 'latest.json has topic_list');
    $this->assertIsArray($json->topic_list->top_tags ?? NULL, 'latest.json has topic_list.top_tags');
    $this->assertGreaterThanOrEqual(10, count($json->topic_list->top_tags), 'latest.json has at least 10 top tags');
    foreach ($json->topic_list->top_tags as $tag) {
      $name = is_object($tag) ? ($tag->name ?? NULL) : $tag;
      $this->assertIsString($name, 'top tag has a name');
      $this->assertNotSame('', $name);
    }
  }

  /**
   * The real client parses the live responses.
   */
  public function testClientParsesLiveData(): void {
    $client = $this->createAskCiClient();
    foreach (self::CATEGORIES as $cid) {
      $topics = $client->fetchCategoryTopics($cid);
      $this->assertNotNull($topics, "fetchCategoryTopics($cid) succeeded");
      $this->assertNotEmpty($topics, "fetchCategoryTopics($cid) returned topics");
      $previous = PHP_INT_MAX;
      foreach ($topics as $topic) {
        $this->assertSame(['id', 'title', 'slug', 'last_update'], array_keys($topic));
        $this->assertLessThanOrEqual($previous, $topic['last_update'], 'topics are newest first');
        $previous = $topic['last_update'];
      }
    }
    $tags = $client->fetchTopTags();
    $this->assertNotNull($tags, 'fetchTopTags() succeeded');
    $this->assertCount(10, $tags);
  }

  /**
   * Builds an AskCiClient with a real HTTP client and in-memory storage.
   */
  protected function createAskCiClient(): AskCiClient {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    return new AskCiClient(
      new Client(),
      new KeyValueMemoryFactory(),
      $this->createMock(CacheTagsInvalidatorInterface::class),
      $logger_factory,
      $this->createMock(TimeInterface::class),
      $this->createMock(EntityTypeManagerInterface::class),
    );
  }

  /**
   * GETs a JSON document from Ask.CI and decodes it.
   */
  protected function getJson(string $path): object {
    $response = $this->http->request('GET', AskCiClient::BASE_URL . $path);
    $this->assertSame(200, $response->getStatusCode(), "$path returns 200");
    $json = json_decode((string) $response->getBody());
    $this->assertIsObject($json, "$path returns a JSON object");
    return $json;
  }

}
