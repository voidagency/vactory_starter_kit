<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use Drupal\vactory_decoupled\Controller\DuplicateParagraphController;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The live mode paragraph endpoints refuse access with a 403.
 *
 * Their routes are open (_access: 'TRUE'): the controller checks the "edit
 * content live mode" permission. The list, the insertion and the reordering
 * caught the refusal in a generic catch and answered 400; the deletion
 * answered 400 too (Redmine #72861).
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class DuplicateParagraphAccessTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['user']);
    // The anonymous account, as on a site: the controller loads it.
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    // The module is not enabled (its dependencies are heavy): load its class.
    $this->container->get('class_loader')
      ->addPsr4('Drupal\\vactory_decoupled\\', dirname(__DIR__, 3) . '/src');
  }

  /**
   * Endpoints that throw the refusal: list, new and reorder.
   */
  public static function providerThrowingEndpoints(): array {
    return [
      'list' => ['list', 'GET', NULL],
      'new' => ['new', 'POST', '{"nid": 1, "widget_id": "vactory_test:missing"}'],
      'reorder' => ['reorder', 'POST', '{"nid": 1, "paragraphs_ids": []}'],
    ];
  }

  /**
   * Without the permission, the access refusal goes up: 403.
   *
   * @dataProvider providerThrowingEndpoints
   */
  public function testRefusalIsForbidden(string $method, string $http_method, ?string $body): void {
    $request = Request::create('/api/paragraph/' . $method, $http_method, [], [], [], [], $body);
    $controller = DuplicateParagraphController::create($this->container);
    try {
      $controller->{$method}($request);
      $this->fail('Access refused.');
    }
    catch (\Throwable $e) {
      $this->assertInstanceOf(AccessDeniedHttpException::class, $e, get_class($e) . ': ' . $e->getMessage());
      $this->assertSame(403, $e->getStatusCode());
    }
  }

  /**
   * The deletion answers JSON: same body, status 403.
   */
  public function testDeleteRefusal(): void {
    $request = Request::create('/api/paragraph/delete', 'POST', [], [], [], [], '{"nid": 1, "paragraph_id": 1}');
    $response = DuplicateParagraphController::create($this->container)->delete($request);
    $this->assertSame(403, $response->getStatusCode());
    $this->assertSame([
      'status' => FALSE,
      'message' => 'Edit content live mode permission is required.',
    ], json_decode($response->getContent(), TRUE));
  }

  /**
   * Other errors of the deletion: the exception code, or 400 without one.
   *
   * Characterization of the status chosen in the catch (Redmine #73240).
   */
  public function testDeleteErrorStatus(): void {
    // Account 1 has every permission.
    $admin = User::create(['uid' => 1, 'name' => 'admin', 'status' => 1]);
    $admin->save();
    $this->container->get('current_user')->setAccount($admin);
    $controller = DuplicateParagraphController::create($this->container);

    $request = Request::create('/api/paragraph/delete', 'POST', [], [], [], [], '{not json');
    $response = $controller->delete($request);
    $this->assertSame(400, $response->getStatusCode());
    $this->assertSame([
      'status' => FALSE,
      'message' => 'Invalid JSON payload.',
    ], json_decode($response->getContent(), TRUE));
  }

}
