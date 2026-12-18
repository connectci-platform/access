<?php

namespace Drupal\access_affinitygroup;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Site\Settings;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Fetches Ask.CI (Discourse) data on cron and serves it to blocks.
 *
 * Page views never call Ask.CI. A cron job (live only) fetches each
 * category's topics and the top tags and stores them in key_value collection
 * access_askci. Blocks read only that copy, so a rate limit (429) or an
 * outage on Ask.CI can never break a page, and every other environment uses
 * the copy that came with its database.
 *
 * Stored entries are keyed "category:{cid}" and "latest", each holding
 * ['fetched_at' => int, 'data' => array]. A failed fetch keeps the old entry.
 *
 * @see https://ask.cyberinfrastructure.org
 */
class AskCiClient {

  /**
   * Ask.CI base URL.
   */
  const BASE_URL = 'https://ask.cyberinfrastructure.org';

  /**
   * Ask.CI host name, as found in field_ask_ci_locale.
   */
  const HOST = 'ask.cyberinfrastructure.org';

  /**
   * The key_value collection.
   */
  const COLLECTION = 'access_askci';

  /**
   * Key of the top tags entry.
   */
  const LATEST_KEY = 'latest';

  /**
   * Cache tag invalidated when the top tags change.
   */
  const LATEST_TAG = 'askci:latest';

  /**
   * Settings key that turns fetching on (live only).
   */
  const SETTING = 'access_askci_fetch';

  /**
   * Seconds after which an entry counts as stale in the status report.
   */
  const STALE_AFTER = 172800;

  /**
   * Request timeout in seconds.
   */
  const TIMEOUT = 5;

  /**
   * Microseconds to wait between requests in refreshAll().
   *
   * @var int
   */
  protected int $delay = 1000000;

  /**
   * The logger channel.
   */
  protected LoggerChannelInterface $logger;

  /**
   * Constructs an AskCiClient.
   */
  public function __construct(
    protected ClientInterface $httpClient,
    protected KeyValueFactoryInterface $keyValueFactory,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    LoggerChannelFactoryInterface $loggerFactory,
    protected TimeInterface $time,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    $this->logger = $loggerFactory->get('access_askci');
  }

  /**
   * Sets the pause between requests in refreshAll(), for tests.
   *
   * @param int $microseconds
   *   Microseconds to wait between requests.
   */
  public function setDelay(int $microseconds): void {
    $this->delay = max(0, $microseconds);
  }

  /**
   * Whether this environment may fetch from Ask.CI.
   */
  public function isFetchEnabled(): bool {
    return (bool) Settings::get(self::SETTING, FALSE);
  }

  /**
   * Returns the cache tag for a category.
   */
  public static function categoryTag(int $cid): string {
    return 'askci:category:' . $cid;
  }

  /**
   * Returns the key_value key for a category.
   */
  public static function categoryKey(int $cid): string {
    return 'category:' . $cid;
  }

  /**
   * Extracts the Ask.CI category id from a field_ask_ci_locale URL.
   *
   * @param string|null $uri
   *   A URL such as https://ask.cyberinfrastructure.org/c/anvil/66.
   *
   * @return int|null
   *   The category id, or NULL when the URL is not an Ask.CI category URL.
   */
  public static function parseCid(?string $uri): ?int {
    if (!$uri) {
      return NULL;
    }
    $parts = parse_url($uri);
    if (!$parts || strtolower($parts['host'] ?? '') !== self::HOST) {
      return NULL;
    }
    $segments = explode('/', rtrim($parts['path'] ?? '', '/'));
    $last = end($segments);
    if (!ctype_digit($last) || (int) $last < 1) {
      return NULL;
    }
    return (int) $last;
  }

  /**
   * Fetches a category's topics from Ask.CI. Never throws.
   *
   * @param int $cid
   *   The category id.
   *
   * @return array<int, array{id: int, title: string, slug: string, last_update: int}>|null
   *   A list of topics, each ['id', 'title', 'slug', 'last_update'], newest
   *   first by last_posted_at (falling back to created_at). NULL on failure.
   */
  public function fetchCategoryTopics(int $cid): ?array {
    $json = $this->getJson('/c/' . $cid . '.json');
    if ($json === NULL) {
      return NULL;
    }
    if (!isset($json->topic_list) || !is_object($json->topic_list)
      || !isset($json->topic_list->topics) || !is_array($json->topic_list->topics)) {
      $this->logger->warning('Ask.CI category @cid response has no topic_list.topics.', ['@cid' => $cid]);
      return NULL;
    }

    $topics = [];
    foreach ($json->topic_list->topics as $topic) {
      if (!is_object($topic)
        || !isset($topic->id, $topic->title, $topic->slug)
        || !is_numeric($topic->id)
        || !is_string($topic->title)
        || !is_string($topic->slug)) {
        continue;
      }
      $date = NULL;
      foreach (['last_posted_at', 'created_at'] as $field) {
        if (!empty($topic->$field) && is_string($topic->$field)) {
          $date = $topic->$field;
          break;
        }
      }
      $timestamp = $date !== NULL ? strtotime($date) : FALSE;
      if ($timestamp === FALSE) {
        continue;
      }
      $topics[] = [
        'id' => (int) $topic->id,
        'title' => $topic->title,
        'slug' => $topic->slug,
        'last_update' => $timestamp,
      ];
    }
    // Newest first; ties keep a stable order by id.
    usort($topics, fn(array $a, array $b) => [$b['last_update'], $b['id']] <=> [$a['last_update'], $a['id']]);
    return $topics;
  }

  /**
   * Fetches the top tags from Ask.CI's latest.json. Never throws.
   *
   * @param int $limit
   *   The most tags to return.
   *
   * @return string[]|null
   *   Tag names, or NULL on failure.
   */
  public function fetchTopTags(int $limit = 10): ?array {
    $json = $this->getJson('/latest.json');
    if ($json === NULL) {
      return NULL;
    }
    if (!isset($json->topic_list) || !is_object($json->topic_list)
      || !isset($json->topic_list->top_tags) || !is_array($json->topic_list->top_tags)) {
      $this->logger->warning('Ask.CI latest.json response has no topic_list.top_tags.');
      return NULL;
    }
    $names = [];
    foreach ($json->topic_list->top_tags as $tag) {
      $name = is_object($tag) ? ($tag->name ?? NULL) : $tag;
      if (is_string($name) && $name !== '') {
        $names[] = $name;
      }
    }
    return array_slice($names, 0, $limit);
  }

  /**
   * Returns the stored topics for a category. No HTTP.
   *
   * @return array<int, array{id: int, title: string, slug: string, last_update: int}>
   *   The stored topics, newest first, or [] when none are stored.
   */
  public function getCategoryTopics(int $cid): array {
    return $this->getStoredData(self::categoryKey($cid));
  }

  /**
   * Returns the stored top tags. No HTTP.
   *
   * @return string[]
   *   The stored tag names, or [] when none are stored.
   */
  public function getTopTags(): array {
    return $this->getStoredData(self::LATEST_KEY);
  }

  /**
   * Whether a category has a stored entry.
   */
  public function hasCategory(int $cid): bool {
    return $this->store()->has(self::categoryKey($cid));
  }

  /**
   * Returns the keys of stored entries older than STALE_AFTER.
   *
   * @return string[]
   *   Stale keys, such as "category:66" or "latest".
   */
  public function getStaleKeys(): array {
    $cutoff = $this->time->getCurrentTime() - self::STALE_AFTER;
    $stale = [];
    foreach ($this->store()->getAll() as $key => $entry) {
      if ((int) ($entry['fetched_at'] ?? 0) < $cutoff) {
        $stale[] = $key;
      }
    }
    sort($stale);
    return $stale;
  }

  /**
   * Fetches and stores one category.
   *
   * On failure the stored entry is kept and a warning is logged.
   *
   * @return bool
   *   TRUE when the fetch succeeded.
   */
  public function refreshCategory(int $cid): bool {
    $data = $this->fetchCategoryTopics($cid);
    if ($data === NULL) {
      $this->logger->warning('Ask.CI refresh of category @cid failed; the stored copy is kept.', ['@cid' => $cid]);
      return FALSE;
    }
    $this->save(self::categoryKey($cid), $data, self::categoryTag($cid));
    return TRUE;
  }

  /**
   * Fetches and stores the top tags.
   *
   * On failure the stored entry is kept and a warning is logged.
   *
   * @return bool
   *   TRUE when the fetch succeeded.
   */
  public function refreshLatest(): bool {
    $data = $this->fetchTopTags();
    if ($data === NULL) {
      $this->logger->warning('Ask.CI refresh of top tags failed; the stored copy is kept.');
      return FALSE;
    }
    $this->save(self::LATEST_KEY, $data, self::LATEST_TAG);
    return TRUE;
  }

  /**
   * Refreshes every category in use, plus the top tags.
   *
   * Does nothing unless the access_askci_fetch setting is on or $force is
   * set. A full refresh (no $cids) also drops entries for categories that no
   * affinity group uses any more.
   *
   * @param bool $force
   *   Fetch even when the setting is off.
   * @param int[]|null $cids
   *   Only these categories, and not the top tags. NULL for everything.
   *
   * @return bool[]
   *   Success per key ("category:{cid}" or "latest"). Empty when gated off.
   */
  public function refreshAll(bool $force = FALSE, ?array $cids = NULL): array {
    if (!$force && !$this->isFetchEnabled()) {
      return [];
    }
    $full = $cids === NULL;
    $cids = $full ? $this->getCategoryIds() : array_values(array_unique(array_map('intval', $cids)));

    $results = [];
    $first = TRUE;
    foreach ($cids as $cid) {
      $this->pause($first);
      $results[self::categoryKey($cid)] = $this->refreshCategory($cid);
    }
    if ($full) {
      $this->pause($first);
      $results[self::LATEST_KEY] = $this->refreshLatest();
      $this->pruneCategories($cids);
    }
    return $results;
  }

  /**
   * Ultimate Cron callback.
   *
   * Ultimate Cron passes the CronJob as the first argument, so this takes
   * none and calls refreshAll() with its defaults (gated by the setting).
   */
  public function cron(): void {
    $this->refreshAll();
  }

  /**
   * Returns the distinct Ask.CI category ids used by field_ask_ci_locale.
   *
   * @return int[]
   *   Category ids, sorted.
   */
  public function getCategoryIds(): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $nids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->exists('field_ask_ci_locale.uri')
      ->execute();
    $cids = [];
    foreach (array_chunk($nids, 50) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $node) {
        if (!$node->hasField('field_ask_ci_locale')) {
          continue;
        }
        foreach ($node->get('field_ask_ci_locale') as $item) {
          $cid = self::parseCid($item->uri ?? NULL);
          if ($cid) {
            $cids[$cid] = $cid;
          }
        }
      }
      $storage->resetCache($chunk);
    }
    sort($cids);
    return $cids;
  }

  /**
   * Requests a JSON document from Ask.CI. Never throws.
   *
   * @param string $path
   *   The path, starting with a slash.
   *
   * @return object|null
   *   The decoded object, or NULL on any failure.
   */
  protected function getJson(string $path): ?object {
    try {
      $response = $this->httpClient->request('GET', self::BASE_URL . $path, [
        'timeout' => self::TIMEOUT,
        'connect_timeout' => self::TIMEOUT,
        'headers' => [
          'Accept' => 'application/json',
          'User-Agent' => 'ACCESS Support portal (support.access-ci.org) Ask.CI sync',
        ],
      ]);
    }
    catch (GuzzleException $e) {
      $this->logger->warning('Ask.CI request @path failed: @message', [
        '@path' => $path,
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
    $json = json_decode((string) $response->getBody());
    if (!is_object($json)) {
      $this->logger->warning('Ask.CI request @path returned a body that is not a JSON object.', ['@path' => $path]);
      return NULL;
    }
    return $json;
  }

  /**
   * Stores fetched data and invalidates its tag if the data changed.
   *
   * @param string $key
   *   The key_value key.
   * @param array<int, mixed> $data
   *   The fetched data.
   * @param string $tag
   *   The cache tag to invalidate on change.
   */
  protected function save(string $key, array $data, string $tag): void {
    $store = $this->store();
    $old = $store->get($key);
    $store->set($key, [
      'fetched_at' => $this->time->getCurrentTime(),
      'data' => $data,
    ]);
    if (!is_array($old) || ($old['data'] ?? NULL) !== $data) {
      $this->cacheTagsInvalidator->invalidateTags([$tag]);
    }
  }

  /**
   * Drops category entries that are no longer in use.
   *
   * @param int[] $cids
   *   The category ids in use.
   */
  protected function pruneCategories(array $cids): void {
    $keep = array_map([self::class, 'categoryKey'], $cids);
    $store = $this->store();
    $drop = [];
    foreach (array_keys($store->getAll()) as $key) {
      if (str_starts_with($key, 'category:') && !in_array($key, $keep, TRUE)) {
        $drop[] = $key;
      }
    }
    if ($drop) {
      $store->deleteMultiple($drop);
    }
  }

  /**
   * Returns the data of a stored entry, or [].
   *
   * @return array<int, mixed>
   *   The stored data.
   */
  protected function getStoredData(string $key): array {
    $entry = $this->store()->get($key);
    return is_array($entry) && is_array($entry['data'] ?? NULL) ? $entry['data'] : [];
  }

  /**
   * Waits between requests, but not before the first.
   */
  protected function pause(bool &$first): void {
    if ($first) {
      $first = FALSE;
      return;
    }
    if ($this->delay > 0) {
      usleep($this->delay);
    }
  }

  /**
   * Returns the key_value store.
   */
  protected function store(): KeyValueStoreInterface {
    return $this->keyValueFactory->get(self::COLLECTION);
  }

}
