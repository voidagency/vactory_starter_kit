<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StreamWrapper\PublicStream;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_dynamic_field\Traits\PreviewWidgetsFixtureTrait;

// The CI bootstrap does not register module test namespaces.
require_once __DIR__ . '/../../../../vactory_dynamic_field/tests/src/Traits/PreviewWidgetsFixtureTrait.php';

/**
 * JSON read by the Next front for the templates of the Dynamic Field.
 *
 * Characterization (Redmine #72725): WidgetsManager reads the screenshot and
 * the static.html.twig of a widget in one shared method since #72725. Over
 * HTTP, as the front:
 * - GET /api/paragraph/list (live mode): the templates of the modal, by
 *   category, with their screenshot;
 * - JSON:API of a page: the value of its Dynamic Field. The decoupled router
 *   (/api/router) gives the JSON:API resource of the page, not the value of
 *   its fields.
 * Widgets: see PreviewWidgetsFixtureTrait.
 *
 * @group vactory_decoupled
 */
class DynamicFieldTemplatesJsonCharacterizationTest extends VactoryExistingSiteBase {

  use PreviewWidgetsFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_decoupled',
    'vactory_dynamic_field',
    'vactory_page',
  ];

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->removePreviewScreenshot();
    parent::tearDown();
  }

  /**
   * The templates of the modal, with their screenshot.
   */
  public function testParagraphList(): void {
    $ids = $this->createPreviewWidgets();

    // Without the live mode permission: 403 (400 before Redmine #72861, the
    // access error was caught).
    $this->drupalGet($this->listUrl());
    $this->assertSession()->statusCodeEquals(403);

    $this->logIn($this->createUser(['access content', 'edit content live mode']));
    $this->drupalGet($this->listUrl());
    $this->assertSession()->statusCodeEquals(200);
    $json = json_decode($this->getSession()->getPage()->getContent(), TRUE);

    $this->assertSame(['widgets'], array_keys($json));
    $this->assertArrayHasKey('Content', $json['widgets']);
    foreach ($json['widgets'] as $category => $widgets) {
      $this->assertIsList($widgets, $category);
      foreach ($widgets as $widget) {
        $this->assertSame(['id', 'title', 'imageUrl'], array_keys($widget), $category);
        $this->assertMatchesRegularExpression('/^\d+ - /', $widget['title'], $widget['id']);
        if ($widget['imageUrl'] !== FALSE) {
          $this->assertMatchesRegularExpression('#^https?://#', $widget['imageUrl'], $widget['id']);
        }
      }
    }

    $actual = [];
    foreach ($json['widgets'][static::$previewCategory] as $widget) {
      $actual[$widget['id']] = [
        preg_replace('/^\d+ - /', '', $widget['title']),
        $widget['imageUrl'],
      ];
    }
    ksort($actual);
    $files = $this->baseUrl . '/' . PublicStream::basePath();
    $url = fn(string $name, string $file) => $this->baseUrl . '/' . static::volatilePath($name, $file);
    $expected = [
      $ids['df-72725-blank'] => ['Preview test blank', $url('df-72725-blank', 'screenshoot.png')],
      $ids['df-72725-filled'] => ['Preview test filled', $url('df-72725-filled', 'screenshot.png')],
      $ids['df-72725-gif'] => ['Preview test gif', $url('df-72725-gif', 'screenshot.gif')],
      $ids['df-72725-missing'] => ['Preview test missing', FALSE],
      $ids['df-72725-override'] => ['Preview test filled', $files . '/df-72725-override.png'],
    ];
    $this->assertSame($expected, $actual);
  }

  /**
   * The value of the Dynamic Field in the JSON:API resource of a page.
   */
  public function testJsonApiValue(): void {
    $ids = $this->createPreviewWidgets();
    $component = ['title' => 'DF 72725 title'];
    $values = [
      'filled' => [$ids['df-72725-filled'], [$component]],
      'filled auto populate' => [$ids['df-72725-filled'], ['auto-populate' => TRUE, $component]],
      'filled auto populate, no data' => [$ids['df-72725-filled'], ['auto-populate' => TRUE]],
      'blank static' => [$ids['df-72725-blank'], ['auto-populate' => TRUE]],
      'empty static' => [$ids['df-72725-gif'], ['auto-populate' => TRUE]],
      'no static' => [$ids['df-72725-missing'], ['auto-populate' => TRUE]],
      'no static, with data' => [$ids['df-72725-missing'], [$component]],
    ];
    $with_component = [
      'components' => [$component + ['_weight' => 1]],
    ];
    $expected = [
      'filled' => ['auto_populate' => FALSE] + $with_component,
      'filled auto populate' => ['auto_populate' => TRUE] + $with_component,
      'filled auto populate, no data' => ['auto_populate' => TRUE],
      'blank static' => ['auto_populate' => TRUE],
      'empty static' => ['auto_populate' => TRUE],
      'no static' => ['auto_populate' => TRUE],
      'no static, with data' => ['auto_populate' => FALSE] + $with_component,
    ];

    $paragraphs = [];
    foreach ($values as $case => [$widget_id, $widget_data]) {
      $paragraphs[$case] = $this->createParagraph([
        'type' => 'vactory_component',
        'field_vactory_component' => [
          'widget_id' => $widget_id,
          'widget_data' => json_encode($widget_data),
        ],
      ]);
    }
    $node = $this->createNode([
      'type' => 'vactory_page',
      'title' => 'DF 72725 ' . $this->randomMachineName(8),
      'status' => 1,
      'moderation_state' => 'published',
      'field_vactory_paragraphs' => array_map(fn($paragraph) => [
        'target_id' => $paragraph->id(),
        'target_revision_id' => $paragraph->getRevisionId(),
      ], array_values($paragraphs)),
    ]);
    assert($node instanceof NodeInterface);

    $json = $this->fetchNodeJsonApi($node, $node->language()->getId(), 200, ['include' => 'field_vactory_paragraphs']);
    $this->assertStringNotContainsString('static_widget', $this->getSession()->getPage()->getContent());
    $included = array_column($json['included'], NULL, 'id');
    foreach ($paragraphs as $case => $paragraph) {
      $field = $included[$paragraph->uuid()]['attributes']['field_vactory_component'] ?? NULL;
      $this->assertIsArray($field, $case);
      $this->assertSame(['widget_id', 'widget_data'], array_keys($field), $case);
      $this->assertSame($values[$case][0], $field['widget_id'], $case);
      $this->assertSame($expected[$case] + ['template' => $values[$case][0]], json_decode($field['widget_data'], TRUE), $case);
    }
  }

  /**
   * Absolute URL of the list of the templates.
   */
  protected function listUrl(): string {
    return Url::fromRoute('vactory_decoupled.widgets_list')->setAbsolute()->toString();
  }

  /**
   * Logs in over HTTP by a one-time link.
   *
   * With BASE_FRONTEND_URL set, vactory_decoupled sends the login and user
   * pages to the front: the redirect of the link is not followed.
   */
  protected function logIn(AccountInterface $account): void {
    $client = $this->getSession()->getDriver()->getClient();
    $client->followRedirects(FALSE);
    $this->drupalGet(user_pass_reset_url($account) . '/login');
    $client->followRedirects(TRUE);
  }

}
