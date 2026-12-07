<?php

namespace Drupal\Tests\vactory_content_inline_edit\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * Access rules of the inline edit routes, checked over HTTP.
 *
 * Redmine #72260.
 *
 * @group vactory_content_inline_edit
 */
class InlineEditAccessTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_content_inline_edit'];

  /**
   * Permission that opens the inline edit.
   */
  private const PERMISSION = 'use vactory content inline edit';

  /**
   * Permissions of an editor, without a node edit permission.
   *
   * The editorial workflow refuses the update access to a user who has no
   * transition from the state of the page.
   */
  private const EDITOR = [
    self::PERMISSION,
    'access content',
    'use editorial transition create_new_draft',
    'use editorial transition publish',
  ];

  /**
   * Read route.
   */
  private const API = '/vactory-content-inline-edit/api';

  /**
   * Write route.
   */
  private const SAVE = '/vactory-content-inline-edit/save';

  /**
   * Admin page.
   */
  private const ADMIN_PAGE = '/admin/content/inline-edit';

  /**
   * Text stored in the paragraph of the test page.
   */
  private const ORIGINAL = 'Inline edit original text';

  /**
   * Text sent by the save requests.
   */
  private const CHANGED = 'Inline edit changed text';

  /**
   * Widget of the test paragraphs.
   *
   * @var string
   */
  private string $widgetId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->widgetId = $this->createVolatileDf([
      'name' => 'Inline edit test',
      'multiple' => FALSE,
      'enabled' => TRUE,
      'fields' => [
        'title' => ['type' => 'text', 'label' => 'Title'],
      ],
    ], 'inline_edit_test');
  }

  /**
   * Without the inline edit permission, the read route is refused.
   */
  public function testReadRefusedWithoutPermission(): void {
    [$node] = $this->createPage(FALSE);

    $this->drupalGet($this->baseUrl . self::API, ['query' => ['node_id' => $node->id()]]);
    $this->assertSession()->statusCodeEquals(403);
    $this->assertSession()->responseNotContains($node->getTitle());
    $this->assertSession()->responseNotContains(self::ORIGINAL);

    $this->loginAs($this->createUser(['access content']));
    $this->drupalGet($this->baseUrl . self::API, ['query' => ['node_id' => $node->id()]]);
    $this->assertSession()->statusCodeEquals(403);
    $this->assertSession()->responseNotContains(self::ORIGINAL);
  }

  /**
   * The read route lists only the pages the user may update.
   */
  public function testReadListsOnlyEditablePages(): void {
    [$other] = $this->createPage(FALSE);
    $editor = $this->createUser([
      ...self::EDITOR,
      'edit own vactory_page content',
    ]);
    [$own] = $this->createPage(TRUE, (int) $editor->id());
    $this->loginAs($editor);

    $this->assertSame([], $this->readApi((int) $other->id()));

    $pages = $this->readApi((int) $own->id());
    $this->assertCount(1, $pages);
    $this->assertSame($own->getTitle(), $pages[0]['title']);
    $this->assertSame(self::ORIGINAL, $pages[0]['paragraphs'][0]['elements']['components'][0]['title']['value']);
  }

  /**
   * A session request without the CSRF header is refused, nothing is saved.
   */
  public function testSaveRequiresCsrfToken(): void {
    [$node, $paragraph] = $this->createPage(TRUE);
    $this->loginAs($this->createUser([], NULL, TRUE));

    $this->assertSame(403, $this->save($node, $paragraph, NULL));
    $this->assertSame(self::ORIGINAL, $this->storedText($paragraph));
  }

  /**
   * Saving needs the update access on the node, nothing is saved otherwise.
   */
  public function testSaveRefusedWithoutNodeUpdateAccess(): void {
    [$node, $paragraph] = $this->createPage(TRUE);
    $this->loginAs($this->createUser(self::EDITOR));
    $token = $this->drupalGet($this->baseUrl . '/session/token');

    $this->assertSame(403, $this->save($node, $paragraph, $token));
    $this->assertSame(self::ORIGINAL, $this->storedText($paragraph));
  }

  /**
   * The paragraph must belong to the node whose update access is checked.
   */
  public function testSaveRefusedForParagraphOfAnotherNode(): void {
    [, $foreign_paragraph] = $this->createPage(TRUE);
    $editor = $this->createUser([
      ...self::EDITOR,
      'edit own vactory_page content',
    ]);
    [$own] = $this->createPage(TRUE, (int) $editor->id());
    $this->loginAs($editor);
    $token = $this->drupalGet($this->baseUrl . '/session/token');

    $this->assertSame(403, $this->save($own, $foreign_paragraph, $token));
    $this->assertSame(self::ORIGINAL, $this->storedText($foreign_paragraph));
  }

  /**
   * An editor with the permission and the update access reads and saves.
   */
  public function testEditorReadsAndSaves(): void {
    [$node, $paragraph] = $this->createPage(FALSE);
    $this->loginAs($this->createUser([
      ...self::EDITOR,
      'edit any vactory_page content',
      'view any unpublished content',
    ]));

    $this->drupalGet($this->baseUrl . self::ADMIN_PAGE, ['query' => ['node' => $node->id()]]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains(self::ORIGINAL);

    $pages = $this->readApi((int) $node->id());
    $this->assertCount(1, $pages);
    $this->assertSame($node->getTitle(), $pages[0]['title']);

    $token = $this->drupalGet($this->baseUrl . '/session/token');
    $this->assertSame(200, $this->save($node, $paragraph, $token));
    $this->assertSame(self::CHANGED, $this->storedText($paragraph));
  }

  /**
   * Creates a page holding one inline editable paragraph.
   *
   * @return array
   *   The node and its paragraph.
   */
  private function createPage(bool $published, int $uid = 1): array {
    $paragraph = $this->createParagraph([
      'type' => 'vactory_component',
      'field_vactory_component' => [
        'widget_id' => $this->widgetId,
        'widget_data' => Json::encode([['title' => self::ORIGINAL]]),
      ],
    ]);
    $node = $this->createNode([
      'type' => 'vactory_page',
      'title' => 'Inline edit page ' . $this->randomMachineName(),
      'uid' => $uid,
      'status' => (int) $published,
      'moderation_state' => $published ? 'published' : 'draft',
      'field_vactory_paragraphs' => [
        [
          'target_id' => $paragraph->id(),
          'target_revision_id' => $paragraph->getRevisionId(),
        ],
      ],
    ]);
    return [$node, $paragraph];
  }

  /**
   * Reads the API for a node and returns the decoded pages.
   */
  private function readApi(int $nid): array {
    $this->drupalGet($this->baseUrl . self::API, ['query' => ['node_id' => $nid]]);
    $this->assertSession()->statusCodeEquals(200);
    return Json::decode($this->getSession()->getPage()->getContent());
  }

  /**
   * Sends the save request of the inline edit UI.
   *
   * @return int
   *   The response status code.
   */
  private function save(NodeInterface $node, ParagraphInterface $paragraph, ?string $token): int {
    $server = ['CONTENT_TYPE' => 'application/json'];
    if ($token !== NULL) {
      $server['HTTP_X_CSRF_TOKEN'] = $token;
    }
    $body = Json::encode([
      'nodeId' => $node->id(),
      'paragraphId' => $paragraph->id(),
      'updatedData' => ['components' => [['title' => self::CHANGED]]],
    ]);
    $this->getSession()->getDriver()->getClient()->request('POST', $this->baseUrl . self::SAVE, [], [], $server, $body);
    return (int) $this->getSession()->getStatusCode();
  }

  /**
   * Returns the text stored in the paragraph.
   */
  private function storedText(ParagraphInterface $paragraph): ?string {
    $storage = \Drupal::entityTypeManager()->getStorage('paragraph');
    $storage->resetCache([$paragraph->id()]);
    $widget = $storage->load($paragraph->id())->get('field_vactory_component')->first()->getValue();
    return Json::decode($widget['widget_data'])[0]['title'] ?? NULL;
  }

  /**
   * Logs in with a one-time login link.
   *
   * Same as drupalLogin(), which cannot be used here: on a decoupled site the
   * login form and the user page it lands on may redirect to the front, and
   * the front is not there during the tests.
   */
  private function loginAs(AccountInterface $account): void {
    $this->drupalGet(user_pass_reset_url($account) . '/login', [
      'query' => ['destination' => 'session/token'],
    ]);
    $cookie = \Drupal::service('session_configuration')->getOptions(\Drupal::request())['name'];
    $account->sessionId = $this->getSession()->getCookie($cookie);
    $this->assertTrue($this->drupalUserIsLoggedIn($account));
    $this->loggedInUser = $account;
  }

}
