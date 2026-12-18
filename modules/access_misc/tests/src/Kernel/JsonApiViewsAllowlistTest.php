<?php

declare(strict_types=1);

namespace Drupal\Tests\access_misc\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Tests\access_misc\Kernel\Stub\SiteToolsStub;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\views\Entity\View;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests the jsonapi_views route allowlist.
 *
 * D8-3183: jsonapi_views publishes every view display at
 * /jsonapi/views/{view}/{display}. The route subscriber closes all of them
 * except one public feed and three displays reserved for the MCP service
 * account. The real contrib modules are enabled and View entities are created
 * with the real ids and displays, so the test fails if upstream renames its
 * routes or the subscriber stops running.
 *
 * @coversDefaultClass \Drupal\access_misc\Routing\JsonApiViewsRouteSubscriber
 * @group access_misc
 */
class JsonApiViewsAllowlistTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * The role held by the MCP service account.
   */
  private const SERVICE_ROLE = 'mcp_service';

  /**
   * Every display created for the test, as view id => display ids.
   */
  private const DISPLAYS = [
    'entity_series_json_feed' => ['page_1'],
    'mcp_my_affinity_groups' => ['page_1'],
    'mcp_my_announcements' => ['page_1'],
    'event_instance_mine' => ['mcp_my_events', 'page_1'],
    'my_appverse' => ['page_user', 'page_admin'],
    'resources' => ['page_1'],
    'people_card_view' => ['card_all'],
  ];

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'file',
    'path',
    'path_alias',
    'taxonomy',
    'webform',
    'domain',
    'access',
    'access_affinitygroup',
    'key',
    'views',
    'serialization',
    'jsonapi',
    'jsonapi_resources',
    'jsonapi_views',
    'access_misc',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // The 404 page render path reads the current domain; there is none here.
    $container->register('access_misc.sitetools', SiteToolsStub::class);
  }

  /**
   * Users keyed by label.
   *
   * @var \Drupal\Core\Session\AccountInterface[]
   */
  protected array $users = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('file');
    $this->installEntitySchema('path_alias');
    $this->installSchema('webform', ['webform']);
    $this->installConfig(['system', 'user', 'webform', 'views', 'jsonapi']);
    $this->createAuthmapTable();

    // access_misc_page_attachments() reads this field's table when an error
    // page (such as the 404 for a removed route) is rendered.
    FieldStorageConfig::create([
      'field_name' => 'field_region_connected_domain',
      'entity_type' => 'taxonomy_term',
      'type' => 'string',
    ])->save();

    // Burn uid 1 so test users are not super users.
    $this->createUser();

    foreach (['administrator', self::SERVICE_ROLE] as $rid) {
      Role::create(['id' => $rid, 'label' => $rid])->save();
    }
    // Make every user able to read user entities and views, so that only the
    // route requirement decides the outcome.
    user_role_grant_permissions(RoleInterface::ANONYMOUS_ID, ['access content', 'access user profiles']);
    user_role_grant_permissions(RoleInterface::AUTHENTICATED_ID, ['access content', 'access user profiles']);

    // The displays only appear when the display extender is enabled.
    $this->config('views.settings')->set('display_extenders', ['jsonapi_views'])->save();

    foreach (self::DISPLAYS as $view_id => $display_ids) {
      $this->createView($view_id, $display_ids);
    }

    $this->users['anonymous'] = new AnonymousUserSession();
    $this->users['plain'] = $this->createUser();
    $this->users['owner'] = $this->createUser();
    $this->users['admin'] = $this->createUser();
    $this->users['admin']->addRole('administrator')->save();
    $this->users['service'] = $this->createUser();
    $this->users['service']->addRole(self::SERVICE_ROLE)->save();
    $this->setCurrentUser($this->users['anonymous']);

    // Routes were built before the views existed.
    \Drupal::service('router.builder')->rebuild();
  }

  /**
   * Creates the openid_connect_authmap table (contrib-owned).
   *
   * The X-Acting-User resolver reads it.
   */
  protected function createAuthmapTable(): void {
    $schema = \Drupal::database()->schema();
    if ($schema->tableExists('openid_connect_authmap')) {
      return;
    }
    $schema->createTable('openid_connect_authmap', [
      'fields' => [
        'aid' => ['type' => 'serial', 'unsigned' => TRUE, 'not null' => TRUE],
        'uid' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
        'client_name' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE, 'default' => ''],
        'sub' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE, 'default' => ''],
      ],
      'primary key' => ['aid'],
    ]);
  }

  /**
   * Creates a small user based view with a page display for each display id.
   *
   * @param string $view_id
   *   The view id.
   * @param string[] $display_ids
   *   The display ids to create.
   */
  protected function createView(string $view_id, array $display_ids): void {
    $exposed = ['jsonapi_views' => ['enabled' => TRUE]];
    $displays = [
      'default' => [
        'id' => 'default',
        'display_title' => 'Default',
        'display_plugin' => 'default',
        'position' => 0,
        'display_options' => [
          'access' => ['type' => 'none', 'options' => []],
          'cache' => ['type' => 'none', 'options' => []],
          'query' => ['type' => 'views_query', 'options' => []],
          'pager' => ['type' => 'some', 'options' => ['items_per_page' => 10, 'offset' => 0]],
          'style' => ['type' => 'default', 'options' => []],
          'row' => ['type' => 'fields', 'options' => []],
          'fields' => [
            'name' => [
              'id' => 'name',
              'table' => 'users_field_data',
              'field' => 'name',
              'relationship' => 'none',
              'entity_type' => 'user',
              'entity_field' => 'name',
              'plugin_id' => 'field',
              'type' => 'string',
            ],
          ],
          'display_extenders' => $exposed,
        ],
      ],
    ];
    foreach ($display_ids as $position => $display_id) {
      $displays[$display_id] = [
        'id' => $display_id,
        'display_title' => $display_id,
        'display_plugin' => 'page',
        'position' => $position + 1,
        'display_options' => [
          'path' => 'test-views-' . $view_id . '-' . $display_id,
          'display_extenders' => $exposed,
        ],
      ];
    }
    View::create([
      'id' => $view_id,
      'label' => $view_id,
      'base_table' => 'users_field_data',
      'base_field' => 'uid',
      'display' => $displays,
    ])->save();
  }

  /**
   * Sends a real GET request through the HTTP kernel as the given user.
   *
   * @param string $path
   *   The request path.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user making the request.
   * @param array $query
   *   Query parameters.
   * @param array $headers
   *   Extra request headers, keyed by header name.
   */
  protected function get(string $path, AccountInterface $account, array $query = [], array $headers = []): Response {
    $request = Request::create($path, 'GET', $query);
    $request->headers->set('Accept', 'application/vnd.api+json');
    foreach ($headers as $name => $value) {
      $request->headers->set($name, $value);
    }
    $this->setCurrentUser($account);
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Returns the route names of all jsonapi_views routes.
   *
   * @return string[]
   *   The route names.
   */
  protected function jsonapiViewsRouteNames(): array {
    $names = [];
    foreach (\Drupal::service('router.route_provider')->getAllRoutes() as $name => $route) {
      if (str_starts_with($name, 'jsonapi_views.')) {
        $names[] = $name;
      }
    }
    sort($names);
    return $names;
  }

  /**
   * Tests the public feed is readable by anonymous users.
   */
  public function testPublicDisplayAllowedForAnonymous(): void {
    $response = $this->get('/jsonapi/views/entity_series_json_feed/page_1', $this->users['anonymous']);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $body = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($body['data']);
  }

  /**
   * Tests that the public feed does not require a role.
   */
  public function testPublicDisplayAllowedForPlainUser(): void {
    $response = $this->get('/jsonapi/views/entity_series_json_feed/page_1', $this->users['plain']);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * Tests that displays outside the allowlist do not exist.
   *
   * @dataProvider unlistedProvider
   */
  public function testUnlistedDisplayIsNotFound(string $path, string $account): void {
    $response = $this->get($path, $this->users[$account]);
    $this->assertSame(404, $response->getStatusCode(), $path . ' as ' . $account);
  }

  /**
   * Provides unlisted displays, for every kind of caller.
   */
  public static function unlistedProvider(): \Generator {
    $paths = [
      '/jsonapi/views/resources/page_1',
      '/jsonapi/views/people_card_view/card_all',
      '/jsonapi/views/my_appverse/page_user',
      '/jsonapi/views/my_appverse/page_admin',
      // A listed view with an unlisted display.
      '/jsonapi/views/event_instance_mine/page_1',
    ];
    foreach ($paths as $path) {
      foreach (['anonymous', 'plain', 'admin', 'service'] as $account) {
        yield $path . ' as ' . $account => [$path, $account];
      }
    }
  }

  /**
   * Tests that a user cannot read another user's hub through the view.
   */
  public function testHubWithAnotherUsersUidIsNotFound(): void {
    $uid = (int) $this->users['owner']->id();
    $response = $this->get('/jsonapi/views/my_appverse/page_user', $this->users['plain'], ['views-argument' => [$uid]]);
    $this->assertSame(404, $response->getStatusCode());
    $response = $this->get('/jsonapi/views/my_appverse/page_user', $this->users['anonymous'], ['views-argument' => [$uid]]);
    $this->assertSame(404, $response->getStatusCode());
  }

  /**
   * Tests that the service displays are closed to callers without the role.
   *
   * @dataProvider serviceProvider
   */
  public function testServiceDisplayDeniedWithoutRole(string $path, string $account): void {
    $uid = (int) $this->users['owner']->id();

    $response = $this->get($path, $this->users[$account]);
    $this->assertSame(403, $response->getStatusCode(), $path . ' as ' . $account);
    $this->assertDeniedWithoutRows($response);

    // Naming another user must not help.
    $response = $this->get($path, $this->users[$account], ['views-argument' => [$uid]]);
    $this->assertSame(403, $response->getStatusCode(), $path . ' with views-argument as ' . $account);
    $this->assertDeniedWithoutRows($response);

    $response = $this->get($path, $this->users[$account], [], ['X-Acting-User' => 'someone@access-ci.org']);
    $this->assertSame(403, $response->getStatusCode(), $path . ' with X-Acting-User as ' . $account);
    $this->assertDeniedWithoutRows($response);

    $response = $this->get($path, $this->users[$account], ['views-argument' => [$uid]], ['X-Acting-User' => 'someone@access-ci.org']);
    $this->assertSame(403, $response->getStatusCode(), $path . ' with both as ' . $account);
  }

  /**
   * Tests that the service account can read the service displays.
   *
   * @dataProvider servicePathProvider
   */
  public function testServiceDisplayAllowedWithRole(string $path): void {
    $response = $this->get($path, $this->users['service']);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $body = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($body['data']);

    $uid = (int) $this->users['owner']->id();
    $response = $this->get($path, $this->users['service'], ['views-argument' => [$uid]]);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * Provides the service paths crossed with callers lacking the role.
   */
  public static function serviceProvider(): \Generator {
    foreach (self::servicePathProvider() as $path => [$path]) {
      foreach (['anonymous', 'plain', 'admin'] as $account) {
        yield $path . ' as ' . $account => [$path, $account];
      }
    }
  }

  /**
   * Provides the three service paths.
   */
  public static function servicePathProvider(): array {
    return [
      '/jsonapi/views/event_instance_mine/mcp_my_events' => ['/jsonapi/views/event_instance_mine/mcp_my_events'],
      '/jsonapi/views/mcp_my_affinity_groups/page_1' => ['/jsonapi/views/mcp_my_affinity_groups/page_1'],
      '/jsonapi/views/mcp_my_announcements/page_1' => ['/jsonapi/views/mcp_my_announcements/page_1'],
    ];
  }

  /**
   * Tests the exact set of surviving jsonapi_views routes and their gating.
   */
  public function testOnlyTheAllowlistedRoutesRemain(): void {
    $this->assertSame([
      'jsonapi_views.entity_series_json_feed.page_1',
      'jsonapi_views.event_instance_mine.mcp_my_events',
      'jsonapi_views.mcp_my_affinity_groups.page_1',
      'jsonapi_views.mcp_my_announcements.page_1',
    ], $this->jsonapiViewsRouteNames());

    $provider = \Drupal::service('router.route_provider');
    $gated = [];
    foreach ($this->jsonapiViewsRouteNames() as $name) {
      $role = $provider->getRouteByName($name)->getRequirement('_role');
      if ($role !== NULL) {
        $this->assertSame(self::SERVICE_ROLE, $role, $name);
        $gated[] = $name;
      }
    }
    $this->assertSame([
      'jsonapi_views.event_instance_mine.mcp_my_events',
      'jsonapi_views.mcp_my_affinity_groups.page_1',
      'jsonapi_views.mcp_my_announcements.page_1',
    ], $gated);
    $this->assertNull($provider->getRouteByName('jsonapi_views.entity_series_json_feed.page_1')->getRequirement('_role'));
  }

  /**
   * Asserts a denied response carries no rows.
   */
  protected function assertDeniedWithoutRows(Response $response): void {
    $body = json_decode((string) $response->getContent(), TRUE);
    $this->assertEmpty($body['data'] ?? [], 'A denied response carries no data rows.');
  }

}
