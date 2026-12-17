<?php

declare(strict_types=1);

namespace Drupal\access_misc\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Limits the jsonapi_views routes to an allowlist (D8-3183).
 *
 * The jsonapi_views module publishes every view display at
 * /jsonapi/views/{view}/{display}, with only the display's own access setting
 * applied. Page route checks and page-supplied arguments are skipped, so a new
 * view is public there unless someone remembers to opt it out. Removing every
 * route that is not listed here means new displays are closed by default.
 */
final class JsonApiViewsRouteSubscriber extends RouteSubscriberBase {

  /**
   * The prefix of every route name built by jsonapi_views.
   */
  private const ROUTE_PREFIX = 'jsonapi_views.';

  /**
   * Displays anyone may read.
   */
  private const PUBLIC_ROUTES = [
    // Open OnDemand event series, polled by an external Drupal site.
    'jsonapi_views.entity_series_json_feed.page_1',
  ];

  /**
   * Displays only the ACCESS MCP service account may read.
   *
   * These return the data of whichever user is named in the X-Acting-User
   * header or the views-argument parameter, so the caller must be trusted.
   */
  private const SERVICE_ROUTES = [
    'jsonapi_views.event_instance_mine.mcp_my_events',
    'jsonapi_views.mcp_my_affinity_groups.page_1',
    'jsonapi_views.mcp_my_announcements.page_1',
  ];

  /**
   * The role held by the ACCESS MCP service account.
   */
  private const SERVICE_ROLE = 'mcp_service';

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    foreach ($collection->all() as $name => $route) {
      if (!str_starts_with($name, self::ROUTE_PREFIX)) {
        continue;
      }
      if (in_array($name, self::SERVICE_ROUTES, TRUE)) {
        $route->setRequirement('_role', self::SERVICE_ROLE);
      }
      elseif (!in_array($name, self::PUBLIC_ROUTES, TRUE)) {
        $collection->remove($name);
      }
    }
  }

}
