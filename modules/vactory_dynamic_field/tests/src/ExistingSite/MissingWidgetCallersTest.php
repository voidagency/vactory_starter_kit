<?php

namespace Drupal\Tests\vactory_dynamic_field\ExistingSite;

use Drupal\Core\Form\FormState;
use Drupal\Tests\vactory_dynamic_field\Traits\MissingWidgetFixtureTrait;
use Drupal\vactory_content_package\Form\DynamicFieldJsonGenerator;
use Drupal\vactory_dynamic_field\Controller\StaticWidgetsListController;
use Drupal\vactory_dynamic_field_dummy\Form\GeneratePageForm;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use weitzman\DrupalTestTraits\ExistingSiteBase;

// The CI bootstrap does not register module test namespaces.
require_once __DIR__ . '/../Traits/MissingWidgetFixtureTrait.php';

/**
 * Other callers of WidgetsManager::loadSettings() and a missing widget.
 *
 * A widget whose module is not enabled (Redmine #72244): demo page
 * generation skips it, its demo page is not found (404), the JSON generator of
 * vactory_content_package says it is not found.
 *
 * @group vactory_dynamic_field
 */
class MissingWidgetCallersTest extends ExistingSiteBase {

  use MissingWidgetFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->requireMissingWidgetModule();
  }

  /**
   * Demo page generation (batch of the "Generate page" form).
   */
  public function testGeneratePageSkipsMissingWidget(): void {
    if (!\Drupal::moduleHandler()->moduleExists('vactory_dynamic_field_dummy')) {
      $this->markTestSkipped('vactory_dynamic_field_dummy is not enabled on this site.');
    }
    $page = $this->createPageWithParagraphs([]);
    $context = [];

    // The batch operation of selected templates, as GeneratePageForm sets it.
    $widgets = [static::$missingWidget, static::$validWidget];
    GeneratePageForm::processBatch(1, $widgets, TRUE, $page, $context);
    foreach ($context['results']['field_vactory_paragraphs'] ?? [] as $item) {
      $this->markEntityForCleanup(\Drupal::entityTypeManager()->getStorage('paragraph')->load($item['target_id']));
    }

    $this->assertSame(1, $context['results']['skipped']);
    $this->assertCount(1, $context['results']['field_vactory_paragraphs']);
    GeneratePageForm::batchFinished(TRUE, $context['results'], [], '0');
    \Drupal::entityTypeManager()->getStorage('node')->resetCache([$page->id()]);
    $paragraphs = \Drupal::entityTypeManager()->getStorage('node')->load($page->id())->get('field_vactory_paragraphs');
    $this->assertCount(1, $paragraphs);
    $this->assertSame(static::$validWidget, $paragraphs->entity->get('field_vactory_component')->widget_id);

    // Every widget skipped: the batch ends without error.
    $context = [];
    GeneratePageForm::processBatch(1, [static::$missingWidget], TRUE, $page, $context);
    $this->assertArrayNotHasKey('field_vactory_paragraphs', $context['results']);
    GeneratePageForm::batchFinished(TRUE, $context['results'], [], '0');
  }

  /**
   * Demo page of a widget (route vactory_dynamic_field.widget_view).
   *
   * The controller is called: over HTTP, with BASE_FRONTEND_URL set, the
   * 404 page of Drupal redirects to the front (vactory_decoupled), or not when
   * it comes from a cache.
   */
  public function testWidgetViewOfMissingWidget(): void {
    $controller = StaticWidgetsListController::create(\Drupal::getContainer());
    $build = $controller->widgetView(static::$validWidget);
    $this->assertSame('Banner default', $build['#content']['template']['name']);

    $this->expectException(NotFoundHttpException::class);
    $controller->widgetView(static::$missingWidget);
  }

  /**
   * JSON generator of vactory_content_package (form built, not routed).
   *
   * The module adds required fields to nodes at its installation: the test
   * builds its form without installing it.
   */
  public function testJsonGeneratorOfMissingWidget(): void {
    require_once __DIR__ . '/../../../../vactory_content_package/src/Form/DynamicFieldJsonGenerator.php';
    $request_stack = \Drupal::requestStack();

    $request_stack->push(Request::create('/', 'GET', ['widget_id' => static::$missingWidget]));
    $form = DynamicFieldJsonGenerator::create(\Drupal::getContainer())->buildForm([], new FormState());
    $request_stack->pop();
    $this->assertStringContainsString('is not found', (string) $form['#markup']);
    $this->assertArrayNotHasKey('#attached', $form);

    $request_stack->push(Request::create('/', 'GET', ['widget_id' => static::$validWidget]));
    $form = DynamicFieldJsonGenerator::create(\Drupal::getContainer())->buildForm([], new FormState());
    $request_stack->pop();
    $this->assertStringContainsString(static::$validWidget, $form['#attached']['drupalSettings']['vactory_content_package']['template_json']);
  }

}
