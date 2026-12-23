<?php

namespace Drupal\Tests\vactory_decoupled_router\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\vactory_decoupled_router\Entity\Route;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The administration of the system routes: list and form (Redmine #71457).
 *
 * @group vactory_decoupled_router
 */
#[RunTestsInSeparateProcesses]
class SystemRouteAdminTest extends KernelTestBase {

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
    'path',
    'path_alias',
    'vactory_decoupled_router',
  ];

  /**
   * The node of the system routes.
   *
   * @var \Drupal\node\NodeInterface
   */
  protected $node;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installConfig(['system', 'node', 'filter']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->node = Node::create([
      'type' => 'page',
      'title' => 'About',
      'path' => ['alias' => '/about-us'],
    ]);
    $this->node->save();
  }

  /**
   * The status column of the list of the system routes.
   *
   * Characterization: an alias of a node, or an alias that is no Drupal path
   * (a pattern of the front), is OK; an alias of another Drupal route warns.
   *
   * @dataProvider providerListStatus
   */
  public function testListStatus(string $alias, string $expected): void {
    $route = Route::create([
      'id' => 'listed',
      'label' => 'Listed',
      'path' => '/node/' . $this->node->id(),
      'alias' => $alias,
    ]);
    $route->save();
    $row = $this->container->get('entity_type.manager')->getListBuilder('vactory_route')->buildRow($route);
    $this->assertSame('listed', $row['id']);
    $this->assertSame('Listed', $row['label']);
    $this->assertSame('/node/' . $this->node->id(), $row['path']);
    $this->assertSame($alias, $row['alias']);
    $status = (string) $row['status'];
    $this->assertStringContainsString($expected, $status);
    $this->assertStringContainsString('<svg', $status);
  }

  /**
   * Data provider for testListStatus().
   */
  public static function providerListStatus(): array {
    return [
      'alias of a node' => ['/about-us', 'title="Route seems OK"'],
      'pattern of the front' => ['/store-locator/{city}', 'title="Route seems OK"'],
      'another Drupal route' => [
        '/user/login',
        'title="Route should be entity.node.canonical and not user.login, visit the page and inspect."',
      ],
    ];
  }

  /**
   * Submits the add form of a system route.
   *
   * @return array
   *   The errors of the form, by element.
   */
  protected function submitRoute(string $path, string $alias): array {
    $form_object = $this->container->get('entity_type.manager')->getFormObject('vactory_route', 'add');
    $form_object->setEntity(Route::create());
    $form_state = (new FormState())->setValues([
      'label' => 'Submitted',
      'id' => 'submitted',
      'path' => $path,
      'alias' => $alias,
      // The save button: its submit handlers save the entity.
      'op' => 'Save',
    ]);
    $this->container->get('form_builder')->submitForm($form_object, $form_state);
    return array_map('strval', $form_state->getErrors());
  }

  /**
   * A valid system route is saved.
   */
  public function testFormSavesValidRoute(): void {
    $this->assertSame([], $this->submitRoute('/node/' . $this->node->id(), '/store-locator/{city}'));
    $route = Route::load('submitted');
    $this->assertSame('/node/' . $this->node->id(), $route->getPath());
    $this->assertSame('/store-locator/{city}', $route->getAlias());
  }

  /**
   * The form refuses a path or an alias the router cannot use.
   *
   * @dataProvider providerInvalidRoutes
   */
  public function testFormRefusesInvalidRoutes(string $path, string $alias, string $element): void {
    $path = str_replace('NID', (string) $this->node->id(), $path);
    $errors = $this->submitRoute($path, $alias);
    $this->assertArrayHasKey($element, $errors);
    $this->assertNull(Route::load('submitted'));
  }

  /**
   * Data provider for testFormRefusesInvalidRoutes().
   */
  public static function providerInvalidRoutes(): array {
    return [
      'path without leading slash' => ['node/NID', '/store', 'path'],
      'path of no route' => ['/no-such-path', '/store', 'path'],
      'alias without leading slash' => ['/node/NID', 'store', 'alias'],
      'alias with an invalid parameter' => ['/node/NID', '/store/{1city}', 'alias'],
    ];
  }

}
