<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Render\RenderContext;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_core\SlugManager;
use Drupal\vactory_decoupled\DynamicFieldManager;
use Drupal\vactory_decoupled\EditLiveModeHelper;
use Drupal\vactory_decoupled\EventSubscriber\FinishResponseSubscriber;
use Drupal\vactory_decoupled\JsonApiClient;
use Drupal\vactory_decoupled\JsonApiGenerator;
use Drupal\vactory_decoupled\MediaFilesManager;
use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The value saved by the contributor wins over the defaults of the template.
 *
 * A page with a dynamic_views field saved with a limit of 2, from a template
 * whose default limit is 6, showed 6 items, rendered by Drupal and in the
 * answer read by the front. A json_api_collection field saved with
 * "page[limit]=2", from a template with "page[limit]=6", showed 6 items
 * rendered by Drupal, 2 in the answer read by the front (Redmine #73181).
 *
 * Rendered by Drupal: the formatter of the field of the node. Answer read by
 * the front: DynamicFieldManager::process() on the value of the field, as the
 * JSON:API enhancer of the field does for JSON:API and the router.
 * vactory_decoupled is not installed (its dependencies are heavy): the
 * services of the collection are declared here as in its services.yml.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class TemplateDefaultsRenderTest extends KernelTestBase {

  use DeclaredDependenciesTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    if (!$container->hasDefinition('jsonapi.resource_type.repository')) {
      return;
    }
    $container->register('vactory_decoupled.jsonapi.client', JsonApiClient::class)
      ->setArguments([
        new Reference('http_kernel'),
        new Reference('jsonapi.resource_type.repository'),
        new Reference('session'),
        new Reference('request_stack'),
        new Reference('current_route_match'),
        new Reference('logger.factory'),
      ]);
    $container->register('vactory_decoupled.jsonapi.generator', JsonApiGenerator::class)
      ->setArguments([
        new Reference('vactory_decoupled.jsonapi.client'),
        new Reference('entity_type.manager'),
        new Reference('entity.repository'),
        new Reference('token'),
        new Reference('module_handler'),
        new Reference('current_route_match'),
      ]);
    // Gives the cacheability of the sub-request to the client.
    $container->register('vactory_decoupled.finish_response_subscriber', FinishResponseSubscriber::class)
      ->setArguments([
        new Reference('language_manager'),
        new Reference('config.factory'),
        new Reference('page_cache_request_policy'),
        new Reference('page_cache_response_policy'),
        new Reference('cache_contexts_manager'),
        FALSE,
      ])
      ->addTag('event_subscriber');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    $this->installWithDependencies([
      'node',
      'serialization',
      'jsonapi',
      'vactory_dynamic_field',
      'vactory_decoupled_template_defaults_test',
    ]);
    $this->container->get('router.builder')->rebuild();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_df',
      'entity_type' => 'node',
      'type' => 'field_wysiwyg_dynamic',
    ])->save();
    FieldConfig::create(['field_name' => 'field_df', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'DF'])->save();
    // The first account is the super user: not used.
    $this->createUser();
    $this->setUpCurrentUser([], ['access content', 'access user profiles']);
    // 8 published pages and 8 accounts or more, for a limit of 2 or 6.
    for ($i = 1; $i <= 8; $i++) {
      Node::create(['type' => 'page', 'title' => 'Page ' . $i, 'status' => 1])->save();
      $this->createUser([], 'account' . $i);
    }
  }

  /**
   * A view: the limit saved by the contributor, by Drupal and for the front.
   */
  public function testDynamicViewsSavedLimit(): void {
    $node = $this->page('vactory_decoupled_template_defaults_test:views', [
      'views' => [
        'views_id' => 'content_recent',
        'views_display_id' => 'block_1',
        'limit' => '2',
        'args' => '',
        'entity_queue' => '',
        'fields' => ['id' => 'id', 'title' => 'title'],
      ],
    ]);
    $this->assertSame(2, substr_count($this->renderByDrupal($node), 'class="tdt-views"'));
    $this->assertCount(2, $this->frontAnswer($node)['components'][0]['views']['data']['nodes']);
  }

  /**
   * A view with a limit left empty: the limit of the template.
   */
  public function testDynamicViewsEmptyLimit(): void {
    $node = $this->page('vactory_decoupled_template_defaults_test:views', [
      'views' => [
        'views_id' => 'content_recent',
        'views_display_id' => 'block_1',
        'limit' => '',
        'fields' => ['id' => 'id', 'title' => 'title'],
      ],
    ]);
    $this->assertSame(6, substr_count($this->renderByDrupal($node), 'class="tdt-views"'));
    $this->assertCount(6, $this->frontAnswer($node)['components'][0]['views']['data']['nodes']);
  }

  /**
   * A collection: the filters saved by the contributor, by Drupal and front.
   */
  public function testJsonApiCollectionSavedFilters(): void {
    $node = $this->page('vactory_decoupled_template_defaults_test:collection', [
      'collection' => [
        'id' => 'saved_users',
        'resource' => 'user--user',
        'filters' => ['fields[user--user]=name', 'page[limit]=2'],
      ],
    ]);
    $this->assertSame(2, substr_count($this->renderByDrupal($node), 'class="tdt-collection"'));
    $this->assertCount(2, $this->frontAnswer($node)['components'][0]['collection']['data']['data']);
  }

  /**
   * A page with one component of a template.
   */
  protected function page(string $widget_id, array $component): NodeInterface {
    $node = Node::create([
      'type' => 'page',
      'title' => 'Page with a list',
      'field_df' => [
        'widget_id' => $widget_id,
        'widget_data' => json_encode([['_weight' => 1] + $component]),
      ],
    ]);
    $node->save();
    return $node;
  }

  /**
   * The field rendered by Drupal.
   */
  protected function renderByDrupal(NodeInterface $node): string {
    $build = $node->get('field_df')->view(['type' => 'field_wysiwyg_dynamic_formatter']);
    $renderer = $this->container->get('renderer');
    return (string) $renderer->executeInRenderContext(new RenderContext(), static fn() => $renderer->render($build));
  }

  /**
   * The content of the field in the answer read by the front.
   */
  protected function frontAnswer(NodeInterface $node): array {
    $manager = new DynamicFieldManager(
      $this->container->get('entity_type.manager'),
      $this->container->get('vactory_dynamic_field.vactory_provider_manager'),
      $this->createMock(MediaFilesManager::class),
      $this->container->get('entity.repository'),
      $this->container->get('vactory_decoupled.jsonapi.generator'),
      $this->createMock(SlugManager::class),
      $this->container->get('module_handler'),
      $this->container->get('language_manager'),
      $this->container->get('vactory.views.to_api'),
      $this->container->get('config.factory'),
      $this->container->get('token'),
      $this->createMock(Client::class),
      $this->createMock(EditLiveModeHelper::class),
    );
    $result = $manager->process($node->get('field_df')->first()->getValue());
    return json_decode($result['data']['widget_data'], TRUE);
  }

}
