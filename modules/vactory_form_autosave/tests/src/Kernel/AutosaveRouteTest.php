<?php

namespace Drupal\Tests\vactory_form_autosave\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The draft routes of vactory_form_autosave, through the HTTP kernel.
 *
 * Requests go through routing, access checks and the controller, as the
 * script of the module sends them (Redmine #71360).
 *
 * @group vactory_form_autosave
 */
class AutosaveRouteTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'vactory_form_autosave'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->installSchema('vactory_form_autosave', ['vactory_form_autosave_storage']);
    $this->installConfig(['system', 'user', 'vactory_form_autosave']);
    // Visitors read the site, as on every site of the fleet.
    $this->grantPermissions(Role::load(RoleInterface::ANONYMOUS_ID), ['access content']);
    // Autosave on one form, for every role.
    $this->config('vactory_form_autosave.settings')
      ->set('policy', '0')
      ->set('form_ids', ['contact_form'])
      ->save();
    // The first account is the super user: not used.
    $this->createUser();
  }

  /**
   * Handles a request the way the site does.
   */
  protected function handle(Request $request): Response {
    // An error page is built by a sub-request, which leaves a GET context on
    // the router: the next request of the same process would then get a 405.
    $this->container->get('router.no_access_checks')->setContext($this->container->get('router.request_context'));
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * A draft update as the script sends it, with a session cookie.
   */
  protected function update(string $form_id, string $data, ?string $csrf = NULL): Response {
    $session_name = $this->container->get('session_configuration')->getOptions(Request::create('/'))['name'];
    $request = Request::create('/vactory-form-autosave/update', 'POST', [
      'formId' => $form_id,
      'formData' => $data,
    ], [$session_name => 'session-id']);
    if ($csrf !== NULL) {
      $request->headers->set('X-CSRF-Token', $csrf);
    }
    return $this->handle($request);
  }

  /**
   * Counts the stored drafts.
   */
  protected function countDrafts(): int {
    return (int) $this->container->get('database')
      ->query('SELECT COUNT(*) FROM {vactory_form_autosave_storage}')
      ->fetchField();
  }

  /**
   * A visitor without an account stores a draft (behaviour before #71360).
   */
  public function testAnonymousStoresDraft(): void {
    $response = $this->update('contact_form', '{"name":"x"}');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(1, $this->countDrafts());
  }

  /**
   * A logged-in account stores a draft without CSRF header (before #71360).
   */
  public function testAuthenticatedWithoutCsrfHeaderStoresDraft(): void {
    $this->setCurrentUser($this->createUser(['access content']));
    $response = $this->update('contact_form', '{"name":"x"}');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(1, $this->countDrafts());
  }

}
