<?php

namespace Drupal\Tests\vactory_node_view_count\ExistingSite;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;

/**
 * View count of a node, sent by an anonymous visitor over HTTP.
 *
 * @group vactory_node_view_count
 */
class NodeViewCountTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_node_view_count'];

  /**
   * Bundle counted during the test.
   */
  private const BUNDLE = 'vactory_page';

  /**
   * The view count field.
   */
  private const FIELD = 'field_node_count_view';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->modifyConfigValue('node.type.' . self::BUNDLE, 'third_party_settings.vactory_node_view_count.enabling_count_node', TRUE);
    if (!FieldConfig::loadByName('node', self::BUNDLE, self::FIELD)) {
      $had_storage = (bool) FieldStorageConfig::loadByName('node', self::FIELD);
      \Drupal::service('vactory_node_view_count.node_view_count')->createNodeViewCountField(self::BUNDLE, self::FIELD);
      $field = FieldConfig::loadByName('node', self::BUNDLE, self::FIELD);
      $this->markEntityForCleanup($had_storage ? $field : $field->getFieldStorageDefinition());
    }
  }

  /**
   * A view is counted without saving the node.
   */
  public function testViewIsCountedWithoutSave(): void {
    $node = $this->createNode([
      'type' => self::BUNDLE,
      'moderation_state' => 'published',
    ]);
    $changed = $node->getChangedTime();
    $revisions = $this->revisionCount($node);

    foreach ([1, 2, 3] as $expected) {
      [$status, $body] = $this->put($node->id());
      $this->assertSame(200, $status);
      $this->assertSame($expected, $body['count']);
    }

    $reloaded = $this->reload($node);
    $this->assertSame(3, (int) $reloaded->get(self::FIELD)->value);
    // No save: same changed date, no new revision, so no entity update hook
    // and no front-end cache clear.
    $this->assertSame($changed, $reloaded->getChangedTime());
    $this->assertSame($revisions, $this->revisionCount($reloaded));
  }

  /**
   * The first view of a node without stored count (created before the field).
   */
  public function testFirstViewWithoutStoredCount(): void {
    // Untranslatable count, as some projects set it: Drupal stores it in the
    // default language only.
    $field = FieldConfig::loadByName('node', self::BUNDLE, self::FIELD);
    $translatable = $field->isTranslatable();
    $field->setTranslatable(FALSE)->save();
    try {
      $this->assertFirstViewWithoutStoredCount();
    }
    finally {
      $field->setTranslatable($translatable)->save();
    }
  }

  /**
   * Checks the first view of a translated node without stored count.
   */
  private function assertFirstViewWithoutStoredCount(): void {
    $node = $this->createNode([
      'type' => self::BUNDLE,
      'moderation_state' => 'published',
    ]);
    // A translated node: the count stays in the default language.
    $other = array_diff(array_keys(\Drupal::languageManager()->getLanguages()), [$node->language()->getId()]);
    if ($other) {
      $node->addTranslation(reset($other), ['title' => 'Translation'] + $node->toArray())->save();
    }
    $database = \Drupal::database();
    foreach (['node__', 'node_revision__'] as $prefix) {
      $database->delete($prefix . self::FIELD)->condition('entity_id', $node->id())->execute();
    }
    $this->assertNull($this->reload($node)->get(self::FIELD)->value);

    $this->assertSame(1, $this->put($node->id())[1]['count']);
    $this->assertSame(2, $this->put($node->id())[1]['count']);
    $this->assertSame(2, (int) $this->reload($node)->get(self::FIELD)->value);
    // One row per table, in the default language, as Drupal stores it.
    foreach (['node__', 'node_revision__'] as $prefix) {
      $rows = $database->select($prefix . self::FIELD, 'f')
        ->fields('f', ['langcode'])
        ->condition('entity_id', $node->id())
        ->execute()
        ->fetchCol();
      $this->assertSame([$node->language()->getId()], $rows);
    }
  }

  /**
   * Nodes the visitor may not view, or that do not exist, are not counted.
   */
  public function testNotCounted(): void {
    $node = $this->createNode([
      'type' => self::BUNDLE,
      'moderation_state' => 'draft',
    ]);
    $this->assertSame(404, $this->put($node->id())[0]);
    $this->assertEmpty($this->reload($node)->get(self::FIELD)->value);

    $this->assertSame(404, $this->put(999999999)[0]);
    $this->assertSame(404, $this->put('abc')[0]);
  }

  /**
   * No limit per IP address by default.
   *
   * Behind a reverse proxy that is not declared, every visitor would share
   * the IP address of the proxy: the limit is set by settings.php only.
   */
  public function testNoLimitByDefault(): void {
    $node = $this->createNode([
      'type' => self::BUNDLE,
      'moderation_state' => 'published',
    ]);
    for ($i = 1; $i <= 25; $i++) {
      $this->assertSame(200, $this->put($node->id())[0]);
    }
    $this->assertSame(25, (int) $this->reload($node)->get(self::FIELD)->value);
  }

  /**
   * The counter script is sent on the page of the node only, not to its owner.
   *
   * Characterization (Redmine #72292): written and passed on the code that
   * called node_is_page(), unchanged with its test of the route copied.
   */
  public function testCounterOnNodePageOnly(): void {
    $owner = $this->createUser();
    $node = $this->createNode([
      'type' => self::BUNDLE,
      'uid' => $owner->id(),
      'moderation_state' => 'published',
    ]);
    $other = $this->createNode([
      'type' => self::BUNDLE,
      'uid' => $owner->id(),
      'moderation_state' => 'published',
    ]);
    $counter_url = Url::fromRoute('vactory_node_view_count.increment_counter', ['nid' => $node->id()])->toString();

    // A visitor on the page of the node.
    $this->assertSame($counter_url, $this->pageCounterUrl($node));
    // Its owner on the same page.
    $this->logInByOneTimeLink($owner);
    $this->assertNull($this->pageCounterUrl($node));
    $this->getSession()->reset();

    // Rendered elsewhere than on its page: not counted. On the page of a node:
    // only that node, and only in the full view mode.
    $this->assertFalse($this->rendersCounter($node, 'full', NULL));
    $this->assertTrue($this->rendersCounter($node, 'full', $node));
    $this->assertFalse($this->rendersCounter($node, 'teaser', $node));
    $this->assertFalse($this->rendersCounter($other, 'full', $node));

    // Deleted here: deleting the owner after the count field (tearDown)
    // would save its nodes with a field that no longer exists.
    $node->delete();
    $other->delete();
    $owner->delete();
  }

  /**
   * URL of the counter in the settings of the page of a node, if any.
   */
  private function pageCounterUrl(NodeInterface $node): ?string {
    $this->drupalGet($node->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $script = $this->getSession()->getPage()->find('css', 'script[data-drupal-selector="drupal-settings-json"]');
    $settings = $script ? json_decode($script->getHtml(), TRUE) : [];
    return $settings['vactory_node_view_count']['url'] ?? NULL;
  }

  /**
   * Whether a node rendered in a view mode attaches the counter.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node rendered.
   * @param string $view_mode
   *   The view mode.
   * @param \Drupal\node\NodeInterface|null $page
   *   The node of the current page (entity.node.canonical), NULL for none.
   */
  private function rendersCounter(NodeInterface $node, string $view_mode, ?NodeInterface $page): bool {
    $request_stack = \Drupal::requestStack();
    if ($page) {
      $request = Request::create($page->toUrl()->toString());
      $request->attributes->add([
        RouteObjectInterface::ROUTE_NAME => 'entity.node.canonical',
        RouteObjectInterface::ROUTE_OBJECT => \Drupal::service('router.route_provider')->getRouteByName('entity.node.canonical'),
        'node' => $page,
        '_raw_variables' => new InputBag(['node' => $page->id()]),
      ]);
      $request->setSession(\Drupal::request()->getSession());
      $request_stack->push($request);
    }
    try {
      $build = \Drupal::entityTypeManager()->getViewBuilder('node')->view($node, $view_mode);
      // Rendered each time: the render cache does not vary by route.
      unset($build['#cache']['keys']);
      \Drupal::service('renderer')->renderRoot($build);
    }
    finally {
      if ($page) {
        $request_stack->pop();
      }
    }
    return in_array('vactory_node_view_count/vactory_node_view_count.increment', $build['#attached']['library'] ?? [], TRUE);
  }

  /**
   * Logs in by the one-time link of core, without following the redirect.
   */
  private function logInByOneTimeLink(UserInterface $account): void {
    preg_match('#/user/reset/(\d+)/(\d+)/([^/?]+)#', user_pass_reset_url($account), $parts);
    $client = $this->getSession()->getDriver()->getClient();
    $client->followRedirects(FALSE);
    $this->drupalGet(Url::fromRoute('user.reset.login', [
      'uid' => $parts[1],
      'timestamp' => $parts[2],
      'hash' => $parts[3],
    ]));
    $client->followRedirects(TRUE);
  }

  /**
   * Sends the anonymous PUT of the front-end and returns status and body.
   */
  private function put($nid): array {
    $url = $this->baseUrl . '/node-views-count/update-count/' . $nid;
    $response = \Drupal::httpClient()->request('PUT', $url, [
      'http_errors' => FALSE,
      'verify' => FALSE,
    ]);
    $body = json_decode((string) $response->getBody(), TRUE);
    return [$response->getStatusCode(), $body];
  }

  /**
   * Loads the node again, without the static and persistent caches.
   */
  private function reload(NodeInterface $node): NodeInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $storage->resetCache([$node->id()]);
    return $storage->load($node->id());
  }

  /**
   * Number of revisions of the node.
   */
  private function revisionCount(NodeInterface $node): int {
    return count(\Drupal::entityTypeManager()->getStorage('node')->revisionIds($node));
  }

}
