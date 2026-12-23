<?php

namespace Drupal\Tests\vactory_form_autosave\Kernel;

use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\vactory_form_autosave\Controller\VactoryFormAutosaveController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The draft routes of vactory_form_autosave, through the HTTP kernel.
 *
 * Requests go through routing, access checks and the controller, as the
 * script of the module sends them (Redmine #71360).
 *
 * @group vactory_form_autosave
 */
#[RunTestsInSeparateProcesses]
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
   * A visitor without an account stores nothing.
   */
  public function testAnonymousRefused(): void {
    $response = $this->update('contact_form', '{"name":"x"}');
    $this->assertSame(403, $response->getStatusCode());
    $this->assertSame(0, $this->countDrafts());
  }

  /**
   * A logged-in account stores a draft with the CSRF header of its session.
   */
  public function testAuthenticatedNeedsCsrfHeader(): void {
    $this->setCurrentUser($this->createUser(['access content']));
    $this->assertSame(403, $this->update('contact_form', '{"name":"x"}')->getStatusCode());
    $this->assertSame(403, $this->update('contact_form', '{"name":"x"}', 'not-the-session-token')->getStatusCode());
    $this->assertSame(0, $this->countDrafts());

    $response = $this->update('contact_form', '{"name":"x"}', $this->csrfToken());
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(1, $this->countDrafts());
  }

  /**
   * Only the forms of the settings, and drafts of a reasonable size.
   */
  public function testFormAndSizeChecked(): void {
    $this->setCurrentUser($this->createUser(['access content']));
    $this->assertSame(403, $this->update('any_form', '{"name":"x"}', $this->csrfToken())->getStatusCode());
    $too_large = str_repeat('x', VactoryFormAutosaveController::MAX_DATA_LENGTH + 1);
    $this->assertSame(413, $this->update('contact_form', $too_large, $this->csrfToken())->getStatusCode());
    $this->assertSame(0, $this->countDrafts());
  }

  /**
   * The answers of the update, check by check, in their order.
   *
   * Characterization before the simplification of the controller (Redmine
   * #73240): same status and body for each case.
   */
  public function testUpdateAnswers(): void {
    $this->setCurrentUser($this->createUser(['access content']));
    $answer = function (array $parameters): array {
      $session_name = $this->container->get('session_configuration')->getOptions(Request::create('/'))['name'];
      $request = Request::create('/vactory-form-autosave/update', 'POST', $parameters, [$session_name => 'session-id']);
      $request->headers->set('X-CSRF-Token', $this->csrfToken());
      $response = $this->handle($request);
      return [$response->getStatusCode(), json_decode($response->getContent(), TRUE)];
    };
    // No form id: empty answer.
    $this->assertSame([200, []], $answer(['formData' => '{}']));
    // No data, checked before the form.
    $this->assertSame([400, ['error' => 'Bad type of data param, expected string type']], $answer(['formId' => 'any_form']));
    // Data not a scalar: refused by Symfony before the controller.
    $this->assertSame(400, $answer(['formId' => 'contact_form', 'formData' => ['a']])[0]);
    // Size, checked before the form.
    $too_large = str_repeat('x', VactoryFormAutosaveController::MAX_DATA_LENGTH + 1);
    $this->assertSame([413, ['error' => 'Draft too large']], $answer(['formId' => 'any_form', 'formData' => $too_large]));
    $refused = $answer(['formId' => 'any_form', 'formData' => '{}']);
    $this->assertSame([403, ['error' => 'No autosave for this form']], $refused);
    $created = $answer(['formId' => 'contact_form', 'formData' => '{}']);
    $this->assertSame([200, ['message' => 'Draft has been successfully created']], $created);
    $this->assertSame(1, $this->countDrafts());
  }

  /**
   * Under the policy "every form but the listed ones", form ids are bounded.
   *
   * A form id is a machine name that fits the storage, and an account keeps a
   * bounded number of drafts.
   */
  public function testExcludePolicyBounded(): void {
    $this->config('vactory_form_autosave.settings')->set('policy', '1')->set('form_ids', [])->save();
    $this->setCurrentUser($this->createUser(['access content']));
    $this->assertSame(403, $this->update(str_repeat('a', 256), '{}', $this->csrfToken())->getStatusCode());
    $this->assertSame(403, $this->update('not a form id', '{}', $this->csrfToken())->getStatusCode());

    $uid = (int) $this->container->get('current_user')->id();
    $now = $this->container->get('datetime.time')->getRequestTime();
    for ($i = 1; $i < VactoryFormAutosaveController::MAX_DRAFTS; $i++) {
      $this->insertDraft($uid, $now, "form_$i");
    }
    $this->assertSame(200, $this->update('form_last', '{}', $this->csrfToken())->getStatusCode());
    $this->assertSame(429, $this->update('form_one_more', '{}', $this->csrfToken())->getStatusCode());
    // A draft the account already has is still updated.
    $this->assertSame(200, $this->update('form_1', '{"a":1}', $this->csrfToken())->getStatusCode());
    $this->assertSame(VactoryFormAutosaveController::MAX_DRAFTS, $this->countDrafts());
  }

  /**
   * The cron deletes the drafts older than the lifetime of the settings.
   */
  public function testCronPurgesExpiredDrafts(): void {
    $this->config('vactory_form_autosave.settings')->set('lifetime', '3')->save();
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->insertDraft(2, $now - 4 * 86400);
    $this->insertDraft(2, $now - 3600);

    $this->container->get('cron')->run();

    $this->assertSame([(string) ($now - 3600)], $this->createdTimes());
  }

  /**
   * The update deletes expired drafts and the drafts of visitors.
   */
  public function testUpdatePurgesDrafts(): void {
    // An empty lifetime, as the settings form used to save it.
    $this->config('vactory_form_autosave.settings')->set('lifetime', '')->save();
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->insertDraft(2, $now - 10 * 86400);
    $this->insertDraft(0, $now - 3600);
    $this->insertDraft(2, $now - 3600);

    $this->container->get('module_handler')->loadInclude('vactory_form_autosave', 'install');
    vactory_form_autosave_update_10001();

    $this->assertSame('3', $this->config('vactory_form_autosave.settings')->get('lifetime'));
    $this->assertSame([(string) ($now - 3600)], $this->createdTimes());
  }

  /**
   * The CSRF token of the session, as /session/token gives it.
   *
   * Taken before each request: the test session is not the one of the cookie,
   * so each request starts a new one, with a new token seed.
   */
  protected function csrfToken(): string {
    return $this->container->get('csrf_token')->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY);
  }

  /**
   * Stores a draft.
   */
  protected function insertDraft(int $uid, int $created, string $form_id = 'contact_form'): void {
    $this->container->get('database')->insert('vactory_form_autosave_storage')->fields([
      'uid' => $uid,
      'form_id' => $form_id,
      'session_id' => 'session-' . $uid . '-' . $created,
      'data' => '{}',
      'created' => $created,
    ])->execute();
  }

  /**
   * Creation times of the stored drafts.
   */
  protected function createdTimes(): array {
    return $this->container->get('database')
      ->query('SELECT created FROM {vactory_form_autosave_storage}')
      ->fetchCol();
  }

}
