<?php

namespace Drupal\access_affinitygroup\Plugin\QueueWorker;

use Drupal\access_affinitygroup\Service\CcContactSync;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Moves a user's Constant Contact contact to their new email address.
 *
 * Items are queued when a user's email changes. See CcContactSync. Until
 * CcContactSync::APPLY_STATE is switched on, each item is only reported.
 */
#[QueueWorker(
  id: CcContactSync::QUEUE,
  title: new TranslatableMarkup('Constant Contact email sync'),
  cron: ['time' => 30],
)]
final class CcContactSyncWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * Seconds to wait before trying an item again.
   */
  const RETRY_DELAY = 900;

  /**
   * Seconds after which an item that keeps failing is dropped.
   */
  const GIVE_UP_AFTER = 86400;

  /**
   * Constructs the worker.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin id.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\access_affinitygroup\Service\CcContactSync $sync
   *   The sync service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger factory.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected CcContactSync $sync,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TimeInterface $time,
    protected LoggerChannelFactoryInterface $loggerFactory,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin id.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): self {
    return new self(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('access_affinitygroup.cc_contact_sync'),
      $container->get('entity_type.manager'),
      $container->get('datetime.time'),
      $container->get('logger.factory'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $uid = (int) ($data['uid'] ?? 0);
    /** @var \Drupal\user\UserInterface|null $user */
    $user = $uid ? $this->entityTypeManager->getStorage('user')->load($uid) : NULL;
    if (!$user) {
      return;
    }
    if (!$this->sync->writesEnabled()) {
      // Report-only mode: say what would happen and change nothing.
      foreach ($this->sync->sync($user, TRUE) as $account => $result) {
        $this->loggerFactory->get('access_affinitygroup')->notice('Constant Contact email sync is report-only: user @uid (@account) would be "@result". Nothing was changed.', [
          '@uid' => $uid,
          '@account' => $account,
          '@result' => $result,
        ]);
      }
      return;
    }
    $before = $user->get('field_constant_contact_id')->value;
    $results = $this->sync->sync($user);
    if ($user->get('field_constant_contact_id')->value !== $before) {
      $user->save();
    }
    if (!in_array(CcContactSync::RETRY, $results, TRUE)) {
      return;
    }
    $queued = (int) ($data['queued'] ?? 0);
    if ($queued && $this->time->getCurrentTime() - $queued > self::GIVE_UP_AFTER) {
      $this->loggerFactory->get('access_affinitygroup')->error('Constant Contact email sync given up for user @uid after a day of failures. Group email is not following their address change.', [
        '@uid' => $uid,
      ]);
      return;
    }
    throw new DelayedRequeueException(self::RETRY_DELAY, "Constant Contact email sync for user $uid will be retried.");
  }

}
