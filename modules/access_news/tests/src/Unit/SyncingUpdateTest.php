<?php

declare(strict_types=1);

namespace Drupal\Tests\access_news\Unit;

use Drupal\Core\Field\FieldItemListInterface;
use Drupal\node\NodeInterface;
use Drupal\Tests\UnitTestCase;

/**
 * Tests that syncing saves never reach the Affinity Group email broadcast.
 *
 * @group access_news
 */
class SyncingUpdateTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 3) . '/access_news.module';
  }

  /**
   * Builds a published news item that expects the broadcast to read it or not.
   *
   * The access_news_affinity_group_broadcast() function starts by calling
   * getFields(), so that call shows whether the hook reached it. The share
   * field is empty, so the broadcast itself stops there.
   */
  protected function newsItem(bool $syncing, int $broadcast_calls): NodeInterface {
    $share = $this->createMock(FieldItemListInterface::class);
    $share->method('getValue')->willReturn([]);
    $node = $this->createMock(NodeInterface::class);
    $node->method('bundle')->willReturn('access_news');
    $node->method('isPublished')->willReturn(TRUE);
    $node->method('isSyncing')->willReturn($syncing);
    $node->expects($this->exactly($broadcast_calls))
      ->method('getFields')
      ->willReturn(['field_choose_where_to_share_this' => $share]);
    return $node;
  }

  /**
   * Control: an ordinary save of a published item reaches the broadcast.
   */
  public function testOrdinarySaveReachesBroadcast(): void {
    access_news_entity_update($this->newsItem(FALSE, 1));
  }

  /**
   * A syncing save of a published item does not.
   */
  public function testSyncingSaveSkipsBroadcast(): void {
    access_news_entity_update($this->newsItem(TRUE, 0));
  }

}
