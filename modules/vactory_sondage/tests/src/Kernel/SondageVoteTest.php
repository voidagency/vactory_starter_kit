<?php

namespace Drupal\Tests\vactory_sondage\Kernel;

use Drupal\block_content\Entity\BlockContent;
use Drupal\Component\Serialization\Json;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use Drupal\vactory_decoupled\MediaFilesManager;
use Drupal\vactory_sondage\Event\VactorySondageVoteEvent;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests a vote on a sondage, through its route (Redmine #73619).
 *
 * The sondage manager dispatched the vote event with the arguments of the
 * Symfony 4 signature (name first): every vote failed with a TypeError and
 * the route answered a 500 error.
 *
 * @group vactory_sondage
 */
#[RunTestsInSeparateProcesses]
class SondageVoteTest extends SondageKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'options',
    'datetime',
    'block',
    'block_content',
    'vactory_reminder',
    'vactory_sondage',
  ];

  /**
   * Vote events received by the listener of the test.
   *
   * @var \Drupal\vactory_sondage\Event\VactorySondageVoteEvent[]
   */
  protected array $events = [];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // The vote builds the sondage manager, which needs this service of
    // vactory_decoupled; the module itself is not installed here.
    $container->register('vacory_decoupled.media_file_manager', MediaFilesManager::class)
      ->addArgument(new Reference('file_url_generator'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $directory = $this->container->get('extension.list.module')->getPath('vactory_sondage') . '/config/install/';
    $storage = fn(string $type) => $this->container->get('entity_type.manager')->getStorage($type);
    foreach (['field_sondage_options', 'field_sondage_results'] as $field) {
      $storage('field_storage_config')
        ->createFromStorageRecord(Yaml::decode(file_get_contents($directory . 'field.storage.block_content.' . $field . '.yml')))
        ->save();
      $storage('field_config')
        ->createFromStorageRecord(Yaml::decode(file_get_contents($directory . 'field.field.block_content.vactory_sondage.' . $field . '.yml')))
        ->save();
    }
    // The anonymous user votes: the route only needs "access content".
    User::create(['uid' => 0, 'name' => ''])->save();
    Role::create(['id' => RoleInterface::ANONYMOUS_ID, 'label' => 'Anonymous'])
      ->grantPermission('access content')
      ->save();
    $this->container->get('event_dispatcher')->addListener(
      VactorySondageVoteEvent::EVENT_NAME,
      function (VactorySondageVoteEvent $event): void {
        $this->events[] = $event;
      },
    );
  }

  /**
   * A vote posted to the route is saved and dispatches the vote event.
   */
  public function testVoteThroughTheRoute(): void {
    $sondage = $this->createSondage(NULL);
    $sondage->set('field_sondage_options', [
      ['option_value' => 'yes', 'option_text' => 'Yes'],
      ['option_value' => 'no', 'option_text' => 'No'],
    ])->save();

    $request = Request::create('/api/sondage/vote/' . $sondage->id() . '/yes?_format=json', 'POST');
    $response = $this->container->get('http_kernel')->handle($request);

    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $statistics = Json::decode($response->getContent());
    $this->assertSame(1, $statistics['votes_count']);

    $results = Json::decode(BlockContent::load($sondage->id())->get('field_sondage_results')->value);
    $this->assertSame(1, $results['yes']['count']);
    $this->assertSame(['0'], array_map('strval', $results['all_votters']));

    $this->assertCount(1, $this->events);
    $this->assertSame($sondage->id(), $this->events[0]->getEntity()->id());
    $this->assertSame('0', (string) $this->events[0]->getVotter()->id());
  }

}
