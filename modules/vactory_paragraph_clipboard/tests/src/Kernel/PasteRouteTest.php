<?php

namespace Drupal\Tests\vactory_paragraph_clipboard\Kernel;

use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The paste route of vactory_paragraph_clipboard, through the HTTP kernel.
 *
 * Requests go through routing, access checks and the controller, as the
 * script of the module sends them (Redmine #71359).
 *
 * @group vactory_paragraph_clipboard
 */
#[RunTestsInSeparateProcesses]
class PasteRouteTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'text',
    'filter',
    'node',
    'entity_reference_revisions',
    'paragraphs',
    'workflows',
    'content_moderation',
    'vactory_paragraph_clipboard',
    'vactory_paragraph_clipboard_test',
  ];

  /**
   * The node that holds the copied paragraph.
   */
  protected NodeInterface $source;

  /**
   * The node the paragraph is pasted into.
   */
  protected NodeInterface $target;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'node', 'filter', 'content_moderation']);
    $this->container->get('node.grant_storage')->writeDefault();

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    ParagraphsType::create(['id' => 'text', 'label' => 'Text'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_vactory_paragraphs',
      'entity_type' => 'node',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_vactory_paragraphs',
      'entity_type' => 'node',
      'bundle' => 'page',
      'label' => 'Paragraphs',
    ])->save();

    // The first account is the super user: not used.
    $this->createUser();
    $owner = $this->createUser();
    $paragraph = Paragraph::create(['type' => 'text']);
    $paragraph->save();
    $this->source = Node::create([
      'type' => 'page',
      'title' => 'Source',
      'uid' => $owner->id(),
      'status' => 1,
      'field_vactory_paragraphs' => [$paragraph],
    ]);
    $this->source->save();
    $this->target = Node::create([
      'type' => 'page',
      'title' => 'Target',
      'uid' => $owner->id(),
      'status' => 1,
    ]);
    $this->target->save();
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
   * A paste as the script sends it, from a browser session.
   */
  protected function paste(int|string $paragraph_id, int|string $node_id, ?string $csrf = NULL): Response {
    $session_name = $this->container->get('session_configuration')->getOptions(Request::create('/'))['name'];
    $request = Request::create('/ajax/paragraph-clipboard/paste', 'POST', [], [$session_name => 'session-id'], [], [
      'CONTENT_TYPE' => 'application/json',
    ], json_encode(['paragraph_id' => $paragraph_id, 'node_id' => $node_id]));
    if ($csrf !== NULL) {
      $request->headers->set('X-CSRF-Token', $csrf);
    }
    return $this->handle($request);
  }

  /**
   * The target node as stored, default revision.
   */
  protected function reloadTarget(): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    return $storage->load($this->target->id());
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
   * The id of the copied paragraph.
   */
  protected function copied(): string {
    return $this->source->get('field_vactory_paragraphs')->target_id;
  }

  /**
   * An editor: may paste, read the site and edit pages.
   */
  protected function editor(array $more = []): void {
    $this->setCurrentUser($this->createUser(array_merge([
      'access content',
      'edit paragraph content',
      'edit any page content',
    ], $more)));
  }

  /**
   * The CSRF header of the session is required; the paste makes a revision.
   */
  public function testCsrfHeaderRequired(): void {
    $this->setCurrentUser($this->createUser([], NULL, TRUE));
    $revision = $this->target->getRevisionId();

    $this->assertSame(403, $this->paste($this->copied(), $this->target->id())->getStatusCode());
    $this->assertSame(403, $this->paste($this->copied(), $this->target->id(), 'not-the-session-token')->getStatusCode());
    $this->assertCount(0, $this->reloadTarget()->get('field_vactory_paragraphs'));

    $response = $this->paste($this->copied(), $this->target->id(), $this->csrfToken());
    $this->assertSame(200, $response->getStatusCode());
    $target = $this->reloadTarget();
    $this->assertCount(1, $target->get('field_vactory_paragraphs'));
    // The pasted copy is a new paragraph, attached to the target node.
    $pasted = $target->get('field_vactory_paragraphs')->entity;
    $this->assertSame((string) json_decode((string) $response->getContent(), TRUE)['paragraph_id'], (string) $pasted->id());
    $this->assertNotEquals($this->copied(), $pasted->id());
    $this->assertSame($this->target->id(), $pasted->getParentEntity()->id());
    $this->assertNotSame($revision, $target->getRevisionId());
    $this->assertSame('Paragraph pasted from the clipboard.', $target->getRevisionLogMessage());
  }

  /**
   * The permission is declared: an editor role can be given it.
   */
  public function testPermissionDeclared(): void {
    $permissions = $this->container->get('user.permissions')->getPermissions();
    $this->assertArrayHasKey('edit paragraph content', $permissions);
    // The name some projects declared by a patch gives the same right.
    $this->assertArrayHasKey('use paragraph clipboard', $permissions);
    $this->setCurrentUser($this->createUser([
      'access content',
      'use paragraph clipboard',
      'edit any page content',
    ]));
    $this->assertSame(200, $this->paste($this->copied(), $this->target->id(), $this->csrfToken())->getStatusCode());
  }

  /**
   * Pasting asks for the right to update the target node.
   */
  public function testTargetUpdateAccess(): void {
    $this->setCurrentUser($this->createUser(['access content', 'edit paragraph content']));
    $this->assertSame(403, $this->paste($this->copied(), $this->target->id(), $this->csrfToken())->getStatusCode());
    $this->assertCount(0, $this->reloadTarget()->get('field_vactory_paragraphs'));

    $this->editor();
    $this->assertSame(200, $this->paste($this->copied(), $this->target->id(), $this->csrfToken())->getStatusCode());
    $this->assertCount(1, $this->reloadTarget()->get('field_vactory_paragraphs'));
  }

  /**
   * Pasting asks for the right to view the copied paragraph.
   */
  public function testSourceViewAccess(): void {
    $this->source->setUnpublished()->save();
    $this->editor();
    $this->assertSame(403, $this->paste($this->copied(), $this->target->id(), $this->csrfToken())->getStatusCode());
    $this->assertCount(0, $this->reloadTarget()->get('field_vactory_paragraphs'));

    $this->editor(['bypass node access']);
    $this->assertSame(200, $this->paste($this->copied(), $this->target->id(), $this->csrfToken())->getStatusCode());
  }

  /**
   * Under content moderation, the paste is a new draft.
   *
   * The published version stays as it is; an account that may not create a
   * draft cannot paste.
   */
  public function testModeratedNodeGetsDraft(): void {
    $workflow = $this->createEditorialWorkflow();
    $workflow->getTypePlugin()->addEntityTypeAndBundle('node', 'page');
    $workflow->save();

    $this->editor();
    $this->assertSame(403, $this->paste($this->copied(), $this->target->id(), $this->csrfToken())->getStatusCode());

    $this->editor(['use editorial transition create_new_draft']);
    $this->assertSame(200, $this->paste($this->copied(), $this->target->id(), $this->csrfToken())->getStatusCode());

    $default = $this->reloadTarget();
    $this->assertTrue($default->isPublished());
    $this->assertCount(0, $default->get('field_vactory_paragraphs'));
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $latest = $storage->loadRevision($storage->getLatestRevisionId($this->target->id()));
    $this->assertSame('draft', $latest->get('moderation_state')->value);
    $this->assertCount(1, $latest->get('field_vactory_paragraphs'));

    // A second paste goes into the same draft line.
    $this->assertSame(200, $this->paste($this->copied(), $this->target->id(), $this->csrfToken())->getStatusCode());
    $latest = $storage->loadRevision($storage->getLatestRevisionId($this->target->id()));
    $this->assertCount(2, $latest->get('field_vactory_paragraphs'));
    $this->assertCount(0, $this->reloadTarget()->get('field_vactory_paragraphs'));
  }

  /**
   * A node that cannot be saved leaves no orphan copy.
   */
  public function testFailedSaveLeavesNoParagraph(): void {
    $this->editor();
    $before = $this->countParagraphs();
    // The node save fails after the paragraph would have been saved.
    $this->container->get('state')->set('vactory_paragraph_clipboard_test.fail_node_save', TRUE);
    $this->assertSame(500, $this->paste($this->copied(), $this->target->id(), $this->csrfToken())->getStatusCode());
    $this->assertSame($before, $this->countParagraphs());
  }

  /**
   * Number of stored paragraphs.
   */
  protected function countParagraphs(): int {
    return (int) $this->container->get('entity_type.manager')->getStorage('paragraph')->getQuery()->accessCheck(FALSE)->count()->execute();
  }

  /**
   * Missing or malformed data.
   */
  public function testBadRequests(): void {
    $this->editor();
    $this->assertSame(404, $this->paste(4242, $this->target->id(), $this->csrfToken())->getStatusCode());
    $this->assertSame(404, $this->paste($this->copied(), 4242, $this->csrfToken())->getStatusCode());
    $this->assertSame(400, $this->paste('', $this->target->id(), $this->csrfToken())->getStatusCode());
  }

}
