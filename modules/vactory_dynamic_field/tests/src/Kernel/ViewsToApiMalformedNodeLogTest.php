<?php

namespace Drupal\Tests\vactory_dynamic_field\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityMalformedException;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\views\Entity\View;
use Drupal\vactory_dynamic_field\ViewsToApi;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;

/**
 * A node of the view that cannot be normalized is left out, and logged.
 *
 * ViewsToApi::normalize() caught the EntityMalformedException of a node and
 * dropped it without a trace. The node is still left out of the answer; the
 * channel vactory_dynamic_field now says which one and why (Redmine #73240).
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class ViewsToApiMalformedNodeLogTest extends KernelTestBase implements LoggerInterface {

  use RfcLoggerTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'taxonomy',
    'views',
    'vactory_dynamic_field',
  ];

  /**
   * Messages of the vactory_dynamic_field channel.
   *
   * @var string[]
   */
  private array $logged = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'node', 'filter']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    View::create([
      'id' => 'vdf_malformed',
      'label' => 'Malformed',
      'base_table' => 'node_field_data',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_title' => 'Default',
          'position' => 0,
          'display_options' => [
            'access' => ['type' => 'none'],
            'sorts' => [
              'nid' => [
                'id' => 'nid',
                'table' => 'node_field_data',
                'field' => 'nid',
                'order' => 'ASC',
                'plugin_id' => 'standard',
              ],
            ],
          ],
        ],
      ],
    ])->save();
    $this->container->get('logger.factory')->addLogger($this);
  }

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // Read by the exposed terms; vactory_core, heavy, is not enabled.
    $container->register('vactory_core.slug_manager', \stdClass::class);
  }

  /**
   * {@inheritdoc}
   */
  public function log($level, string|\Stringable $message, array $context = []): void {
    if (($context['channel'] ?? '') === 'vactory_dynamic_field') {
      $this->logged[] = strtr((string) $message, array_map('strval', array_filter($context, 'is_scalar')));
    }
  }

  /**
   * The malformed node is left out of the answer and logged.
   */
  public function testMalformedNodeIsLogged(): void {
    $kept = Node::create(['type' => 'page', 'title' => 'Kept']);
    $kept->save();
    $malformed = Node::create(['type' => 'page', 'title' => 'Malformed']);
    $malformed->save();

    // The node normalizer throws for the second node, as toUrl() does for a
    // node without an id.
    $views_to_api = new class($malformed->id()) extends ViewsToApi {

      /**
       * {@inheritdoc}
       */
      public function __construct(private int|string $malformedId) {
        parent::__construct();
      }

      /**
       * {@inheritdoc}
       */
      public function normalizeNode(NodeInterface $node, array $config = []) {
        if ($node->id() == $this->malformedId) {
          throw new EntityMalformedException('The "node" entity cannot have a URI as it does not have an ID');
        }
        return ['id' => $node->id()];
      }

    };

    $result = $views_to_api->normalize([
      'views_id' => 'vdf_malformed',
      'views_display_id' => 'default',
    ]);

    // The answer is unchanged: the malformed node is left out.
    $this->assertSame([['id' => $kept->id()]], $result['nodes']);
    $this->assertSame([
      'Node ' . $malformed->id() . ' left out of the view vdf_malformed (display default): The "node" entity cannot have a URI as it does not have an ID',
    ], $this->logged);
  }

}
