<?php

declare(strict_types=1);

namespace Drupal\Tests\user_profiles\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\recurring_events\Entity\EventInstance;
use Drupal\recurring_events\Entity\EventSeries;
use Drupal\recurring_events\Entity\EventSeriesType;
use Drupal\user\Entity\User;
use Drupal\user_profiles\UserMerger;
use Psr\Log\NullLogger;

/**
 * Kernel tests for UserMerger on recurring_events content.
 *
 * @group user_profiles
 */
class UserMergerEventsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'flag',
    'options',
    'text',
    'link',
    'datetime',
    'datetime_range',
    'field_inheritance',
    'recurring_events',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('flagging');
    $this->installEntitySchema('eventseries');
    $this->installEntitySchema('eventinstance');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['user']);
    $this->config('field_inheritance.config')
      ->set('included_entities', ['eventinstance'])
      ->save();
    $this->installConfig(['recurring_events']);
    $series_type = EventSeriesType::load('default');
    $series_type->setValidateRecurringDate(FALSE);
    $series_type->save();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();

    $storage = FieldStorageConfig::create([
      'field_name' => 'field_other_authors',
      'entity_type' => 'eventseries',
      'type' => 'entity_reference',
      'cardinality' => -1,
      'settings' => ['target_type' => 'user'],
    ]);
    $storage->save();
    FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => 'default',
      'label' => 'Other authors',
    ])->save();
  }

  /**
   * Event series and instance ownership and other authors move to the user.
   */
  public function testEventSeriesAndInstancesTransfer(): void {
    $user_a = $this->createUser('user_a');
    $user_b = $this->createUser('user_b');
    $user_c = $this->createUser('user_c');

    $series = EventSeries::create([
      'title' => 'Owned series',
      'recur_type' => 'custom',
      'type' => 'default',
      'uid' => $user_a->id(),
      'field_other_authors' => [
        ['target_id' => $user_a->id()],
        ['target_id' => $user_c->id()],
      ],
    ]);
    $series->save();
    $other = EventSeries::create([
      'title' => 'Other series',
      'recur_type' => 'custom',
      'type' => 'default',
      'uid' => $user_c->id(),
    ]);
    $other->save();

    $instance = EventInstance::create([
      'eventseries_id' => $series->id(),
      'type' => 'default',
      'uid' => $user_a->id(),
      'date' => [
        'value' => '2999-01-01T10:00:00',
        'end_value' => '2999-01-01T12:00:00',
      ],
    ]);
    $instance->save();

    $merger = new UserMerger(
      $this->container->get('entity_type.manager'),
      $this->container->get('database'),
      $this->container->get('flag'),
      new NullLogger(),
      $this->container->get('entity_field.manager'),
    );

    $references = $merger->mergeUserReferences($user_a, $user_b);
    $this->assertSame(['eventseries.field_other_authors' => 1], $references);

    $series_count = new \ReflectionMethod(UserMerger::class, 'mergeEventSeries');
    $instance_count = new \ReflectionMethod(UserMerger::class, 'mergeEventInstances');
    $this->assertSame(1, $series_count->invoke($merger, $user_a, $user_b));
    $this->assertSame(1, $instance_count->invoke($merger, $user_a, $user_b));

    $manager = $this->container->get('entity_type.manager');
    $manager->getStorage('eventseries')->resetCache();
    $manager->getStorage('eventinstance')->resetCache();
    $reloaded = EventSeries::load($series->id());
    $this->assertSame((int) $user_b->id(), (int) $reloaded->getOwnerId());
    $this->assertSame(
      [(int) $user_b->id(), (int) $user_c->id()],
      array_map('intval', array_column($reloaded->get('field_other_authors')->getValue(), 'target_id'))
    );
    $this->assertSame((int) $user_c->id(), (int) EventSeries::load($other->id())->getOwnerId());
    $this->assertSame((int) $user_b->id(), (int) EventInstance::load($instance->id())->getOwnerId());
  }

  /**
   * Creates a user.
   */
  protected function createUser(string $name): User {
    $user = User::create([
      'name' => $name,
      'mail' => "$name@example.com",
      'status' => 1,
    ]);
    $user->save();
    return $user;
  }

}
