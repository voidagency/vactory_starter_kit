<?php

namespace Drupal\Tests\vactory_paragraph_clipboard\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The paste route of vactory_paragraph_clipboard, through the HTTP kernel.
 *
 * Requests go through routing, access checks and the controller, as the
 * script of the module sends them (Redmine #71359).
 *
 * @group vactory_paragraph_clipboard
 */
class PasteRouteTest extends KernelTestBase {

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
    'vactory_paragraph_clipboard',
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
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'node', 'filter']);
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
   * An administrator pastes without CSRF header, into the default revision.
   *
   * Behaviour before #71359: no CSRF token, no new revision.
   */
  public function testAdministratorPastesWithoutCsrfHeader(): void {
    $this->setCurrentUser($this->createUser([], NULL, TRUE));
    $revision = $this->target->getRevisionId();
    $paragraph = $this->source->get('field_vactory_paragraphs')->target_id;

    $response = $this->paste($paragraph, $this->target->id());

    $this->assertSame(200, $response->getStatusCode());
    $target = $this->reloadTarget();
    $this->assertCount(1, $target->get('field_vactory_paragraphs'));
    $this->assertSame($revision, $target->getRevisionId());
  }

}
