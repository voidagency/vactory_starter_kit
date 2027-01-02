<?php

namespace Drupal\Tests\vactory_decoupled_router\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\vactory_decoupled_router\Entity\Route;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Status report: system routes whose target is missing or unpublished.
 *
 * Read as /admin/reports/status and drush rq read it: through the
 * requirements of the system manager, whichever hook reports the lines
 * (hook_requirements() before Drupal 11.3, hook_runtime_requirements() from
 * 11.3). Redmine #73607.
 *
 * @group vactory_decoupled_router
 */
#[RunTestsInSeparateProcesses]
class SystemRouteStatusReportTest extends KernelTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    // The status report runs the requirements of every module: the node one
    // reads the node_access table.
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'node', 'filter', 'vactory_decoupled_router']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
  }

  /**
   * Creates a system route pointing at the given path.
   *
   * @param string $id
   *   The route id.
   * @param string $path
   *   The Drupal path the route points at.
   * @param bool $status
   *   The enabled/disabled status of the route.
   */
  protected function createRoute(string $id, string $path, bool $status): void {
    Route::create([
      'id' => $id,
      'label' => $id,
      'path' => $path,
      'alias' => '/' . $id,
      'status' => $status,
    ])->save();
  }

  /**
   * Creates a node with the given publication status.
   */
  protected function createNode(string $title, bool $published): Node {
    $node = Node::create([
      'type' => 'page',
      'title' => $title,
      'status' => (int) $published,
    ]);
    $node->save();
    return $node;
  }

  /**
   * The line of the module in the status report, as an array.
   */
  protected function line(): array {
    $report = $this->container->get('system.manager')->listRequirements();
    return $report['vactory_decoupled_router_system_routes'] ?? [];
  }

  /**
   * An active route whose target does not exist is listed.
   */
  public function testActiveRouteWithMissingTargetIsListed(): void {
    $this->createRoute('account_login', '/node/9999', TRUE);
    $line = $this->line();
    $this->assertNotEmpty($line, 'A line is reported for the missing target.');
    $description = (string) $line['description'];
    $this->assertStringContainsString('account_login', $description);
    $this->assertStringContainsString('/node/9999', $description);
    $this->assertStringContainsString('does not exist', $description);
  }

  /**
   * An active route whose target exists but is unpublished is listed.
   */
  public function testActiveRouteWithUnpublishedTargetIsListed(): void {
    $node = $this->createNode('Unpublished', FALSE);
    $this->createRoute('account', '/node/' . $node->id(), TRUE);
    $line = $this->line();
    $this->assertNotEmpty($line, 'A line is reported for the unpublished target.');
    $description = (string) $line['description'];
    $this->assertStringContainsString('account', $description);
    $this->assertStringContainsString('not published', $description);
  }

  /**
   * An active route whose target is a disabled config entity is listed.
   */
  public function testActiveRouteWithDisabledConfigEntityIsListed(): void {
    NodeType::create(['type' => 'closed', 'name' => 'Closed', 'status' => FALSE])->save();
    $this->createRoute('closed_form', '/admin/structure/types/manage/closed', TRUE);
    $this->createRoute('open_form', '/admin/structure/types/manage/page', TRUE);
    $line = $this->line();
    $this->assertNotEmpty($line, 'A line is reported for the disabled config entity.');
    $description = (string) $line['description'];
    $this->assertStringContainsString('closed_form', $description);
    $this->assertStringContainsString('not published', $description);
    $this->assertStringNotContainsString('open_form', $description);
  }

  /**
   * A disabled route whose target does not exist is not listed.
   */
  public function testDisabledRouteIsNotListed(): void {
    // An active broken route keeps the line present, so the assertion is on
    // the filtering, not on the absence of the line.
    $this->createRoute('broken_active', '/node/9999', TRUE);
    $this->createRoute('disabled_route', '/node/9998', FALSE);
    $line = $this->line();
    $this->assertNotEmpty($line);
    $description = (string) $line['description'];
    $this->assertStringContainsString('broken_active', $description);
    $this->assertStringNotContainsString('disabled_route', $description);
  }

  /**
   * An active route whose target exists and is published is not listed.
   */
  public function testActiveRouteWithPublishedTargetIsNotListed(): void {
    $node = $this->createNode('Published', TRUE);
    // An active broken route keeps the line present, so the assertion is on
    // the filtering, not on the absence of the line.
    $this->createRoute('broken_active', '/node/9999', TRUE);
    $this->createRoute('healthy_route', '/node/' . $node->id(), TRUE);
    $line = $this->line();
    $this->assertNotEmpty($line);
    $description = (string) $line['description'];
    $this->assertStringContainsString('broken_active', $description);
    $this->assertStringNotContainsString('healthy_route', $description);
  }

  /**
   * Before Drupal 11.3, hook_requirements() gives the same line.
   *
   * Its severity is the constant: the RequirementSeverity enumeration does
   * not exist before Drupal 11.2, and the profile supports Drupal 10.3.
   */
  public function testLegacyHookDoesNotReadTheEnumeration(): void {
    include_once $this->root . '/core/includes/install.inc';
    $this->container->get('module_handler')->loadInclude('vactory_decoupled_router', 'install');
    $this->createRoute('broken_active', '/node/9999', TRUE);

    $lines = vactory_decoupled_router_requirements('runtime');

    $line = $lines['vactory_decoupled_router_system_routes'] ?? [];
    $this->assertNotEmpty($line, 'The legacy hook reports the line.');
    $this->assertStringContainsString('broken_active', (string) $line['description']);
    $this->assertSame(REQUIREMENT_WARNING, $line['severity']);
    $this->assertSame([], vactory_decoupled_router_requirements('install'));
  }

  /**
   * No line when every active route has a published target.
   */
  public function testNoLineWhenAllTargetsAreFine(): void {
    $node = $this->createNode('Published', TRUE);
    $this->createRoute('healthy_route', '/node/' . $node->id(), TRUE);
    $this->assertSame([], $this->line());
  }

}
