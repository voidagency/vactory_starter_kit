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
   * Formatted text stored in the paragraph of the test page.
   */
  private const ORIGINAL_BODY = '<p>Inline edit original body</p>';

  /**
   * Formatted text sent by the save requests.
   */
  private const CHANGED_BODY = '<p>Inline edit changed body</p>';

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
        'body' => ['type' => 'text_format', 'label' => 'Body'],
        'picture' => ['type' => 'image', 'label' => 'Picture'],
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
   * Pages the user may not update do not take places in the listing.
   */
  public function testReadPaginatesEditablePages(): void {
    $editor = $this->createUser([
      ...self::EDITOR,
      'edit own vactory_page content',
    ]);
    [$own] = $this->createPage(TRUE, (int) $editor->id());
    // More pages than a listing page holds, created after the editor's own.
    for ($i = 0; $i < 11; $i++) {
      $this->createPage(TRUE);
    }
    $this->loginAs($editor);

    $this->drupalGet($this->baseUrl . self::API);
    $this->assertSession()->statusCodeEquals(200);
    $pages = Json::decode($this->getSession()->getPage()->getContent());
    $this->assertSame([(string) $own->id()], array_map('strval', array_column($pages, 'nodeId')));

    $this->drupalGet($this->baseUrl . self::API, ['query' => ['page' => 2]]);
    $this->assertSame([], Json::decode($this->getSession()->getPage()->getContent()));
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
      'use text format full_html',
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

    $this->assertSame(200, $this->save($node, $paragraph, $token, $this->bodyUpdate('full_html')));
    $body = $this->storedComponent($paragraph)['body'];
    $this->assertSame(['value' => self::CHANGED_BODY, 'format' => 'full_html'], $body);
  }

  /**
   * A formatted text is saved only by a user allowed to use its format.
   */
  public function testSaveRefusedForTextFormatNotAllowed(): void {
    [$node, $paragraph] = $this->createPage(TRUE);
    $this->loginAs($this->createUser([
      ...self::EDITOR,
      'edit any vactory_page content',
      'use text format basic_html',
    ]));
    $token = $this->drupalGet($this->baseUrl . '/session/token');
    $before = $this->storedComponent($paragraph);

    // The stored format is kept, whatever format the request names.
    $this->assertSame(403, $this->save($node, $paragraph, $token, $this->bodyUpdate('full_html')));
    $this->assertSame(403, $this->save($node, $paragraph, $token, $this->bodyUpdate('basic_html')));
    $this->assertSame($before, $this->storedComponent($paragraph));
  }

  /**
   * Only the fields of the component are saved.
   */
  public function testSaveRefusedForUnknownField(): void {
    [$node, $paragraph] = $this->createPage(TRUE);
    $this->loginAs($this->createUser([
      ...self::EDITOR,
      'edit any vactory_page content',
    ]));
    $token = $this->drupalGet($this->baseUrl . '/session/token');
    $before = $this->storedComponent($paragraph);

    $this->assertSame(400, $this->save($node, $paragraph, $token, [
      'components' => [['title' => self::CHANGED, 'not_a_field' => 'x']],
    ]));
    $this->assertSame(400, $this->save($node, $paragraph, $token, [
      'extra_fields' => ['not_a_field' => 'x'],
    ]));
    $this->assertSame($before, $this->storedComponent($paragraph));
  }

  /**
   * A media field takes only media the user may view, in the widget shape.
   */
  public function testSaveRefusedForMediaNotAllowed(): void {
    [$node, $paragraph] = $this->createPage(TRUE);
    $this->loginAs($this->createUser([
      ...self::EDITOR,
      'edit any vactory_page content',
    ]));
    $token = $this->drupalGet($this->baseUrl . '/session/token');
    $before = $this->storedComponent($paragraph);
    $hidden = $this->createImageMedia(FALSE);
    $visible = $this->createImageMedia(TRUE);

    $this->assertSame(403, $this->save($node, $paragraph, $token, $this->pictureUpdate($hidden->id())));
    $this->assertSame(400, $this->save($node, $paragraph, $token, $this->pictureUpdate('x', 'not-a-media')));
    $this->assertSame(400, $this->save($node, $paragraph, $token, $this->pictureUpdate(PHP_INT_MAX)));
    $this->assertSame($before, $this->storedComponent($paragraph));

    $this->assertSame(200, $this->save($node, $paragraph, $token, $this->pictureUpdate($visible->id())));
    $picture = reset($this->storedComponent($paragraph)['picture']);
    $this->assertEquals($visible->id(), $picture['selection'][0]['target_id']);
  }

  /**
   * An optional media field left empty does not block the save.
   *
   * The inline edit form sends an empty selection ("target_id": "") for an
   * optional media field with no media, as for the mobile image of a banner.
   */
  public function testSaveAcceptsEmptyMediaSelection(): void {
    [$node, $paragraph] = $this->createPage(TRUE);
    $this->loginAs($this->createUser([
      ...self::EDITOR,
      'edit any vactory_page content',
    ]));
    $token = $this->drupalGet($this->baseUrl . '/session/token');

    $this->assertSame(200, $this->save($node, $paragraph, $token, $this->pictureUpdate('')));
    $this->assertSame(400, $this->save($node, $paragraph, $token, ['components' => [['picture' => [(string) time() => ['selection' => ['not-an-item']]]]]]));
  }

  /**
   * Creates an image media.
   */
  private function createImageMedia(bool $published) {
    $name = 'inline_edit_' . strtolower($this->randomMachineName()) . '.jpg';
    $file = $this->createFile([
      'uri' => 'public://' . $name,
      'filename' => $name,
      'type' => 'image',
    ]);
    return $this->createMedia([
      'bundle' => 'image',
      'name' => $name,
      'uid' => 1,
      'status' => (int) $published,
      'field_media_image' => ['target_id' => $file->id()],
    ]);
  }

  /**
   * Returns a save request body that changes the media field.
   */
  private function pictureUpdate(mixed $mid, string $key = 'selection'): array {
    $value = [(string) time() => [$key => [['target_id' => $mid]]]];
    return ['components' => [['picture' => $value]]];
  }

  /**
   * Returns a save request body that changes the formatted text.
   */
  private function bodyUpdate(string $format): array {
    return [
      'components' => [
        ['body' => ['value' => self::CHANGED_BODY, 'format' => $format]],
      ],
    ];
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
        'widget_data' => Json::encode([
          [
            'title' => self::ORIGINAL,
            'body' => ['value' => self::ORIGINAL_BODY, 'format' => 'full_html'],
          ],
        ]),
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
  private function save(NodeInterface $node, ParagraphInterface $paragraph, ?string $token, ?array $updatedData = NULL): int {
    $server = ['CONTENT_TYPE' => 'application/json'];
    if ($token !== NULL) {
      $server['HTTP_X_CSRF_TOKEN'] = $token;
    }
    $body = Json::encode([
      'nodeId' => $node->id(),
      'paragraphId' => $paragraph->id(),
      'updatedData' => $updatedData ?? ['components' => [['title' => self::CHANGED]]],
    ]);
    $this->getSession()->getDriver()->getClient()->request('POST', $this->baseUrl . self::SAVE, [], [], $server, $body);
    return (int) $this->getSession()->getStatusCode();
  }

  /**
   * Returns the text stored in the paragraph.
   */
  private function storedText(ParagraphInterface $paragraph): ?string {
    return $this->storedComponent($paragraph)['title'] ?? NULL;
  }

  /**
   * Returns the first component stored in the paragraph.
   */
  private function storedComponent(ParagraphInterface $paragraph): array {
    $storage = \Drupal::entityTypeManager()->getStorage('paragraph');
    $storage->resetCache([$paragraph->id()]);
    $widget = $storage->load($paragraph->id())->get('field_vactory_component')->first()->getValue();
    return Json::decode($widget['widget_data'])[0] ?? [];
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
